<?php

namespace Espo\Modules\EncuestaDeLiderazgo\Classes;

use PDO;
use RuntimeException;

/**
 * Punto único para saber qué está "abierto" en el módulo:
 *  - periodo regular activo (fecha_inicio <= hoy <= fecha_fin)
 *  - aperturas especiales activas por oficina (estado = 'activo' y dentro de su rango)
 *  - qué periodo puede contestar un usuario según su oficina
 *
 * Tabla de aperturas especiales: encuesta_liderazgo_periodo_especial_oficina
 * (una fila por oficina abierta; el periodo original va en encuesta_liderazgo_encuesta_id).
 */
class PeriodoResolver
{
    public const LOCK_NAME = 'encuesta_liderazgo_periodo_especial';

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // =========================================================
    //  Roles / oficinas
    // =========================================================

    public function esCasaNacional(string $userId, bool $esAdmin = false): bool
    {
        if ($esAdmin) {
            return true;
        }

        $sth = $this->pdo->prepare(
            "SELECT COUNT(*) FROM role_user ru
             INNER JOIN role r ON ru.role_id = r.id AND r.deleted = 0
             WHERE ru.user_id = ? AND ru.deleted = 0 AND LOWER(r.name) = 'casa nacional'"
        );
        $sth->execute([$userId]);
        return (int) $sth->fetchColumn() > 0;
    }

