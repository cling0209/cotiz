<?php

namespace App\Jobs;

use App\Models\OportunidadVinculoCorrida;
use App\Services\OportunidadVinculoService;
use App\Support\RenderKeepAlive;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sync al par y el resto del pipeline, fuera del job de vinculación (timeout 180s)
 * y fuera del request que detecta un paso colgado.
 */
class ProcessOportunidadPipelineTrasVinculoJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    public int $maxExceptions = 1;

    public function __construct(
        public int $corridaId,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('oportunidad-pipeline-tras-vinculo-'.$this->corridaId))
                ->releaseAfter(60)
                ->expireAfter(3600),
        ];
    }

    public function handle(OportunidadVinculoService $vinculos): void
    {
        RenderKeepAlive::pingIfDue();

        $corrida = OportunidadVinculoCorrida::query()->find($this->corridaId);
        if ($corrida === null) {
            return;
        }

        $vinculos->continuarTrasCierreVinculo($corrida);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('ProcessOportunidadPipelineTrasVinculoJob failed', [
            'corrida_id' => $this->corridaId,
            'message' => $exception?->getMessage(),
        ]);
    }
}
