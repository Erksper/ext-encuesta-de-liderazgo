<?php

namespace Espo\Modules\EncuestaDeLiderazgo\Jobs;

use Espo\Core\Job\JobDataLess;
use Espo\ORM\EntityManager;
use Espo\Core\Utils\Util;
use Espo\Modules\EncuestaDeLiderazgo\Traits\Loggable;
use PDO;

/**
 * Job programado: mantiene sincronizada, para el periodo ACTIVO, la
 * relación líder<->asesor de encuesta_liderazgo_asesores_evaluados /
 * encuesta_liderazgo_asesores_por_evaluar contra la realidad actual del
 * sistema (roles y oficinas de los usuarios), en una sola pasada:
 *
 *  - LÍDER: elegible si tiene rol gerente/director/coordinador, está
 *    activo y tiene una oficina resoluble (no CLA / Venezuela). Se
 *    determina exactamente igual que getActionGetLideresDisponibles.
 *  - ASESOR: elegible si tiene rol 'asesor', está activo y tiene una
 *    oficina resoluble. Igual que _bulkRegenerarAsesoresPorEvaluar.
 *
 *  1) encuesta_liderazgo_asesores_evaluados se sincroniza contra los
 *     líderes elegibles: se crea el registro si un usuario nuevo obtuvo
 *     el rol (o cambió de oficina y nunca tuvo registro), se reactiva
 *     (estado=Activo, oficina actualizada) si un líder inactivo volvió
 *     a ser elegible, se actualiza la oficina si cambió, y se marca
 *     estado=Inactivo si un líder activo dejó de ser elegible (perdió
 *     el rol, fue desactivado/eliminado, o se quedó sin oficina
 *     resoluble). Nunca se hace soft-delete de este registro aquí -
 *     eso solo lo hace el job de anonimización, un mes después de
 *     cerrado el periodo.
 *
 *  2) Cada fila de asesores_por_evaluar se valida contra el par
 *     (líder, asesor) que le corresponde HOY:
 *       - Sigue siendo válida (mismo líder Activo + mismo asesor,
 *         ambos en la misma oficina actual) -> no se toca.
 *       - Inválida porque el LÍDER ya no es elegible -> se elimina
 *         solo si NO está 'evaluado' (se conservan las contestadas).
 *       - Inválida porque el ASESOR ya no es elegible -> mismo
 *         criterio: se conservan las 'evaluado', se elimina el resto.
 *       - Inválida porque ambos siguen siendo elegibles pero sus
 *         oficinas actuales ya no coinciden (alguno de los dos se
 *         cambió de oficina) -> se elimina SIEMPRE, incluida si ya
 *         estaba 'evaluado', con cascada a la encuesta y sus
 *         respuestas (aquí sí se borra la encuesta, es la única
 *         excepción a "las encuestas no se borran").
 *       - Filas en 'no_aplica' nunca se tocan (se asume decisión
 *         manual).
 *     Los pares (líder, asesor) que corresponden hoy y no tienen fila
 *     viva se crean en 'sin_evaluar'. Si ya existía una fila 'evaluado'
 *     para ese par (se conservó en una corrida anterior), no se
 *     duplica: ya cuenta como válida.
 *
 * Alcance: solo el periodo activo (fecha_inicio <= hoy <= fecha_fin).
 * Si no hay periodo activo, el job termina de inmediato sin ninguna
 * consulta adicional ni log, para no gastar recursos.
 *
 * Este job NO se registra para correr solo: solo queda disponible como
 * tipo de Scheduled Job en el panel de administración (metadata
 * "isSystem": false). Hay que crear el registro de Scheduled Job
 * manualmente desde Administración y asignarle el cron deseado.
 */
class CorregirAsesoresPorEvaluar implements JobDataLess
{
    use Loggable;

    private EntityManager $entityManager;

    public function __construct(EntityManager $entityManager)
    {
        $this->entityManager = $entityManager;
    }

