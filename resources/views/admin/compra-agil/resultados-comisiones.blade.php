@extends('layouts.admin')

@section('title', 'Comisiones — Resultados Compra Ágil')

@section('content')
@php
$comisionesRetorno = \App\Support\CotizacionListadoRetorno::paraComisiones(
array_merge($filtros, ['por_pagina' => $items->perPage()]),
(int) $items->currentPage()
);
@endphp
<style>
    .table-comisiones .col-venta { background-color: #fff3bf !important; color: #212529; }
    .table-comisiones .col-real { background-color: #d1e7dd !important; color: #212529; }
    .table-comisiones .col-comision { background-color: #fff3bf !important; color: #212529; }
    .table-comisiones .col-total { background-color: #d1e7dd !important; color: #212529; font-weight: 600; }
</style>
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
        cuando es ganada (cerrada con oferta <strong>proveedor seleccionado</strong> de este sitio <strong>o</strong> cotización <strong>aceptada</strong> aquí):
        envío OC <strong>manual de la nota</strong> si existe; si no, <strong>Mercado Público</strong>
        (sin usar la última modificación). En el resto (ajena / desierta / cancelada sin aceptación local) solo la última modificación.
        La <strong>comisión</strong> solo aplica a <strong>ganadas</strong>, con el mismo criterio que el reporte
        <strong>Productos proveedor seleccionado</strong> de este sitio: seguimiento <strong>cerrada</strong> con oferta
        proveedor seleccionado de este sitio, <strong>o</strong> cotización <strong>aceptada</strong> aquí
        (aunque MP indique otro ganador o esté cancelada). <strong>No exige</strong> código de orden de compra.
        <strong>Costo</strong> = (venta − DEX) ÷ factor; <strong>Venta {{ number_format($factorBase, 1, ',', '.') }}</strong> = costo × {{ number_format($factorBase, 1, ',', '.') }}
        (saca el flete del 1,22 / 1,30). <strong>Utilidad</strong> = venta {{ number_format($factorBase, 1, ',', '.') }} − costo − flete maestro.
        El <strong>% comisión</strong> es 20%, o el porcentaje propio del ejecutivo cuando está definido.
        La primera <strong>Comisión</strong> usa ese criterio: <strong>20% sobre utilidad</strong>, o el % del usuario sobre venta {{ number_format($factorBase, 1, ',', '.') }}.
        <strong>Costo real</strong> = precio costo × cantidad.
        <strong>Venta sin flete</strong> = redondeo(costo real × {{ number_format($factorBase, 1, ',', '.') }}).
        <strong>Flete</strong> = venta − venta sin flete (para cuadrar: venta sin flete + flete = venta).
        <strong>Utilidad real</strong> = venta sin flete − costo real.
        <strong>Comisión (utilidad)</strong> = ese % (20% o el del usuario) sobre la utilidad de la nota.
        El resumen suma esas columnas de las filas <strong>ganadas</strong>, agrupadas por <strong>ejecutivo</strong> y <strong>zona</strong>
        (Metropolitana o Región, la misma columna del detalle).
        Líneas marcadas <em>sin comisión</em> no suman. El <strong>pago</strong> (${{ number_format($pagoFijo, 0, ',', '.') }}) es el parámetro por cotización realizada
        e incluye también las no ganadas del mismo ejecutivo y zona si participaron en MP.
        Cada <strong>A pagar</strong> = comisión + pago. Hay dos: el de la comisión y el de la comisión sobre utilidad.
        El detalle y el resumen salen en <strong>Excel</strong>, con el mismo orden:
        Costo, Venta, Venta 1.2, Flete, % comisión, Venta sin flete, Costo Real, Utilidad Real, Comisión, Pago x Cotización Realizada, A pagar, Utilidad, Comisión, Pago x Cotización Realizada, A pagar.
        El bloque de venta sin flete hasta el primer A pagar va en salmón, y el de utilidad hasta el segundo A pagar va en azul.
        Los archivos de detalle usan <strong>solo los mismos montos del resumen</strong>,
        sin columnas duplicadas (Total costo / Total venta / Costo real línea / Flete DEX / Flete maestro).
        En productos, cada línea calcula esos montos; al sumar las que <em>Cuenta en comisión = Sí</em> se obtiene la nota / resumen.
        El <strong>Pago</strong> va una vez por cotización (primera línea que cuenta), en ambos bloques.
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
                    title="Solo ganadas. Cada línea trae Costo/Venta/Flete/Utilidad/Comisión/etc.; al sumar cuadra con el resumen.">
                    <i class="bi bi-file-earmark-spreadsheet"></i> Descargar detalle con productos (solo ganadas)
                </a>
                <a href="{{ route('admin.compra-agil.resultados.comisiones.exportar-resumen', request()->query()) }}" class="btn btn-outline-success btn-sm js-comisiones-export" data-no-loader
                    title="Venta/comisión: solo ganadas. Pago: todas las participaciones en MP">
                    <i class="bi bi-file-earmark-excel"></i> Descargar resumen por ejecutivo
                </a>
                <span class="small text-primary fw-semibold d-none" id="comisiones-export-hint" aria-live="polite">
                    <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                    Descargando… revise la barra de descargas del navegador.
                </span>
            </div>
            @endif
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0 table-comisiones">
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
                        <th title="Misma agrupación del resumen por ejecutivo">Zona</th>
                        <th class="text-end">Factor</th>
                        <th class="text-end" title="(Venta − DEX) ÷ factor">Costo</th>
                        <th class="text-end col-venta" title="Suma prod_valor × cantidad">Venta</th>
                        <th class="text-end" title="Costo × {{ number_format($factorBase, 1, ',', '.') }} (sin flete del factor)">Venta {{ number_format($factorBase, 1, ',', '.') }}</th>
                        <th class="text-end col-venta" title="Venta − venta sin flete">Flete</th>
                        <th class="text-end col-comision" title="20% o el porcentaje propio del ejecutivo">% comisión</th>
                        <th class="text-end col-real" title="Redondeo(costo real × {{ number_format($factorBase, 1, ',', '.') }})">Venta sin flete</th>
                        <th class="text-end col-real" title="Precio costo × cantidad">Costo real</th>
                        <th class="text-end col-real" title="Venta sin flete − costo real">Utilidad real</th>
                        <th class="text-end" title="DEX Correos Chile embebido en unitario">Flete DEX</th>
                        <th class="text-end" title="Flete adicional del maestro × cantidad">Flete maestro</th>
                        <th class="text-end col-comision" title="% default sobre utilidad o % usuario sobre venta 1.2">Comisión</th>
                        <th class="text-end">Pago</th>
                        <th class="text-end col-total">A pagar</th>
                        <th class="text-end" title="Venta 1.2 − costo − flete maestro">Utilidad</th>
                        <th class="text-end col-comision" title="% del ejecutivo sobre la utilidad">Comisión (utilidad)</th>
                        <th class="text-end">Pago</th>
                        <th class="text-end col-total">A pagar</th>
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
                        <td class="small">{{ $fila->zona_resumen }}</td>
                        <td class="text-end small tabular-nums">{{ number_format($fila->factor, 2, ',', '.') }}</td>
                        <td class="text-end small tabular-nums">${{ number_format($fila->costo, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums col-venta">${{ number_format($fila->venta, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums">${{ number_format($fila->venta_12, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums col-venta">${{ number_format($fila->flete ?? 0, 0, ',', '.') }}</td>
                        <td class="text-end small col-comision">{{ $fila->comision_pct_label ?? '—' }}</td>
                        <td class="text-end small tabular-nums col-real">${{ number_format($fila->venta_sin_flete ?? 0, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums col-real">${{ number_format($fila->costo_real ?? 0, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums col-real">${{ number_format($fila->utilidad_real ?? 0, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums">${{ number_format($fila->flete_dex ?? 0, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums">${{ number_format($fila->flete_maestro ?? 0, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums col-comision">${{ number_format($fila->comision_20, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums">${{ number_format($fila->pago, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums col-total">${{ number_format($fila->a_pagar, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums">${{ number_format($fila->utilidad, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums col-comision">${{ number_format($fila->comision_a_pagar ?? 0, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums">${{ number_format($fila->pago, 0, ',', '.') }}</td>
                        <td class="text-end small tabular-nums col-total">${{ number_format($fila->a_pagar_utilidad ?? 0, 0, ',', '.') }}</td>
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
                        <td colspan="31" class="text-center text-muted py-4">Sin cotizaciones cerradas, desiertas o canceladas para los filtros aplicados.</td>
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
