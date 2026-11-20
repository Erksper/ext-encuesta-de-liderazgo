<?php

namespace Espo\Modules\EncuestaDeLiderazgo\Classes;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Utils\Util;
use Espo\ORM\EntityManager;
use Espo\Modules\EncuestaDeLiderazgo\Traits\Loggable;
use PDO;

/**
 * Lógica de las aperturas especiales: reabrir un periodo ya cerrado para
 * una o más oficinas. Al abrir una oficina se BORRA (soft delete, deleted=1)
 * todo lo contestado en ese periodo para esa oficina (encuestas completas e
 * incompletas, sus respuestas y las filas de asesores_por_evaluar) y se
 * regeneran las filas con los usuarios ACTUALES de la oficina (líderes
 * gerente/director/coordinador activos evaluados por los asesores activos).
 */
class AperturaEspecial
{
    use Loggable;

    private EntityManager $entityManager;
    private PDO $pdo;
    private PeriodoResolver $resolver;

    public function __construct(EntityManager $entityManager)
    {
        $this->entityManager = $entityManager;
        $this->pdo = $entityManager->getPDO();
        $this->resolver = new PeriodoResolver($this->pdo);
    }

    // =========================================================
    //  Lectura: datos para la página de apertura
    // =========================================================

    public function getDatosApertura(): array
    {
        $regular = $this->resolver->getPeriodoRegularActivo();

        $sth = $this->pdo->query(
            "SELECT id, name, fecha_inicio AS fechaInicio, fecha_fin AS fechaFin
             FROM encuesta_liderazgo_encuesta
             WHERE deleted = 0 AND fecha_fin < CURDATE()
             ORDER BY fecha_fin DESC, fecha_inicio DESC
             LIMIT 36"
        );
        $periodosCerrados = $sth->fetchAll(PDO::FETCH_ASSOC);

        $lideresPorOficina = $this->agruparLideresPorOficina($this->obtenerLideresActuales());
        $asesoresPorOficina = $this->obtenerAsesoresPorOficina(array_keys($lideresPorOficina));

        $activas = $this->obtenerAperturasActivas();
        $activaPorOficina = [];
        foreach ($activas as $a) {
            $activaPorOficina[$a['teamId']] = $a;
        }

        $oficinas = [];
        foreach ($lideresPorOficina as $teamId => $info) {
            $oficinas[] = [
                'teamId' => $teamId,
                'teamName' => $info['teamName'],
                'lideres' => count($info['lideres']),
                'asesores' => count($asesoresPorOficina[$teamId] ?? []),
                'aperturaActiva' => $activaPorOficina[$teamId] ?? null,
            ];
        }
        usort($oficinas, function ($a, $b) {
            return strcasecmp($a['teamName'], $b['teamName']);
        });

        return [
            'hayPeriodoRegularActivo' => $regular !== null,
            'periodosCerrados' => $periodosCerrados,
            'ultimoPeriodoCerradoId' => $periodosCerrados[0]['id'] ?? null,
            'oficinas' => $oficinas,
            'aperturasActivas' => $activas,
        ];
    }

    /**
     * Qué pasaría al abrir estas oficinas: cuántas encuestas se borrarían
     * y cuáles se omitirían. No modifica nada.
     */
    public function preview(string $periodoId, array $teamIds): array
    {
        $this->validarPeriodoCerrado($periodoId);
        $teamIds = $this->normalizarTeamIds($teamIds);

        $clasif = $this->clasificarOficinas($teamIds);
        $oficinas = [];
        foreach ($clasif['procesables'] as $teamId => $info) {
            $conteos = [$teamId => $this->contarEncuestas($periodoId, $teamId, $info['lideres'])];
            $oficinas[] = [
                'teamId' => $teamId,
                'teamName' => $info['teamName'],
                'lideres' => count($info['lideres']),
                'asesores' => count($info['asesores']),
                'completas' => $conteos[$teamId]['completas'],
                'incompletas' => $conteos[$teamId]['incompletas'],
            ];
        }

        return ['oficinas' => $oficinas, 'omitidas' => $clasif['omitidas']];
    }

