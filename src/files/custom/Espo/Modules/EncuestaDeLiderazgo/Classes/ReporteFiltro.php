<?php

namespace Espo\Modules\EncuestaDeLiderazgo\Classes;

/**
 * Lógica compartida de los reportes de liderazgo:
 *  - Quién puede ver reportes y con qué alcance (por rol).
 *  - CLA -> oficinas (vía team_user, igual que getOficinasByCLA de ext-ave).
 *  - Construcción del WHERE de encuesta_liderazgo según los filtros.
 *
 * Los CLA son teams con id "CLAnn"; las oficinas son teams con id numérico.
 * Las encuestas NO guardan el CLA de forma confiable, por eso el filtro por
 * CLA se resuelve como "oficina_team_id IN (oficinas de ese CLA)".
 *
 * Alcance:
 *  - Admin / Casa Nacional: todo.
 *  - Gerente / Director / Coordinador: Territorio Nacional, todos los CLA
 *    (agregados) y SOLO su propia oficina. No pueden ver otras oficinas
 *    individualmente ni los usuarios de otras oficinas.
 *  - Cualquier otro rol: sin acceso.
 */
class ReporteFiltro
{
    /** @var \PDO */
    private $pdo;

    private $user;

    private $roles = null;

    private $oficinasPropias = null;

    public function __construct($pdo, $user)
    {
        $this->pdo = $pdo;
        $this->user = $user;
    }

    // ─────────────────────────── Roles ───────────────────────────

    private function roles(): array
    {
        if ($this->roles === null) {
            $sth = $this->pdo->prepare(
                "SELECT LOWER(TRIM(r.name)) FROM role_user ru
                 INNER JOIN role r ON ru.role_id = r.id AND r.deleted = 0
                 WHERE ru.user_id = ? AND ru.deleted = 0"
            );
            $sth->execute([$this->user->get('id')]);
            $this->roles = $sth->fetchAll(\PDO::FETCH_COLUMN) ?: [];
        }
        return $this->roles;
    }

    /** Admin o Casa Nacional: ven todo. */
    public function esCompleto(): bool
    {
        return $this->user->isAdmin() || in_array('casa nacional', $this->roles(), true);
    }

    /** Gerente / Director / Coordinador (alcance limitado). */
    public function esGestion(): bool
    {
        foreach (['gerente', 'director', 'coordinador'] as $rol) {
            if (in_array($rol, $this->roles(), true)) {
                return true;
            }
        }
        return false;
    }

    public function puedeVerReportes(): bool
    {
        return $this->esCompleto() || $this->esGestion();
    }

    /** Oficina(s) del usuario actual (team numérico, no CLA, no "venezuela"). */
    public function oficinasPropias(): array
    {
        if ($this->oficinasPropias === null) {
            $sth = $this->pdo->prepare(
                "SELECT DISTINCT t.id FROM team_user tu
                 INNER JOIN team t ON t.id = tu.team_id AND t.deleted = 0
                 WHERE tu.user_id = ? AND tu.deleted = 0
                   AND t.id NOT LIKE 'CLA%'
                   AND LOWER(t.name) NOT LIKE '%venezuela%'"
            );
            $sth->execute([$this->user->get('id')]);
            $this->oficinasPropias = $sth->fetchAll(\PDO::FETCH_COLUMN) ?: [];
        }
        return $this->oficinasPropias;
    }

    public function puedeVerOficina(string $oficinaId): bool
    {
        return $this->esCompleto() || in_array($oficinaId, $this->oficinasPropias(), true);
    }

    // ─────────────────────── CLA / oficinas ───────────────────────

    /** Todos los CLA (sin CLA0, que es Territorio Nacional), ordenados por número. */
    public function clas(): array
    {
        $sth = $this->pdo->query(
            "SELECT t.id, TRIM(t.name) AS name FROM team t
             WHERE t.deleted = 0 AND t.id REGEXP '^CLA[0-9]+$' AND t.id != 'CLA0'"
        );
        $rows = $sth->fetchAll(\PDO::FETCH_ASSOC);
        usort($rows, function ($a, $b) {
            return (int) preg_replace('/\D/', '', $a['id']) <=> (int) preg_replace('/\D/', '', $b['id']);
        });
        return array_map(function ($r) {
            return ['id' => $r['id'], 'name' => $r['name'] !== '' ? $r['name'] : $r['id']];
        }, $rows);
    }

