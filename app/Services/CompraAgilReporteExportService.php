<?php

namespace App\Services;

use App\Support\RenderKeepAlive;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompraAgilReporteExportService
{
    public const TYPE_PRODUCTOS_GANADOS = 'productos_ganados';

    public const TYPE_PRODUCTOS_GANADOS_DETALLE = 'productos_ganados_detalle';

    public const TYPE_PRODUCTOS_GANADOS_NOTA_SOFTLAND = 'productos_ganados_nota_softland';

    public const TYPE_PRODUCTOS_GANADOS_ALTA_SOFTLAND = 'productos_ganados_alta_softland';

    public const TYPE_MATCH_AGILE_MAESTRO = 'match_agile_maestro';

    public const TYPE_ACEPTADAS_SIN_DESPACHO = 'aceptadas_sin_despacho';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const TTL_SECONDS = 3600;

    public function __construct(
        protected NotaMpResultadosService $resultados,
        protected ProductosGanadosNotaSoftlandService $notaSoftlandProductos,
        protected CotizacionListadoExportService $cotizacionListadoExport,
    ) {}

    /**
     * @param  array<string, mixed>  $filtros
     */
    public function encolar(string $type, int $userId, array $filtros): string
    {
        $this->assertSupportedType($type);
        if ($type !== self::TYPE_MATCH_AGILE_MAESTRO) {
            $this->validarFiltrosProductosGanados($type, $filtros);
        }

        $jobId = (string) Str::uuid();
        $filename = $this->buildFilename($type, $filtros);

        $this->write($jobId, [
            'job_id' => $jobId,
            'user_id' => $userId,
            'type' => $type,
            'filtros' => $filtros,
            'status' => self::STATUS_QUEUED,
            'percent' => 0,
            'detail' => 'En cola…',
            'filename' => $filename,
            'file_path' => null,
            'error' => null,
            'updated_at' => now()->toIso8601String(),
        ]);

        // Generación inline en la misma petición: evita cola database y afterResponse (poco fiable en Render).
        $this->run($jobId);

        return $jobId;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function read(string $jobId): ?array
    {
        $payload = cache()->get($this->cacheKey($jobId));

        return is_array($payload) ? $payload : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function estadoParaPoll(string $jobId, int $userId): array
    {
        $payload = $this->read($jobId);
        if ($payload === null) {
            throw new RuntimeException('Exportación no encontrada o expirada.');
        }

        if ((int) ($payload['user_id'] ?? 0) !== $userId) {
            throw new RuntimeException('No autorizado.');
        }

        $status = (string) ($payload['status'] ?? self::STATUS_QUEUED);
        $percent = (int) ($payload['percent'] ?? 0);

        return [
            'job_id' => $jobId,
            'status' => $status,
            'percent' => $percent,
            'detail' => (string) ($payload['detail'] ?? ''),
            'filename' => (string) ($payload['filename'] ?? ''),
            'error' => $payload['error'] ?? null,
            'download_url' => $status === self::STATUS_COMPLETED
                ? route('admin.compra-agil.resultados.reportes.exportaciones.descargar', ['jobId' => $jobId])
                : null,
            'row_count' => (int) ($payload['row_count'] ?? 0),
            'updated_at' => $payload['updated_at'] ?? null,
        ];
    }

    public function run(string $jobId): void
    {
        RenderKeepAlive::pingIfDue();

        $payload = $this->read($jobId);
        if ($payload === null) {
            return;
        }

        $type = (string) ($payload['type'] ?? '');
        $filtros = is_array($payload['filtros'] ?? null) ? $payload['filtros'] : [];

        try {
            $this->patch($jobId, [
                'status' => self::STATUS_PROCESSING,
                'percent' => 10,
                'detail' => 'Consultando datos…',
            ]);

            $directory = $this->jobDirectory($jobId);
            File::ensureDirectoryExists($directory);

            $path = $directory.'/'.(string) ($payload['filename'] ?? 'reporte.csv');

            $rowCount = 0;
            if ($type === self::TYPE_PRODUCTOS_GANADOS) {
                $rowCount = $this->generarCsvProductosGanados($jobId, $path, $filtros);
            } elseif ($type === self::TYPE_PRODUCTOS_GANADOS_DETALLE) {
                $rowCount = $this->generarCsvProductosGanadosDetalle($jobId, $path, $filtros);
            } elseif ($type === self::TYPE_PRODUCTOS_GANADOS_NOTA_SOFTLAND) {
                $rowCount = $this->generarTxtNotaSoftland($jobId, $path, $filtros);
            } elseif ($type === self::TYPE_PRODUCTOS_GANADOS_ALTA_SOFTLAND) {
                $rowCount = $this->generarTxtAltaProductosSoftland($jobId, $path, $filtros);
            } elseif ($type === self::TYPE_MATCH_AGILE_MAESTRO) {
                $rowCount = $this->generarCsvMatchAgileMaestro($jobId, $path, $filtros);
            } elseif ($type === self::TYPE_ACEPTADAS_SIN_DESPACHO) {
                $rowCount = $this->generarCsvAceptadasSinDespacho($jobId, $path, $filtros);
            } else {
                throw new RuntimeException('Tipo de reporte no soportado.');
            }

            $this->patch($jobId, [
                'status' => self::STATUS_COMPLETED,
                'percent' => 100,
                'detail' => $rowCount > 0
                    ? 'Listo para descargar.'
                    : 'Listo (sin filas para los filtros aplicados).',
                'file_path' => $path,
                'row_count' => $rowCount,
                'error' => null,
            ]);
        } catch (\Throwable $e) {
            $this->patch($jobId, [
                'status' => self::STATUS_FAILED,
                'percent' => 100,
                'detail' => 'Error al generar el reporte.',
                'error' => $e->getMessage(),
            ]);

            $this->cleanupFiles($jobId);

            throw $e;
        }
    }

    /**
     * @return array{path: string, filename: string}
     */
    public function resolveDownload(int $userId, string $jobId): array
    {
        $payload = $this->read($jobId);
        if ($payload === null) {
            throw new RuntimeException('Exportación no encontrada o ya descargada.');
        }

        if ((int) ($payload['user_id'] ?? 0) !== $userId) {
            throw new RuntimeException('No autorizado.');
        }

        if (($payload['status'] ?? '') !== self::STATUS_COMPLETED) {
            throw new RuntimeException('El reporte aún no está listo.');
        }

        $path = (string) ($payload['file_path'] ?? '');
        if ($path === '' || ! is_file($path)) {
            throw new RuntimeException('Archivo no disponible.');
        }

        return [
            'path' => $path,
            'filename' => (string) ($payload['filename'] ?? basename($path)),
        ];
    }

    public function forget(string $jobId): void
    {
        cache()->forget($this->cacheKey($jobId));
    }

    public function cleanupDirectory(string $jobId): void
    {
        $this->cleanupFiles($jobId);
    }

    /**
     * Descarga directa del CSV (sin cola ni polling).
     *
     * @param  array<string, mixed>  $filtros
     */
    public function streamProductosGanados(string $type, array $filtros): StreamedResponse
    {
        $this->assertSupportedType($type);
        $this->validarFiltrosProductosGanados($type, $filtros);

        $filename = $this->buildFilename($type);

        return response()->streamDownload(function () use ($type, $filtros): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                throw new RuntimeException('No se pudo crear el archivo CSV.');
            }

            if ($type === self::TYPE_PRODUCTOS_GANADOS) {
                $this->escribirCsvProductosGanadosResumen($out, $filtros);
            } elseif ($type === self::TYPE_PRODUCTOS_GANADOS_DETALLE) {
                $this->escribirCsvProductosGanadosDetalle($out, $filtros);
            } else {
                $this->escribirCsvMatchAgileMaestro($out);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=Windows-1252',
        ]);
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    private function generarCsvProductosGanados(string $jobId, string $path, array $filtros): int
    {
        $this->patch($jobId, [
            'percent' => 35,
            'detail' => 'Agregando productos del proveedor seleccionado…',
        ]);

        $out = fopen($path, 'w');
        if ($out === false) {
            throw new RuntimeException('No se pudo crear el archivo CSV.');
        }

        $total = $this->escribirCsvProductosGanadosResumen($out, $filtros, $jobId);
        fclose($out);

        return $total;
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    private function generarCsvProductosGanadosDetalle(string $jobId, string $path, array $filtros): int
    {
        $this->patch($jobId, [
            'percent' => 35,
            'detail' => 'Consultando detalle de cotizaciones…',
        ]);

        $out = fopen($path, 'w');
        if ($out === false) {
            throw new RuntimeException('No se pudo crear el archivo CSV.');
        }

        $total = $this->escribirCsvProductosGanadosDetalle($out, $filtros, $jobId);
        fclose($out);

        return $total;
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $filtros
     */
    private function escribirCsvProductosGanadosResumen($out, array $filtros, ?string $jobId = null): int
    {
        $filas = $this->resultados->productosGanadosExportar($filtros);
        $total = $filas->count();

        if ($jobId !== null) {
            $this->patch($jobId, [
                'percent' => 55,
                'detail' => $total > 0
                    ? sprintf('Escribiendo CSV (%s filas)…', number_format($total, 0, '', '.'))
                    : 'Escribiendo CSV…',
            ]);
        }

        $this->escribirPrefijoExcelCsv($out);
        $this->escribirFilaCsvExcel($out, [
            'Código producto',
            'Producto',
            'Proveedor seleccionado',
            'Cantidad acumulada',
            'Monto venta acumulado',
        ]);

        $written = 0;
        foreach ($filas as $f) {
            $this->escribirFilaCsvExcel($out, [
                $f->codigo_producto,
                $f->nombre_producto,
                $f->proveedor_seleccionado,
                $f->cantidad_acumulada,
                $f->monto_venta_acumulado,
            ]);
            $written++;
            if ($jobId !== null && $total > 0 && ($written % 50 === 0 || $written === $total)) {
                $percent = 55 + (int) round(($written / $total) * 40);
                $this->patch($jobId, [
                    'percent' => min(95, $percent),
                    'detail' => sprintf('Escribiendo CSV (%s / %s)…', number_format($written, 0, '', '.'), number_format($total, 0, '', '.')),
                ]);
            }
        }

        return $total;
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $filtros
     */
    private function escribirCsvProductosGanadosDetalle($out, array $filtros, ?string $jobId = null): int
    {
        $filas = $this->resultados->productosGanadosDetalleExportar($filtros);
        $total = $filas->count();

        if ($jobId !== null) {
            $this->patch($jobId, [
                'percent' => 55,
                'detail' => $total > 0
                    ? sprintf('Escribiendo CSV detalle (%s filas)…', number_format($total, 0, '', '.'))
                    : 'Escribiendo CSV…',
            ]);
        }

        $this->escribirPrefijoExcelCsv($out);
        $this->escribirFilaCsvExcel($out, [
            'Número nota',
            'Número cotización',
            'Orden de compra',
            'Código producto',
            'Producto',
            'Producto Agile (MP)',
            'Proveedor seleccionado',
            'Cantidad',
            'Valor',
            'Total',
        ]);

        $written = 0;
        foreach ($filas as $f) {
            $this->escribirFilaCsvExcel($out, [
                $f->nronota,
                $f->numero_cotizacion,
                $f->orden_compra ?? '',
                $f->codigo_producto,
                $f->nombre_producto,
                $f->nombre_producto_agile ?? '',
                $f->proveedor_seleccionado,
                $f->cantidad,
                $f->valor,
                $f->total,
            ]);
            $written++;
            if ($jobId !== null && $total > 0 && ($written % 50 === 0 || $written === $total)) {
                $percent = 55 + (int) round(($written / $total) * 40);
                $this->patch($jobId, [
                    'percent' => min(95, $percent),
                    'detail' => sprintf('Escribiendo CSV (%s / %s)…', number_format($written, 0, '', '.'), number_format($total, 0, '', '.')),
                ]);
            }
        }

        return $total;
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    private function generarCsvMatchAgileMaestro(string $jobId, string $path, array $filtros): int
    {
        $this->patch($jobId, [
            'percent' => 35,
            'detail' => 'Consultando agilemaeprod…',
        ]);

        $out = fopen($path, 'w');
        if ($out === false) {
            throw new RuntimeException('No se pudo crear el archivo CSV.');
        }

        $total = $this->escribirCsvMatchAgileMaestro($out, $jobId);
        fclose($out);

        return $total;
    }

    /**
     * @param  resource  $out
     */
    private function escribirCsvMatchAgileMaestro($out, ?string $jobId = null): int
    {
        $filas = $this->resultados->matchAgileMaestroExportar();
        $total = $filas->count();

        if ($jobId !== null) {
            $this->patch($jobId, [
                'percent' => 55,
                'detail' => $total > 0
                    ? sprintf('Escribiendo CSV (%s filas)…', number_format($total, 0, '', '.'))
                    : 'Escribiendo CSV…',
            ]);
        }

        $this->escribirPrefijoExcelCsv($out);
        $this->escribirFilaCsvExcel($out, [
            'Código producto maestro',
            'Descripción maestro',
            'Producto Agile (MP)',
        ]);

        $written = 0;
        foreach ($filas as $f) {
            $this->escribirFilaCsvExcel($out, [
                $f->prod_item ?? '',
                $f->prod_descripcion_maestro ?? '',
                $f->prod_descripcion_agile,
            ]);
            $written++;
            if ($jobId !== null && $total > 0 && ($written % 200 === 0 || $written === $total)) {
                $percent = 55 + (int) round(($written / $total) * 40);
                $this->patch($jobId, [
                    'percent' => min(95, $percent),
                    'detail' => sprintf('Escribiendo CSV (%s / %s)…', number_format($written, 0, '', '.'), number_format($total, 0, '', '.')),
                ]);
            }
        }

        return $total;
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    /**
     * @param  array<string, mixed>  $filtros
     */
    private function generarTxtNotaSoftland(string $jobId, string $path, array $filtros): int
    {
        $this->patch($jobId, [
            'percent' => 40,
            'detail' => 'Armando nota Softland…',
        ]);

        $lineas = $this->notaSoftlandProductos->escribirArchivo(
            $path,
            $filtros,
            (string) ($filtros['numero_nota'] ?? ''),
            $filtros['factor'] ?? null,
        );

        $this->patch($jobId, [
            'percent' => 95,
            'detail' => $lineas > 0
                ? sprintf('Escribiendo TXT (%s líneas)…', number_format($lineas, 0, '', '.'))
                : 'Sin líneas exportables…',
        ]);

        return $lineas;
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    private function generarTxtAltaProductosSoftland(string $jobId, string $path, array $filtros): int
    {
        $this->patch($jobId, [
            'percent' => 40,
            'detail' => 'Armando alta Softland de productos…',
        ]);

        $lineas = $this->notaSoftlandProductos->escribirArchivoAltaProductos(
            $path,
            $filtros,
            $filtros['factor'] ?? null,
        );

        $this->patch($jobId, [
            'percent' => 95,
            'detail' => $lineas > 0
                ? sprintf('Escribiendo TXT productos (%s líneas)…', number_format($lineas, 0, '', '.'))
                : 'Sin líneas exportables…',
        ]);

        return $lineas;
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    private function generarCsvAceptadasSinDespacho(string $jobId, string $path, array $filtros): int
    {
        $this->patch($jobId, [
            'percent' => 35,
            'detail' => 'Consultando Reicol y Rómulo (aceptadas sin despacho)…',
        ]);

        $out = fopen($path, 'w');
        if ($out === false) {
            throw new RuntimeException('No se pudo crear el archivo CSV.');
        }

        $total = $this->cotizacionListadoExport->escribirCsvAceptadasSinDespacho($out, $filtros);
        fclose($out);

        $this->patch($jobId, [
            'percent' => 90,
            'detail' => $total > 0
                ? sprintf('Escribiendo CSV (%s filas)…', number_format($total, 0, '', '.'))
                : 'Sin filas para los filtros…',
        ]);

        return $total;
    }

    private function validarFiltrosProductosGanados(string $type, array $filtros): void
    {
        if (! in_array($type, [
            self::TYPE_PRODUCTOS_GANADOS,
            self::TYPE_PRODUCTOS_GANADOS_DETALLE,
            self::TYPE_PRODUCTOS_GANADOS_NOTA_SOFTLAND,
            self::TYPE_PRODUCTOS_GANADOS_ALTA_SOFTLAND,
            self::TYPE_ACEPTADAS_SIN_DESPACHO,
        ], true)) {
            return;
        }

        if (empty($filtros['fecha_desde']) || empty($filtros['fecha_hasta'])) {
            throw new RuntimeException('Indique fecha desde y hasta.');
        }

        $tipoFecha = strtolower(trim((string) ($filtros['tipo_fecha'] ?? 'cierre')));
        if (! in_array($tipoFecha, ['publicacion', 'cierre', 'fecha_oc'], true)) {
            throw new RuntimeException('Tipo de fecha inválido.');
        }

        if ($type === self::TYPE_PRODUCTOS_GANADOS_NOTA_SOFTLAND) {
            $numero = trim((string) ($filtros['numero_nota'] ?? ''));
            if ($numero === '' || ! preg_match('/^\d{1,20}$/', $numero)) {
                throw new RuntimeException('Ingrese un número de nota Softland válido (solo dígitos).');
            }
            if (! array_key_exists('factor', $filtros) || trim((string) $filtros['factor']) === '') {
                throw new RuntimeException('Ingrese el factor (ej.: 1,05).');
            }
        }

        if ($type === self::TYPE_PRODUCTOS_GANADOS_ALTA_SOFTLAND) {
            if (! array_key_exists('factor', $filtros) || trim((string) $filtros['factor']) === '') {
                throw new RuntimeException('Ingrese el factor (ej.: 1,05).');
            }
        }
    }

    /**
     * Pista de separador para que Excel (doble clic) use ";".
     * El cuerpo va en Windows-1252 (ver escribirFilaCsvExcel): con sep=;
     * Excel suele ignorar el BOM UTF-8 y leer como ANSI, lo que rompe acentos.
     *
     * @param  resource  $out
     */
    private function escribirPrefijoExcelCsv($out): void
    {
        fwrite($out, "sep=;\r\n");
    }

    /**
     * @param  resource  $out
     * @param  list<mixed>  $campos
     */
    private function escribirFilaCsvExcel($out, array $campos): void
    {
        fputcsv($out, array_map(fn ($valor) => $this->aWindows1252($valor), $campos), ';');
    }

    private function aWindows1252(mixed $valor): string
    {
        $texto = (string) $valor;
        if ($texto === '') {
            return '';
        }

        $ansi = @mb_convert_encoding($texto, 'Windows-1252', 'UTF-8');

        return $ansi !== false ? $ansi : $texto;
    }

    private function assertSupportedType(string $type): void
    {
        if (! in_array($type, [
            self::TYPE_PRODUCTOS_GANADOS,
            self::TYPE_PRODUCTOS_GANADOS_DETALLE,
            self::TYPE_PRODUCTOS_GANADOS_NOTA_SOFTLAND,
            self::TYPE_PRODUCTOS_GANADOS_ALTA_SOFTLAND,
            self::TYPE_MATCH_AGILE_MAESTRO,
            self::TYPE_ACEPTADAS_SIN_DESPACHO,
        ], true)) {
            throw new RuntimeException('Tipo de reporte no soportado.');
        }
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    private function buildFilename(string $type, array $filtros = []): string
    {
        return match ($type) {
            self::TYPE_PRODUCTOS_GANADOS => 'productos_proveedor_seleccionado_resumen_'.now()->format('Ymd_His').'.csv',
            self::TYPE_PRODUCTOS_GANADOS_DETALLE => 'productos_proveedor_seleccionado_detalle_'.now()->format('Ymd_His').'.csv',
            self::TYPE_PRODUCTOS_GANADOS_NOTA_SOFTLAND => 'NOTA_TRANSFERENCIA_'
                .preg_replace('/\D+/', '', (string) ($filtros['numero_nota'] ?? '0'))
                .'_'.now()->format('YmdHis').'.TXT',
            self::TYPE_PRODUCTOS_GANADOS_ALTA_SOFTLAND => 'productos_softland_transferencia_'.now()->format('YmdHis').'.TXT',
            self::TYPE_MATCH_AGILE_MAESTRO => 'match_agile_maestro_'.now()->format('Ymd_His').'.csv',
            self::TYPE_ACEPTADAS_SIN_DESPACHO => 'aceptadas_sin_despacho_'.now()->format('Ymd_His').'.csv',
            default => 'reporte_'.now()->format('Ymd_His').'.csv',
        };
    }

    private function jobDirectory(string $jobId): string
    {
        return storage_path('app/compra-agil-reportes/'.$jobId);
    }

    private function cleanupFiles(string $jobId): void
    {
        $dir = $this->jobDirectory($jobId);
        if (File::isDirectory($dir)) {
            File::deleteDirectory($dir);
        }
    }

    private function cacheKey(string $jobId): string
    {
        return 'compra_agil_reporte_export:'.$jobId;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function write(string $jobId, array $data): void
    {
        cache()->put($this->cacheKey($jobId), $data, self::TTL_SECONDS);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function patch(string $jobId, array $data): void
    {
        $current = $this->read($jobId) ?? [];
        $this->write($jobId, array_merge($current, $data, [
            'updated_at' => now()->toIso8601String(),
        ]));
    }
}