    public function run(): void
    {
        $pdo = $this->entityManager->getPDO();

        $periodoId = $this->obtenerPeriodoActivoId($pdo);
        if (!$periodoId) {
            return;
        }

        set_time_limit(0);
        ini_set('memory_limit', '512M');

        $startTime = microtime(true);

        $resumen = [
            'lideresCreados' => 0,
            'lideresDesactivados' => 0,
            'lideresOficinaActualizada' => 0,
            'filasEliminadas' => 0,
            'encuestasEliminadas' => 0,
            'filasCreadas' => 0,
        ];

        $pdo->beginTransaction();

        try {
            $leaderState = $this->construirEstadoLideres($pdo);
            $advisorState = $this->construirEstadoAsesores($pdo);

            $this->sincronizarAsesoresEvaluados($pdo, $periodoId, $leaderState, $resumen);

            // Para emparejar líder<->asesor usamos el estado REAL (post-sincronización,
            // estado=Activo) de asesores_evaluados, no la elegibilidad por rol: un líder
            // puede tener el rol y seguir siendo "elegible" pero estar desactivado a
            // propósito desde la pantalla de edición del periodo. Ese estado manual
            // debe respetarse y no debe recibir asesores nuevos.
            $activeLeaderState = $this->obtenerLideresActivos($pdo, $periodoId);

            $this->reconciliarParesPorEvaluar($pdo, $periodoId, $activeLeaderState, $advisorState, $resumen);

            $pdo->commit();

            $elapsed = round(microtime(true) - $startTime, 2);
            $huboCambios = array_sum($resumen) > 0;

            if ($huboCambios) {
                $this->log(
                    'info',
                    'User',
                    null,
                    'Corrección Asesores Por Evaluar',
                    'success',
                    sprintf(
                        'Líderes creados: %d | desactivados: %d | con oficina actualizada: %d ' .
                        '|| Filas eliminadas: %d (encuestas eliminadas en cascada: %d) | Filas creadas: %d | Tiempo: %ss',
                        $resumen['lideresCreados'],
                        $resumen['lideresDesactivados'],
                        $resumen['lideresOficinaActualizada'],
                        $resumen['filasEliminadas'],
                        $resumen['encuestasEliminadas'],
                        $resumen['filasCreadas'],
                        $elapsed
                    )
                );
            }
        } catch (\Throwable $e) {
            $pdo->rollBack();
            $this->log(
                'error',
                'User',
                null,
                'Corrección Asesores Por Evaluar',
                'error',
                'Error crítico: ' . $e->getMessage()
            );
            error_log('[CorregirAsesoresPorEvaluar] Error: ' . $e->getMessage());
        }
    }

    // =========================================================
    //  Periodo activo
    // =========================================================

    private function obtenerPeriodoActivoId(PDO $pdo): ?string
    {
        $sql = "SELECT id FROM encuesta_liderazgo_encuesta
                WHERE deleted = 0 AND fecha_inicio <= CURDATE() AND fecha_fin >= CURDATE()
                ORDER BY fecha_inicio DESC LIMIT 1";
        $sth = $pdo->prepare($sql);
        $sth->execute();
        $id = $sth->fetchColumn();
        return $id ?: null;
    }

    // =========================================================
    //  Oficina actual de un conjunto de usuarios
    //  (idéntico a EncuestaLiderazgoEncuesta::_resolverOficinasPorUsuarios)
    // =========================================================

