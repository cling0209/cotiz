@extends('layouts.admin')

@section('title', 'Listado cotizaciones')

@section('content')
@php
$listadoRetorno = \App\Support\CotizacionListadoRetorno::paraListado(
$filtros,
(int) $cotizaciones->currentPage(),
);
@endphp
<div class="container-fluid py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <h1 class="h3 mb-0">Listado cotizaciones</h1>
        <div class="d-flex gap-2">
            @if($cotizacionPendienteSinNumero ?? null)
            <a href="{{ route('admin.cotizaciones.edit', $cotizacionPendienteSinNumero->nronota) }}" class="btn btn-warning btn-sm">
                <i class="bi bi-exclamation-circle"></i> Completar #{{ $cotizacionPendienteSinNumero->nronota }}
            </a>
            @else
            <form action="{{ route('admin.cotizaciones.create') }}" method="post">@csrf
                <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-plus-lg"></i> Nueva</button>
            </form>
            <form action="{{ route('admin.cotizaciones.create') }}" method="post">@csrf
                <input type="hidden" name="es_interna" value="1">
                <button type="submit" class="btn btn-outline-primary btn-sm"><i class="bi bi-plus-lg"></i> Nueva interna</button>
            </form>
            @endif
            <a href="{{ route('admin.cotizaciones.retomar') }}" class="btn btn-outline-secondary btn-sm">Retomar &uacute;ltima</a>
            <a href="{{ route('admin.cotizaciones.carga-archivo.index') }}" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-upload"></i> Cargar cotización
            </a>
        </div>
    </div>

    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <form method="get" action="{{ route('admin.cotizaciones.index') }}" class="row g-3 align-items-end">
                <input type="hidden" name="orden_campo" value="{{ $filtros['orden_campo'] }}">
                <input type="hidden" name="orden_dir" value="{{ $filtros['orden_dir'] }}">
                <div class="col-md-2">
                    <label class="form-label">Desde</label>
                    <input type="date" name="fechadesde" class="form-control form-control-sm" value="{{ $filtros['fechadesde'] }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Hasta</label>
                    <input type="date" name="fechahasta" class="form-control form-control-sm" value="{{ $filtros['fechahasta'] }}">
                </div>
                <div class="col-md-auto">
                    <button type="submit" class="btn btn-secondary btn-sm">Buscar por fecha</button>
                </div>
                <div class="col-md-2">
                    <label class="form-label">N&ordm; nota</label>
                    <input type="number" name="nronota" class="form-control form-control-sm" value="{{ $filtros['nronota'] ?: '' }}" min="0">
                </div>
                <div class="col-md-auto">
                    <button type="submit" class="btn btn-secondary btn-sm">Buscar nota</button>
                </div>
                <div class="col-md-3">
                    <label class="form-label">N&ordm; cotizaci&oacute;n (encargado)</label>
                    <input type="text" name="cotizacion" class="form-control form-control-sm" value="{{ $filtros['cotizacion'] }}">
                </div>
                <div class="col-md-auto">
                    <button type="submit" class="btn btn-secondary btn-sm">Buscar cotiz.</button>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="filtro-ocompra">N&ordm; OC</label>
                    <input type="text" name="ocompra" id="filtro-ocompra" class="form-control form-control-sm" value="{{ $filtros['ocompra'] ?? '' }}" placeholder="Orden de compra">
                </div>
                <div class="col-md-auto">
                    <button type="submit" class="btn btn-secondary btn-sm">Buscar OC</button>
                </div>
                <div class="col-md-auto">
                    <div class="form-check mb-0">
                        <input
                            type="checkbox"
                            class="form-check-input"
                            name="solo_asignadas"
                            id="filtro-solo-asignadas"
                            value="1"
                            @checked(!empty($filtros['solo_asignadas']))
                            onchange="this.form.submit()">
                        <label class="form-check-label" for="filtro-solo-asignadas">Solo asignadas</label>
                    </div>
                </div>
                @if($puedeVerMetricasCotizarIa ?? false)
                <div class="col-md-auto">
                    <div class="form-check mb-0">
                        <input
                            type="checkbox"
                            class="form-check-input"
                            name="solo_ia_aplicada"
                            id="filtro-solo-ia-aplicada"
                            value="1"
                            @checked(!empty($filtros['solo_ia_aplicada']))
                            onchange="this.form.submit()">
                        <label class="form-check-label" for="filtro-solo-ia-aplicada">Solo con IA aplicada</label>
                    </div>
                </div>
                @endif
                @if($puedeVerEstadoMp ?? false)
                <div class="col-md-2">
                    <label class="form-label" for="filtro-estado-mp">Estado MP</label>
                    <select name="estado_mp" id="filtro-estado-mp" class="form-select form-select-sm">
                        <option value="">Todos</option>
                        @foreach(($estadosMpFiltro ?? []) as $valor => $label)
                        <option value="{{ $valor }}" @selected(($filtros['estado_mp'] ?? '' )===$valor)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-auto">
                    <button type="submit" class="btn btn-secondary btn-sm">Filtrar estado MP</button>
                </div>
                @endif
            </form>
        </div>
    </div>

    @if(($segundoLlamadoParaPostular ?? collect())->isNotEmpty())
    <div class="alert alert-warning border-warning shadow-sm mb-3 alerta-segundo-llamado" role="alert">
        <div class="d-flex align-items-start gap-2">
            <i class="bi bi-exclamation-triangle-fill fs-5 flex-shrink-0 mt-0"></i>
            <div>
                <strong>Atención:</strong>
                @if($segundoLlamadoParaPostular->count() === 1)
                hay 1 cotización lista para postular a segundo llamado.
                @else
                hay {{ $segundoLlamadoParaPostular->count() }} cotizaciones listas para postular a segundo llamado.
                @endif
                <div class="small mt-1 mb-0">
                    Notas:
                    @foreach($segundoLlamadoParaPostular as $item)
                    @php
                    $cierreSegundo = $item->fecha_cierre_segundo_llamado
                    ? \Illuminate\Support\Carbon::parse($item->fecha_cierre_segundo_llamado)->format('d/m/Y H:i')
                    : null;
                    @endphp
                    <div>
                        <a href="{{ route('admin.cotizaciones.edit', array_merge(['nronota' => $item->nronota], $listadoRetorno)) }}" class="fw-semibold text-decoration-underline">
                            #{{ $item->nronota }}
                            @if($item->encargado)
                            ({{ $item->encargado }})
                            @endif
                        </a>
                        @if($cierreSegundo)
                        <span class="text-dark"> — cierre 2° llamado: {{ $cierreSegundo }}</span>
                        @endif
                    </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
    @endif

    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover table-sm align-middle mb-0">
                <thead class="table-dark">
                    <tr>
                        @php
                        $sortLink = fn ($campo, $dir) => route('admin.cotizaciones.index', array_merge($filtros, ['orden_campo' => $campo, 'orden_dir' => $dir, 'page' => 1]));
                        $nronotasSegundoLlamado = $nronotasSegundoLlamado ?? [];
                        $segundoLlamadoPorNota = ($segundoLlamadoParaPostular ?? collect())->keyBy('nronota');
                        @endphp
                        <th>
                            Nota
                            <a href="{{ $sortLink('nronota', 'ASC') }}" class="text-white-50 small">&#9650;</a>
                            <a href="{{ $sortLink('nronota', 'DESC') }}" class="text-white-50 small">&#9660;</a>
                        </th>
                        <th>Nota origen</th>
                        <th>
                            Fecha
                            <a href="{{ $sortLink('fecha', 'ASC') }}" class="text-white-50 small">&#9650;</a>
                            <a href="{{ $sortLink('fecha', 'DESC') }}" class="text-white-50 small">&#9660;</a>
                        </th>
                        <th>Empresa</th>
                        <th class="text-end">
                            Total
                            <a href="{{ $sortLink('total', 'ASC') }}" class="text-white-50 small">&#9650;</a>
                            <a href="{{ $sortLink('total', 'DESC') }}" class="text-white-50 small">&#9660;</a>
                        </th>
                        <th>Cotizaci&oacute;n</th>
                        @if($puedeVerMetricasCotizarIa ?? false)
                        <th>IA</th>
                        @endif
                        <th>Usuario</th>
                        <th>Obs. ejecutivo</th>
                        <th>Estado</th>
                        <th>OC / env&iacute;o</th>
                        @if($puedeVerEstadoMp ?? false)
                        <th>Estado MP</th>
                        <th>Ganador / OC</th>
                        @endif
                        <th class="text-end" style="min-width:18rem">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @php
                    $colspanListado = 11
                        + (($puedeVerEstadoMp ?? false) ? 2 : 0)
                        + (($puedeVerMetricasCotizarIa ?? false) ? 1 : 0);
                    @endphp
                    @forelse($cotizaciones as $nota)
                    @php
                    $estaAceptada = strtolower(trim((string) $nota->estado)) === 'aceptada';
                    $sinUsuario = trim((string) $nota->usuario) === '';
                    $esSegundoLlamado = in_array((int) $nota->nronota, $nronotasSegundoLlamado, true);
                    $esInterna = $nota->esCotizacionInterna();
                    $estadoMp = $esInterna
                    ? 'no_aplica'
                    : ($nota->mpSeguimiento?->resultado_propio ?: 'sin_consultar');
                    $esGanadorPropio = $estadoMp === 'cerrada' && ! empty($nota->mpSeguimiento?->es_ganador_propio);
                    $esGanadorGrupo = $nota->mpSeguimiento?->esGanadorGrupo() ?? false;
                    $esGanadorPropioMp = $nota->mpSeguimiento?->esGanadorPropio() ?? false;
                    $estadoOcMp = $nota->mpSeguimiento?->estadoOrdenCompraMp();
                    $textoOcMp = $nota->mpSeguimiento?->textoOrdenCompraMp() ?? '—';
                    @endphp
                    <tr @class([ 'table-warning fila-segundo-llamado'=> $esSegundoLlamado,
                        'fila-ganador-propio' => $esGanadorPropio,
                        ])>
                        <td>
                            {{ $nota->nronota }}
                            @if($esSegundoLlamado)
                            <span class="badge text-bg-warning ms-1">2° llamado</span>
                            @endif
                        </td>
                        <td>
                            @if($nota->fueRecibidaPorApi())
                            {{ $nota->notaorigen }}
                            @else
                            &mdash;
                            @endif
                        </td>
                        <td>{{ $nota->fecha?->format('d/m/Y') }}</td>
                        <td>{{ $nota->empresa }}</td>
                        <td class="text-end">${{ number_format($nota->total_calculado ?? 0, 0, ',', '.') }}</td>
                        <td>
                            <strong>{{ $nota->encargado }}</strong>
                            @if($nota->esCopiaDeCotizacion())
                            <span class="badge text-bg-secondary ms-1" title="Copia {{ $nota->correlativo }} del mismo c&oacute;digo de Mercado P&uacute;blico">
                                Copia {{ $nota->correlativo }}
                            </span>
                            @endif
                            @if($esSegundoLlamado)
                            @php
                            $cierreFila = optional($segundoLlamadoPorNota->get($nota->nronota))->fecha_cierre_segundo_llamado;
                            $cierreFilaFmt = $cierreFila
                            ? \Illuminate\Support\Carbon::parse($cierreFila)->format('d/m/Y H:i')
                            : null;
                            @endphp
                            @if($cierreFilaFmt)
                            <div class="small text-muted">Cierre 2°: {{ $cierreFilaFmt }}</div>
                            @endif
                            @endif
                        </td>
                        @if($puedeVerMetricasCotizarIa ?? false)
                        <td class="small text-muted text-nowrap">
                            @php $iaAplic = (int) ($nota->cotizar_ia_aplicaciones_nota ?? 0); @endphp
                            @if($iaAplic > 0)
                            <span class="badge text-bg-info" title="Veces que se aplicaron líneas con Cotizar con IA en esta nota">Aplic. {{ $iaAplic }}</span>
                            @else
                            <span class="text-muted">—</span>
                            @endif
                        </td>
                        @endif
                        <td>
                            {{ $nota->usuarioRel?->fullName() ?: $nota->usuario }}
                            @if(trim((string) ($nota->asignado_por ?? '')) !== '')
                            @php
                            $asignadoPorNombre = $nota->asignadoPorRel?->fullName() ?: $nota->asignado_por;
                            $asignadoAtFmt = $nota->asignado_at
                            ? $nota->asignado_at->timezone(config('app.timezone'))->format('d/m/Y H:i')
                            : null;
                            @endphp
                            <div class="small text-muted">
                                Asignada por {{ $asignadoPorNombre }}@if($asignadoAtFmt) · {{ $asignadoAtFmt }}@endif
                            </div>
                            @endif
                        </td>
                        <td>
                            @php
                            $obsEjecutivo = trim((string) ($nota->observacion_ejecutivo ?? ''));
                            $obsEjecutivoTitle = $obsEjecutivo !== ''
                            ? \Illuminate\Support\Str::of($obsEjecutivo)->replace(["\r\n", "\n", "\r"], ' ')->trim()->toString()
                            : '';
                            @endphp
                            @if($obsEjecutivo === '')
                            —
                            @else
                            <span class="d-inline-block text-truncate align-middle" style="max-width: 9rem;" title="{{ $obsEjecutivoTitle }}">
                                {{ \Illuminate\Support\Str::limit($obsEjecutivo, 40) }}
                            </span>
                            @endif
                        </td>
                        <td>{{ $nota->estado ?: '—' }}</td>
                        <td class="small text-nowrap">
                            @include('admin.cotizaciones.partials.celda-oc-envio', ['nota' => $nota])
                        </td>
                        @if($puedeVerEstadoMp ?? false)
                        <td>@include('admin.compra-agil.partials.resultado-badge', ['resultado' => $estadoMp])</td>
                        <td>
                            @if($esGanadorGrupo)
                            <span class="badge {{ $esGanadorPropioMp ? 'text-bg-success' : 'text-bg-secondary' }}{{ $esGanadorPropio ? ' badge-ganador-propio-destello' : '' }}">
                                Ganador {{ $nota->mpSeguimiento->etiquetaGanadorGrupo() }}
                            </span>
                            @if($estadoOcMp !== null)
                            <div class="small mt-1">
                                OC:
                                <span class="{{ $estadoOcMp->claseCss() }}">{{ $textoOcMp }}</span>
                            </div>
                            @endif
                            @else
                            <span class="text-muted">&mdash;</span>
                            @endif
                        </td>
                        @endif
                        <td class="text-end">
                            <div class="d-flex flex-wrap gap-1 justify-content-end">
                                <a href="{{ route('admin.cotizaciones.edit', array_merge(['nronota' => $nota->nronota], $listadoRetorno)) }}" class="btn btn-outline-primary btn-sm">Ver</a>

                                @if(trim((string) $nota->encargado) !== '')
                                <form method="post" action="{{ route('admin.cotizaciones.duplicar', $nota->nronota) }}" class="d-inline js-duplicar-cotizacion">
                                    @csrf
                                    <input type="hidden" name="copiar_detalle" value="1">
                                    @include('admin.cotizaciones._filtros_ocultos', ['filtros' => $filtros, 'page' => $cotizaciones->currentPage()])
                                    <button type="submit" class="btn btn-outline-secondary btn-sm">Duplicar</button>
                                </form>
                                @endif

                                @if((int) $nota->enviadoapi === 0 && ! $nota->fueRecibidaPorApi())
                                @php
                                $parEnvio = $parEnvioPorNota[$nota->nronota] ?? null;
                                @endphp
                                @if(($parEnvio['existe'] ?? false) === true)
                                <span class="small text-danger" title="{{ $parEnvio['mensaje'] ?? '' }}">
                                    Ya existe en el otro sitio
                                </span>
                                @else
                                <form method="post" action="{{ route('admin.cotizaciones.enviar', $nota->nronota) }}" class="d-inline"
                                    data-confirm="¿Enviar la cotización #{{ $nota->nronota }}{{ trim((string) $nota->encargado) !== '' ? ' («'.trim((string) $nota->encargado).'»)' : '' }} al otro sitio (Romulo ↔ Reicol)? En el otro sitio queda registrada a nombre de {{ trim((string) $nota->usuario) !== '' ? $nota->usuario : 'su ejecutivo' }}. Solo se puede enviar una vez.">
                                    @csrf
                                    @include('admin.cotizaciones._filtros_ocultos', ['filtros' => $filtros, 'page' => $cotizaciones->currentPage()])
                                    <button type="submit" class="btn btn-outline-secondary btn-sm">Enviar</button>
                                </form>
                                @endif
                                @endif

                                @if($puedeGestionar)
                                @if($sinUsuario)
                                <a href="{{ route('admin.cotizaciones.asignar', $nota->nronota) }}" class="btn btn-outline-secondary btn-sm">Asignar</a>
                                @endif

                                @if(!$estaAceptada)
                                <button type="button"
                                    class="btn btn-outline-success btn-sm js-abrir-aceptar-cotizacion"
                                    data-nronota="{{ $nota->nronota }}"
                                    data-action="{{ route('admin.cotizaciones.aceptar', $nota->nronota) }}"
                                    data-ocompra-manual="{{ trim((string) $nota->ocompra) }}"
                                    data-ocompra-mp="{{ $nota->mpSeguimiento?->ocompraMp() ?? '' }}"
                                    data-fecha-mp="{{ $nota->mpSeguimiento?->oc_fecha_envio?->timezone(config('app.timezone'))->format('Y-m-d') ?? '' }}">
                                    Aceptar
                                </button>
                                @else
                                <form method="post" action="{{ route('admin.cotizaciones.no-aceptar', $nota->nronota) }}" class="d-inline"
                                    data-confirm="¿Quitar estado aceptada de la cotización #{{ $nota->nronota }}?">
                                    @csrf
                                    @include('admin.cotizaciones._filtros_ocultos', ['filtros' => $filtros, 'page' => $cotizaciones->currentPage()])
                                    <button type="submit" class="btn btn-outline-warning btn-sm">No aceptar</button>
                                </form>
                                @endif
                                @endif
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="{{ $colspanListado }}" class="text-center text-muted py-4">Sin cotizaciones.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer border-top-0 pt-0">
            <x-listado-paginacion :paginator="$cotizaciones" entity-label="cotizaciones" />
        </div>

        @if($puedeGestionar)
        <div class="card-footer">
            <div class="d-flex flex-wrap gap-2 justify-content-end align-items-center">
                <a href="{{ route('admin.cotizaciones.export.sin-codigo-softland') }}" class="btn btn-secondary btn-sm" data-no-loader
                    title="Solo productos de cotizaciones aceptadas sin código Softland en el maestro">
                    Descargar sin c&oacute;digo Softland
                </a>
                <a href="{{ route('admin.cotizaciones.export.detalle-sin-codigo-softland') }}" class="btn btn-secondary btn-sm" data-no-loader
                    title="Detalle CSV para comparar productos aceptados sin código Softland">
                    Detalle sin c&oacute;digo Softland
                </a>
                @php
                $exportFechaQuery = array_filter([
                'fechadesde' => $filtros['fechadesde'] ?? null,
                'fechahasta' => $filtros['fechahasta'] ?? null,
                ]);
                @endphp
                <a href="{{ route('admin.cotizaciones.export.aceptadas', $exportFechaQuery) }}" class="btn btn-secondary btn-sm">
                    Descargar aceptadas
                </a>
                <button type="button"
                    id="btn-export-despachos-oc"
                    class="btn btn-secondary btn-sm"
                    data-no-loader
                    data-url="{{ route('admin.cotizaciones.export.despachos-oc', $exportFechaQuery) }}"
                    title="Reporte OC + despacho de Reicol y Rómulo (según fechas del listado; puede tardar si el otro sitio está dormido)">
                    Descargar OC / despachos
                </button>
                <a href="{{ route('admin.cotizaciones.export.aceptadas-totales-producto', $exportFechaQuery) }}" class="btn btn-secondary btn-sm" data-no-loader
                    title="Totales acumulados por producto de cotizaciones aceptadas (según fechas del listado)">
                    Descargar aceptadas totales por producto
                </a>
                <a href="{{ route('admin.cotizaciones.export.aceptadas-detalle-producto', $exportFechaQuery) }}" class="btn btn-secondary btn-sm" data-no-loader
                    title="Detalle por línea de producto de cotizaciones aceptadas (según fechas del listado)">
                    Descargar aceptadas detalle por producto
                </a>
                <button type="button"
                    id="btn-export-aceptadas-sin-despacho"
                    class="btn btn-secondary btn-sm"
                    data-no-loader
                    data-url="{{ route('admin.cotizaciones.export.aceptadas-sin-despacho', $exportFechaQuery) }}"
                    title="Aceptadas sin orden de envío (sin código Correos Chile ni recepción Santiago)">
                    Descargar aceptadas sin despacho
                </button>
            </div>
            <div class="d-flex flex-column align-items-end gap-2 mt-2">
                <div id="export-csv-progreso-wrap" class="d-none w-100" style="max-width: 22rem;">
                    <div class="d-flex justify-content-between align-items-center gap-1 mb-1">
                        <span class="small text-muted" id="export-csv-progreso-texto">Preparando…</span>
                        <span class="small text-muted tabular-nums" id="export-csv-progreso-pct">0%</span>
                    </div>
                    <div class="progress" style="height: 0.55rem;">
                        <div id="export-csv-progreso-bar"
                            class="progress-bar progress-bar-striped progress-bar-animated"
                            role="progressbar"
                            style="width: 0%"
                            aria-valuenow="0"
                            aria-valuemin="0"
                            aria-valuemax="100"></div>
                    </div>
                </div>
                <div id="export-csv-error" class="d-none alert alert-danger small py-1 px-2 mb-0 w-100" style="max-width: 28rem;"></div>
            </div>
        </div>
        @endif
    </div>

    @if($puedeGestionar)
    <div class="modal fade" id="modalAceptarCotizacion" tabindex="-1" aria-labelledby="modalAceptarCotizacionLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="post" action="#" id="formAceptarCotizacion">
                    @csrf
                    @include('admin.cotizaciones._filtros_ocultos', ['filtros' => $filtros, 'page' => $cotizaciones->currentPage()])
                    <div class="modal-header">
                        <h5 class="modal-title" id="modalAceptarCotizacionLabel">Aceptar cotizaci&oacute;n</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                    </div>
                    <div class="modal-body">
                        <p class="small text-muted mb-3" id="modalAceptarCotizacionTexto"></p>
                        <div class="mb-3">
                            <label class="form-label" for="ocompra">Orden de compra</label>
                            <input type="text" name="ocompra" id="ocompra" class="form-control form-control-sm" maxlength="20" autocomplete="off" required>
                        </div>
                        <div class="mb-2">
                            <label class="form-label" for="fecha_envio_oc">Fecha env&iacute;o OC</label>
                            <input type="date" name="fecha_envio_oc" id="fecha_envio_oc" class="form-control form-control-sm" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-success btn-sm">Aceptar</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif
