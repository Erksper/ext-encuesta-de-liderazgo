<link rel="stylesheet" type="text/css" href="client/custom/modules/encuesta-de-liderazgo/res/css/el-landing.css">
<link rel="stylesheet" type="text/css" href="client/custom/modules/encuesta-de-liderazgo/res/css/el-periodo.css">
<link rel="stylesheet" type="text/css" href="client/custom/modules/encuesta-de-liderazgo/res/css/el-apertura.css">

<div class="el-page-header notranslate" translate="no">
    <div class="el-header-icon">
        <i class="fas fa-door-open"></i>
    </div>
    <div>
        <h2 class="el-page-title">Apertura Especial de Encuesta</h2>
        <p class="el-page-sub">Reabre un periodo cerrado para las oficinas que elijas</p>
    </div>
</div>

<div class="record-container notranslate" translate="no">
    <div class="row">
        <div class="col-md-10 col-md-offset-1">

            <div class="el-main-card">
                <div class="el-main-card-body">
                    <div class="el-periodo-fechas">
                        <div class="el-periodo-fecha-group">
                            <label for="el-ap-periodo">Periodo a reabrir</label>
                            <select id="el-ap-periodo" class="el-ap-select"></select>
                        </div>
                        <div class="el-periodo-fecha-group">
                            <label for="el-ap-fecha-fin">Abierto hasta (inclusive)</label>
                            <input type="date" id="el-ap-fecha-fin">
                        </div>
                    </div>
                    <div class="el-ap-chips">
                        <span class="el-ap-chips-label">La apertura empieza hoy. Duración rápida:</span>
                        <button type="button" class="el-ap-chip" data-dias="7">7 días</button>
                        <button type="button" class="el-ap-chip" data-dias="15">15 días</button>
                        <button type="button" class="el-ap-chip" data-dias="30">30 días</button>
                    </div>
                    <div class="el-ap-aviso">
                        <i class="fas fa-exclamation-triangle"></i>
                        Al activar, se borran todas las encuestas (completas e incompletas) del periodo elegido en cada
                        oficina seleccionada y todos sus asesores deberán contestarlas de nuevo.
                    </div>
                </div>
            </div>

            <div class="el-main-card">
                <div class="el-main-card-body">
                    <h4 style="margin-top:0;">
                        <i class="fas fa-building" style="color: var(--el-color-primary);"></i> Oficinas
                    </h4>
                    <div class="el-lideres-toolbar">
                        <input type="text" class="el-lideres-buscador" id="el-ap-buscador" placeholder="Buscar oficina...">
                        <span>
                            <button type="button" class="el-ap-chip" data-action="selVisibles">Seleccionar visibles</button>
                            <button type="button" class="el-ap-chip" data-action="limpiarSel">Limpiar</button>
                            <span class="el-lideres-contador" id="el-ap-contador">0 seleccionadas</span>
                        </span>
                    </div>
                    <div class="el-lideres-tabla-wrap">
                        <table class="el-lideres-tabla">
                            <thead>
                                <tr>
                                    <th class="el-check-col"></th>
                                    <th>Oficina</th>
                                    <th>Líderes</th>
                                    <th>Asesores</th>
                                    <th>Estado</th>
                                </tr>
                            </thead>
                            <tbody id="el-ap-tbody">
                                <tr><td colspan="5" style="text-align:center; padding:30px;">
                                    <i class="fas fa-spinner fa-spin"></i> Cargando oficinas...
                                </td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="el-periodo-acciones">
                        <a href="#Liderazgo" class="el-btn" style="width:auto; padding:10px 24px;">
                            <i class="fas fa-arrow-left"></i> Volver
                        </a>
                        <button class="el-btn" style="width:auto; padding:10px 24px;" data-action="revisarApertura">
                            <i class="fas fa-door-open"></i> Activar apertura especial
                        </button>
                    </div>
                </div>
            </div>

            <div class="el-main-card">
                <div class="el-main-card-body">
                    <h4 style="margin-top:0;">
                        <i class="fas fa-clock" style="color: var(--el-color-primary);"></i> Aperturas activas
                    </h4>
                    <div class="el-lideres-tabla-wrap">
                        <table class="el-lideres-tabla">
                            <thead>
                                <tr>
                                    <th>Oficina</th>
                                    <th>Periodo</th>
                                    <th>Hasta</th>
                                    <th>Acortar / cancelar</th>
                                </tr>
                            </thead>
                            <tbody id="el-ap-activas"></tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<div class="el-ap-modal" id="el-ap-modal">
    <div class="el-ap-modal-box">
        <h4 style="margin-top:0;"><i class="fas fa-exclamation-triangle" style="color:#e74c3c;"></i> Confirmar apertura especial</h4>
        <p id="el-ap-modal-texto"></p>
        <div class="el-lideres-tabla-wrap" style="max-height:260px;">
            <table class="el-lideres-tabla">
                <thead>
                    <tr><th>Oficina</th><th>Completas</th><th>Incompletas</th></tr>
                </thead>
                <tbody id="el-ap-modal-tbody"></tbody>
            </table>
        </div>
        <div id="el-ap-modal-omitidas" class="el-ap-omitidas"></div>
        <label class="el-ap-confirmar">
            <input type="checkbox" id="el-ap-confirmar">
            Confirmo que las oficinas listadas son correctas y que se eliminarán todas sus encuestas del periodo.
        </label>
        <div class="el-periodo-acciones">
            <button class="el-btn el-btn-pagina-inactiva" style="width:auto; padding:10px 24px;" data-action="cerrarModal">Cancelar</button>
            <button class="el-btn" style="width:auto; padding:10px 24px;" id="el-ap-confirmar-btn" data-action="confirmarApertura" disabled>
                <i class="fas fa-check"></i> Sí, borrar y activar
            </button>
        </div>
    </div>
</div>
