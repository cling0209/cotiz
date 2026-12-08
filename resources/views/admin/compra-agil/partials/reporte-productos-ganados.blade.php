<div class="card shadow-sm" id="reporte-productos-ganados">
    <div class="card-header py-2">
        <h2 class="h6 mb-0">
            <span class="badge text-bg-secondary me-1">1</span>
            Productos proveedor seleccionado
        </h2>
    </div>
    <div class="card-body py-3">
        <p class="small text-muted mb-3">
            Productos de procesos con seguimiento <strong>Cerrada</strong> y proveedor seleccionado,
            o cotizaciones <strong>aceptadas</strong> en este sitio (aunque Mercado Público figure cancelada
            o sin proveedor seleccionado).
            Código, cantidad y monto desde el detalle de la cotización; nombre desde el maestro de productos
            (si la línea está pendiente de vínculo, el código sale como <code>NOK-RE|RO-{nota}-{orden}</code> y el nombre
            desde la descripción de la línea / Agile).
            En formato <strong>Detalle</strong> también incluye el producto Agile (MP)
            desde el detalle de la nota (<code>prod_descripcion_agile</code>).
            Filtre por cierre de publicación, publicación o fecha O/C, y por proveedor:
            <strong>Todos</strong>, <strong>Reicol</strong>, <strong>Romulo</strong> u <strong>Otros ganadores</strong>.
            Si la cotización está <strong>aceptada</strong> en este sitio, cuenta como proveedor de esta instancia
            (Reicol en Cotiza Reicol, Romulo en Cotiza Romulo), aunque en Mercado Público figure otro ganador.
        </p>
        <form id="form-reporte-productos-ganados" class="row g-2 align-items-end" data-no-loader>
            <div class="col-12 col-md-auto">
                <span class="form-label small mb-1 d-block">Filtrar por</span>
                <div class="btn-group btn-group-sm" role="group" aria-label="Tipo de fecha">
                    <input type="radio" class="btn-check" name="tipo_fecha" id="pg-tipo-cierre" value="cierre" checked>
                    <label class="btn btn-outline-secondary" for="pg-tipo-cierre">Cierre publicación</label>
                    <input type="radio" class="btn-check" name="tipo_fecha" id="pg-tipo-publicacion" value="publicacion">
                    <label class="btn btn-outline-secondary" for="pg-tipo-publicacion">Publicación</label>
                    <input type="radio" class="btn-check" name="tipo_fecha" id="pg-tipo-fecha-oc" value="fecha_oc">
                    <label class="btn btn-outline-secondary" for="pg-tipo-fecha-oc">Fecha O/C</label>
                </div>
            </div>
            <div class="col-auto">
                <label for="pg-fecha-desde" class="form-label small mb-0" id="pg-label-desde">Cierre desde</label>
                <input type="date" class="form-control form-control-sm" id="pg-fecha-desde" name="fecha_desde" required>
            </div>
            <div class="col-auto">
                <label for="pg-fecha-hasta" class="form-label small mb-0" id="pg-label-hasta">Cierre hasta</label>
                <input type="date" class="form-control form-control-sm" id="pg-fecha-hasta" name="fecha_hasta" required>
            </div>
            <div class="col-auto">
                <label for="pg-ganador" class="form-label small mb-0">Proveedor seleccionado</label>
                <select class="form-select form-select-sm" id="pg-ganador" name="ganador" style="width:11rem">
                    <option value="todos" selected>Todos</option>
                    <option value="reicol">Reicol</option>
                    <option value="romulo">Romulo</option>
                    <option value="otros">Otros ganadores</option>
                </select>
            </div>
            <div class="col-12 col-md-auto">
                <span class="form-label small mb-1 d-block">Formato</span>
                <div class="btn-group btn-group-sm" role="group" aria-label="Formato del reporte">
                    <input type="radio" class="btn-check" name="formato" id="pg-formato-resumen" value="resumen" checked>
                    <label class="btn btn-outline-secondary" for="pg-formato-resumen">Resumen</label>
                    <input type="radio" class="btn-check" name="formato" id="pg-formato-detalle" value="detalle">
                    <label class="btn btn-outline-secondary" for="pg-formato-detalle">Detalle</label>
                </div>
            </div>
            <div class="col-auto d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-success btn-sm" id="btn-reporte-pg-generar">
                    <i class="bi bi-file-earmark-spreadsheet"></i> Generar CSV
                </button>
                <button type="button" class="btn btn-primary btn-sm" id="btn-reporte-pg-generar-nota">
                    <i class="bi bi-receipt"></i> Generar nota
                </button>
                <button type="button" class="btn btn-secondary btn-sm" id="btn-reporte-pg-generar-alta-softland"
                        title="Mismos productos del resumen; formato TXT de alta Softland (como Descargar sin c&oacute;digo Softland)">
                    <i class="bi bi-box-seam"></i> Generar productos Softland
                </button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="btn-reporte-pg-aceptadas-sin-despacho"
                        title="Aceptadas sin orden de env&iacute;o de Reicol y R&oacute;mulo (columna Sitio). Usa las fechas del formulario; puede tardar si el otro sitio est&aacute; dormido.">
                    <i class="bi bi-truck"></i> Aceptadas sin despacho
                </button>
            </div>
        </form>
        <p class="small text-muted mb-0 mt-2" id="pg-columnas-desc">
            <strong>Resumen:</strong> código y nombre del maestro, proveedor, cantidad y monto acumulados por producto.
            <strong>Detalle:</strong> número de nota, cotización, orden de compra (O.Compra), producto maestro, producto Agile (MP), cantidad, valor y total por línea.
            <strong>Aceptadas sin despacho:</strong> une Reicol y Rómulo (columna Sitio); aceptadas sin orden de envío; filtra por el tipo de fecha elegido (cierre, publicación u O/C).
        </p>

        <div class="d-none mt-3" id="reporte-pg-progreso-wrap">
            <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                <span class="small fw-semibold" id="reporte-pg-progreso-texto">Preparando…</span>
                <span class="small text-muted tabular-nums" id="reporte-pg-progreso-pct">0%</span>
            </div>
            <div class="progress" style="height: 1rem;">
                <div class="progress-bar progress-bar-striped progress-bar-animated" id="reporte-pg-progreso-bar" role="progressbar" style="width: 0%">0%</div>
            </div>
        </div>

        <div class="d-none alert alert-success small py-2 mt-3 mb-0" id="reporte-pg-listo">
            <i class="bi bi-check-circle"></i>
            <span id="reporte-pg-listo-texto">Reporte listo:</span>
            <a href="#" id="reporte-pg-download-link" class="fw-semibold" download>Descargar CSV</a>
            <span class="text-muted"> (el enlace desaparece tras descargar)</span>
        </div>

        <div class="d-none alert alert-warning small py-2 mt-3 mb-0" id="reporte-pg-vacio"></div>

        <div class="d-none alert alert-danger small py-2 mt-3 mb-0" id="reporte-pg-error"></div>
    </div>
