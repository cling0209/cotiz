<?php

namespace App\Services;

use App\Models\Nota;
use App\Models\NotaDetalle;
use App\Models\NotaMpSeguimiento;
use App\Models\Parametro;
use App\Support\ProductCodeNormalizer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompraAgilComisionesService
{
    public const PARTICIPACION_SI = 'si';

    public const PARTICIPACION_NO = 'no';

    /** MP aún no entrega listado de proveedores cotizando. */
    public const PARTICIPACION_SIN_PROVEEDORES = 'sin_proveedores';

    /** Estados de seguimiento visibles en Comisiones. */
    public const RESULTADOS_VISIBLE = ['cerrada', 'desierta', 'cancelada'];

    /** Zona agregada en resumen por ejecutivo. */
    public const ZONA_METROPOLITANA = 'Metropolitana';

    public const ZONA_REGION = 'Región';

    /** @var list<string> */
    private array $encabezadosExcelComision = [];

    public function factorComisionBase(): float
    {
        return (float) config('cotiz.comisiones.factor_base', 1.2);
    }

    public function porcentajeComision(): float
    {
        return (float) config('cotiz.comisiones.porcentaje', 0.20);
    }

    public function pagoPorCotizacion(): int
    {
        $default = (int) config('cotiz.comisiones.pago_fijo', 10000);

        try {
            return Parametro::getInt(Parametro::CLAVE_PAGO_COTIZACION_REALIZADA, $default);
        } catch (\Throwable) {
            return $default;
        }
    }

    /** @deprecated usar pagoPorCotizacion() */
    public function pagoFijo(): int
    {
        return $this->pagoPorCotizacion();
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    public function listadoPaginado(int $porPagina, array $filtros = []): LengthAwarePaginator
    {
        $paginator = $this->aplicarOrden($this->buildQuery($filtros), $filtros)
            ->with(['nota.usuarioRel', 'nota.detalle.producto', 'ofertas'])
            ->paginate($porPagina)
            ->withQueryString();

        $paginator->setCollection(
            $paginator->getCollection()->map(fn(NotaMpSeguimiento $seg) => $this->enriquecerFila($seg))
        );

        return $paginator;
    }

    /**
     * Todas las filas que cumplen el filtro, leídas en bloques (sin tope).
     *
     * @param  array<string, mixed>  $filtros
     * @param  list<string>  $relacionesExtra
     * @return LazyCollection<int, object>
     */
    public function cursorDetalle(array $filtros = [], int $bloque = 500, array $relacionesExtra = []): LazyCollection
    {
        return $this->aplicarOrden($this->buildQuery($filtros), $filtros)
            ->with(['nota.usuarioRel', 'nota.detalle.producto', 'ofertas', ...$relacionesExtra])
            ->lazy($bloque)
            ->map(fn(NotaMpSeguimiento $seg) => $this->enriquecerFila($seg));
    }

    /**
     * Resumen por ejecutivo y zona (Metropolitana / Región).
     * - Costo / Venta / Venta 1.2 / Utilidad / Comisión: solo ganadas
     *   (cerrada + oferta seleccionada del sitio / aceptada; igual que productos).
     * - Venta sin flete, utilidad real y comisión a pagar son la suma de las notas ganadas
     *   (cada nota ya trae el redondeo), para que el detalle cuadre con el resumen.
     * - Pago: todas las cotizaciones del grupo en las que esta empresa participó en MP.
     * - A pagar = comisión + pago. Hay dos totales: comisión histórica y comisión sobre utilidad.
     * Si la nota no tiene región, la zona se deduce por factor (1,22 = RM).
     *
     * @param  array<string, mixed>  $filtros
     * @return Collection<int, object>
     */
    public function resumenPorEjecutivo(array $filtros = []): Collection
    {
        $grupos = [];

        foreach ($this->cursorDetalle($filtros) as $fila) {
            $user = $fila->ejecutivo_username ?: '(sin ejecutivo)';
            $key = $user . '|' . $fila->zona_resumen;

            if (! isset($grupos[$key])) {
                $grupos[$key] = (object) [
                    'ejecutivo' => $fila->ejecutivo,
                    'ejecutivo_username' => $fila->ejecutivo_username,
                    'zona' => $fila->zona_resumen,
                    'cantidad_cotizaciones' => 0,
                    'costo' => 0,
                    'venta' => 0,
                    'venta_12' => 0,
                    'flete' => 0,
                    'venta_sin_flete' => 0,
                    'costo_real' => 0,
                    'utilidad_real' => 0,
                    'utilidad' => 0,
                    'comision_pct_label' => $fila->comision_pct_label,
                    'comision_20' => 0,
                    'pago' => 0,
                    'a_pagar' => 0,
                    'comision_a_pagar' => 0,
                    'a_pagar_utilidad' => 0,
                ];
            }

            $grupo = $grupos[$key];
            $grupo->pago += (int) $fila->pago;

            if ($fila->es_ganada) {
                $grupo->cantidad_cotizaciones++;
                $grupo->costo += (int) $fila->costo;
                $grupo->venta += (int) $fila->venta;
                $grupo->venta_12 += (int) $fila->venta_12;
                $grupo->flete += (int) $fila->flete;
                $grupo->venta_sin_flete += (int) $fila->venta_sin_flete;
                $grupo->costo_real += (int) $fila->costo_real;
                $grupo->utilidad_real += (int) $fila->utilidad_real;
                $grupo->utilidad += (int) $fila->utilidad;
                $grupo->comision_20 += (int) $fila->comision_20;
                $grupo->comision_a_pagar += (int) $fila->comision_a_pagar;
            }

            $grupo->a_pagar = $grupo->comision_20 + $grupo->pago;
            $grupo->a_pagar_utilidad = $grupo->comision_a_pagar + $grupo->pago;
            unset($fila->seguimiento);
        }

        return collect($grupos)
            ->filter(fn (object $fila) => $fila->cantidad_cotizaciones > 0 || $fila->pago > 0)
            ->sortBy(
                fn(object $fila) => mb_strtolower((string) $fila->ejecutivo)
                    . '|' . ($fila->zona === self::ZONA_METROPOLITANA ? '0' : '1'),
                SORT_NATURAL,
            )
            ->values();
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    public function exportarDetalle(array $filtros = []): StreamedResponse
    {
        $filename = 'comisiones_detalle_' . now()->format('Ymd_His') . '.xlsx';
        $headers = array_merge([
            'Nota',
            'Fecha de creación',
            'Código CA',
            'Seguimiento',
            'Participó MP',
            'Ganada',
            'Orden compra',
            'OC nota',
            'OC MP',
            'OC no coincide',
            'Fecha envío OC o última modificación',
            'Ejecutivo',
            'Región',
            'Zona',
            'Factor',
        ], $this->encabezadosMontosComision());

        return $this->descargarExcelComisiones($filename, 'Detalle', $headers, function (XlsxWriter $writer) use ($filtros) {
            foreach ($this->cursorDetalle($filtros) as $fila) {
                $this->escribirFilaExcelComisiones($writer, array_merge([
                    $fila->nronota,
                    $fila->fecha_creacion?->format('d/m/Y') ?? '',
                    $fila->codigo_proceso,
                    $fila->resultado_propio,
                    $fila->participacion_mp_label,
                    $fila->es_ganada ? 'Sí' : 'No',
                    $fila->orden_compra,
                    $fila->orden_compra_nota,
                    $fila->orden_compra_mp,
                    $fila->orden_compra_no_coincide ? 'Sí' : '',
                    $fila->fecha_envio_oc_label ?? $this->formatoFechaEnvioOcFila($fila),
                    $fila->ejecutivo,
                    $fila->region_nombre,
                    $fila->zona_resumen,
                    (float) $fila->factor,
                ], $this->valoresMontosComision($fila)));
                unset($fila->seguimiento);
            }
        });
    }

    /**
     * Solo cotizaciones ganadas; una fila por línea de la nota (sin líneas: una fila con producto vacío).
     *
     * @param  array<string, mixed>  $filtros
     */
    public function exportarDetalleProductos(array $filtros = []): StreamedResponse
    {
        $filename = 'comisiones_detalle_productos_' . now()->format('Ymd_His') . '.xlsx';
        $headers = array_merge([
            'Nota',
            'Fecha de creación',
            'Código CA',
            'Seguimiento',
            'Participó MP',
            'Ganada',
            'Orden compra',
            'Fecha envío OC o última modificación',
            'Ejecutivo',
            'Región',
            'Zona',
            'Factor',
            'Código',
            'Descripción maestro',
            'Cod. Softland',
            'ID Agile',
            'Descripción Agile (MP)',
            'Obs. interna',
            'Obs. cliente',
            'Cantidad',
            'Precio costo',
            'Precio unitario',
        ], $this->encabezadosMontosComision(), [
            'Cuenta en comisión',
            'Excluido',
        ]);

        return $this->descargarExcelComisiones($filename, 'Detalle productos', $headers, function (XlsxWriter $writer) use ($filtros) {
            $ganadas = $this->cursorDetalle($filtros, 500, ['nota.detalle.producto'])->filter(fn(object $fila) => $fila->es_ganada);

            foreach ($ganadas as $fila) {
                $cabecera = [
                    $fila->nronota,
                    $fila->fecha_creacion?->format('d/m/Y') ?? '',
                    $fila->codigo_proceso,
                    $fila->resultado_propio,
                    $fila->participacion_mp_label,
                    $fila->es_ganada ? 'Sí' : 'No',
                    $fila->orden_compra,
                    $fila->fecha_envio_oc_label ?? $this->formatoFechaEnvioOcFila($fila),
                    $fila->ejecutivo,
                    $fila->region_nombre,
                    $fila->zona_resumen,
                    (float) $fila->factor,
                ];

                $lineas = ($fila->seguimiento->nota?->detalle ?? collect())->sortBy('orden');

                if ($lineas->isEmpty()) {
                    $this->escribirFilaExcelComisiones($writer, array_merge($cabecera, array_fill(0, 27, '')));
                    unset($fila->seguimiento);

                    continue;
                }

                $pctCustom = $fila->comision_pct_custom ?? null;
                $pctCustom = is_numeric($pctCustom) ? (float) $pctCustom : null;
                $columnasPorLinea = [];
                $indicesQueCuentan = [];
                foreach ($lineas as $linea) {
                    $cols = $this->columnasLineaProducto($linea, (float) $fila->factor, $pctCustom);
                    if ($this->lineaIncluidaEnMontosComision($linea)) {
                        $indicesQueCuentan[] = count($columnasPorLinea);
                    }
                    $columnasPorLinea[] = $cols;
                }

                $this->ajustarMontosLineasAlResumenNota(
                    $columnasPorLinea,
                    $indicesQueCuentan,
                    $fila,
                );

                foreach ($columnasPorLinea as $cols) {
                    $this->escribirFilaExcelComisiones($writer, array_merge($cabecera, $cols));
                }
                unset($fila->seguimiento);
            }
        });
    }

    /**
     * Columnas de la línea con el mismo criterio de la pantalla de la nota
     * (descripción maestro: la de la línea, si no el nombre en maestro, si no la de Agile).
     * Los conceptos del resumen se calculan por línea; la suma debe igualar la nota.
     *
     * @return list<string|int>
     */
    private function columnasLineaProducto(NotaDetalle $linea, float $factor = 1.22, ?float $pctCustom = null): array
    {
        if ($linea->relationLoaded('producto')) {
            $producto = $linea->producto;
        } elseif ($linea->codigoProducto() !== '') {
            $producto = $linea->resolveProducto();
        } else {
            $producto = null;
        }

        $descripcionAgile = trim((string) ($linea->prod_descripcion_agile ?? ''));
        $descripcionMaestro = trim((string) ($linea->prod_descripcion_maestro ?? ''));
        if ($descripcionMaestro === '') {
            $nombreProducto = trim((string) ($producto?->prod_nombre ?? ''));
            $descripcionMaestro = $nombreProducto !== '' ? $nombreProducto : $descripcionAgile;
        }

        $cantidad = max(0, (int) $linea->cantidad);
        $precioUnitario = (int) $linea->prod_valor;
        $precioCosto = (int) ($linea->prod_valor_costo ?? 0);
        $montos = $this->montosLineaComision($linea, $producto, $factor);
        $cuentaEnComision = $this->lineaIncluidaEnMontosComision($linea);

        $conceptos = $cuentaEnComision
            ? $this->conceptosResumenPorLinea($montos, $pctCustom)
            : [
                'costo' => 0,
                'venta' => 0,
                'venta_12' => 0,
                'flete' => 0,
                'venta_sin_flete' => 0,
                'costo_real' => 0,
                'utilidad_real' => 0,
                'utilidad' => 0,
                'comision' => 0,
                'pago' => 0,
                'a_pagar' => 0,
                'comision_a_pagar' => 0,
                'a_pagar_utilidad' => 0,
            ];

        return [
            ProductCodeNormalizer::normalize($linea->prod_item),
            $descripcionMaestro,
            (string) ($producto?->prod_item_softland ?? ''),
            trim((string) ($linea->prod_item_agile ?? '')),
            $descripcionAgile,
            trim((string) ($linea->observacion ?? '')),
            trim((string) ($linea->observacion_cliente ?? '')),
            $cantidad,
            $precioCosto,
            $precioUnitario,
            $conceptos['costo'],
            $conceptos['venta'],
            $conceptos['venta_12'],
            $conceptos['flete'],
            $this->etiquetaPorcentajeComision($pctCustom),
            $conceptos['venta_sin_flete'],
            $conceptos['costo_real'],
            $conceptos['utilidad_real'],
            $conceptos['comision'],
            $conceptos['pago'],
            $conceptos['a_pagar'],
            $conceptos['utilidad'],
            $conceptos['comision_a_pagar'],
            $conceptos['pago'],
            $conceptos['a_pagar_utilidad'],
            $cuentaEnComision ? 'Sí' : 'No',
            ! empty($linea->excluir_comision) ? 'Sí' : 'No',
        ];
    }

    /**
     * Conceptos del resumen calculados sobre una sola línea (Pago queda 0; se asigna a nivel nota).
     *
     * @param  array{
     *   venta:int,
     *   costo:int,
     *   venta_12:int,
     *   utilidad:int,
     *   costo_real:int
     * }  $montosLinea
     * @return array{
     *   costo:int,
     *   venta:int,
     *   venta_12:int,
     *   flete:int,
     *   venta_sin_flete:int,
     *   costo_real:int,
     *   utilidad_real:int,
     *   utilidad:int,
     *   comision:int,
     *   pago:int,
     *   a_pagar:int,
     *   comision_a_pagar:int,
     *   a_pagar_utilidad:int
     * }
     */
    private function conceptosResumenPorLinea(array $montosLinea, ?float $pctCustom): array
    {
        $costoReal = (int) $montosLinea['costo_real'];
        $venta = (int) $montosLinea['venta'];
        $utilidad = (int) $montosLinea['utilidad'];
        $venta12 = (int) $montosLinea['venta_12'];
        $reales = $this->montosUtilidadReal($costoReal);
        $flete = max(0, $venta - $reales['venta_sin_flete']);

        if ($pctCustom !== null) {
            $comision = (int) round($venta12 * ($pctCustom / 100));
        } else {
            $comision = (int) round($utilidad * $this->porcentajeComision());
        }

        return [
            'costo' => (int) $montosLinea['costo'],
            'venta' => $venta,
            'venta_12' => $venta12,
            'flete' => $flete,
            'venta_sin_flete' => $reales['venta_sin_flete'],
            'costo_real' => $reales['costo_real'],
            'utilidad_real' => $reales['utilidad_real'],
            'utilidad' => $utilidad,
            'comision' => $comision,
            'pago' => 0,
            'a_pagar' => $comision,
            'comision_a_pagar' => $this->comisionAPagar($utilidad, $pctCustom),
            'a_pagar_utilidad' => $this->comisionAPagar($utilidad, $pctCustom),
        ];
    }

    /**
     * Índices dentro de columnasLineaProducto para los montos del resumen.
     *
     * @return array<string, int>
     */
    private function indicesConceptosResumenEnColumnasProducto(): array
    {
        // Tras Código…Obs, Cantidad, Precio costo, Precio unitario.
        return [
            'costo' => 10,
            'venta' => 11,
            'venta_12' => 12,
            'flete' => 13,
            'venta_sin_flete' => 15,
            'costo_real' => 16,
            'utilidad_real' => 17,
            'comision' => 18,
            'pago' => 19,
            'a_pagar' => 20,
            'utilidad' => 21,
            'comision_a_pagar' => 22,
            'pago_utilidad' => 23,
            'a_pagar_utilidad' => 24,
        ];
    }

    /**
     * Asigna el Pago de la nota a la 1.ª línea que cuenta y corrige redondeos en la última
     * para que la suma de líneas iguale exactamente los totales del resumen/nota.
     *
     * @param  list<list<string|int>>  $columnasPorLinea
     * @param  list<int>  $indicesQueCuentan
     */
    private function ajustarMontosLineasAlResumenNota(array &$columnasPorLinea, array $indicesQueCuentan, object $fila): void
    {
        if ($indicesQueCuentan === []) {
            return;
        }

        $idx = $this->indicesConceptosResumenEnColumnasProducto();
        $primera = $indicesQueCuentan[0];
        $ultima = $indicesQueCuentan[array_key_last($indicesQueCuentan)];
        $pagoNota = (int) ($fila->pago ?? 0);

        $columnasPorLinea[$primera][$idx['pago']] = $pagoNota;
        $columnasPorLinea[$primera][$idx['a_pagar']] =
            (int) $columnasPorLinea[$primera][$idx['comision']] + $pagoNota;
        $columnasPorLinea[$primera][$idx['pago_utilidad']] = $pagoNota;
        $columnasPorLinea[$primera][$idx['a_pagar_utilidad']] =
            (int) $columnasPorLinea[$primera][$idx['comision_a_pagar']] + $pagoNota;

        $objetivos = [
            'costo' => (int) ($fila->costo ?? 0),
            'venta' => (int) ($fila->venta ?? 0),
            'venta_12' => (int) ($fila->venta_12 ?? 0),
            'flete' => (int) ($fila->flete ?? 0),
            'venta_sin_flete' => (int) ($fila->venta_sin_flete ?? 0),
            'costo_real' => (int) ($fila->costo_real ?? 0),
            'utilidad_real' => (int) ($fila->utilidad_real ?? 0),
            'comision' => (int) ($fila->comision_20 ?? 0),
            'pago' => $pagoNota,
            'a_pagar' => (int) ($fila->a_pagar ?? 0),
            'utilidad' => (int) ($fila->utilidad ?? 0),
            'comision_a_pagar' => (int) ($fila->comision_a_pagar ?? 0),
            'pago_utilidad' => $pagoNota,
            'a_pagar_utilidad' => (int) ($fila->a_pagar_utilidad ?? ((int) ($fila->comision_a_pagar ?? 0) + $pagoNota)),
        ];

        foreach ($objetivos as $concepto => $objetivo) {
            $suma = 0;
            foreach ($indicesQueCuentan as $i) {
                $suma += (int) $columnasPorLinea[$i][$idx[$concepto]];
            }
            $diff = $objetivo - $suma;
            if ($diff !== 0) {
                $columnasPorLinea[$ultima][$idx[$concepto]] =
                    (int) $columnasPorLinea[$ultima][$idx[$concepto]] + $diff;
            }
        }
    }

    /**
     * Línea que suma en Venta / Costo real del resumen (mismo filtro que montosNotaComision).
     */
    private function lineaIncluidaEnMontosComision(NotaDetalle $linea): bool
    {
        $item = trim((string) ($linea->prod_item ?? ''));
        if ($item === '' || $item === '0') {
            return false;
        }
        if (filter_var($linea->excluir_comision ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        return max(0, (int) $linea->cantidad) > 0;
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    public function exportarResumen(array $filtros = []): StreamedResponse
    {
        $filename = 'comisiones_resumen_ejecutivo_' . now()->format('Ymd_His') . '.xlsx';
        $headers = array_merge([
            'Ejecutivo',
            'Zona',
            'Cantidad cotizaciones',
        ], $this->encabezadosMontosComision());

        return $this->descargarExcelComisiones($filename, 'Resumen ejecutivo', $headers, function (XlsxWriter $writer) use ($filtros) {
            $ejecutivoAnterior = null;
            foreach ($this->resumenPorEjecutivo($filtros) as $fila) {
                $userKey = $fila->ejecutivo_username ?: $fila->ejecutivo;
                if ($ejecutivoAnterior !== null && $ejecutivoAnterior !== $userKey) {
                    $this->escribirFilaExcelComisiones($writer, array_fill(0, count($this->encabezadosMontosComision()) + 3, ''));
                }

                $this->escribirFilaExcelComisiones($writer, array_merge([
                    $fila->ejecutivo,
                    $fila->zona,
                    (int) $fila->cantidad_cotizaciones,
                ], $this->valoresMontosComision($fila)));

                $ejecutivoAnterior = $userKey;
            }
        });
    }

    /**
     * Cotizaciones cerradas / desiertas / canceladas (no pendientes).
     *
     * @param  array<string, mixed>  $filtros
     * @return Builder<NotaMpSeguimiento>
     */
    private function buildQuery(array $filtros): Builder
    {
        $query = NotaMpSeguimiento::query()
            ->whereIn('resultado_propio', self::RESULTADOS_VISIBLE);

        if (! empty($filtros['nronota'])) {
            $query->where('nronota', (int) $filtros['nronota']);
        }

        if (! empty($filtros['codigo_proceso'])) {
            $query->where('codigo_proceso', 'ilike', '%' . $filtros['codigo_proceso'] . '%');
        }

        $usuario = trim((string) ($filtros['usuario'] ?? ''));
        if ($usuario !== '') {
            $query->whereHas('nota', fn(Builder $q) => $q->where('usuario', $usuario));
        }

        [$sqlFecha, $bindingsFecha] = $this->sqlExpresionFechaEnvioVisible();

        if (! empty($filtros['fecha_envio_desde'])) {
            $query->whereRaw(
                "({$sqlFecha}) >= ?",
                [...$bindingsFecha, $filtros['fecha_envio_desde'] . ' 00:00:00'],
            );
        }

        if (! empty($filtros['fecha_envio_hasta'])) {
            $query->whereRaw(
                "({$sqlFecha}) <= ?",
                [...$bindingsFecha, $filtros['fecha_envio_hasta'] . ' 23:59:59'],
            );
        }

        if (! empty($filtros['fecha_creacion_desde'])) {
            $query->whereHas(
                'nota',
                fn(Builder $q) => $q->whereDate('fecha', '>=', $filtros['fecha_creacion_desde']),
            );
        }

        if (! empty($filtros['fecha_creacion_hasta'])) {
            $query->whereHas(
                'nota',
                fn(Builder $q) => $q->whereDate('fecha', '<=', $filtros['fecha_creacion_hasta']),
            );
        }

        return $query;
    }

    /**
     * Fecha mostrada/filtrada en Comisiones (mismo origen que «Fecha O/C» del reporte
     * Productos proveedor seleccionado):
     * - ganada (aceptada o cerrada con oferta proveedor seleccionado del sitio):
     *   COALESCE(notas.fecha_envio_oc, oc_fecha_envio MP) — sin fallback a último cambio
     * - resto (ajena / desierta / cancelada sin aceptación local): fecha_ultimo_cambio
     *
     * @return array{0: string, 1: list<string>}
     */
    private function sqlExpresionFechaEnvioVisible(string $alias = 'nota_mp_seguimientos'): array
    {
        $exprAceptada = "EXISTS (
            SELECT 1 FROM notas n
            WHERE n.nronota = {$alias}.nronota
              AND lower(trim(coalesce(n.estado, ''))) = 'aceptada'
        )";
        [$exprOfertaSitio, $bindingsOferta] = $this->sqlExpresionOfertaSeleccionadaDelSitio($alias);

        $whenSql = "{$exprAceptada}
             OR ({$alias}.resultado_propio = 'cerrada' AND {$exprOfertaSitio})";
        $sql = "CASE
            WHEN {$whenSql}
            THEN COALESCE(
                (SELECT n.fecha_envio_oc FROM notas n WHERE n.nronota = {$alias}.nronota),
                {$alias}.oc_fecha_envio
            )
            ELSE {$alias}.fecha_ultimo_cambio
        END";

        return [$sql, $bindingsOferta];
    }

    /**
     * EXISTS oferta con proveedor_seleccionado de esta instancia (mismo criterio PHP).
     *
     * @return array{0: string, 1: list<string>}
     */
    private function sqlExpresionOfertaSeleccionadaDelSitio(string $aliasSeg = 'nota_mp_seguimientos'): array
    {
        $rutPropio = $this->rutNormalizado((string) config('cotiz.empresa_rut', ''));
        $sitio = $this->etiquetaSitioActual();
        $bindings = [];
        // Solo IS TRUE: en Postgres `boolean = integer` lanza error (HTTP 500).
        $conds = ['o.es_propio IS TRUE'];

        if ($rutPropio !== '') {
            $conds[] = "regexp_replace(upper(coalesce(o.rut_proveedor, '')), '[^0-9K]', '', 'g') = ?";
            $bindings[] = $rutPropio;
        }

        if ($sitio === 'reicol') {
            $conds[] = "lower(coalesce(o.razon_social, '')) like '%reicol%'";
        } elseif ($sitio === 'romulo') {
            $conds[] = "(lower(coalesce(o.razon_social, '')) like '%romulo%' OR lower(coalesce(o.razon_social, '')) like '%rómulo%')";
        }

        $orSql = implode(' OR ', $conds);
        $sql = "EXISTS (
            SELECT 1 FROM nota_mp_ofertas o
            WHERE o.nronota = {$aliasSeg}.nronota
              AND o.proveedor_seleccionado IS TRUE
              AND ({$orSql})
        )";

        return [$sql, $bindings];
    }

    /**
     * Fecha a mostrar en columna «Fecha envío OC o última modificación».
     * Misma regla que el filtro Fecha O/C del reporte de productos: manual nota → MP.
     */
    private function fechaEnvioOcParaFila(?Nota $nota, NotaMpSeguimiento $seg): mixed
    {
        if ($nota !== null && ! $seg->relationLoaded('nota')) {
            $seg->setRelation('nota', $nota);
        }

        if ($this->usaFechaOcComoReporteProductos($seg)) {
            if ($nota instanceof Nota) {
                if (! $nota->relationLoaded('mpSeguimiento')) {
                    $nota->setRelation('mpSeguimiento', $seg);
                }
                $efectiva = $nota->fechaEnvioOcEfectiva();
                if ($efectiva !== null) {
                    return $efectiva;
                }
            }

            // Igual que productos Fecha O/C: sin fallback a fecha_ultimo_cambio.
            return $seg->oc_fecha_envio;
        }

        return $seg->fecha_ultimo_cambio;
    }

    private function formatoFechaEnvioOcFila(object $fila): string
    {
        $fecha = $fila->fecha_envio_oc ?? null;
        if (! $fecha instanceof \Illuminate\Support\Carbon) {
            return '';
        }

        $seg = $fila->seguimiento;
        $nota = $seg->nota ?? null;
        if ($nota instanceof Nota && $this->usaFechaOcComoReporteProductos($seg)) {
            if ($nota->fecha_envio_oc !== null) {
                return $nota->fecha_envio_oc->format('d/m/Y');
            }
            if ($seg->oc_fecha_envio !== null && $fecha->equalTo($seg->oc_fecha_envio)) {
                return $seg->oc_fecha_envio->format('d/m/Y H:i');
            }
        }

        return $fecha->format('d/m/Y H:i');
    }

    /**
     * Usa Fecha O/C del reporte productos cuando esta instancia es el proveedor
     * (cerrada propia por RUT o aceptada localmente).
     */
    private function usaFechaOcComoReporteProductos(NotaMpSeguimiento $seg): bool
    {
        return $this->esProveedorPropioParaComision($seg);
    }

    private function fechaEnvioOUltimaModificacion(NotaMpSeguimiento $seg, ?Nota $nota = null): mixed
    {
        return $this->fechaEnvioOcParaFila($nota, $seg);
    }

    /**
     * Ganada para comisión = mismo criterio que «Productos proveedor seleccionado» para este sitio:
     * - cotización aceptada aquí, o
     * - seguimiento cerrada con oferta proveedor seleccionado de esta instancia.
     * No exige código de orden de compra (el reporte de productos tampoco).
     */
    public function esGanadaParaComision(NotaMpSeguimiento $seg): bool
    {
        return $this->esProveedorPropioParaComision($seg);
    }

    /** Nota aceptada o ganada (mismo criterio de comisión). */
    public function notaPermiteMarcarSinComision(?Nota $nota): bool
    {
        if ($nota === null) {
            return false;
        }

        if ($nota->estaAceptada()) {
            return true;
        }

        $seg = $nota->relationLoaded('mpSeguimiento')
            ? $nota->mpSeguimiento
            : $nota->mpSeguimiento()->first();

        if (! $seg instanceof NotaMpSeguimiento) {
            return false;
        }

        if (! $seg->relationLoaded('ofertas') && $seg->exists) {
            $seg->load('ofertas');
        }

        if ($nota->relationLoaded('mpSeguimiento')) {
            // ok
        } else {
            $seg->setRelation('nota', $nota);
        }

        return $this->esGanadaParaComision($seg);
    }

    /**
     * Proveedor de esta instancia (mismo universo que «Productos proveedor seleccionado»):
     * aceptada local, o cerrada con oferta marcada proveedor seleccionado de este sitio.
     * No basta el RUT ganador MP sin oferta seleccionada (el reporte de productos tampoco).
     */
    private function esProveedorPropioParaComision(NotaMpSeguimiento $seg): bool
    {
        $nota = $this->notaDeSeguimiento($seg);
        if ($nota instanceof Nota && $nota->estaAceptada()) {
            return true;
        }

        if ((string) ($seg->resultado_propio ?? '') !== 'cerrada') {
            return false;
        }

        return $this->tieneProveedorSeleccionadoDelSitio($seg);
    }

    private function notaDeSeguimiento(NotaMpSeguimiento $seg): ?Nota
    {
        if ($seg->relationLoaded('nota')) {
            $nota = $seg->nota;

            return $nota instanceof Nota ? $nota : null;
        }

        if (! $seg->exists) {
            return null;
        }

        $nota = $seg->nota()->first();

        return $nota instanceof Nota ? $nota : null;
    }

    /**
     * Oferta marcada como proveedor seleccionado que pertenece a esta instancia
     * (es_propio, RUT empresa o razón social Reicol/Romulo del sitio).
     */
    private function tieneProveedorSeleccionadoDelSitio(NotaMpSeguimiento $seg): bool
    {
        if ($seg->relationLoaded('ofertas')) {
            $ofertas = $seg->ofertas;
        } elseif ($seg->exists) {
            $ofertas = $seg->ofertas()->get();
        } else {
            $ofertas = collect();
        }

        $sitio = $this->etiquetaSitioActual();
        $rutPropio = $this->rutNormalizado((string) config('cotiz.empresa_rut', ''));

        foreach ($ofertas as $oferta) {
            if (! $this->esOfertaProveedorSeleccionado($oferta)) {
                continue;
            }

            if (filter_var($oferta->es_propio, FILTER_VALIDATE_BOOLEAN)) {
                return true;
            }

            if ($rutPropio !== ''
                && $this->rutNormalizado((string) ($oferta->rut_proveedor ?? '')) === $rutPropio) {
                return true;
            }

            if ($sitio !== null && $this->razonSocialCoincideConSitio(
                (string) ($oferta->razon_social ?? ''),
                $sitio,
            )) {
                return true;
            }
        }

        return false;
    }

    private function esOfertaProveedorSeleccionado(object $oferta): bool
    {
        $flag = $oferta->proveedor_seleccionado ?? false;

        return filter_var($flag, FILTER_VALIDATE_BOOLEAN) || (int) $flag === 1;
    }

    /** @return 'reicol'|'romulo'|null */
    private function etiquetaSitioActual(): ?string
    {
        $rutPropio = $this->rutNormalizado((string) config('cotiz.empresa_rut', ''));
        if ($rutPropio === '') {
            return null;
        }

        $reicol = $this->rutNormalizado((string) config('cotiz.reicol_rut', ''));
        if ($reicol !== '' && $rutPropio === $reicol) {
            return 'reicol';
        }

        $romulo = $this->rutNormalizado((string) config('cotiz.romulo_rut', ''));
        if ($romulo !== '' && $rutPropio === $romulo) {
            return 'romulo';
        }

        return null;
    }

    private function razonSocialCoincideConSitio(string $razonSocial, string $sitio): bool
    {
        $lower = mb_strtolower(trim($razonSocial));
        if ($lower === '') {
            return false;
        }

        return match ($sitio) {
            'reicol' => str_contains($lower, 'reicol'),
            'romulo' => str_contains($lower, 'romulo') || str_contains($lower, 'rómulo'),
            default => false,
        };
    }

    /**
     * Participación de la empresa de esta instancia en MP.
     * - si: figura en proveedores cotizando
     * - no: hay proveedores en MP y esta empresa no está
     * - sin_proveedores: MP aún no muestra participantes
     *
     * @return self::PARTICIPACION_*
     */
    private function estadoParticipacionMp(NotaMpSeguimiento $seg): string
    {
        $ofertas = $seg->relationLoaded('ofertas')
            ? $seg->ofertas
            : $seg->ofertas()->get();

        if ($ofertas->isEmpty()) {
            return self::PARTICIPACION_SIN_PROVEEDORES;
        }

        foreach ($ofertas as $oferta) {
            if ($oferta->es_propio) {
                return self::PARTICIPACION_SI;
            }
        }

        $rutPropio = $this->rutNormalizado((string) config('cotiz.empresa_rut', ''));
        if ($rutPropio === '') {
            return self::PARTICIPACION_NO;
        }

        foreach ($ofertas as $oferta) {
            if ($this->rutNormalizado((string) ($oferta->rut_proveedor ?? '')) === $rutPropio) {
                return self::PARTICIPACION_SI;
            }
        }

        return self::PARTICIPACION_NO;
    }

    private function labelParticipacionMp(string $estado): string
    {
        return match ($estado) {
            self::PARTICIPACION_SI => 'Sí',
            self::PARTICIPACION_NO => 'No participó',
            self::PARTICIPACION_SIN_PROVEEDORES => 'Sin proveedores en MP',
            default => '—',
        };
    }

    private function rutNormalizado(string $rut): string
    {
        $rut = trim($rut);
        if ($rut === '') {
            return '';
        }

        return strtoupper(preg_replace('/[^0-9kK]/', '', $rut) ?? '');
    }

    /**
     * @param  Builder<NotaMpSeguimiento>  $query
     * @param  array<string, mixed>  $filtros
     * @return Builder<NotaMpSeguimiento>
     */
    private function aplicarOrden(Builder $query, array $filtros): Builder
    {
        $sort = (string) ($filtros['sort'] ?? 'nronota');
        $dir = strtolower((string) ($filtros['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        if ($sort === 'fecha_envio') {
            [$sqlFecha, $bindingsFecha] = $this->sqlExpresionFechaEnvioVisible();

            return $query
                ->orderByRaw("({$sqlFecha}) IS NULL", $bindingsFecha)
                ->orderByRaw("({$sqlFecha}) {$dir}", $bindingsFecha)
                ->orderByDesc('nronota');
        }

        return match ($sort) {
            'codigo_proceso' => $query->orderBy('codigo_proceso', $dir)->orderByDesc('nronota'),
            'orden_compra' => $query->orderBy('id_orden_compra', $dir)->orderByDesc('nronota'),
            'fecha_creacion' => $query->orderBy(
                Nota::query()->select('fecha')->whereColumn('notas.nronota', 'nota_mp_seguimientos.nronota'),
                $dir,
            )->orderByDesc('nronota'),
            'seguimiento' => $query->orderBy('resultado_propio', $dir)->orderByDesc('nronota'),
            default => $query->orderBy('nronota', $dir),
        };
    }

    private function enriquecerFila(NotaMpSeguimiento $seg): object
    {
        $nota = $seg->nota;
        $factor = round((float) ($nota->factor_precio_venta ?? config('cotiz.factor_precio_venta', 1.22)), 2);
        if ($factor <= 0) {
            $factor = round((float) config('cotiz.factor_precio_venta', 1.22), 2);
        }

        $esGanada = $this->esGanadaParaComision($seg);
        $estadoParticipacion = $this->estadoParticipacionMp($seg);
        $participoMp = $estadoParticipacion === self::PARTICIPACION_SI;

        $usuarioRel = $nota?->usuarioRel;
        $pctCustom = $usuarioRel?->comisionPorcentajeCustom();
        $montos = $esGanada
            ? $this->montosNotaComision($nota?->detalle ?? collect(), $factor, $pctCustom)
            : [
                'venta' => 0,
                'costo' => 0,
                'venta_12' => 0,
                'flete' => 0,
                'flete_dex' => 0,
                'flete_maestro' => 0,
                'utilidad' => 0,
                'comision' => 0,
                'costo_real' => 0,
                'venta_sin_flete' => 0,
                'utilidad_real' => 0,
                'comision_a_pagar' => 0,
            ];

        $pago = $participoMp ? $this->pagoPorCotizacion() : 0;
        $comision = (int) $montos['comision'];

        $ejecutivoUsername = trim((string) ($nota->usuario ?? ''));
        $ejecutivo = trim((string) ($nota->usuarioRel?->fullName() ?: $ejecutivoUsername));
        $ordenCompra = $seg->textoOrdenCompraMp();
        if ($ordenCompra === '—') {
            $ordenCompra = '';
        }

        $pctLabel = $this->etiquetaPorcentajeComision($pctCustom);

        $fila = (object) [
            'nronota' => $seg->nronota,
            'fecha_creacion' => $nota?->fecha,
            'codigo_proceso' => (string) ($seg->codigo_proceso ?? ''),
            'resultado_propio' => (string) ($seg->resultado_propio ?? ''),
            'participacion_mp' => $estadoParticipacion,
            'participacion_mp_label' => $this->labelParticipacionMp($estadoParticipacion),
            'participo_mp' => $participoMp,
            'es_ganada' => $esGanada,
            'orden_compra' => $ordenCompra,
            'orden_compra_nota' => $seg->ocompraNota(),
            'orden_compra_nota_registro' => $seg->ocompraNota() !== '' ? ($nota?->textoRegistroOcompra() ?? '') : '',
            'orden_compra_mp' => $seg->ocompraMp(),
            'orden_compra_mp_resuelta_en' => $seg->ocompraMp() !== '' ? $seg->ocompra_mp_resuelta_en : null,
            'orden_compra_no_coincide' => $seg->ocompraNoCoincide(),
            'fecha_envio_oc' => $this->fechaEnvioOcParaFila($nota, $seg),
            'ejecutivo' => $ejecutivo !== '' ? $ejecutivo : '—',
            'ejecutivo_username' => $ejecutivoUsername,
            'region_nombre' => $this->regionNombreNota($nota),
            'zona_resumen' => $this->zonaResumenNota($nota, $factor),
            'factor' => $factor,
            'costo' => (int) $montos['costo'],
            'venta' => (int) $montos['venta'],
            'venta_12' => (int) $montos['venta_12'],
            'flete' => (int) $montos['flete'],
            'venta_sin_flete' => (int) $montos['venta_sin_flete'],
            'costo_real' => (int) $montos['costo_real'],
            'utilidad_real' => (int) $montos['utilidad_real'],
            'flete_dex' => (int) $montos['flete_dex'],
            'flete_maestro' => (int) $montos['flete_maestro'],
            'utilidad' => (int) $montos['utilidad'],
            'comision_20' => $comision,
            'comision_a_pagar' => (int) $montos['comision_a_pagar'],
            'comision_pct_custom' => $pctCustom,
            'comision_pct_label' => $pctLabel,
            'pago' => $pago,
            'a_pagar' => $comision + $pago,
            'a_pagar_utilidad' => (int) $montos['comision_a_pagar'] + $pago,
            'seguimiento' => $seg,
        ];
        $fila->fecha_envio_oc_label = $this->formatoFechaEnvioOcFila($fila);

        return $fila;
    }

    /**
     * Líneas con código producto usable (mismo filtro que productos proveedor seleccionado).
     *
     * @param  Collection<int, NotaDetalle>|\Illuminate\Database\Eloquent\Collection<int, NotaDetalle>  $detalle
     * @return Collection<int, NotaDetalle>
     */
    private function lineasDetalleParaMontos($detalle): Collection
    {
        return collect($detalle)->filter(function (NotaDetalle $linea): bool {
            $item = trim((string) ($linea->prod_item ?? ''));

            return $item !== '' && $item !== '0';
        })->values();
    }

    /**
     * Totales de comisión de la nota (solo líneas no excluidas).
     *
     * @param  Collection<int, NotaDetalle>|\Illuminate\Database\Eloquent\Collection<int, NotaDetalle>  $detalle
     * @return array{venta:int,costo:int,venta_12:int,flete:int,flete_dex:int,flete_maestro:int,utilidad:int,comision:int,costo_real:int,venta_sin_flete:int,utilidad_real:int,comision_a_pagar:int}
     */
    private function montosNotaComision($detalle, float $factor, ?float $pctCustom): array
    {
        $venta = 0;
        $costo = 0;
        $venta12 = 0;
        $fleteDex = 0;
        $fleteMaestro = 0;
        $utilidad = 0;
        $costoReal = 0;

        foreach ($this->lineasDetalleParaMontos($detalle) as $linea) {
            $producto = $linea->relationLoaded('producto') ? $linea->producto : null;
            $m = $this->montosLineaComision($linea, $producto, $factor);
            if ($m['excluida']) {
                continue;
            }
            $venta += $m['venta'];
            $costo += $m['costo'];
            $venta12 += $m['venta_12'];
            $fleteDex += $m['flete_dex'];
            $fleteMaestro += $m['flete_maestro'];
            $utilidad += $m['utilidad'];
            $costoReal += $m['costo_real'];
        }

        if ($pctCustom !== null) {
            $comision = (int) round($venta12 * ($pctCustom / 100));
        } else {
            $comision = (int) round($utilidad * $this->porcentajeComision());
        }

        $reales = $this->montosUtilidadReal($costoReal);
        $flete = max(0, $venta - $reales['venta_sin_flete']);

        return [
            'venta' => $venta,
            'costo' => $costo,
            'venta_12' => $venta12,
            'flete' => $flete,
            'flete_dex' => $fleteDex,
            'flete_maestro' => $fleteMaestro,
            'utilidad' => $utilidad,
            'comision' => $comision,
            'costo_real' => $reales['costo_real'],
            'venta_sin_flete' => $reales['venta_sin_flete'],
            'utilidad_real' => $reales['utilidad_real'],
            'comision_a_pagar' => $this->comisionAPagar($utilidad, $pctCustom),
        ];
    }

    /**
     * Venta sin flete = redondeo(costo real × 1,2). Utilidad real = esa venta − costo real.
     * Flete (en montosNotaComision) = venta − venta sin flete, para cuadrar.
     *
     * @return array{costo_real:int,venta_sin_flete:int,utilidad_real:int}
     */
    private function montosUtilidadReal(int $costoReal): array
    {
        $costoReal = max(0, $costoReal);
        $ventaSinFlete = (int) round($costoReal * $this->factorComisionBase());
        $utilidadReal = $ventaSinFlete - $costoReal;

        return [
            'costo_real' => $costoReal,
            'venta_sin_flete' => $ventaSinFlete,
            'utilidad_real' => $utilidadReal,
        ];
    }

    /**
     * Comisión a pagar = % del ejecutivo (o 20%) sobre la utilidad de la nota/línea.
     */
    private function comisionAPagar(int $utilidad, ?float $pctCustom): int
    {
        $pct = $pctCustom !== null ? ($pctCustom / 100) : $this->porcentajeComision();

        return (int) round(max(0, $utilidad) * $pct);
    }

    /** 20% por defecto, o el % propio del ejecutivo (ej. 14%). */
    private function etiquetaPorcentajeComision(?float $pctCustom): string
    {
        if ($pctCustom !== null) {
            $texto = rtrim(rtrim(number_format($pctCustom, 2, ',', ''), '0'), ',');

            return $texto.'%';
        }

        return number_format($this->porcentajeComision() * 100, 0, ',', '').'%';
    }

    /**
     * Cálculo por línea: venta sin DEX ÷ factor → × 1.2; resta flete maestro de utilidad.
     *
     * @return array{
     *   excluida:bool,
     *   venta:int,
     *   costo:int,
     *   venta_12:int,
     *   dex_unitario:int,
     *   flete_dex:int,
     *   flete_maestro_unitario:int,
     *   flete_maestro:int,
     *   utilidad:int,
     *   costo_real:int
     * }
     */
    private function montosLineaComision(NotaDetalle $linea, mixed $producto, float $factor): array
    {
        $cantidad = max(0, (int) $linea->cantidad);
        $unitario = (int) $linea->prod_valor;
        $dexUnit = max(0, (int) ($linea->envio_dex_unitario ?? 0));
        $fleteMaestroUnit = 0;
        if ($producto && filter_var($producto->comision_flete_adicional ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $fleteMaestroUnit = max(0, (int) ($producto->flete_adicional_unitario ?? 0));
        }

        $excluida = filter_var($linea->excluir_comision ?? false, FILTER_VALIDATE_BOOLEAN);
        $ventaBruta = $unitario * $cantidad;
        $fleteDex = $dexUnit * $cantidad;
        $fleteMaestro = $fleteMaestroUnit * $cantidad;

        if ($excluida || $cantidad <= 0) {
            return [
                'excluida' => true,
                'venta' => $ventaBruta,
                'costo' => 0,
                'venta_12' => 0,
                'dex_unitario' => $dexUnit,
                'flete_dex' => $fleteDex,
                'flete_maestro_unitario' => $fleteMaestroUnit,
                'flete_maestro' => $fleteMaestro,
                'utilidad' => 0,
                'costo_real' => 0,
            ];
        }

        $factorSafe = $factor > 0 ? $factor : 1.22;
        $factorBase = $this->factorComisionBase();
        // Precio sin DEX embebido; luego se saca el flete del factor (1.22/1.30 → 1.2).
        $ventaSinDex = max(0, ($unitario - $dexUnit) * $cantidad);
        $costo = (int) round($ventaSinDex / $factorSafe);
        $venta12 = (int) round($costo * $factorBase);
        $utilidad = max(0, $venta12 - $costo - $fleteMaestro);
        $costoReal = max(0, (int) ($linea->prod_valor_costo ?? 0)) * $cantidad;

        return [
            'excluida' => false,
            'venta' => $ventaBruta,
            'costo' => $costo,
            'venta_12' => $venta12,
            'dex_unitario' => $dexUnit,
            'flete_dex' => $fleteDex,
            'flete_maestro_unitario' => $fleteMaestroUnit,
            'flete_maestro' => $fleteMaestro,
            'utilidad' => $utilidad,
            'costo_real' => $costoReal,
        ];
    }

    /**
     * @deprecated usar montosNotaComision
     * @param  Collection<int, NotaDetalle>|\Illuminate\Database\Eloquent\Collection<int, NotaDetalle>  $detalle
     */
    private function costoNota($detalle): int
    {
        $factor = round((float) config('cotiz.factor_precio_venta', 1.22), 2);

        return $this->montosNotaComision($detalle, $factor, null)['costo'];
    }

    /**
     * @deprecated usar montosNotaComision
     * @param  Collection<int, NotaDetalle>|\Illuminate\Database\Eloquent\Collection<int, NotaDetalle>  $detalle
     */
    private function ventaNota($detalle): int
    {
        return (int) $this->lineasDetalleParaMontos($detalle)
            ->reject(fn (NotaDetalle $linea) => filter_var($linea->excluir_comision ?? false, FILTER_VALIDATE_BOOLEAN))
            ->sum(fn (NotaDetalle $linea) => (int) $linea->prod_valor * (int) $linea->cantidad);
    }

    private function regionNombreNota(?Nota $nota): string
    {
        if ($nota === null) {
            return '—';
        }

        $nombre = trim((string) ($nota->nombre_region ?? ''));
        if ($nombre !== '') {
            return $nombre;
        }

        $region = $nota->region !== null ? (int) $nota->region : 0;
        if ($region > 0) {
            return CompraAgilRegionScope::nombreRegion($region);
        }

        return '—';
    }

    /**
     * Zona para resumen: región de la nota, o por factor si falta (1,22 = Metropolitana).
     */
    private function zonaResumenNota(?Nota $nota, float $factor): string
    {
        $region = $nota?->region !== null ? (int) $nota->region : 0;
        if ($region > 0) {
            return CompraAgilRegionScope::esMetropolitana($region)
                ? self::ZONA_METROPOLITANA
                : self::ZONA_REGION;
        }

        $factorRm = round((float) config('cotiz.factor_precio_venta_rm', 1.22), 2);

        return abs(round($factor, 2) - $factorRm) < 0.001
            ? self::ZONA_METROPOLITANA
            : self::ZONA_REGION;
    }

    /**
     * @return list<string>
     */
    private function encabezadosMontosComision(): array
    {
        return [
            'Costo',
            'Venta',
            'Venta 1.2',
            'Flete',
            '% comisión',
            'Venta sin flete',
            'Costo Real',
            "Utilidad Real\n(Venta sin Flete - Costo Real)",
            'Comisión',
            "Pago x\nCotización Realizada",
            'A pagar',
            "Utilidad\n(Venta 1.2 - Costo)",
            'Comisión',
            "Pago x\nCotización Realizada",
            'A pagar',
        ];
    }

    /**
     * @return list<int|string>
     */
    private function valoresMontosComision(object $fila): array
    {
        return [
            (int) $fila->costo,
            (int) $fila->venta,
            (int) $fila->venta_12,
            (int) $fila->flete,
            (string) $fila->comision_pct_label,
            (int) $fila->venta_sin_flete,
            (int) $fila->costo_real,
            (int) $fila->utilidad_real,
            (int) $fila->comision_20,
            (int) $fila->pago,
            (int) $fila->a_pagar,
            (int) $fila->utilidad,
            (int) $fila->comision_a_pagar,
            (int) $fila->pago,
            (int) $fila->a_pagar_utilidad,
        ];
    }

    /**
     * @param  list<string>  $headers
     * @param  callable(XlsxWriter): void  $escribirFilas
     */
    private function descargarExcelComisiones(string $filename, string $titulo, array $headers, callable $escribirFilas): StreamedResponse
    {
        return response()->streamDownload(function () use ($titulo, $headers, $escribirFilas) {
            set_time_limit(0);

            $writer = new XlsxWriter;
            $writer->openToFile('php://output');
            $writer->getCurrentSheet()->setName($titulo);

            foreach ($headers as $indice => $header) {
                $ancho = str_contains($header, "\n") || mb_strlen($header) > 16 ? 18 : 14;
                if ($indice < 3) {
                    $ancho = max($ancho, 16);
                }
                $writer->getCurrentSheet()->setColumnWidth($ancho, $indice + 1);
            }

            $this->encabezadosExcelComision = $headers;
            $this->escribirEncabezadoExcelComisiones($writer, $headers);
            $escribirFilas($writer);
            $writer->close();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @param  list<string>  $headers
     */
    private function escribirEncabezadoExcelComisiones(XlsxWriter $writer, array $headers): void
    {
        $base = (new Style)
            ->setFontBold()
            ->setShouldWrapText()
            ->setCellAlignment(CellAlignment::CENTER)
            ->setCellVerticalAlignment(CellVerticalAlignment::CENTER)
            ->setBackgroundColor('D9D9D9');
        $salmon = (clone $base)->setBackgroundColor('F8CBAD');
        $azul = (clone $base)->setBackgroundColor('DDEBF7');

        $cells = [];
        foreach ($headers as $indice => $header) {
            $cells[] = \OpenSpout\Common\Entity\Cell::fromValue($header, $this->estiloBloqueComision($headers, $indice, $base, $salmon, $azul));
        }

        $row = new Row($cells);
        $row->setHeight(36);
        $writer->addRow($row);
    }

    /**
     * @param  list<mixed>  $valores
     */
    private function escribirFilaExcelComisiones(XlsxWriter $writer, array $valores): void
    {
        $numero = (new Style)
            ->setFormat('#,##0')
            ->setCellAlignment(CellAlignment::RIGHT);
        $salmon = (clone $numero)->setBackgroundColor('F8CBAD');
        $azul = (clone $numero)->setBackgroundColor('DDEBF7');
        $textoSalmon = (new Style)
            ->setBackgroundColor('F8CBAD')
            ->setCellAlignment(CellAlignment::CENTER);

        $headers = $this->encabezadosExcelComision;
        $inicioMontos = array_search('Costo', $headers, true);
        $inicioMontos = $inicioMontos === false ? count($valores) : (int) $inicioMontos;
        $factor = (new Style)
            ->setFormat('0.00')
            ->setCellAlignment(CellAlignment::RIGHT);

        $cells = [];
        foreach ($valores as $indice => $valor) {
            $style = null;
            $offset = $indice - $inicioMontos;
            if ($offset >= 0 && $offset < count($this->encabezadosMontosComision())) {
                $bloque = $this->bloqueComisionPorOffset($offset);
                if ($bloque === 'salmon') {
                    $style = is_numeric($valor) ? $salmon : $textoSalmon;
                } elseif ($bloque === 'azul') {
                    $style = $azul;
                } elseif (is_int($valor) || is_float($valor)) {
                    $style = $numero;
                }
            } elseif (($headers[$indice] ?? '') === 'Factor') {
                $style = $factor;
            } elseif (is_int($valor) || is_float($valor)) {
                $style = $numero;
            }

            if (is_int($valor) || is_float($valor) || is_string($valor) || $valor === null) {
                $cells[] = \OpenSpout\Common\Entity\Cell::fromValue($valor, $style);
            } else {
                $cells[] = \OpenSpout\Common\Entity\Cell::fromValue((string) $valor, $style);
            }
        }

        $writer->addRow(new Row($cells));
    }

    /**
     * @param  list<string>  $headers
     */
    private function estiloBloqueComision(array $headers, int $indice, Style $base, Style $salmon, Style $azul): Style
    {
        $inicio = array_search('Costo', $headers, true);
        $offset = $inicio === false ? -1 : $indice - (int) $inicio;
        $bloque = $this->bloqueComisionPorOffset($offset);

        return match ($bloque) {
            'salmon' => $salmon,
            'azul' => $azul,
            default => $base,
        };
    }

    private function bloqueComisionPorOffset(int $offset): ?string
    {
        // % comisión + bloque real hasta el primer A pagar.
        if ($offset >= 4 && $offset <= 10) {
            return 'salmon';
        }
        // Utilidad, comisión, pago y segundo A pagar.
        if ($offset >= 11 && $offset <= 14) {
            return 'azul';
        }

        return null;
    }

    /**
     * Pista de separador para que Excel (doble clic) use ";".
     * El cuerpo va en Windows-1252: con sep=; Excel suele ignorar BOM UTF-8 y leer como ANSI.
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
}
