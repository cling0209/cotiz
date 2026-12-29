@extends('layouts.admin')

@section('title', 'Cargar trazabilidad Correos')

@section('content')
<div class="container-fluid py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-4">
        <div>
            <h1 class="h3 mb-1">Cargar trazabilidad Correos</h1>
            <p class="text-muted mb-0 small">
                Suba el Excel <strong>Reporte-Trazabilidad</strong> de Correos de Chile.
                Cotiz cruza la primera columna con el n&uacute;mero de O/C y actualiza el despacho de las cotizaciones aceptadas de este sitio.
            </p>
        </div>
        <a href="{{ route('admin.cotizaciones.index') }}" class="btn btn-outline-secondary btn-sm">Listado cotizaciones</a>
    </div>

    <div class="card shadow-sm mb-4">
        <div class="card-header bg-danger text-white fw-semibold">Archivo de Correos de Chile</div>
        <div class="card-body">
            <form action="{{ route('admin.cotizaciones.trazabilidad-correos.previsualizar') }}" method="post" enctype="multipart/form-data" class="row g-3 align-items-end" id="form-trazabilidad-correos">
                @csrf
                <div class="col-md-8">
                    <label for="archivo" class="form-label">Seleccionar Excel</label>
                    <div class="input-group input-group-sm">
                        <button type="button" class="btn btn-outline-secondary" id="btn-elegir-archivo">
                            Seleccionar archivo
                        </button>
                        <input type="text" class="form-control" id="archivo-nombre"
                               value="Ning&uacute;n archivo seleccionado" readonly
                               aria-live="polite">
                        <input type="file" name="archivo" id="archivo" class="visually-hidden"
                               accept=".xlsx,.xls,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel">
                    </div>
                    <div class="invalid-feedback d-block d-none" id="archivo-error">Seleccione un archivo Excel.</div>
                </div>
                <div class="col-md-4 d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="bi bi-eye"></i> Previsualizar
                    </button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="btn-quitar-archivo">
                        Quitar archivo
                    </button>
                </div>
            </form>
        </div>
    </div>

    <div class="alert alert-warning small mb-4">
        <strong>C&oacute;mo se carga:</strong>
        <ul class="mb-0 mt-2">
            <li>La O/C se toma de <strong>Referencia Cliente</strong> (acepta <code>OC 2322-1139-AG26</code> o solo el c&oacute;digo).</li>
            <li>Las filas repetidas del mismo n&uacute;mero de env&iacute;o se unifican.</li>
            <li>Si una O/C tiene varios env&iacute;os, se usa el m&aacute;s reciente y se guardan todos los tracking.</li>
            <li>Si Correos no trae fecha de entrega, en env&iacute;os entregados se usa <strong>Fecha llegada</strong>.</li>
            <li>La <strong>comuna</strong> de la nota se completa con <strong>Comuna destino</strong> solo si en la cotizaci&oacute;n est&aacute; vac&iacute;a.</li>
            <li>Si <strong>Observaciones</strong> trae factura o gu&iacute;a y la nota no tiene <strong>Factura / gu&iacute;a</strong>, se completa ese dato.</li>
            <li>Solo se actualizan cotizaciones <strong>aceptadas</strong> de este sitio. Primero previsualice y luego confirme.</li>
            <li><strong>No se pisan despachos ya cargados:</strong> solo se completan los datos vac&iacute;os y el estado solo pasa de <em>en tr&aacute;nsito</em> a <strong>ENTREGADO</strong>. Puede subir el reporte de 15 d&iacute;as todas las veces que quiera.</li>
        </ul>
    </div>

    @if(isset($preview))
        @php
            $grupos = $preview['grupos'] ?? [];
            $ok = collect($grupos)->where('cruce', 'ok')->whereIn('accion', ['nuevo', 'completar'])->count();
            $nuevos = collect($grupos)->where('cruce', 'ok')->where('accion', 'nuevo')->count();
            $completar = collect($grupos)->where('cruce', 'ok')->where('accion', 'completar')->count();
            $sinCambios = collect($grupos)->where('cruce', 'ok')->where('accion', 'sin_cambios')->count();
            $noEnc = collect($grupos)->where('cruce', 'no_encontrada')->count();
            $amb = collect($grupos)->where('cruce', 'ambigua')->count();
            $noAce = collect($grupos)->where('cruce', 'no_aceptada')->count();
        @endphp
        <div class="card shadow-sm mb-4 border-primary">
            <div class="card-header bg-primary text-white fw-semibold">Previsualizaci&oacute;n</div>
            <div class="card-body">
                <div class="row g-2 mb-3 small">
                    <div class="col-md-3"><strong>Filas Excel:</strong> {{ $preview['filas'] }}</div>
                    <div class="col-md-3"><strong>Env&iacute;os &uacute;nicos:</strong> {{ $preview['envios'] }}</div>
                    <div class="col-md-3"><strong>O/C:</strong> {{ $preview['ocs'] }}</div>
                    <div class="col-md-3"><strong>Listas para actualizar:</strong> {{ $ok }}</div>
                </div>
                <p class="small mb-2">
                    Nuevas: {{ $nuevos }}
                    · Se completan: {{ $completar }}
                    · Ya cargadas sin cambios: {{ $sinCambios }}
                </p>
                @if($noEnc || $amb || $noAce)
                    <p class="small text-muted mb-3">
                        No encontradas: {{ $noEnc }}
                        · Ambiguas: {{ $amb }}
                        · No aceptadas: {{ $noAce }}
                    </p>
                @endif

                <div class="table-responsive mb-3">
                    <table class="table table-sm table-bordered align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>O/C</th>
                                <th>Cotizaci&oacute;n</th>
                                <th>Despacho actual</th>
                                <th>Tracking</th>
                                <th>Estado Correos</th>
                                <th>Estado cotiz</th>
                                <th>Salida</th>
                                <th>Entrega</th>
                                <th>Bultos</th>
                                <th>Factura / gu&iacute;a</th>
                                <th>Comuna</th>
                                <th>Cruce</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($grupos as $grupo)
                                @php
                                    $clase = match($grupo['cruce'] ?? '') {
                                        'ok' => ($grupo['accion'] ?? '') === 'sin_cambios' ? 'table-light text-muted' : '',
                                        'no_encontrada' => 'table-warning',
                                        default => 'table-danger',
                                    };
                                @endphp
                                <tr class="{{ $clase }}">
                                    <td class="text-nowrap">{{ $grupo['oc'] }}</td>
                                    <td>
                                        @if(!empty($grupo['nronota']))
                                            <a href="{{ route('admin.cotizaciones.edit', $grupo['nronota']) }}">#{{ $grupo['nronota'] }}</a>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="small">
                                        @if(!empty($grupo['despacho_actual']) || !empty($grupo['despacho_actual_estado']))
                                            {{ $grupo['despacho_actual'] ?: '—' }}
                                            @if(!empty($grupo['despacho_actual_estado']))
                                                <br><span class="text-muted">{{ $grupo['despacho_actual_estado'] }}</span>
                                            @endif
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="small">{{ $grupo['orden_envio'] }}</td>
                                    <td class="small">{{ $grupo['estado_correos'] }}</td>
                                    <td class="small">{{ $grupo['estado_entrega'] ?: '—' }}</td>
                                    <td class="text-nowrap">{{ !empty($grupo['fecha_salida']) ? \Illuminate\Support\Carbon::parse($grupo['fecha_salida'])->format('d/m/Y') : '—' }}</td>
                                    <td class="text-nowrap">{{ !empty($grupo['fecha_entrega_real']) ? \Illuminate\Support\Carbon::parse($grupo['fecha_entrega_real'])->format('d/m/Y') : '—' }}</td>
                                    <td>{{ $grupo['bultos'] ?? '—' }}</td>
                                    <td class="small">
                                        {{ !empty($grupo['factura_guia']) ? $grupo['factura_guia'] : '—' }}
                                        @if(!empty($grupo['factura_guia_actual']))
                                            <br><span class="text-muted">Nota: {{ $grupo['factura_guia_actual'] }}</span>
                                        @endif
                                    </td>
                                    <td class="small">
                                        {{ !empty($grupo['comuna']) ? $grupo['comuna'] : '—' }}
                                        @if(!empty($grupo['comuna_actual']))
                                            <br><span class="text-muted">Nota: {{ $grupo['comuna_actual'] }}</span>
                                        @endif
                                    </td>
                                    <td class="small">{{ $grupo['mensaje'] ?? '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <form action="{{ route('admin.cotizaciones.trazabilidad-correos.confirmar') }}" method="post" class="d-flex flex-wrap gap-2">
                    @csrf
                    <input type="hidden" name="previewToken" value="{{ $preview['token'] }}">
                    <button type="submit" class="btn btn-success btn-sm" @disabled($ok < 1)>
                        <i class="bi bi-check2-circle"></i> Confirmar carga
                    </button>
                    <a href="{{ route('admin.cotizaciones.trazabilidad-correos.index') }}" class="btn btn-outline-secondary btn-sm">Cancelar</a>
                </form>
            </div>
        </div>
    @endif
</div>
@endsection

@push('scripts')
<script>
(function () {
    var form = document.getElementById('form-trazabilidad-correos');
    var input = document.getElementById('archivo');
    var nombre = document.getElementById('archivo-nombre');
    var error = document.getElementById('archivo-error');
    var btnElegir = document.getElementById('btn-elegir-archivo');
    var btnQuitar = document.getElementById('btn-quitar-archivo');
    var vacio = 'Ning\u00fan archivo seleccionado';

    function mostrarNombre() {
        var tieneArchivo = !!(input.files && input.files[0]);
        nombre.value = tieneArchivo ? input.files[0].name : vacio;
        error.classList.toggle('d-none', tieneArchivo);
    }

    btnElegir.addEventListener('click', function () {
        input.click();
    });
    nombre.addEventListener('click', function () {
        input.click();
    });
    input.addEventListener('change', mostrarNombre);
    btnQuitar.addEventListener('click', function () {
        input.value = '';
        mostrarNombre();
        error.classList.add('d-none');
    });
    form.addEventListener('submit', function (event) {
        if (!(input.files && input.files[0])) {
            event.preventDefault();
            error.classList.remove('d-none');
        }
    });
})();
</script>
@endpush
