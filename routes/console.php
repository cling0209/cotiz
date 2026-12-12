<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$tz = config('app.timezone', 'America/Santiago');

// Consulta MP marcada "running" sin job: reanudar o cerrar sin esperar a que alguien abra la pantalla.
Schedule::call(function () {
    app(\App\Services\NotaMpResultadosService::class)->reanudarConsultasColgadas();
})
    ->everyFiveMinutes()
    ->name('reanudar-consultas-mp-colgadas')
    ->withoutOverlapping(4);

// Reintento periódico de sync al par solo como red de seguridad (no mientras corre el pipeline).
Schedule::command('oportunidad:sync-encontradas-par')
    ->everyThirtyMinutes()
    ->timezone($tz)
    ->withoutOverlapping(10)
    ->runInBackground();

if (config('cotiz.mercadopublico.resultados_schedule_habilitado', true)) {
    $horas = collect(explode(',', (string) config('cotiz.mercadopublico.resultados_schedule_hours', '10,19')))
        ->map(fn ($h) => (int) trim((string) $h))
        ->filter(fn ($h) => $h >= 0 && $h <= 23)
        ->unique()
        ->sort()
        ->values();

    if ($horas->isNotEmpty()) {
        $cronHoras = $horas->implode(',');
        $esAnalisisAdmin = (bool) config('cotiz.mercadopublico.analisis_admin_habilitado', false);

        if ($esAnalisisAdmin) {
            // Pipeline: buscar → vincular → sync → adjuntos → cambios de estado.
            // Si cambios de estado sigue corriendo al disparar el ciclo, se cancela y se parte del paso 1.
            Schedule::command('oportunidad:buscar')
                ->cron('0 '.$cronHoras.' * * *')
                ->timezone($tz)
                ->withoutOverlapping(120)
                ->runInBackground();

            // Red de seguridad: si el pipeline no llegó a resultados (purge zombie, cola colgada),
            // encola la consulta masiva media hora después del slot.
            Schedule::command('compra-agil:consultar-resultados --catch-up')
                ->cron('30 '.$cronHoras.' * * *')
                ->timezone($tz)
                ->withoutOverlapping(120)
                ->runInBackground();
        } else {
            Schedule::command('compra-agil:consultar-resultados')
                ->cron('0 '.$cronHoras.' * * *')
                ->timezone($tz)
                ->withoutOverlapping(120)
                ->runInBackground();
        }

        Schedule::command('producto-mp:buscar')
            ->cron('15 '.$cronHoras.' * * *')
            ->timezone($tz)
            ->withoutOverlapping(120)
            ->runInBackground();
    }
}

// Perfiles automáticos de organismos: solo en sitio con MERCADOPUBLICO_ANALISIS_ADMIN=true (el comando no-op si está off).
Schedule::command('organismo:analizar-perfiles')
    ->weeklyOn(0, '6:00')
    ->timezone($tz)
    ->withoutOverlapping(120)
    ->runInBackground();

// Fotos de referencias de Mercado Libre en R2: se conservan MERCADOLIBRE_IMAGENES_MESES meses.
Schedule::command('mercadolibre:limpiar-imagenes')
    ->monthlyOn(1, '4:30')
    ->timezone($tz)
    ->withoutOverlapping(60)
    ->runInBackground();

// Rellenar región faltante en notas (prioriza las con OC). Romulo/Reicol en minutos distintos para no pelear cuota MP.
if (config('cotiz.mercadopublico.regiones_backfill_schedule', true)) {
    $sistema = mb_strtolower((string) config('cotiz.sistema', ''));
    $minutoBackfill = str_contains($sistema, 'reicol') ? 25 : 55;
    $limit = (int) config('cotiz.mercadopublico.regiones_backfill_limit', 25);
    $delayMs = (int) config('cotiz.mercadopublico.regiones_backfill_delay_ms', 1500);

    Schedule::command(sprintf(
        'compra-agil:backfill-regiones --solo-con-oc --limit=%d --delay-ms=%d',
        max(1, $limit),
        max(0, $delayMs),
    ))
        ->cron($minutoBackfill.' */2 * * *')
        ->timezone($tz)
        ->withoutOverlapping(45)
        ->runInBackground();
}