    // =========================================================
    //  Escritura: abrir / acortar / cancelar
    // =========================================================

    public function abrir(string $periodoId, string $fechaFin, array $teamIds, string $userId): array
    {
        $teamIds = $this->normalizarTeamIds($teamIds);
        $hoy = $this->hoy();
        $this->validarFecha($fechaFin);
        if ($fechaFin < $hoy) {
            throw new BadRequest('La fecha de fin no puede ser anterior a hoy.');
        }

        $resultado = $this->resolver->conLock(function () use ($periodoId, $fechaFin, $teamIds, $userId, $hoy) {
            if ($this->resolver->getPeriodoRegularActivo() !== null) {
                throw new BadRequest('Hay un periodo regular abierto: no se pueden crear aperturas especiales.');
            }
            $this->validarPeriodoCerrado($periodoId);

            // Dentro del bloqueo: oficinas que ya tienen una apertura activa se omiten
            // (sin frenar el resto), así dos usuarios no pueden abrir la misma oficina.
            $clasif = $this->clasificarOficinas($teamIds);
            if (empty($clasif['procesables'])) {
                return ['aperturaId' => null, 'abiertas' => [], 'omitidas' => $clasif['omitidas']];
            }

            $abiertas = [];
            $conteos = [];
            $this->pdo->beginTransaction();
            try {
                $aperturaId = Util::generateId();
                $sth = $this->pdo->prepare(
                    "INSERT INTO encuesta_liderazgo_periodo_especial
                     (id, name, deleted, created_at, modified_at, encuesta_liderazgo_encuesta_id,
                      fecha_inicio, fecha_fin, usuario_creador_id, created_by_id)
                     VALUES (?, ?, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?, ?, ?, ?, ?)"
                );
                $sth->execute([
                    $aperturaId, 'Apertura especial ' . $hoy . ' al ' . $fechaFin,
                    $periodoId, $hoy, $fechaFin, $userId, $userId,
                ]);

                foreach ($clasif['procesables'] as $teamId => $info) {
                    $conteos[$teamId] = $this->contarEncuestas($periodoId, $teamId, $info['lideres']);
                    $this->borrarEncuestasDeOficina($periodoId, $teamId, $info['lideres'], $info['asesores']);
                    $this->sincronizarEvaluados($periodoId, $teamId, $info['lideres'], $userId);
                    $filas = $this->generarAsesoresPorEvaluar($periodoId, $info['lideres'], $info['asesores']);

                    $ins = $this->pdo->prepare(
                        "INSERT INTO encuesta_liderazgo_periodo_especial_oficina
                         (id, name, deleted, created_at, modified_at, periodo_especial_id,
                          encuesta_liderazgo_encuesta_id, team_oficina_id, fecha_inicio, fecha_fin,
                          estado, encuestas_completas_eliminadas, encuestas_incompletas_eliminadas)
                         VALUES (?, ?, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?, ?, ?, ?, ?, 'activo', ?, ?)"
                    );
                    $ins->execute([
                        Util::generateId(), $info['teamName'], $aperturaId, $periodoId, $teamId,
                        $hoy, $fechaFin,
                        $conteos[$teamId]['completas'], $conteos[$teamId]['incompletas'],
                    ]);

                    $abiertas[] = [
                        'teamId' => $teamId,
                        'teamName' => $info['teamName'],
                        'completasEliminadas' => $conteos[$teamId]['completas'],
                        'incompletasEliminadas' => $conteos[$teamId]['incompletas'],
                        'lideres' => count($info['lideres']),
                        'asesores' => count($info['asesores']),
                        'filasCreadas' => $filas,
                    ];
                }

                // El total de líderes activos del periodo cambia al sincronizar evaluados.
                $upd = $this->pdo->prepare(
                    "UPDATE encuesta_liderazgo_encuesta
                     SET total_asesores_evaluar = (
                         SELECT COUNT(*) FROM encuesta_liderazgo_asesores_evaluados
                         WHERE encuesta_liderazgo_encuesta_id = ? AND estado = 'Activo' AND deleted = 0
                     )
                     WHERE id = ?"
                );
                $upd->execute([$periodoId, $periodoId]);

                $this->pdo->commit();
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }

            return ['aperturaId' => $aperturaId, 'abiertas' => $abiertas, 'omitidas' => $clasif['omitidas']];
        });

        foreach ($resultado['abiertas'] as $a) {
            $this->log(
                'info', 'Team', $a['teamId'], $a['teamName'], 'success',
                sprintf(
                    "Apertura especial del periodo %s hasta %s: %d encuestas completas y %d incompletas eliminadas (borrado lógico); %d filas de evaluación generadas.",
                    $periodoId, $fechaFin, $a['completasEliminadas'], $a['incompletasEliminadas'], $a['filasCreadas']
                )
            );
        }

        return $resultado;
    }