    private function resolverOficinasPorUsuarios(PDO $pdo, array $userIds): array
    {
        if (empty($userIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $sql = "SELECT tu.user_id as userId, t.id as teamId, t.name as teamName
                FROM team_user tu
                INNER JOIN team t ON tu.team_id = t.id AND t.deleted = 0
                WHERE tu.user_id IN ($placeholders) AND tu.deleted = 0";
        $sth = $pdo->prepare($sql);
        $sth->execute($userIds);

        $resultado = [];
        while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
            $uid = $row['userId'];
            if (isset($resultado[$uid])) {
                continue;
            }
            $esCLA = preg_match('/^CLA\d+$/i', $row['teamId']);
            $esVenezuela = (strtolower($row['teamId']) === 'venezuela' || strtolower($row['teamName']) === 'venezuela');
            if (!$esCLA && !$esVenezuela) {
                $resultado[$uid] = $row['teamId'];
            }
        }

        return $resultado;
    }

    // =========================================================
    //  Nombres de usuario (para los logs detallados)
    // =========================================================

    private function nombresPorUsuario(PDO $pdo, array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if (empty($userIds)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $sql = "SELECT id, user_name as userName, first_name as firstName, last_name as lastName
                FROM user WHERE id IN ($placeholders)";
        $sth = $pdo->prepare($sql);
        $sth->execute($userIds);

        $nombres = [];
        foreach ($sth->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $nombre = trim(($u['firstName'] ?? '') . ' ' . ($u['lastName'] ?? ''));
            $nombres[$u['id']] = $nombre !== '' ? $nombre : $u['userName'];
        }
        return $nombres;
    }

    private function nombresPorTeam(PDO $pdo, array $teamIds): array
    {
        $teamIds = array_values(array_unique(array_filter($teamIds)));
        if (empty($teamIds)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($teamIds), '?'));
        $sql = "SELECT id, name FROM team WHERE id IN ($placeholders)";
        $sth = $pdo->prepare($sql);
        $sth->execute($teamIds);

        $nombres = [];
        foreach ($sth->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $nombres[$t['id']] = $t['name'];
        }
        return $nombres;
    }

    // =========================================================
    //  Estado actual: líderes elegibles hoy -> [userId => teamId]
    //  Igual criterio que getActionGetLideresDisponibles.
    // =========================================================

    private function construirEstadoLideres(PDO $pdo): array
    {
        $sql = "SELECT DISTINCT u.id
                FROM user u
                INNER JOIN role_user ru ON u.id = ru.user_id AND ru.deleted = 0
                INNER JOIN role r ON ru.role_id = r.id AND r.deleted = 0
                WHERE u.deleted = 0 AND u.is_active = 1
                  AND u.user_name NOT REGEXP '^[0-9]+$'
                  AND LOWER(r.name) IN ('gerente', 'director', 'coordinador')";
        $sth = $pdo->prepare($sql);
        $sth->execute();
        $userIds = $sth->fetchAll(PDO::FETCH_COLUMN);

        return $this->resolverOficinasPorUsuarios($pdo, $userIds);
    }

    /**
     * Líderes cuyo registro en asesores_evaluados está, AHORA MISMO (después
     * de sincronizarAsesoresEvaluados), en estado='Activo'. A diferencia de
     * construirEstadoLideres (elegibilidad por rol), este respeta una
     * desactivación manual hecha desde la pantalla de edición del periodo.
     */
    private function obtenerLideresActivos(PDO $pdo, string $periodoId): array
    {
        $sql = "SELECT asesor_encuestado_id as liderId, team_asesor_id as teamId
                FROM encuesta_liderazgo_asesores_evaluados
                WHERE encuesta_liderazgo_encuesta_id = ? AND deleted = 0 AND estado = 'Activo'";
        $sth = $pdo->prepare($sql);
        $sth->execute([$periodoId]);

        $resultado = [];
        foreach ($sth->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $resultado[$row['liderId']] = $row['teamId'];
        }
        return $resultado;
    }

    // =========================================================
    //  Estado actual: asesores elegibles hoy -> [userId => teamId]
    //  Igual criterio que _bulkRegenerarAsesoresPorEvaluar.
    // =========================================================

    private function construirEstadoAsesores(PDO $pdo): array
    {
        $sql = "SELECT DISTINCT tu.user_id as userId
                FROM team_user tu
                INNER JOIN user u ON tu.user_id = u.id AND u.deleted = 0 AND u.is_active = 1
                INNER JOIN role_user ru ON ru.user_id = u.id AND ru.deleted = 0
                INNER JOIN role r ON r.id = ru.role_id AND r.deleted = 0 AND LOWER(r.name) = 'asesor'
                WHERE tu.deleted = 0 AND u.user_name NOT REGEXP '^[0-9]+$'";
        $sth = $pdo->prepare($sql);
        $sth->execute();
        $userIds = $sth->fetchAll(PDO::FETCH_COLUMN);

        return $this->resolverOficinasPorUsuarios($pdo, $userIds);
    }

    // =========================================================
    //  1) Sincronizar encuesta_liderazgo_asesores_evaluados
    // =========================================================

    private function sincronizarAsesoresEvaluados(PDO $pdo, string $periodoId, array $leaderState, array &$resumen): void
    {
        $sql = "SELECT id, asesor_encuestado_id as liderId, estado, team_asesor_id as teamId
                FROM encuesta_liderazgo_asesores_evaluados
                WHERE encuesta_liderazgo_encuesta_id = ? AND deleted = 0";
        $sth = $pdo->prepare($sql);
        $sth->execute([$periodoId]);
        $registrados = [];
        foreach ($sth->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $registrados[$row['liderId']] = $row;
        }

        $nuevos = [];

        $nombresLideres = $this->nombresPorUsuario(
            $pdo,
            array_merge(array_keys($leaderState), array_keys($registrados))
        );
        $teamIds = array_values(array_unique(array_merge(
            array_values($leaderState),
            array_column($registrados, 'teamId')
        )));
        $nombresTeams = $this->nombresPorTeam($pdo, $teamIds);

        foreach ($leaderState as $liderId => $teamId) {
            $existente = $registrados[$liderId] ?? null;
            $nombreLider = $nombresLideres[$liderId] ?? $liderId;
            $nombreOficina = $nombresTeams[$teamId] ?? $teamId;

            if (!$existente) {
                // Líder nunca antes registrado en este periodo -> nuevo, se agrega Activo.
                $nuevos[] = [Util::generateId(), $periodoId, $liderId, $teamId];
                $resumen['lideresCreados']++;
                $this->log(
                    'created',
                    'User',
                    $liderId,
                    $nombreLider,
                    'success',
                    "El usuario {$nombreLider} fue agregado como líder (oficina: {$nombreOficina}). " .
                    "Se generarán sus evaluaciones pendientes con los asesores de esa oficina."
                );
                continue;
            }

            if ($existente['estado'] !== 'Activo') {
                // Está Inactivo. NO se reactiva automáticamente: pudo haberse
                // desactivado manualmente desde la pantalla de edición del
                // periodo (una decisión deliberada, aunque el usuario siga
                // teniendo el rol de líder), y el job no tiene forma de
                // distinguir eso de una desactivación por pérdida de rol.
                // Reactivar es una acción manual, exclusiva de esa pantalla.
                continue;
            }

            if ($existente['teamId'] !== $teamId) {
                // Sigue Activo pero cambió de oficina -> actualizar oficina.
                $nombreOficinaAnterior = $nombresTeams[$existente['teamId']] ?? $existente['teamId'];
                $pdo->prepare("UPDATE encuesta_liderazgo_asesores_evaluados
                                SET team_asesor_id = ? WHERE id = ?")
                    ->execute([$teamId, $existente['id']]);
                $resumen['lideresOficinaActualizada']++;
                $this->log(
                    'updated',
                    'User',
                    $liderId,
                    $nombreLider,
                    'success',
                    "El líder {$nombreLider} se cambió de oficina: {$nombreOficinaAnterior} -> {$nombreOficina}."
                );
            }
            // Si sigue Activo y la oficina no cambió, no se toca.
        }

        // Líderes registrados como Activo que ya no son elegibles -> Inactivo.
        $idsADesactivar = [];
        foreach ($registrados as $liderId => $row) {
            if ($row['estado'] === 'Activo' && !isset($leaderState[$liderId])) {
                $idsADesactivar[] = $row['id'];
                $nombreLider = $nombresLideres[$liderId] ?? $liderId;
                $this->log(
                    'disabled',
                    'User',
                    $liderId,
                    $nombreLider,
                    'warning',
                    "El usuario {$nombreLider} dejó de ser elegible como líder (fue desactivado/eliminado, " .
                    "perdió el rol de gerente/director/coordinador, o se quedó sin oficina válida)."
                );
            }
        }
        if (!empty($idsADesactivar)) {
            $ph = implode(',', array_fill(0, count($idsADesactivar), '?'));
            $pdo->prepare("UPDATE encuesta_liderazgo_asesores_evaluados SET estado = 'Inactivo' WHERE id IN ($ph)")
                ->execute($idsADesactivar);
            $resumen['lideresDesactivados'] += count($idsADesactivar);
        }

        if (!empty($nuevos)) {
            foreach (array_chunk($nuevos, 500) as $chunk) {
                $ph = [];
                $params = [];
                foreach ($chunk as $fila) {
                    $ph[] = "(?, 0, NULL, 'Activo', ?, ?, ?)";
                    $params[] = $fila[0];
                    $params[] = $fila[1];
                    $params[] = $fila[2];
                    $params[] = $fila[3];
                }
                $sql = "INSERT INTO encuesta_liderazgo_asesores_evaluados
                        (id, deleted, name, estado, encuesta_liderazgo_encuesta_id, asesor_encuestado_id, team_asesor_id)
                        VALUES " . implode(', ', $ph);
                $pdo->prepare($sql)->execute($params);
            }
        }
    }

    // =========================================================
    //  2) Reconciliar pares (líder, asesor) de asesores_por_evaluar
    // =========================================================

    private function reconciliarParesPorEvaluar(
        PDO $pdo,
        string $periodoId,
        array $leaderState,
        array $advisorState,
        array &$resumen
    ): void {
        // Pares objetivo: mismo team, líder != asesor.
        $porTeamAsesores = [];
        foreach ($advisorState as $asesorId => $teamId) {
            $porTeamAsesores[$teamId][] = $asesorId;
        }

        $objetivo = []; // "liderId|asesorId" => true
        foreach ($leaderState as $liderId => $teamId) {
            foreach (($porTeamAsesores[$teamId] ?? []) as $asesorId) {
                if ($asesorId === $liderId) {
                    continue;
                }
                $objetivo["{$liderId}|{$asesorId}"] = true;
            }
        }

        // Filas vivas actuales del periodo.
        $sql = "SELECT id, asesor_encuestado_id as liderId, asesor_asignado_id as asesorId, evaluado
                FROM encuesta_liderazgo_asesores_por_evaluar
                WHERE encuesta_liderazgo_encuesta_id = ? AND deleted = 0";
        $sth = $pdo->prepare($sql);
        $sth->execute([$periodoId]);
        $existentes = $sth->fetchAll(PDO::FETCH_ASSOC);

        $existentesKeys = [];
        $aEliminar = []; // id => ['liderId'=>, 'asesorId'=>, 'motivo'=>'oficina'|'lider'|'asesor']

        foreach ($existentes as $fila) {
            $clave = "{$fila['liderId']}|{$fila['asesorId']}";
            $existentesKeys[$clave] = true;

            if (isset($objetivo[$clave])) {
                continue; // sigue siendo válida, no se toca.
            }
            if ($fila['evaluado'] === 'no_aplica') {
                continue; // decisión manual, no se toca.
            }

            $liderElegible = isset($leaderState[$fila['liderId']]);
            $asesorElegible = isset($advisorState[$fila['asesorId']]);

            if ($liderElegible && $asesorElegible) {
                // Ambos siguen siendo válidos como líder/asesor, pero sus oficinas
                // actuales ya no coinciden entre sí -> cambio de oficina: borrado duro.
                $aEliminar[$fila['id']] = ['liderId' => $fila['liderId'], 'asesorId' => $fila['asesorId'], 'motivo' => 'oficina'];
            } elseif ($fila['evaluado'] !== 'evaluado') {
                // Líder o asesor ya no es elegible (eliminado/desactivado/sin rol/sin
                // oficina), y esta fila no está contestada -> se elimina.
                $aEliminar[$fila['id']] = [
                    'liderId' => $fila['liderId'],
                    'asesorId' => $fila['asesorId'],
                    'motivo' => !$liderElegible ? 'lider' : 'asesor',
                ];
            }
            // Si no es elegible pero SÍ está 'evaluado' -> se conserva (no se agrega a la lista).
        }

        $detalleEliminadas = []; // id => bool (tenía encuesta ya contestada/parcial)
        if (!empty($aEliminar)) {
            $detalleEliminadas = $this->eliminarFilasPorEvaluarPorIds($pdo, array_keys($aEliminar));
            $resumen['filasEliminadas'] += count($detalleEliminadas);
            $resumen['encuestasEliminadas'] += count(array_filter($detalleEliminadas));
        }

        // Pares faltantes: objetivo que no tiene fila viva -> crear 'sin_evaluar'.
        $nuevasFilas = [];
        $agregadosPorAsesor = []; // asesorId => [liderId, ...]
        foreach (array_keys($objetivo) as $clave) {
            if (isset($existentesKeys[$clave])) {
                continue;
            }
            [$liderId, $asesorId] = explode('|', $clave, 2);
            $nuevasFilas[] = [Util::generateId(), $periodoId, $liderId, $asesorId];
            $agregadosPorAsesor[$asesorId][] = $liderId;
        }

        if (!empty($nuevasFilas)) {
            $this->insertarFilasPorEvaluar($pdo, $nuevasFilas);
            $resumen['filasCreadas'] += count($nuevasFilas);
        }

        $this->logDetalladoPorAsesor($pdo, $advisorState, $aEliminar, $detalleEliminadas, $agregadosPorAsesor);
    }

    /**
     * Escribe un log individual por cada asesor afectado, nombrando qué
     * líderes se le quitaron (y si tenían encuesta ya contestada que se
     * eliminó) y qué líderes se le agregaron. Si a un asesor no se le quitó
     * nada, el log solo menciona lo agregado (y viceversa).
     */
    private function logDetalladoPorAsesor(
        PDO $pdo,
        array $advisorState,
        array $aEliminar,
        array $detalleEliminadas,
        array $agregadosPorAsesor
    ): void {
        $eliminadosPorAsesor = []; // asesorId => [['liderId'=>,'motivo'=>,'hadEncuesta'=>], ...]
        foreach ($aEliminar as $id => $info) {
            $eliminadosPorAsesor[$info['asesorId']][] = [
                'liderId' => $info['liderId'],
                'motivo' => $info['motivo'],
                'hadEncuesta' => !empty($detalleEliminadas[$id]),
            ];
        }

        $asesoresAfectados = array_values(array_unique(array_merge(
            array_keys($eliminadosPorAsesor),
            array_keys($agregadosPorAsesor)
        )));
        if (empty($asesoresAfectados)) {
            return;
        }

        $liderIdsInvolucrados = [];
        foreach ($eliminadosPorAsesor as $items) {
            foreach ($items as $it) {
                $liderIdsInvolucrados[] = $it['liderId'];
            }
        }
        foreach ($agregadosPorAsesor as $ids) {
            foreach ($ids as $id) {
                $liderIdsInvolucrados[] = $id;
            }
        }

        $nombres = $this->nombresPorUsuario($pdo, array_merge($asesoresAfectados, $liderIdsInvolucrados));

        foreach ($asesoresAfectados as $asesorId) {
            $nombreAsesor = $nombres[$asesorId] ?? $asesorId;
            $removidos = $eliminadosPorAsesor[$asesorId] ?? [];
            $agregados = $agregadosPorAsesor[$asesorId] ?? [];

            $partes = [];
            $huboContestadaBorrada = false;
            $huboMotivoOficina = false;

            if (!empty($removidos)) {
                $nombresRemovidos = [];
                foreach ($removidos as $it) {
                    if ($it['motivo'] === 'oficina') {
                        $huboMotivoOficina = true;
                    }
                    $marca = $it['hadEncuesta'] ? ' (con encuesta ya contestada, eliminada)' : '';
                    if ($it['hadEncuesta']) {
                        $huboContestadaBorrada = true;
                    }
                    $nombresRemovidos[] = ($nombres[$it['liderId']] ?? $it['liderId']) . $marca;
                }
                $partes[] = 'se eliminaron sus evaluaciones pendientes hacia: ' . implode(', ', $nombresRemovidos);
            }

            if (!empty($agregados)) {
                $nombresAgregados = [];
                foreach ($agregados as $liderId) {
                    $nombresAgregados[] = $nombres[$liderId] ?? $liderId;
                }
                $partes[] = 'se agregaron nuevas evaluaciones pendientes hacia: ' . implode(', ', $nombresAgregados);
            }

            if (empty($partes)) {
                continue;
            }

            $asesorElegible = isset($advisorState[$asesorId]);
            if (!$asesorElegible) {
                $encabezado = "El usuario {$nombreAsesor} ya no es elegible como asesor " .
                    "(desactivado/eliminado, o sin rol/oficina válida).";
            } elseif ($huboMotivoOficina) {
                $encabezado = "El usuario {$nombreAsesor} se cambió de oficina.";
            } elseif (!empty($removidos)) {
                $encabezado = "Cambió la disponibilidad de líder(es) evaluados por {$nombreAsesor}.";
            } else {
                $encabezado = "El usuario {$nombreAsesor} fue agregado/reactivado como asesor.";
            }

            $this->log(
                'updated',
                'User',
                $asesorId,
                $nombreAsesor,
                $huboContestadaBorrada ? 'warning' : 'success',
                $encabezado . ' ' . implode('; ', $partes) . '.'
            );
        }
    }

    /**
     * Elimina (soft-delete) las filas de asesores_por_evaluar indicadas por id,
     * y en cascada elimina (soft-delete) la encuesta EncuestaLiderazgo asociada
     * (si existe) junto con sus respuestas. Solo toca lo indicado.
     *
     * @return array<string,bool> [filaId => tenía encuesta ya contestada/parcial (true/false)]
     */
    private function eliminarFilasPorEvaluarPorIds(PDO $pdo, array $filaIds): array
    {
        if (empty($filaIds)) {
            return [];
        }

        $ph = implode(',', array_fill(0, count($filaIds), '?'));
        $sql = "SELECT id, encuesta_liderazgo_id as encuestaId
                FROM encuesta_liderazgo_asesores_por_evaluar
                WHERE id IN ($ph)";
        $sth = $pdo->prepare($sql);
        $sth->execute($filaIds);

        $detalle = [];
        $encuestaIds = [];
        foreach ($sth->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $tieneEncuesta = !empty($f['encuestaId']);
            $detalle[$f['id']] = $tieneEncuesta;
            if ($tieneEncuesta) {
                $encuestaIds[] = $f['encuestaId'];
            }
        }

        if (!empty($encuestaIds)) {
            $phE = implode(',', array_fill(0, count($encuestaIds), '?'));
            $pdo->prepare("UPDATE encuesta_liderazgo_respuesta SET deleted = 1
                            WHERE encuesta_liderazgo_id IN ($phE) AND deleted = 0")
                ->execute($encuestaIds);
            $pdo->prepare("UPDATE encuesta_liderazgo SET deleted = 1
                            WHERE id IN ($phE) AND deleted = 0")
                ->execute($encuestaIds);
        }

        $pdo->prepare("UPDATE encuesta_liderazgo_asesores_por_evaluar SET deleted = 1 WHERE id IN ($ph)")
            ->execute($filaIds);

        return $detalle;
    }

    /**
     * Inserta en lote (chunks de 500) nuevas filas 'sin_evaluar' de
     * asesores_por_evaluar. $filas: [[id, periodoId, liderId, asesorId], ...]
     */
    private function insertarFilasPorEvaluar(PDO $pdo, array $filas): void
    {
        foreach (array_chunk($filas, 500) as $chunk) {
            $placeholdersSql = [];
            $params = [];
            foreach ($chunk as $fila) {
                $placeholdersSql[] = "(?, 0, NULL, ?, ?, ?, 'sin_evaluar')";
                $params[] = $fila[0];
                $params[] = $fila[1];
                $params[] = $fila[2];
                $params[] = $fila[3];
            }

            $sql = "INSERT INTO encuesta_liderazgo_asesores_por_evaluar
                    (id, deleted, name, encuesta_liderazgo_encuesta_id, asesor_encuestado_id, asesor_asignado_id, evaluado)
                    VALUES " . implode(', ', $placeholdersSql);
            $pdo->prepare($sql)->execute($params);
        }
    }
}
