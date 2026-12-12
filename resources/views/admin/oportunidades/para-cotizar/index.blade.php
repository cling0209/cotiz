@extends('layouts.admin')

@section('title', 'Oportunidades')

@section('content')
<div class="container-fluid py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <div>
            <h1 class="h3 mb-1">Oportunidades</h1>
            @if($puedeBuscar)
            <p class="text-muted mb-0 small">
                Solo Compras &Aacute;giles <strong>publicadas hoy</strong>, seg&uacute;n sus palabras clave.
                Lo que se va encontrando se <strong>graba</strong> y se sincroniza con el sitio par.
                Un recorrido por regi&oacute;n (<code>MERCADOPUBLICO_REGIONES</code>);
                al leer cada cotizaci&oacute;n se hace match local con <strong>todas</strong> las palabras clave.
            </p>
            @else
            <p class="text-muted mb-0 small">
                Listado de Compras &Aacute;giles del d&iacute;a sincronizadas desde el sitio que realiza la b&uacute;squeda.
                En este sitio no se ejecuta la b&uacute;squeda autom&aacute;tica.
            </p>
            @endif
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            @if($puedePalabras ?? false)
            <a href="{{ route('admin.oportunidades.palabras-clave.index') }}" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-tags"></i> Palabras clave cotización
            </a>
            @endif
            @if($puedeBuscar)
            <div class="d-flex flex-column align-items-end gap-1">
                <div class="d-flex flex-wrap gap-2 align-items-center justify-content-end">
                    <button type="button" id="btn-buscar-oportunidades" class="btn btn-primary btn-sm" @disabled($palabras===[])>
                        <i class="bi bi-search"></i> Buscar cotizaciones
                    </button>
                    <button type="button" id="btn-cancelar-oportunidades" class="btn btn-outline-danger btn-sm d-none">
                        <i class="bi bi-x-circle"></i> Cancelar
                    </button>
                </div>
                <div class="form-check form-check-inline m-0">
                    <input class="form-check-input" type="checkbox" id="chk-ventana-completa" value="1">
                    <label class="form-check-label small text-muted" for="chk-ventana-completa" title="Ignora el incremental y consulta desde las 00:00 del día (útil si se saltó un tramo)">
                        Ventana completa del día
                    </label>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-1 justify-content-end">
                    <label class="small text-muted mb-0" for="inp-cambio-desde" title="Opcional: forzar inicio (ej. 2026-07-31 17:36)">Desde</label>
                    <input type="datetime-local" id="inp-cambio-desde" class="form-control form-control-sm" style="width: 13rem;"
                        title="Si se completa, fuerza cambio_desde (tiene prioridad sobre incremental)">
                </div>
            </div>
            @endif
        </div>
    </div>

    @if($puedeBuscar)
    @if($palabras === [])
    <div class="alert alert-warning">
        No hay palabras clave configuradas.
        <a href="{{ route('admin.oportunidades.palabras-clave.index') }}" class="alert-link">Agr&eacute;guelas aqu&iacute;</a>
        para poder buscar.
    </div>
    @else
    <div class="mb-3">
        <div class="small text-muted mb-1">
            Palabras clave (match local en cada regi&oacute;n):
            <a href="{{ route('admin.oportunidades.palabras-clave.index') }}">administrar</a>
        </div>
        @foreach($palabras as $i => $frase)
        <span class="badge text-bg-light border me-1">
            {{ $frase }}
        </span>
        @endforeach
    </div>
    @endif
    @elseif(($puedePalabras ?? false) && $palabras !== [])
    <div class="mb-3">
        <div class="small text-muted mb-1">
            Palabras clave del sitio:
            <a href="{{ route('admin.oportunidades.palabras-clave.index') }}">administrar</a>
        </div>
        @foreach($palabras as $frase)
        <span class="badge text-bg-light border me-1">{{ $frase }}</span>
        @endforeach
    </div>
    @elseif(count($guardadas) === 0)
    <div class="alert alert-info">
        A&uacute;n no hay oportunidades sincronizadas para hoy. Cuando el sitio de b&uacute;squeda encuentre cotizaciones, aparecer&aacute;n aqu&iacute;.
    </div>
    @endif

    @if($puedeBuscar)
    <div id="oportunidad-estado" class="card shadow-sm mb-3 d-none">
        <div class="card-body py-3">
            <div class="d-flex flex-wrap gap-3 align-items-center small mb-2">
                <div class="text-nowrap">
                    <i class="bi bi-clock"></i>
                    Inicio: <strong id="rel-inicio" class="tabular-nums">—</strong>
                </div>
                <div class="text-nowrap">
                    <i class="bi bi-flag"></i>
                    Fin: <strong id="rel-fin" class="tabular-nums">—</strong>
                </div>
                <div class="text-nowrap">
                    <i class="bi bi-hourglass-split"></i>
                    Tiempo: <strong id="rel-duracion" class="tabular-nums">—</strong>
                </div>
                <div class="text-nowrap">
                    <i class="bi bi-person"></i>
                    Solicitado por: <strong id="rel-usuario">—</strong>
                </div>
                <div class="text-nowrap ms-auto">
                    <span id="rel-encontradas" class="badge text-bg-primary">0</span>
                    <span class="text-muted">vigentes</span>
                    <span id="rel-fecha" class="text-muted ms-1"></span>
                </div>
            </div>
            <div id="rel-progreso-wrap" class="progress mb-2" style="height: 0.75rem;">
                <div id="rel-progreso-bar" class="progress-bar progress-bar-striped progress-bar-animated"
                    role="progressbar" style="width: 0%">0%</div>
            </div>
            <div id="rel-detalle" class="small text-muted">Preparando consulta…</div>
            <div id="busqueda-siguiente-proceso" class="alert alert-info py-2 px-3 small mt-2 mb-0 d-none" role="status"></div>
            <div id="rel-error" class="alert alert-danger mt-2 mb-0 py-2 d-none"></div>
            <div id="rel-pasos" class="mt-3 d-none">
                <button type="button" id="rel-pasos-toggle" class="btn btn-sm btn-outline-secondary mb-2"
                    aria-expanded="false" aria-controls="rel-pasos-panel">
                    <i class="bi bi-list-check"></i>
                    Detalle por regi&oacute;n <span id="rel-pasos-contador" class="badge text-bg-secondary ms-1">0</span>
                    <i id="rel-pasos-chevron" class="bi bi-chevron-down ms-1"></i>
                </button>
                <div id="rel-pasos-panel" class="table-responsive d-none" style="max-height: 320px; overflow-y: auto;">
                    <table class="table table-sm table-striped align-middle small mb-0">
                        <thead class="table-light" style="position: sticky; top: 0;">
                            <tr>
                                <th class="text-nowrap">#</th>
                                <th class="text-nowrap">D&iacute;a / hora</th>
                                <th class="text-nowrap">Regi&oacute;n</th>
                                <th class="text-nowrap">Match</th>
                                <th class="text-nowrap text-end">Cotizaciones</th>
                                <th class="text-nowrap">Consulta desde</th>
                                <th class="text-nowrap">Ref. incremental</th>
                                <th class="text-nowrap text-end">P&aacute;gina</th>
                                <th class="text-nowrap text-end">T. match</th>
                                <th class="text-nowrap text-end">Tiempo</th>
                                <th class="text-nowrap">Resultado</th>
                            </tr>
                        </thead>
                        <tbody id="rel-pasos-tbody"></tbody>
                    </table>
                </div>
                <div id="rel-eventos" class="mt-3 d-none">
                    <button type="button" id="rel-eventos-toggle" class="btn btn-sm btn-outline-secondary mb-2"
                        aria-expanded="true" aria-controls="rel-eventos-panel">
                        <i class="bi bi-activity"></i>
                        Eventos <span id="rel-eventos-contador" class="badge text-bg-secondary ms-1">0</span>
                        <i id="rel-eventos-chevron" class="bi bi-chevron-up ms-1"></i>
                    </button>
                    <div id="rel-eventos-panel" class="border rounded bg-light p-2"
                        style="max-height: 220px; overflow-y: auto;">
                        <ul id="rel-eventos-lista" class="list-unstyled small mb-0"></ul>
                    </div>
                </div>
                <div id="oportunidad-debug" class="mt-3 d-none">
                    <button type="button" id="debug-toggle" class="btn btn-sm btn-outline-secondary mb-2"
                        aria-expanded="false" aria-controls="debug-panel">
                        <i class="bi bi-braces"></i>
                        Detalle API (JSON)
                        <i id="debug-toggle-chevron" class="bi bi-chevron-down ms-1"></i>
                    </button>
                    <div id="debug-panel" class="border rounded bg-light p-3 d-none">
                        <div class="small fw-semibold mb-2">
                            Consulta Mercado P&uacute;blico &mdash; endpoint y par&aacute;metros
                        </div>
                        <div id="debug-endpoint-line" class="small mb-2">
                            <span class="text-muted">URL:</span>
                            <code id="debug-endpoint-url" class="user-select-all text-break"></code>
                        </div>
                        <div id="debug-paso-line" class="small text-muted mb-2"></div>
                        <pre id="debug-consulta-json" class="bg-white border rounded p-3 mb-2 small font-monospace text-break"
                            style="max-height:16rem;overflow:auto;white-space:pre-wrap;"></pre>
                        <div class="small fw-semibold mb-1 mt-2">
                            <i class="bi bi-arrow-return-left"></i> Respuesta de Mercado P&uacute;blico
                        </div>
                        <div id="debug-respuesta-line" class="small text-muted mb-1"></div>
                        <pre id="debug-respuesta-json" class="bg-white border rounded p-3 mb-0 small font-monospace text-break"
                            style="max-height:16rem;overflow:auto;white-space:pre-wrap;"></pre>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div id="vinculo-aviso" class="alert alert-warning d-none mb-3" role="status">
        <div id="vinculo-aviso-texto" class="small mb-0"></div>
    </div>

    <div id="pipeline-activo" class="alert alert-info py-2 px-3 small d-none mb-3" role="status">
        <i class="bi bi-play-circle"></i>
        <strong>Proceso en curso:</strong>
        <span id="pipeline-activo-label">—</span>
        <span id="pipeline-activo-detalle" class="text-muted ms-1"></span>
    </div>

    <div id="vinculo-estado" class="card shadow-sm mb-3">
        <div class="card-body py-3">
            <div id="vinculo-meta" class="d-flex flex-wrap gap-3 align-items-center small mb-2">
                <div class="fw-semibold text-nowrap">
                    <i class="bi bi-link-45deg"></i> Vinculaciones internas
                </div>
                <div class="text-nowrap vin-meta-extra d-none">
                    <i class="bi bi-clock"></i>
                    Inicio: <strong id="vin-inicio" class="tabular-nums">—</strong>
                </div>
                <div class="text-nowrap vin-meta-extra d-none">
                    <i class="bi bi-flag"></i>
                    Fin: <strong id="vin-fin" class="tabular-nums">—</strong>
                </div>
                <div class="text-nowrap vin-meta-extra d-none">
                    <i class="bi bi-hourglass-split"></i>
                    Tiempo: <strong id="vin-duracion" class="tabular-nums">—</strong>
                </div>
                <div class="text-nowrap vin-meta-extra d-none">
                    <i class="bi bi-activity"></i>
                    &Uacute;ltima: <strong id="vin-ultima" class="tabular-nums">—</strong>
                    <span id="vin-ultima-hace" class="text-muted ms-1"></span>
                </div>
                <div class="text-nowrap ms-auto vin-meta-extra d-none">
                    <span id="vin-progreso-txt" class="badge text-bg-secondary">0/0</span>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                <button type="button" id="btn-iniciar-vinculo" class="btn btn-success btn-sm" data-no-loader title="Proceso aparte de la b&uacute;squeda; puede correr en paralelo">
                    <i class="bi bi-link-45deg"></i> Procesar vinculaciones
                    <span id="btn-iniciar-vinculo-badge" class="badge text-bg-light text-dark ms-1 d-none">0</span>
                </button>
                <button type="button" id="btn-cancelar-vinculo" class="btn btn-outline-danger btn-sm d-none" data-no-loader title="Detiene la vinculaci&oacute;n para poder procesarla de nuevo">
                    <i class="bi bi-x-circle"></i> Cancelar vinculaciones
                </button>
            </div>
            <div id="vin-progreso-wrap" class="progress mb-2 d-none" style="height: 0.75rem;">
                <div id="vin-progreso-bar" class="progress-bar progress-bar-striped progress-bar-animated bg-success"
                    role="progressbar" style="width: 0%">0%</div>
            </div>
            <div id="vin-detalle" class="small text-muted mb-0">Pulse <strong>Procesar vinculaciones</strong> para vincular cotizaciones al maestro.</div>
            <div id="vin-siguiente-proceso" class="alert alert-info py-2 px-3 small mt-2 mb-0 d-none" role="status"></div>
            <div id="vin-error" class="alert alert-danger mt-2 mb-0 py-2 d-none"></div>
            <div id="vin-regiones-wrap" class="mt-3 d-none">
                <button type="button" id="vin-regiones-toggle" class="btn btn-sm btn-outline-secondary mb-2"
                    aria-expanded="false" aria-controls="vin-regiones-panel">
                    <i class="bi bi-list-check"></i>
                    Detalle por regi&oacute;n <span id="vin-regiones-contador" class="badge text-bg-secondary ms-1">0</span>
                    <i id="vin-regiones-chevron" class="bi bi-chevron-down ms-1"></i>
                </button>
                <div id="vin-regiones-panel" class="table-responsive d-none" style="max-height: 320px; overflow-y: auto;">
                    <table class="table table-sm table-striped align-middle small mb-0">
                        <thead class="table-light" style="position: sticky; top: 0;">
                            <tr>
                                <th class="text-nowrap">Regi&oacute;n</th>
                                <th class="text-nowrap text-end">Cotizaciones</th>
                                <th class="text-nowrap text-end">Procesadas</th>
                                <th class="text-nowrap text-end">Proceso %</th>
                                <th class="text-nowrap text-end">Sin vinc. MP</th>
                                <th class="text-nowrap text-end">Productos vinc.</th>
                                <th class="text-nowrap text-end">Vinc. %</th>
                            </tr>
                        </thead>
                        <tbody id="vin-regiones-tbody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-3" id="sync-par-paneles">
        <div class="{{ ($puedeAdjuntos ?? false) ? 'col-12 col-lg-4' : 'col-md-6' }}">
            <div id="sync-cotizaciones-estado" class="card shadow-sm h-100">
                <div class="card-body py-3">
                    <div class="d-flex flex-wrap gap-2 align-items-center small mb-2">
                        <div class="fw-semibold text-nowrap">
                            <i class="bi bi-cloud-upload"></i> Sync cotizaciones al par
                        </div>
                        <span id="sync-cot-badge" class="badge text-bg-secondary">0 pendientes</span>
                        <span id="sync-cot-peer" class="text-muted ms-auto"></span>
                    </div>
                    <div class="d-flex flex-wrap gap-3 align-items-center small mb-2" id="sync-cot-meta">
                        <div class="text-nowrap">
                            <i class="bi bi-clock"></i>
                            Inicio: <strong id="sync-cot-inicio" class="tabular-nums">—</strong>
                        </div>
                        <div class="text-nowrap">
                            <i class="bi bi-flag"></i>
                            Fin: <strong id="sync-cot-fin" class="tabular-nums">—</strong>
                        </div>
                        <div class="text-nowrap">
                            <i class="bi bi-hourglass-split"></i>
                            Tiempo: <strong id="sync-cot-duracion" class="tabular-nums">—</strong>
                        </div>
                    </div>
                    <div id="sync-cot-resumen" class="small text-muted mb-2">Cola vac&iacute;a.</div>
                    <div id="sync-cot-ultimo-proceso" class="small mb-2 d-none"></div>
                    <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                        <button type="button" id="btn-sync-cotizaciones" class="btn btn-outline-primary btn-sm" data-no-loader
                            title="Reintenta enviar cotizaciones pendientes al sitio par">
                            <i class="bi bi-arrow-repeat"></i> Sincronizar cotizaciones
                        </button>
                        <button type="button" id="sync-cot-detalle-toggle" class="btn btn-sm btn-outline-secondary"
                            aria-expanded="false" aria-controls="sync-cot-detalle-panel" data-no-loader>
                            <i class="bi bi-list-ul"></i>
                            Detalle <span id="sync-cot-detalle-contador" class="badge text-bg-secondary ms-1">0</span>
                            <i id="sync-cot-detalle-chevron" class="bi bi-chevron-down ms-1"></i>
                        </button>
                    </div>
                    <div id="sync-cot-detalle-panel" class="d-none">
                        <div id="sync-cot-error" class="alert alert-warning py-1 px-2 small d-none mb-2"></div>
                        <div id="sync-cot-detalle" class="small text-muted mb-2">Sin detalle.</div>
                        <div class="table-responsive" style="max-height: 220px; overflow-y: auto;">
                            <table class="table table-sm table-striped align-middle small mb-0">
                                <thead class="table-light" style="position: sticky; top: 0;">
                                    <tr>
                                        <th class="text-nowrap">#</th>
                                        <th class="text-nowrap">C&oacute;digos</th>
                                        <th class="text-nowrap text-end">Items</th>
                                        <th class="text-nowrap text-end">Intentos</th>
                                        <th class="text-nowrap">Error</th>
                                        <th class="text-nowrap">Actualizado</th>
                                    </tr>
                                </thead>
                                <tbody id="sync-cot-lotes-tbody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="{{ ($puedeAdjuntos ?? false) ? 'col-12 col-lg-4' : 'col-md-6' }}">
            <div id="sync-vinculaciones-estado" class="card shadow-sm h-100">
                <div class="card-body py-3">
                    <div class="d-flex flex-wrap gap-2 align-items-center small mb-2">
                        <div class="fw-semibold text-nowrap">
                            <i class="bi bi-cloud-check"></i> Sync vinculaciones al par
                        </div>
                        <span id="sync-vin-badge" class="badge text-bg-secondary">0 pendientes</span>
                        <span id="sync-vin-peer" class="text-muted ms-auto"></span>
                    </div>
                    <div class="d-flex flex-wrap gap-3 align-items-center small mb-2" id="sync-vin-meta">
                        <div class="text-nowrap">
                            <i class="bi bi-clock"></i>
                            Inicio: <strong id="sync-vin-inicio" class="tabular-nums">—</strong>
                        </div>
                        <div class="text-nowrap">
                            <i class="bi bi-flag"></i>
                            Fin: <strong id="sync-vin-fin" class="tabular-nums">—</strong>
                        </div>
                        <div class="text-nowrap">
                            <i class="bi bi-hourglass-split"></i>
                            Tiempo: <strong id="sync-vin-duracion" class="tabular-nums">—</strong>
                        </div>
                    </div>
                    <div id="sync-vin-resumen" class="small text-muted mb-2">Cola vac&iacute;a.</div>
                    <div id="sync-vin-ultimo-proceso" class="small mb-2 d-none"></div>
                    <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                        <button type="button" id="btn-sync-vinculaciones" class="btn btn-outline-success btn-sm" data-no-loader
                            title="Reintenta cola pendiente y reenvía al par las vinculaciones con preview. Marca OK/error/omitido por cotización.">
                            <i class="bi bi-arrow-repeat"></i> Sincronizar vinculaciones
                        </button>
                        <button type="button" id="sync-vin-detalle-toggle" class="btn btn-sm btn-outline-secondary"
                            aria-expanded="false" aria-controls="sync-vin-detalle-panel" data-no-loader>
                            <i class="bi bi-list-ul"></i>
                            Detalle <span id="sync-vin-detalle-contador" class="badge text-bg-secondary ms-1">0</span>
                            <i id="sync-vin-detalle-chevron" class="bi bi-chevron-down ms-1"></i>
                        </button>
                    </div>
                    <div id="sync-vin-detalle-panel" class="d-none">
                        <div id="sync-vin-error" class="alert alert-warning py-1 px-2 small d-none mb-2"></div>
                        <div id="sync-vin-detalle" class="small text-muted mb-2">Sin detalle.</div>
                        <div class="table-responsive" style="max-height: 220px; overflow-y: auto;">
                            <table class="table table-sm table-striped align-middle small mb-0">
                                <thead class="table-light" style="position: sticky; top: 0;">
                                    <tr>
                                        <th class="text-nowrap">#</th>
                                        <th class="text-nowrap">C&oacute;digos</th>
                                        <th class="text-nowrap text-end">Items</th>
                                        <th class="text-nowrap text-end">Intentos</th>
                                        <th class="text-nowrap">Error</th>
                                        <th class="text-nowrap">Actualizado</th>
                                    </tr>
                                </thead>
                                <tbody id="sync-vin-lotes-tbody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        @if($puedeAdjuntos ?? false)
        <div class="col-12 col-lg-4">
            <div id="sync-adjuntos-estado" class="card shadow-sm h-100">
                <div class="card-body py-3">
                    <div class="d-flex flex-wrap gap-2 align-items-center small mb-2">
                        <div class="fw-semibold text-nowrap">
                            <i class="bi bi-paperclip"></i> Adjuntos Mercado P&uacute;blico
                        </div>
                        <span id="sync-adj-badge" class="badge text-bg-secondary">—</span>
                    </div>
                    <div id="sync-adj-resumen" class="small text-muted mb-2">Consultando estado de adjuntos…</div>
                    <div id="sync-adj-actual" class="small mb-2 d-none" role="status">
                        <i class="bi bi-arrow-right-circle text-primary"></i>
                        Cotizaci&oacute;n en curso:
                        <strong id="sync-adj-actual-codigo" class="font-monospace tabular-nums">—</strong>
                        <span id="sync-adj-actual-progreso" class="text-muted ms-1 tabular-nums">(0/0)</span>
                    </div>
                    <div id="sync-adj-meta-resumen" class="small text-muted mb-2 d-none">
                        <i class="bi bi-clock"></i>
                        Inicio: <strong id="sync-adj-inicio" class="tabular-nums">—</strong>
                        <span class="mx-1">·</span>
                        <i class="bi bi-flag"></i>
                        Fin: <strong id="sync-adj-fin" class="tabular-nums">—</strong>
                    </div>
                    <div id="sync-adj-error" class="alert alert-danger py-1 px-2 small d-none mb-2"></div>
                    <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                        @if($puedeBuscar ?? false)
                        <button type="button" id="btn-iniciar-adjuntos" class="btn btn-success btn-sm d-none" data-no-loader
                            title="Proceso aparte de vinculaci&oacute;n; arranca tras sync al par o manualmente">
                            <i class="bi bi-play-fill"></i> Procesar adjuntos
                        </button>
                        <button type="button" id="btn-cancelar-adjuntos" class="btn btn-outline-danger btn-sm d-none" data-no-loader
                            title="Detiene la corrida de adjuntos">
                            <i class="bi bi-stop-fill"></i> Cancelar
                        </button>
                        @endif
                    </div>
                    <div class="progress mb-2" style="height: 0.45rem;" id="sync-adj-progreso-wrap">
                        <div id="sync-adj-progreso-bar" class="progress-bar bg-success" role="progressbar"
                            style="width: 0%" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
                    </div>
                    <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                        <button type="button" id="sync-adj-mas-toggle" class="btn btn-sm btn-outline-secondary"
                            aria-expanded="false" aria-controls="sync-adj-mas-panel" data-no-loader>
                            <i class="bi bi-info-circle"></i>
                            M&aacute;s detalle
                            <i id="sync-adj-mas-chevron" class="bi bi-chevron-down ms-1"></i>
                        </button>
                    </div>
                    <div id="sync-adj-mas-panel" class="d-none">
                    <div id="sync-adj-meta-extra" class="d-flex flex-wrap gap-3 align-items-center small mb-2">
                        <div class="text-nowrap">
                            <i class="bi bi-hourglass-split"></i>
                            Tiempo: <strong id="sync-adj-duracion" class="tabular-nums">—</strong>
                        </div>
                        <div class="text-nowrap">
                            <i class="bi bi-activity"></i>
                            &Uacute;ltima: <strong id="sync-adj-ultima" class="tabular-nums">—</strong>
                        </div>
                    </div>
                    <div id="sync-adj-limpieza-wrap" class="border-top pt-2 mt-2">
                        <div class="fw-semibold small mb-2">
                            <i class="bi bi-trash"></i> Limpieza adjuntos cerrados
                            <span id="sync-adj-purge-badge" class="badge text-bg-secondary ms-1">pendiente</span>
                        </div>
                        <div id="sync-adj-purge-actual" class="small mb-2 d-none" role="status">
                            <i class="bi bi-arrow-right-circle text-info"></i>
                            Eliminando cotizaci&oacute;n:
                            <strong id="sync-adj-purge-actual-codigo" class="font-monospace tabular-nums">—</strong>
                            <span id="sync-adj-purge-actual-progreso" class="text-muted ms-1 tabular-nums">(0/0)</span>
                        </div>
                        <div id="sync-adj-purge-meta" class="d-flex flex-wrap gap-3 align-items-center small mb-2 d-none">
                            <div class="text-nowrap">
                                <i class="bi bi-clock"></i>
                                Inicio: <strong id="sync-adj-purge-inicio" class="tabular-nums">—</strong>
                            </div>
                            <div class="text-nowrap">
                                <i class="bi bi-flag"></i>
                                Fin: <strong id="sync-adj-purge-fin" class="tabular-nums">—</strong>
                            </div>
                            <div class="text-nowrap">
                                <i class="bi bi-hourglass-split"></i>
                                Tiempo: <strong id="sync-adj-purge-duracion" class="tabular-nums">—</strong>
                            </div>
                            <div class="text-nowrap">
                                <i class="bi bi-activity"></i>
                                &Uacute;ltima: <strong id="sync-adj-purge-ultima" class="tabular-nums">—</strong>
                            </div>
                        </div>
                        <div id="sync-adj-limpieza" class="small text-muted mb-2">Pendiente — inicia autom&aacute;ticamente tras procesar adjuntos MP.</div>
                        <div id="sync-adj-purge-eliminados" class="small mb-0">
                            <div id="sync-adj-purge-eliminados-titulo" class="fw-semibold mb-1">Últimos eliminados</div>
                            <ul id="sync-adj-purge-eliminados-lista" class="list-unstyled mb-0 font-monospace">
                                <li id="sync-adj-purge-eliminados-vacio" class="text-muted fst-italic">Aún sin eliminaciones en esta corrida.</li>
                            </ul>
                        </div>
                    </div>
                    <div id="sync-adj-recientes" class="small mb-2 d-none">
                        <div class="fw-semibold mb-1">Últimos procesados</div>
                        <ul id="sync-adj-recientes-lista" class="list-unstyled mb-0 font-monospace"></ul>
                    </div>
                    <div id="sync-adj-siguiente-proceso" class="alert alert-info py-2 px-3 small mb-2 d-none" role="status"></div>
                    </div>
                    <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                        <button type="button" id="sync-adj-detalle-toggle" class="btn btn-sm btn-outline-secondary"
                            aria-expanded="false" aria-controls="sync-adj-detalle-panel" data-no-loader>
                            <i class="bi bi-list-ul"></i>
                            Fallidas <span id="sync-adj-detalle-contador" class="badge text-bg-secondary ms-1">0</span>
                            <i id="sync-adj-detalle-chevron" class="bi bi-chevron-down ms-1"></i>
                        </button>
                    </div>
                    <div id="sync-adj-detalle-panel" class="d-none">
                        <div class="table-responsive" style="max-height: 220px; overflow-y: auto;">
                            <table class="table table-sm table-striped align-middle small mb-0">
                                <thead class="table-light" style="position: sticky; top: 0;">
                                    <tr>
                                        <th class="text-nowrap">C&oacute;digo</th>
                                        <th class="text-nowrap">Error</th>
                                        <th class="text-nowrap">Cuando</th>
                                    </tr>
                                </thead>
                                <tbody id="sync-adj-fallos-tbody">
                                    <tr><td colspan="3" class="text-center text-muted py-3">Sin fallos.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        @endif
    </div>

    <div id="oportunidad-placeholder" class="card shadow-sm @if(! $puedeBuscar || $palabras === [] || count($guardadas) > 0) d-none @endif">
        <div class="card-body text-center text-muted py-5">
            Pulse <strong>Buscar cotizaciones</strong> para consultar Mercado P&uacute;blico
            (d&iacute;as pendientes desde la fecha de inicio configurada).
            Cada resultado vigente se graba autom&aacute;ticamente.
        </div>
    </div>
    @endif

    <div id="oportunidad-resultados" class="card shadow-sm @if(count($guardadas) === 0) d-none @endif">
        <div class="card-body border-bottom py-2">
            <div class="row g-2 align-items-end">
                <div class="col-6 col-md-3 col-xl-2">
                    <label for="filtro-region" class="form-label small mb-1">Regi&oacute;n</label>
                    <select id="filtro-region" class="form-select form-select-sm">
                        <option value="">Todas</option>
                        @foreach(($regionesFiltro ?? []) as $codigoRegion => $nombreRegion)
                        <option value="{{ (int) $codigoRegion }}">{{ $nombreRegion }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-6 col-xl-3">
                    <label for="filtro-organismo" class="form-label small mb-1">Organismo</label>
                    <input type="search" id="filtro-organismo" class="form-control form-control-sm"
                        placeholder="Buscar organismo…" autocomplete="off">
                </div>
                <div class="col-12 col-md-6 col-xl-3">
                    <label for="filtro-palabra-clave" class="form-label small mb-1">Palabra clave</label>
                    <input type="search" id="filtro-palabra-clave" class="form-control form-control-sm"
                        placeholder="Ej. papel, l&aacute;piz, c&oacute;digo…" autocomplete="off">
                </div>
                <div class="col-12 col-md-6 col-xl-2">
                    <label for="filtro-codigo" class="form-label small mb-1">C&oacute;digo cotizaci&oacute;n</label>
                    <input type="search" id="filtro-codigo" class="form-control form-control-sm"
                        placeholder="Ej. 1234-56-COT25" autocomplete="off">
                </div>
                <div class="col-12 col-md-6 col-xl-2 d-flex align-items-end">
                    <button type="button" id="filtro-cierre-24h" class="btn btn-sm w-100 filtro-cierre-24h"
                        data-no-loader
                        title="Mostrar solo cotizaciones que cierran en las pr&oacute;ximas 24 horas"
                        aria-pressed="false">
                        <i class="bi bi-alarm"></i> Cierran en 24 h
                        (<span id="filtro-cierre-24h-count" class="filtro-cierre-24h-count">0</span>)
                    </button>
                </div>
            </div>
            <div class="row g-2 align-items-end mt-1">
                <div class="col-12 col-md-4 col-xl-3">
                    <label for="filtro-encontrada-con" class="form-label small mb-1">Encontrada con</label>
                    <input type="search" id="filtro-encontrada-con" class="form-control form-control-sm"
                        maxlength="50" placeholder="Ej. resma, papel&hellip;" autocomplete="off">
                </div>
                <div class="col-6 col-md-3 col-xl-2">
                    <label class="form-label small mb-1">% v&iacute;nculo</label>
                    <div class="d-flex gap-1 align-items-center" title="Rango de vinculaci&oacute;n al maestro. Vac&iacute;o = todas.">
                        <input type="number" id="filtro-vinculo-desde" class="form-control form-control-sm"
                            min="0" max="100" step="1" placeholder="Desde" inputmode="numeric" autocomplete="off">
                        <span class="small text-muted flex-shrink-0">a</span>
                        <input type="number" id="filtro-vinculo-hasta" class="form-control form-control-sm"
                            min="0" max="100" step="1" placeholder="Hasta" inputmode="numeric" autocomplete="off">
                    </div>
                </div>
                <div class="col-12 col-md-4 col-xl-3">
                    <label class="form-label small mb-1">Fecha publicaci&oacute;n</label>
                    <div class="d-flex gap-1 align-items-center min-w-0" title="Rango de fecha de publicaci&oacute;n. Vac&iacute;o = todas.">
                        <input type="date" id="filtro-pub-desde" class="form-control form-control-sm min-w-0"
                            autocomplete="off" aria-label="Publicaci&oacute;n desde">
                        <span class="small text-muted flex-shrink-0">a</span>
                        <input type="date" id="filtro-pub-hasta" class="form-control form-control-sm min-w-0"
                            autocomplete="off" aria-label="Publicaci&oacute;n hasta">
                    </div>
                </div>
                <div class="col-12 col-md-4 col-xl-3">
                    <label class="form-label small mb-1">Fecha cierre</label>
                    <div class="d-flex gap-1 align-items-center min-w-0" title="Rango de fecha de cierre. Vac&iacute;o = todas.">
                        <input type="date" id="filtro-cierre-desde" class="form-control form-control-sm min-w-0"
                            autocomplete="off" aria-label="Cierre desde">
                        <span class="small text-muted flex-shrink-0">a</span>
                        <input type="date" id="filtro-cierre-hasta" class="form-control form-control-sm min-w-0"
                            autocomplete="off" aria-label="Cierre hasta">
                    </div>
                </div>
                <div class="col-12 col-md-12 col-xl-4 d-flex flex-nowrap gap-2 align-items-end">
                    <button type="button" id="btn-filtrar-oportunidades" class="btn btn-primary btn-sm text-nowrap" data-no-loader>
                        <i class="bi bi-funnel"></i> Filtrar
                    </button>
                    <button type="button" id="btn-limpiar-filtros" class="btn btn-outline-secondary btn-sm text-nowrap" data-no-loader title="Quitar filtros">
                        <i class="bi bi-x-circle"></i> Quitar filtros
                    </button>
                    <button type="button" id="btn-descargar-csv" class="btn btn-outline-success btn-sm text-nowrap" data-no-loader>
                        <i class="bi bi-download"></i> CSV
                    </button>
                </div>
            </div>
            <p class="small text-muted mb-0 mt-2">
                Orden por defecto: presupuesto de mayor a menor; a igual presupuesto, menos productos primero.
                El CSV exporta exactamente lo visible con los filtros actuales.
                <button type="button" id="btn-ir-al-final" class="btn btn-outline-secondary btn-sm ms-2" data-no-loader>
                    <i class="bi bi-arrow-down"></i> Ir al final
                </button>
            </p>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle oportunidades-tabla-compacta">
                <thead class="table-light">
                    <tr>
                        <th style="min-width:14rem;">Cotizaci&oacute;n</th>
                        <th data-sort-header="organismo" style="min-width:12rem;">
                            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none text-dark fw-semibold text-start" data-sort="organismo">
                                Regi&oacute;n / Organismo <span class="sort-indicator text-muted" aria-hidden="true">↕</span>
                            </button>
                        </th>
                        <th data-sort-header="fecha_publicacion" style="min-width:9rem;">
                            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none text-dark fw-semibold text-start" data-sort="fecha_publicacion">
                                Fechas <span class="sort-indicator text-muted" aria-hidden="true">↕</span>
                            </button>
                        </th>
                        <th class="text-end" data-sort-header="presupuesto" style="min-width:7rem;">
                            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none text-dark fw-semibold" data-sort="presupuesto">
                                Presupuesto <span class="sort-indicator text-muted" aria-hidden="true">↕</span>
                            </button>
                        </th>
                        <th class="text-end text-nowrap" style="min-width:8rem;">Acci&oacute;n</th>
                    </tr>
                </thead>
                <tbody id="oportunidad-tbody">
                </tbody>
            </table>
        </div>
        <div class="card-body border-top py-2">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                <div class="small text-muted" id="oportunidad-footer">
                Use <strong>Ir a cotizar</strong> en la fila deseada.
                @if($puedeBuscar)
                Los resultados del d&iacute;a quedan grabados y se sincronizan con el sitio par.
                @else
                Resultados sincronizados desde el sitio de b&uacute;squeda.
                @endif
                </div>
                <div class="d-flex align-items-center gap-2">
                    <label for="oportunidad-por-pagina" class="form-label small mb-0 text-nowrap">Registros por página:</label>
                    <select id="oportunidad-por-pagina" class="form-select form-select-sm w-auto">
                        <option value="20">20</option>
                        <option value="40">40</option>
                        <option value="60">60</option>
                    </select>
                </div>
            </div>
            <nav id="oportunidad-paginacion" class="d-flex justify-content-center" aria-label="Paginaci&oacute;n de oportunidades">
                <ul class="pagination mb-0" id="oportunidad-paginacion-lista"></ul>
            </nav>
        </div>
    </div>

    <div class="modal fade" id="modal-vinculo-productos" tabindex="-1" aria-labelledby="modal-vinculo-productos-label" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header py-2">
                    <h5 class="modal-title fs-6" id="modal-vinculo-productos-label">Productos y vinculaci&oacute;n</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <p id="modal-vinculo-resumen" class="small text-muted mb-2"></p>
                    <div id="modal-vinculo-loading" class="text-center text-muted py-4 d-none">
                        <div class="spinner-border spinner-border-sm" role="status"></div>
                        <span id="modal-vinculo-loading-text" class="ms-2">Cargando productos…</span>
                    </div>
                    <div id="modal-vinculo-error" class="alert alert-warning py-2 small d-none mb-0"></div>
                    <div id="modal-vinculo-tabla-wrap" class="table-responsive d-none">
                        <table class="table table-sm table-striped align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-end text-nowrap" style="width: 2.5rem;">#</th>
                                    <th>Producto MP</th>
                                    <th class="text-end text-nowrap">Cant.</th>
                                    <th>Estado</th>
                                    <th>Producto maestro</th>
                                    <th class="text-end text-nowrap">Precio</th>
                                </tr>
                            </thead>
                            <tbody id="modal-vinculo-tbody"></tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="modal-adjuntos" tabindex="-1" aria-labelledby="modal-adjuntos-label" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header py-2">
                    <h5 class="modal-title fs-6" id="modal-adjuntos-label">Documentos</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <div id="modal-adjuntos-loading" class="text-center text-muted py-4 d-none">
                        <div class="spinner-border spinner-border-sm" role="status"></div>
                        <span class="ms-2">Cargando documentos…</span>
                    </div>
                    <div id="modal-adjuntos-convirtiendo" class="text-center text-muted py-4 d-none">
                        <div class="spinner-border spinner-border-sm" role="status"></div>
                        <span class="ms-2">Convirtiendo para mostrar…</span>
                    </div>
                    <div id="modal-adjuntos-error" class="alert alert-warning py-2 small d-none mb-2"></div>
                    <ul id="modal-adjuntos-lista" class="list-unstyled small mb-3"></ul>
                    <iframe id="modal-adjuntos-frame" class="w-100 border rounded d-none" style="min-height: 28rem;" title="Vista previa"></iframe>
                    <div id="modal-adjuntos-vacio" class="text-muted small d-none">No hay documentos guardados.</div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                </div>
            </div>
        </div>
    </div>

</div>
<style>
    .oportunidades-tabla-compacta td {
        vertical-align: top;
        padding-top: 0.55rem;
        padding-bottom: 0.55rem;
    }

    .oportunidades-tabla-compacta .opc-linea-2 {
        line-height: 1.25;
        max-width: 22rem;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .oportunidades-tabla-compacta .opc-meta {
        color: var(--bs-secondary-color);
        font-size: 0.8rem;
    }

    .oportunidades-tabla-compacta .opc-acciones {
        display: inline-grid;
        grid-template-columns: minmax(10.75rem, max-content);
        gap: 0.25rem;
        justify-items: stretch;
    }

    .oportunidades-tabla-compacta .opc-acciones > .btn {
        display: flex;
        justify-content: center;
        align-items: center;
        white-space: nowrap;
        width: 100%;
        box-sizing: border-box;
    }

    .filtro-cierre-24h {
        --bs-btn-color: #c2410c;
        --bs-btn-bg: #fff7ed;
        --bs-btn-border-color: #fb923c;
        --bs-btn-hover-color: #9a3412;
        --bs-btn-hover-bg: #ffedd5;
        --bs-btn-hover-border-color: #f97316;
        --bs-btn-active-color: #fff;
        --bs-btn-active-bg: #ea580c;
        --bs-btn-active-border-color: #c2410c;
        font-weight: 600;
    }

    .filtro-cierre-24h .filtro-cierre-24h-count {
        color: inherit;
        font-size: 1.15rem;
        font-weight: 700;
        line-height: 1;
        vertical-align: baseline;
    }

    .filtro-cierre-24h.is-active {
        color: #fff;
        background-color: #ea580c;
        border-color: #c2410c;
    }
</style>
@endsection

@push('scripts')
<script>
    function ocultarPageLoaderOportunidades() {
        try {
            sessionStorage.removeItem('page-loader-pending');
        } catch (_e) {
            // sessionStorage no disponible
        }
        if (window.PageLoader?.hide) {
            window.PageLoader.hide();
        }
    }
    document.addEventListener('DOMContentLoaded', ocultarPageLoaderOportunidades);
    window.addEventListener('load', ocultarPageLoaderOportunidades);
</script>
<script>
    (function() {
        const puedeBuscar = @json((bool) $puedeBuscar);
        const puedeEliminar = @json((bool) ($puedeEliminar ?? false));
        const puedeAsignar = @json((bool) ($puedeAsignar ?? false));
        const puedeAdjuntos = @json((bool) ($puedeAdjuntos ?? false));
        const urls = {
            iniciar: @json($puedeBuscar ? route('admin.oportunidades.para-cotizar.iniciar') : ''),
            estado: @json($puedeBuscar ? route('admin.oportunidades.para-cotizar.estado') : ''),
            cancelar: @json($puedeBuscar ? route('admin.oportunidades.para-cotizar.cancelar') : ''),
            reanudar: @json($puedeBuscar ? route('admin.oportunidades.para-cotizar.reanudar') : ''),
            iniciarVinculo: @json($puedeBuscar ? route('admin.oportunidades.para-cotizar.iniciar-vinculo') : ''),
            cancelarVinculo: @json($puedeBuscar ? route('admin.oportunidades.para-cotizar.cancelar-vinculo') : ''),
            syncPar: @json($puedeBuscar ? route('admin.oportunidades.para-cotizar.sync-par') : ''),
            syncParInicio: @json($puedeBuscar ? route('admin.oportunidades.para-cotizar.sync-par-inicio') : ''),
            syncParLote: @json($puedeBuscar ? route('admin.oportunidades.para-cotizar.sync-par-lote') : ''),
            detalleVinculoBase: @json(url()->route('admin.oportunidades.para-cotizar.detalle-vinculo', ['codigo' => '__CODIGO__'])),
            vincularCodigo: @json(route('admin.oportunidades.para-cotizar.vincular-codigo')),
            visita: @json(route('admin.oportunidades.para-cotizar.visita')),
            eliminar: @json(($puedeEliminar ?? false) ? route('admin.oportunidades.para-cotizar.destroy') : ''),
            asignarBase: @json(($puedeAsignar ?? false) ? url()->route('admin.oportunidades.para-cotizar.asignar', ['codigo' => '__CODIGO__']) : ''),
            cotizarBase: @json(route('admin.cotizaciones.create')),
            adjuntosEstado: @json(($puedeAdjuntos ?? false) ? route('admin.oportunidades.para-cotizar.adjuntos.estado') : ''),
            adjuntosBuscar: @json(($puedeAdjuntos ?? false) ? route('admin.oportunidades.para-cotizar.adjuntos.buscar') : ''),
            iniciarAdjuntos: @json(($puedeBuscar ?? false) ? route('admin.oportunidades.para-cotizar.iniciar-adjuntos') : ''),
            cancelarAdjuntos: @json(($puedeBuscar ?? false) ? route('admin.oportunidades.para-cotizar.cancelar-adjuntos') : ''),
            adjuntosListarBase: @json(($puedeAdjuntos ?? false) ? url()->route('admin.oportunidades.para-cotizar.adjuntos.listar', ['codigo' => '__CODIGO__']) : ''),
            adjuntosVerBase: @json(($puedeAdjuntos ?? false) ? url()->route('admin.oportunidades.para-cotizar.adjuntos.ver', ['codigo' => '__CODIGO__']) : ''),
        };
        const adjuntosPorCodigo = {};
        const adjuntosArchivosPorCodigo = {};
        const adjuntosConsultados = {};
        const adjuntosListarEnCurso = {};
        const adjuntosListarHecho = {};
        const ADJUNTOS_LISTAR_CONCURRENCIA = 3;
        let ultimaPaginaItemsAdjuntos = [];
        let adjuntosEstadoEnCurso = false;
        let hidratacionAdjuntosEnCurso = false;
        const syncParInicial = @json($syncPar ?? null);
        const filtrosUserId = @json((int)($filtrosUserId ?? 0));
        const puedeVerUsoIa = @json((bool) ($puedeVerUsoIa ?? false));
        const FILTROS_STORAGE_KEY = filtrosUserId > 0 ?
            `cotiz.oportunidades.filtros.${filtrosUserId}` :
            '';
        const COTIZAR_IA_EJEC_STORAGE_KEY = filtrosUserId > 0
            ? `cotiz.oportunidades.cotizar_ia_ejec.${filtrosUserId}`
            : '';
        const COTIZAR_IA_APLIC_STORAGE_KEY = filtrosUserId > 0
            ? `cotiz.oportunidades.cotizar_ia_aplic.${filtrosUserId}`
            : '';
        const COTIZAR_IA_LEGACY_STORAGE_KEY = filtrosUserId > 0
            ? `cotiz.oportunidades.cotizar_ia.${filtrosUserId}`
            : '';
        const VISITAS_STORAGE_KEY = filtrosUserId > 0 ?
            `cotiz.oportunidades.visitas.${filtrosUserId}` :
            '';
        const ADJUNTOS_STORAGE_KEY = filtrosUserId > 0 ?
            `cotiz.oportunidades.adjuntos.${filtrosUserId}` :
            '';
        const mpApi = {
            baseUrl: @json($mpBaseUrl ?? ''),
            path: @json($mpPath ?? '/v2/compra-agil'),
        };
        // Orden de MERCADOPUBLICO_REGIONES (mismo que la búsqueda / plan de vinculación).
        const regionesOrdenConfig = @json(array_values(array_map('intval', \App\Services\CompraAgilRegionScope::regionesIncluidas())));
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

        const btn = document.getElementById('btn-buscar-oportunidades');
        const btnCancelar = document.getElementById('btn-cancelar-oportunidades');
        const btnIniciarVinculo = document.getElementById('btn-iniciar-vinculo');
        const btnIniciarVinculoBadge = document.getElementById('btn-iniciar-vinculo-badge');
        const btnCancelarVinculo = document.getElementById('btn-cancelar-vinculo');
        const vinculoAviso = document.getElementById('vinculo-aviso');
        const vinculoAvisoTexto = document.getElementById('vinculo-aviso-texto');
        const vinculoMeta = document.getElementById('vinculo-meta');
        const estado = document.getElementById('oportunidad-estado');
        const placeholder = document.getElementById('oportunidad-placeholder');
        const resultados = document.getElementById('oportunidad-resultados');
        const tbody = document.getElementById('oportunidad-tbody');
        const footer = document.getElementById('oportunidad-footer');
        const relInicio = document.getElementById('rel-inicio');
        const relFin = document.getElementById('rel-fin');
        const relDuracion = document.getElementById('rel-duracion');
        const relUsuario = document.getElementById('rel-usuario');
        const relEncontradas = document.getElementById('rel-encontradas');
        const relFecha = document.getElementById('rel-fecha');
        const relBar = document.getElementById('rel-progreso-bar');
        const relProgresoWrap = document.getElementById('rel-progreso-wrap');
        const relDetalle = document.getElementById('rel-detalle');
        const relError = document.getElementById('rel-error');
        const relPasos = document.getElementById('rel-pasos');
        const relPasosToggle = document.getElementById('rel-pasos-toggle');
        const relPasosPanel = document.getElementById('rel-pasos-panel');
        const relPasosTbody = document.getElementById('rel-pasos-tbody');
        const relPasosContador = document.getElementById('rel-pasos-contador');
        const relEventos = document.getElementById('rel-eventos');
        const relEventosToggle = document.getElementById('rel-eventos-toggle');
        const relEventosPanel = document.getElementById('rel-eventos-panel');
        const relEventosLista = document.getElementById('rel-eventos-lista');
        const relEventosContador = document.getElementById('rel-eventos-contador');
        const relEventosChevron = document.getElementById('rel-eventos-chevron');
        const debugPanel = document.getElementById('oportunidad-debug');
        const debugToggle = document.getElementById('debug-toggle');
        const debugToggleChevron = document.getElementById('debug-toggle-chevron');
        const debugBody = document.getElementById('debug-panel');
        const debugEndpointUrl = document.getElementById('debug-endpoint-url');
        const debugPasoLine = document.getElementById('debug-paso-line');
        const debugConsultaJson = document.getElementById('debug-consulta-json');
        const debugRespuestaLine = document.getElementById('debug-respuesta-line');
        const debugRespuestaJson = document.getElementById('debug-respuesta-json');
        const filtroRegion = document.getElementById('filtro-region');
        const filtroOrganismo = document.getElementById('filtro-organismo');
        const filtroPalabraClave = document.getElementById('filtro-palabra-clave');
        const filtroEncontradaCon = document.getElementById('filtro-encontrada-con');
        const filtroVinculoDesde = document.getElementById('filtro-vinculo-desde');
        const filtroVinculoHasta = document.getElementById('filtro-vinculo-hasta');
        const filtroCodigo = document.getElementById('filtro-codigo');
        const filtroPubDesde = document.getElementById('filtro-pub-desde');
        const filtroPubHasta = document.getElementById('filtro-pub-hasta');
        const filtroCierreDesde = document.getElementById('filtro-cierre-desde');
        const filtroCierreHasta = document.getElementById('filtro-cierre-hasta');
        const btnFiltroCierre24h = document.getElementById('filtro-cierre-24h');
        const badgeFiltroCierre24h = document.getElementById('filtro-cierre-24h-count');
        const btnFiltrarOportunidades = document.getElementById('btn-filtrar-oportunidades');
        const btnLimpiarFiltros = document.getElementById('btn-limpiar-filtros');
        const btnIrAlFinal = document.getElementById('btn-ir-al-final');
        let filtroCierre24hActivo = false;
        const btnDescargarCsv = document.getElementById('btn-descargar-csv');
        const paginacionNav = document.getElementById('oportunidad-paginacion');
        const paginacionLista = document.getElementById('oportunidad-paginacion-lista');

        /** @type {Map<string, object>} */
        let porCodigo = new Map();
        let inicioMs = null;
        let finMs = null;
        let vinInicioMs = null;
        let vinFinMs = null;
        let adjInicioMs = null;
        let adjFinMs = null;
        let purgeInicioMs = null;
        let purgeFinMs = null;
        let syncCotInicioMs = null;
        let syncCotFinMs = null;
        let syncVinInicioMs = null;
        let syncVinFinMs = null;
        let tickTimer = null;
        let buscando = false;
        let cancelado = false;
        /** Código en «Ir a cotizar»: se mantiene «Vinculando…» hasta navegar (el re-render no debe quitarlo). */
        let cotizarEnCursoCodigo = '';
        let pollTimer = null;
        let ultimaCorridaId = null;
        let intentosCambioDia = 0;
        const PAGE_SIZE_STORAGE_KEY = 'cotiz_por_pagina_admin.oportunidades.para-cotizar';
        const PAGE_SIZE_OPCIONES = [20, 40, 60];
        function normalizarPageSize(valor) {
            const n = Number.parseInt(String(valor), 10);
            return PAGE_SIZE_OPCIONES.includes(n) ? n : 20;
        }
        let PAGE_SIZE = (() => {
            try {
                const guardado = localStorage.getItem(PAGE_SIZE_STORAGE_KEY);
                return guardado !== null ? normalizarPageSize(guardado) : 20;
            } catch (_e) {
                return 20;
            }
        })();
        const selectPorPagina = document.getElementById('oportunidad-por-pagina');
        if (selectPorPagina) {
            selectPorPagina.value = String(PAGE_SIZE);
            selectPorPagina.addEventListener('change', () => {
                PAGE_SIZE = normalizarPageSize(selectPorPagina.value);
                try {
                    localStorage.setItem(PAGE_SIZE_STORAGE_KEY, String(PAGE_SIZE));
                } catch (_e) {
                    // Ignorar
                }
                paginaActual = 1;
                renderTabla();
            });
        }
        let paginaActual = 1;
        let sortState = {
            column: 'presupuesto',
            direction: 'desc'
        };
        let filtroOrganismoTimer = null;
        /** Criterio de palabra clave aplicado al pulsar Filtrar (no al tipear). */
        let filtroPalabraClaveAplicado = '';
        let filtroEncontradaConAplicado = '';

        const guardadasIniciales = @json($guardadas ?? []);
        const fechaBusquedaInicial = @json($fechaBusqueda ?? null);
        const corridaInicial = @json($corridaEstado ?? null);
        const vinculoPendientesInicial = @json((int)($vinculoPendientes ?? 0));

        function cargarItems(items) {
            (items || []).forEach((item) => {
                const codigo = String(item.codigo || '').toUpperCase();
                if (!codigo) return;
                if (porCodigo.has(codigo)) {
                    const prev = porCodigo.get(codigo);
                    porCodigo.set(codigo, {
                        ...prev,
                        ...item,
                        visitas_usuario: Math.max(
                            Number(prev.visitas_usuario) || 0,
                            Number(item.visitas_usuario) || 0,
                        ),
                        cotizar_ia_veces: Math.max(
                            Number(prev.cotizar_ia_veces) || 0,
                            Number(item.cotizar_ia_veces) || 0,
                        ),
                        cotizar_ia_aplicadas_veces: Math.max(
                            Number(prev.cotizar_ia_aplicadas_veces) || 0,
                            Number(item.cotizar_ia_aplicadas_veces) || 0,
                        ),
                    });
                    return;
                }
                porCodigo.set(codigo, item);
            });
        }

        function setModoBusqueda(activo) {
            buscando = activo;
            if (btn) btn.disabled = activo || @json($palabras === []);
            if (btnCancelar) {
                btnCancelar.classList.toggle('d-none', !activo);
                btnCancelar.disabled = !activo;
            }
        }

        function horaAhora() {
            return new Date().toLocaleTimeString('es-CL', {
                hour12: false
            });
        }

        function fmtFecha(valor) {
            if (!valor) return '—';
            const d = new Date(valor);
            if (Number.isNaN(d.getTime())) return String(valor);
            const pad = (n) => String(n).padStart(2, '0');
            return `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
        }

        function fmtMonto(monto) {
            const n = Number(monto) || 0;
            if (n <= 0) return '<span class="text-muted">—</span>';
            return '$' + n.toLocaleString('es-CL');
        }

        function escapeHtml(s) {
            return String(s ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        function valorOrden(item, column) {
            if (column === 'organismo') {
                return String(item.organismo || '').trim();
            }
            if (column === 'fecha_publicacion') {
                const d = new Date(item.fecha_publicacion || '');
                return Number.isNaN(d.getTime()) ? 0 : d.getTime();
            }
            if (column === 'fecha_cierre') {
                const d = new Date(item.fecha_cierre || '');
                return Number.isNaN(d.getTime()) ? 0 : d.getTime();
            }
            return Number(item.monto_presupuesto_clp) || 0;
        }

        function comparar(a, b) {
            const direction = sortState.direction === 'asc' ? 1 : -1;
            const column = sortState.column;
            const va = valorOrden(a, column);
            const vb = valorOrden(b, column);

            if (typeof va === 'string' || typeof vb === 'string') {
                const texto = String(va).localeCompare(String(vb), 'es', {
                    sensitivity: 'base'
                });
                if (texto !== 0) return texto * direction;
            } else if (va !== vb) {
                return (va - vb) * direction;
            }

            const ma = Number(a.monto_presupuesto_clp) || 0;
            const mb = Number(b.monto_presupuesto_clp) || 0;
            if (ma !== mb) return mb - ma;
            const tieneA = a.cantidad_productos != null && a.cantidad_productos !== '';
            const tieneB = b.cantidad_productos != null && b.cantidad_productos !== '';
            const pa = tieneA ? Number(a.cantidad_productos) : Number.MAX_SAFE_INTEGER;
            const pb = tieneB ? Number(b.cantidad_productos) : Number.MAX_SAFE_INTEGER;
            const na = Number.isFinite(pa) ? pa : Number.MAX_SAFE_INTEGER;
            const nb = Number.isFinite(pb) ? pb : Number.MAX_SAFE_INTEGER;
            if (na !== nb) return na - nb;
            return String(a.codigo || '').localeCompare(String(b.codigo || ''), 'es');
        }

        function actualizarIndicadoresOrden() {
            document.querySelectorAll('[data-sort-header]').forEach((th) => {
                const column = th.getAttribute('data-sort-header');
                const activo = column === sortState.column;
                th.setAttribute('aria-sort', activo ? (sortState.direction === 'asc' ? 'ascending' : 'descending') : 'none');
                const indicator = th.querySelector('.sort-indicator');
                if (indicator) {
                    indicator.textContent = activo ? (sortState.direction === 'asc' ? '↑' : '↓') : '↕';
                }
            });
        }

        function normalizarTexto(valor) {
            return String(valor || '')
                .normalize('NFD')
                .replace(/[\u0300-\u036f]/g, '')
                .toLowerCase()
                .trim();
        }

        /** Frases de coincidencia en orden alfabético (es). */
        function frasesOrdenadas(lista) {
            if (!Array.isArray(lista)) {
                return [];
            }
            return lista
                .map((f) => String(f || '').trim())
                .filter(Boolean)
                .sort((a, b) => a.localeCompare(b, 'es', { sensitivity: 'base' }));
        }

        function itemCoincidePalabraClave(item, criterio) {
            if (criterio === '') {
                return true;
            }
            const codigo = normalizarTexto(item.codigo);
            const nombre = normalizarTexto(item.nombre);
            if (codigo.includes(criterio) || nombre.includes(criterio)) {
                return true;
            }
            const frases = Array.isArray(item.palabras_coinciden) ? item.palabras_coinciden : [];
            if (frases.some((f) => normalizarTexto(f).includes(criterio))) {
                return true;
            }
            return normalizarTexto(item.coincidencia_detalle).includes(criterio);
        }

        function textoEncontradaCon(valor) {
            return normalizarTexto(String(valor || '').slice(0, 50));
        }

        function itemCoincideEncontradaCon(item, criterio) {
            if (criterio === '') {
                return true;
            }
            const frases = frasesOrdenadas(item.palabras_coinciden).join(' ');
            const detalle = String(item.coincidencia_detalle || '');
            return normalizarTexto(frases + ' ' + detalle).includes(criterio);
        }

        function itemVinculoProcesado(item) {
            if (!item) {
                return false;
            }
            if (item.vinculo_estado === 'procesada') {
                return true;
            }
            if (item.vinculo_estado === 'fallida' || item.vinculo_estado === 'pendiente') {
                return false;
            }
            const completo = item.vinculo_completo === true
                || item.vinculo_completo === 1
                || item.vinculo_completo === '1';
            if (!completo) {
                return false;
            }
            if (item.tiene_vinculo_preview === false) {
                return false;
            }
            if (item.tiene_vinculo_preview === true) {
                return true;
            }
            const preview = item.vinculo_preview_json;
            if (preview == null || preview === '') {
                return false;
            }
            return true;
        }

        function itemNecesitaVincular(item) {
            return !itemVinculoProcesado(item);
        }

        function htmlEstadoVinculoListado(item) {
            const codigoItem = String(item?.codigo || '').toUpperCase();
            if (cotizarEnCursoCodigo && codigoItem === cotizarEnCursoCodigo) {
                return '<div class="mt-1"><span class="badge text-bg-info">'
                    + '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>'
                    + 'Vinculando…</span></div>'
                    + (puedeBuscar ? htmlEstadoSyncParListado(item) : '');
            }
            const estado = String(item?.vinculo_estado || '').trim();
            let html = '';
            if (itemVinculoProcesado(item)) {
                const vinc = Number(item.productos_vinculados) || 0;
                const tot = Number(item.cantidad_productos) || 0;
                const pct = porcentajeVinculoItem(item) ?? 0;
                html = `<div class="opc-meta mt-1">Vinculados: <strong class="tabular-nums">${escapeHtml(String(vinc))}/${escapeHtml(String(tot))}</strong> (${escapeHtml(String(pct))}%)</div>`;
            } else if (estado === 'fallida' || (item?.vinculo_error && String(item.vinculo_error).trim() !== '')) {
                const msg = String(item.vinculo_error || 'Error al vincular').trim();
                html = `<div class="mt-1">
                    <span class="badge text-bg-danger">Vinculación fallida</span>
                    <div class="opc-meta text-danger mt-1" title="${escapeHtml(msg)}">${escapeHtml(msg)}</div>
                </div>`;
            } else {
                html = '<div class="mt-1"><span class="badge text-bg-warning">Vinculación pendiente</span></div>';
            }
            // Sync al par solo aplica en el sitio ANALISIS_ADMIN (origen del relay).
            return html + (puedeBuscar ? htmlEstadoSyncParListado(item) : '');
        }

        function htmlEstadoSyncParListado(item) {
            if (!puedeBuscar) {
                return '';
            }
            const syncEstado = String(item?.sync_par_estado || '').trim();
            if (!syncEstado) {
                return '';
            }
            const cuando = item?.sync_par_at ? formatearFechaSync(item.sync_par_at) : '';
            const err = String(item?.sync_par_error || '').trim();
            if (syncEstado === 'ok') {
                return `<div class="opc-meta mt-1 text-success" title="Réplica al sitio par OK">
                    <i class="bi bi-cloud-check"></i> Par: OK${cuando ? ' · ' + escapeHtml(cuando) : ''}
                </div>`;
            }
            if (syncEstado === 'error') {
                const msg = err || 'Error al sincronizar al par';
                return `<div class="mt-1">
                    <span class="badge text-bg-danger">Sync par falló</span>
                    <div class="opc-meta text-danger mt-1" title="${escapeHtml(msg)}">${escapeHtml(msg)}</div>
                </div>`;
            }
            if (syncEstado === 'omitido') {
                const msg = err || 'Sin preview; no se puede replicar como procesada';
                return `<div class="mt-1">
                    <span class="badge text-bg-secondary">Sync par omitido</span>
                    <div class="opc-meta text-muted mt-1" title="${escapeHtml(msg)}">${escapeHtml(msg)}</div>
                </div>`;
            }
            // pendiente
            return `<div class="mt-1">
                <span class="badge text-bg-warning">Sync par pendiente</span>
            </div>`;
        }

        function porcentajeVinculoItem(item) {
            if (!itemVinculoProcesado(item)) {
                return null;
            }
            if (item.porcentaje_vinculo != null && item.porcentaje_vinculo !== '') {
                return Number(item.porcentaje_vinculo) || 0;
            }
            const vinc = Number(item.productos_vinculados) || 0;
            const tot = Number(item.cantidad_productos) || 0;
            return tot > 0 ? Math.round((vinc / tot) * 100) : 0;
        }

        function parsePorcentajeFiltro(valor) {
            const raw = String(valor ?? '').trim();
            if (raw === '') {
                return null;
            }
            const n = Number(raw);
            if (!Number.isFinite(n)) {
                return null;
            }
            return Math.max(0, Math.min(100, Math.round(n)));
        }

        function rangoVinculoFiltro() {
            let desde = parsePorcentajeFiltro(filtroVinculoDesde ? filtroVinculoDesde.value : '');
            let hasta = parsePorcentajeFiltro(filtroVinculoHasta ? filtroVinculoHasta.value : '');
            if (desde == null && hasta == null) {
                return null;
            }
            if (desde != null && hasta != null && desde > hasta) {
                const tmp = desde;
                desde = hasta;
                hasta = tmp;
            }
            return { desde, hasta };
        }

        function itemCoincideVinculo(item, rango) {
            if (!rango) {
                return true;
            }
            if (!itemVinculoProcesado(item)) {
                return false;
            }
            const pct = porcentajeVinculoItem(item);
            if (pct == null || !Number.isFinite(pct)) {
                return false;
            }
            if (rango.desde != null && pct < rango.desde) {
                return false;
            }
            if (rango.hasta != null && pct > rango.hasta) {
                return false;
            }
            return true;
        }

        function itemCoincideCodigo(item, criterio) {
            if (criterio === '') {
                return true;
            }
            return normalizarTexto(item.codigo).includes(criterio);
        }

        function fechaItemMs(valor) {
            const raw = String(valor || '').trim();
            if (raw === '') {
                return null;
            }
            const d = new Date(raw);
            return Number.isNaN(d.getTime()) ? null : d.getTime();
        }

        function rangoFechaFiltro(inputDesde, inputHasta) {
            let rawDesde = inputDesde ? String(inputDesde.value || '').trim() : '';
            let rawHasta = inputHasta ? String(inputHasta.value || '').trim() : '';
            if (rawDesde === '' && rawHasta === '') {
                return null;
            }
            if (rawDesde !== '' && rawHasta !== '' && rawDesde > rawHasta) {
                const tmp = rawDesde;
                rawDesde = rawHasta;
                rawHasta = tmp;
            }
            const desde = rawDesde !== '' ? new Date(`${rawDesde}T00:00:00`).getTime() : null;
            const hasta = rawHasta !== '' ? new Date(`${rawHasta}T23:59:59.999`).getTime() : null;
            return { desde, hasta };
        }

        function itemCoincideFecha(valor, rango) {
            if (!rango) {
                return true;
            }
            const ms = fechaItemMs(valor);
            if (ms == null) {
                return false;
            }
            if (rango.desde != null && ms < rango.desde) {
                return false;
            }
            if (rango.hasta != null && ms > rango.hasta) {
                return false;
            }
            return true;
        }

        function itemCierraEn24h(item, ahoraMs, hastaMs) {
            const ms = fechaItemMs(item.fecha_cierre);
            if (ms == null) {
                return false;
            }
            return ms >= ahoraMs && ms <= hastaMs;
        }

        function contarCierre24h() {
            const ahoraMs = Date.now();
            const hastaMs = ahoraMs + (24 * 60 * 60 * 1000);
            let n = 0;
            porCodigo.forEach((item) => {
                if (itemCierraEn24h(item, ahoraMs, hastaMs)) {
                    n += 1;
                }
            });
            return n;
        }

        function actualizarUiCierre24h() {
            const n = contarCierre24h();
            if (badgeFiltroCierre24h) {
                badgeFiltroCierre24h.textContent = String(n);
            }
            if (btnFiltroCierre24h) {
                btnFiltroCierre24h.classList.toggle('is-active', filtroCierre24hActivo);
                btnFiltroCierre24h.setAttribute('aria-pressed', filtroCierre24hActivo ? 'true' : 'false');
                btnFiltroCierre24h.title = filtroCierre24hActivo
                    ? 'Quitar filtro: mostrar todas las cotizaciones'
                    : 'Mostrar solo cotizaciones que cierran en las próximas 24 horas';
            }
        }

        function itemsFiltrados() {
            const regionSel = filtroRegion ? String(filtroRegion.value || '').trim() : '';
            const organismoSel = filtroOrganismo ? normalizarTexto(filtroOrganismo.value) : '';
            const palabraSel = filtroPalabraClaveAplicado;
            const encontradaSel = filtroEncontradaConAplicado;
            const codigoSel = filtroCodigo ? normalizarTexto(filtroCodigo.value) : '';
            const vinculoRango = rangoVinculoFiltro();
            const pubRango = rangoFechaFiltro(filtroPubDesde, filtroPubHasta);
            const cierreRango = rangoFechaFiltro(filtroCierreDesde, filtroCierreHasta);
            let items = Array.from(porCodigo.values());
            if (regionSel !== '') {
                const codigoRegion = Number(regionSel);
                items = items.filter((item) => Number(item.region) === codigoRegion);
            }
            if (organismoSel !== '') {
                items = items.filter((item) => normalizarTexto(item.organismo).includes(organismoSel));
            }
            if (palabraSel !== '') {
                items = items.filter((item) => itemCoincidePalabraClave(item, palabraSel));
            }
            if (encontradaSel !== '') {
                items = items.filter((item) => itemCoincideEncontradaCon(item, encontradaSel));
            }
            if (codigoSel !== '') {
                items = items.filter((item) => itemCoincideCodigo(item, codigoSel));
            }
            if (vinculoRango) {
                items = items.filter((item) => itemCoincideVinculo(item, vinculoRango));
            }
            if (pubRango) {
                items = items.filter((item) => itemCoincideFecha(item.fecha_publicacion, pubRango));
            }
            if (cierreRango) {
                items = items.filter((item) => itemCoincideFecha(item.fecha_cierre, cierreRango));
            }
            if (filtroCierre24hActivo) {
                const ahoraMs = Date.now();
                const hastaMs = ahoraMs + (24 * 60 * 60 * 1000);
                items = items.filter((item) => itemCierraEn24h(item, ahoraMs, hastaMs));
            }
            return items.sort(comparar);
        }

        function aplicarFiltros() {
            filtroPalabraClaveAplicado = filtroPalabraClave ?
                normalizarTexto(filtroPalabraClave.value) :
                '';
            filtroEncontradaConAplicado = filtroEncontradaCon ?
                textoEncontradaCon(filtroEncontradaCon.value) :
                '';
            guardarFiltros();
            renderTabla(true);
        }

        function limpiarFiltros() {
            if (filtroRegion) filtroRegion.value = '';
            if (filtroOrganismo) filtroOrganismo.value = '';
            if (filtroPalabraClave) filtroPalabraClave.value = '';
            if (filtroEncontradaCon) filtroEncontradaCon.value = '';
            if (filtroVinculoDesde) filtroVinculoDesde.value = '';
            if (filtroVinculoHasta) filtroVinculoHasta.value = '';
            if (filtroCodigo) filtroCodigo.value = '';
            if (filtroPubDesde) filtroPubDesde.value = '';
            if (filtroPubHasta) filtroPubHasta.value = '';
            if (filtroCierreDesde) filtroCierreDesde.value = '';
            if (filtroCierreHasta) filtroCierreHasta.value = '';
            filtroCierre24hActivo = false;
            filtroPalabraClaveAplicado = '';
            filtroEncontradaConAplicado = '';
            guardarFiltros();
            renderTabla(true);
        }

        function leerFiltrosGuardados() {
            if (!FILTROS_STORAGE_KEY) {
                return null;
            }
            try {
                const raw = localStorage.getItem(FILTROS_STORAGE_KEY);
                if (!raw) {
                    return null;
                }
                const data = JSON.parse(raw);
                return data && typeof data === 'object' ? data : null;
            } catch (e) {
                return null;
            }
        }

        function guardarFiltros() {
            if (!FILTROS_STORAGE_KEY) {
                return;
            }
            try {
                localStorage.setItem(FILTROS_STORAGE_KEY, JSON.stringify({
                    region: filtroRegion ? String(filtroRegion.value || '') : '',
                    organismo: filtroOrganismo ? String(filtroOrganismo.value || '') : '',
                    palabra_clave: filtroPalabraClave ? String(filtroPalabraClave.value || '') : '',
                    palabra_clave_aplicada: filtroPalabraClaveAplicado,
                    encontrada_con: filtroEncontradaCon ? String(filtroEncontradaCon.value || '').slice(0, 50) : '',
                    encontrada_con_aplicada: filtroEncontradaConAplicado,
                    vinculo_desde: filtroVinculoDesde ? String(filtroVinculoDesde.value || '') : '',
                    vinculo_hasta: filtroVinculoHasta ? String(filtroVinculoHasta.value || '') : '',
                    codigo: filtroCodigo ? String(filtroCodigo.value || '') : '',
                    pub_desde: filtroPubDesde ? String(filtroPubDesde.value || '') : '',
                    pub_hasta: filtroPubHasta ? String(filtroPubHasta.value || '') : '',
                    cierre_desde: filtroCierreDesde ? String(filtroCierreDesde.value || '') : '',
                    cierre_hasta: filtroCierreHasta ? String(filtroCierreHasta.value || '') : '',
                    cierre_24h: filtroCierre24hActivo === true,
                    pagina: paginaActual,
                    sort_column: sortState.column,
                    sort_direction: sortState.direction,
                }));
            } catch (e) {
                // localStorage no disponible
            }
        }

        function paramsRetornoOportunidades() {
            const q = new URLSearchParams();
            q.set('from', 'oportunidades');
            const setIf = (key, val) => {
                const s = String(val ?? '').trim();
                if (s !== '') {
                    q.set(key, s);
                }
            };
            setIf('op_region', filtroRegion?.value);
            setIf('op_organismo', filtroOrganismo?.value);
            setIf('op_palabra_clave', filtroPalabraClave?.value);
            setIf('op_palabra_clave_aplicada', filtroPalabraClaveAplicado);
            setIf('op_encontrada_con', filtroEncontradaCon ? String(filtroEncontradaCon.value || '').slice(0, 50) : '');
            setIf('op_encontrada_con_aplicada', filtroEncontradaConAplicado);
            setIf('op_vinculo_desde', filtroVinculoDesde?.value);
            setIf('op_vinculo_hasta', filtroVinculoHasta?.value);
            setIf('op_codigo', filtroCodigo?.value);
            setIf('op_pub_desde', filtroPubDesde?.value);
            setIf('op_pub_hasta', filtroPubHasta?.value);
            setIf('op_cierre_desde', filtroCierreDesde?.value);
            setIf('op_cierre_hasta', filtroCierreHasta?.value);
            if (filtroCierre24hActivo) {
                q.set('op_cierre_24h', '1');
            }
            if (paginaActual > 1) {
                q.set('op_page', String(paginaActual));
            }
            if (sortState.column && sortState.column !== 'presupuesto') {
                q.set('op_sort_column', sortState.column);
            }
            if (sortState.direction && sortState.direction !== 'desc') {
                q.set('op_sort_direction', sortState.direction);
            }
            if (PAGE_SIZE !== 20) {
                q.set('op_por_pagina', String(PAGE_SIZE));
            }
            return q;
        }

        function hrefIrACotizar(codigo) {
            const codigoNorm = String(codigo || '').trim();
            if (!codigoNorm) {
                return '';
            }
            const q = paramsRetornoOportunidades();
            q.set('codigo', codigoNorm);
            return `${urls.cotizarBase}?${q.toString()}`;
        }

        function leerFiltrosDesdeUrl() {
            const params = new URLSearchParams(window.location.search);
            const tieneOp = [...params.keys()].some((k) => k.startsWith('op_'));
            if (!tieneOp) {
                return null;
            }
            const pagina = Number.parseInt(String(params.get('op_page') || '1'), 10);
            return {
                region: params.get('op_region') || '',
                organismo: params.get('op_organismo') || '',
                palabra_clave: params.get('op_palabra_clave') || '',
                palabra_clave_aplicada: params.get('op_palabra_clave_aplicada') || '',
                encontrada_con: params.get('op_encontrada_con') || '',
                encontrada_con_aplicada: params.get('op_encontrada_con_aplicada') || '',
                vinculo_desde: params.get('op_vinculo_desde') || '',
                vinculo_hasta: params.get('op_vinculo_hasta') || '',
                codigo: params.get('op_codigo') || '',
                pub_desde: params.get('op_pub_desde') || '',
                pub_hasta: params.get('op_pub_hasta') || '',
                cierre_desde: params.get('op_cierre_desde') || '',
                cierre_hasta: params.get('op_cierre_hasta') || '',
                cierre_24h: params.get('op_cierre_24h') === '1',
                pagina: Number.isFinite(pagina) && pagina > 0 ? pagina : 1,
                sort_column: params.get('op_sort_column') || 'presupuesto',
                sort_direction: params.get('op_sort_direction') || 'desc',
                por_pagina: params.get('op_por_pagina') || '',
            };
        }

        function limpiarParamsRetornoUrl() {
            const params = new URLSearchParams(window.location.search);
            let cambio = false;
            [...params.keys()].forEach((key) => {
                if (key.startsWith('op_')) {
                    params.delete(key);
                    cambio = true;
                }
            });
            if (!cambio) {
                return;
            }
            const qs = params.toString();
            const next = window.location.pathname + (qs ? `?${qs}` : '') + window.location.hash;
            history.replaceState({}, '', next);
        }

        function aplicarDatosFiltros(data) {
            if (!data) {
                return;
            }
            if (filtroRegion && data.region != null) {
                filtroRegion.value = String(data.region || '');
            }
            if (filtroOrganismo && data.organismo != null) {
                filtroOrganismo.value = String(data.organismo || '');
            }
            if (filtroPalabraClave && data.palabra_clave != null) {
                filtroPalabraClave.value = String(data.palabra_clave || '');
            }
            if (filtroEncontradaCon && data.encontrada_con != null) {
                filtroEncontradaCon.value = String(data.encontrada_con || '').slice(0, 50);
            }
            if (filtroVinculoDesde && data.vinculo_desde != null) {
                filtroVinculoDesde.value = String(data.vinculo_desde || '');
            }
            if (filtroVinculoHasta && data.vinculo_hasta != null) {
                filtroVinculoHasta.value = String(data.vinculo_hasta || '');
            }
            if (filtroCodigo && data.codigo != null) {
                filtroCodigo.value = String(data.codigo || '');
            }
            if (filtroPubDesde && data.pub_desde != null) {
                filtroPubDesde.value = String(data.pub_desde || '');
            }
            if (filtroPubHasta && data.pub_hasta != null) {
                filtroPubHasta.value = String(data.pub_hasta || '');
            }
            if (filtroCierreDesde && data.cierre_desde != null) {
                filtroCierreDesde.value = String(data.cierre_desde || '');
            }
            if (filtroCierreHasta && data.cierre_hasta != null) {
                filtroCierreHasta.value = String(data.cierre_hasta || '');
            }
            filtroCierre24hActivo = data.cierre_24h === true;
            filtroPalabraClaveAplicado = data.palabra_clave_aplicada != null ?
                String(data.palabra_clave_aplicada || '') :
                (filtroPalabraClave ? normalizarTexto(filtroPalabraClave.value) : '');
            filtroEncontradaConAplicado = data.encontrada_con_aplicada != null ?
                textoEncontradaCon(data.encontrada_con_aplicada) :
                (filtroEncontradaCon ? textoEncontradaCon(filtroEncontradaCon.value) : '');
            const paginaGuardada = Number.parseInt(String(data.pagina || ''), 10);
            if (Number.isFinite(paginaGuardada) && paginaGuardada > 0) {
                paginaActual = paginaGuardada;
            }
            if (data.sort_column) {
                sortState.column = String(data.sort_column);
            }
            if (data.sort_direction === 'asc' || data.sort_direction === 'desc') {
                sortState.direction = data.sort_direction;
            }
            const porPagina = Number.parseInt(String(data.por_pagina || ''), 10);
            if (Number.isFinite(porPagina) && porPagina > 0) {
                PAGE_SIZE = normalizarPageSize(porPagina);
                if (selectPorPagina) {
                    selectPorPagina.value = String(PAGE_SIZE);
                }
            }
        }

        function restaurarFiltros() {
            const desdeUrl = leerFiltrosDesdeUrl();
            aplicarDatosFiltros(desdeUrl || leerFiltrosGuardados());
            if (desdeUrl) {
                guardarFiltros();
                limpiarParamsRetornoUrl();
            }
        }

        function leerVisitasLocales() {
            if (!VISITAS_STORAGE_KEY) {
                return {};
            }
            try {
                const raw = localStorage.getItem(VISITAS_STORAGE_KEY);
                if (!raw) {
                    return {};
                }
                const data = JSON.parse(raw);
                return data && typeof data === 'object' ? data : {};
            } catch (e) {
                return {};
            }
        }

        function leerMapaLocal(storageKey, legacyKey) {
            if (!storageKey) {
                return {};
            }
            try {
                const raw = localStorage.getItem(storageKey);
                if (raw) {
                    const parsed = JSON.parse(raw);
                    return parsed && typeof parsed === 'object' ? parsed : {};
                }
                if (legacyKey) {
                    const leg = localStorage.getItem(legacyKey);
                    if (leg) {
                        const parsed = JSON.parse(leg);
                        return parsed && typeof parsed === 'object' ? parsed : {};
                    }
                }
                return {};
            } catch (e) {
                return {};
            }
        }

        function guardarMapaLocal(storageKey, mapa) {
            if (!storageKey) {
                return;
            }
            try {
                localStorage.setItem(storageKey, JSON.stringify(mapa || {}));
            } catch (e) {
                // localStorage no disponible
            }
        }

        function leerCotizarIaEjecLocales() {
            return leerMapaLocal(COTIZAR_IA_EJEC_STORAGE_KEY, COTIZAR_IA_LEGACY_STORAGE_KEY);
        }

        function guardarCotizarIaEjecLocales(mapa) {
            guardarMapaLocal(COTIZAR_IA_EJEC_STORAGE_KEY, mapa);
        }

        function leerCotizarIaAplicLocales() {
            return leerMapaLocal(COTIZAR_IA_APLIC_STORAGE_KEY, null);
        }

        function guardarCotizarIaAplicLocales(mapa) {
            guardarMapaLocal(COTIZAR_IA_APLIC_STORAGE_KEY, mapa);
        }

        function guardarVisitasLocales(mapa) {
            if (!VISITAS_STORAGE_KEY) {
                return;
            }
            try {
                localStorage.setItem(VISITAS_STORAGE_KEY, JSON.stringify(mapa || {}));
            } catch (e) {
                // localStorage no disponible
            }
        }

        function leerAdjuntosLocales() {
            if (!ADJUNTOS_STORAGE_KEY) {
                return null;
            }
            try {
                const raw = sessionStorage.getItem(ADJUNTOS_STORAGE_KEY);
                if (!raw) {
                    return null;
                }
                const data = JSON.parse(raw);
                return data && typeof data === 'object' ? data : null;
            } catch (_e) {
                return null;
            }
        }

        function guardarAdjuntosLocales() {
            if (!ADJUNTOS_STORAGE_KEY) {
                return;
            }
            try {
                sessionStorage.setItem(ADJUNTOS_STORAGE_KEY, JSON.stringify({
                    conteos: { ...adjuntosPorCodigo },
                    archivos: { ...adjuntosArchivosPorCodigo },
                    consultados: Object.keys(adjuntosConsultados).filter((k) => adjuntosConsultados[k]),
                }));
            } catch (_e) {
                // sessionStorage no disponible
            }
        }

        function fusionarAdjuntosDesdeEstado(nuevosConteos, nuevosArchivos, nuevosConsultados) {
            Object.entries(nuevosArchivos || {}).forEach(([cod, lista]) => {
                const limpios = Array.isArray(lista)
                    ? lista.map((x) => String(x || '')).filter(Boolean)
                    : [];
                const actuales = adjuntosArchivosPorCodigo[cod];
                const yaHay = Array.isArray(actuales) && actuales.length > 0;
                if (limpios.length > 0) {
                    adjuntosArchivosPorCodigo[cod] = limpios;
                    adjuntosPorCodigo[cod] = limpios.length;
                } else if (! yaHay && adjuntosArchivosPorCodigo[cod] == null) {
                    adjuntosArchivosPorCodigo[cod] = [];
                }
            });
            Object.entries(nuevosConteos || {}).forEach(([cod, n]) => {
                const nombres = adjuntosArchivosPorCodigo[cod];
                if (Array.isArray(nombres) && nombres.length > 0) {
                    adjuntosPorCodigo[cod] = nombres.length;
                    return;
                }
                const num = Number(n) || 0;
                if (num > 0 || adjuntosPorCodigo[cod] == null) {
                    adjuntosPorCodigo[cod] = num;
                }
            });
            Object.keys(nuevosConsultados || {}).forEach((cod) => {
                adjuntosConsultados[cod] = true;
            });
        }

        function restaurarAdjuntosLocales() {
            const data = leerAdjuntosLocales();
            if (!data) {
                return false;
            }
            const conteos = data.conteos && typeof data.conteos === 'object' ? data.conteos : {};
            const archivos = data.archivos && typeof data.archivos === 'object' ? data.archivos : {};
            Object.entries(conteos).forEach(([cod, n]) => {
                adjuntosPorCodigo[String(cod).toUpperCase()] = Number(n) || 0;
            });
            Object.entries(archivos).forEach(([cod, lista]) => {
                adjuntosArchivosPorCodigo[String(cod).toUpperCase()] = Array.isArray(lista)
                    ? lista.map((x) => String(x || '')).filter(Boolean)
                    : [];
            });
            (Array.isArray(data.consultados) ? data.consultados : []).forEach((cod) => {
                adjuntosConsultados[String(cod).toUpperCase()] = true;
            });
            Object.keys(adjuntosPorCodigo).forEach((cod) => {
                adjuntosConsultados[cod] = true;
            });
            return Object.keys(adjuntosPorCodigo).length > 0
                || Object.keys(adjuntosArchivosPorCodigo).length > 0;
        }

        function incrementarVisitaLocal(codigo) {
            const codigoNorm = String(codigo || '').toUpperCase().trim();
            if (!codigoNorm || !VISITAS_STORAGE_KEY || !filtrosUserId) {
                return 0;
            }
            const onceKey = `cotiz.oportunidad_visita_once.${filtrosUserId}.${codigoNorm}`;
            try {
                sessionStorage.setItem(onceKey, String(Date.now()));
            } catch (e) {
                // sessionStorage no disponible
            }
            const mapa = leerVisitasLocales();
            const veces = (Number(mapa[codigoNorm]) || 0) + 1;
            mapa[codigoNorm] = veces;
            guardarVisitasLocales(mapa);
            const item = porCodigo.get(codigoNorm);
            if (item) {
                item.visitas_usuario = Math.max(Number(item.visitas_usuario) || 0, veces);
            }
            return veces;
        }

        function registrarVisitaServidor(codigo) {
            const codigoNorm = String(codigo || '').toUpperCase().trim();
            if (!codigoNorm || !urls.visita || !csrf) {
                return;
            }
            const body = new FormData();
            body.append('_token', csrf);
            body.append('codigo', codigoNorm);
            fetch(urls.visita, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body,
            }).then((res) => res.json().catch(() => ({}))).then((data) => {
                if (!data || !data.ok) {
                    return;
                }
                const veces = Number(data.visitas_usuario) || 0;
                const item = porCodigo.get(codigoNorm);
                if (item && veces > 0) {
                    item.visitas_usuario = Math.max(Number(item.visitas_usuario) || 0, veces);
                    const mapa = leerVisitasLocales();
                    mapa[codigoNorm] = Math.max(Number(mapa[codigoNorm]) || 0, veces);
                    guardarVisitasLocales(mapa);
                    if (cotizarEnCursoCodigo && cotizarEnCursoCodigo === codigoNorm) {
                        return;
                    }
                    renderTabla(false);
                }
            }).catch(() => {
                // silencioso: el contador local ya quedó
            });
        }

        async function confirmarEliminar(codigo) {
            const msg = `¿Eliminar la oportunidad «${codigo}»?\nSe borrará también en el sitio par.`;
            if (window.AdminDialog?.confirm) {
                return AdminDialog.confirm(msg, {
                    title: 'Eliminar oportunidad',
                    type: 'danger',
                    okText: 'Eliminar',
                });
            }
            return window.confirm(msg);
        }

        async function eliminarOportunidad(codigo, btn) {
            const codigoNorm = String(codigo || '').toUpperCase().trim();
            if (!puedeEliminar || !urls.eliminar || !csrf || !codigoNorm) {
                return;
            }
            const ok = await confirmarEliminar(codigoNorm);
            if (!ok) {
                return;
            }

            const labelPrev = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Eliminando…';
            }

            try {
                const res = await fetch(urls.eliminar, {
                    method: 'DELETE',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrf,
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ codigo: codigoNorm }),
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data.ok) {
                    const err = (data && data.error) ? data.error : 'No se pudo eliminar.';
                    if (window.AdminDialog?.alert) {
                        await AdminDialog.alert(err, { title: 'Eliminar oportunidad', type: 'danger' });
                    } else {
                        window.alert(err);
                    }
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = labelPrev;
                    }
                    return;
                }
                porCodigo.delete(codigoNorm);
                renderTabla(false);
                if (data.pendiente_sync && window.AdminDialog?.alert) {
                    await AdminDialog.alert(
                        data.mensaje || 'Eliminada localmente; sync al par pendiente.',
                        { title: 'Eliminar oportunidad', type: 'warning' },
                    );
                }
            } catch (e) {
                const err = e && e.message ? e.message : 'Error de red al eliminar.';
                if (window.AdminDialog?.alert) {
                    await AdminDialog.alert(err, { title: 'Eliminar oportunidad', type: 'danger' });
                } else {
                    window.alert(err);
                }
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = labelPrev;
                }
            }
        }

        function urlAdjuntos(base, codigo) {
            return String(base || '').replace('__CODIGO__', encodeURIComponent(codigo));
        }

        async function hidratarAdjuntosPagina(itemsPagina) {
            if (!puedeAdjuntos || !urls.adjuntosListarBase || !Array.isArray(itemsPagina)) {
                return;
            }
            if (hidratacionAdjuntosEnCurso) {
                return;
            }
            const faltantes = itemsPagina
                .map((item) => String(item?.codigo || '').toUpperCase().trim())
                .filter((cod) => {
                    if (!cod || adjuntosListarHecho[cod] || adjuntosListarEnCurso[cod]) {
                        return false;
                    }
                    const nombres = adjuntosArchivosPorCodigo[cod];
                    return !(Array.isArray(nombres) && nombres.length > 0);
                });
            if (faltantes.length === 0) {
                return;
            }
            hidratacionAdjuntosEnCurso = true;
            let cambio = false;
            try {
                const consultarUno = async (cod) => {
                    adjuntosListarEnCurso[cod] = true;
                    try {
                        const res = await fetch(urlAdjuntos(urls.adjuntosListarBase, cod) + '?nombres_solo=1', {
                            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            credentials: 'same-origin',
                        });
                        const data = await res.json().catch(() => ({}));
                        if (!res.ok || !data.ok) {
                            return;
                        }
                        adjuntosListarHecho[cod] = true;
                        const nombres = (Array.isArray(data.archivos) ? data.archivos : [])
                            .map((a) => String(a && a.nombre ? a.nombre : a || ''))
                            .filter(Boolean);
                        adjuntosArchivosPorCodigo[cod] = nombres;
                        adjuntosPorCodigo[cod] = nombres.length;
                        if (data.consultado || nombres.length > 0) {
                            adjuntosConsultados[cod] = true;
                        }
                        if (nombres.length > 0) {
                            cambio = true;
                        }
                    } catch (_e) {
                        // se reintenta al cambiar de página
                    } finally {
                        delete adjuntosListarEnCurso[cod];
                    }
                };
                let siguiente = 0;
                const trabajadores = Array.from(
                    { length: Math.min(ADJUNTOS_LISTAR_CONCURRENCIA, faltantes.length) },
                    async () => {
                        while (siguiente < faltantes.length) {
                            const i = siguiente;
                            siguiente += 1;
                            await consultarUno(faltantes[i]);
                        }
                    }
                );
                await Promise.all(trabajadores);
            } finally {
                hidratacionAdjuntosEnCurso = false;
            }
            if (cambio) {
                guardarAdjuntosLocales();
                renderTabla(false);
            }
        }

        const PURGE_MENSAJE_PENDIENTE = 'Pendiente — inicia automáticamente tras procesar adjuntos MP.';

        function pintarPanelAdjuntos(data) {
            const card = document.getElementById('sync-adjuntos-estado');
            if (!card) return;
            const badge = document.getElementById('sync-adj-badge');
            const resumenEl = document.getElementById('sync-adj-resumen');
            const limpiezaEl = document.getElementById('sync-adj-limpieza');
            const bar = document.getElementById('sync-adj-progreso-bar');
            const errorEl = document.getElementById('sync-adj-error');
            const contador = document.getElementById('sync-adj-detalle-contador');
            const tbody = document.getElementById('sync-adj-fallos-tbody');
            const corrida = (data && data.corrida && typeof data.corrida === 'object') ? data.corrida : null;
            const purge = (corrida && corrida.purge && typeof corrida.purge === 'object') ? corrida.purge : null;
            const purgeActivo = purge && (purge.estado === 'pending' || purge.estado === 'running');
            const metaEl = document.getElementById('sync-adj-meta-resumen');
            const inicioEl = document.getElementById('sync-adj-inicio');
            const finEl = document.getElementById('sync-adj-fin');
            const duracionEl = document.getElementById('sync-adj-duracion');
            const ultimaEl = document.getElementById('sync-adj-ultima');
            const actualEl = document.getElementById('sync-adj-actual');
            const actualCodigoEl = document.getElementById('sync-adj-actual-codigo');
            const actualProgresoEl = document.getElementById('sync-adj-actual-progreso');
            const pasoActual = (corrida && corrida.paso_actual && typeof corrida.paso_actual === 'object')
                ? corrida.paso_actual
                : null;
            const purgePasoActual = (purge && purge.paso_actual && typeof purge.paso_actual === 'object')
                ? purge.paso_actual
                : null;
            const r = (data && data.resumen && typeof data.resumen === 'object') ? data.resumen : {};
            const total = Number(r.total) || 0;
            const consultados = Number(r.consultados) || 0;
            const conArchivos = Number(r.con_archivos) || 0;
            const sinAdjuntos = Number(r.sin_adjuntos) || 0;
            const pendientesCorrida = data?.pendientes_corrida != null ? Number(data.pendientes_corrida) : null;
            const pendientes = pendientesCorrida != null && !Number.isNaN(pendientesCorrida)
                ? pendientesCorrida
                : (Number(r.pendientes) || 0);
            const pendientesCodigos = Array.isArray(r.pendientes_codigos) ? r.pendientes_codigos : [];
            const fallos = Array.isArray(r.fallos) ? r.fallos : (Array.isArray(data?.fallos) ? data.fallos : []);
            const fallosCount = Number(r.fallos_count) || fallos.length;
            const corridaRunning = corrida && corrida.estado === 'running';
            adjuntosCorridaActiva = Boolean(corridaRunning || purgeActivo);
            const pct = corridaRunning
                ? Math.min(100, Number(corrida.progreso) || 0)
                : (total > 0 ? Math.min(100, Math.round((consultados / total) * 100)) : (consultados > 0 ? 100 : 0));

            if (badge) {
                if (corridaRunning) {
                    badge.textContent = 'en curso';
                    badge.className = 'badge text-bg-primary';
                } else if (purgeActivo) {
                    badge.textContent = 'limpieza';
                    badge.className = 'badge text-bg-info';
                } else if (r.configurado === false) {
                    badge.textContent = 'sin R2';
                    badge.className = 'badge text-bg-secondary';
                } else if (fallosCount > 0) {
                    badge.textContent = `${fallosCount} fallida${fallosCount === 1 ? '' : 's'}`;
                    badge.className = 'badge text-bg-danger';
                } else if (pendientes > 0) {
                    badge.textContent = `${pendientes} pendiente${pendientes === 1 ? '' : 's'}`;
                    badge.className = 'badge text-bg-warning';
                } else {
                    badge.textContent = 'al día';
                    badge.className = 'badge text-bg-success';
                }
            }
            if (resumenEl) {
                if (data && data.ok === false) {
                    resumenEl.textContent = String(data.error || 'No se pudo cargar el estado de adjuntos.');
                } else if (corridaRunning) {
                    const proc = Number(corrida.pasos_procesados) || 0;
                    const tot = Number(corrida.total_pasos) || 0;
                    const codActual = String(pasoActual?.codigo || '').trim();
                    const msg = String(corrida.mensaje || 'Procesando adjuntos…').trim();
                    if (codActual) {
                        resumenEl.textContent = `Descargando adjuntos de ${codActual} (${proc}/${tot})`;
                    } else {
                        resumenEl.textContent = `${msg} (${proc}/${tot})`;
                    }
                } else if (purgeActivo) {
                    const codPurge = String(purgePasoActual?.codigo || '').trim();
                    const idxPurge = Number(purgePasoActual?.indice) || 0;
                    const totPurge = Number(purgePasoActual?.total) || Number(purge?.total_pasos) || 0;
                    if (codPurge && codPurge !== '—') {
                        resumenEl.textContent = `Limpieza: eliminando ${codPurge} (${idxPurge}/${totPurge})`;
                    } else {
                        resumenEl.textContent = String(purge?.mensaje || 'Limpieza de adjuntos cerrados…');
                    }
                } else if (r.configurado === false) {
                    resumenEl.textContent = 'R2 adjuntos no configurado.';
                } else if (total === 0 && consultados === 0) {
                    resumenEl.textContent = 'Sin cotizaciones vigentes.';
                } else if (data?.meta && consultados === 0 && total > 0) {
                    resumenEl.textContent = `${total} cotización${total === 1 ? '' : 'es'} vigente${total === 1 ? '' : 's'}`
                        + ` · indexando adjuntos en almacenamiento…`;
                } else {
                    let texto = `Consultadas ${consultados} de ${total}`
                        + ` · ${conArchivos} con archivo`
                        + ` · ${sinAdjuntos} sin adjuntos`
                        + (fallosCount > 0 ? ` · ${fallosCount} fallida${fallosCount === 1 ? '' : 's'}` : '');
                    if (pendientes > 0 && pendientesCodigos.length > 0) {
                        texto += ` · pendiente: ${pendientesCodigos.slice(0, 3).join(', ')}`;
                        if (pendientesCodigos.length > 3) {
                            texto += ` (+${pendientesCodigos.length - 3})`;
                        }
                    }
                    resumenEl.textContent = texto;
                }
            }
            adjInicioMs = corrida ? msDeIso(corrida.inicio) : null;
            adjFinMs = corrida && corrida.estado !== 'running' ? msDeIso(corrida.fin) : null;
            if (metaEl) {
                const mostrarMeta = Boolean(
                    corrida && (adjInicioMs || adjFinMs || corridaRunning || corrida.estado === 'completed'),
                );
                metaEl.classList.toggle('d-none', !mostrarMeta);
            }
            if (inicioEl) {
                inicioEl.textContent = adjInicioMs ? formatearFechaHora(corrida.inicio) : '—';
            }
            if (finEl) {
                if (corridaRunning) {
                    finEl.textContent = '—';
                } else {
                    finEl.textContent = adjFinMs ? formatearFechaHora(corrida.fin) : '—';
                }
            }
            if (duracionEl) {
                if (corridaRunning && adjInicioMs) {
                    duracionEl.textContent = formatearDuracionSegs(
                        Math.max(0, Math.floor((Date.now() - adjInicioMs) / 1000)),
                    );
                } else {
                    const duracionTexto = corrida && (corrida.duracion_texto
                        || (corrida.duracion_segundos != null ? formatearDuracionSegs(corrida.duracion_segundos) : null));
                    duracionEl.textContent = duracionTexto || '—';
                }
            }
            if (ultimaEl) {
                const ultima = corrida?.ultima_actividad ? new Date(corrida.ultima_actividad) : null;
                ultimaEl.textContent = ultima && !Number.isNaN(ultima.getTime())
                    ? ultima.toLocaleTimeString('es-CL', { hour12: false })
                    : '—';
            }
            if (actualEl && actualCodigoEl && actualProgresoEl) {
                const cod = String(pasoActual?.codigo || '').trim();
                const indice = Number(pasoActual?.indice) || 0;
                const totalPaso = Number(pasoActual?.total) || Number(corrida?.total_pasos) || 0;
                if (corridaRunning && cod) {
                    actualEl.classList.remove('d-none');
                    actualCodigoEl.textContent = cod;
                    actualProgresoEl.textContent = totalPaso > 0
                        ? `(${indice > 0 ? indice : (Number(corrida.pasos_procesados) || 0) + 1}/${totalPaso})`
                        : '';
                } else {
                    actualEl.classList.add('d-none');
                    actualCodigoEl.textContent = '—';
                    actualProgresoEl.textContent = '';
                }
            }
            if (limpiezaEl) {
                const purgeWrap = document.getElementById('sync-adj-limpieza-wrap');
                const purgeBadge = document.getElementById('sync-adj-purge-badge');
                const purgeActualEl = document.getElementById('sync-adj-purge-actual');
                const purgeActualCodigoEl = document.getElementById('sync-adj-purge-actual-codigo');
                const purgeActualProgresoEl = document.getElementById('sync-adj-purge-actual-progreso');
                const purgeMetaEl = document.getElementById('sync-adj-purge-meta');
                const purgeInicioEl = document.getElementById('sync-adj-purge-inicio');
                const purgeFinEl = document.getElementById('sync-adj-purge-fin');
                const purgeDuracionEl = document.getElementById('sync-adj-purge-duracion');
                const purgeUltimaEl = document.getElementById('sync-adj-purge-ultima');
                if (purgeWrap) {
                    purgeWrap.classList.remove('d-none');
                }
                if (purgeBadge) {
                    if (purgeActivo) {
                        purgeBadge.textContent = purge.estado === 'pending' ? 'encolada' : 'en curso';
                        purgeBadge.className = 'badge ms-1 ' + (purge.estado === 'pending' ? 'text-bg-secondary' : 'text-bg-info');
                    } else if (purge?.estado === 'error') {
                        purgeBadge.textContent = 'con error';
                        purgeBadge.className = 'badge ms-1 text-bg-danger';
                    } else if (purge?.estado === 'completed' || purge?.estado === 'skipped') {
                        purgeBadge.textContent = 'terminada';
                        purgeBadge.className = 'badge ms-1 text-bg-success';
                    } else {
                        purgeBadge.textContent = 'pendiente';
                        purgeBadge.className = 'badge ms-1 text-bg-secondary';
                    }
                }

                purgeInicioMs = purge ? msDeIso(purge.inicio) : null;
                purgeFinMs = purge && !purgeActivo ? msDeIso(purge.fin) : null;

                if (purgeMetaEl) {
                    purgeMetaEl.classList.toggle('d-none', !purgeInicioMs && !purgeActivo && !purgeFinMs);
                }
                if (purgeInicioEl) {
                    purgeInicioEl.textContent = purgeInicioMs ? formatearFechaHora(purge.inicio) : '—';
                }
                if (purgeFinEl) {
                    purgeFinEl.textContent = purgeActivo ? '—' : (purgeFinMs ? formatearFechaHora(purge.fin) : '—');
                }
                if (purgeDuracionEl) {
                    if (purgeActivo && purgeInicioMs) {
                        purgeDuracionEl.textContent = formatearDuracionSegs(
                            Math.max(0, Math.floor((Date.now() - purgeInicioMs) / 1000)),
                        );
                    } else {
                        const purgeDuracionTexto = purge && (purge.duracion_texto
                            || (purge.duracion_segundos != null ? formatearDuracionSegs(purge.duracion_segundos) : null));
                        purgeDuracionEl.textContent = purgeDuracionTexto || '—';
                    }
                }
                if (purgeUltimaEl) {
                    const ultimaPurge = purge?.ultima_actividad ? new Date(purge.ultima_actividad) : null;
                    purgeUltimaEl.textContent = ultimaPurge && !Number.isNaN(ultimaPurge.getTime())
                        ? ultimaPurge.toLocaleTimeString('es-CL', { hour12: false })
                        : '—';
                }
                if (purgeActualEl && purgeActualCodigoEl && purgeActualProgresoEl) {
                    const codPurge = String(purgePasoActual?.codigo || '').trim();
                    const indicePurge = Number(purgePasoActual?.indice) || 0;
                    const totalPurge = Number(purgePasoActual?.total) || Number(purge?.total_pasos) || 0;
                    if (purgeActivo && codPurge && codPurge !== '—') {
                        purgeActualEl.classList.remove('d-none');
                        purgeActualCodigoEl.textContent = codPurge;
                        purgeActualProgresoEl.textContent = totalPurge > 0
                            ? `(${indicePurge > 0 ? indicePurge : 1}/${totalPurge})`
                            : '';
                    } else if (purgeActivo && purge.estado === 'pending') {
                        purgeActualEl.classList.remove('d-none');
                        purgeActualCodigoEl.textContent = '—';
                        purgeActualProgresoEl.textContent = '(esperando worker)';
                    } else {
                        purgeActualEl.classList.add('d-none');
                        purgeActualCodigoEl.textContent = '—';
                        purgeActualProgresoEl.textContent = '';
                    }
                }

                const purgeMsg = String(purge?.mensaje || '').trim();
                if (purgeMsg) {
                    limpiezaEl.textContent = purgeMsg;
                } else if (purgeActivo) {
                    limpiezaEl.textContent = purge?.estado === 'pending'
                        ? 'Limpieza encolada; esperando worker…'
                        : 'Eliminando adjuntos de cotizaciones cerradas…';
                } else if (corridaRunning) {
                    limpiezaEl.textContent = 'En espera — corre al terminar la descarga de adjuntos MP.';
                } else {
                    limpiezaEl.textContent = PURGE_MENSAJE_PENDIENTE;
                }
                limpiezaEl.classList.remove('d-none');
            } else {
                purgeInicioMs = purge ? msDeIso(purge.inicio) : null;
                purgeFinMs = purge && !purgeActivo ? msDeIso(purge.fin) : null;
            }
            if (bar) {
                bar.style.width = `${pct}%`;
                bar.setAttribute('aria-valuenow', String(pct));
                bar.classList.toggle('progress-bar-animated', corridaRunning || purgeActivo);
                bar.classList.toggle('bg-danger', !corridaRunning && !purgeActivo && fallosCount > 0 && pendientes > 0);
                bar.classList.toggle('bg-success', !corridaRunning && !purgeActivo && fallosCount === 0);
                bar.classList.toggle('bg-warning', !corridaRunning && !purgeActivo && fallosCount > 0 && pendientes === 0);
                bar.classList.toggle('bg-primary', corridaRunning);
                bar.classList.toggle('bg-info', !corridaRunning && purgeActivo);
            }
            if (btnIniciarAdjuntos) {
                const mostrar = !corridaRunning && pendientes > 0 && r.configurado !== false && Boolean(urls.iniciarAdjuntos);
                btnIniciarAdjuntos.classList.toggle('d-none', !mostrar);
                btnIniciarAdjuntos.disabled = corridaRunning;
            }
            if (btnCancelarAdjuntos) {
                btnCancelarAdjuntos.classList.toggle('d-none', !corridaRunning);
            }
            if (contador) {
                contador.textContent = String(fallosCount);
                contador.className = 'badge ms-1 ' + (fallosCount > 0 ? 'text-bg-danger' : 'text-bg-secondary');
            }
            if (errorEl) {
                const errCorrida = textoUltimoError(corrida?.ultimo_error);
                const errPurge = textoUltimoError(purge?.ultimo_error);
                const errData = String(data?.error || '').trim();
                const err = errCorrida || errPurge || errData;
                if (err) {
                    errorEl.textContent = 'Último error: ' + err;
                    errorEl.classList.remove('d-none');
                } else {
                    errorEl.textContent = '';
                    errorEl.classList.add('d-none');
                }
            }
            if (tbody) {
                if (fallos.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="3" class="text-center text-muted py-3">Sin fallos.</td></tr>';
                } else {
                    tbody.innerHTML = fallos.map((f) => {
                        const cod = escapeHtmlSync(String(f.codigo || '').toUpperCase());
                        const errTxt = String(f.error || '').trim();
                        const cuando = formatearFechaSync(f.at) || '—';
                        return `<tr>
                            <td class="font-monospace small">${cod || '—'}</td>
                            <td class="small text-danger">${errTxt ? escapeHtmlSync(errTxt) : '—'}</td>
                            <td class="text-nowrap small tabular-nums">${escapeHtmlSync(cuando)}</td>
                        </tr>`;
                    }).join('');
                }
            }
            if (adjuntosPollTimer) {
                clearTimeout(adjuntosPollTimer);
                adjuntosPollTimer = null;
            }
            const recientesWrap = document.getElementById('sync-adj-recientes');
            const recientesLista = document.getElementById('sync-adj-recientes-lista');
            const recientes = Array.isArray(corrida?.recientes) ? corrida.recientes : [];
            if (recientesWrap && recientesLista) {
                const mostrarRecientes = recientes.length > 0 && (corridaRunning || corrida?.estado === 'completed');
                recientesWrap.classList.toggle('d-none', !mostrarRecientes);
                if (mostrarRecientes) {
                    pintarListaRecientes(recientesLista, recientes, 'adjunto');
                } else {
                    recientesLista.innerHTML = '';
                }
            }
            const purgeElimLista = document.getElementById('sync-adj-purge-eliminados-lista');
            const purgeElimTitulo = document.getElementById('sync-adj-purge-eliminados-titulo');
            const ultimosElim = Array.isArray(purge?.ultimos_eliminados) ? purge.ultimos_eliminados : [];
            const ultimosElimHistorial = Boolean(purge?.ultimos_eliminados_es_historial);
            const purgeTerminada = purge && ['completed', 'skipped', 'error'].includes(String(purge.estado || ''));
            if (purgeElimTitulo) {
                purgeElimTitulo.textContent = ultimosElimHistorial
                    ? 'Últimos eliminados (corrida anterior)'
                    : 'Últimos eliminados';
            }
            if (purgeElimLista) {
                if (ultimosElim.length > 0) {
                    pintarListaRecientes(purgeElimLista, ultimosElim, 'purge');
                } else if (purgeActivo) {
                    purgeElimLista.innerHTML = '<li class="text-muted fst-italic">Eliminando… aún sin registros en esta corrida.</li>';
                } else if (purgeTerminada) {
                    const omitidas = Number(purge?.omitidos) || 0;
                    const eliminadas = Number(purge?.eliminados) || 0;
                    let vacio = 'Sin eliminaciones en esta corrida';
                    if (eliminadas === 0 && omitidas > 0) {
                        vacio += ` (${omitidas} omitida${omitidas === 1 ? '' : 's'} por vigente/tomada)`;
                    }
                    purgeElimLista.innerHTML = `<li class="text-muted fst-italic">${vacio}.</li>`;
                } else {
                    purgeElimLista.innerHTML = '<li class="text-muted fst-italic">Aún sin eliminaciones en esta corrida.</li>';
                }
            }
            const purgeFinalizada = purge && ['completed', 'skipped', 'error'].includes(String(purge.estado || ''));
            const cierreAdjuntos = purgeFinalizada
                ? (purge?.cierre || corrida?.cierre || null)
                : (corrida?.cierre || purge?.cierre || null);
            pintarCierrePipeline(document.getElementById('sync-adj-siguiente-proceso'), cierreAdjuntos);
            if (corridaRunning || purgeActivo) {
                card?.classList.add('border', 'border-primary', 'border-2');
            } else if (!adjuntosCorridaActiva) {
                card?.classList.remove('border', 'border-primary', 'border-2');
            }
            if (corridaRunning || purgeActivo) {
                adjuntosPollTimer = setTimeout(() => cargarEstadoAdjuntosLiviano(), 3000);
            }
            asegurarTickDuracion();
        }

        async function cargarEstadoAdjuntosLiviano() {
            if (!puedeAdjuntos || !urls.adjuntosEstado || adjuntosEstadoEnCurso) {
                return;
            }
            adjuntosEstadoEnCurso = true;
            const fetchOpts = {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            };
            try {
                const metaUrl = urls.adjuntosEstado + (urls.adjuntosEstado.includes('?') ? '&' : '?') + 'meta=1';
                const metaRes = await fetch(metaUrl, fetchOpts);
                const metaData = await metaRes.json().catch(() => ({}));
                if (metaRes.ok && metaData.ok) {
                    pintarPanelAdjuntos(metaData);
                }
            } catch (_e) {
                // El siguiente poll reintenta.
            } finally {
                adjuntosEstadoEnCurso = false;
            }
        }

        let adjuntosEstadoAt = 0;
        let adjuntosPollTimer = null;
        let adjuntosCorridaActiva = false;
        let vinculoEstadoPrev = null;
        const btnIniciarAdjuntos = document.getElementById('btn-iniciar-adjuntos');
        const btnCancelarAdjuntos = document.getElementById('btn-cancelar-adjuntos');

        async function maybeRefreshAdjuntos(forzar) {
            if (!puedeAdjuntos) return;
            const now = Date.now();
            const intervalo = adjuntosCorridaActiva ? 3000 : 8000;
            if (!forzar && now - adjuntosEstadoAt < intervalo) return;
            if (adjuntosEstadoEnCurso) return;
            adjuntosEstadoAt = now;
            await cargarConteosAdjuntos();
        }

        let adjuntosMetaCargada = false;

        async function cargarConteosAdjuntos() {
            if (!puedeAdjuntos || !urls.adjuntosEstado) {
                return;
            }
            adjuntosEstadoEnCurso = true;
            adjuntosMetaCargada = false;
            const resumenEl = document.getElementById('sync-adj-resumen');
            const badgeEl = document.getElementById('sync-adj-badge');
            if (resumenEl) {
                resumenEl.textContent = 'Consultando estado de adjuntos…';
            }
            if (badgeEl) {
                badgeEl.textContent = 'consultando';
                badgeEl.className = 'badge text-bg-secondary';
            }
            const fetchOpts = {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            };
            try {
                const metaUrl = urls.adjuntosEstado + (urls.adjuntosEstado.includes('?') ? '&' : '?') + 'meta=1';
                try {
                    const metaRes = await fetch(metaUrl, fetchOpts);
                    const metaData = await metaRes.json().catch(() => ({}));
                    if (metaRes.ok && metaData.ok) {
                        adjuntosMetaCargada = true;
                        pintarPanelAdjuntos(metaData);
                        const corridaMeta = metaData.corrida && typeof metaData.corrida === 'object'
                            ? metaData.corrida
                            : null;
                        const purgeMeta = corridaMeta?.purge && typeof corridaMeta.purge === 'object'
                            ? corridaMeta.purge
                            : null;
                        const activoMeta = (corridaMeta && corridaMeta.estado === 'running')
                            || (purgeMeta && (purgeMeta.estado === 'pending' || purgeMeta.estado === 'running'));
                        if (activoMeta) {
                            return;
                        }
                    }
                } catch (_metaErr) {
                    // La carga completa sigue abajo.
                }

                const controller = new AbortController();
                const timeoutId = window.setTimeout(() => controller.abort(), 120000);
                let res;
                try {
                    res = await fetch(urls.adjuntosEstado, { ...fetchOpts, signal: controller.signal });
                } finally {
                    window.clearTimeout(timeoutId);
                }
                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data.ok) {
                    if (!adjuntosMetaCargada) {
                        pintarPanelAdjuntos({
                            ok: false,
                            error: (data && data.error) ? data.error : 'No se pudo cargar el estado de adjuntos.',
                            resumen: data.resumen || {},
                            fallos: data.fallos || [],
                        });
                    }
                    return;
                }
                const nuevosConteos = {};
                const nuevosArchivos = {};
                const nuevosConsultados = {};
                const conteosResp = data.conteos && typeof data.conteos === 'object' && !Array.isArray(data.conteos)
                    ? data.conteos
                    : {};
                const archivosResp = data.archivos && typeof data.archivos === 'object' && !Array.isArray(data.archivos)
                    ? data.archivos
                    : {};
                Object.entries(conteosResp).forEach(([cod, n]) => {
                    nuevosConteos[String(cod).toUpperCase()] = Number(n) || 0;
                });
                Object.entries(archivosResp).forEach(([cod, lista]) => {
                    const codigo = String(cod).toUpperCase();
                    nuevosArchivos[codigo] = Array.isArray(lista)
                        ? lista.map((x) => String(x || '')).filter(Boolean)
                        : [];
                });
                (Array.isArray(data.consultados) ? data.consultados : []).forEach((cod) => {
                    nuevosConsultados[String(cod).toUpperCase()] = true;
                });
                Object.keys(nuevosConteos).forEach((cod) => {
                    nuevosConsultados[cod] = true;
                });
                fusionarAdjuntosDesdeEstado(nuevosConteos, nuevosArchivos, nuevosConsultados);
                guardarAdjuntosLocales();
                pintarPanelAdjuntos(data);
                renderTabla(false);
            } catch (e) {
                if (!adjuntosMetaCargada) {
                    pintarPanelAdjuntos({
                        ok: false,
                        error: e && e.name === 'AbortError'
                            ? 'El índice de adjuntos tardó demasiado. Recargue en unos segundos.'
                            : 'No se pudo cargar el estado de adjuntos.',
                        resumen: {},
                        fallos: [],
                    });
                } else if (e && e.name === 'AbortError' && resumenEl) {
                    const base = resumenEl.textContent || '';
                    if (!base.includes('índice completo')) {
                        resumenEl.textContent = base + ' · índice completo aún cargando…';
                    }
                }
            } finally {
                adjuntosEstadoEnCurso = false;
                hidratarAdjuntosPagina(ultimaPaginaItemsAdjuntos);
            }
        }

        async function buscarAdjuntos(codigo, btn) {
            if (!puedeAdjuntos || !urls.adjuntosBuscar || !csrf) {
                return;
            }
            const labelPrev = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Buscando…';
            }
            try {
                const res = await fetch(urls.adjuntosBuscar, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrf,
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ codigo }),
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data.ok) {
                    const err = (data && data.error) ? data.error : 'No se pudieron buscar adjuntos.';
                    if (window.AdminDialog?.alert) {
                        await AdminDialog.alert(err, { title: 'Adjuntos', type: 'danger' });
                    } else {
                        window.alert(err);
                    }
                    return;
                }
                const nombresResp = Array.isArray(data.archivos)
                    ? data.archivos.map((a) => String(a.nombre || '')).filter(Boolean)
                    : [];
                adjuntosArchivosPorCodigo[codigo] = nombresResp;
                adjuntosPorCodigo[codigo] = nombresResp.length || (Number(data.guardados) || 0);
                adjuntosConsultados[codigo] = true;
                guardarAdjuntosLocales();
                renderTabla(false);
                if (data.sin_adjuntos) {
                    if (window.AdminDialog?.alert) {
                        await AdminDialog.alert('No hay adjuntos en Mercado Público para esta cotización.', {
                            title: 'Adjuntos',
                            type: 'info',
                        });
                    }
                }
            } catch (e) {
                const err = e && e.message ? e.message : 'Error de red.';
                if (window.AdminDialog?.alert) {
                    await AdminDialog.alert(err, { title: 'Adjuntos', type: 'danger' });
                } else {
                    window.alert(err);
                }
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = labelPrev;
                }
                cargarConteosAdjuntos();
            }
        }

        async function abrirModalAdjuntos(codigo, archivoInicial) {
            const modalEl = document.getElementById('modal-adjuntos');
            const label = document.getElementById('modal-adjuntos-label');
            const loading = document.getElementById('modal-adjuntos-loading');
            const convirtiendo = document.getElementById('modal-adjuntos-convirtiendo');
            const errBox = document.getElementById('modal-adjuntos-error');
            const lista = document.getElementById('modal-adjuntos-lista');
            const frame = document.getElementById('modal-adjuntos-frame');
            const vacio = document.getElementById('modal-adjuntos-vacio');

            const esPdfAdjunto = (nom) => /\.pdf$/i.test(String(nom || ''));
            const necesitaConversionAdjunto = (nom) => /\.(docx?|xlsx?)$/i.test(String(nom || ''));
            const cargarPreviewAdjunto = (url, nombre) => {
                if (!frame) {
                    return;
                }
                const convertir = necesitaConversionAdjunto(nombre) && !esPdfAdjunto(nombre);
                if (convirtiendo) {
                    convirtiendo.classList.toggle('d-none', !convertir);
                }
                frame.classList.toggle('d-none', convertir);
                frame.onload = () => {
                    if (convirtiendo) {
                        convirtiendo.classList.add('d-none');
                    }
                    frame.classList.remove('d-none');
                    frame.onload = null;
                };
                frame.src = url || 'about:blank';
            };
            const archivoPedido = String(archivoInicial || '').trim();
            const bs = modalEl && typeof bootstrap !== 'undefined'
                ? bootstrap.Modal.getOrCreateInstance(modalEl)
                : null;
            if (label) {
                label.textContent = archivoPedido
                    ? `Documentos — ${codigo} — ${archivoPedido}`
                    : `Documentos — ${codigo}`;
            }
            if (errBox) {
                errBox.classList.add('d-none');
                errBox.textContent = '';
            }
            if (lista) {
                lista.innerHTML = '';
            }
            if (convirtiendo) {
                convirtiendo.classList.add('d-none');
            }
            if (frame) {
                frame.onload = null;
                frame.classList.add('d-none');
                frame.src = 'about:blank';
            }
            if (vacio) {
                vacio.classList.add('d-none');
            }
            if (loading) {
                loading.classList.remove('d-none');
            }
            bs?.show();
            try {
                const res = await fetch(urlAdjuntos(urls.adjuntosListarBase, codigo), {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                const data = await res.json().catch(() => ({}));
                if (loading) {
                    loading.classList.add('d-none');
                }
                if (!res.ok || !data.ok) {
                    if (errBox) {
                        errBox.textContent = (data && data.error) ? data.error : 'No se pudieron listar documentos.';
                        errBox.classList.remove('d-none');
                    }
                    return;
                }
                const archivos = Array.isArray(data.archivos) ? data.archivos : [];
                adjuntosPorCodigo[codigo] = archivos.length;
                adjuntosArchivosPorCodigo[codigo] = archivos.map((a) => String(a.nombre || '')).filter(Boolean);
                adjuntosConsultados[codigo] = true;
                guardarAdjuntosLocales();
                renderTabla(false);
                if (archivos.length === 0) {
                    if (vacio) {
                        vacio.classList.remove('d-none');
                    }
                    return;
                }
                if (lista) {
                    lista.innerHTML = archivos.map((a) => {
                        const nom = String(a.nombre || '');
                        const ver = `${urlAdjuntos(urls.adjuntosVerBase, codigo)}?archivo=${encodeURIComponent(nom)}&preview=1`;
                        const dl = `${urlAdjuntos(urls.adjuntosVerBase, codigo)}?archivo=${encodeURIComponent(nom)}&descargar=1`;
                        return `<li class="d-flex flex-wrap align-items-center gap-2 mb-1">
                            <button type="button" class="btn btn-link btn-sm p-0 btn-preview-adjunto" data-url="${escapeHtml(ver)}" data-nombre="${escapeHtml(nom)}">${escapeHtml(nom)}</button>
                            <a class="btn btn-outline-secondary btn-sm py-0" href="${escapeHtml(dl)}" data-no-loader>Descargar</a>
                        </li>`;
                    }).join('');
                    lista.querySelectorAll('.btn-preview-adjunto').forEach((b) => {
                        b.addEventListener('click', () => {
                            cargarPreviewAdjunto(
                                b.getAttribute('data-url') || 'about:blank',
                                b.getAttribute('data-nombre') || '',
                            );
                        });
                    });
                    const mostrar = archivoPedido
                        ? archivos.find((a) => String(a.nombre || '') === archivoPedido)
                            || archivos.find((a) => String(a.nombre || '').toLowerCase() === archivoPedido.toLowerCase())
                            || archivos[0]
                        : archivos[0];
                    if (mostrar && frame) {
                        const nomMostrar = String(mostrar.nombre || '');
                        const verAhora = `${urlAdjuntos(urls.adjuntosVerBase, codigo)}?archivo=${encodeURIComponent(nomMostrar)}&preview=1`;
                        cargarPreviewAdjunto(verAhora, nomMostrar);
                    }
                }
            } catch (e) {
                if (loading) {
                    loading.classList.add('d-none');
                }
                if (errBox) {
                    errBox.textContent = e && e.message ? e.message : 'Error de red.';
                    errBox.classList.remove('d-none');
                }
            }
        }

        function visitasDeItem(item) {
            const codigo = String(item?.codigo || '').toUpperCase().trim();
            const servidor = Number(item?.visitas_usuario) || 0;
            const local = Number(leerVisitasLocales()[codigo]) || 0;
            return Math.max(servidor, local);
        }

        function cotizarIaEjecDeItem(item) {
            const codigo = String(item?.codigo || '').toUpperCase().trim();
            const servidor = Number(item?.cotizar_ia_veces) || 0;
            const local = Number(leerCotizarIaEjecLocales()[codigo]) || 0;
            return Math.max(servidor, local);
        }

        function cotizarIaAplicDeItem(item) {
            const codigo = String(item?.codigo || '').toUpperCase().trim();
            const servidor = Number(item?.cotizar_ia_aplicadas_veces) || 0;
            const local = Number(leerCotizarIaAplicLocales()[codigo]) || 0;
            return Math.max(servidor, local);
        }

        function sincronizarCotizarIaLocalesEnMapa() {
            const mapaEjec = leerCotizarIaEjecLocales();
            Object.keys(mapaEjec).forEach((codigo) => {
                const item = porCodigo.get(codigo);
                if (!item) {
                    return;
                }
                const local = Number(mapaEjec[codigo]) || 0;
                if (local > (Number(item.cotizar_ia_veces) || 0)) {
                    item.cotizar_ia_veces = local;
                }
            });
            const mapaAplic = leerCotizarIaAplicLocales();
            Object.keys(mapaAplic).forEach((codigo) => {
                const item = porCodigo.get(codigo);
                if (!item) {
                    return;
                }
                const local = Number(mapaAplic[codigo]) || 0;
                if (local > (Number(item.cotizar_ia_aplicadas_veces) || 0)) {
                    item.cotizar_ia_aplicadas_veces = local;
                }
            });
        }

        function sincronizarVisitasLocalesEnMapa() {
            const mapa = leerVisitasLocales();
            Object.keys(mapa).forEach((codigo) => {
                const item = porCodigo.get(codigo);
                if (!item) {
                    return;
                }
                const local = Number(mapa[codigo]) || 0;
                if (local > (Number(item.visitas_usuario) || 0)) {
                    item.visitas_usuario = local;
                }
            });
        }

        function csvEscape(valor) {
            const texto = String(valor ?? '');
            if (/[;"\r\n]/.test(texto)) {
                return '"' + texto.replace(/"/g, '""') + '"';
            }
            return texto;
        }

        function descargarCsv() {
            const items = itemsFiltrados();
            if (items.length === 0) {
                return;
            }

            const headers = [
                'Cotizacion',
                'Nombre',
                'Region',
                'Palabra clave',
                'Encontrada en',
                'Texto producto',
                'Organismo',
                'Productos',
                'Fecha publicacion',
                'Fecha cierre',
                'Presupuesto CLP',
            ];
            const rows = items.map((item) => {
                const frases = frasesOrdenadas(item.palabras_coinciden).join(' | ');
                const origenCsv = item.coincidencia_origen === 'detalle'
                    ? 'Detalle'
                    : (item.coincidencia_origen === 'titulo' ? 'Título' : '');
                const tieneCantidad = item.cantidad_productos != null && item.cantidad_productos !== '';
                const cantidadNum = tieneCantidad ? Number(item.cantidad_productos) : '';
                return [
                    String(item.codigo || '').toUpperCase(),
                    String(item.nombre || '').trim(),
                    String(item.nombre_region || '').trim(),
                    frases,
                    origenCsv,
                    String(item.coincidencia_detalle || '').trim(),
                    String(item.organismo || '').trim(),
                    Number.isFinite(cantidadNum) ? cantidadNum : '',
                    fmtFecha(item.fecha_publicacion),
                    fmtFecha(item.fecha_cierre),
                    Number(item.monto_presupuesto_clp) || 0,
                ].map(csvEscape).join(';');
            });

            const contenido = '\uFEFF' + [headers.join(';'), ...rows].join('\r\n');
            const blob = new Blob([contenido], {
                type: 'text/csv;charset=utf-8;'
            });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            const fecha = (fechaBusquedaInicial || new Date().toISOString().slice(0, 10)).replace(/-/g, '');
            a.href = url;
            a.download = `oportunidades_${fecha}.csv`;
            a.setAttribute('data-no-loader', '');
            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);
        }

        function renderTabla(resetPage) {
            if (resetPage) {
                paginaActual = 1;
            }
            const total = porCodigo.size;
            const items = itemsFiltrados();
            const totalPaginas = Math.max(1, Math.ceil(items.length / PAGE_SIZE));
            // No recortar la página si el listado aún no cargó: si no, al volver de cotizar
            // se guarda página 1 y se pierde el retorno.
            if (items.length > 0 && paginaActual > totalPaginas) {
                paginaActual = totalPaginas;
            }
            if (paginaActual < 1) {
                paginaActual = 1;
            }
            guardarFiltros();
            actualizarIndicadoresOrden();
            actualizarUiCierre24h();
            if (relEncontradas) relEncontradas.textContent = String(total);

            if (total === 0) {
                tbody.innerHTML = `<tr><td colspan="5" class="text-center text-muted py-4">
                ${buscando ? 'Buscando…' : (cancelado ? 'Búsqueda cancelada. Sin resultados aún.' : 'No hay oportunidades vigentes para cotizar.')}
            </td></tr>`;
                footer.textContent = buscando ? 'Consulta en curso…' : (cancelado ? 'Consulta cancelada.' : 'Sin resultados vigentes.');
                if (btnDescargarCsv) btnDescargarCsv.disabled = true;
                actualizarPaginadores(1);
                return;
            }

            if (items.length === 0) {
                tbody.innerHTML = `<tr><td colspan="5" class="text-center text-muted py-4">
                No hay oportunidades con los filtros seleccionados.
            </td></tr>`;
                footer.textContent = filtroCierre24hActivo
                    ? `Ninguna oportunidad cierra en las próximas 24 h (${total} vigentes).`
                    : `0 de ${total} oportunidad${total === 1 ? '' : 'es'} visibles con el filtro actual.`;
                if (btnDescargarCsv) btnDescargarCsv.disabled = true;
                actualizarPaginadores(1);
                return;
            }

            const desde = (paginaActual - 1) * PAGE_SIZE;
            const paginaItems = items.slice(desde, desde + PAGE_SIZE);

            tbody.innerHTML = paginaItems.map((item) => {
                const codigo = String(item.codigo || '').toUpperCase();
                const href = hrefIrACotizar(codigo);
                const nombre = String(item.nombre || '').trim();
                const organismo = String(item.organismo || '').trim() || '—';
                const regionNombre = String(item.nombre_region || '').trim() || '—';
                const frases = frasesOrdenadas(item.palabras_coinciden);
                const tieneCantidad = item.cantidad_productos != null && item.cantidad_productos !== '';
                const cantidadNum = tieneCantidad ? Number(item.cantidad_productos) : null;
                const fraseBajoCodigo = frases.length ?
                    `<div class="opc-meta mt-1">Encontrada con: <strong>${escapeHtml(frases.join(', '))}</strong></div>` :
                    '';
                const detalleProducto = String(item.coincidencia_detalle || '').trim();
                const origenHtml = item.coincidencia_origen === 'detalle'
                    ? `<div class="opc-meta mt-1">Encontrada por detalle${detalleProducto ? `: <strong>${escapeHtml(detalleProducto)}</strong>` : ''}</div>`
                    : (item.coincidencia_origen === 'titulo'
                        ? `<div class="opc-meta mt-1">Encontrada por t&iacute;tulo</div>`
                        : '');
                const productosBajoCodigo = tieneCantidad && !Number.isNaN(cantidadNum) ?
                    `<div class="opc-meta mt-1">Productos: <strong class="tabular-nums">${escapeHtml(String(cantidadNum))}</strong></div>` :
                    '';
                const vinculoHtml = htmlEstadoVinculoListado(item);
                const nombreHtml = nombre ?
                    `<div class="opc-linea-2 opc-meta" title="${escapeHtml(nombre)}">${escapeHtml(nombre)}</div>` :
                    '';
                const visitas = visitasDeItem(item);
                const codigoSolo = escapeHtml(codigo || '—');
                const vistoHtml = visitas > 0
                    ? ` <span class="opc-meta">visto ${visitas}</span>`
                    : '';
                const iaEjec = puedeVerUsoIa ? cotizarIaEjecDeItem(item) : 0;
                const iaAplic = puedeVerUsoIa ? cotizarIaAplicDeItem(item) : 0;
                const iaEjecHtml = iaEjec > 0
                    ? ` <span class="opc-meta" title="Veces que se ejecutó Cotizar con IA (vista previa)">IA ejec. ${iaEjec}</span>`
                    : '';
                const iaAplicHtml = iaAplic > 0
                    ? ` <span class="opc-meta" title="Veces que se aplicaron líneas a una cotización">IA aplic. ${iaAplic}</span>`
                    : '';
                const iaHtml = iaEjecHtml + iaAplicHtml;
                const btnCopiarCodigo = codigo
                    ? `<button type="button" class="btn btn-link btn-sm p-0 ms-1 align-baseline btn-copiar-codigo" data-no-loader data-codigo="${escapeHtml(codigo)}" title="Copiar código ${escapeHtml(codigo)}" aria-label="Copiar código">
                        <i class="bi bi-clipboard" aria-hidden="true"></i>
                    </button>`
                    : '';
                const btnProductos = codigo
                    ? `<button type="button" class="btn btn-outline-secondary btn-sm text-nowrap btn-ver-vinculo" data-no-loader data-codigo="${escapeHtml(codigo)}" title="Ver productos y vinculación">
                        <i class="bi bi-list-ul"></i> Productos
                    </button>`
                    : '';
                const cotizando = cotizarEnCursoCodigo !== '' && codigo === cotizarEnCursoCodigo;
                const btnCotizar = href
                    ? (cotizando
                        ? `<a href="${escapeHtml(href)}" class="btn btn-primary btn-sm text-nowrap btn-ir-cotizar disabled" data-no-loader data-codigo="${escapeHtml(codigo)}" aria-disabled="true">
                        <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Vinculando…
                   </a>`
                        : `<a href="${escapeHtml(href)}" class="btn btn-primary btn-sm text-nowrap btn-ir-cotizar" data-no-loader data-codigo="${escapeHtml(codigo)}">
                        <i class="bi bi-cart-plus"></i> Ir a cotizar
                   </a>`)
                    : '';
                const btnEliminar = (puedeEliminar && codigo && urls.eliminar)
                    ? `<button type="button" class="btn btn-outline-danger btn-sm text-nowrap btn-eliminar-oportunidad" data-no-loader data-codigo="${escapeHtml(codigo)}" title="Eliminar oportunidad (también en el sitio par)">
                        <i class="bi bi-trash"></i> Eliminar
                    </button>`
                    : '';
                const hrefAsignar = (puedeAsignar && codigo && urls.asignarBase)
                    ? String(urls.asignarBase).replace('__CODIGO__', encodeURIComponent(codigo))
                    : '';
                const btnAsignar = hrefAsignar
                    ? `<a href="${escapeHtml(hrefAsignar)}" class="btn btn-outline-secondary btn-sm text-nowrap" data-no-loader title="Asignar a un ejecutivo">
                        <i class="bi bi-person-plus"></i> Asignar
                    </a>`
                    : '';
                const nAdj = Number(adjuntosPorCodigo[codigo] || 0);
                const nombresAdj = Array.isArray(adjuntosArchivosPorCodigo[codigo])
                    ? adjuntosArchivosPorCodigo[codigo]
                    : [];
                const btnAdjuntos = (puedeAdjuntos && codigo && urls.adjuntosBuscar && nAdj === 0 && !adjuntosConsultados[codigo])
                    ? `<button type="button" class="btn btn-outline-secondary btn-sm text-nowrap btn-buscar-adjuntos" data-no-loader data-codigo="${escapeHtml(codigo)}" title="Buscar adjuntos en Mercado Público">
                        <i class="bi bi-cloud-download"></i> Buscar adjuntos
                    </button>`
                    : '';
                const listaAdjuntos = (puedeAdjuntos && codigo && nombresAdj.length > 0)
                    ? `<div class="d-flex flex-column align-items-start gap-1 mt-1">${nombresAdj.map((nom) => {
                        const dl = urls.adjuntosVerBase
                            ? `${urlAdjuntos(urls.adjuntosVerBase, codigo)}?archivo=${encodeURIComponent(nom)}&descargar=1`
                            : '';
                        return `<div class="d-flex flex-wrap align-items-center gap-2">
                            <button type="button" class="btn btn-link btn-sm p-0 text-start text-break btn-ver-adjuntos" data-no-loader data-codigo="${escapeHtml(codigo)}" data-archivo="${escapeHtml(nom)}" title="${escapeHtml(nom)}">${escapeHtml(nom)}</button>
                            ${dl ? `<a class="btn btn-outline-secondary btn-sm py-0 flex-shrink-0" href="${escapeHtml(dl)}" data-no-loader title="Descargar ${escapeHtml(nom)}"><i class="bi bi-download"></i> Descargar</a>` : ''}
                        </div>`;
                    }).join('')}</div>`
                    : ((puedeAdjuntos && codigo && nAdj > 0)
                        ? `<button type="button" class="btn btn-link btn-sm p-0 text-start mt-1 btn-ver-adjuntos" data-no-loader data-codigo="${escapeHtml(codigo)}">Ver documentos (${nAdj})</button>`
                        : '');
                const accionHtml = (btnProductos || btnCotizar || btnAsignar || btnAdjuntos || btnEliminar)
                    ? `<div class="opc-acciones">${btnProductos}${btnCotizar}${btnAsignar}${btnAdjuntos}${btnEliminar}</div>`
                    : '<span class="text-muted small">—</span>';
                return `<tr>
                <td>
                    <span class="text-nowrap"><code>${codigoSolo}</code>${btnCopiarCodigo}${vistoHtml}${iaHtml}</span>
                    ${nombreHtml}
                    ${fraseBajoCodigo}
                    ${origenHtml}
                    ${productosBajoCodigo}
                    ${vinculoHtml}
                    ${listaAdjuntos}
                </td>
                <td class="small">
                    <div class="fw-semibold opc-linea-2" title="${escapeHtml(regionNombre)}">${escapeHtml(regionNombre)}</div>
                    <div class="opc-linea-2 opc-meta mt-1" title="${escapeHtml(organismo)}">${escapeHtml(organismo)}</div>
                </td>
                <td class="small text-nowrap">
                    <div><span class="opc-meta">Pub.</span> ${escapeHtml(fmtFecha(item.fecha_publicacion))}</div>
                    <div class="mt-1"><span class="opc-meta">Cierre</span> ${escapeHtml(fmtFecha(item.fecha_cierre))}</div>
                </td>
                <td class="text-end tabular-nums text-nowrap fw-semibold">${fmtMonto(item.monto_presupuesto_clp)}</td>
                <td class="text-end">${accionHtml}</td>
            </tr>`;
            }).join('');

            const filtroActivo = (filtroRegion && String(filtroRegion.value || '').trim() !== '') ||
                (filtroOrganismo && String(filtroOrganismo.value || '').trim() !== '') ||
                filtroPalabraClaveAplicado !== '' ||
                filtroEncontradaConAplicado !== '' ||
                (filtroCodigo && String(filtroCodigo.value || '').trim() !== '') ||
                rangoVinculoFiltro() != null ||
                rangoFechaFiltro(filtroPubDesde, filtroPubHasta) != null ||
                rangoFechaFiltro(filtroCierreDesde, filtroCierreHasta) != null ||
                filtroCierre24hActivo;
            const sufijo = cancelado ? ' (parcial, cancelada).' : ' del día.';
            const visibles = filtroCierre24hActivo ?
                `${items.length} oportunidad${items.length === 1 ? '' : 'es'} cierran en 24 h (${total} vigentes).` :
                (filtroActivo ?
                    `${items.length} de ${total} oportunidad${total === 1 ? '' : 'es'} visibles.` :
                    `${items.length} oportunidad${items.length === 1 ? '' : 'es'}${sufijo}`);
            const rango = items.length > PAGE_SIZE ?
                ` Mostrando ${desde + 1}–${Math.min(desde + PAGE_SIZE, items.length)}.` :
                '';
            footer.textContent = `${visibles}${rango} Use «Ir a cotizar» en la fila deseada.`;
            if (btnDescargarCsv) btnDescargarCsv.disabled = items.length === 0;

            actualizarPaginadores(totalPaginas);
            ultimaPaginaItemsAdjuntos = paginaItems;
            hidratarAdjuntosPagina(paginaItems);
        }

        /** Ventana de páginas con elipsis (mismo criterio visual que Laravel/Bootstrap). */
        function elementosPaginacion(actual, total) {
            if (total <= 1) {
                return [1];
            }
            const onEachSide = 2;
            const windowStart = Math.max(2, actual - onEachSide);
            const windowEnd = Math.min(total - 1, actual + onEachSide);
            const items = [1];
            if (windowStart > 2) {
                items.push('...');
            }
            for (let i = windowStart; i <= windowEnd; i++) {
                items.push(i);
            }
            if (windowEnd < total - 1) {
                items.push('...');
            }
            if (total > 1) {
                items.push(total);
            }
            return items;
        }

        function irAPagina(pagina) {
            const totalPaginas = Math.max(1, Math.ceil(itemsFiltrados().length / PAGE_SIZE));
            const destino = Math.max(1, Math.min(totalPaginas, Number(pagina) || 1));
            if (destino === paginaActual) {
                return;
            }
            paginaActual = destino;
            renderTabla(false);
        }

        function actualizarPaginadores(totalPaginas) {
            if (!paginacionLista) {
                return;
            }
            const total = Math.max(1, Number(totalPaginas) || 1);
            const esPrimera = paginaActual <= 1;
            const esUltima = paginaActual >= total;
            const partes = [];

            partes.push(
                `<li class="page-item${esPrimera ? ' disabled' : ''}">` +
                `<button type="button" class="page-link" data-pagina="${paginaActual - 1}" aria-label="Anterior" ${esPrimera ? 'disabled' : ''}>&laquo;</button>` +
                `</li>`
            );

            elementosPaginacion(paginaActual, total).forEach((item) => {
                if (item === '...') {
                    partes.push('<li class="page-item disabled"><span class="page-link">…</span></li>');
                    return;
                }
                const activa = item === paginaActual;
                partes.push(
                    `<li class="page-item${activa ? ' active' : ''}">` +
                    `<button type="button" class="page-link" data-pagina="${item}" ${activa ? 'aria-current="page"' : ''}>${item}</button>` +
                    `</li>`
                );
            });

            partes.push(
                `<li class="page-item${esUltima ? ' disabled' : ''}">` +
                `<button type="button" class="page-link" data-pagina="${paginaActual + 1}" aria-label="Siguiente" ${esUltima ? 'disabled' : ''}>&raquo;</button>` +
                `</li>`
            );

            paginacionLista.innerHTML = partes.join('');
            if (paginacionNav) {
                paginacionNav.classList.toggle('d-none', total <= 1 && porCodigo.size === 0);
            }
        }

        if (filtroRegion) {
            filtroRegion.addEventListener('change', () => {
                guardarFiltros();
                renderTabla(true);
            });
        }

        if (filtroOrganismo) {
            filtroOrganismo.addEventListener('input', () => {
                if (filtroOrganismoTimer) clearTimeout(filtroOrganismoTimer);
                filtroOrganismoTimer = setTimeout(() => {
                    guardarFiltros();
                    renderTabla(true);
                }, 200);
            });
            filtroOrganismo.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    if (filtroOrganismoTimer) clearTimeout(filtroOrganismoTimer);
                    aplicarFiltros();
                }
            });
        }

        if (btnFiltrarOportunidades) {
            btnFiltrarOportunidades.addEventListener('click', () => aplicarFiltros());
        }

        if (btnLimpiarFiltros) {
            btnLimpiarFiltros.addEventListener('click', () => limpiarFiltros());
        }

        if (btnIrAlFinal) {
            btnIrAlFinal.addEventListener('click', () => {
                paginacionNav?.scrollIntoView({ behavior: 'smooth', block: 'end' });
            });
        }

        if (btnFiltroCierre24h) {
            btnFiltroCierre24h.addEventListener('click', () => {
                filtroCierre24hActivo = !filtroCierre24hActivo;
                if (filtroCierre24hActivo) {
                    if (filtroCierreDesde) filtroCierreDesde.value = '';
                    if (filtroCierreHasta) filtroCierreHasta.value = '';
                }
                guardarFiltros();
                renderTabla(true);
            });
        }

        if (filtroPalabraClave) {
            filtroPalabraClave.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    aplicarFiltros();
                }
            });
        }

        if (filtroEncontradaCon) {
            filtroEncontradaCon.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    aplicarFiltros();
                }
            });
        }

        [filtroVinculoDesde, filtroVinculoHasta, filtroPubDesde, filtroPubHasta, filtroCierreDesde, filtroCierreHasta].forEach((el) => {
            if (!el) {
                return;
            }
            el.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    aplicarFiltros();
                }
            });
            el.addEventListener('change', () => {
                if ((el === filtroCierreDesde || el === filtroCierreHasta) && filtroCierre24hActivo) {
                    const tieneRango = String(filtroCierreDesde?.value || '').trim() !== ''
                        || String(filtroCierreHasta?.value || '').trim() !== '';
                    if (tieneRango) {
                        filtroCierre24hActivo = false;
                    }
                }
                guardarFiltros();
                renderTabla(true);
            });
        });

        if (filtroCodigo) {
            let filtroCodigoTimer = null;
            filtroCodigo.addEventListener('input', () => {
                if (filtroCodigoTimer) clearTimeout(filtroCodigoTimer);
                filtroCodigoTimer = setTimeout(() => {
                    guardarFiltros();
                    renderTabla(true);
                }, 200);
            });
            filtroCodigo.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    if (filtroCodigoTimer) clearTimeout(filtroCodigoTimer);
                    aplicarFiltros();
                }
            });
        }

        const modalVinculoEl = document.getElementById('modal-vinculo-productos');
        const modalVinculoLabel = document.getElementById('modal-vinculo-productos-label');
        const modalVinculoResumen = document.getElementById('modal-vinculo-resumen');
        const modalVinculoLoading = document.getElementById('modal-vinculo-loading');
        const modalVinculoLoadingText = document.getElementById('modal-vinculo-loading-text');
        const modalVinculoError = document.getElementById('modal-vinculo-error');
        const modalVinculoTablaWrap = document.getElementById('modal-vinculo-tabla-wrap');
        const modalVinculoTbody = document.getElementById('modal-vinculo-tbody');
        const bsModalVinculo = modalVinculoEl && typeof bootstrap !== 'undefined'
            ? bootstrap.Modal.getOrCreateInstance(modalVinculoEl)
            : null;

        function setModalVinculoLoading(texto) {
            if (modalVinculoLoadingText) {
                modalVinculoLoadingText.textContent = texto || 'Cargando productos…';
            }
            if (modalVinculoLoading) {
                modalVinculoLoading.classList.remove('d-none');
            }
        }

        function aplicarItemVinculoLocal(item) {
            if (!item || !item.codigo) {
                return;
            }
            const cod = String(item.codigo).toUpperCase();
            const prev = porCodigo.get(cod) || {};
            porCodigo.set(cod, { ...prev, ...item, codigo: cod });
            if (cotizarEnCursoCodigo && cotizarEnCursoCodigo === cod) {
                return;
            }
            renderTabla(false);
        }

        /**
         * Vincula on-demand solo si aún no está procesada (sin refresco por frases).
         * @returns {Promise<{ok: boolean, error?: string}>}
         */
        async function asegurarVinculoAntes(codigo, { onAviso } = {}) {
            const cod = String(codigo || '').trim().toUpperCase();
            if (!cod) {
                return { ok: false, error: 'Código vacío.' };
            }
            const item = porCodigo.get(cod);
            if (!itemNecesitaVincular(item)) {
                return { ok: true };
            }
            if (typeof onAviso === 'function') {
                onAviso('Sin vínculo local; consultando sitio par…');
            }
            if (!urls.vincularCodigo) {
                return { ok: false, error: 'No hay endpoint de vinculación disponible.' };
            }
            try {
                const res = await fetch(urls.vincularCodigo, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ codigo: cod }),
                });
                const data = await res.json().catch(() => ({}));
                if (data?.item) {
                    aplicarItemVinculoLocal(data.item);
                }
                if (!res.ok || !data?.ok) {
                    return {
                        ok: false,
                        error: data?.error || `HTTP ${res.status}`,
                        puedeCotizarManual: data?.puede_cotizar_manual === true,
                    };
                }
                return { ok: true };
            } catch (err) {
                return {
                    ok: false,
                    error: err?.message || 'Vinculación fallida.',
                };
            }
        }

        function badgeEstadoVinculo(estado, esSugerencia) {
            const e = String(estado || '').toLowerCase();
            if (e === 'vinculado') {
                return esSugerencia
                    ? '<span class="badge text-bg-info">Sugerencia</span>'
                    : '<span class="badge text-bg-success">Vinculado</span>';
            }
            if (e === 'pendiente' || e === '') {
                return '<span class="badge text-bg-warning">Sin vínculo</span>';
            }
            return `<span class="badge text-bg-secondary">${escapeHtml(e)}</span>`;
        }

        async function abrirDetalleVinculo(codigo) {
            const cod = String(codigo || '').trim().toUpperCase();
            if (!cod || !bsModalVinculo) {
                return;
            }
            if (modalVinculoLabel) {
                modalVinculoLabel.textContent = `Productos — ${cod}`;
            }
            if (modalVinculoResumen) {
                modalVinculoResumen.textContent = '';
            }
            if (modalVinculoError) {
                modalVinculoError.classList.add('d-none');
                modalVinculoError.textContent = '';
            }
            if (modalVinculoTablaWrap) {
                modalVinculoTablaWrap.classList.add('d-none');
            }
            if (modalVinculoTbody) {
                modalVinculoTbody.innerHTML = '';
            }
            const necesitaVinculo = itemNecesitaVincular(porCodigo.get(cod));
            setModalVinculoLoading(
                necesitaVinculo
                    ? 'Sin vínculo local; consultando sitio par…'
                    : 'Cargando productos…'
            );
            bsModalVinculo.show();

            if (necesitaVinculo) {
                const prev = await asegurarVinculoAntes(cod, {
                    onAviso: (msg) => setModalVinculoLoading(msg),
                });
                if (!prev.ok) {
                    if (modalVinculoLoading) {
                        modalVinculoLoading.classList.add('d-none');
                    }
                    if (modalVinculoError) {
                        modalVinculoError.className = 'alert alert-danger py-2 small mb-0';
                        modalVinculoError.textContent = 'Vinculación fallida: ' + (prev.error || 'Error desconocido');
                        modalVinculoError.classList.remove('d-none');
                    }
                    return;
                }
                setModalVinculoLoading('Cargando productos…');
            }

            try {
                const urlDetalle = String(urls.detalleVinculoBase || '').replace('__CODIGO__', encodeURIComponent(cod));
                const res = await fetch(urlDetalle, {
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                });
                const data = await res.json().catch(() => ({}));
                if (modalVinculoLoading) {
                    modalVinculoLoading.classList.add('d-none');
                }
                if (!res.ok || !data.ok) {
                    if (modalVinculoError) {
                        modalVinculoError.className = 'alert alert-warning py-2 small mb-0';
                        modalVinculoError.textContent = data.error ||
                            'No se pudo obtener el detalle de productos de Mercado Público.';
                        modalVinculoError.classList.remove('d-none');
                    }
                    return;
                }
                const resumen = data.resumen || {};
                const vinc = data.productos_vinculados ?? resumen.vinculados ?? 0;
                const tot = data.cantidad_productos ?? resumen.total ?? (Array.isArray(data.lineas) ? data.lineas.length : 0);
                const pct = data.porcentaje_vinculo != null
                    ? data.porcentaje_vinculo
                    : (tot > 0 ? Math.round((Number(vinc) / Number(tot)) * 100) : 0);
                if (modalVinculoResumen) {
                    modalVinculoResumen.textContent =
                        `Vinculados ${vinc}/${tot} (${pct}%).`;
                }
                const lineas = Array.isArray(data.lineas) ? data.lineas : [];
                if (modalVinculoTbody) {
                    modalVinculoTbody.innerHTML = lineas.map((linea, idx) => {
                        const numLinea = String(idx + 1);
                        const desc = String(linea.descripcion || '').trim() || '—';
                        const cant = linea.cantidad != null ? String(linea.cantidad) : '—';
                        const prod = linea.producto && typeof linea.producto === 'object' ? linea.producto : null;
                        const prodTxt = prod
                            ? `<code>${escapeHtml(String(prod.prod_item || ''))}</code>` +
                              (prod.prod_nombre
                                  ? `<div class="opc-meta">${escapeHtml(String(prod.prod_nombre))}</div>`
                                  : '')
                            : '<span class="text-muted">—</span>';
                        const precioTxt = prod && prod.prod_valor != null && prod.prod_valor !== ''
                            ? ('$' + Math.round(Number(prod.prod_valor) || 0).toLocaleString('es-CL'))
                            : '—';
                        return `<tr>
                            <td class="text-end tabular-nums small text-muted">${escapeHtml(numLinea)}</td>
                            <td class="small">${escapeHtml(desc)}</td>
                            <td class="text-end tabular-nums small">${escapeHtml(cant)}</td>
                            <td class="small">${badgeEstadoVinculo(linea.estado, linea.es_sugerencia)}</td>
                            <td class="small">${prodTxt}</td>
                            <td class="text-end tabular-nums text-nowrap small">${escapeHtml(precioTxt)}</td>
                        </tr>`;
                    }).join('') || '<tr><td colspan="6" class="text-muted text-center">Sin productos.</td></tr>';
                }
                if (modalVinculoTablaWrap) {
                    modalVinculoTablaWrap.classList.remove('d-none');
                }
            } catch (err) {
                if (modalVinculoLoading) {
                    modalVinculoLoading.classList.add('d-none');
                }
                if (modalVinculoError) {
                    modalVinculoError.className = 'alert alert-warning py-2 small mb-0';
                    modalVinculoError.textContent = 'No se pudo cargar el detalle de productos.';
                    modalVinculoError.classList.remove('d-none');
                }
            }
        }

        function copiarTextoPortapapeles(texto) {
            if (navigator.clipboard?.writeText && window.isSecureContext) {
                return navigator.clipboard.writeText(texto);
            }
            return new Promise((resolve, reject) => {
                const ta = document.createElement('textarea');
                ta.value = texto;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.left = '-9999px';
                document.body.appendChild(ta);
                ta.select();
                try {
                    const ok = document.execCommand('copy');
                    document.body.removeChild(ta);
                    ok ? resolve(true) : reject(new Error('No se pudo copiar'));
                } catch (err) {
                    document.body.removeChild(ta);
                    reject(err);
                }
            });
        }

        function feedbackCopiado(btn) {
            if (!btn) {
                return;
            }
            const icon = btn.querySelector('i');
            if (!icon) {
                return;
            }
            const prev = icon.className;
            icon.className = 'bi bi-clipboard-check text-success';
            btn.title = '¡Copiado!';
            window.setTimeout(() => {
                icon.className = prev;
                const cod = btn.getAttribute('data-codigo') || '';
                btn.title = cod ? `Copiar código ${cod}` : 'Copiar código';
            }, 1500);
        }

        if (tbody) {
            // Ir a cotizar: vincular si falta; «Vinculando…» permanece hasta navegar.
            tbody.addEventListener('click', async (e) => {
                const link = e.target.closest('a.btn-ir-cotizar');
                if (!link) {
                    return;
                }
                const cod = String(link.getAttribute('data-codigo') || '').trim().toUpperCase();
                if (cotizarEnCursoCodigo && cotizarEnCursoCodigo === cod) {
                    e.preventDefault();
                    e.stopPropagation();
                    return;
                }
                incrementarVisitaLocal(cod);
                registrarVisitaServidor(cod);
                e.preventDefault();
                e.stopPropagation();
                const href = link.getAttribute('href') || '';
                const necesita = itemNecesitaVincular(porCodigo.get(cod));
                if (!necesita) {
                    window.location.href = href;
                    return;
                }
                cotizarEnCursoCodigo = cod;
                renderTabla(false);
                const prev = await asegurarVinculoAntes(cod);
                // MP no respondió pero el código existe: se cotiza cargando productos a mano.
                if (!prev.ok && !prev.puedeCotizarManual) {
                    cotizarEnCursoCodigo = '';
                    renderTabla(false);
                    if (bsModalVinculo && modalVinculoLabel && modalVinculoError) {
                        modalVinculoLabel.textContent = `Vinculación — ${cod}`;
                        if (modalVinculoResumen) modalVinculoResumen.textContent = '';
                        if (modalVinculoTablaWrap) modalVinculoTablaWrap.classList.add('d-none');
                        if (modalVinculoLoading) modalVinculoLoading.classList.add('d-none');
                        modalVinculoError.className = 'alert alert-danger py-2 small mb-0';
                        modalVinculoError.textContent = 'Vinculación fallida: ' + (prev.error || 'Error desconocido');
                        modalVinculoError.classList.remove('d-none');
                        bsModalVinculo.show();
                    }
                    return;
                }
                window.location.href = href;
            }, true);

            tbody.addEventListener('click', (e) => {
                const btnVinculo = e.target.closest('button.btn-ver-vinculo');
                if (btnVinculo) {
                    e.preventDefault();
                    const codVinculo = btnVinculo.getAttribute('data-codigo') || '';
                    incrementarVisitaLocal(codVinculo);
                    renderTabla(false);
                    registrarVisitaServidor(codVinculo);
                    abrirDetalleVinculo(codVinculo);
                    return;
                }
                const btnEliminar = e.target.closest('button.btn-eliminar-oportunidad');
                if (btnEliminar) {
                    e.preventDefault();
                    const codElim = String(btnEliminar.getAttribute('data-codigo') || '').trim().toUpperCase();
                    if (codElim) {
                        eliminarOportunidad(codElim, btnEliminar);
                    }
                    return;
                }
                const btnAdj = e.target.closest('button.btn-buscar-adjuntos');
                if (btnAdj) {
                    e.preventDefault();
                    const codAdj = String(btnAdj.getAttribute('data-codigo') || '').trim().toUpperCase();
                    if (codAdj) {
                        buscarAdjuntos(codAdj, btnAdj);
                    }
                    return;
                }
                const btnVerAdj = e.target.closest('button.btn-ver-adjuntos');
                if (btnVerAdj) {
                    e.preventDefault();
                    const codVer = String(btnVerAdj.getAttribute('data-codigo') || '').trim().toUpperCase();
                    if (codVer) {
                        abrirModalAdjuntos(codVer, btnVerAdj.getAttribute('data-archivo') || '');
                    }
                    return;
                }
                const btnCopiar = e.target.closest('button.btn-copiar-codigo');
                if (!btnCopiar) {
                    return;
                }
                e.preventDefault();
                const cod = String(btnCopiar.getAttribute('data-codigo') || '').trim().toUpperCase();
                if (!cod) {
                    return;
                }
                copiarTextoPortapapeles(cod).then(() => {
                    feedbackCopiado(btnCopiar);
                }).catch(() => {
                    btnCopiar.title = 'No se pudo copiar';
                });
            });
        }

        if (paginacionLista) {
            paginacionLista.addEventListener('click', (e) => {
                const btn = e.target.closest('button[data-pagina]');
                if (!btn || btn.disabled) {
                    return;
                }
                irAPagina(btn.getAttribute('data-pagina'));
            });
        }

        if (btnDescargarCsv) {
            btnDescargarCsv.addEventListener('click', descargarCsv);
        }

        document.querySelectorAll('[data-sort]').forEach((button) => {
            button.addEventListener('click', () => {
                const column = button.getAttribute('data-sort') || 'presupuesto';
                if (sortState.column === column) {
                    sortState = {
                        column,
                        direction: sortState.direction === 'asc' ? 'desc' : 'asc',
                    };
                } else {
                    sortState = {
                        column,
                        direction: column === 'organismo' ? 'asc' : 'desc',
                    };
                }
                renderTabla(true);
            });
        });

        function setProgreso(pct) {
            const p = Math.max(0, Math.min(100, pct || 0));
            relBar.style.width = p + '%';
            relBar.textContent = p + '%';
        }

        function formatearDuracionSegs(segs) {
            const total = Math.max(0, Math.floor(Number(segs) || 0));
            const h = Math.floor(total / 3600);
            const m = Math.floor((total % 3600) / 60);
            const s = total % 60;
            if (h > 0) return `${h}h ${String(m).padStart(2, '0')}m ${String(s).padStart(2, '0')}s`;
            if (m > 0) return `${m}m ${String(s).padStart(2, '0')}s`;
            return `${s}s`;
        }

        function formatearFechaHora(iso) {
            if (!iso) return '—';
            const d = iso instanceof Date ? iso : new Date(iso);
            if (Number.isNaN(d.getTime())) return '—';
            return d.toLocaleString('es-CL', {
                day: '2-digit',
                month: '2-digit',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hour12: false,
            });
        }

        function textoUltimoError(ultimo) {
            if (!ultimo) return '';
            if (typeof ultimo === 'string') return ultimo.trim();
            if (typeof ultimo !== 'object') return '';
            const base = String(ultimo.mensaje || ultimo.error || ultimo.message || '').trim();
            const codigo = String(ultimo.codigo || '').trim();
            const region = ultimo.region != null ? String(ultimo.region).trim() : '';
            const partes = [];
            if (codigo) partes.push(codigo);
            else if (region) partes.push('región ' + region);
            if (base) partes.push(base);
            return partes.join(': ');
        }

        function pintarUltimoError(el, ultimo) {
            if (!el) return;
            const txt = textoUltimoError(ultimo);
            if (txt) {
                el.textContent = 'Último error: ' + txt;
                el.classList.remove('d-none');
            } else {
                el.textContent = '';
                el.classList.add('d-none');
            }
        }

        function msDeIso(iso) {
            if (!iso) return null;
            const d = new Date(iso);
            return Number.isNaN(d.getTime()) ? null : d.getTime();
        }

        function actualizarDuracionCampo(el, inicioMsCampo, finMsCampo) {
            if (!el) return;
            if (!inicioMsCampo) {
                el.textContent = '—';
                return;
            }
            const segs = Math.max(0, Math.floor(((finMsCampo || Date.now()) - inicioMsCampo) / 1000));
            el.textContent = formatearDuracionSegs(segs);
        }

        function actualizarDuracion() {
            if (!inicioMs) {
                relDuracion.textContent = '—';
            } else {
                const segs = Math.max(0, Math.floor(((finMs || Date.now()) - inicioMs) / 1000));
                relDuracion.textContent = formatearDuracionSegs(segs);
            }
            actualizarDuracionCampo(document.getElementById('vin-duracion'), vinInicioMs, vinFinMs);
            actualizarDuracionCampo(document.getElementById('sync-adj-duracion'), adjInicioMs, adjFinMs);
            actualizarDuracionCampo(document.getElementById('sync-adj-purge-duracion'), purgeInicioMs, purgeFinMs);
            actualizarDuracionCampo(document.getElementById('sync-cot-duracion'), syncCotInicioMs, syncCotFinMs);
            actualizarDuracionCampo(document.getElementById('sync-vin-duracion'), syncVinInicioMs, syncVinFinMs);
        }

        function hayCorridaEnCurso() {
            return (inicioMs && !finMs)
                || (vinInicioMs && !vinFinMs)
                || (adjInicioMs && !adjFinMs)
                || (purgeInicioMs && !purgeFinMs)
                || (syncCotInicioMs && !syncCotFinMs)
                || (syncVinInicioMs && !syncVinFinMs);
        }

        function asegurarTickDuracion() {
            if (hayCorridaEnCurso()) {
                if (!tickTimer) {
                    tickTimer = setInterval(actualizarDuracion, 250);
                }
                actualizarDuracion();
                return;
            }
            if (tickTimer) {
                clearInterval(tickTimer);
                tickTimer = null;
            }
            actualizarDuracion();
        }

        function mensajeConTiempo(mensaje, duracionTexto) {
            const base = String(mensaje || '').trim();
            if (!duracionTexto) return base || 'Procesando en segundo plano…';
            if (/tiempo\s*:/i.test(base)) return base;
            return base ? `${base} Tiempo: ${duracionTexto}` : `Tiempo: ${duracionTexto}`;
        }

        function parametrosConsultaPaso(paso) {
            const frase = String(paso?.frase ?? '').trim();
            const paginaPaso = Number(paso?.pagina);
            const params = {
                estado: 'publicada',
                numero_pagina: (Number.isFinite(paginaPaso) && paginaPaso > 0) ? paginaPaso : 1,
                ordenar_por: 'FechaPublicacion',
                region: Number(paso?.region) || 1,
                tamano_pagina: 50,
            };
            if (frase && frase !== '(todas)') {
                params.q = frase;
            }
            return Object.fromEntries(Object.keys(params).sort().map((k) => [k, params[k]]));
        }

        function sincronizarConsultaConPaginaPaso(consulta, paso) {
            if (!consulta || typeof consulta !== 'object' || !paso) {
                return consulta;
            }
            const paginaPaso = Number(paso.pagina);
            if (!Number.isFinite(paginaPaso) || paginaPaso < 1) {
                return consulta;
            }
            const data = { ...consulta };
            const params = (data.parametros && typeof data.parametros === 'object')
                ? { ...data.parametros }
                : {};
            const paginaConsulta = Number(params.numero_pagina ?? data.respuesta?.pagina);
            if (paginaConsulta === paginaPaso) {
                return data;
            }
            params.numero_pagina = paginaPaso;
            data.parametros = Object.fromEntries(
                Object.keys(params).sort().map((k) => [k, params[k]]),
            );
            const endpoint = data.endpoint || `${mpApi.baseUrl}${mpApi.path}`;
            const qs = new URLSearchParams();
            Object.entries(data.parametros).forEach(([k, v]) => qs.set(k, String(v)));
            data.endpoint = endpoint;
            data.url_completa = `${endpoint}?${qs.toString()}`;
            if (data.respuesta && typeof data.respuesta === 'object') {
                data.respuesta = { ...data.respuesta, pagina: paginaPaso };
            }
            const {
                json: _j,
                respuesta_json: _rj,
                respuesta: _r,
                ...paraJson
            } = data;
            data.json = JSON.stringify(
                Object.fromEntries(Object.keys(paraJson).sort().map((k) => [k, paraJson[k]])),
                null,
                2,
            );
            return data;
        }

        function buildConsultaPreview(paso, indice, total) {
            const params = parametrosConsultaPaso(paso);
            const endpoint = `${mpApi.baseUrl}${mpApi.path}`;
            const qs = new URLSearchParams();
            Object.entries(params).forEach(([k, v]) => qs.set(k, String(v)));

            const payload = {
                endpoint,
                filtro_fecha: new Date().toISOString().slice(0, 10),
                header_ticket: '(configurado)',
                metodo: 'GET',
                parametros: params,
                paso: indice != null && total != null ? `${indice + 1}/${total}` : null,
                region_nombre: paso?.region_nombre ?? null,
                total_api: null,
                total_publicadas_hoy: null,
                url_completa: `${endpoint}?${qs.toString()}`,
            };

            return payload;
        }

        function setDebugAbierto(abierto) {
            if (!debugBody) return;
            debugBody.classList.toggle('d-none', !abierto);
            if (debugToggle) {
                debugToggle.setAttribute('aria-expanded', abierto ? 'true' : 'false');
            }
            if (debugToggleChevron) {
                debugToggleChevron.classList.toggle('bi-chevron-down', !abierto);
                debugToggleChevron.classList.toggle('bi-chevron-up', abierto);
            }
        }

        if (debugToggle && debugBody) {
            debugToggle.addEventListener('click', () => {
                setDebugAbierto(debugBody.classList.contains('d-none'));
            });
        }

        function mostrarDebugConsulta(consulta, paso, indice, total, nota) {
            if (!debugPanel || !debugConsultaJson) return;

            let data = consulta && typeof consulta === 'object' ?
                consulta :
                buildConsultaPreview(paso, indice, total);
            data = sincronizarConsultaConPaginaPaso(data, paso);

            const url = data.url_completa ||
                (data.endpoint && data.parametros ?
                    `${data.endpoint}?${new URLSearchParams(Object.entries(data.parametros).sort()).toString()}` :
                    '');

            if (debugEndpointUrl) {
                debugEndpointUrl.textContent = url || `${data.metodo || 'GET'} ${data.endpoint || ''}`;
            }

            if (debugPasoLine) {
                const fraseRaw = paso?.frase ?? data.parametros?.q ?? '';
                const frase = (!fraseRaw || fraseRaw === '(todas)') ? 'todas las frases' : fraseRaw;
                const regionNombre = paso?.region_nombre || data.region_nombre || (`Región ${paso?.region ?? data.parametros?.region ?? ''}`);
                const pasoTxt = indice != null && total != null ? `Paso ${indice + 1}/${total}` : '';
                const paginaMp = Number(paso?.pagina ?? data.respuesta?.pagina ?? data.parametros?.numero_pagina);
                const paginasMax = Number(paso?.paginas_max);
                const paginaTxt = Number.isFinite(paginaMp) && paginaMp > 0 ?
                    (Number.isFinite(paginasMax) && paginasMax > 0 ? `pág ${paginaMp}/${paginasMax}` : `pág ${paginaMp}`) :
                    '';
                let linea = [pasoTxt, `«${frase}»`, regionNombre, paginaTxt].filter(Boolean).join(' · ');
                if (nota) linea += ` — ${nota}`;
                const terminado = paso?.resultado && !['pendiente', 'en_curso'].includes(paso.resultado);
                if (terminado && data.total_api != null) {
                    linea += ` — API devolvió ${data.total_api}, publicadas hoy: ${data.total_publicadas_hoy ?? 0}`;
                }
                debugPasoLine.textContent = linea;
            }

            const {
                json: _json,
                respuesta_json: _rjson,
                respuesta: _resp,
                ...sinJson
            } = data;
            const ordenado = Object.fromEntries(Object.keys(sinJson).sort().map((k) => [k, sinJson[k]]));
            debugConsultaJson.textContent = data.json || JSON.stringify(ordenado, null, 2);

            if (debugRespuestaJson) {
                const resp = data.respuesta && typeof data.respuesta === 'object' ? data.respuesta : null;
                const terminado = paso?.resultado && !['pendiente', 'en_curso'].includes(paso.resultado);
                const cancelado = paso?.resultado === 'cancelado';
                const muestra = Array.isArray(resp?.muestra) ? resp.muestra : [];
                const hayPaginaMp = resp?.items_pagina != null;
                const hayRespuestaMp = hayPaginaMp || muestra.length > 0;
                const paginaMp = resp?.pagina != null ? Number(resp.pagina) : null;
                const itemsPagina = hayPaginaMp ? Number(resp.items_pagina) : null;
                const itemsAcum = resp?.items_recibidos ?? resp?.items_acumulados;
                const esperandoWorker = typeof nota === 'string' && /esperando worker|en cola/i.test(nota);
                const errorMsg = String(resp?.error_mensaje || paso?.error || '').trim();
                const errorTipo = String(resp?.error_tipo || '').trim();
                const hayError = Boolean(resp?.error) || errorMsg !== '';

                if (cancelado) {
                    debugRespuestaJson.textContent = 'Búsqueda cancelada; se detuvo la espera a Mercado Público.';
                    if (debugRespuestaLine) {
                        debugRespuestaLine.textContent = 'Cancelado — la consulta en curso no se completó.';
                    }
                } else if (hayError) {
                    const payload = {
                        error: true,
                        error_tipo: errorTipo || 'error',
                        error_mensaje: errorMsg || 'Error sin detalle',
                        pagina: paginaMp,
                        items_pagina: itemsPagina,
                        items_acumulados: itemsAcum,
                        muestra,
                    };
                    debugRespuestaJson.textContent = data.respuesta_json && resp?.error
                        ? data.respuesta_json
                        : JSON.stringify(payload, null, 2);
                    if (debugRespuestaLine) {
                        const tipoTxt = errorTipo === 'base_datos'
                            ? 'Error de base de datos'
                            : (errorTipo === 'timeout_mp' || errorTipo === 'timeout_worker'
                                ? 'Timeout / página lenta'
                                : (errorTipo === 'http_mp' ? 'Error HTTP Mercado Público' : 'Error'));
                        const pagTxt = paginaMp != null ? ` (pág ${paginaMp})` : '';
                        debugRespuestaLine.textContent = `${tipoTxt}${pagTxt} — se continúa con la siguiente página si aplica.`;
                    }
                } else if (hayRespuestaMp && resp) {
                    const porFraseDbg = (paso?.encontradas_por_frase && typeof paso.encontradas_por_frase === 'object')
                        ? paso.encontradas_por_frase
                        : (resp.encontradas_por_frase && typeof resp.encontradas_por_frase === 'object'
                            ? resp.encontradas_por_frase
                            : null);
                    const muestraMatch = Array.isArray(paso?.encontradas_muestra)
                        ? paso.encontradas_muestra
                        : (Array.isArray(resp.encontradas_muestra) ? resp.encontradas_muestra : []);
                    const payloadDbg = { ...resp };
                    if (porFraseDbg && Object.keys(porFraseDbg).length > 0) {
                        payloadDbg.encontradas_por_frase = porFraseDbg;
                    }
                    if (muestraMatch.length > 0) {
                        payloadDbg.encontradas_muestra = muestraMatch;
                    }
                    debugRespuestaJson.textContent = JSON.stringify(payloadDbg, null, 2);
                    if (debugRespuestaLine) {
                        const partes = [];
                        if (paginaMp != null) partes.push(`página ${paginaMp}`);
                        if (itemsPagina != null) partes.push(`${itemsPagina} ítem(s) en esta página`);
                        if (itemsAcum != null) partes.push(`${itemsAcum} acumulados`);
                        const coinciden = resp.coinciden_hoy ?? resp.encontradas_pagina ?? paso?.encontradas;
                        if (coinciden != null) partes.push(`cotiz. ${coinciden}`);
                        if (porFraseDbg && Object.keys(porFraseDbg).length > 0) {
                            const top = Object.entries(porFraseDbg)
                                .sort((a, b) => Number(b[1]) - Number(a[1]))
                                .slice(0, 4)
                                .map(([f, n]) => `${f}×${n}`);
                            partes.push(top.join(', '));
                        }
                        if (muestra.length > 0) partes.push(`muestra MP ${muestra.length}`);
                        if (muestraMatch.length > 0) partes.push(`muestra match ${muestraMatch.length}`);
                        debugRespuestaLine.textContent = partes.length ?
                            (terminado ? `MP — ${partes.join(' · ')}.` : `Respuesta MP — ${partes.join(' · ')}.`) :
                            'Respuesta de Mercado Público recibida.';
                    }
                } else if (!terminado) {
                    if (esperandoWorker) {
                        debugRespuestaJson.textContent =
                            'Job en cola sin tomar. Aún no se consultó Mercado Público — verifique el worker (RUN_QUEUE_WORKER=true).';
                        if (debugRespuestaLine) {
                            debugRespuestaLine.textContent = 'Esperando worker — sin respuesta MP todavía.';
                        }
                    } else {
                        debugRespuestaJson.textContent = 'Esperando respuesta de Mercado Público…';
                        if (debugRespuestaLine) {
                            const pagTxt = paginaMp != null ? ` (página ${paginaMp})` : '';
                            debugRespuestaLine.textContent = itemsAcum != null ?
                                `En curso${pagTxt} — ${itemsAcum} ítem(s) leídos hasta ahora.` :
                                `En curso${pagTxt} — consultando API…`;
                        }
                    }
                } else {
                    debugRespuestaJson.textContent = 'Sin respuesta registrada para este paso.';
                    if (debugRespuestaLine) debugRespuestaLine.textContent = '';
                }
            }

            debugPanel.classList.remove('d-none');
        }

        function actualizarDebugDesdeCorrida(corrida) {
            const pasos = Array.isArray(corrida?.pasos_resumen) ? corrida.pasos_resumen : [];
            const total = pasos.length;
            if (total === 0) {
                return;
            }

            let idx = -1;
            // Mientras corre: preferir el paso en curso; si no, el pendiente.
            if (corrida.estado === 'running') {
                idx = pasos.findIndex((p) => p?.resultado === 'en_curso');
                if (idx < 0) {
                    idx = pasos.findIndex((p) => p?.resultado === 'pendiente');
                }
            }
            // Si no hay pendiente (o ya terminó): último paso con consulta real.
            if (idx < 0) {
                for (let i = pasos.length - 1; i >= 0; i--) {
                    if (pasos[i]?.consulta && typeof pasos[i].consulta === 'object') {
                        idx = i;
                        break;
                    }
                }
            }
            if (idx < 0) {
                idx = 0;
            }

            const paso = pasos[idx];
            const hayEnCurso = pasos.some((p) => p?.resultado === 'en_curso');
            const mensajeLower = String(corrida?.mensaje || '').toLowerCase();
            const esperandoWorker = corrida?.estado === 'running' &&
                !hayEnCurso &&
                (
                    Boolean(corrida.worker_stalled) ||
                    mensajeLower.includes('esperando worker') ||
                    mensajeLower.includes('encolada') ||
                    mensajeLower.includes('en cola')
                );
            let nota = null;
            if (paso?.error) {
                nota = `${paso.error} — la búsqueda continúa con la siguiente región o reintento.`;
            } else if (corrida.estado === 'cancelled') {
                nota = 'búsqueda cancelada';
            } else if (esperandoWorker && (paso?.resultado === 'pendiente' || !paso?.resultado)) {
                nota = 'esperando worker (job en cola)';
            } else if (corrida.estado === 'running' && (paso?.resultado === 'pendiente' || paso?.resultado === 'en_curso')) {
                const pag = Number(paso?.pagina);
                nota = Number.isFinite(pag) && pag > 0 ?
                    `consulta página ${pag} en curso…` :
                    'consulta en curso…';
            }
            mostrarDebugConsulta(paso?.consulta || null, paso, idx, total, nota);
        }

        function limpiarDebugConsulta() {
            debugPanel?.classList.add('d-none');
            setDebugAbierto(false);
            if (debugEndpointUrl) debugEndpointUrl.textContent = '';
            if (debugPasoLine) debugPasoLine.textContent = '';
            if (debugConsultaJson) debugConsultaJson.textContent = '';
            if (debugRespuestaLine) debugRespuestaLine.textContent = '';
            if (debugRespuestaJson) debugRespuestaJson.textContent = '';
        }

        function textoDetallePaso(paso, indice, total, consulta) {
            const frase = paso?.frase ?? '';
            const regionNombre = paso?.region_nombre || ('Región ' + (paso?.region ?? ''));
            let texto = `Consultando «${frase}» · ${regionNombre} (${indice + 1}/${total})`;
            if (consulta) {
                texto += ` — API: ${consulta.total_api ?? 0}, publicadas hoy: ${consulta.total_publicadas_hoy ?? 0}`;
            }
            return texto;
        }

        function mostrarError(msg) {
            mostrarErrorFatal(msg);
        }

        function cancelarBusqueda() {
            if (!buscando || !urls.cancelar) return;
            if (btnCancelar) btnCancelar.disabled = true;
            relDetalle.textContent = 'Cancelando…';
            postJson(urls.cancelar, {})
                .then((data) => aplicarEstadoCorrida(data.corrida))
                .catch((e) => mostrarError(e.message || String(e)));
        }

        let reanudandoSilencioso = false;

        function reanudarBusquedaSilencioso() {
            if (!urls.reanudar || reanudandoSilencioso) return;
            reanudandoSilencioso = true;
            postJson(urls.reanudar, {})
                .then((data) => {
                    if (data && data.corrida) {
                        aplicarEstadoCorrida(data.corrida);
                    }
                })
                .catch(() => {})
                .finally(() => {
                    setTimeout(() => {
                        reanudandoSilencioso = false;
                    }, 5000);
                });
        }

        async function postJson(url, body) {
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(body || {}),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || data.ok === false) {
                const err = new Error(data.error || data.message || (`HTTP ${res.status}`));
                err.consulta = data.consulta ?? null;
                throw err;
            }
            return data;
        }

        async function getJson(url) {
            const res = await fetch(url, {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || data.ok === false) {
                throw new Error(data.error || data.message || (`HTTP ${res.status}`));
            }
            return data;
        }

        function detenerPolling() {
            if (pollTimer) {
                clearTimeout(pollTimer);
                pollTimer = null;
            }
        }

        function setRenderKeepAliveProceso(activo) {
            if (!window.CotizRenderKeepAlive) {
                return;
            }
            if (activo) {
                window.CotizRenderKeepAlive.start();
            } else {
                window.CotizRenderKeepAlive.stop();
            }
        }

        function mostrarAvisoPaso(msg) {
            relError.textContent = msg || '';
            relError.classList.remove('d-none', 'alert-danger');
            relError.classList.add('alert-warning');
        }

        function mostrarErrorFatal(msg) {
            relError.textContent = msg || 'Error en la consulta.';
            relError.classList.remove('d-none', 'alert-warning');
            relError.classList.add('alert-danger');
        }

        const BADGE_PASO = {
            ok: 'text-bg-success',
            ok_reintento: 'text-bg-success',
            ok_con_hueco: 'text-bg-warning',
            fallo_reintentara: 'text-bg-warning',
            fallo_definitivo: 'text-bg-danger',
            en_curso: 'text-bg-primary',
            pendiente: 'text-bg-secondary',
            cancelado: 'text-bg-dark',
            esperando_worker: 'text-bg-warning',
            esperando_mp: 'text-bg-info',
            procesando_match: 'text-bg-primary',
        };

        function formatearDia(fecha) {
            if (!fecha) return '—';
            const [anio, mes, dia] = String(fecha).split('-');
            return (anio && mes && dia) ? `${dia}-${mes}-${anio}` : String(fecha);
        }

        function etiquetaEsperaPaso(paso, corridaMeta) {
            const resultado = String(paso?.resultado || '');
            const mensaje = String(corridaMeta?.mensaje || '').toLowerCase();
            const hayEnCurso = Boolean(corridaMeta?.hayEnCurso);
            const esperandoWorker = Boolean(corridaMeta?.esperandoWorker);

            if (resultado === 'en_curso') {
                const pagina = Number(paso.pagina);
                const paginasMax = Number(paso.paginas_max);
                const maxTxt = (Number.isFinite(pagina) && pagina > 0)
                    ? (Number.isFinite(paginasMax) && paginasMax > 0 ? ` · pág ${pagina}/${paginasMax}` : ` · pág ${pagina}`)
                    : '';
                const itemsPagina = Number(paso.items_pagina);
                const matchRev = Number(paso.match_revisados);
                const matchTot = Number(paso.match_total);
                const matchSeg = Number(paso.match_segundos);
                const fase = String(paso.fase || '');

                const enMatch = fase === 'match'
                    || (Number.isFinite(matchRev) && matchRev > 0)
                    || (Number.isFinite(itemsPagina) && itemsPagina > 0);

                if (enMatch) {
                    let texto = 'Procesando match' + maxTxt;
                    if (Number.isFinite(matchTot) && matchTot > 0) {
                        const rev = Number.isFinite(matchRev) && matchRev > 0 ? matchRev : 0;
                        texto += ` · ${rev}/${matchTot}`;
                    } else if (Number.isFinite(itemsPagina) && itemsPagina > 0) {
                        texto += ` · ${itemsPagina} ítems`;
                    }
                    const cotiz = Number(paso.encontradas);
                    if (Number.isFinite(cotiz) && cotiz > 0) {
                        texto += ` · ${cotiz} cotiz.`;
                    }
                    if (Number.isFinite(matchSeg) && matchSeg > 0) {
                        texto += ` · ${matchSeg}s`;
                    }
                    return { clave: 'procesando_match', texto };
                }

                return {
                    clave: 'esperando_mp',
                    texto: 'Esperando Mercado Público' + maxTxt,
                };
            }

            if (resultado === 'pendiente' && esperandoWorker && !hayEnCurso) {
                if (mensaje.includes('esperando worker')) {
                    return { clave: 'esperando_worker', texto: 'Esperando worker' };
                }
                return { clave: 'esperando_worker', texto: 'En cola' };
            }

            return null;
        }

        function renderPasosCorrida(pasos, corrida = null) {
            if (!relPasos || !relPasosTbody) return;
            if (!Array.isArray(pasos) || pasos.length === 0) {
                relPasos.classList.add('d-none');
                return;
            }

            relPasos.classList.remove('d-none');
            const terminados = pasos.filter((p) => p.resultado && !['pendiente', 'en_curso'].includes(p.resultado)).length;
            if (relPasosContador) {
                relPasosContador.textContent = `${terminados}/${pasos.length}`;
            }

            const hayEnCurso = pasos.some((p) => p?.resultado === 'en_curso');
            const mensaje = String(corrida?.mensaje || '');
            const mensajeLower = mensaje.toLowerCase();
            const esperandoWorker = Boolean(corrida) &&
                corrida.estado === 'running' &&
                !hayEnCurso &&
                (
                    Boolean(corrida.worker_stalled) ||
                    mensajeLower.includes('esperando worker') ||
                    mensajeLower.includes('encolada') ||
                    mensajeLower.includes('en cola')
                );
            const corridaMeta = { mensaje, hayEnCurso, esperandoWorker };

            relPasosTbody.innerHTML = '';
            pasos.forEach((paso, idx) => {
                const tr = document.createElement('tr');

                const tdNum = document.createElement('td');
                tdNum.className = 'text-muted tabular-nums';
                tdNum.textContent = String(idx + 1);

                const tdDia = document.createElement('td');
                tdDia.className = 'text-nowrap tabular-nums';
                tdDia.textContent = paso.tomado_at_texto || formatearDia(paso.fecha_busqueda);
                if (paso.tomado_at_texto) {
                    tdDia.title = 'Tomado ' + paso.tomado_at_texto;
                }

                const tdRegion = document.createElement('td');
                tdRegion.className = 'text-nowrap';
                tdRegion.textContent = paso.region_nombre || (paso.region ? `Región ${paso.region}` : '—');

                const tdFrase = document.createElement('td');
                const frasePaso = paso.frase || '';
                const etiquetaFrase = (!frasePaso || frasePaso === '(todas)') ?
                    'todas las frases' :
                    frasePaso;
                const porFrase = (paso.encontradas_por_frase && typeof paso.encontradas_por_frase === 'object')
                    ? paso.encontradas_por_frase
                    : null;
                if (porFrase && Object.keys(porFrase).length > 0) {
                    const partes = Object.entries(porFrase)
                        .sort((a, b) => Number(b[1]) - Number(a[1]))
                        .slice(0, 5)
                        .map(([f, n]) => `${escapeHtml(String(f))}×${Number(n) || 0}`);
                    tdFrase.innerHTML =
                        `<div class="small">${escapeHtml(etiquetaFrase)}</div>` +
                        `<div class="text-muted" style="font-size:0.7rem;line-height:1.25;">${partes.join(' · ')}</div>`;
                } else {
                    tdFrase.textContent = etiquetaFrase;
                }

                const tdEncontradas = document.createElement('td');
                tdEncontradas.className = 'text-end tabular-nums';
                if (paso.resultado === 'pendiente' || paso.resultado === 'cancelado' ||
                    paso.encontradas === null || paso.encontradas === undefined) {
                    tdEncontradas.textContent = '—';
                    tdEncontradas.classList.add('text-muted');
                } else {
                    tdEncontradas.textContent = String(Number(paso.encontradas) || 0);
                    if (paso.resultado === 'en_curso') {
                        tdEncontradas.classList.add('fw-semibold', 'text-primary');
                    }
                }

                const tdConsultaDesde = document.createElement('td');
                tdConsultaDesde.className = 'text-nowrap';
                const consultaDesdeTxt = paso.cambio_desde_texto
                    || (paso.cambio_desde ? formatearFechaHora(paso.cambio_desde) : null);
                if (consultaDesdeTxt && consultaDesdeTxt !== '—') {
                    tdConsultaDesde.classList.add('tabular-nums');
                    const fechaConsultaEl = document.createElement('div');
                    fechaConsultaEl.className = 'small';
                    fechaConsultaEl.textContent = consultaDesdeTxt;
                    tdConsultaDesde.appendChild(fechaConsultaEl);
                    const modoParts = [];
                    if (paso.reintento_fallo_previo) {
                        modoParts.push('reintento (desde cursor)');
                    } else if (paso.consulta_incremental) {
                        modoParts.push('incremental');
                    }
                    if (modoParts.length > 0) {
                        const modoEl = document.createElement('div');
                        modoEl.className = 'text-muted';
                        modoEl.style.fontSize = '0.7rem';
                        modoEl.textContent = modoParts.join(' · ');
                        tdConsultaDesde.appendChild(modoEl);
                    }
                    tdConsultaDesde.title = 'Inicio de la ventana cambio_desde enviada a Mercado Público para esta región.';
                } else {
                    tdConsultaDesde.textContent = '—';
                    tdConsultaDesde.classList.add('text-muted');
                    tdConsultaDesde.title = 'Ventana completa del día (desde 00:00) o paso aún sin parámetros.';
                }

                const tdUltimaCotiz = document.createElement('td');
                tdUltimaCotiz.className = 'text-nowrap';
                const refCodigo = paso.ultimo_cambio_visto_codigo
                    ? String(paso.ultimo_cambio_visto_codigo).trim()
                    : '';
                const refFechaTxt = paso.ultimo_cambio_visto_texto
                    || (paso.ultimo_cambio_visto ? formatearFechaHora(paso.ultimo_cambio_visto) : null);
                const proximaTxt = paso.proxima_corrida_desde_texto
                    || (paso.proxima_corrida_desde ? formatearFechaHora(paso.proxima_corrida_desde) : null);
                if ((refCodigo && refCodigo !== '—') || (refFechaTxt && refFechaTxt !== '—')) {
                    tdUltimaCotiz.classList.add('tabular-nums');
                    if (refCodigo && refCodigo !== '—') {
                        const codigoEl = document.createElement('div');
                        codigoEl.className = 'font-monospace small fw-semibold';
                        codigoEl.textContent = refCodigo;
                        tdUltimaCotiz.appendChild(codigoEl);
                    }
                    if (refFechaTxt && refFechaTxt !== '—') {
                        const fechaEl = document.createElement('div');
                        fechaEl.className = 'small text-muted';
                        fechaEl.textContent = refFechaTxt;
                        tdUltimaCotiz.appendChild(fechaEl);
                    }
                    let tooltip = 'Última cotización revisada en Mercado Público para esta región.';
                    if (proximaTxt && proximaTxt !== '—') {
                        tooltip += ` Próxima corrida desde ${proximaTxt}.`;
                    }
                    tdUltimaCotiz.title = tooltip;
                } else if (proximaTxt && proximaTxt !== '—') {
                    tdUltimaCotiz.textContent = '—';
                    tdUltimaCotiz.classList.add('text-muted');
                    tdUltimaCotiz.title = `Sin cotización revisada en esta corrida. Próxima corrida desde ${proximaTxt}.`;
                } else {
                    tdUltimaCotiz.textContent = '—';
                    tdUltimaCotiz.classList.add('text-muted');
                }

                const tdPagina = document.createElement('td');
                tdPagina.className = 'text-end text-nowrap tabular-nums';
                const pagina = Number(paso.pagina);
                const paginasMax = Number(paso.paginas_max);
                const itemsLeidos = Number(paso.items_leidos);
                if (Number.isFinite(pagina) && pagina > 0) {
                    const maxTxt = Number.isFinite(paginasMax) && paginasMax > 0 ? `/${paginasMax}` : '';
                    let paginaTxt = `${pagina}${maxTxt}`;
                    const itemsPagina = Number(paso.items_pagina);
                    const matchRev = Number(paso.match_revisados);
                    const matchTot = Number(paso.match_total);
                    if (Number.isFinite(matchTot) && matchTot > 0 && paso.resultado === 'en_curso') {
                        const rev = Number.isFinite(matchRev) ? matchRev : 0;
                        paginaTxt += ` · match ${rev}/${matchTot}`;
                    } else if (Number.isFinite(itemsPagina) && itemsPagina > 0) {
                        paginaTxt += ` · ${itemsPagina}/pág`;
                    }
                    if (Number.isFinite(itemsLeidos) && itemsLeidos > 0) {
                        paginaTxt += ` · acum ${itemsLeidos}`;
                    }
                    tdPagina.textContent = paginaTxt;
                } else {
                    tdPagina.textContent = '—';
                    tdPagina.classList.add('text-muted');
                }

                const tdMatchTiempo = document.createElement('td');
                tdMatchTiempo.className = 'text-end text-nowrap tabular-nums';
                const matchSeg = Number(paso.match_segundos);
                const matchSegAcum = Number(paso.match_segundos_acum);
                const liveMatch = (Number.isFinite(matchSeg) && matchSeg > 0) ? matchSeg : 0;
                const acumMatch = (Number.isFinite(matchSegAcum) && matchSegAcum > 0) ? matchSegAcum : 0;
                const enMatchLive = paso.resultado === 'en_curso' &&
                    (String(paso.fase || '') === 'match' || liveMatch > 0);
                const matchSegMostrar = enMatchLive
                    ? (acumMatch + liveMatch)
                    : (liveMatch > 0 ? liveMatch : (acumMatch > 0 ? acumMatch : null));
                if (matchSegMostrar != null && matchSegMostrar > 0) {
                    tdMatchTiempo.textContent = formatearDuracionSegs(matchSegMostrar);
                    if (enMatchLive) {
                        tdMatchTiempo.classList.add('fw-semibold', 'text-primary');
                    }
                } else {
                    tdMatchTiempo.textContent = '—';
                    tdMatchTiempo.classList.add('text-muted');
                }

                const tdTiempo = document.createElement('td');
                tdTiempo.className = 'text-end text-nowrap tabular-nums';
                const duracionTexto = paso.duracion_texto ||
                    (paso.duracion_segundos != null ? formatearDuracionSegs(paso.duracion_segundos) : null);
                if (duracionTexto) {
                    tdTiempo.textContent = duracionTexto;
                } else {
                    tdTiempo.textContent = '—';
                    tdTiempo.classList.add('text-muted');
                }

                const tdResultado = document.createElement('td');
                const espera = etiquetaEsperaPaso(paso, corridaMeta);
                const badge = document.createElement('span');
                if (espera) {
                    badge.className = `badge ${BADGE_PASO[espera.clave] || 'text-bg-secondary'}`;
                    badge.textContent = espera.texto;
                } else {
                    badge.className = `badge ${BADGE_PASO[paso.resultado] || 'text-bg-secondary'}`;
                    badge.textContent = paso.etiqueta || 'Pendiente';
                }
                tdResultado.appendChild(badge);
                if (paso.error) {
                    const err = document.createElement('div');
                    err.className = 'text-danger small mt-1';
                    err.textContent = paso.error;
                    tdResultado.appendChild(err);
                }

                tr.append(tdNum, tdDia, tdRegion, tdFrase, tdEncontradas, tdConsultaDesde, tdUltimaCotiz, tdPagina, tdMatchTiempo, tdTiempo, tdResultado);
                relPasosTbody.appendChild(tr);
            });
        }

        function indiceRegionConfig(region) {
            const codigo = Number(region) || 0;
            if (!Array.isArray(regionesOrdenConfig) || regionesOrdenConfig.length === 0) {
                return 999;
            }
            const pos = regionesOrdenConfig.indexOf(codigo);
            return pos >= 0 ? pos : 999;
        }

        function listaProgresoRegiones(vinculo) {
            // Preferir lista ordenada del servidor (evita que JSON reordene claves "3","13",…).
            if (vinculo && Array.isArray(vinculo.progreso_regiones) && vinculo.progreso_regiones.length > 0) {
                return vinculo.progreso_regiones.filter((s) => s && (Number(s.total) > 0 || Number(s.no_vinculadas_mp) > 0));
            }
            const porRegion = vinculo && vinculo.progreso_por_region && typeof vinculo.progreso_por_region === 'object'
                ? vinculo.progreso_por_region
                : {};
            return Object.values(porRegion)
                .filter((s) => s && (Number(s.total) > 0 || Number(s.no_vinculadas_mp) > 0))
                .sort((a, b) => {
                    const ia = indiceRegionConfig(a.region);
                    const ib = indiceRegionConfig(b.region);
                    if (ia !== ib) return ia - ib;
                    return (Number(a.region) || 0) - (Number(b.region) || 0);
                });
        }

        function renderVinculoRegiones(vinculo) {
            const wrap = document.getElementById('vin-regiones-wrap');
            const tbody = document.getElementById('vin-regiones-tbody');
            const contador = document.getElementById('vin-regiones-contador');
            if (!wrap || !tbody) return;

            const regiones = listaProgresoRegiones(vinculo);
            if (regiones.length === 0) {
                wrap.classList.add('d-none');
                tbody.innerHTML = '';
                if (contador) contador.textContent = '0';
                return;
            }

            wrap.classList.remove('d-none');
            // El panel queda cerrado: el usuario lo abre con el botón (mismo diseño que la búsqueda).
            let totalCotiz = 0;
            let hechosCotiz = 0;
            let fallidasMp = 0;
            regiones.forEach((s) => {
                totalCotiz += Number(s.total) || 0;
                hechosCotiz += Number(s.hechos) || 0;
                fallidasMp += Number(s.no_vinculadas_mp) || 0;
            });
            if (contador) {
                const base = `${hechosCotiz}/${totalCotiz}`;
                contador.textContent = fallidasMp > 0 ? `${base} · ${fallidasMp} sin vinc. MP` : base;
                contador.classList.toggle('text-bg-danger', fallidasMp > 0);
                contador.classList.toggle('text-bg-secondary', fallidasMp <= 0);
            }
            tbody.innerHTML = '';
            regiones.forEach((stats) => {
                const tr = document.createElement('tr');
                const total = Number(stats.total) || 0;
                const hechos = Number(stats.hechos) || 0;
                const pct = Number(stats.porcentaje) || 0;
                const prodVinc = Number(stats.productos_vinculados) || 0;
                const prodTotal = Number(stats.productos_total) || 0;
                const pctVinc = Number(stats.porcentaje_vinculados) || 0;
                const sinVincMp = Number(stats.no_vinculadas_mp) || 0;

                const tdRegion = document.createElement('td');
                tdRegion.className = 'text-nowrap';
                tdRegion.textContent = stats.region_nombre || `Región ${stats.region || '—'}`;

                const tdCotiz = document.createElement('td');
                tdCotiz.className = 'text-end tabular-nums';
                tdCotiz.textContent = String(total);

                const tdProc = document.createElement('td');
                tdProc.className = 'text-end tabular-nums';
                tdProc.textContent = `${hechos}/${total}`;
                tdProc.classList.add(pct >= 100 ? 'text-success' : (hechos > 0 ? 'text-primary' : 'text-muted'));

                const tdPct = document.createElement('td');
                tdPct.className = 'text-end tabular-nums';
                tdPct.textContent = `${pct}%`;
                tdPct.classList.add(pct >= 100 ? 'text-success' : (hechos > 0 ? 'text-primary' : 'text-muted'));

                const tdSinVincMp = document.createElement('td');
                tdSinVincMp.className = 'text-end tabular-nums';
                tdSinVincMp.textContent = sinVincMp > 0 ? String(sinVincMp) : '—';
                if (sinVincMp > 0) {
                    tdSinVincMp.classList.add('text-danger', 'fw-semibold');
                    tdSinVincMp.title = 'Cotizaciones donde Mercado Público no respondió o falló la vinculación';
                } else {
                    tdSinVincMp.classList.add('text-muted');
                }

                const tdProd = document.createElement('td');
                tdProd.className = 'text-end tabular-nums';
                if (prodTotal > 0) {
                    tdProd.textContent = `${prodVinc}/${prodTotal}`;
                } else {
                    tdProd.textContent = hechos > 0 ? '0/0' : '—';
                    if (hechos === 0) tdProd.classList.add('text-muted');
                }

                const tdPctVinc = document.createElement('td');
                tdPctVinc.className = 'text-end tabular-nums';
                if (prodTotal > 0) {
                    tdPctVinc.textContent = `${pctVinc}%`;
                    tdPctVinc.classList.add(pctVinc >= 50 ? 'text-success' : (pctVinc > 0 ? 'text-primary' : 'text-muted'));
                } else {
                    tdPctVinc.textContent = '—';
                    tdPctVinc.classList.add('text-muted');
                }

                tr.append(tdRegion, tdCotiz, tdProc, tdPct, tdSinVincMp, tdProd, tdPctVinc);
                tbody.appendChild(tr);
            });
        }

        const vinRegionesToggle = document.getElementById('vin-regiones-toggle');
        const vinRegionesPanel = document.getElementById('vin-regiones-panel');
        const vinRegionesChevron = document.getElementById('vin-regiones-chevron');

        function setVinRegionesPanelAbierto(abierto) {
            if (!vinRegionesPanel) return;
            vinRegionesPanel.classList.toggle('d-none', !abierto);
            if (vinRegionesToggle) {
                vinRegionesToggle.setAttribute('aria-expanded', abierto ? 'true' : 'false');
            }
            if (vinRegionesChevron) {
                vinRegionesChevron.classList.toggle('bi-chevron-down', !abierto);
                vinRegionesChevron.classList.toggle('bi-chevron-up', abierto);
            }
        }
        if (vinRegionesToggle && vinRegionesPanel) {
            vinRegionesToggle.addEventListener('click', () => {
                setVinRegionesPanelAbierto(vinRegionesPanel.classList.contains('d-none'));
            });
        }

        const relPasosChevron = document.getElementById('rel-pasos-chevron');

        function setPasosPanelAbierto(abierto) {
            if (!relPasosPanel) return;
            relPasosPanel.classList.toggle('d-none', !abierto);
            if (relPasosToggle) {
                relPasosToggle.setAttribute('aria-expanded', abierto ? 'true' : 'false');
            }
            if (relPasosChevron) {
                relPasosChevron.classList.toggle('bi-chevron-down', !abierto);
                relPasosChevron.classList.toggle('bi-chevron-up', abierto);
            }
        }
        if (relPasosToggle && relPasosPanel) {
            relPasosToggle.addEventListener('click', () => {
                setPasosPanelAbierto(relPasosPanel.classList.contains('d-none'));
            });
        }

        function setEventosPanelAbierto(abierto) {
            if (!relEventosPanel) return;
            relEventosPanel.classList.toggle('d-none', !abierto);
            if (relEventosToggle) {
                relEventosToggle.setAttribute('aria-expanded', abierto ? 'true' : 'false');
            }
            if (relEventosChevron) {
                relEventosChevron.classList.toggle('bi-chevron-down', !abierto);
                relEventosChevron.classList.toggle('bi-chevron-up', abierto);
            }
        }
        if (relEventosToggle && relEventosPanel) {
            relEventosToggle.addEventListener('click', () => {
                setEventosPanelAbierto(relEventosPanel.classList.contains('d-none'));
            });
        }

        function formatearHoraEvento(iso) {
            if (!iso) return '';
            const d = new Date(iso);
            if (Number.isNaN(d.getTime())) return '';
            return d.toLocaleTimeString('es-CL', { hour12: false });
        }

        function badgeClaseEvento(tipo) {
            switch (String(tipo || '')) {
                case 'esperando_worker':
                case 'worker_error':
                case 'mp_pagina_timeout':
                case 'mp_pagina_error':
                    return 'text-bg-warning';
                case 'mp_pagina_retry':
                    return 'text-bg-info';
                case 'region_error':
                    return 'text-bg-danger';
                case 'region_ok':
                case 'mp_pagina_ok':
                case 'completada':
                    return 'text-bg-success';
                case 'mp_pagina':
                case 'region':
                    return 'text-bg-info';
                case 'reencolada':
                case 'encolada':
                    return 'text-bg-secondary';
                case 'cancelada':
                    return 'text-bg-dark';
                default:
                    return 'text-bg-light text-dark border';
            }
        }

        function renderEventosCorrida(eventos) {
            if (!relEventos || !relEventosLista) return;
            const lista = Array.isArray(eventos) ? eventos : [];
            if (lista.length === 0) {
                relEventos.classList.add('d-none');
                relEventosLista.innerHTML = '';
                if (relEventosContador) relEventosContador.textContent = '0';
                return;
            }

            relEventos.classList.remove('d-none');
            if (relEventosContador) {
                relEventosContador.textContent = String(lista.length);
            }

            relEventosLista.innerHTML = lista.map((ev) => {
                const hora = formatearHoraEvento(ev?.t);
                const tipo = String(ev?.tipo || 'info');
                const texto = String(ev?.texto || '').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                return (
                    `<li class="d-flex gap-2 align-items-start py-1 border-bottom border-light-subtle">` +
                    `<span class="text-muted tabular-nums flex-shrink-0">${hora || '—'}</span>` +
                    `<span class="badge ${badgeClaseEvento(tipo)} flex-shrink-0">${tipo}</span>` +
                    `<span class="flex-grow-1">${texto}</span>` +
                    `</li>`
                );
            }).join('');
        }

        let syncParEnCurso = false;

        function formatearFechaSync(iso) {
            if (!iso) return null;
            const d = new Date(iso);
            if (Number.isNaN(d.getTime())) return null;
            return d.toLocaleString('es-CL', { hour12: false });
        }

        function setSyncDetalleAbierto(prefijo, abierto) {
            const panel = document.getElementById(`sync-${prefijo}-detalle-panel`);
            const toggle = document.getElementById(`sync-${prefijo}-detalle-toggle`);
            const chevron = document.getElementById(`sync-${prefijo}-detalle-chevron`);
            if (!panel) return;
            panel.classList.toggle('d-none', !abierto);
            if (toggle) {
                toggle.setAttribute('aria-expanded', abierto ? 'true' : 'false');
            }
            if (chevron) {
                chevron.classList.toggle('bi-chevron-down', !abierto);
                chevron.classList.toggle('bi-chevron-up', abierto);
            }
        }

        function setAdjuntosMasAbierto(abierto) {
            const panel = document.getElementById('sync-adj-mas-panel');
            const toggle = document.getElementById('sync-adj-mas-toggle');
            const chevron = document.getElementById('sync-adj-mas-chevron');
            if (!panel) return;
            panel.classList.toggle('d-none', !abierto);
            if (toggle) {
                toggle.setAttribute('aria-expanded', abierto ? 'true' : 'false');
            }
            if (chevron) {
                chevron.classList.toggle('bi-chevron-down', !abierto);
                chevron.classList.toggle('bi-chevron-up', abierto);
            }
        }

        function escapeHtmlSync(valor) {
            return String(valor ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        function pintarCierrePipeline(el, cierre) {
            if (!el) return;
            const c = cierre && typeof cierre === 'object' ? cierre : null;
            if (!c || !c.sin_mas_automatico) {
                el.innerHTML = '';
                el.classList.add('d-none');
                return;
            }
            const msg = String(c.mensaje || 'Sin más elementos por procesar.').trim();
            const siguiente = String(c.siguiente_proceso_label || '').trim();
            let html = `<i class="bi bi-check-circle"></i> ${escapeHtmlSync(msg)}`;
            if (siguiente) {
                html += `<br><span class="text-muted">Siguiente proceso:</span> <strong>${escapeHtmlSync(siguiente)}</strong>`;
            }
            el.innerHTML = html;
            el.classList.remove('d-none');
        }

        function pintarListaRecientes(ul, items, tipo) {
            if (!ul) return;
            const lista = Array.isArray(items) ? items : [];
            if (lista.length === 0) {
                ul.innerHTML = '';
                return;
            }
            ul.innerHTML = lista.map((item) => {
                const cod = escapeHtmlSync(String(item.codigo || '').toUpperCase());
                const cuando = formatearFechaSync(item.at) || '—';
                if (tipo === 'purge') {
                    return `<li class="small"><span class="text-success">${cod}</span> <span class="text-muted tabular-nums">${escapeHtmlSync(cuando)}</span></li>`;
                }
                const ok = String(item.estado || '') === 'ok';
                const badge = ok ? 'text-success' : 'text-danger';
                const icon = ok ? 'bi-check-lg' : 'bi-x-lg';
                return `<li class="small"><i class="bi ${icon} ${badge}"></i> <span class="${badge}">${cod}</span> <span class="text-muted tabular-nums">${escapeHtmlSync(cuando)}</span></li>`;
            }).join('');
        }

        function aplicarPipelineActivo(pipeline) {
            const banner = document.getElementById('pipeline-activo');
            const labelEl = document.getElementById('pipeline-activo-label');
            const detalleEl = document.getElementById('pipeline-activo-detalle');
            const cards = {
                busqueda: document.getElementById('oportunidad-estado'),
                vinculo: document.getElementById('vinculo-estado'),
                adjuntos: document.getElementById('sync-adjuntos-estado'),
                purge: document.getElementById('sync-adjuntos-estado'),
            };
            Object.values(cards).forEach((card) => {
                if (card) {
                    card.classList.remove('border', 'border-primary', 'border-2');
                }
            });
            const p = pipeline && typeof pipeline === 'object' ? pipeline : null;
            if (!p || !p.proceso) {
                if (banner) banner.classList.add('d-none');
                return;
            }
            if (banner) banner.classList.remove('d-none');
            if (labelEl) labelEl.textContent = String(p.label || p.proceso);
            if (detalleEl) {
                const det = String(p.detalle || '').trim();
                detalleEl.textContent = det ? `(${det})` : '';
            }
            const cardActiva = cards[p.proceso] || cards.adjuntos;
            if (cardActiva && (p.proceso === 'adjuntos' || p.proceso === 'purge' || p.proceso === 'busqueda' || p.proceso === 'vinculo')) {
                const target = p.proceso === 'purge' ? cards.adjuntos : (cards[p.proceso] || null);
                if (target) {
                    target.classList.add('border', 'border-primary', 'border-2');
                }
            }
        }

        function pintarMetaSyncPar(prefijo, ultimoProceso) {
            const inicioEl = document.getElementById(`sync-${prefijo}-inicio`);
            const finEl = document.getElementById(`sync-${prefijo}-fin`);
            const up = ultimoProceso && typeof ultimoProceso === 'object' ? ultimoProceso : null;
            const enProgreso = up ? up.en_progreso === true : false;
            const inicioMsCampo = up ? msDeIso(up.inicio || up.at) : null;
            const finMsCampo = enProgreso ? null : (up ? msDeIso(up.fin || (!up.en_progreso ? up.at : null)) : null);
            if (prefijo === 'cot') {
                syncCotInicioMs = inicioMsCampo;
                syncCotFinMs = finMsCampo;
            } else {
                syncVinInicioMs = inicioMsCampo;
                syncVinFinMs = finMsCampo;
            }
            if (inicioEl) {
                inicioEl.textContent = inicioMsCampo && up
                    ? formatearFechaHora(up.inicio || up.at)
                    : '—';
            }
            if (finEl) {
                finEl.textContent = finMsCampo && up
                    ? formatearFechaHora(up.fin || up.at)
                    : '—';
            }
            actualizarDuracionCampo(
                document.getElementById(`sync-${prefijo}-duracion`),
                inicioMsCampo,
                finMsCampo,
            );
        }

        function pintarPanelSync(prefijo, bloque, peer) {
            const badge = document.getElementById(`sync-${prefijo}-badge`);
            const resumen = document.getElementById(`sync-${prefijo}-resumen`);
            const detalle = document.getElementById(`sync-${prefijo}-detalle`);
            const errorEl = document.getElementById(`sync-${prefijo}-error`);
            const peerEl = document.getElementById(`sync-${prefijo}-peer`);
            const contador = document.getElementById(`sync-${prefijo}-detalle-contador`);
            const tbody = document.getElementById(`sync-${prefijo}-lotes-tbody`);
            const ultimoProcesoEl = document.getElementById(`sync-${prefijo}-ultimo-proceso`);
            if (!bloque) return;

            const pendientes = Number(bloque.pendientes) || 0;
            const codigos = Array.isArray(bloque.codigos) ? bloque.codigos : [];
            const lotes = Array.isArray(bloque.lotes) ? bloque.lotes : [];
            const ultimoOk = formatearFechaSync(bloque.ultimo_ok_at);
            const ultimoCount = bloque.ultimo_ok_count != null ? Number(bloque.ultimo_ok_count) : null;
            const ultimoError = String(bloque.ultimo_error || '').trim();

            if (badge) {
                badge.textContent = `${pendientes} pendiente${pendientes === 1 ? '' : 's'}`;
                badge.className = 'badge ' + (pendientes > 0 ? 'text-bg-warning' : 'text-bg-success');
            }
            if (peerEl) {
                peerEl.textContent = peer ? `→ ${peer}` : '';
            }
            if (contador) {
                contador.textContent = String(lotes.length);
            }

            const partesResumen = [];
            if (pendientes > 0) {
                partesResumen.push(`${pendientes} lote(s) en cola`);
            } else {
                partesResumen.push('Cola vacía');
            }
            if (prefijo === 'vin') {
                const locales = Number(bloque.locales_procesadas) || 0;
                const conPreview = Number(bloque.locales_con_preview) || 0;
                const sinPreview = Number(bloque.locales_sin_preview) || 0;
                const syncOk = Number(bloque.locales_sync_ok) || 0;
                const syncErr = Number(bloque.locales_sync_error) || 0;
                const syncOmit = Number(bloque.locales_sync_omitidos) || 0;
                const syncPend = Number(bloque.locales_sync_pendientes) || 0;
                if (locales > 0) {
                    partesResumen.push(`${locales} locales`);
                    if (conPreview > 0 || sinPreview > 0) {
                        partesResumen.push(`${conPreview} con preview` + (sinPreview > 0 ? ` · ${sinPreview} sin preview` : ''));
                    }
                    if (syncOk > 0 || syncErr > 0 || syncOmit > 0 || syncPend > 0) {
                        partesResumen.push(`par: ${syncOk} ok` +
                            (syncOmit > 0 ? ` · ${syncOmit} omit.` : '') +
                            (syncErr > 0 ? ` · ${syncErr} error` : '') +
                            (syncPend > 0 ? ` · ${syncPend} pend.` : ''));
                    }
                } else {
                    partesResumen.push('0 locales procesadas (hay que vincular aquí primero)');
                }
            }
            if (ultimoOk) {
                partesResumen.push(`Último OK: ${ultimoOk}` + (ultimoCount != null ? ` (${ultimoCount})` : ''));
            }
            if (resumen) {
                resumen.textContent = partesResumen.join(' · ');
                resumen.classList.toggle('text-muted', pendientes === 0 && !ultimoError);
            }

            pintarMetaSyncPar(prefijo, bloque.ultimo_proceso);

            if (ultimoProcesoEl) {
                const up = bloque.ultimo_proceso && typeof bloque.ultimo_proceso === 'object'
                    ? bloque.ultimo_proceso
                    : null;
                if (!up || !up.at) {
                    ultimoProcesoEl.innerHTML = '';
                    ultimoProcesoEl.classList.add('d-none');
                } else {
                    const cuando = formatearFechaSync(up.at) || '—';
                    const procesados = Number(up.procesados) || 0;
                    const fallos = Number(up.fallos) || 0;
                    const enProgreso = up.en_progreso === true;
                    const okProc = up.ok === true && fallos === 0;
                    const cods = Array.isArray(up.codigos) ? up.codigos : [];
                    const codsTxt = cods.length > 0
                        ? escapeHtmlSync(cods.slice(0, 8).join(', ') + (cods.length > 8 ? '…' : ''))
                        : '';
                    const errTxt = String(up.ultimo_error || '').trim();
                    let badgeClase;
                    let badgeTxt;
                    if (enProgreso) {
                        badgeClase = 'text-bg-info';
                        badgeTxt = 'Procesando…';
                    } else if (okProc) {
                        badgeClase = 'text-bg-success';
                        badgeTxt = 'OK';
                    } else if (procesados > 0) {
                        badgeClase = 'text-bg-warning';
                        badgeTxt = 'Parcial';
                    } else {
                        badgeClase = 'text-bg-danger';
                        badgeTxt = 'Con errores';
                    }
                    const spinner = enProgreso
                        ? '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> '
                        : '';
                    let html = `<div class="d-flex flex-wrap gap-1 align-items-center">
                        ${spinner}<span class="fw-semibold">Último proceso:</span>
                        <span class="badge ${badgeClase}">${escapeHtmlSync(badgeTxt)}</span>
                        <span class="text-muted tabular-nums">${escapeHtmlSync(cuando)}</span>
                        <span class="text-muted">· ${procesados} ${enProgreso ? 'enviado(s)' : 'procesado(s)'}${fallos > 0 ? ` · ${fallos} con error` : ''}</span>
                    </div>`;
                    if (codsTxt) {
                        html += `<div class="opc-meta text-muted mt-1">Códigos: ${codsTxt}</div>`;
                    }
                    if (errTxt) {
                        html += `<div class="opc-meta text-danger mt-1" title="${escapeHtmlSync(errTxt)}">${escapeHtmlSync(errTxt)}</div>`;
                    }
                    ultimoProcesoEl.innerHTML = html;
                    ultimoProcesoEl.classList.remove('d-none');
                }
            }

            const partesDetalle = [];
            if (codigos.length > 0) {
                partesDetalle.push(`Códigos: ${codigos.join(', ')}`);
            } else if (pendientes === 0) {
                partesDetalle.push('Sin lotes pendientes en cola.');
            } else {
                partesDetalle.push('Lotes sin códigos parseables.');
            }
            if (ultimoOk) {
                partesDetalle.push(`Último OK: ${ultimoOk}` + (ultimoCount != null ? ` (${ultimoCount} ítem(s))` : ''));
            }
            if (detalle) {
                detalle.textContent = partesDetalle.join(' · ');
            }

            if (errorEl) {
                if (ultimoError && pendientes > 0) {
                    errorEl.textContent = ultimoError;
                    errorEl.classList.remove('d-none');
                } else {
                    errorEl.textContent = '';
                    errorEl.classList.add('d-none');
                }
            }

            if (tbody) {
                if (lotes.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Sin lotes en cola.</td></tr>';
                } else {
                    tbody.innerHTML = lotes.map((lote, idx) => {
                        const cods = Array.isArray(lote.codigos) ? lote.codigos : [];
                        const codTxt = cods.length > 0
                            ? escapeHtmlSync(cods.slice(0, 8).join(', ') + (cods.length > 8 ? '…' : ''))
                            : '—';
                        const errTxt = String(lote.ultimo_error || '').trim();
                        const actualizado = formatearFechaSync(lote.updated_at || lote.created_at) || '—';
                        return `<tr>
                            <td class="tabular-nums text-muted">${idx + 1}</td>
                            <td class="small">${codTxt}</td>
                            <td class="text-end tabular-nums">${Number(lote.items) || 0}</td>
                            <td class="text-end tabular-nums">${Number(lote.intentos) || 0}</td>
                            <td class="small ${errTxt ? 'text-danger' : 'text-muted'}">${errTxt ? escapeHtmlSync(errTxt) : '—'}</td>
                            <td class="text-nowrap small tabular-nums">${escapeHtmlSync(actualizado)}</td>
                        </tr>`;
                    }).join('');
                }
            }
        }

        function aplicarSyncPar(syncPar) {
            if (!puedeBuscar || !syncPar) return;
            const peer = String(syncPar.peer || '').trim();
            pintarPanelSync('cot', syncPar.cotizaciones || {}, peer);
            pintarPanelSync('vin', syncPar.vinculaciones || {}, peer);
            asegurarTickDuracion();

            const paneles = document.getElementById('sync-par-paneles');
            if (paneles) {
                paneles.classList.toggle('opacity-50', syncPar.url_configurada === false);
            }
        }

        async function postJsonSync(url, body) {
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(body),
            });
            const data = await res.json().catch(() => ({}));
            return { res, data };
        }

        async function sincronizarParManual(tipo) {
            if (syncParEnCurso) return;
            const usarLotes = Boolean(urls.syncParInicio && urls.syncParLote);
            if (!usarLotes && !urls.syncPar) return;
            syncParEnCurso = true;
            const btnCot = document.getElementById('btn-sync-cotizaciones');
            const btnVin = document.getElementById('btn-sync-vinculaciones');
            if (btnCot) btnCot.disabled = true;
            if (btnVin) btnVin.disabled = true;

            const esVinc = tipo === 'vinculaciones';
            const prefijo = esVinc ? 'vin' : 'cot';
            const btnActivo = esVinc ? btnVin : btnCot;
            const htmlOriginalBtn = btnActivo ? btnActivo.innerHTML : '';
            const resumenEl = document.getElementById(`sync-${prefijo}-resumen`);
            const htmlOriginalResumen = resumenEl ? resumenEl.innerHTML : '';
            const errorEl = document.getElementById(`sync-${prefijo}-error`);
            const spinner = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>';

            const setBtn = (txt) => {
                if (btnActivo) {
                    btnActivo.innerHTML = spinner + escapeHtmlSync(txt);
                }
            };
            const setResumen = (html) => {
                if (resumenEl) {
                    resumenEl.classList.remove('text-muted');
                    resumenEl.innerHTML = html;
                }
            };
            const mostrarError = (msg) => {
                if (errorEl) {
                    errorEl.textContent = msg;
                    errorEl.classList.remove('d-none');
                }
                setSyncDetalleAbierto(prefijo, true);
            };

            setBtn('Procesando…');
            setResumen(spinner + 'Despertando al par…');

            let lastSyncPar = null;
            try {
                if (!usarLotes) {
                    const { res, data } = await postJsonSync(urls.syncPar, { tipo });
                    if (data.sync_par) aplicarSyncPar(data.sync_par);
                    if (data.corrida) aplicarEstadoCorrida(data.corrida);
                    if (resumenEl && (data.mensaje || data.error)) resumenEl.textContent = data.mensaje || data.error;
                    if (!res.ok || data.ok === false) {
                        mostrarError(data.error || data.mensaje || (`HTTP ${res.status}`));
                    }
                    return;
                }

                // 1) Inicio: despierta al par y planifica la cola + reenvío pendiente.
                const inicio = await postJsonSync(urls.syncParInicio, { tipo });
                if (inicio.data.sync_par) {
                    lastSyncPar = inicio.data.sync_par;
                    aplicarSyncPar(lastSyncPar);
                }
                if (!inicio.res.ok || inicio.data.ok === false) {
                    mostrarError(inicio.data.error || (`HTTP ${inicio.res.status}`));
                    return;
                }

                const batch = Math.max(1, Number(inicio.data.batch_size) || 5);
                const colaTotal = Number(inicio.data.cola_total) || 0;
                const reenvioTotal = Number(inicio.data.reenvio_total) || 0;
                const etiqueta = esVinc ? 'vinculaciones' : 'cotizaciones';

                // Procesa una fase por lotes mostrando qué códigos van.
                const procesarFase = async (fase, total, verbo) => {
                    let offset = 0;
                    while (offset < total) {
                        const hasta = Math.min(offset + batch, total);
                        setBtn(verbo + ' ' + (offset + 1) + '–' + hasta + '/' + total);
                        setResumen(spinner + verbo + ' ' + hasta + '/' + total + ' ' + etiqueta + '…');
                        const { res, data } = await postJsonSync(urls.syncParLote, { tipo, fase, offset, limit: batch });
                        if (data.sync_par) {
                            lastSyncPar = data.sync_par;
                            aplicarSyncPar(lastSyncPar);
                        }
                        if (!res.ok || data.ok === false) {
                            mostrarError(data.error || (`HTTP ${res.status}`));
                            return false;
                        }
                        const lote = data.lote || {};
                        const cods = Array.isArray(lote.codigos) ? lote.codigos : [];
                        setResumen(spinner + verbo + ' ' + hasta + '/' + total +
                            (cods.length ? (' · ' + escapeHtmlSync(cods.slice(0, 6).join(', ')) + (cods.length > 6 ? '…' : '')) : ''));
                        offset = (Number(lote.offset) || offset) + (Number(lote.limit) || batch);
                        if (!lote.hay_mas) break;
                    }
                    return true;
                };

                // 2) Fase cola: procesa la cola pendiente del tipo (ambos tipos).
                if (colaTotal > 0) {
                    const ok = await procesarFase('cola', colaTotal, 'Procesando');
                    if (!ok) return;
                }

                // 3) Fase reenvío: solo vinculaciones locales ya procesadas.
                if (esVinc && reenvioTotal > 0) {
                    const ok = await procesarFase('reenvio', reenvioTotal, 'Enviando');
                    if (!ok) return;
                }

                // Repintado final: deja el resumen con el estado real (Último OK / proceso).
                if (lastSyncPar) {
                    aplicarSyncPar(lastSyncPar);
                }
            } catch (e) {
                if (resumenEl) resumenEl.innerHTML = htmlOriginalResumen;
                mostrarError(e.message || String(e));
            } finally {
                syncParEnCurso = false;
                if (btnCot) btnCot.disabled = false;
                if (btnVin) btnVin.disabled = false;
                if (btnActivo) btnActivo.innerHTML = htmlOriginalBtn;
            }
        }

        function aplicarEstadoCorrida(corrida) {
            if (!corrida) return;

            ocultarPageLoaderOportunidades();

            if (ultimaCorridaId !== corrida.id) {
                ultimaCorridaId = corrida.id;
                intentosCambioDia = 0;
                setPasosPanelAbierto(false);
            }

            estado.classList.remove('d-none');
            placeholder.classList.add('d-none');
            const inicio = corrida.inicio ? new Date(corrida.inicio) : null;
            const fin = corrida.fin ? new Date(corrida.fin) : null;
            inicioMs = inicio && !Number.isNaN(inicio.getTime()) ? inicio.getTime() : inicioMs;
            finMs = fin && !Number.isNaN(fin.getTime()) ? fin.getTime() : null;
            relInicio.textContent = inicio && !Number.isNaN(inicio.getTime()) ? formatearFechaHora(inicio) : '—';
            relFin.textContent = fin && !Number.isNaN(fin.getTime()) ? formatearFechaHora(fin) : '—';
            if (relUsuario) {
                const usuario = String(corrida.usuario || '').trim();
                relUsuario.textContent = usuario !== '' ? usuario : 'sistema';
            }
            setProgreso(Number(corrida.progreso) || 0);
            const duracionTexto = corrida.duracion_texto ||
                (corrida.duracion_segundos != null ? formatearDuracionSegs(corrida.duracion_segundos) : null) ||
                (inicioMs ? formatearDuracionSegs(((finMs || Date.now()) - inicioMs) / 1000) : null);
            if (duracionTexto) {
                relDuracion.textContent = duracionTexto;
            } else {
                actualizarDuracion();
            }
            relDetalle.textContent = mensajeConTiempo(corrida.mensaje, !corrida.estado || corrida.estado === 'running' ? null : duracionTexto);

            // Solo reemplazar listado cuando el backend envía items (poll liviano no los trae).
            if (Array.isArray(corrida.items)) {
                porCodigo = new Map();
                cargarItems(corrida.items);
                sincronizarVisitasLocalesEnMapa();
                sincronizarCotizarIaLocalesEnMapa();
            }
            aplicarEstadoVinculo(corrida.vinculo || null);
            aplicarPipelineActivo(corrida.pipeline || null);
            actualizarBotonProcesarVinculo(corrida.vinculo || null, corrida.vinculo_aviso || null, corrida.vinculo_pendientes);
            if (corrida.sync_par) {
                aplicarSyncPar(corrida.sync_par);
            }
            const vinEst = corrida.vinculo?.estado || null;
            if (vinculoEstadoPrev === 'running' && vinEst === 'completed') {
                maybeRefreshAdjuntos(true);
            }
            vinculoEstadoPrev = vinEst;
            const activo = corrida.estado === 'running';
            const esperandoWorker = corridaEsperandoWorker(corrida);
            const tieneSiguienteDiaDiferente = Boolean(corrida.fecha_siguiente_pendiente) &&
                String(corrida.fecha_siguiente_pendiente).slice(0, 10) !== String(corrida.fecha_busqueda || '').slice(0, 10);
            const cambiandoDia = corrida.estado === 'completed' &&
                tieneSiguienteDiaDiferente &&
                intentosCambioDia < 30;
            const vinculoActivo = corrida.vinculo && corrida.vinculo.estado === 'running';
            if (activo || cambiandoDia) {
                busquedaCompletadaAt = 0;
            } else if (corrida.estado === 'completed' && busquedaCompletadaAt === 0) {
                busquedaCompletadaAt = Date.now();
            }
            const vinRunning = vinculoActivo;
            const cierreBusquedaPanel = !activo && !cambiandoDia && !vinRunning ? (corrida.cierre || null) : null;
            pintarCierrePipeline(document.getElementById('busqueda-siguiente-proceso'), cierreBusquedaPanel);
            // Mostrar el listado si hay filas o si la búsqueda está en curso (antes quedaba oculto
            // cuando listarGuardadasHoy() venía vacío en catch-up de días anteriores).
            if (resultados && (porCodigo.size > 0 || activo)) {
                resultados.classList.remove('d-none');
            }
            renderTabla();
            renderPasosCorrida(corrida.pasos_resumen || [], corrida);
            renderEventosCorrida(corrida.eventos || []);
            actualizarDebugDesdeCorrida(corrida);
            if (corrida.fecha_busqueda && relFecha) {
                relFecha.textContent = cambiandoDia ?
                    `(finalizado ${formatearDia(corrida.fecha_busqueda)}; sigue ${formatearDia(corrida.fecha_siguiente_pendiente)})` :
                    `(buscando ${formatearDia(corrida.fecha_busqueda)})`;
            }

            cancelado = corrida.estado === 'cancelled';
            // La búsqueda en curso no bloquea el listado; solo deshabilita «Buscar» y muestra «Cancelar».
            buscando = activo || cambiandoDia;
            if (btn) {
                btn.disabled = @json($palabras === []) ||
                    ((activo && !esperandoWorker) || cambiandoDia);
            }
            if (btnCancelar) {
                const mostrarCancelar = activo || cambiandoDia;
                btnCancelar.classList.toggle('d-none', !mostrarCancelar);
                btnCancelar.disabled = !mostrarCancelar;
            }
            relBar.classList.toggle('progress-bar-animated', (activo && !esperandoWorker) || cambiandoDia);
            if (relProgresoWrap) {
                relProgresoWrap.classList.toggle('d-none', esperandoWorker || !(activo || cambiandoDia));
            }

            if (esperandoWorker && porCodigo.size === 0 && !itemsCargadosEsperaWorker && urls.estado) {
                itemsCargadosEsperaWorker = true;
                getJson(urlEstado({ items: true }))
                    .then((data) => {
                        if (data?.corrida) {
                            aplicarEstadoCorrida(data.corrida);
                        }
                    })
                    .catch(() => {});
            }
            if (!esperandoWorker) {
                itemsCargadosEsperaWorker = false;
            }

            const fallidos = Number(corrida.pasos_fallidos) || 0;
            const ultimoError = corrida.ultimo_error && typeof corrida.ultimo_error === 'object' ?
                corrida.ultimo_error :
                null;
            if (corrida.reanudada_auto) {
                mostrarAvisoPaso(
                    corrida.mensaje ||
                    'La búsqueda se retomó automáticamente desde el último paso guardado.',
                );
            } else if (esperandoWorker) {
                mostrarAvisoPaso(
                    corrida.mensaje ||
                    'Búsqueda en cola esperando worker (RUN_QUEUE_WORKER=true en Render). ' +
                    'Puede cancelar la búsqueda o seguir cotizando con el listado ya guardado.',
                );
            } else if (corrida.worker_stalled) {
                mostrarAvisoPaso(
                    'La búsqueda no avanza en el servidor (posible worker detenido o Mercado Público colgado). ' +
                    'Se intentará retomar automáticamente; si no avanza, verifique RUN_QUEUE_WORKER=true en Render.',
                );
                if (urls.reanudar) {
                    reanudarBusquedaSilencioso();
                }
            } else if (activo && ultimoError) {
                const tipoErr = String(ultimoError.tipo || '').trim();
                const msgErr = String(ultimoError.mensaje || '').trim();
                const pagErr = ultimoError.pagina != null ? ` pág ${ultimoError.pagina}` : '';
                if (tipoErr === 'base_datos' || /sqlstate|postgres|database|pgsql|mysql/i.test(msgErr)) {
                    mostrarErrorFatal(
                        `Error de base de datos${pagErr}: ${msgErr || 'sin detalle'}. ` +
                        'La búsqueda intenta seguir con la siguiente página/región.',
                    );
                } else if (msgErr) {
                    mostrarAvisoPaso(
                        `Error${pagErr}${tipoErr ? ` (${tipoErr})` : ''}: ${msgErr}. ` +
                        'Se continúa con la siguiente página o región.',
                    );
                } else if (String(corrida.mensaje || '').toLowerCase().includes('fallido')) {
                    mostrarAvisoPaso('Un paso falló; la búsqueda sigue con la siguiente región o reintento.');
                } else {
                    relError.classList.add('d-none');
                }
            } else if (!activo && (fallidos > 0 || ultimoError)) {
                const txt = textoUltimoError(ultimoError);
                const base = fallidos > 0
                    ? `La búsqueda terminó con ${fallidos} paso(s) fallido(s).`
                    : 'La búsqueda terminó con error.';
                mostrarErrorFatal(txt ? `${base} Último error: ${txt}` : base);
            } else if (activo) {
                relError.classList.add('d-none');
            } else {
                relError.classList.add('d-none');
            }

            const esperandoSiguienteEtapa = busquedaCompletadaAt > 0
                && (Date.now() - busquedaCompletadaAt) < 60000
                && !vinculoActivo
                && !adjuntosCorridaActiva;
            const pollActivo = activo || cambiandoDia || vinculoActivo || adjuntosCorridaActiva || esperandoSiguienteEtapa;
            if (pollActivo) {
                setRenderKeepAliveProceso(!esperandoWorker);
                detenerPolling();
                if (cambiandoDia) {
                    intentosCambioDia++;
                    relDetalle.textContent = `Día ${formatearDia(corrida.fecha_busqueda)} terminado. Iniciando búsqueda del ${formatearDia(corrida.fecha_siguiente_pendiente)}…`;
                }
                const pollMs = esperandoWorker ? 30000 : 2000;
                pollTimer = setTimeout(consultarEstado, pollMs);
            } else {
                setRenderKeepAliveProceso(false);
                detenerPolling();
            }
            asegurarTickDuracion();
        }

        let ultimaVinculoId = null;

        function aplicarEstadoVinculo(vinculo) {
            const card = document.getElementById('vinculo-estado');
            const vinInicio = document.getElementById('vin-inicio');
            const vinFin = document.getElementById('vin-fin');
            const vinDuracion = document.getElementById('vin-duracion');
            const vinUltima = document.getElementById('vin-ultima');
            const vinUltimaHace = document.getElementById('vin-ultima-hace');
            const vinBar = document.getElementById('vin-progreso-bar');
            const vinWrap = document.getElementById('vin-progreso-wrap');
            const vinDetalle = document.getElementById('vin-detalle');
            const vinTxt = document.getElementById('vin-progreso-txt');
            if (!card) {
                return;
            }
            if (!vinculo) {
                ultimaVinculoId = null;
                vinInicioMs = null;
                vinFinMs = null;
                document.querySelectorAll('.vin-meta-extra').forEach((el) => el.classList.add('d-none'));
                if (vinWrap) vinWrap.classList.add('d-none');
                pintarUltimoError(document.getElementById('vin-error'), null);
                pintarCierrePipeline(document.getElementById('vin-siguiente-proceso'), null);
                card?.classList.remove('border', 'border-primary', 'border-2');
                if (vinDetalle) {
                    vinDetalle.textContent = 'Pulse Procesar vinculaciones para vincular cotizaciones al maestro.';
                    vinDetalle.classList.add('text-muted');
                    vinDetalle.classList.remove('text-warning', 'text-danger');
                }
                renderVinculoRegiones(null);
                asegurarTickDuracion();
                return;
            }

            if (ultimaVinculoId !== vinculo.id) {
                ultimaVinculoId = vinculo.id;
                setVinRegionesPanelAbierto(false);
            }

            document.querySelectorAll('.vin-meta-extra').forEach((el) => el.classList.remove('d-none'));
            const inicio = vinculo.inicio ? new Date(vinculo.inicio) : null;
            const fin = vinculo.fin ? new Date(vinculo.fin) : null;
            vinInicioMs = inicio && !Number.isNaN(inicio.getTime()) ? inicio.getTime() : null;
            vinFinMs = fin && !Number.isNaN(fin.getTime()) ? fin.getTime() : null;
            if (vinInicio) {
                vinInicio.textContent = vinInicioMs ? formatearFechaHora(inicio) : '—';
            }
            if (vinFin) {
                vinFin.textContent = vinFinMs ? formatearFechaHora(fin) : '—';
            }
            const duracionTexto = vinculo.duracion_texto ||
                (vinculo.duracion_segundos != null ? formatearDuracionSegs(vinculo.duracion_segundos) : null);
            if (vinDuracion) {
                vinDuracion.textContent = duracionTexto || '—';
            }
            const ultima = vinculo.ultima_actividad ? new Date(vinculo.ultima_actividad) : null;
            if (vinUltima) {
                vinUltima.textContent = ultima && !Number.isNaN(ultima.getTime())
                    ? ultima.toLocaleTimeString('es-CL', { hour12: false })
                    : '—';
            }
            if (vinUltimaHace) {
                const hace = Number(vinculo.ultima_actividad_hace_segundos);
                if (Number.isFinite(hace) && vinculo.estado === 'running') {
                    if (hace < 60) {
                        vinUltimaHace.textContent = `(hace ${hace}s)`;
                        vinUltimaHace.className = hace > 120
                            ? 'text-danger ms-1'
                            : (hace > 45 ? 'text-warning ms-1' : 'text-muted ms-1');
                    } else {
                        const mins = Math.floor(hace / 60);
                        const segs = hace % 60;
                        vinUltimaHace.textContent = `(hace ${mins}m ${String(segs).padStart(2, '0')}s)`;
                        vinUltimaHace.className = hace > 120 ? 'text-danger ms-1' : 'text-warning ms-1';
                    }
                } else {
                    vinUltimaHace.textContent = '';
                }
            }
            const progreso = Number(vinculo.progreso) || 0;
            const total = Number(vinculo.total_pasos) || 0;
            const hechos = Number(vinculo.pasos_procesados) || 0;
            if (vinTxt) {
                vinTxt.textContent = `${hechos}/${total}`;
            }
            if (vinBar) {
                vinBar.style.width = `${progreso}%`;
                vinBar.textContent = `${progreso}%`;
                vinBar.classList.toggle('progress-bar-animated', vinculo.estado === 'running');
            }
            // Barra solo mientras la vinculación está en curso.
            if (vinWrap) {
                vinWrap.classList.toggle('d-none', vinculo.estado !== 'running');
            }
            if (vinDetalle) {
                vinDetalle.textContent = String(vinculo.mensaje || 'Vinculación con maestro…');
                if (vinculo.reanudada_auto) {
                    vinDetalle.classList.remove('text-muted');
                    vinDetalle.classList.add('text-warning');
                } else if (vinculo.worker_stalled) {
                    vinDetalle.textContent = String(vinculo.mensaje || '') ||
                        'Vinculación sin avance; se intentará retomar automáticamente…';
                    vinDetalle.classList.remove('text-muted');
                    vinDetalle.classList.add('text-danger');
                } else {
                    vinDetalle.classList.add('text-muted');
                    vinDetalle.classList.remove('text-warning', 'text-danger');
                }
            }
            pintarUltimoError(document.getElementById('vin-error'), vinculo.ultimo_error);
            pintarCierrePipeline(document.getElementById('vin-siguiente-proceso'), vinculo.cierre || null);
            if (vinculo.estado === 'running') {
                card?.classList.add('border', 'border-primary', 'border-2');
            } else {
                card?.classList.remove('border', 'border-primary', 'border-2');
            }
            renderVinculoRegiones(vinculo);
            asegurarTickDuracion();
        }

        function actualizarBotonProcesarVinculo(vinculo, aviso, pendientesRaw) {
            const vinculoActivo = vinculo && vinculo.estado === 'running';
            const pendientes = Number(pendientesRaw);
            const nPendientes = Number.isFinite(pendientes) ?
                pendientes :
                (aviso && Number(aviso.pendientes) > 0 ? Number(aviso.pendientes) : 0);

            if (btnIniciarVinculo) {
                btnIniciarVinculo.classList.toggle('d-none', !!vinculoActivo);
                btnIniciarVinculo.disabled = !!vinculoActivo || iniciandoVinculo || cancelandoVinculo;
            }
            if (btnCancelarVinculo) {
                btnCancelarVinculo.classList.toggle('d-none', !vinculoActivo);
                btnCancelarVinculo.disabled = !vinculoActivo || cancelandoVinculo;
            }
            if (btnIniciarVinculoBadge) {
                if (!vinculoActivo && nPendientes > 0) {
                    btnIniciarVinculoBadge.textContent = String(nPendientes);
                    btnIniciarVinculoBadge.classList.remove('d-none');
                } else {
                    btnIniciarVinculoBadge.classList.add('d-none');
                }
            }

            const mostrarAviso = !vinculoActivo && aviso && aviso.puede_iniciar;
            if (vinculoAviso) {
                vinculoAviso.classList.toggle('d-none', !mostrarAviso);
            }
            if (vinculoAvisoTexto && aviso) {
                vinculoAvisoTexto.textContent = String(aviso.mensaje || '');
            }
        }

        let iniciandoVinculo = false;
        let cancelandoVinculo = false;
        async function iniciarVinculoManual() {
            if (!urls.iniciarVinculo || iniciandoVinculo || cancelandoVinculo) return;
            iniciandoVinculo = true;
            if (btnIniciarVinculo) btnIniciarVinculo.disabled = true;
            setVinRegionesPanelAbierto(false);
            try {
                const data = await postJson(urls.iniciarVinculo, {});
                if (data && data.corrida) {
                    aplicarEstadoCorrida(data.corrida);
                }
            } catch (e) {
                if (vinculoAviso) vinculoAviso.classList.remove('d-none');
                if (vinculoAvisoTexto) {
                    vinculoAvisoTexto.textContent = e.message || String(e);
                }
                if (btnIniciarVinculo) {
                    btnIniciarVinculo.classList.remove('d-none');
                    btnIniciarVinculo.disabled = false;
                }
            } finally {
                iniciandoVinculo = false;
            }
        }

        async function cancelarVinculoManual() {
            if (!urls.cancelarVinculo || cancelandoVinculo) return;
            cancelandoVinculo = true;
            if (btnCancelarVinculo) btnCancelarVinculo.disabled = true;
            try {
                const data = await postJson(urls.cancelarVinculo, {});
                if (data && data.corrida) {
                    aplicarEstadoCorrida(data.corrida);
                } else {
                    consultarEstado();
                }
            } catch (e) {
                const vinDetalle = document.getElementById('vin-detalle');
                if (vinDetalle) {
                    vinDetalle.textContent = e.message || String(e);
                    vinDetalle.classList.remove('text-muted');
                    vinDetalle.classList.add('text-danger');
                }
                if (btnCancelarVinculo) btnCancelarVinculo.disabled = false;
            } finally {
                cancelandoVinculo = false;
            }
        }

        let iniciandoAdjuntos = false;
        let cancelandoAdjuntos = false;
        async function iniciarAdjuntosManual() {
            if (!urls.iniciarAdjuntos || iniciandoAdjuntos || cancelandoAdjuntos) return;
            iniciandoAdjuntos = true;
            if (btnIniciarAdjuntos) btnIniciarAdjuntos.disabled = true;
            try {
                const data = await postJson(urls.iniciarAdjuntos, {});
                if (data && data.corrida) {
                    await maybeRefreshAdjuntos(true);
                } else {
                    await cargarConteosAdjuntos();
                }
            } catch (e) {
                pintarPanelAdjuntos({
                    ok: false,
                    error: e.message || String(e),
                    resumen: {},
                    fallos: [],
                });
                if (btnIniciarAdjuntos) {
                    btnIniciarAdjuntos.classList.remove('d-none');
                    btnIniciarAdjuntos.disabled = false;
                }
            } finally {
                iniciandoAdjuntos = false;
            }
        }

        async function cancelarAdjuntosManual() {
            if (!urls.cancelarAdjuntos || cancelandoAdjuntos) return;
            cancelandoAdjuntos = true;
            if (btnCancelarAdjuntos) btnCancelarAdjuntos.disabled = true;
            try {
                await postJson(urls.cancelarAdjuntos, {});
                await maybeRefreshAdjuntos(true);
            } catch (e) {
                pintarPanelAdjuntos({
                    ok: false,
                    error: e.message || String(e),
                    resumen: {},
                    fallos: [],
                });
                if (btnCancelarAdjuntos) btnCancelarAdjuntos.disabled = false;
            } finally {
                cancelandoAdjuntos = false;
            }
        }

        let pollEstadoCount = 0;
        let ultimaEncontradasPoll = -1;
        let itemsCargadosEsperaWorker = false;
        let busquedaCompletadaAt = 0;

        function corridaEsperandoWorker(corrida) {
            if (!corrida || corrida.estado !== 'running') {
                return false;
            }
            if (corrida.esperando_worker === true) {
                return true;
            }
            const mensaje = String(corrida.mensaje || '').toLowerCase();
            return mensaje.includes('esperando worker')
                || (mensaje.includes('job en cola sin tomar'));
        }

        function urlEstado(opts) {
            const params = new URLSearchParams();
            if (opts?.items) params.set('items', '1');
            if (opts?.syncPar) params.set('sync_par', '1');
            const q = params.toString();
            return q ? `${urls.estado}?${q}` : urls.estado;
        }

        async function consultarEstado(opts = {}) {
            if (!urls.estado) return;
            try {
                pollEstadoCount += 1;
                const forzarItems = Boolean(opts.items);
                // Items: forzado, 1.er poll, o cada 5 ticks (~10s en búsqueda).
                const pedirItems = forzarItems ||
                    pollEstadoCount === 1 ||
                    pollEstadoCount % 5 === 0;
                const data = await getJson(urlEstado({
                    items: pedirItems,
                    syncPar: Boolean(opts.syncPar),
                }));
                const encontradas = Number(data?.corrida?.oportunidades_encontradas ?? -1);
                if (!pedirItems && encontradas >= 0 && encontradas !== ultimaEncontradasPoll && urls.estado) {
                    ultimaEncontradasPoll = encontradas;
                    const conItems = await getJson(urlEstado({ items: true }));
                    aplicarEstadoCorrida(conItems.corrida);
                    if (conItems.sync_par) aplicarSyncPar(conItems.sync_par);
                    return;
                }
                if (encontradas >= 0) {
                    ultimaEncontradasPoll = encontradas;
                }
                aplicarEstadoCorrida(data.corrida);
                if (data.sync_par) {
                    aplicarSyncPar(data.sync_par);
                }
            } catch (e) {
                relDetalle.textContent = 'Conexión interrumpida; reintentando estado de la búsqueda…';
                detenerPolling();
                pollTimer = setTimeout(consultarEstado, 5000);
            }
        }

        async function buscar() {
            if (buscando || !btn || btn.disabled) return;
            cancelado = false;
            setModoBusqueda(true);
            inicioMs = Date.now();
            finMs = null;
            asegurarTickDuracion();

            estado.classList.remove('d-none');
            placeholder.classList.add('d-none');
            resultados.classList.remove('d-none');
            relError.classList.add('d-none');
            limpiarDebugConsulta();
            setPasosPanelAbierto(false);
            relFin.textContent = '—';
            relInicio.textContent = '…';
            setProgreso(0);
            relBar.classList.add('progress-bar-animated');
            if (relProgresoWrap) relProgresoWrap.classList.remove('d-none');
            relDetalle.textContent = 'Iniciando consulta a Mercado Público…';
            pintarCierrePipeline(document.getElementById('busqueda-siguiente-proceso'), null);
            busquedaCompletadaAt = 0;
            renderTabla();

            try {
                const payload = {};
                const chkVentana = document.getElementById('chk-ventana-completa');
                const inpDesde = document.getElementById('inp-cambio-desde');
                if (chkVentana?.checked) {
                    payload.ventana_completa = true;
                }
                const desdeRaw = String(inpDesde?.value || '').trim();
                if (desdeRaw !== '' && !payload.ventana_completa) {
                    // datetime-local → ISO local sin Z (backend parsea en APP_TIMEZONE).
                    payload.cambio_desde = desdeRaw.length === 16 ? `${desdeRaw}:00` : desdeRaw;
                }
                const data = await postJson(urls.iniciar, payload);
                aplicarEstadoCorrida(data.corrida);
            } catch (e) {
                relBar.classList.remove('progress-bar-animated');
                if (relProgresoWrap) relProgresoWrap.classList.add('d-none');
                mostrarError(e.message || String(e));
                relDetalle.textContent = 'No se pudo encolar la búsqueda.';
                renderTabla();
                setModoBusqueda(false);
            }
        }

        // Al abrir: UI liviana; listado/items se piden por AJAX (no bloquean el HTML).
        restaurarFiltros();
        if (puedeAdjuntos) {
            restaurarAdjuntosLocales();
        }
        if (Array.isArray(guardadasIniciales) && guardadasIniciales.length > 0) {
            cargarItems(guardadasIniciales);
            sincronizarVisitasLocalesEnMapa();
            sincronizarCotizarIaLocalesEnMapa();
            if (fechaBusquedaInicial && relFecha) {
                relFecha.textContent = `(${fechaBusquedaInicial})`;
            }
            if (estado && relDetalle) {
                estado.classList.remove('d-none');
                relDetalle.textContent = puedeBuscar ?
                    `${porCodigo.size} oportunidad${porCodigo.size === 1 ? '' : 'es'} vigentes. Pulse Buscar para consultar de nuevo.` :
                    `${porCodigo.size} oportunidad${porCodigo.size === 1 ? '' : 'es'} sincronizadas vigentes.`;
                setProgreso(100);
                if (relProgresoWrap) relProgresoWrap.classList.add('d-none');
            }
            if (resultados) resultados.classList.remove('d-none');
            renderTabla();
        }

        if (corridaInicial) {
            aplicarEstadoCorrida(corridaInicial);
            asegurarTickDuracion();
        } else if (puedeBuscar) {
            actualizarBotonProcesarVinculo(null, null, vinculoPendientesInicial);
        }

        // Carga diferida del listado; sync al par en segundo plano (no bloquea el listado).
        if (urls.estado) {
            if (estado && relDetalle && porCodigo.size === 0) {
                estado.classList.remove('d-none');
                relDetalle.textContent = 'Cargando oportunidades…';
            }
            (async () => {
                try {
                    await consultarEstado({ items: true, syncPar: false });
                    if (puedeBuscar) {
                        const data = await getJson(urlEstado({ syncPar: true }));
                        if (data.sync_par) {
                            aplicarSyncPar(data.sync_par);
                        }
                    }
                } catch (_e) {
                    // consultarEstado ya reintenta polling
                }
            })();
        }

        if (puedeBuscar) {
            if (syncParInicial) aplicarSyncPar(syncParInicial);
            btn?.addEventListener('click', buscar);
            btnCancelar?.addEventListener('click', cancelarBusqueda);
            btnIniciarVinculo?.addEventListener('click', iniciarVinculoManual);
            btnCancelarVinculo?.addEventListener('click', cancelarVinculoManual);
            btnIniciarAdjuntos?.addEventListener('click', iniciarAdjuntosManual);
            btnCancelarAdjuntos?.addEventListener('click', cancelarAdjuntosManual);
            document.getElementById('btn-sync-cotizaciones')?.addEventListener('click', () => sincronizarParManual('cotizaciones'));
            document.getElementById('btn-sync-vinculaciones')?.addEventListener('click', () => sincronizarParManual('vinculaciones'));
            document.getElementById('sync-cot-detalle-toggle')?.addEventListener('click', () => {
                const panel = document.getElementById('sync-cot-detalle-panel');
                setSyncDetalleAbierto('cot', !!panel?.classList.contains('d-none'));
            });
            document.getElementById('sync-vin-detalle-toggle')?.addEventListener('click', () => {
                const panel = document.getElementById('sync-vin-detalle-panel');
                setSyncDetalleAbierto('vin', !!panel?.classList.contains('d-none'));
            });
            document.getElementById('sync-adj-detalle-toggle')?.addEventListener('click', () => {
                const panel = document.getElementById('sync-adj-detalle-panel');
                setSyncDetalleAbierto('adj', !!panel?.classList.contains('d-none'));
            });
            document.getElementById('sync-adj-mas-toggle')?.addEventListener('click', () => {
                const panel = document.getElementById('sync-adj-mas-panel');
                setAdjuntosMasAbierto(!!panel?.classList.contains('d-none'));
            });
            setSyncDetalleAbierto('cot', false);
            setSyncDetalleAbierto('vin', false);
            setSyncDetalleAbierto('adj', false);
            setAdjuntosMasAbierto(false);
        }
        if (puedeAdjuntos) {
            restaurarAdjuntosLocales();
            cargarConteosAdjuntos();
        }
    })();
</script>
@endpush
