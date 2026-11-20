// client/custom/modules/encuesta-de-liderazgo/src/views/landing.js
define('encuesta-de-liderazgo:views/landing', ['view'], function (View) {

    return View.extend({

        template: 'encuesta-de-liderazgo:landing',

        events: {
            'click [data-action="crearEditarPeriodo"]': function () {
                var url = '#Liderazgo/periodo';
                if (this.periodoActivo && this.periodoId) {
                    url += '?periodoId=' + encodeURIComponent(this.periodoId);
                }
                this.getRouter().navigate(url, {trigger: true});
            },
            'click [data-action="aperturaEspecial"]': function () {
                this.getRouter().navigate('#Liderazgo/apertura-especial', {trigger: true});
            },
            'click [data-action="contestarEncuesta"]': function () {
                this.getRouter().navigate('#Liderazgo/encuesta', {trigger: true});
            },
            'click [data-action="verReportes"]': function () {
                this.getRouter().navigate('#Liderazgo/reportes', {trigger: true});
            },
            'click [data-action="verPendientes"]': function () {
                this.getRouter().navigate('#Liderazgo/pendientes', {trigger: true});
            }
        },

        setup: function () {
            var user = this.getUser();

            this.esCasaNacional = false;
            this.esAsesor = false;
            this.puedeVerReportes = false;
            this.puedeVerPendientes = false;
            this.periodoActivo = false;
            this.periodoId = null;
            this.especialesActivosTotal = 0;
            this.especialUsuario = null;
            this.fechaInicioDisplay = null;
            this.fechaFinDisplay = null;

            this.wait(true);

            this.getModelFactory().create('User', function (userModel) {
                userModel.id = user.id;
                userModel.fetch({relations: {roles: true}}).then(function () {
                    var roles = Object.values(userModel.get('rolesNames') || {}).map(function (r) {
                        return r.toLowerCase();
                    });

                    this.esCasaNacional = roles.includes('casa nacional');
                    this.esAsesor = roles.includes('asesor');
                    this.puedeVerReportes = user.isAdmin() || ['gerente', 'director', 'coordinador', 'casa nacional']
                        .some(function (r) { return roles.includes(r); });
                    this.puedeVerPendientes = user.isAdmin() || this.esCasaNacional ||
                        ['gerente', 'director', 'coordinador'].some(function (r) { return roles.includes(r); });

                    this.verificarPeriodoActivo();
                }.bind(this));
            }.bind(this));
        },

        // El periodo activo lo resuelve el servidor (misma fecha y misma regla que el resto del módulo).
        verificarPeriodoActivo: function () {
            Espo.Ajax.getRequest('EncuestaLiderazgoPeriodoEspecial/action/estado').then(function (resp) {
                if (!resp || !resp.success) {
                    this.verificarPeriodoActivoLegacy();
                    return;
                }

                var regular = resp.periodoRegular;
                this.periodoActivo = !!regular;

                if (regular) {
                    this.periodoId = regular.id;
                    this.fechaInicioDisplay = this.getDateTime().toDisplayDate(regular.fechaInicio);
                    this.fechaFinDisplay = this.getDateTime().toDisplayDate(regular.fechaFin);
                }

                this.especialesActivosTotal = (resp.especialesActivos || []).length;

                // Apertura especial vigente en la oficina del usuario (solo si no hay periodo regular).
                var efectivo = resp.periodoEfectivo;
                if (efectivo && efectivo.tipo === 'especial') {
                    this.especialUsuario = efectivo;
                }
                this.wait(false);
            }.bind(this)).catch(function () {
                this.verificarPeriodoActivoLegacy();
            }.bind(this));
        },

        verificarPeriodoActivoLegacy: function () {
            this.getCollectionFactory().create('EncuestaLiderazgoEncuesta', function (collection) {
                collection.fetch({
                    data: {
                        maxSize: 1,
                        orderBy: 'fechaInicio',
                        order: 'desc'
                    }
                }).then(function () {
                    if (collection.total > 0) {
                        var periodo = collection.at(0);
                        var fechaInicio = periodo.get('fechaInicio');
                        var fechaFin = periodo.get('fechaFin');

                        if (fechaInicio && fechaFin) {
                            var hoy = new Date().toISOString().split('T')[0];
                            this.periodoActivo = (hoy >= fechaInicio && hoy <= fechaFin);

                            if (this.periodoActivo) {
                                this.periodoId = periodo.id;
                                this.fechaInicioDisplay = this.getDateTime().toDisplayDate(fechaInicio);
                                this.fechaFinDisplay = this.getDateTime().toDisplayDate(fechaFin);
                            }
                        }
                    }

                    this.wait(false);
                }.bind(this)).catch(function () {
                    this.wait(false);
                }.bind(this));
            }.bind(this));
        },

        data: function () {
            return {
                esCasaNacional: this.esCasaNacional,
                esAsesor: this.esAsesor,
                puedeVerReportes: this.puedeVerReportes,
                puedeVerPendientes: this.puedeVerPendientes,
                periodoActivo: this.periodoActivo,
                puedeAbrirEspecial: this.esCasaNacional && !this.periodoActivo,
                puedeContestarEspecial: this.esAsesor && !this.periodoActivo && !!this.especialUsuario,
                especialFinDisplay: this.especialUsuario ? this.getDateTime().toDisplayDate(this.especialUsuario.fechaFin) : null,
                hayAperturasActivas: this.esCasaNacional && !this.periodoActivo && this.especialesActivosTotal > 0,
                especialesActivosTotal: this.especialesActivosTotal,
                fechaInicioDisplay: this.fechaInicioDisplay,
                fechaFinDisplay: this.fechaFinDisplay
            };
        }

    });
});
