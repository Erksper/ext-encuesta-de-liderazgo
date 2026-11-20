// client/custom/modules/encuesta-de-liderazgo/src/views/apertura-especial.js
define('encuesta-de-liderazgo:views/apertura-especial', ['view'], function (View) {

    return View.extend({

        template: 'encuesta-de-liderazgo:apertura-especial',

        events: {
            'keyup #el-ap-buscador': function (e) {
                this.filtro = (e.currentTarget.value || '').toLowerCase();
                this._renderOficinas();
            },
            'change .el-ap-check': function (e) {
                var teamId = String($(e.currentTarget).data('team-id'));
                if (e.currentTarget.checked) { this.seleccion[teamId] = true; } else { delete this.seleccion[teamId]; }
                this._actualizarContador();
            },
            'click [data-dias]': function (e) {
                var d = new Date();
                d.setDate(d.getDate() + parseInt($(e.currentTarget).data('dias'), 10));
                this.$fechaFin.val(this._fmt(d));
            },
            'click [data-action="selVisibles"]': function () {
                this._oficinasVisibles().forEach(function (o) {
                    if (this._seleccionable(o)) this.seleccion[o.teamId] = true;
                }.bind(this));
                this._renderOficinas();
            },
            'click [data-action="limpiarSel"]': function () { this.seleccion = {}; this._renderOficinas(); },
            'click [data-action="revisarApertura"]': function () { this._revisarApertura(); },
            'click [data-action="cerrarModal"]': function () { this._cerrarModal(); },
            'change #el-ap-confirmar': function (e) {
                this.$el.find('#el-ap-confirmar-btn').prop('disabled', !e.currentTarget.checked);
            },
            'click [data-action="confirmarApertura"]': function () { this._confirmarApertura(); },
            'click [data-action="acortar"]': function (e) {
                var id = String($(e.currentTarget).data('id'));
                var fecha = this.$el.find('.el-ap-fecha-acortar[data-id="' + id + '"]').val();
                this._acortar(id, fecha);
            },
            'click [data-action="cancelarApertura"]': function (e) {
                this._cancelar(String($(e.currentTarget).data('id')), String($(e.currentTarget).data('nombre')));
            }
        },

        setup: function () {
            this.oficinas = [];
            this.periodos = [];
            this.activas = [];
            this.seleccion = {};
            this.filtro = '';
            this.enviando = false;
        },

        afterRender: function () {
            this.$fechaFin = this.$el.find('#el-ap-fecha-fin');
            this.$periodo = this.$el.find('#el-ap-periodo');

            var hoy = this._fmt(new Date());
            this.$fechaFin.attr('min', hoy);

            this._cargar(true);
        },

        // ------------------------------------------------------------ utilidades
        _fmt: function (d) {
            var m = String(d.getMonth() + 1).padStart(2, '0');
            var dd = String(d.getDate()).padStart(2, '0');
            return d.getFullYear() + '-' + m + '-' + dd;
        },

        _esc: function (s) {
            return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
                return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
            });
        },

        _fechaDisplay: function (f) {
            return f ? this.getDateTime().toDisplayDate(f) : '';
        },

        _seleccionable: function (o) {
            return !o.aperturaActiva && o.asesores > 0 && o.lideres > 0;
        },

        _oficinasVisibles: function () {
            var f = this.filtro;
            return this.oficinas.filter(function (o) {
                return !f || String(o.teamName || '').toLowerCase().indexOf(f) !== -1;
            });
        },

        // ------------------------------------------------------------ carga
        _cargar: function (primeraVez) {
            Espo.Ui.notify('Cargando...');

            Espo.Ajax.getRequest('EncuestaLiderazgoPeriodoEspecial/action/datosApertura').then(function (resp) {
                Espo.Ui.notify(false);

                if (!resp || !resp.success) {
                    Espo.Ui.error((resp && resp.error) || 'No se pudo cargar la información.');
                    this.getRouter().navigate('#Liderazgo', {trigger: true});
                    return;
                }

                if (resp.hayPeriodoRegularActivo) {
                    Espo.Ui.warning('Hay un periodo regular abierto: no se pueden crear aperturas especiales.');
                    this.getRouter().navigate('#Liderazgo', {trigger: true});
                    return;
                }

                this.periodos = resp.periodosCerrados || [];
                this.oficinas = resp.oficinas || [];
                this.activas = resp.aperturasActivas || [];

                // Quitar de la selección lo que ya no se puede abrir.
                this.oficinas.forEach(function (o) {
                    if (!this._seleccionable(o)) delete this.seleccion[o.teamId];
                }.bind(this));

                if (primeraVez) this._renderPeriodos(resp.ultimoPeriodoCerradoId);
                this._renderOficinas();
                this._renderActivas();
            }.bind(this)).catch(function () {
                Espo.Ui.notify(false);
                Espo.Ui.error('Ocurrió un error al cargar los datos.');
            });
        },

        _renderPeriodos: function (defaultId) {
            if (!this.periodos.length) {
                this.$periodo.html('<option value="">No hay periodos cerrados</option>');
                return;
            }
            var html = this.periodos.map(function (p, i) {
                var etiqueta = (p.name || 'Periodo') + ' (' + this._fechaDisplay(p.fechaInicio) + ' - ' +
                    this._fechaDisplay(p.fechaFin) + ')' + (i === 0 ? ' · último cerrado' : '');
                return '<option value="' + this._esc(p.id) + '"' + (p.id === defaultId ? ' selected' : '') + '>' +
                    this._esc(etiqueta) + '</option>';
            }.bind(this)).join('');
            this.$periodo.html(html);
        },

        _renderOficinas: function () {
            var visibles = this._oficinasVisibles();
            var $tbody = this.$el.find('#el-ap-tbody');

            if (!visibles.length) {
                $tbody.html('<tr><td colspan="5" style="text-align:center; padding:24px;">No hay oficinas para mostrar.</td></tr>');
                this._actualizarContador();
                return;
            }

            $tbody.html(visibles.map(function (o) {
                var ok = this._seleccionable(o);
                var estado;
                if (o.aperturaActiva) {
                    estado = '<span class="el-ap-badge">Apertura activa hasta ' + this._esc(this._fechaDisplay(o.aperturaActiva.fechaFin)) + '</span>';
                } else if (!o.asesores) {
                    estado = '<span class="el-ap-badge omitida">Sin asesores activos</span>';
                } else {
                    estado = '<span class="el-ap-badge libre">Disponible</span>';
                }
                return '<tr class="' + (ok ? '' : 'el-ap-fila-bloqueada') + '">' +
                    '<td class="el-check-col"><input type="checkbox" class="el-ap-check" data-team-id="' + this._esc(o.teamId) + '"' +
                    (this.seleccion[o.teamId] ? ' checked' : '') + (ok ? '' : ' disabled') + '></td>' +
                    '<td>' + this._esc(o.teamName) + '</td><td>' + o.lideres + '</td><td>' + o.asesores + '</td><td>' + estado + '</td></tr>';
            }.bind(this)).join(''));

            this._actualizarContador();
        },

        _actualizarContador: function () {
            var n = Object.keys(this.seleccion).length;
            this.$el.find('#el-ap-contador').text(n + (n === 1 ? ' seleccionada' : ' seleccionadas'));
        },

        _renderActivas: function () {
            var $tbody = this.$el.find('#el-ap-activas');
            if (!this.activas.length) {
                $tbody.html('<tr><td colspan="4" style="text-align:center; padding:20px; color:#666;">No hay aperturas especiales activas.</td></tr>');
                return;
            }
            var hoy = this._fmt(new Date());
            $tbody.html(this.activas.map(function (a) {
                return '<tr><td>' + this._esc(a.teamName) + '</td><td>' + this._esc(a.periodoName || '') + '</td>' +
                    '<td>' + this._esc(this._fechaDisplay(a.fechaFin)) + '</td>' +
                    '<td><div class="el-ap-activa-acciones">' +
                    '<input type="date" class="el-ap-fecha-acortar" data-id="' + this._esc(a.id) + '" value="' + this._esc(a.fechaFin) +
                    '" min="' + hoy + '" max="' + this._esc(a.fechaFin) + '">' +
                    '<button type="button" class="el-ap-chip" data-action="acortar" data-id="' + this._esc(a.id) + '">Acortar</button>' +
                    '<button type="button" class="el-ap-chip el-ap-btn-peligro" data-action="cancelarApertura" data-id="' + this._esc(a.id) +
                    '" data-nombre="' + this._esc(a.teamName) + '">Cancelar</button>' +
                    '</div></td></tr>';
            }.bind(this)).join(''));
        },

        // ------------------------------------------------------------ apertura
        _seleccionActual: function () {
            return Object.keys(this.seleccion);
        },

        _revisarApertura: function () {
            var periodoId = this.$periodo.val();
            var fechaFin = this.$fechaFin.val();
            var teamIds = this._seleccionActual();

            if (!periodoId) { Espo.Ui.error('Elige el periodo que se va a reabrir.'); return; }
            if (!fechaFin) { Espo.Ui.error('Indica hasta qué fecha estará abierta la encuesta.'); return; }
            if (fechaFin < this._fmt(new Date())) { Espo.Ui.error('La fecha de fin no puede ser anterior a hoy.'); return; }
            if (!teamIds.length) { Espo.Ui.error('Selecciona al menos una oficina.'); return; }

            Espo.Ui.notify('Calculando encuestas a eliminar...');

            Espo.Ajax.getRequest('EncuestaLiderazgoPeriodoEspecial/action/previewApertura', {
                periodoId: periodoId,
                teamIds: teamIds.join(',')
            }).then(function (resp) {
                Espo.Ui.notify(false);
                if (!resp || !resp.success) {
                    Espo.Ui.error((resp && resp.error) || 'No se pudo calcular la vista previa.');
                    return;
                }
                this._mostrarModal(resp, periodoId, fechaFin);
            }.bind(this)).catch(function () {
                Espo.Ui.notify(false);
                Espo.Ui.error('Ocurrió un error al calcular la vista previa.');
            });
        },

        _mostrarModal: function (preview, periodoId, fechaFin) {
            var oficinas = preview.oficinas || [];
            var omitidas = preview.omitidas || [];

            if (!oficinas.length) {
                Espo.Ui.warning('Ninguna de las oficinas seleccionadas se puede abrir.');
                this._cargar(false);
                return;
            }

            var periodo = this.periodos.filter(function (p) { return p.id === periodoId; })[0] || {};
            var totalC = 0, totalI = 0;
            oficinas.forEach(function (o) { totalC += o.completas; totalI += o.incompletas; });

            this.$el.find('#el-ap-modal-texto').text(
                'Se reabrirá el periodo "' + (periodo.name || '') + '" hasta el ' + this._fechaDisplay(fechaFin) +
                ' para ' + oficinas.length + (oficinas.length === 1 ? ' oficina' : ' oficinas') +
                '. Se eliminarán ' + totalC + ' encuestas completas y ' + totalI +
                ' incompletas, y todos los asesores de esas oficinas deberán volver a contestar.'
            );

            this.$el.find('#el-ap-modal-tbody').html(oficinas.map(function (o) {
                return '<tr><td>' + this._esc(o.teamName) + '</td><td>' + o.completas + '</td><td>' + o.incompletas + '</td></tr>';
            }.bind(this)).join(''));

            this.$el.find('#el-ap-modal-omitidas').html(omitidas.length
                ? '<strong>Se omitirán:</strong> ' + omitidas.map(function (o) {
                    return this._esc(o.teamName) + ' (' + this._esc(o.motivo) + ')';
                }.bind(this)).join('; ')
                : '');

            this._abrirPayload = {periodoId: periodoId, fechaFin: fechaFin, teamIds: oficinas.map(function (o) { return o.teamId; })};
            this.$el.find('#el-ap-confirmar').prop('checked', false);
            this.$el.find('#el-ap-confirmar-btn').prop('disabled', true);
            this.$el.find('#el-ap-modal').addClass('visible');
        },

        _cerrarModal: function () {
            this.$el.find('#el-ap-modal').removeClass('visible');
        },

        _confirmarApertura: function () {
            if (this.enviando || !this._abrirPayload) return;
            if (!this.$el.find('#el-ap-confirmar').is(':checked')) return;

            this.enviando = true;
            this.$el.find('#el-ap-confirmar-btn').prop('disabled', true);
            Espo.Ui.notify('Activando apertura especial...');

            var payload = Object.assign({confirmado: true}, this._abrirPayload);

            Espo.Ajax.postRequest('EncuestaLiderazgoPeriodoEspecial/action/abrir', payload).then(function (resp) {
                this.enviando = false;
                Espo.Ui.notify(false);

                if (!resp || !resp.success) {
                    Espo.Ui.error((resp && resp.error) || 'No se pudo activar la apertura.');
                    this.$el.find('#el-ap-confirmar-btn').prop('disabled', false);
                    return;
                }

                this._cerrarModal();
                this._abrirPayload = null;
                this.seleccion = {};

                var abiertas = resp.abiertas || [];
                var omitidas = resp.omitidas || [];

                if (abiertas.length) {
                    Espo.Ui.success('Apertura activada para ' + abiertas.length + (abiertas.length === 1 ? ' oficina.' : ' oficinas.'));
                }
                if (omitidas.length) {
                    Espo.Ui.warning('Se omitieron: ' + omitidas.map(function (o) {
                        return o.teamName + ' (' + o.motivo + ')';
                    }).join('; '));
                }

                this._cargar(false);
            }.bind(this)).catch(function (xhr) {
                this.enviando = false;
                Espo.Ui.notify(false);
                this.$el.find('#el-ap-confirmar-btn').prop('disabled', false);
                Espo.Ui.error('Ocurrió un error al activar la apertura.');
            }.bind(this));
        },

        // ------------------------------------------------------------ gestión de aperturas activas
        _acortar: function (id, fecha) {
            if (!fecha) { Espo.Ui.error('Indica la nueva fecha de fin.'); return; }

            Espo.Ajax.postRequest('EncuestaLiderazgoPeriodoEspecial/action/acortar', {ids: [id], fechaFin: fecha}).then(function (resp) {
                if (!resp || !resp.success) {
                    Espo.Ui.error((resp && resp.error) || 'No se pudo acortar la apertura.');
                    return;
                }
                if (resp.actualizadas) {
                    Espo.Ui.success('Fecha de fin actualizada.');
                } else {
                    Espo.Ui.warning('La nueva fecha debe ser anterior a la actual.');
                }
                this._cargar(false);
            }.bind(this)).catch(function () {
                Espo.Ui.error('Ocurrió un error al acortar la apertura.');
            });
        },

        _cancelar: function (id, nombre) {
            Espo.Ui.confirm('¿Cancelar la apertura especial de ' + nombre + '? Los asesores ya no podrán contestar.', {
                confirmText: 'Sí, cancelar',
                cancelText: 'No'
            }, function () {
                Espo.Ajax.postRequest('EncuestaLiderazgoPeriodoEspecial/action/cancelar', {ids: [id]}).then(function (resp) {
                    if (!resp || !resp.success) {
                        Espo.Ui.error((resp && resp.error) || 'No se pudo cancelar la apertura.');
                        return;
                    }
                    Espo.Ui.success('Apertura cancelada.');
                    this._cargar(false);
                }.bind(this)).catch(function () {
                    Espo.Ui.error('Ocurrió un error al cancelar la apertura.');
                });
            }.bind(this));
        }

    });
});
