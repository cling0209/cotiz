@extends('layouts.admin')

@section('title', 'Comisiones — Resultados Compra Ágil')

@section('content')
@php
$comisionesRetorno = \App\Support\CotizacionListadoRetorno::paraComisiones(
array_merge($filtros, ['por_pagina' => $items->perPage()]),
(int) $items->currentPage()
);
@endphp
<div class="container-fluid py-4">
    <div class="d-flex align-items-center gap-2 mb-4">
        <a href="{{ route('admin.compra-agil.resultados.index') }}" class="btn btn-outline-secondary btn-sm" data-no-loader>
            <i class="bi bi-arrow-left"></i> Volver
        </a>
        <h1 class="h3 mb-0">Comisiones</h1>
        <span class="badge text-bg-secondary">{{ $items->total() }}</span>
    </div>

    <p class="text-muted small mb-3">
        Solo cotizaciones con seguimiento <strong>cerrada</strong>, <strong>desierta</strong> o <strong>cancelada</strong>.
        La columna de fecha usa el mismo criterio que <strong>Fecha O/C</strong> del reporte de productos
        cuando es proveedor de esta instancia (cerrada con proveedor seleccionado / ganador propio <strong>o</strong> cotización <strong>aceptada</strong> aquí):
        envío OC <strong>manual de la nota</strong> si existe; si no, <strong>Mercado Público</strong>; si no hay ninguna, la
        <strong>última modificación</strong>. En el resto (ajena / desierta / cancelada sin aceptación local) solo la última modificación.
        La <strong>comisión 20%</strong> solo aplica a <strong>ganadas</strong>, con el mismo criterio que el reporte
        <strong>Productos proveedor seleccionado</strong> de este sitio: seguimiento <strong>cerrada</strong> con proveedor
        seleccionado / ganador propio, <strong>o</strong> cotización <strong>aceptada</strong> aquí
        (aunque MP indique otro ganador o esté cancelada). <strong>No exige</strong> código de orden de compra.
        <strong>Venta</strong>, <strong>costo</strong>, <strong>utilidad</strong> y <strong>comisión</strong> solo en filas <strong>ganadas</strong>
        (cerrada propia / aceptada; venta = precio × cantidad, igual al reporte de productos; utilidad = venta − costo; comisión = 20% de esa utilidad).
        En el <strong>resumen por ejecutivo</strong>: esos montos solo de ganadas; el <strong>pago</strong> suma todas las cotizaciones
        en las que esta empresa <strong>participó</strong> en MP
        (${{ number_format($pagoFijo, 0, ',', '.') }} c/u, parámetro
        <a href="{{ route('admin.parametros.index') }}" class="link-secondary">Valor por cotización realizada</a>).
        La columna Venta {{ number_format($factorBase, 1, ',', '.') }} es solo referencial (costo × {{ number_format($factorBase, 1, ',', '.') }}).
        El <strong>pago</strong> en el detalle es el valor del parámetro
        <a href="{{ route('admin.parametros.index') }}" class="link-secondary">Valor por cotización realizada</a>
        (${{ number_format($pagoFijo, 0, ',', '.') }}) solo si <strong>esta empresa participó</strong> en MP.
        Si MP aún no muestra proveedores cotizando, se indica <em>Sin proveedores en MP</em> (pago $0 hasta confirmar).
        Si ya hay proveedores y no está esta empresa, <em>No participó</em> (pago $0).
    </p>

    <form method="GET" action="{{ route('admin.compra-agil.resultados.comisiones') }}" class="card shadow-sm mb-3" data-no-loader>
        @if(!empty($filtros['sort']))
        <input type="hidden" name="sort" value="{{ $filtros['sort'] }}">
        @endif
        @if(!empty($filtros['dir']))
        <input type="hidden" name="dir" value="{{ $filtros['dir'] }}">
        @endif
        <div class="card-body py-2">
            <div class="row g-2 align-items-end">
                <div class="col-auto">
                    <label for="f-creacion-desde" class="form-label small mb-0">Fecha de creación desde</label>
                    <input type="date" class="form-control form-control-sm" id="f-creacion-desde" name="fecha_creacion_desde"
                        value="{{ $filtros['fecha_creacion_desde'] ?? '' }}">
                </div>
                <div class="col-auto">
                    <label for="f-creacion-hasta" class="form-label small mb-0">Fecha de creación hasta</label>
                    <input type="date" class="form-control form-control-sm" id="f-creacion-hasta" name="fecha_creacion_hasta"
                        value="{{ $filtros['fecha_creacion_hasta'] ?? '' }}">
                </div>
                <div class="col-auto">
                    <label for="f-envio-desde" class="form-label small mb-0">Fecha envío OC / última mod. desde</label>
                    <input type="date" class="form-control form-control-sm" id="f-envio-desde" name="fecha_envio_desde"
                        value="{{ $filtros['fecha_envio_desde'] ?? '' }}">
                </div>
                <div class="col-auto">
                    <label for="f-envio-hasta" class="form-label small mb-0">Fecha envío OC / última mod. hasta</label>
                    <input type="date" class="form-control form-control-sm" id="f-envio-hasta" name="fecha_envio_hasta"
                        value="{{ $filtros['fecha_envio_hasta'] ?? '' }}">
                </div>
                @include('admin.compra-agil.partials.filtro-ejecutivo')
                <div class="col-auto">
                    <label for="f-nronota" class="form-label small mb-0">Nº nota</label>
                    <input type="number" class="form-control form-control-sm" id="f-nronota" name="nronota"
                        value="{{ $filtros['nronota'] ?? '' }}" placeholder="Ej: 1234" style="width:7rem">
                </div>
                <div class="col-auto">
                    <label for="f-codigo" class="form-label small mb-0">Código cotización (CA)</label>
                    <input type="text" class="form-control form-control-sm" id="f-codigo" name="codigo_proceso"
                        value="{{ $filtros['codigo_proceso'] ?? '' }}" placeholder="Ej: 2923-..." style="width:10rem">
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="bi bi-search"></i> Filtrar
                    </button>
                    @if(collect($filtros)->except(['sort', 'dir'])->filter()->isNotEmpty())
                    <a href="{{ route('admin.compra-agil.resultados.comisiones', request()->only(['sort', 'dir'])) }}" class="btn btn-outline-secondary btn-sm ms-1" data-no-loader>
                        <i class="bi bi-x-lg"></i> Limpiar
                    </a>
                    @endif
                </div>
            </div>
        </div>
    </form>

    <div class="card shadow-sm">
        <div class="card-header py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
            <p class="text-muted small mb-0">La descarga respeta los filtros actuales (todos o la selección filtrada).</p>
            @if($items->total() > 0)
            <div class="d-flex flex-wrap align-items-center gap-2">
                <a href="{{ route('admin.compra-agil.resultados.comisiones.exportar-detalle', request()->query()) }}" class="btn btn-outline-success btn-sm js-comisiones-export" data-no-loader>
                    <i class="bi bi-file-earmark-spreadsheet"></i> Descargar detalle
                </a>
                <a href="{{ route('admin.compra-agil.resultados.comisiones.exportar-detalle-productos', request()->query()) }}" class="btn btn-outline-success btn-sm js-comisiones-export" data-no-loader
                    title="Solo cotizaciones ganadas (cerrada propia / aceptada, igual que productos proveedor seleccionado)">
                    <i class="bi bi-file-earmark-spreadsheet"></i> Descargar detalle con productos (solo ganadas)
                </a>
                <a href="{{ route('admin.compra-agil.resultados.comisiones.exportar-resumen', request()->query()) }}" class="btn btn-outline-success btn-sm js-comisiones-export" data-no-loader
                    title="Venta/comisión: solo ganadas. Pago: todas las participaciones en MP">
                    <i class="bi bi-file-earmark-excel"></i> Descargar resumen por ejecutivo (Excel)
                </a>
                <span class="small text-primary fw-semibold d-none" id="comisiones-export-hint" aria-live="polite">
                    <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                    Descargando… revise la barra de descargas del navegador.
                </span>
            </div>
            @endif
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-dark">
                    <tr>
                        @include('admin.compra-agil.partials.th-sortable', ['col' => 'nronota', 'label' => 'Nota', 'route' => 'admin.compra-agil.resultados.comisiones'])
                        @include('admin.compra-agil.partials.th-sortable', ['col' => 'fecha_creacion', 'label' => 'Fecha de creación', 'route' => 'admin.compra-agil.resultados.comisiones'])
                        @include('admin.compra-agil.partials.th-sortable', ['col' => 'codigo_proceso', 'label' => 'Código CA', 'route' => 'admin.compra-agil.resultados.comisiones'])
                        @include('admin.compra-agil.partials.th-sortable', ['col' => 'seguimiento', 'label' => 'Seguimiento', 'route' => 'admin.compra-agil.resultados.comisiones'])
                        <th>Participó MP</th>
                        <th>Ganada</th>
                        <th title="Código ingresado en la nota">OC nota</th>
                        <th title="Código resuelto desde Mercado Público">OC MP</th>
                        @include('admin.compra-agil.partials.th-sortable', ['col' => 'fecha_envio', 'label' => 'Fecha envío OC o última modificación', 'route' => 'admin.compra-agil.resultados.comisiones'])
                        <th>Ejecutivo</th>
                        <th>Región</th>
                        <th class="text-end">Factor</th>
                        <th class="text-end">Costo</th>
                        <th class="text-end" title="Suma prod_valor × cantidad (igual al reporte de productos)">Venta</th>
                        <th class="text-end" title="Referencial: costo × {{ number_format($factorBase, 1, ',', '.') }}; no alimenta la comisión">Venta {{ number_format($factorBase, 1, ',', '.') }}</th>
                        <th class="text-end" title="Venta − costo (solo ganadas)">Utilidad</th>
                        <th class="text-end" title="20% de la utilidad">20% Comisión</th>
                        <th class="text-end">Pago</th>
                        <th class="text-end">A pagar</th>
                        <th class="text-end">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($items as $fila)
                    @php
                    $filaClass = $fila->es_ganada
                    ? 'table-success'
                    : ($fila->participacion_mp === \App\Services\CompraAgilComisionesService::PARTICIPACION_NO
                    ? 'table-warning'
                    : '');
                    @endphp
                    <tr class="{{ $filaClass }}">
                        <td class="text-nowrap">{{ $fila->nronota }}</td>
                        <td class="small text-nowrap">{{ $fila->fecha_creacion?->format('d/m/Y') ?? '—' }}</td>
                        <td class="font-monospace small">{{ $fila->codigo_proceso ?: '—' }}</td>
                        <td class="cell-seguimiento">@include('admin.compra-agil.partials.resultado-badge', ['resultado' => $fila->resultado_propio])</td>
                        <td class="small">
                            @if($fila->participacion_mp === \App\Services\CompraAgilComisionesService::PARTICIPACION_SI)
                            <span class="badge text-bg-success">Sí</span>
                            @elseif($fila->participacion_mp === \App\Services\CompraAgilComisionesService::PARTICIPACION_SIN_PROVEEDORES)
                            <span class="badge text-bg-info" title="Mercado Público aún no muestra proveedores cotizando">Sin proveedores en MP</span>
                            @else
                            <span class="badge text-bg-warning">No participó</span>
                            @endif
                        </td>
                        <td class="small">{{ $fila->es_ganada ? 'Sí' : 'No' }}</td>
                        <td class="small">
                            <span class="font-monospace">{{ $fila->orden_compra_nota ?: '—' }}</span>
                            @if($fila->orden_compra_nota_registro !== '')
                            <div class="text-muted">{{ $fila->orden_compra_nota_registro }}</div>
                            @endif
                            @if($fila->orden_compra_no_coincide)
                            <div><span class="badge text-bg-danger" title="El código de la nota no coincide con el de Mercado Público">OC no coincide</span></div>
                            @endif
                        </td>
                        <td class="small">
                            @if($fila->orden_compra_mp !== '')
                            <span class="font-monospace">{{ $fila->orden_compra_mp }}</span>
                            @if($fila->orden_compra_mp_resuelta_en)
                            <div class="text-muted">Obtenida {{ $fila->orden_compra_mp_resuelta_en->format('d/m/Y H:i') }}</div>
                            @endif
                            @elseif($fila->orden_compra_nota === '' && $fila->orden_compra !== '')
                            <span class="text-muted">{{ $fila->orden_compra }}</span>
                            @else
                            —
                            @endif
                        </td>
                        <td class="small text-muted">{{ $fila->fecha_envio_oc_label ?? ($fila->fecha_envio_oc?->format('d/m/Y H:i') ?? '—') }}</td>
                        <td class="small">{{ $fila->ejecutivo }}</td>
                        <td class="small">{{ $fila->region_nombre }}</td>
                        <td class="text-end small tabular-nums">{{ number_format($fila->factor, 2, ',', '.') }}</td>
                        <td class="text-end small tabular-nums">${{ number_format($fila->costo, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums">${{ number_format($fila->venta, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums">${{ number_format($fila->venta_12, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums">${{ number_format($fila->utilidad, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums">${{ number_format($fila->comision_20, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums">${{ number_format($fila->pago, 0, ',', '.') }}</td>
                        <td class="text-end small fw-semibold tabular-nums">${{ number_format($fila->a_pagar, 0, ',', '.') }}</td>
                        <td class="text-end text-nowrap">
                            <div class="d-inline-flex flex-wrap gap-1 justify-content-end">
                                <button type="button"
                                    class="btn btn-outline-secondary btn-sm btn-detalle-mp"
                                    data-nronota="{{ $fila->nronota }}"
                                    title="Ver participantes y detalle en Mercado Público">
                                    Detalle MP
                                </button>
                                <a href="{{ route('admin.cotizaciones.edit', array_merge(['nronota' => $fila->nronota], $comisionesRetorno)) }}"
                                    class="btn btn-outline-primary btn-sm" title="Ir a la nota">
                                    <i class="bi bi-box-arrow-up-right"></i> Nota
                                </a>
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="20" class="text-center text-muted py-4">Sin cotizaciones cerradas, desiertas o canceladas para los filtros aplicados.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer border-top-0 pt-0">
            <x-listado-paginacion :paginator="$items" entity-label="cotizaciones MP" />
        </div>
    </div>
</div>

@include('admin.compra-agil.partials.modal-detalle-mp')

@push('scripts')
<script>
    (function() {
        // Si quedó un overlay de una descarga anterior, liberar la UI de inmediato.
        try {
            document.documentElement.classList.remove('page-loader-active');
            document.body.classList.remove('is-loading');
            const loader = document.getElementById('page-loader');
            if (loader) {
                loader.classList.remove('is-active');
                loader.setAttribute('aria-hidden', 'true');
            }
            if (window.PageLoader && typeof window.PageLoader.hide === 'function') {
                window.PageLoader.hide();
            }
            sessionStorage.removeItem('page-loader-pending');
        } catch (e) {}

        const hint = document.getElementById('comisiones-export-hint');
        const links = document.querySelectorAll('a.js-comisiones-export');
        if (!hint || !links.length) {
            return;
        }

        links.forEach(function(link) {
            link.addEventListener('click', function() {
                hint.classList.remove('d-none');
                links.forEach(function(el) {
                    el.classList.add('disabled');
                    el.setAttribute('aria-disabled', 'true');
                });
                setTimeout(function() {
                    hint.classList.add('d-none');
                    links.forEach(function(el) {
                        el.classList.remove('disabled');
                        el.removeAttribute('aria-disabled');
                    });
                }, 12000);
            });
        });
    })();
</script>
@endpush
@endsection
