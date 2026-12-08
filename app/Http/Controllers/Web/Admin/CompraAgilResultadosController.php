<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Support\ListadoPorPagina;
use App\Services\CompraAgilComisionesService;
use App\Services\CompraAgilReporteExportService;
use App\Services\NotaListadoService;
use App\Services\NotaMpResultadosService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompraAgilResultadosController extends Controller
{
    public function __construct(
        protected NotaMpResultadosService $resultados,
        protected NotaListadoService $notaListado,
        protected CompraAgilReporteExportService $reporteExports,
        protected CompraAgilComisionesService $comisiones,
    ) {}

    public function index(Request $request): View
    {
        $corridaEnCurso = $this->resultados->corridaEnCurso();

        return view('admin.compra-agil.resultados', [
            'apiConfigurada' => $this->resultados->apiConfigurada(),
            'ultimaCorrida' => $this->resultados->ultimaCorrida(),
            'corridaEnCurso' => $corridaEnCurso,
            'estadoCorrida' => $this->resultados->estadoCorrida($corridaEnCurso),
            'novedades' => $this->resultados->novedadesRecientes(),
            'detalleCorrida' => $this->resultados->detalleUltimaCorrida(),
            'cerradasCount' => $this->resultados->contarCerradas(),
            'pendientesCount' => $this->resultados->contarNotasPendientesConsulta(),
            'pendientesSeguimientoCount' => $this->resultados->contarPendientesSeguimiento(),
            'segundoLlamadoCount' => $this->resultados->contarSegundoLlamado(),
            'todasCount' => $this->resultados->contarTodas(),
            'textoUltimoCatchUp' => $this->resultados->textoUltimoCatchUp(),
            'ultimoCatchUp' => $this->resultados->ultimoCatchUp(),
        ]);
    }

    public function resultado(Request $request): View
    {
        $ultimaCorrida = $this->resultados->ultimaCorrida();
        $porPagina = ListadoPorPagina::resolver($request, 'compra-agil-resultado-detalle');

        return view('admin.compra-agil.resultados-resultado', [
            'ultimaCorrida' => $ultimaCorrida,
            'detalleCorrida' => $this->resultados->detalleUltimaCorridaPaginado($porPagina),
            'apiConfigurada' => $this->resultados->apiConfigurada(),
        ]);
    }

    public function cerradas(Request $request): View
    {
        $filtros = $this->filtrosListadoSeguimiento($request);
        $porPagina = ListadoPorPagina::resolver($request);

        return view('admin.compra-agil.resultados-cerradas', [
            'cerradas' => $this->resultados->listadoCerradasPaginado($porPagina, $filtros),
            'filtros' => $filtros,
            'ejecutivosFiltro' => $this->ejecutivosFiltro(),
            'apiConfigurada' => $this->resultados->apiConfigurada(),
        ]);
    }

    public function pendientes(Request $request): View
    {
        $filtros = $this->filtrosListadoSeguimiento($request);
        $porPagina = ListadoPorPagina::resolver($request);

        return view('admin.compra-agil.resultados-pendientes', [
            'pendientes' => $this->resultados->listadoPendientesPaginado($porPagina, $filtros),
            'filtros' => $filtros,
            'ejecutivosFiltro' => $this->ejecutivosFiltro(),
            'apiConfigurada' => $this->resultados->apiConfigurada(),
            'corridaEnCurso' => $this->resultados->corridaEnCurso() !== null,
        ]);
    }

    public function segundoLlamado(Request $request): View
    {
        $filtros = $this->filtrosSegundoLlamadoUi($request);
        $porPagina = ListadoPorPagina::resolver($request, 'compra-agil-segundo-llamado');

        return view('admin.compra-agil.resultados-segundo-llamado', [
            'items' => $this->resultados->listadoPendientesPaginado($porPagina, $this->filtrosSegundoLlamado($filtros)),
            'filtros' => $filtros,
            'ejecutivosFiltro' => $this->ejecutivosFiltro(),
            'apiConfigurada' => $this->resultados->apiConfigurada(),
            'corridaEnCurso' => $this->resultados->corridaEnCurso() !== null,
        ]);
    }

    public function todas(Request $request): View
    {
        $filtros = $this->filtrosListadoSeguimiento($request);
        $porPagina = ListadoPorPagina::resolver($request, 'compra-agil-todas');

        return view('admin.compra-agil.resultados-todas', [
            'todas' => $this->resultados->listadoTodasPaginado($porPagina, $filtros),
            'filtros' => $filtros,
            'ejecutivosFiltro' => $this->ejecutivosFiltro(),
            'apiConfigurada' => $this->resultados->apiConfigurada(),
            'corridaEnCurso' => $this->resultados->corridaEnCurso() !== null,
        ]);
    }

    public function todasExportar(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $filtros = $this->filtrosListadoSeguimiento($request);
        $todas = $this->resultados->listadoTodasExportar($filtros);
        $filename = 'todas_compra_agil_'.now()->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($todas) {
            $out = fopen('php://output', 'w');
            fprintf($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Nota',
                'Copia',
                'Código CA',
                'Publicación',
                'Último cambio',
                'Cierre 1er llamado',
                'Cierre 2do llamado',
                'Estado convocatoria',
                'Cód. estado convocatoria',
                'Organismo',
                'Estado MP',
                'Seguimiento',
                'Prov. seleccionado',
                'RUT ganador',
                'Monto',
                'Ejecutivo',
                'Cliente',
                'Consultado',
                'Propio',
                'Orden compra',
            ], ';');
            foreach ($todas as $seg) {
                fputcsv($out, [
                    $seg->nronota,
                    $seg->nota?->correlativo ?? 1,
                    $seg->codigo_proceso,
                    $seg->fecha_publicacion?->format('d/m/Y H:i') ?? '',
                    $seg->fecha_ultimo_cambio?->format('d/m/Y H:i') ?? '',
                    $seg->fecha_cierre_primer_llamado?->format('d/m/Y H:i') ?? '',
                    $seg->fecha_cierre_segundo_llamado?->format('d/m/Y H:i') ?? '',
                    $seg->convocatoria_descripcion ?: '',
                    $seg->convocatoria_estado ?? '',
                    $seg->organismo,
                    $seg->estado_mp_glosa ?: $seg->estado_mp_codigo,
                    $seg->resultado_propio,
                    $seg->razon_social_ganador,
                    $seg->rut_ganador,
                    $seg->monto_total_ganador,
                    $this->resultados->nombreEjecutivoNota($seg),
                    $seg->nota?->empresa,
                    $seg->textoConsultado(''),
                    ! empty($seg->es_ganador_propio) ? 'Sí' : 'No',
                    $seg->valorOrdenCompraExport(),
                ], ';');
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function pendientesExportar(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $filtros = $this->filtrosListadoSeguimiento($request);
        $pendientes = $this->resultados->listadoPendientesExportar($filtros);
        $filename = 'pendientes_seguimiento_'.now()->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($pendientes) {
            $out = fopen('php://output', 'w');
            fprintf($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Nota',
                'Copia',
                'Código CA',
                'Publicación',
                'Último cambio',
                'Cierre 1er llamado',
                'Cierre 2do llamado',
                'Estado convocatoria',
                'Cód. estado convocatoria',
                'Organismo',
                'Estado MP',
                'Prov. seleccionado',
                'RUT ganador',
                'Monto',
                'Ejecutivo',
                'Cliente',
                'Consultado',
                'Propio',
                'Orden compra',
            ], ';');
            foreach ($pendientes as $seg) {
                fputcsv($out, [
                    $seg->nronota,
                    $seg->nota?->correlativo ?? 1,
                    $seg->codigo_proceso,
                    $seg->fecha_publicacion?->format('d/m/Y H:i') ?? '',
                    $seg->fecha_ultimo_cambio?->format('d/m/Y H:i') ?? '',
                    $seg->fecha_cierre_primer_llamado?->format('d/m/Y H:i') ?? '',
                    $seg->fecha_cierre_segundo_llamado?->format('d/m/Y H:i') ?? '',
                    $seg->convocatoria_descripcion ?: '',
                    $seg->convocatoria_estado ?? '',
                    $seg->organismo,
                    $seg->estado_mp_glosa ?: $seg->estado_mp_codigo,
                    $seg->razon_social_ganador,
                    $seg->rut_ganador,
                    $seg->monto_total_ganador,
                    $this->resultados->nombreEjecutivoNota($seg),
                    $seg->nota?->empresa,
                    $seg->textoConsultado(''),
                    ! empty($seg->es_ganador_propio) ? 'Sí' : 'No',
                    $seg->valorOrdenCompraExport(),
                ], ';');
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function segundoLlamadoExportar(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $filtros = $this->filtrosSegundoLlamado($this->filtrosSegundoLlamadoUi($request));
        $items = $this->resultados->listadoPendientesExportar($filtros);
        $filename = 'segundo_llamado_'.now()->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($items) {
            $out = fopen('php://output', 'w');
            fprintf($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Nota',
                'Copia',
                'Código CA',
                'Publicación',
                'Último cambio',
                'Cierre 1er llamado',
                'Cierre 2do llamado',
                'Estado convocatoria',
                'Cód. estado convocatoria',
                'Organismo',
                'Estado MP',
                'Prov. seleccionado',
                'RUT ganador',
                'Monto',
                'Ejecutivo',
                'Cliente',
                'Consultado',
                'Propio',
                'Orden compra',
            ], ';');
            foreach ($items as $seg) {
                fputcsv($out, [
                    $seg->nronota,
                    $seg->nota?->correlativo ?? 1,
                    $seg->codigo_proceso,
                    $seg->fecha_publicacion?->format('d/m/Y H:i') ?? '',
                    $seg->fecha_ultimo_cambio?->format('d/m/Y H:i') ?? '',
                    $seg->fecha_cierre_primer_llamado?->format('d/m/Y H:i') ?? '',
                    $seg->fecha_cierre_segundo_llamado?->format('d/m/Y H:i') ?? '',
                    $seg->convocatoria_descripcion ?: '',
                    $seg->convocatoria_estado ?? '',
                    $seg->organismo,
                    $seg->estado_mp_glosa ?: $seg->estado_mp_codigo,
                    $seg->razon_social_ganador,
                    $seg->rut_ganador,
                    $seg->monto_total_ganador,
                    $this->resultados->nombreEjecutivoNota($seg),
                    $seg->nota?->empresa,
                    $seg->textoConsultado(''),
                    ! empty($seg->es_ganador_propio) ? 'Sí' : 'No',
                    $seg->valorOrdenCompraExport(),
                ], ';');
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function consultarIndividual(Request $request, int $nronota): JsonResponse
    {
        if (! $this->resultados->apiConfigurada()) {
            return response()->json(['error' => 'Configure MERCADOPUBLICO_TICKET.'], 503);
        }

        $inicio = microtime(true);

        try {
            $resultado = $this->resultados->consultarNotaIndividual($nronota, (string) $request->user()->username);
        } catch (RuntimeException $e) {
            $msTotal = (int) round((microtime(true) - $inicio) * 1000);

            return response()->json([
                'error' => $e->getMessage(),
                'ms_total' => $msTotal,
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'resultado' => $resultado,
        ]);
    }

    public function cerradasExportar(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $filtros = $this->filtrosListadoSeguimiento($request);
        $cerradas = $this->resultados->listadoCerradasExportar($filtros);
        $filename = 'cerradas_compra_agil_'.now()->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($cerradas) {
            $out = fopen('php://output', 'w');
            fprintf($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Nota',
                'Copia',
                'Código CA',
                'Publicación',
                'Último cambio',
                'Cierre 1er llamado',
                'Cierre 2do llamado',
                'Estado convocatoria',
                'Cód. estado convocatoria',
                'Organismo',
                'Estado MP',
                'Seguimiento',
                'Prov. seleccionado',
                'RUT ganador',
                'Monto',
                'Ejecutivo',
                'Cliente',
                'Consultado',
                'Propio',
                'Orden compra',
            ], ';');
            foreach ($cerradas as $seg) {
                fputcsv($out, [
                    $seg->nronota,
                    $seg->nota?->correlativo ?? 1,
                    $seg->codigo_proceso,
                    $seg->fecha_publicacion?->format('d/m/Y H:i') ?? '',
                    $seg->fecha_ultimo_cambio?->format('d/m/Y H:i') ?? '',
                    $seg->fecha_cierre_primer_llamado?->format('d/m/Y H:i') ?? '',
                    $seg->fecha_cierre_segundo_llamado?->format('d/m/Y H:i') ?? '',
                    $seg->convocatoria_descripcion ?: '',
                    $seg->convocatoria_estado ?? '',
                    $seg->organismo,
                    $seg->estado_mp_glosa ?: $seg->estado_mp_codigo,
                    $seg->resultado_propio,
                    $seg->razon_social_ganador,
                    $seg->rut_ganador,
                    $seg->monto_total_ganador,
                    $this->resultados->nombreEjecutivoNota($seg),
                    $seg->nota?->empresa,
                    $seg->textoConsultado(''),
                    ! empty($seg->es_ganador_propio) ? 'Sí' : 'No',
                    $seg->valorOrdenCompraExport(),
                ], ';');
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function analisisPrecios(Request $request): View
    {
        $filtros = $request->only(['producto', 'nronota', 'codigo_proceso', 'proveedor', 'fecha_desde', 'fecha_hasta', 'precio_desde', 'precio_hasta', 'solo_ganador']);
        $porPagina = ListadoPorPagina::resolver($request, 'compra-agil-analisis-precios');

        if (! $request->has('solo_ganador') && ! $request->hasAny(['producto', 'nronota', 'codigo_proceso', 'proveedor', 'fecha_desde', 'fecha_hasta'])) {
            $filtros['solo_ganador'] = '1';
        }

        return view('admin.compra-agil.resultados-analisis-precios', [
            'lineas' => ! empty(array_filter(collect($filtros)->except('solo_ganador')->all()))
                ? $this->resultados->analisisPrecios($filtros, $porPagina)
                : null,
            'filtros' => $filtros,
        ]);
    }

    public function analisisPreciosExportar(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $filtros = $request->only(['producto', 'nronota', 'codigo_proceso', 'proveedor', 'fecha_desde', 'fecha_hasta', 'precio_desde', 'precio_hasta', 'solo_ganador']);
        $lineas = $this->resultados->analisisPreciosExportar($filtros);

        $filename = 'analisis_precios_' . now()->format('Ymd_His') . '.csv';
        $sistema = config('cotiz.sistema');

        return response()->streamDownload(function () use ($lineas, $sistema) {
            $out = fopen('php://output', 'w');
            fprintf($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Código', 'Producto', 'Descripción', 'P.Unitario', 'Cantidad', 'Total',
                'Nota', 'Código CA', 'Publicación', 'Organismo', 'Proveedor', 'RUT',
                'Prov. seleccionado', 'Propio', 'Dif.%', 'P.Unit. '.$sistema, 'Cant. '.$sistema, 'Total '.$sistema,
            ], ';');
            foreach ($lineas as $l) {
                $diffPct = '';
                if ($l->precio_propio !== null && $l->precio_unitario > 0) {
                    $diffPct = round(($l->precio_propio - $l->precio_unitario) / $l->precio_unitario * 100, 1);
                }
                fputcsv($out, [
                    $l->codigo_producto,
                    $l->nombre_producto,
                    $l->descripcion,
                    $l->precio_unitario,
                    $l->cantidad,
                    $l->monto_total,
                    $l->nronota,
                    $l->codigo_proceso,
                    $l->fecha_publicacion ? \Carbon\Carbon::parse($l->fecha_publicacion)->format('d/m/Y') : '',
                    $l->organismo,
                    $l->razon_social,
                    $l->rut_proveedor,
                    $l->proveedor_seleccionado ? 'Sí' : 'No',
                    $l->es_propio ? 'Sí' : 'No',
                    $diffPct,
                    $l->precio_propio,
                    $l->cantidad_propia !== null ? (int) $l->cantidad_propia : '',
                    $l->total_propio,
                ], ';');
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function reportes(): View
    {
        return view('admin.compra-agil.resultados-reportes');
    }

    public function comisiones(Request $request): View
    {
        $this->assertPuedeVerComisiones($request);

        $filtros = $this->filtrosComisiones($request);
        $porPagina = ListadoPorPagina::resolver($request, 'compra-agil-comisiones');

        return view('admin.compra-agil.resultados-comisiones', [
            'items' => $this->comisiones->listadoPaginado($porPagina, $filtros),
            'filtros' => $filtros,
            'ejecutivosFiltro' => $this->ejecutivosFiltro(),
            'pagoFijo' => $this->comisiones->pagoFijo(),
            'factorBase' => $this->comisiones->factorComisionBase(),
        ]);
    }

    public function comisionesExportarDetalle(Request $request): StreamedResponse
    {
        $this->assertPuedeVerComisiones($request);

        return $this->comisiones->exportarDetalle($this->filtrosComisiones($request));
    }

    public function comisionesExportarDetalleProductos(Request $request): StreamedResponse
    {
        $this->assertPuedeVerComisiones($request);

        return $this->comisiones->exportarDetalleProductos($this->filtrosComisiones($request));
    }

    public function comisionesExportarResumen(Request $request): StreamedResponse
    {
        $this->assertPuedeVerComisiones($request);

        return $this->comisiones->exportarResumen($this->filtrosComisiones($request));
    }

    public function productosGanadosGenerar(Request $request): JsonResponse
    {
        $filtros = $this->filtrosProductosGanados($request);

        $formato = strtolower(trim((string) $request->input('formato', 'resumen')));
        $type = $formato === 'detalle'
            ? CompraAgilReporteExportService::TYPE_PRODUCTOS_GANADOS_DETALLE
            : CompraAgilReporteExportService::TYPE_PRODUCTOS_GANADOS;

        try {
            $jobId = $this->reporteExports->encolar(
                $type,
                (int) $request->user()->id,
                $filtros,
            );
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'job_id' => $jobId,
            'estado' => $this->reporteExports->estadoParaPoll($jobId, (int) $request->user()->id),
        ]);
    }

    public function productosGanadosGenerarNota(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fecha_desde' => ['required', 'date'],
            'fecha_hasta' => ['required', 'date'],
            'ganador' => ['nullable', 'string', 'max:20'],
            'tipo_fecha' => ['nullable', 'string', 'max:20'],
            'numero_nota' => ['required', 'string', 'max:20'],
            'factor' => ['required'],
        ]);

        $filtros = $this->filtrosProductosGanados($request);
        $filtros['numero_nota'] = trim((string) $validated['numero_nota']);
        $filtros['factor'] = $validated['factor'];

        try {
            $jobId = $this->reporteExports->encolar(
                CompraAgilReporteExportService::TYPE_PRODUCTOS_GANADOS_NOTA_SOFTLAND,
                (int) $request->user()->id,
                $filtros,
            );
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'job_id' => $jobId,
            'estado' => $this->reporteExports->estadoParaPoll($jobId, (int) $request->user()->id),
        ]);
    }

    public function productosGanadosGenerarAltaSoftland(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fecha_desde' => ['required', 'date'],
            'fecha_hasta' => ['required', 'date'],
            'ganador' => ['nullable', 'string', 'max:20'],
            'tipo_fecha' => ['nullable', 'string', 'max:20'],
            'factor' => ['required'],
        ]);

        $filtros = $this->filtrosProductosGanados($request);
        $filtros['factor'] = $validated['factor'];

        try {
            $jobId = $this->reporteExports->encolar(
                CompraAgilReporteExportService::TYPE_PRODUCTOS_GANADOS_ALTA_SOFTLAND,
                (int) $request->user()->id,
                $filtros,
            );
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'job_id' => $jobId,
            'estado' => $this->reporteExports->estadoParaPoll($jobId, (int) $request->user()->id),
        ]);
    }

    public function aceptadasSinDespachoGenerar(Request $request): JsonResponse
    {
        $request->validate([
            'fecha_desde' => ['required', 'date'],
            'fecha_hasta' => ['required', 'date'],
            'tipo_fecha' => ['nullable', 'string', 'max:20'],
        ]);

        $filtros = $this->filtrosProductosGanados($request);

        try {
            $jobId = $this->reporteExports->encolar(
                CompraAgilReporteExportService::TYPE_ACEPTADAS_SIN_DESPACHO,
                (int) $request->user()->id,
                $filtros,
            );
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'job_id' => $jobId,
            'estado' => $this->reporteExports->estadoParaPoll($jobId, (int) $request->user()->id),
        ]);
    }

    public function matchAgileMaestroGenerar(Request $request): JsonResponse
    {
        try {
            $jobId = $this->reporteExports->encolar(
                CompraAgilReporteExportService::TYPE_MATCH_AGILE_MAESTRO,
                (int) $request->user()->id,
                [],
            );
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'job_id' => $jobId,
            'estado' => $this->reporteExports->estadoParaPoll($jobId, (int) $request->user()->id),
        ]);
    }

    public function reporteExportEstado(Request $request, string $jobId): JsonResponse
    {
        try {
            return response()->json(
                $this->reporteExports->estadoParaPoll($jobId, (int) $request->user()->id),
            );
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }
    }

    public function reporteExportDescargar(Request $request, string $jobId): BinaryFileResponse
    {
        try {
            $download = $this->reporteExports->resolveDownload((int) $request->user()->id, $jobId);
        } catch (RuntimeException $e) {
            abort(404, $e->getMessage());
        }

        // deleteFileAfterSend basta para el CSV; no borrar el dir en terminating
        // (en tests Feature el terminating corre antes de poder leer el archivo).
        $response = response()->download(
            $download['path'],
            $download['filename'],
            ['Content-Type' => 'text/csv; charset=Windows-1252'],
        )->deleteFileAfterSend(true);

        $this->reporteExports->forget($jobId);

        return $response;
    }

    public function iniciar(Request $request): JsonResponse
    {
        if (! $this->resultados->apiConfigurada()) {
            return response()->json(['error' => 'Configure MERCADOPUBLICO_TICKET.'], 503);
        }

        $enCurso = $this->resultados->corridaEnCurso();
        if ($enCurso !== null) {
            return response()->json([
                'error' => 'Ya hay una consulta en curso. Espere a que finalice o vuelva a esta pantalla para ver el progreso.',
                'estado' => $this->resultados->estadoCorrida($enCurso),
            ], 409);
        }

        try {
            $this->resultados->encolarCorrida((string) $request->user()->username);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'estado' => $this->resultados->estadoCorrida(),
        ]);
    }

    public function estado(Request $request): JsonResponse
    {
        return response()->json($this->resultados->estadoCorrida());
    }

    public function cancelar(Request $request): JsonResponse
    {
        try {
            $this->resultados->cancelarCorridaEnCurso((string) $request->user()->username);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'estado' => $this->resultados->estadoCorrida(),
        ]);
    }

    public function detalle(int $nronota): JsonResponse
    {
        try {
            $detalle = $this->resultados->detalleNota($nronota);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }

        $seg = $detalle['seguimiento'];

        return response()->json([
            'seguimiento' => [
                'nronota' => $seg->nronota,
                'codigo_proceso' => $seg->codigo_proceso,
                'estado_mp_codigo' => $seg->estado_mp_codigo,
                'estado_mp_glosa' => $seg->estado_mp_glosa,
                'organismo' => $seg->organismo,
                'rut_ganador' => $seg->rut_ganador,
                'razon_social_ganador' => $seg->razon_social_ganador,
                'resultado_propio' => $seg->resultado_propio,
                'finalizado' => $seg->finalizado,
                'monto_total_ganador' => $seg->monto_total_ganador,
                'id_orden_compra' => $seg->id_orden_compra,
                'ocompra' => $seg->ocompraEfectiva() ?: null,
                ...$seg->ordenCompraParaJson(),
                'es_ganador_grupo' => $seg->esGanadorGrupo(),
                'es_ganador_propio' => $seg->esGanadorPropio(),
                'fecha_publicacion' => $seg->fecha_publicacion?->toIso8601String(),
                'fecha_cierre' => $seg->fecha_cierre?->toIso8601String(),
                'fecha_ultimo_cambio' => $seg->fecha_ultimo_cambio?->toIso8601String(),
                'fecha_cancelacion' => $seg->fecha_cancelacion?->toIso8601String(),
                'convocatoria_estado' => $seg->convocatoria_estado,
                'convocatoria_descripcion' => $seg->convocatoria_descripcion,
                'fecha_cierre_primer_llamado' => $seg->fecha_cierre_primer_llamado?->toIso8601String(),
                'fecha_cierre_segundo_llamado' => $seg->fecha_cierre_segundo_llamado?->toIso8601String(),
            ],
            'ofertas' => $detalle['ofertas']->map(fn ($o) => [
                'id' => $o->id,
                'rut_proveedor' => $o->rut_proveedor,
                'razon_social' => $o->razon_social,
                'proveedor_seleccionado' => $o->proveedor_seleccionado,
                'monto_total' => $o->monto_total,
                'es_propio' => $o->es_propio,
                'inadmisible' => $o->inadmisible,
                'lineas' => $o->lineas->map(fn ($l) => [
                    'codigo_producto' => $l->codigo_producto ?: null,
                    'descripcion' => $l->descripcion ?: $l->nombre_producto,
                    'cantidad' => $l->cantidad,
                    'precio_unitario' => $l->precio_unitario,
                    'monto_total' => $l->monto_total,
                ]),
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function filtrosListadoSeguimiento(Request $request): array
    {
        return $request->only([
            'nronota', 'codigo_proceso', 'organismo', 'proveedor', 'usuario',
            'fecha_desde', 'fecha_hasta', 'cambio_desde', 'cambio_hasta',
            'seguimiento', 'estado_mp', 'convocatoria',
            'sort', 'dir',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function filtrosProductosGanados(Request $request): array
    {
        $filtros = $request->only(['fecha_desde', 'fecha_hasta', 'ganador', 'tipo_fecha']);
        if (! $request->has('ganador')) {
            $filtros['ganador'] = 'todos';
        }
        if (! $request->filled('tipo_fecha')) {
            $filtros['tipo_fecha'] = 'cierre';
        }

        return $filtros;
    }

    /**
     * @return array<string, mixed>
     */
    private function filtrosComisiones(Request $request): array
    {
        $filtros = $request->only([
            'nronota', 'codigo_proceso', 'usuario',
            'fecha_envio_desde', 'fecha_envio_hasta',
            'fecha_creacion_desde', 'fecha_creacion_hasta',
            'sort', 'dir',
        ]);

        if (empty($filtros['sort'])) {
            $filtros['sort'] = 'nronota';
        }
        if (empty($filtros['dir'])) {
            $filtros['dir'] = 'desc';
        }

        return $filtros;
    }

    private function assertPuedeVerComisiones(Request $request): void
    {
        if (! $request->user()?->canAccessCompraAgilComisiones()) {
            abort(403, 'Acceso restringido a administradores y superadministradores.');
        }
    }

    /**
     * Filtros libres de la UI de segundo llamado (sin forzar estado/convocatoria).
     *
     * @return array<string, mixed>
     */
    private function filtrosSegundoLlamadoUi(Request $request): array
    {
        return $request->only([
            'nronota', 'codigo_proceso', 'organismo', 'proveedor', 'usuario',
            'fecha_desde', 'fecha_hasta', 'cambio_desde', 'cambio_hasta',
            'sort', 'dir',
        ]);
    }

    /**
     * @return Collection<int, \App\Models\User>
     */
    private function ejecutivosFiltro(): Collection
    {
        return $this->notaListado->usuariosParaFiltroEjecutivo();
    }

    /**
     * Filtros de consulta con criterios fijos de segundo llamado.
     *
     * @param  array<string, mixed>  $filtros
     * @return array<string, mixed>
     */
    private function filtrosSegundoLlamado(array $filtros): array
    {
        return array_merge($filtros, [
            'estado_mp' => 'publicada',
            'convocatoria' => 'Segundo llamado',
        ]);
    }
}
