<?php

namespace Espo\Modules\EncuestaDeLiderazgo\Controllers;

use Espo\Core\Controllers\Record;

class EncuestaLiderazgoCategoria extends Record
{
    protected function checkAccess(): bool
    {
        return $this->getUser()->isAdmin() || $this->getUser()->isRegular();
    }

    // =========================================================
    //  GET: Detalle agregado de una categoría (gauge general +
    //  tabla por pregunta), con los mismos filtros del dashboard.
    //  Reemplaza la descarga masiva de encuestas + respuestas.
    // =========================================================
    private function _puedeVerReportes(): bool
    {
        if ($this->getUser()->isAdmin()) {
            return true;
        }

        $pdo = $this->getEntityManager()->getPDO();
        $sql = "SELECT COUNT(*) FROM role_user ru
                INNER JOIN role r ON ru.role_id = r.id AND r.deleted = 0
                WHERE ru.user_id = ? AND ru.deleted = 0
                  AND LOWER(r.name) IN ('gerente', 'director', 'coordinador', 'casa nacional')";
        $sth = $pdo->prepare($sql);
        $sth->execute([$this->getUser()->get('id')]);
        return (int) $sth->fetchColumn() > 0;
    }

    public function getActionGetDetalleCategoria($params, $data, $request)
    {
        try {
            if (!$this->_puedeVerReportes()) {
                return ['success' => false, 'error' => 'No tiene permisos para ver los reportes.'];
            }

            $categoriaId = $request->get('categoriaId');
            if (!$categoriaId) {
                return ['success' => false, 'error' => 'No se indicó la categoría.'];
            }

            $anio = $request->get('anio');
            $cla = $request->get('cla');
            $oficina = $request->get('oficina');
            $usuario = $request->get('usuario');

            $pdo = $this->getEntityManager()->getPDO();

            $where = ['el.deleted = 0'];
            $args = [];

            // ── Mismo criterio que el dashboard: el periodo abierto no se ve
            // en reportes hasta que se cierre. ──
            $sqlPeriodoActivo = "SELECT id FROM encuesta_liderazgo_encuesta
                                 WHERE deleted = 0 AND fecha_inicio <= CURDATE() AND fecha_fin >= CURDATE()
                                 ORDER BY fecha_inicio DESC LIMIT 1";
            $periodoActivoId = $pdo->query($sqlPeriodoActivo)->fetchColumn();
            if ($periodoActivoId) {
                $where[] = '(el.periodo_encuesta_id IS NULL OR el.periodo_encuesta_id != ?)';
                $args[] = $periodoActivoId;
            }

            if ($anio) {
                $where[] = 'el.fecha BETWEEN ? AND ?';
                $args[] = $anio . '-01-01';
                $args[] = $anio . '-12-31';
            }
            if ($cla && $cla !== 'CLA0') {
                $this->_filtroEquipo($cla, 'cla_team_id', $where, $args);
            }
            if ($oficina && $cla && $cla !== 'CLA0') {
                $this->_filtroEquipo($oficina, 'oficina_team_id', $where, $args);
            }
            if ($usuario) {
                $where[] = 'el.usuario_evaluado_id = ?';
                $args[] = $usuario;
            }

            $whereSql = implode(' AND ', $where);

            // ── Distribución por pregunta de esta categoría ──
            $sql = "SELECT p.id as preguntaId, p.pregunta as preguntaTexto, p.orden as preguntaOrden,
                        r.seleccion as seleccion, COUNT(*) as cnt
                    FROM encuesta_liderazgo_respuesta r
                    INNER JOIN encuesta_liderazgo_pregunta p ON p.id = r.pregunta_id AND p.deleted = 0
                    INNER JOIN encuesta_liderazgo el ON el.id = r.encuesta_liderazgo_id
                    WHERE r.deleted = 0 AND r.seleccion IS NOT NULL AND r.seleccion != ''
                      AND p.categoria_liderazgo_id = ?
                      AND $whereSql
                    GROUP BY p.id, p.pregunta, p.orden, r.seleccion";
            $sth = $pdo->prepare($sql);
            $sth->execute(array_merge([$categoriaId], $args));
            $rows = $sth->fetchAll(\PDO::FETCH_ASSOC);

            if (empty($rows)) {
                return [
                    'success' => true,
                    'totalRespuestas' => 0,
                    'distribucionGeneral' => ['4' => 0, '3' => 0, '2' => 0, '1' => 0],
                    'preguntas' => [],
                ];
            }

            $preguntasPorId = [];
            $distribucionGeneral = ['4' => 0, '3' => 0, '2' => 0, '1' => 0];

            foreach ($rows as $row) {
                $pid = $row['preguntaId'];
                if (!isset($preguntasPorId[$pid])) {
                    $preguntasPorId[$pid] = [
                        'id' => $pid,
                        'texto' => $row['preguntaTexto'],
                        'orden' => (int) $row['preguntaOrden'],
                        'distribucion' => ['4' => 0, '3' => 0, '2' => 0, '1' => 0],
                        'total' => 0,
                    ];
                }

                $sel = (string) $row['seleccion'];
                $cnt = (int) $row['cnt'];

                if (isset($preguntasPorId[$pid]['distribucion'][$sel])) {
                    $preguntasPorId[$pid]['distribucion'][$sel] += $cnt;
                    $preguntasPorId[$pid]['total'] += $cnt;
                    $distribucionGeneral[$sel] += $cnt;
                }
            }

            $preguntas = array_values($preguntasPorId);
            usort($preguntas, function ($a, $b) { return $a['orden'] <=> $b['orden']; });

            $totalRespuestas = array_sum($distribucionGeneral);

            return [
                'success' => true,
                'totalRespuestas' => $totalRespuestas,
                'distribucionGeneral' => $distribucionGeneral,
                'preguntas' => $preguntas,
            ];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Filtro por equipo (CLA u oficina) del líder evaluado. Usa su pertenencia
     * actual al equipo (team_user), y también acepta el valor guardado en la
     * encuesta (encuestas cargadas por CSV), así que no depende de que
     * cla_team_id / oficina_team_id estén llenos.
     */
    private function _filtroEquipo(string $teamId, string $columna, array &$where, array &$args): void
    {
        $where[] = "(el.$columna = ? OR EXISTS (SELECT 1 FROM team_user tu
                     WHERE tu.user_id = el.usuario_evaluado_id AND tu.deleted = 0 AND tu.team_id = ?))";
        $args[] = $teamId;
        $args[] = $teamId;
    }
}
