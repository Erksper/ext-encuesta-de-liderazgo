<?php

namespace Espo\Modules\EncuestaDeLiderazgo\Controllers;

use Espo\Core\Controllers\Record;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Modules\EncuestaDeLiderazgo\Classes\AperturaEspecial;
use Espo\Modules\EncuestaDeLiderazgo\Classes\PeriodoResolver;

class EncuestaLiderazgoPeriodoEspecial extends Record
{
    protected function checkAccess(): bool
    {
        return $this->getUser()->isAdmin() || $this->getUser()->isRegular();
    }

    private function _resolver(): PeriodoResolver
    {
        return new PeriodoResolver($this->getEntityManager()->getPDO());
    }

    private function _exigirCasaNacional(): void
    {
        $user = $this->getUser();
        if (!$this->_resolver()->esCasaNacional($user->get('id'), $user->isAdmin())) {
            throw new Forbidden('Solo Casa Nacional puede gestionar aperturas especiales.');
        }
    }

    private function _responderError(\Throwable $e): array
    {
        return ['success' => false, 'error' => $e->getMessage()];
    }

    // =========================================================
    //  GET: Estado actual de periodos (regular / especiales)
    //  Lo usan la landing y la página de apertura especial.
    //  Casa Nacional ve todas las aperturas vigentes; el resto
    //  solo las de su(s) oficina(s).
    // =========================================================
    public function getActionEstado($params, $data, $request)
    {
        try {
            $user = $this->getUser();
            $userId = $user->get('id');
            $resolver = $this->_resolver();

            $esCasaNacional = $resolver->esCasaNacional($userId, $user->isAdmin());
            $regular = $resolver->getPeriodoRegularActivo();

            $especiales = $esCasaNacional
                ? $resolver->getEspecialesActivos()
                : $resolver->getEspecialesActivosDeUsuario($userId);

            return [
                'success' => true,
                'esCasaNacional' => $esCasaNacional,
                'hayPeriodoRegularActivo' => $regular !== null,
                'periodoRegular' => $regular,
                'especialesActivos' => $especiales,
                'periodoEfectivo' => $resolver->getPeriodoEfectivoParaUsuario($userId),
                'puedeAbrirEspecial' => $esCasaNacional && $regular === null,
            ];
        } catch (\Throwable $e) {
            return $this->_responderError($e);
        }
    }

    // =========================================================
    //  GET: Datos de la página de apertura (solo Casa Nacional)
    // =========================================================
    public function getActionDatosApertura($params, $data, $request)
    {
        try {
            $this->_exigirCasaNacional();
            $servicio = new AperturaEspecial($this->getEntityManager());
            return ['success' => true] + $servicio->getDatosApertura();
        } catch (\Throwable $e) {
            return $this->_responderError($e);
        }
    }

    // =========================================================
    //  GET: Vista previa del borrado (para el modal de confirmación)
    //  periodoId + teamIds (separados por coma)
    // =========================================================
    public function getActionPreviewApertura($params, $data, $request)
    {
        try {
            $this->_exigirCasaNacional();

            $periodoId = (string) $request->get('periodoId');
            $teamIds = array_filter(explode(',', (string) $request->get('teamIds')));
            if ($periodoId === '') {
                throw new BadRequest('Debe indicar el periodo a reabrir.');
            }

            $servicio = new AperturaEspecial($this->getEntityManager());
            return ['success' => true] + $servicio->preview($periodoId, $teamIds);
        } catch (\Throwable $e) {
            return $this->_responderError($e);
        }
    }

    // =========================================================
    //  POST: Abrir oficinas. Las que ya tienen una apertura activa
    //  se omiten (no frena el resto). Requiere confirmado = true.
    // =========================================================
    public function postActionAbrir($params, $data, $request)
    {
        @set_time_limit(0);

        try {
            $this->_exigirCasaNacional();

            if (empty($data->confirmado)) {
                throw new BadRequest('Falta la confirmación del borrado de encuestas.');
            }

            $periodoId = (string) ($data->periodoId ?? '');
            $fechaFin = (string) ($data->fechaFin ?? '');
            $teamIds = is_array($data->teamIds ?? null) ? $data->teamIds : [];
            if ($periodoId === '' || $fechaFin === '') {
                throw new BadRequest('Debe indicar el periodo y la fecha de fin.');
            }

            $servicio = new AperturaEspecial($this->getEntityManager());
            $resultado = $servicio->abrir($periodoId, $fechaFin, $teamIds, $this->getUser()->get('id'));

            return ['success' => true] + $resultado;
        } catch (\Throwable $e) {
            return $this->_responderError($e);
        }
    }

    // =========================================================
    //  POST: Cancelar aperturas activas (ids de oficina abierta)
    // =========================================================
    public function postActionCancelar($params, $data, $request)
    {
        try {
            $this->_exigirCasaNacional();
            $ids = is_array($data->ids ?? null) ? $data->ids : [];

            $servicio = new AperturaEspecial($this->getEntityManager());
            $cantidad = $servicio->cancelar($ids, 'Cancelada manualmente por ' . $this->getUser()->get('userName'));

            return ['success' => true, 'canceladas' => $cantidad];
        } catch (\Throwable $e) {
            return $this->_responderError($e);
        }
    }

    // =========================================================
    //  POST: Acortar la fecha de fin de aperturas activas
    // =========================================================
    public function postActionAcortar($params, $data, $request)
    {
        try {
            $this->_exigirCasaNacional();
            $ids = is_array($data->ids ?? null) ? $data->ids : [];
            $fechaFin = (string) ($data->fechaFin ?? '');

            $servicio = new AperturaEspecial($this->getEntityManager());
            $cantidad = $servicio->acortar($ids, $fechaFin);

            return ['success' => true, 'actualizadas' => $cantidad];
        } catch (\Throwable $e) {
            return $this->_responderError($e);
        }
    }
}