    /**
     * Teams del usuario que son oficinas (excluye CLAnn y 'venezuela').
     * @return array<int, array{teamId:string, teamName:string}>
     */
    public function getOficinasDeUsuario(string $userId): array
    {
        $sth = $this->pdo->prepare(
            "SELECT t.id AS teamId, t.name AS teamName
             FROM team_user tu
             INNER JOIN team t ON tu.team_id = t.id AND t.deleted = 0
             WHERE tu.user_id = ? AND tu.deleted = 0"
        );
        $sth->execute([$userId]);

        $oficinas = [];
        while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
            $esCLA = preg_match('/^CLA\d+$/i', $row['teamId']);
            $esVenezuela = strtolower($row['teamId']) === 'venezuela' || strtolower($row['teamName']) === 'venezuela';
            if (!$esCLA && !$esVenezuela) {
                $oficinas[] = ['teamId' => $row['teamId'], 'teamName' => $row['teamName']];
            }
        }
        return $oficinas;
    }

    // =========================================================
    //  Periodo regular
    // =========================================================

    /** @return array{id:string, name:?string, fechaInicio:string, fechaFin:string}|null */
    public function getPeriodoRegularActivo(): ?array
    {
        $sth = $this->pdo->query(
            "SELECT id, name, fecha_inicio AS fechaInicio, fecha_fin AS fechaFin
             FROM encuesta_liderazgo_encuesta
             WHERE deleted = 0 AND fecha_inicio <= CURDATE() AND fecha_fin >= CURDATE()
             ORDER BY fecha_inicio DESC LIMIT 1"
        );
        $row = $sth->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    // =========================================================
    //  Aperturas especiales
    // =========================================================

    /**
     * Aperturas especiales vigentes hoy (estado 'activo' y dentro de su rango).
     * @param string[]|null $teamIds  limitar a estas oficinas
     * @return array<int, array<string, mixed>>
     */
    public function getEspecialesActivos(?array $teamIds = null, ?string $periodoId = null): array
    {
        if ($teamIds !== null && empty($teamIds)) {
            return [];
        }

        $sql = "SELECT o.id AS id, o.periodo_especial_id AS periodoEspecialId,
                       o.encuesta_liderazgo_encuesta_id AS periodoId,
                       o.team_oficina_id AS teamId, t.name AS teamName,
                       o.fecha_inicio AS fechaInicio, o.fecha_fin AS fechaFin,
                       o.fecha_ultimo_envio_general AS fechaUltimoEnvioGeneral
                FROM encuesta_liderazgo_periodo_especial_oficina o
                LEFT JOIN team t ON t.id = o.team_oficina_id AND t.deleted = 0
                WHERE o.deleted = 0 AND o.estado = 'activo'
                  AND o.fecha_inicio <= CURDATE() AND o.fecha_fin >= CURDATE()";
        $args = [];

        if ($teamIds !== null) {
            $sql .= ' AND o.team_oficina_id IN (' . implode(',', array_fill(0, count($teamIds), '?')) . ')';
            $args = array_merge($args, array_values($teamIds));
        }
        if ($periodoId !== null) {
            $sql .= ' AND o.encuesta_liderazgo_encuesta_id = ?';
            $args[] = $periodoId;
        }
        $sql .= ' ORDER BY t.name ASC';

        $sth = $this->pdo->prepare($sql);
        $sth->execute($args);
        return $sth->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Apertura especial vigente de una oficina concreta (o null). */
    public function getEspecialActivoDeOficina(string $teamId): ?array
    {
        $lista = $this->getEspecialesActivos([$teamId]);
        return $lista[0] ?? null;
    }

    /** Aperturas especiales vigentes en las oficinas del usuario. */
    public function getEspecialesActivosDeUsuario(string $userId): array
    {
        $teamIds = array_map(function ($o) { return $o['teamId']; }, $this->getOficinasDeUsuario($userId));
        return $this->getEspecialesActivos($teamIds);
    }

    // =========================================================
    //  Periodo efectivo y permiso de responder
    // =========================================================

    /**
     * Qué periodo puede contestar hoy este usuario:
     *  - regular activo  -> tipo 'regular' (comportamiento normal)
     *  - si no, apertura especial vigente en su oficina -> tipo 'especial'
     *  - si no, null
     */
    public function getPeriodoEfectivoParaUsuario(string $userId): ?array
    {
        $regular = $this->getPeriodoRegularActivo();
        if ($regular) {
            return [
                'tipo' => 'regular',
                'periodoId' => $regular['id'],
                'fechaInicio' => $regular['fechaInicio'],
                'fechaFin' => $regular['fechaFin'],
                'periodoEspecialOficinaId' => null,
                'teamId' => null,
            ];
        }

        $especiales = $this->getEspecialesActivosDeUsuario($userId);
        if (!empty($especiales)) {
            $e = $especiales[0];
            return [
                'tipo' => 'especial',
                'periodoId' => $e['periodoId'],
                'fechaInicio' => $e['fechaInicio'],
                'fechaFin' => $e['fechaFin'],
                'periodoEspecialOficinaId' => $e['id'],
                'teamId' => $e['teamId'],
            ];
        }

        return null;
    }

    /**
     * ¿Se puede contestar/guardar en este periodo para esta oficina ahora mismo?
     * Verdadero si es el periodo regular activo, o si la oficina tiene una
     * apertura especial vigente sobre ese periodo.
     */
    public function puedeResponder(string $periodoId, ?string $teamId): bool
    {
        $regular = $this->getPeriodoRegularActivo();
        if ($regular && $regular['id'] === $periodoId) {
            return true;
        }
        if ($teamId) {
            return !empty($this->getEspecialesActivos([$teamId], $periodoId));
        }
        return false;
    }

    // =========================================================
    //  Reportes
    // =========================================================

    /**
     * Condiciones (sobre el alias de encuesta_liderazgo) para ocultar en los reportes
     * lo que todavía está abierto:
     *  - todo el periodo regular activo (como siempre), y
     *  - por cada apertura especial vigente, las encuestas de ESE periodo en ESA oficina
     *    (si la encuesta no trae oficina, se usa el líder evaluado en esa oficina).
     * Las condiciones nunca dan NULL, para no excluir filas por error.
     * @return array{0:string[], 1:array} condiciones y sus argumentos, en orden
     */
    public function condicionesOcultarEnReportes(string $alias = 'el'): array
    {
        $cond = [];
        $args = [];

        $regular = $this->getPeriodoRegularActivo();
        if ($regular) {
            $cond[] = "($alias.periodo_encuesta_id IS NULL OR $alias.periodo_encuesta_id != ?)";
            $args[] = $regular['id'];
        }

        foreach ($this->getEspecialesActivos() as $a) {
            $cond[] = "NOT ($alias.periodo_encuesta_id IS NOT NULL AND $alias.periodo_encuesta_id = ? AND (
                            COALESCE($alias.oficina_team_id, '') = ?
                            OR ($alias.oficina_team_id IS NULL AND COALESCE($alias.usuario_evaluado_id IN (
                                SELECT ae.asesor_encuestado_id FROM encuesta_liderazgo_asesores_evaluados ae
                                WHERE ae.encuesta_liderazgo_encuesta_id = ? AND ae.team_asesor_id = ? AND ae.deleted = 0
                            ), 0))
                        ))";
            array_push($args, $a['periodoId'], $a['teamId'], $a['periodoId'], $a['teamId']);
        }

        return [$cond, $args];
    }

    // =========================================================
    //  Cierre y bloqueo
    // =========================================================

    /**
     * Termina de inmediato todas las aperturas especiales activas.
     * Se usa al crear un periodo regular nuevo. Devuelve cuántas oficinas se cerraron.
     */
    public function cerrarEspecialesActivos(string $motivo): int
    {
        return (int) $this->conLock(function () use ($motivo) {
            $sth = $this->pdo->prepare(
                "UPDATE encuesta_liderazgo_periodo_especial_oficina
                 SET estado = 'cerrado', cerrado_en = NOW(), motivo_cierre = ?, modified_at = NOW()
                 WHERE deleted = 0 AND estado = 'activo'"
            );
            $sth->execute([mb_substr($motivo, 0, 255)]);
            return $sth->rowCount();
        });
    }

    /**
     * Ejecuta $fn con un bloqueo a nivel de base de datos (GET_LOCK), para que
     * dos usuarios de Casa Nacional no abran/cierren aperturas a la vez.
     * @return mixed lo que devuelva $fn
     */
    public function conLock(callable $fn, int $timeoutSegundos = 15)
    {
        $sth = $this->pdo->prepare('SELECT GET_LOCK(?, ?)');
        $sth->execute([self::LOCK_NAME, $timeoutSegundos]);
        if ((int) $sth->fetchColumn() !== 1) {
            throw new RuntimeException('Hay otra operación de apertura especial en curso. Intente de nuevo en unos segundos.');
        }

        try {
            return $fn();
        } finally {
            $rel = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $rel->execute([self::LOCK_NAME]);
        }
    }
}
