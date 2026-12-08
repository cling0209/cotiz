<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CotizacionListadoExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Filas locales de aceptadas sin despacho para que el sitio par las una (admin).
 */
class AceptadasSinDespachoApiController extends Controller
{
    public function __construct(
        protected CotizacionListadoExportService $exportService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $desde = trim((string) $request->query('fecha_desde', ''));
        $hasta = trim((string) $request->query('fecha_hasta', ''));
        $tipoFecha = trim((string) $request->query('tipo_fecha', ''));

        $filtros = [
            'fecha_desde' => $desde !== '' ? $desde : null,
            'fecha_hasta' => $hasta !== '' ? $hasta : null,
            'tipo_fecha' => $tipoFecha !== '' ? $tipoFecha : null,
        ];

        return response()->json([
            'resultado' => 'OK',
            'empresa' => $this->exportService->etiquetaEmpresaReportePublica(),
            'filas' => $this->exportService->filasAceptadasSinDespachoLocal($filtros),
        ]);
    }
}