</div>

<div class="modal fade" id="modal-pg-generar-nota" tabindex="-1" aria-labelledby="modal-pg-generar-nota-title" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modal-pg-generar-nota-title">Generar nota Softland</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-3">
                    Arma el TXT Softland (una l&iacute;nea por producto del resumen) con el factor indicado.
                    Cliente, vendedor y descripci&oacute;n salen de la configuraci&oacute;n.
                </p>
                <div class="mb-3">
                    <label for="pg-nota-numero" class="form-label">N&ordm; nota Softland</label>
                    <input type="text" class="form-control" id="pg-nota-numero" inputmode="numeric" autocomplete="off" maxlength="20" placeholder="Ej: 5229136">
                </div>
                <div class="mb-0">
                    <label for="pg-nota-factor" class="form-label">Factor</label>
                    <input type="text" class="form-control" id="pg-nota-factor" inputmode="decimal" autocomplete="off" maxlength="7" placeholder="Ej: 1,05"
                           value="{{ number_format((float) config('cotiz.nv_transferencia.factor_default', 1.05), 2, ',', '') }}">
                </div>
                <div class="d-none alert alert-danger small py-2 mt-3 mb-0" id="pg-nota-modal-error"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-primary" id="btn-pg-nota-confirmar">
                    <i class="bi bi-receipt"></i> Generar
                </button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="modal-pg-generar-alta-softland" tabindex="-1" aria-labelledby="modal-pg-generar-alta-softland-title" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modal-pg-generar-alta-softland-title">Generar productos Softland</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-3">
                    Mismos productos del resumen; formato TXT de alta Softland
                    (igual que &laquo;Descargar sin c&oacute;digo Softland&raquo;).
                    Precio neto = (monto &times; factor) &divide; cantidad; precio c/IVA = neto &times; 1,19.
                </p>
                <div class="mb-0">
                    <label for="pg-alta-factor" class="form-label">Factor</label>
                    <input type="text" class="form-control" id="pg-alta-factor" inputmode="decimal" autocomplete="off" maxlength="7" placeholder="Ej: 1,05"
                           value="{{ number_format((float) config('cotiz.nv_transferencia.factor_default', 1.05), 2, ',', '') }}">
                </div>
                <div class="d-none alert alert-danger small py-2 mt-3 mb-0" id="pg-alta-modal-error"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-secondary" id="btn-pg-alta-confirmar">
                    <i class="bi bi-box-seam"></i> Generar
                </button>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