</div>
@endsection

@push('head')
<style>
    @keyframes alerta-segundo-llamado-destello {

        0%,
        100% {
            background-color: #fff3cd;
            box-shadow: 0 0 0 0 rgba(255, 193, 7, 0.45);
        }

        50% {
            background-color: #ffe08a;
            box-shadow: 0 0 0 4px rgba(255, 193, 7, 0.25);
        }
    }

    .alerta-segundo-llamado {
        animation: alerta-segundo-llamado-destello 1.2s ease-in-out infinite;
    }

    .fila-segundo-llamado td {
        font-weight: 500;
    }

    @keyframes ganador-propio-destello {

        0%,
        100% {
            background-color: #198754;
            box-shadow: 0 0 0 0 rgba(25, 135, 84, 0.55);
        }

        50% {
            background-color: #146c43;
            box-shadow: 0 0 0 5px rgba(25, 135, 84, 0.35);
        }
    }

    .badge-ganador-propio-destello {
        animation: ganador-propio-destello 1.2s ease-in-out infinite;
    }

    .fila-ganador-propio td {
        font-weight: 500;
    }
</style>
@endpush

@push('scripts')
<script>
    document.addEventListener('submit', function(e) {
        const form = e.target;
        if (!(form instanceof HTMLFormElement) || !form.classList.contains('js-duplicar-cotizacion')) {
            return;
        }
        if (form.dataset.duplicarConfirmado === '1') {
            return;
        }

        e.preventDefault();

        const input = form.querySelector('[name="copiar_detalle"]');
        const msg = '¿Copiar también el detalle (productos)? El encabezado se copia siempre.';
        const opts = {
            okText: 'Sí, copiar detalle',
            cancelText: 'No, solo encabezado'
        };

        const ask = (window.AdminDialog && typeof window.AdminDialog.confirm === 'function') ?
            window.AdminDialog.confirm(msg, opts) :
            Promise.resolve(window.confirm(msg));

        ask.then(function(ok) {
            if (input) {
                input.value = ok ? '1' : '0';
            }
            form.dataset.duplicarConfirmado = '1';
            form.submit();
        });
    });

    (function() {
        const modalEl = document.getElementById('modalAceptarCotizacion');
        const form = document.getElementById('formAceptarCotizacion');
        if (!modalEl || !form) {
            return;
        }
        const inputOcompra = document.getElementById('ocompra');
        const inputFecha = document.getElementById('fecha_envio_oc');
        const texto = document.getElementById('modalAceptarCotizacionTexto');
        const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl);

        document.querySelectorAll('.js-abrir-aceptar-cotizacion').forEach(function(btn) {
            btn.addEventListener('click', function() {
                const nronota = btn.getAttribute('data-nronota') || '';
                const action = btn.getAttribute('data-action') || '';
                const ocompraManual = btn.getAttribute('data-ocompra-manual') || '';
                const ocompraMp = btn.getAttribute('data-ocompra-mp') || '';
                const fechaMp = btn.getAttribute('data-fecha-mp') || '';
                form.action = action;
                if (texto) {
                    texto.textContent = 'Cotizaci\u00f3n #' + nronota + '. Revise la orden de compra y la fecha de env\u00edo antes de aceptar.';
                }
                if (inputOcompra) {
                    inputOcompra.value = ocompraManual !== '' ? ocompraManual : ocompraMp;
                }
                if (inputFecha) {
                    inputFecha.value = fechaMp;
                }
                bsModal.show();
            });
        });
    })();

    (function() {
        const wrap = document.getElementById('export-csv-progreso-wrap');
        const bar = document.getElementById('export-csv-progreso-bar');
        const texto = document.getElementById('export-csv-progreso-texto');
        const pctLabel = document.getElementById('export-csv-progreso-pct');
        const errorBox = document.getElementById('export-csv-error');
        if (!wrap || !bar || !texto || !pctLabel || !errorBox) {
            return;
        }

        const exportButtons = [
            document.getElementById('btn-export-despachos-oc'),
            document.getElementById('btn-export-aceptadas-sin-despacho'),
        ].filter(Boolean);

        if (!exportButtons.length) {
            return;
        }

        let busy = false;
        let tickTimer = null;
        let activeBtn = null;

        function setProgress(pct, detail) {
            const value = Math.max(0, Math.min(100, Number(pct) || 0));
            wrap.classList.remove('d-none');
            bar.style.width = value + '%';
            bar.setAttribute('aria-valuenow', String(value));
            pctLabel.textContent = value + '%';
            texto.textContent = detail || 'Generando…';
            bar.classList.toggle('progress-bar-animated', value < 100);
            bar.classList.toggle('bg-success', value >= 100);
        }

        function hideProgress() {
            stopTick();
            wrap.classList.add('d-none');
            bar.style.width = '0%';
            bar.setAttribute('aria-valuenow', '0');
            bar.classList.remove('bg-success');
            bar.classList.add('progress-bar-animated', 'progress-bar-striped');
            pctLabel.textContent = '0%';
            texto.textContent = 'Preparando…';
        }

        function clearError() {
            errorBox.classList.add('d-none');
            errorBox.textContent = '';
        }

        function showError(message) {
            hideProgress();
            errorBox.textContent = message;
            errorBox.classList.remove('d-none');
        }

        function stopTick() {
            if (tickTimer) {
                clearInterval(tickTimer);
                tickTimer = null;
            }
        }

        function startFakeProgress(messages) {
            let pct = 8;
            setProgress(pct, messages.start || 'Generando…');
            stopTick();
            tickTimer = setInterval(function() {
                if (pct >= 90) {
                    return;
                }
                pct += pct < 40 ? 4 : (pct < 70 ? 2 : 1);
                setProgress(Math.min(90, pct), messages.tick || 'Procesando…');
            }, 700);
        }

        function filenameFromDisposition(header) {
            if (!header) {
                return '';
            }
            const utf = /filename\*=UTF-8''([^;]+)/i.exec(header);
            if (utf && utf[1]) {
                try {
                    return decodeURIComponent(utf[1].trim());
                } catch (e) {}
            }
            const plain = /filename="?([^";]+)"?/i.exec(header);
            return plain && plain[1] ? plain[1].trim() : '';
        }

        function triggerDownload(blob, filename, fallbackPrefix) {
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = filename || (fallbackPrefix + '_' + new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-') + '.csv');
            a.rel = 'noopener';
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(function() {
                URL.revokeObjectURL(url);
            }, 2000);
        }

        function setButtonsDisabled(disabled) {
            exportButtons.forEach(function(b) {
                b.disabled = disabled;
            });
        }

        function progressMessagesFor(btn) {
            if (btn.id === 'btn-export-despachos-oc') {
                return {
                    start: 'Consultando Reicol y Rómulo…',
                    tick: 'Uniendo despachos… puede tardar si el otro sitio está dormido',
                    error: 'Error al descargar OC / despachos.',
                    fallback: 'oc_despachos',
                };
            }
            return {
                start: 'Buscando aceptadas sin despacho…',
                tick: 'Generando reporte…',
                error: 'Error al descargar aceptadas sin despacho.',
                fallback: 'aceptadas_sin_despacho',
            };
        }

        exportButtons.forEach(function(btn) {
            btn.addEventListener('click', async function() {
                if (busy) {
                    return;
                }
                const url = btn.getAttribute('data-url');
                if (!url) {
                    return;
                }

                const messages = progressMessagesFor(btn);
                busy = true;
                activeBtn = btn;
                setButtonsDisabled(true);
                clearError();
                bar.classList.remove('bg-success');
                startFakeProgress(messages);

                try {
                    const response = await fetch(url, {
                        method: 'GET',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'text/csv,application/octet-stream,*/*',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });

                    if (!response.ok) {
                        let detail = 'No se pudo generar el reporte (HTTP ' + response.status + ').';
                        try {
                            const body = await response.text();
                            if (body && body.length < 400 && body.indexOf('<') === -1) {
                                detail = body;
                            }
                        } catch (e) {}
                        throw new Error(detail);
                    }

                    const ctype = (response.headers.get('Content-Type') || '').toLowerCase();
                    if (ctype.indexOf('text/html') !== -1) {
                        throw new Error('La sesión expiró o el servidor devolvió una página. Recargue e intente de nuevo.');
                    }

                    const blob = await response.blob();
                    stopTick();
                    setProgress(100, 'Listo — descargando…');
                    const name = filenameFromDisposition(response.headers.get('Content-Disposition'));
                    triggerDownload(blob, name, messages.fallback);

                    setTimeout(hideProgress, 900);
                } catch (err) {
                    showError(err && err.message ? err.message : messages.error);
                } finally {
                    busy = false;
                    activeBtn = null;
                    setButtonsDisabled(false);
                }
            });
        });
    })();
</script>
@endpush
