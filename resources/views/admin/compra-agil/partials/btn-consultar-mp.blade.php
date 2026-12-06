{{-- Botón consulta individual MP. $forzar = seguimiento ya cerrado (fuera del masivo). --}}
@php
    $nronotaBtn = (int) ($nronota ?? 0);
    $forzarBtn = (bool) ($forzar ?? false);
@endphp
@if(!empty($apiConfigurada) && $nronotaBtn > 0)
    <button type="button"
        class="btn {{ $forzarBtn ? 'btn-outline-warning' : 'btn-outline-info' }} btn-sm btn-consultar-mp-individual"
        data-nronota="{{ $nronotaBtn }}"
        data-forzar="{{ $forzarBtn ? '1' : '0' }}"
        title="{{ $forzarBtn
            ? 'Forzar consulta a Mercado Público (el seguimiento ya está cerrado)'
            : 'Consultar estado en Mercado Público' }}">
        <i class="bi bi-cloud-download"></i>
        {{ $forzarBtn ? 'Forzar MP' : 'Consultar MP' }}
    </button>
@endif
