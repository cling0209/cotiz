<?php

namespace App\Services;

use App\Models\Maeprod;
use App\Support\SoftlandProductoImportLine;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductosGanadosNotaSoftlandService
{
    /** @var array<int, string> */
    private const MESES_ES = [
        1 => 'ENE',
        2 => 'FEB',
        3 => 'MAR',
        4 => 'ABR',
        5 => 'MAY',
        6 => 'JUN',
        7 => 'JUL',
        8 => 'AGO',
        9 => 'SEP',
        10 => 'OCT',
        11 => 'NOV',
        12 => 'DIC',
    ];

    public function __construct(
        protected NotaMpResultadosService $resultados,
        protected CotizacionExportService $exportService,
        protected NotaService $notaService,
    ) {}

    /**
     * @param  array<string, mixed>  $filtros
     * @return array{contenido: string, lineas: int, filename: string}
     */
    public function construir(array $filtros, string $numeroNota, mixed $factorInput): array
    {
        $numeroNota = trim($numeroNota);
        if ($numeroNota === '' || ! preg_match('/^\d{1,20}$/', $numeroNota)) {
            throw new RuntimeException('Ingrese un número de nota Softland válido (solo dígitos).');
        }

        $factor = $this->notaService->parseFactorPrecioVenta($factorInput);
        if ($factor === null) {
            throw new RuntimeException('El factor debe ser un número positivo con hasta 2 decimales (ej.: 1,05).');
        }

        $filas = $this->resultados->productosGanadosExportar($filtros);
        $lineas = $this->armarLineas($filas, $numeroNota, $factor, $filtros);
        $contenido = $lineas->implode("\n");
        $filename = 'NOTA_TRANSFERENCIA_'.$numeroNota.'_'.now()->format('YmdHis').'.TXT';

        return [
            'contenido' => $contenido,
            'lineas' => $lineas->count(),
            'filename' => $filename,
        ];
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    public function escribirArchivo(string $path, array $filtros, string $numeroNota, mixed $factorInput): int
    {
        $resultado = $this->construir($filtros, $numeroNota, $factorInput);
        if (file_put_contents($path, $resultado['contenido']) === false) {
            throw new RuntimeException('No se pudo crear el archivo Softland.');
        }

        return $resultado['lineas'];
    }

    /**
     * TXT de alta/importación de productos Softland (mismo layout que «Descargar sin código Softland»).
     * Precio neto = (monto × factor) ÷ cantidad; precio c/IVA = redondear(neto × 1.19).
     *
     * @param  array<string, mixed>  $filtros
     * @return array{contenido: string, lineas: int, filename: string}
     */
    public function construirAltaProductos(array $filtros, mixed $factorInput): array
    {
        $factor = $this->notaService->parseFactorPrecioVenta($factorInput);
        if ($factor === null) {
            throw new RuntimeException('El factor debe ser un número positivo con hasta 2 decimales (ej.: 1,05).');
        }

        $filas = $this->resultados->productosGanadosExportar($filtros);
        $lineas = collect();

        foreach ($filas as $fila) {
            $codigoProducto = trim((string) ($fila->codigo_producto ?? ''));
            if ($codigoProducto === '' || str_starts_with(strtoupper($codigoProducto), 'NOK-')) {
                continue;
            }

            $cantidad = (float) ($fila->cantidad_acumulada ?? 0);
            $monto = (float) ($fila->monto_venta_acumulado ?? 0);
            $precioNeto = $this->precioUnitario($monto, $cantidad, $factor);
            if ($precioNeto === null || $precioNeto < 0) {
                continue;
            }

            $precioConIva = (int) round($precioNeto * 1.19);
            $nombre = trim((string) ($fila->nombre_producto ?? ''));

            $lineas->push(SoftlandProductoImportLine::build(
                $codigoProducto,
                $nombre !== '' ? $nombre : $codigoProducto,
                $precioNeto,
                $precioConIva,
            ));
        }

        return [
            'contenido' => $lineas->implode("\n"),
            'lineas' => $lineas->count(),
            'filename' => 'productos_softland_transferencia_'.now()->format('YmdHis').'.TXT',
        ];
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    public function escribirArchivoAltaProductos(string $path, array $filtros, mixed $factorInput): int
    {
        $resultado = $this->construirAltaProductos($filtros, $factorInput);
        if (file_put_contents($path, $resultado['contenido']) === false) {
            throw new RuntimeException('No se pudo crear el archivo Softland de productos.');
        }

        return $resultado['lineas'];
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    public function generarTxt(array $filtros, string $numeroNota, mixed $factorInput): StreamedResponse
    {
        $resultado = $this->construir($filtros, $numeroNota, $factorInput);

        return $this->exportService->respuestaTextoPlano(
            $resultado['contenido'],
            $resultado['filename'],
        );
    }

    /**
     * Precio unitario Softland: (monto × factor) ÷ cantidad, redondeado.
     */
    public function precioUnitario(float|int|string $monto, float|int|string $cantidad, float $factor): ?int
    {
        $cant = (float) $cantidad;
        $total = (float) $monto;
        if ($cant <= 0 || $factor <= 0) {
            return null;
        }

        return (int) round(($total * $factor) / $cant);
    }

    public function periodoDesdeFiltros(array $filtros): string
    {
        $hasta = trim((string) ($filtros['fecha_hasta'] ?? ''));
        try {
            $fecha = $hasta !== '' ? Carbon::parse($hasta) : now();
        } catch (\Throwable) {
            $fecha = now();
        }

        $mes = self::MESES_ES[(int) $fecha->format('n')] ?? $fecha->format('m');

        return $mes.'-'.$fecha->format('Y');
    }

    public function descripcionParaPeriodo(string $periodo): string
    {
        $plantilla = (string) config(
            'cotiz.nv_transferencia.descripcion_plantilla',
            'Compras en Romulo Vendidas en Reicol {periodo}'
        );

        return str_replace('{periodo}', $periodo, $plantilla);
    }

    /**
     * @param  Collection<int, object>  $filas
     * @param  array<string, mixed>  $filtros
     * @return Collection<int, string>
     */
    private function armarLineas(Collection $filas, string $numeroNota, float $factor, array $filtros): Collection
    {
        $cfg = config('cotiz.nv_transferencia', []);
        $periodo = $this->periodoDesdeFiltros($filtros);
        $descripcion = $this->descripcionParaPeriodo($periodo);
        $fecha = $this->fechaEmision($filtros);
        $codigos = $filas
            ->map(fn ($f) => trim((string) ($f->codigo_producto ?? '')))
            ->filter(fn ($c) => $c !== '')
            ->unique()
            ->values()
            ->all();

        $softlandMap = $codigos === []
            ? collect()
            : Maeprod::query()
                ->whereIn('prod_item', $codigos)
                ->pluck('prod_item_softland', 'prod_item');

        $out = collect();
        foreach ($filas as $fila) {
            $codigoProducto = trim((string) ($fila->codigo_producto ?? ''));
            if ($codigoProducto === '' || str_starts_with(strtoupper($codigoProducto), 'NOK-')) {
                continue;
            }

            $cantidad = (float) ($fila->cantidad_acumulada ?? 0);
            $monto = (float) ($fila->monto_venta_acumulado ?? 0);
            $precio = $this->precioUnitario($monto, $cantidad, $factor);
            if ($precio === null || $precio < 0) {
                continue;
            }

            $softland = trim((string) ($softlandMap[$codigoProducto] ?? ''));
            if ($softland === '') {
                $softland = $codigoProducto;
            }

            $out->push($this->exportService->filaSoftlandDesdeDatos([
                'nota_softland' => $numeroNota,
                'fecha' => $fecha,
                'fecha_entrega' => '',
                'orden_compra' => '',
                'codigo_cliente' => (string) ($cfg['codigo_cliente'] ?? '76356855'),
                'codigo_vendedor' => (string) ($cfg['codigo_vendedor'] ?? '98'),
                'codigo_lista' => (string) ($cfg['codigo_lista'] ?? '01'),
                'descripcion' => $descripcion,
                'codigo_contacto' => (string) ($cfg['codigo_contacto'] ?? '002'),
                'nombre_cliente' => (string) ($cfg['nombre_cliente'] ?? 'Comercializadora Reicol SPA'),
                'codigo_producto' => $softland,
                'cantidad' => (int) round($cantidad),
                'precio' => $precio,
                'nombre_producto' => (string) ($fila->nombre_producto ?? ''),
            ]));
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    private function fechaEmision(array $filtros): string
    {
        $hasta = trim((string) ($filtros['fecha_hasta'] ?? ''));
        try {
            $fecha = $hasta !== '' ? Carbon::parse($hasta) : now();
        } catch (\Throwable) {
            $fecha = now();
        }

        return $fecha->format('d/m/Y');
    }
}
