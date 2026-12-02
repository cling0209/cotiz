<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CotizacionListadoExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Filas locales del reporte OC/despachos para que el sitio par las una (admin).
 */
class DespachosOcApiController extends Controller
{
    public function __construct(
        protected CotizacionListadoExportService $exportService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $desde = trim((string) $request->query('fechadesde', ''));
        $hasta = trim((string) $request->query('fechahasta', ''));

        $filtros = [
            'fechadesde' => $desde !== '' ? $desde : null,
            'fechahasta' => $hasta !== '' ? $hasta : null,
        ];

        return response()->json([
            'resultado' => 'OK',
            'empresa' => $this->exportService->etiquetaEmpresaReportePublica(),
            'filas' => $this->exportService->filasDespachosOcLocal($filtros),
        ]);
    }
}