    /** Cancela aperturas activas (ids de encuesta_liderazgo_periodo_especial_oficina). */
    public function cancelar(array $ids, string $motivo): int
    {
        $ids = $this->normalizarIds($ids);
        return (int) $this->resolver->conLock(function () use ($ids, $motivo) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $sth = $this->pdo->prepare(
                "UPDATE encuesta_liderazgo_periodo_especial_oficina
                 SET estado = 'cancelado', cerrado_en = UTC_TIMESTAMP(), motivo_cierre = ?, modified_at = UTC_TIMESTAMP()
                 WHERE deleted = 0 AND estado = 'activo' AND id IN ($ph)"
            );
            $sth->execute(array_merge([mb_substr($motivo, 0, 255)], $ids));
            return $sth->rowCount();
        });
    }

    /** Acorta la fecha de fin de aperturas activas (nunca la amplía). */
    public function acortar(array $ids, string $nuevaFin): int
    {
        $ids = $this->normalizarIds($ids);
        $this->validarFecha($nuevaFin);
        if ($nuevaFin < $this->hoy()) {
            throw new BadRequest('La nueva fecha de fin no puede ser anterior a hoy.');
        }

        return (int) $this->resolver->conLock(function () use ($ids, $nuevaFin) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $sth = $this->pdo->prepare(
                "UPDATE encuesta_liderazgo_periodo_especial_oficina
                 SET fecha_fin = ?, modified_at = UTC_TIMESTAMP()
                 WHERE deleted = 0 AND estado = 'activo' AND fecha_fin > ? AND id IN ($ph)"
            );
            $sth->execute(array_merge([$nuevaFin, $nuevaFin], $ids));
            return $sth->rowCount();
        });
    }

    // =========================================================
    //  Internos: validaciones
    // =========================================================

    private function hoy(): string
    {
        return (string) $this->pdo->query('SELECT CURDATE()')->fetchColumn();
    }

    private function validarFecha(string $fecha): void
    {
        $d = \DateTime::createFromFormat('Y-m-d', $fecha);
        if (!$d || $d->format('Y-m-d') !== $fecha) {
            throw new BadRequest('Fecha inválida. Use el formato AAAA-MM-DD.');
        }
    }

    private function validarPeriodoCerrado(string $periodoId): void
    {
        $sth = $this->pdo->prepare(
            "SELECT COUNT(*) FROM encuesta_liderazgo_encuesta
             WHERE id = ? AND deleted = 0 AND fecha_fin < CURDATE()"
        );
        $sth->execute([$periodoId]);
        if ((int) $sth->fetchColumn() === 0) {
            throw new BadRequest('Debe elegir un periodo ya cerrado.');
        }
    }

    private function normalizarTeamIds(array $teamIds): array
    {
        $teamIds = array_values(array_unique(array_filter(array_map('strval', $teamIds))));
        if (empty($teamIds)) {
            throw new BadRequest('Seleccione al menos una oficina.');
        }
        return $teamIds;
    }

    private function normalizarIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        if (empty($ids)) {
            throw new BadRequest('No se indicó ninguna apertura.');
        }
        return $ids;
    }

    /**
     * Separa las oficinas pedidas en procesables y omitidas (con motivo).
     * Procesable = existe, sin apertura activa, con líderes y asesores actuales.
     */
    private function clasificarOficinas(array $teamIds): array
    {
        $lideresPorOficina = $this->agruparLideresPorOficina($this->obtenerLideresActuales());
        $asesoresPorOficina = $this->obtenerAsesoresPorOficina($teamIds);

        $ph = implode(',', array_fill(0, count($teamIds), '?'));
        $sth = $this->pdo->prepare("SELECT id, name FROM team WHERE deleted = 0 AND id IN ($ph)");
        $sth->execute($teamIds);
        $nombres = $sth->fetchAll(PDO::FETCH_KEY_PAIR);

        $activas = [];
        foreach ($this->resolver->getEspecialesActivos($teamIds) as $a) {
            $activas[$a['teamId']] = $a;
        }

        $procesables = [];
        $omitidas = [];
        foreach ($teamIds as $teamId) {
            $nombre = $nombres[$teamId] ?? $teamId;
            $motivo = null;

            if (!isset($nombres[$teamId])) {
                $motivo = 'La oficina no existe.';
            } elseif (isset($activas[$teamId])) {
                $motivo = 'Ya tiene una apertura especial activa (hasta ' . $activas[$teamId]['fechaFin'] . ').';
            } elseif (empty($lideresPorOficina[$teamId]['lideres'])) {
                $motivo = 'No tiene líderes activos para evaluar.';
            } elseif (empty($asesoresPorOficina[$teamId])) {
                $motivo = 'No tiene asesores activos para contestar.';
            }

            if ($motivo !== null) {
                $omitidas[] = ['teamId' => $teamId, 'teamName' => $nombre, 'motivo' => $motivo];
                continue;
            }

            $procesables[$teamId] = [
                'teamName' => $nombre,
                'lideres' => array_column($lideresPorOficina[$teamId]['lideres'], 'id'),
                'asesores' => $asesoresPorOficina[$teamId],
            ];
        }

        return ['procesables' => $procesables, 'omitidas' => $omitidas];
    }

    // =========================================================
    //  Internos: usuarios y oficinas actuales
    // =========================================================

    /** Líderes activos (gerente/director/coordinador) con su oficina. */
    private function obtenerLideresActuales(): array
    {
        $sth = $this->pdo->query(
            "SELECT u.id, u.user_name AS userName, u.first_name AS firstName, u.last_name AS lastName,
                    GROUP_CONCAT(DISTINCT LOWER(r.name)) AS roles
             FROM user u
             INNER JOIN role_user ru ON u.id = ru.user_id AND ru.deleted = 0
             INNER JOIN role r ON ru.role_id = r.id AND r.deleted = 0
             WHERE u.deleted = 0 AND u.is_active = 1
               AND u.user_name NOT REGEXP '^[0-9]+$'
             GROUP BY u.id
             HAVING roles REGEXP '(^|,)(gerente|director|coordinador)(,|$)'"
        );
        $rows = $sth->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) {
            return [];
        }

        $userIds = array_column($rows, 'id');
        $ph = implode(',', array_fill(0, count($userIds), '?'));
        $sth = $this->pdo->prepare(
            "SELECT tu.user_id AS userId, t.id AS teamId, t.name AS teamName
             FROM team_user tu
             INNER JOIN team t ON tu.team_id = t.id AND t.deleted = 0
             WHERE tu.user_id IN ($ph) AND tu.deleted = 0"
        );
        $sth->execute($userIds);

        $oficinaPorUsuario = [];
        while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
            if (isset($oficinaPorUsuario[$row['userId']])) {
                continue;
            }
            $esCLA = preg_match('/^CLA\d+$/i', $row['teamId']);
            $esVenezuela = strtolower($row['teamId']) === 'venezuela' || strtolower($row['teamName']) === 'venezuela';
            if (!$esCLA && !$esVenezuela) {
                $oficinaPorUsuario[$row['userId']] = ['teamId' => $row['teamId'], 'teamName' => $row['teamName']];
            }
        }

        $lideres = [];
        foreach ($rows as $row) {
            if (!isset($oficinaPorUsuario[$row['id']])) {
                continue;
            }
            $nombre = trim(($row['firstName'] ?? '') . ' ' . ($row['lastName'] ?? ''));
            $lideres[] = [
                'id' => $row['id'],
                'name' => $nombre !== '' ? $nombre : $row['userName'],
                'teamId' => $oficinaPorUsuario[$row['id']]['teamId'],
                'teamName' => $oficinaPorUsuario[$row['id']]['teamName'],
            ];
        }
        return $lideres;
    }

    /** @return array<string, array{teamName:string, lideres:array}> */
    private function agruparLideresPorOficina(array $lideres): array
    {
        $porOficina = [];
        foreach ($lideres as $l) {
            if (!isset($porOficina[$l['teamId']])) {
                $porOficina[$l['teamId']] = ['teamName' => $l['teamName'], 'lideres' => []];
            }
            $porOficina[$l['teamId']]['lideres'][] = $l;
        }
        return $porOficina;
    }

    /** @return array<string, string[]> teamId => ids de asesores activos */
    private function obtenerAsesoresPorOficina(array $teamIds): array
    {
        if (empty($teamIds)) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($teamIds), '?'));
        $sth = $this->pdo->prepare(
            "SELECT DISTINCT tu.team_id AS teamId, tu.user_id AS userId
             FROM team_user tu
             INNER JOIN user u ON tu.user_id = u.id AND u.deleted = 0 AND u.is_active = 1
             INNER JOIN role_user ru ON ru.user_id = u.id AND ru.deleted = 0
             INNER JOIN role r ON r.id = ru.role_id AND r.deleted = 0 AND LOWER(r.name) = 'asesor'
             WHERE tu.team_id IN ($ph) AND tu.deleted = 0
               AND u.user_name NOT REGEXP '^[0-9]+$'"
        );
        $sth->execute(array_values($teamIds));

        $porOficina = [];
        while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
            $porOficina[$row['teamId']][] = $row['userId'];
        }
        return $porOficina;
    }

    private function obtenerAperturasActivas(): array
    {
        $sth = $this->pdo->query(
            "SELECT o.id AS id, o.team_oficina_id AS teamId, t.name AS teamName,
                    o.encuesta_liderazgo_encuesta_id AS periodoId, e.name AS periodoName,
                    o.fecha_inicio AS fechaInicio, o.fecha_fin AS fechaFin
             FROM encuesta_liderazgo_periodo_especial_oficina o
             LEFT JOIN team t ON t.id = o.team_oficina_id AND t.deleted = 0
             LEFT JOIN encuesta_liderazgo_encuesta e ON e.id = o.encuesta_liderazgo_encuesta_id
             WHERE o.deleted = 0 AND o.estado = 'activo'
               AND o.fecha_inicio <= CURDATE() AND o.fecha_fin >= CURDATE()
             ORDER BY t.name ASC"
        );
        return $sth->fetchAll(PDO::FETCH_ASSOC);
    }

    // =========================================================
    //  Internos: borrado lógico y regeneración
    // =========================================================

    /**
     * Condición SQL (sin alias) de las encuestas de una oficina en un periodo.
     * Usa oficina_team_id; si una encuesta no lo tiene (NULL), cae al líder evaluado
     * (registrado en la oficina para ese periodo o líder actual de la oficina).
     * @return array{0:string, 1:array}
     */
    private function condicionInstancias(string $periodoId, string $teamId, array $lideresIds): array
    {
        $phL = implode(',', array_fill(0, count($lideresIds), '?'));
        $sql = "periodo_encuesta_id = ? AND deleted = 0 AND (
                    oficina_team_id = ?
                    OR (oficina_team_id IS NULL AND (
                        usuario_evaluado_id IN (
                            SELECT asesor_encuestado_id FROM encuesta_liderazgo_asesores_evaluados
                            WHERE encuesta_liderazgo_encuesta_id = ? AND team_asesor_id = ? AND deleted = 0
                        )
                        OR usuario_evaluado_id IN ($phL)
                    ))
                )";
        return [$sql, array_merge([$periodoId, $teamId, $periodoId, $teamId], array_values($lideresIds))];
    }

    /** @return array{completas:int, incompletas:int} */
    private function contarEncuestas(string $periodoId, string $teamId, array $lideresIds): array
    {
        $res = ['completas' => 0, 'incompletas' => 0];

        $totalActivas = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM encuesta_liderazgo_pregunta WHERE deleted = 0 AND activa = 1"
        )->fetchColumn();

        list($cond, $args) = $this->condicionInstancias($periodoId, $teamId, $lideresIds);
        $sth = $this->pdo->prepare(
            "SELECT el.id,
                    (SELECT COUNT(DISTINCT r.pregunta_id)
                     FROM encuesta_liderazgo_respuesta r
                     INNER JOIN encuesta_liderazgo_pregunta p ON p.id = r.pregunta_id AND p.deleted = 0 AND p.activa = 1
                     WHERE r.encuesta_liderazgo_id = el.id AND r.deleted = 0
                       AND ((p.tipo = 'seleccion_simple' AND r.seleccion IS NOT NULL AND r.seleccion != '')
                            OR (p.tipo = 'texto' AND r.texto IS NOT NULL AND r.texto != ''))
                    ) AS respondidas
             FROM encuesta_liderazgo el
             WHERE $cond"
        );
        $sth->execute($args);

        while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
            $completa = $totalActivas > 0 && (int) $row['respondidas'] >= $totalActivas;
            $res[$completa ? 'completas' : 'incompletas']++;
        }
        return $res;
    }

    /**
     * Borrado LÓGICO (deleted = 1) de todo lo contestado en el periodo para la oficina.
     * Orden: respuestas, filas por evaluar, instancias (las dos primeras consultan
     * las instancias aún sin borrar).
     */
    private function borrarEncuestasDeOficina(string $periodoId, string $teamId, array $lideresIds, array $asesoresIds): void
    {
        list($cond, $argsCond) = $this->condicionInstancias($periodoId, $teamId, $lideresIds);
        $instancias = "SELECT id FROM encuesta_liderazgo WHERE $cond";

        // 1) Respuestas de esas encuestas.
        $sth = $this->pdo->prepare(
            "UPDATE encuesta_liderazgo_respuesta SET deleted = 1
             WHERE deleted = 0 AND encuesta_liderazgo_id IN ($instancias)"
        );
        $sth->execute($argsCond);

        // 2) Filas por evaluar: líderes registrados en la oficina para ese periodo,
        //    filas ligadas a esas encuestas, y pares líder actual x asesor actual.
        $phL = implode(',', array_fill(0, count($lideresIds), '?'));
        $phA = implode(',', array_fill(0, count($asesoresIds), '?'));
        $sth = $this->pdo->prepare(
            "UPDATE encuesta_liderazgo_asesores_por_evaluar SET deleted = 1
             WHERE deleted = 0 AND encuesta_liderazgo_encuesta_id = ?
               AND (
                   asesor_encuestado_id IN (
                       SELECT asesor_encuestado_id FROM encuesta_liderazgo_asesores_evaluados
                       WHERE encuesta_liderazgo_encuesta_id = ? AND team_asesor_id = ? AND deleted = 0
                   )
                   OR encuesta_liderazgo_id IN ($instancias)
                   OR (asesor_encuestado_id IN ($phL) AND asesor_asignado_id IN ($phA))
               )"
        );
        $sth->execute(array_merge(
            [$periodoId, $periodoId, $teamId],
            $argsCond,
            array_values($lideresIds),
            array_values($asesoresIds)
        ));

        // 3) Las encuestas.
        $sth = $this->pdo->prepare("UPDATE encuesta_liderazgo SET deleted = 1 WHERE $cond");
        $sth->execute($argsCond);
    }

    /**
     * Deja en asesores_evaluados a los líderes actuales de la oficina como 'Activo'
     * y marca 'Inactivo' a los que estaban registrados en la oficina y ya no son líderes.
     */
    private function sincronizarEvaluados(string $periodoId, string $teamId, array $lideresIds, string $userId): void
    {
        $phL = implode(',', array_fill(0, count($lideresIds), '?'));
        $sth = $this->pdo->prepare(
            "SELECT id, asesor_encuestado_id AS liderId
             FROM encuesta_liderazgo_asesores_evaluados
             WHERE encuesta_liderazgo_encuesta_id = ? AND deleted = 0
               AND (team_asesor_id = ? OR asesor_encuestado_id IN ($phL))"
        );
        $sth->execute(array_merge([$periodoId, $teamId], array_values($lideresIds)));
        $existentes = $sth->fetchAll(PDO::FETCH_ASSOC);

        $actuales = array_flip($lideresIds);
        $yaRegistrados = [];

        foreach ($existentes as $e) {
            if (isset($actuales[$e['liderId']])) {
                $yaRegistrados[$e['liderId']] = true;
                $upd = $this->pdo->prepare(
                    "UPDATE encuesta_liderazgo_asesores_evaluados
                     SET estado = 'Activo', team_asesor_id = ?, modified_at = UTC_TIMESTAMP() WHERE id = ?"
                );
                $upd->execute([$teamId, $e['id']]);
            } else {
                $upd = $this->pdo->prepare(
                    "UPDATE encuesta_liderazgo_asesores_evaluados
                     SET estado = 'Inactivo', modified_at = UTC_TIMESTAMP() WHERE id = ?"
                );
                $upd->execute([$e['id']]);
            }
        }

        foreach ($lideresIds as $liderId) {
            if (isset($yaRegistrados[$liderId])) {
                continue;
            }
            $ins = $this->pdo->prepare(
                "INSERT INTO encuesta_liderazgo_asesores_evaluados
                 (id, name, deleted, estado, created_at, modified_at,
                  encuesta_liderazgo_encuesta_id, asesor_encuestado_id, team_asesor_id, created_by_id)
                 VALUES (?, NULL, 0, 'Activo', UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?, ?, ?, ?)"
            );
            $ins->execute([Util::generateId(), $periodoId, $liderId, $teamId, $userId]);
        }
    }

    /** Inserta (en lotes) una fila por cada par líder x asesor (sin autoevaluación). */
    private function generarAsesoresPorEvaluar(string $periodoId, array $lideresIds, array $asesoresIds): int
    {
        $filas = [];
        foreach ($lideresIds as $liderId) {
            foreach ($asesoresIds as $evaluadorId) {
                if ($evaluadorId === $liderId) {
                    continue;
                }
                $filas[] = [Util::generateId(), $periodoId, $liderId, $evaluadorId];
            }
        }
        if (empty($filas)) {
            return 0;
        }

        foreach (array_chunk($filas, 500) as $chunk) {
            $placeholders = [];
            $params = [];
            foreach ($chunk as $fila) {
                $placeholders[] = "(?, 0, NULL, ?, ?, ?, 'sin_evaluar')";
                array_push($params, $fila[0], $fila[1], $fila[2], $fila[3]);
            }
            $sth = $this->pdo->prepare(
                "INSERT INTO encuesta_liderazgo_asesores_por_evaluar
                 (id, deleted, name, encuesta_liderazgo_encuesta_id, asesor_encuestado_id, asesor_asignado_id, evaluado)
                 VALUES " . implode(', ', $placeholders)
            );
            $sth->execute($params);
        }
        return count($filas);
    }
}