    /**
     * Oficinas de un CLA: teams (no CLA) de los usuarios activos que
     * pertenecen al team del CLA. Misma lógica que getOficinasByCLA (ext-ave).
     */
    public function oficinasDeCla(string $claId): array
    {
        $sth = $this->pdo->prepare(
            "SELECT DISTINCT t.id, TRIM(t.name) AS name
             FROM team_user tu
             INNER JOIN team t ON tu.team_id = t.id
             WHERE tu.user_id IN (
                 SELECT u.id FROM team_user tu2
                 INNER JOIN `user` u ON tu2.user_id = u.id
                 WHERE tu2.team_id = ? AND tu2.deleted = 0
                   AND u.deleted = 0 AND u.is_active = 1
             )
             AND tu.deleted = 0 AND t.deleted = 0
             AND t.id NOT LIKE 'CLA%'
             AND TRIM(t.name) != ''
             AND LOWER(t.name) NOT LIKE '%venezuela%'
             ORDER BY name ASC"
        );
        $sth->execute([$claId]);
        return $sth->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /** Oficinas de un CLA que este usuario puede elegir individualmente. */
    public function oficinasVisiblesDeCla(string $claId): array
    {
        $oficinas = $this->oficinasDeCla($claId);
        if ($this->esCompleto()) {
            return $oficinas;
        }
        $propias = $this->oficinasPropias();
        return array_values(array_filter($oficinas, function ($o) use ($propias) {
            return in_array($o['id'], $propias, true);
        }));
    }

    // ───────────────────── Años disponibles ─────────────────────

    /**
     * Años para el selector de reportes, tomados de los periodos
     * (encuesta_liderazgo_encuesta) que ya terminaron. Un periodo que cruza
     * de año aporta ambos años. El periodo abierto no se incluye porque sus
     * datos no se muestran hasta que se cierre.
     */
    public function anios(): array
    {
        $sth = $this->pdo->query(
            "SELECT YEAR(fecha_inicio) AS anio FROM encuesta_liderazgo_encuesta
             WHERE deleted = 0 AND fecha_inicio IS NOT NULL AND fecha_fin < CURDATE()
             UNION
             SELECT YEAR(fecha_fin) AS anio FROM encuesta_liderazgo_encuesta
             WHERE deleted = 0 AND fecha_fin IS NOT NULL AND fecha_fin < CURDATE()
             ORDER BY anio DESC"
        );
        return array_map('intval', $sth->fetchAll(\PDO::FETCH_COLUMN) ?: []);
    }

    // ───────────────────── Periodo / año / usuarios ─────────────────────

    /** Id del periodo abierto (sus datos no se ven en reportes hasta cerrarse). */
    private function periodoActivoId()
    {
        $sth = $this->pdo->query(
            "SELECT id FROM encuesta_liderazgo_encuesta
             WHERE deleted = 0 AND fecha_inicio <= CURDATE() AND fecha_fin >= CURDATE()
             ORDER BY fecha_inicio DESC LIMIT 1"
        );
        return $sth->fetchColumn() ?: null;
    }

    /**
     * Líderes activos de una oficina con al menos una evaluación en el año
     * (y fuera del periodo abierto). Excluye nombres con "por la casa".
     */
    public function usuariosDeOficina(string $oficinaId, $anio): array
    {
        $cond = ['el.deleted = 0', 'el.usuario_evaluado_id = u.id', 'el.oficina_team_id = ?'];
        $args = [$oficinaId];

        list($condOcultar, $argsOcultar) = (new PeriodoResolver($this->pdo))->condicionesOcultarEnReportes('el');
        foreach ($condOcultar as $c) {
            $cond[] = $c;
        }
        $args = array_merge($args, $argsOcultar);
        if ($anio) {
            $cond[] = 'el.fecha BETWEEN ? AND ?';
            $args[] = $anio . '-01-01';
            $args[] = $anio . '-12-31';
        }

        $sql = "SELECT u.id, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS name
                FROM `user` u
                WHERE u.deleted = 0 AND u.is_active = 1
                  AND EXISTS (
                      SELECT 1 FROM team_user tu
                      WHERE tu.user_id = u.id AND tu.team_id = ? AND tu.deleted = 0
                  )
                  AND EXISTS (
                      SELECT 1 FROM encuesta_liderazgo el WHERE " . implode(' AND ', $cond) . "
                  )
                  AND LOWER(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) NOT LIKE '%por la casa%'
                ORDER BY name ASC";
        $sth = $this->pdo->prepare($sql);
        $sth->execute(array_merge([$oficinaId], $args));
        return $sth->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    // ─────────────────────── WHERE de los reportes ───────────────────────

    /**
     * Devuelve ['where' => [...], 'args' => [...]] sobre el alias "el"
     * (encuesta_liderazgo), o ['error' => '...'] si el usuario pide algo
     * fuera de su alcance.
     */
    public function construir($anio, $cla, $oficina, $usuario): array
    {
        $where = ['el.deleted = 0'];
        $args = [];

        list($condOcultar, $argsOcultar) = (new PeriodoResolver($this->pdo))->condicionesOcultarEnReportes('el');
        foreach ($condOcultar as $c) {
            $where[] = $c;
        }
        $args = array_merge($args, $argsOcultar);

        if ($anio) {
            $where[] = 'el.fecha BETWEEN ? AND ?';
            $args[] = $anio . '-01-01';
            $args[] = $anio . '-12-31';
        }

        $hayCla = $cla && $cla !== 'CLA0';

        // Alcance: Gerente/Director/Coordinador solo pueden individualizar su oficina.
        if (!$this->esCompleto()) {
            $propias = $this->oficinasPropias();
            if ($oficina && $hayCla && !in_array($oficina, $propias, true)) {
                return ['error' => 'No tiene permisos para ver los reportes de esa oficina.'];
            }
            if ($usuario) {
                if (empty($propias)) {
                    return ['error' => 'No tiene permisos para ver los reportes de ese usuario.'];
                }
                $where[] = 'el.oficina_team_id IN (' . implode(',', array_fill(0, count($propias), '?')) . ')';
                foreach ($propias as $id) {
                    $args[] = $id;
                }
            }
        }

        if ($hayCla) {
            if ($oficina) {
                $where[] = 'el.oficina_team_id = ?';
                $args[] = $oficina;
            } else {
                $ids = array_column($this->oficinasDeCla($cla), 'id');
                if (empty($ids)) {
                    $where[] = '1 = 0';
                } else {
                    $where[] = 'el.oficina_team_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                    foreach ($ids as $id) {
                        $args[] = $id;
                    }
                }
            }
        }

        if ($usuario) {
            $where[] = 'el.usuario_evaluado_id = ?';
            $args[] = $usuario;
        }

        return ['where' => $where, 'args' => $args];
    }
}