(function () {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const urls = {
        generar: @json(route('admin.compra-agil.resultados.reportes.productos-ganados.generar')),
        generarNota: @json(route('admin.compra-agil.resultados.reportes.productos-ganados.generar-nota')),
        generarAltaSoftland: @json(route('admin.compra-agil.resultados.reportes.productos-ganados.generar-alta-softland')),
        generarSinDespacho: @json(route('admin.compra-agil.resultados.reportes.aceptadas-sin-despacho.generar')),
        estado: @json(route('admin.compra-agil.resultados.reportes.exportaciones.estado', ['jobId' => '__JOB__'])),
    };

    const form = document.getElementById('form-reporte-productos-ganados');
    const btnGenerar = document.getElementById('btn-reporte-pg-generar');
    const labelDesde = document.getElementById('pg-label-desde');
    const labelHasta = document.getElementById('pg-label-hasta');

    function tipoFechaSeleccionado() {
        return form?.querySelector('input[name="tipo_fecha"]:checked')?.value || 'cierre';
    }

    function formatoSeleccionado() {
        return form?.querySelector('input[name="formato"]:checked')?.value || 'resumen';
    }

    function actualizarEtiquetasFecha() {
        const tipo = tipoFechaSeleccionado();
        const prefijo = tipo === 'publicacion'
            ? 'Publicación'
            : (tipo === 'fecha_oc' ? 'O/C' : 'Cierre');
        if (labelDesde) labelDesde.textContent = prefijo + ' desde';
        if (labelHasta) labelHasta.textContent = prefijo + ' hasta';
    }

    form?.querySelectorAll('input[name="tipo_fecha"]').forEach(function (radio) {
        radio.addEventListener('change', actualizarEtiquetasFecha);
    });
    actualizarEtiquetasFecha();
    const wrapProgreso = document.getElementById('reporte-pg-progreso-wrap');
    const bar = document.getElementById('reporte-pg-progreso-bar');
    const texto = document.getElementById('reporte-pg-progreso-texto');
    const pctLabel = document.getElementById('reporte-pg-progreso-pct');
    const listo = document.getElementById('reporte-pg-listo');
    const listoTexto = document.getElementById('reporte-pg-listo-texto');
    const vacio = document.getElementById('reporte-pg-vacio');
    const downloadLink = document.getElementById('reporte-pg-download-link');
    const errorBox = document.getElementById('reporte-pg-error');

    let pollTimer = null;
    let currentJobId = null;

    function estadoUrl(jobId) {
        return urls.estado.replace('__JOB__', encodeURIComponent(jobId));
    }

    function setProgress(percent, detail) {
        const pct = Math.max(0, Math.min(100, Number(percent) || 0));
        wrapProgreso.classList.remove('d-none');
        bar.style.width = pct + '%';
        bar.textContent = pct + '%';
        pctLabel.textContent = pct + '%';
        texto.textContent = detail || 'Generando reporte…';
        bar.classList.toggle('progress-bar-animated', pct < 100);
        bar.classList.toggle('bg-success', pct >= 100);
    }

    function showError(message) {
        errorBox.textContent = message;
        errorBox.classList.remove('d-none');
        listo.classList.add('d-none');
        vacio.classList.add('d-none');
    }

    function clearFeedback() {
        errorBox.classList.add('d-none');
        errorBox.textContent = '';
        listo.classList.add('d-none');
        vacio.classList.add('d-none');
        vacio.textContent = '';
        wrapProgreso.classList.add('d-none');
        bar.classList.remove('bg-success');
    }

    function stopPolling() {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    async function pollEstado(jobId) {
        try {
            const res = await fetch(estadoUrl(jobId), {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                throw new Error(data.error || ('No se pudo consultar el progreso (HTTP ' + res.status + ').'));
            }

            setProgress(data.percent, data.detail);

            if (data.status === 'completed' && data.download_url) {
                stopPolling();
                setBusy(false);
                if (window.CotizRenderKeepAlive) {
                    window.CotizRenderKeepAlive.stop();
                }
                const fname = String(data.filename || '').toUpperCase();
                const esTxt = fname.endsWith('.TXT');
                const esAltaProductos = fname.indexOf('PRODUCTOS_SOFTLAND') !== -1;
                const esNota = esTxt && !esAltaProductos;
                downloadLink.href = data.download_url;
                downloadLink.textContent = data.filename || (esTxt ? 'Descargar TXT' : 'Descargar CSV');
                listo.classList.remove('d-none');
                const esSinDespacho = fname.indexOf('ACEPTADAS_SIN_DESPACHO') !== -1;
                if ((data.row_count ?? 0) === 0) {
                    vacio.textContent = esTxt
                        ? 'No hay productos exportables para los filtros (revise fechas/proveedor o códigos Softland).'
                        : (esSinDespacho
                            ? 'No hay aceptadas sin despacho para las fechas aplicadas.'
                            : 'No hay productos para los filtros aplicados (seguimiento Cerrada y proveedor seleccionado).');
                    vacio.classList.remove('d-none');
                    if (listoTexto) {
                        listoTexto.textContent = esAltaProductos
                            ? 'TXT productos Softland generado (sin filas):'
                            : (esNota ? 'Nota Softland generada (sin filas):' : 'CSV generado (sin filas):');
                    }
                } else if (listoTexto) {
                    listoTexto.textContent = esAltaProductos
                        ? 'TXT productos Softland listo:'
                        : (esNota ? 'Nota Softland lista:' : (esSinDespacho ? 'Aceptadas sin despacho listo:' : 'Reporte listo:'));
                }
                downloadLink.addEventListener('click', function onDownload() {
                    setTimeout(function () {
                        listo.classList.add('d-none');
                        vacio.classList.add('d-none');
                        wrapProgreso.classList.add('d-none');
                        currentJobId = null;
                    }, 1500);
                }, { once: true });
                return;
            }

            if (data.status === 'failed') {
                stopPolling();
                setBusy(false);
                if (window.CotizRenderKeepAlive) {
                    window.CotizRenderKeepAlive.stop();
                }
                wrapProgreso.classList.add('d-none');
                showError(data.error || 'Error al generar el reporte.');
            }
        } catch (e) {
            stopPolling();
            setBusy(false);
            if (window.CotizRenderKeepAlive) {
                window.CotizRenderKeepAlive.stop();
            }
            wrapProgreso.classList.add('d-none');
            showError(e.message || 'Error de conexión.');
        }
    }

    async function iniciarExportacion(url, body, progresoTexto) {
        stopPolling();
        clearFeedback();
        setBusy(true);
        setProgress(0, progresoTexto || 'Generando…');
        if (window.CotizRenderKeepAlive) {
            window.CotizRenderKeepAlive.start();
        }

        try {
            const res = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify(body),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                let message = data.error || 'No se pudo iniciar la exportación.';
                if (data.errors) {
                    const first = Object.values(data.errors).flat()[0];
                    if (first) message = first;
                }
                throw new Error(message);
            }

            currentJobId = data.job_id;
            if (data.estado) {
                setProgress(data.estado.percent, data.estado.detail);
                if (data.estado.status === 'completed' && data.estado.download_url) {
                    await pollEstado(currentJobId);
                    if (window.CotizRenderKeepAlive) {
                        window.CotizRenderKeepAlive.stop();
                    }
                    return;
                }
            }

            pollTimer = setInterval(function () {
                pollEstado(currentJobId);
            }, 1200);
            pollEstado(currentJobId);
        } catch (err) {
            setBusy(false);
            wrapProgreso.classList.add('d-none');
            showError(err.message || 'Error al generar.');
            if (window.CotizRenderKeepAlive) {
                window.CotizRenderKeepAlive.stop();
            }
            throw err;
        }
    }

    form?.addEventListener('submit', async function (e) {
        e.preventDefault();
        await iniciarExportacion(urls.generar, {
            fecha_desde: form.fecha_desde.value,
            fecha_hasta: form.fecha_hasta.value,
            tipo_fecha: tipoFechaSeleccionado(),
            ganador: form.ganador.value,
            formato: formatoSeleccionado(),
        }, 'Generando reporte…').catch(function () { /* error ya mostrado */ });
    });

    const btnGenerarNota = document.getElementById('btn-reporte-pg-generar-nota');
    const btnGenerarAlta = document.getElementById('btn-reporte-pg-generar-alta-softland');
    const btnSinDespacho = document.getElementById('btn-reporte-pg-aceptadas-sin-despacho');
    const modalNotaEl = document.getElementById('modal-pg-generar-nota');
    const modalAltaEl = document.getElementById('modal-pg-generar-alta-softland');
    const inputNotaNumero = document.getElementById('pg-nota-numero');
    const inputNotaFactor = document.getElementById('pg-nota-factor');
    const inputAltaFactor = document.getElementById('pg-alta-factor');
    const btnNotaConfirmar = document.getElementById('btn-pg-nota-confirmar');
    const btnAltaConfirmar = document.getElementById('btn-pg-alta-confirmar');
    const notaModalError = document.getElementById('pg-nota-modal-error');
    const altaModalError = document.getElementById('pg-alta-modal-error');
    let modalNota = null;
    let modalAlta = null;

    function setBusy(busy) {
        if (btnGenerar) btnGenerar.disabled = busy;
        if (btnGenerarNota) btnGenerarNota.disabled = busy;
        if (btnGenerarAlta) btnGenerarAlta.disabled = busy;
        if (btnSinDespacho) btnSinDespacho.disabled = busy;
        if (btnNotaConfirmar) btnNotaConfirmar.disabled = busy;
        if (btnAltaConfirmar) btnAltaConfirmar.disabled = busy;
    }

    btnSinDespacho?.addEventListener('click', async function () {
        if (!form) return;
        await iniciarExportacion(urls.generarSinDespacho, {
            fecha_desde: form.fecha_desde.value,
            fecha_hasta: form.fecha_hasta.value,
            tipo_fecha: tipoFechaSeleccionado(),
        }, 'Consultando Reicol y Rómulo…').catch(function () { /* error ya mostrado */ });
    });

    function showNotaModalError(message) {
        if (!notaModalError) return;
        notaModalError.textContent = message || '';
        notaModalError.classList.toggle('d-none', !message);
    }

    function showAltaModalError(message) {
        if (!altaModalError) return;
        altaModalError.textContent = message || '';
        altaModalError.classList.toggle('d-none', !message);
    }

    function hideModal(modalInstance, modalEl) {
        if (modalInstance) {
            modalInstance.hide();
        } else if (modalEl) {
            modalEl.classList.remove('show');
            modalEl.style.display = 'none';
        }
    }

    function showModal(modalEl, setter) {
        if (window.bootstrap?.Modal && modalEl) {
            const instance = bootstrap.Modal.getOrCreateInstance(modalEl);
            setter(instance);
            instance.show();
        } else if (modalEl) {
            modalEl.classList.add('show');
            modalEl.style.display = 'block';
        }
    }

    function asegurarFechas() {
        if (!form?.fecha_desde.value || !form?.fecha_hasta.value) {
            showError('Indique fecha desde y hasta antes de generar.');
            return false;
        }
        return true;
    }

    btnGenerarNota?.addEventListener('click', function () {
        if (!asegurarFechas()) return;
        showNotaModalError('');
        if (inputNotaNumero && !inputNotaNumero.value) {
            inputNotaNumero.focus();
        }
        showModal(modalNotaEl, function (m) { modalNota = m; });
    });

    btnNotaConfirmar?.addEventListener('click', async function () {
        const numero = String(inputNotaNumero?.value || '').trim();
        const factor = String(inputNotaFactor?.value || '').trim();
        showNotaModalError('');

        if (!/^\d{1,20}$/.test(numero)) {
            showNotaModalError('Ingrese un número de nota Softland válido (solo dígitos).');
            inputNotaNumero?.focus();
            return;
        }
        if (!factor) {
            showNotaModalError('Ingrese el factor (ej.: 1,05).');
            inputNotaFactor?.focus();
            return;
        }

        hideModal(modalNota, modalNotaEl);

        try {
            await iniciarExportacion(urls.generarNota, {
                fecha_desde: form.fecha_desde.value,
                fecha_hasta: form.fecha_hasta.value,
                tipo_fecha: tipoFechaSeleccionado(),
                ganador: form.ganador.value,
                numero_nota: numero,
                factor: factor,
            }, 'Generando nota Softland…');
        } catch (err) {
            /* error ya mostrado en la barra del reporte */
        }
    });

    btnGenerarAlta?.addEventListener('click', function () {
        if (!asegurarFechas()) return;
        showAltaModalError('');
        showModal(modalAltaEl, function (m) { modalAlta = m; });
    });

    btnAltaConfirmar?.addEventListener('click', async function () {
        const factor = String(inputAltaFactor?.value || '').trim();
        showAltaModalError('');

        if (!factor) {
            showAltaModalError('Ingrese el factor (ej.: 1,05).');
            inputAltaFactor?.focus();
            return;
        }

        hideModal(modalAlta, modalAltaEl);

        try {
            await iniciarExportacion(urls.generarAltaSoftland, {
                fecha_desde: form.fecha_desde.value,
                fecha_hasta: form.fecha_hasta.value,
                tipo_fecha: tipoFechaSeleccionado(),
                ganador: form.ganador.value,
                factor: factor,
            }, 'Generando productos Softland…');
        } catch (err) {
            /* error ya mostrado */
        }
    });
})();
</script>
@endpush
