<?php

namespace App\Services;

use App\Enums\MaeprodSoftlandOrigen;
use App\Enums\VinculoOrigen;
use App\Models\AgileMaeprod;
use App\Models\Maeprod;
use App\Models\Nota;
use App\Models\NotaDetalle;
use App\Support\AgileDescripcion;
use App\Support\ProdValorFechaUi;
use App\Support\ProductCodeNormalizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class NotaDetalleService
{
    public function __construct(
        protected MaeprodBusquedaSimilitudService $busquedaSimilitud,
        protected AgileMaeprodService $agileMaeprodService,
        protected NotaAuditoriaService $auditoria,
        protected MaeprodSoftlandService $softlandService,
    ) {}

    public function lineasDeNota(Nota $nota): Collection
    {
        $lineas = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->orderBy('orden')
            ->get();

        $codigosProducto = $lineas
            ->map(fn (NotaDetalle $linea) => $linea->codigoProducto())
            ->filter()
            ->unique()
            ->values()
            ->all();

        $maeprods = $codigosProducto === []
            ? collect()
            : Maeprod::mapPorCodigos($codigosProducto);

        $agileIds = $lineas
            ->map(fn (NotaDetalle $linea) => trim((string) ($linea->prod_item_agile ?? '')))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $descripcionesAgile = $agileIds === []
            ? collect()
            : AgileMaeprod::query()
                ->whereIn('prod_item_agile', $agileIds)
                ->pluck('prod_descripcion_agile', 'prod_item_agile');

        // Contar repetidos en memoria (evita un GROUP BY extra a notasdetalle).
        $repetidosPorProd = $lineas->countBy(fn (NotaDetalle $linea) => $linea->prod_item);

        return $lineas
            ->map(function (NotaDetalle $linea) use ($descripcionesAgile, $repetidosPorProd, $maeprods) {
                return $this->mapearFilaLinea(
                    $linea,
                    $descripcionesAgile,
                    (int) ($repetidosPorProd[$linea->prod_item] ?? 0),
                    Maeprod::desdeMapa($maeprods, $linea->codigoProducto()),
                    productoYaResuelto: true,
                );
            });
    }

    /**
     * @return array<string, mixed>
     */
    public function filaLineaParaFormulario(Nota $nota, NotaDetalle $linea): array
    {
        $agileId = trim((string) ($linea->prod_item_agile ?? ''));
        $descripcionesAgile = $agileId === ''
            ? collect()
            : AgileMaeprod::query()
                ->where('prod_item_agile', $agileId)
                ->pluck('prod_descripcion_agile', 'prod_item_agile');

        $repetidos = (int) NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->where('prod_item', $linea->prod_item)
            ->count();

        return $this->mapearFilaLinea($linea, $descripcionesAgile, $repetidos, $linea->resolveProducto());
    }

    /**
     * @return array<string, mixed>
     */
    private function mapearFilaLinea(
        NotaDetalle $linea,
        Collection $descripcionesAgile,
        int $repetidos,
        ?Maeprod $producto = null,
        bool $productoYaResuelto = false,
    ): array {
        if (! $productoYaResuelto) {
            $producto ??= $linea->resolveProducto();
        }
        $codigoProducto = $linea->codigoProducto();

        [$fechaFmt, $fechaAntigua] = ProdValorFechaUi::textoYAntigua(
            $producto?->prod_valor_fecha
        );

        $agileId = trim((string) ($linea->prod_item_agile ?? ''));
        $descripcionAgile = trim((string) ($linea->prod_descripcion_agile ?? ''));
        if ($descripcionAgile === '' && $agileId !== '') {
            $descripcionAgile = trim((string) ($descripcionesAgile[$agileId] ?? ''));
        }

        $descripcionMaestro = trim((string) ($linea->prod_descripcion_maestro ?? ''));
        if ($descripcionMaestro === '') {
            $nombreProducto = trim((string) ($producto?->prod_nombre ?? ''));
            $descripcionMaestro = $nombreProducto !== '' ? $nombreProducto : $descripcionAgile;
        }

        $imageUrl = $producto?->imageUrl() ?? $linea->imagenRefUrl();

        return [
            'linea' => $linea,
            'prod_nombre' => $descripcionMaestro !== '' ? $descripcionMaestro : $codigoProducto,
            'prod_familia' => $producto?->prod_familia,
            'prod_imagen' => $imageUrl,
            'image_url' => $imageUrl,
            'prod_item_softland' => $producto?->prod_item_softland ?? '',
            'prod_item_agile' => $agileId,
            'prod_descripcion_agile' => $descripcionAgile,
            'prod_descripcion_maestro' => $descripcionMaestro,
            'observacion' => trim((string) ($linea->observacion ?? '')),
            'observacion_cliente' => trim((string) ($linea->observacion_cliente ?? '')),
            'peso_kg' => $producto?->peso_kg !== null ? (float) $producto->peso_kg : null,
            'pendiente_vinculo' => self::lineaPendienteVinculo($linea, $producto, $productoYaResuelto),
            'prod_valor_fecha' => $fechaFmt,
            'prod_valor_fecha_antigua' => $fechaAntigua,
            'total' => $linea->lineTotal(),
            'repetidos' => $repetidos,
        ];
    }

    /**
     * @return bool true si hubo cambio persistido en detalle y/o Softland
     */
    public function actualizarLinea(
        Nota $nota,
        string $prodItem,
        int $orden,
        array $datos,
        ?string $usuarioUpd = null,
    ): bool {
        return (bool) DB::transaction(function () use ($nota, $prodItem, $orden, $datos, $usuarioUpd) {
            try {
                $linea = $this->resolverLineaParaGuardar($nota, $prodItem, $orden);
            } catch (\InvalidArgumentException $e) {
                return $this->aplicarSoftlandSiProductoExiste($nota, $prodItem, $datos, $usuarioUpd, $e);
            }
            $prodItem = $linea->prod_item;
            $orden = (int) $linea->orden;

            $producto = Maeprod::encontrarPorCodigo((string) $prodItem);
            $prodValor = (int) ($datos['prod_valor'] ?? $linea->prod_valor);
            $cantidad = (int) ($datos['cantidad'] ?? $linea->cantidad);
            $costo = (int) ($datos['prod_valor_costo'] ?? $linea->prod_valor_costo);

            $softlandCambio = false;
            // Precios solo en la nota; Softland sí actualiza el maestro (con auditoría).
            if ($producto && array_key_exists('prod_item_softland', $datos)) {
                $softlandCambio = $this->softlandService->aplicar(
                    $producto,
                    (string) $datos['prod_item_softland'],
                    $usuarioUpd,
                    MaeprodSoftlandOrigen::COTIZACION,
                    (int) $nota->nronota,
                );
            }

            $lineaUpdates = [
                'prod_valor' => $prodValor,
                'cantidad' => $cantidad,
                'prod_valor_costo' => $costo,
            ];

            if (array_key_exists('prod_descripcion_maestro', $datos)) {
                $lineaUpdates['prod_descripcion_maestro'] = AgileDescripcion::paraDetalle(
                    (string) $datos['prod_descripcion_maestro'],
                );
            }

            if (array_key_exists('observacion', $datos)) {
                $obs = trim((string) $datos['observacion']);
                $lineaUpdates['observacion'] = $obs !== '' ? $obs : null;
            }

            if (array_key_exists('observacion_cliente', $datos)) {
                $obsCliente = trim((string) $datos['observacion_cliente']);
                $lineaUpdates['observacion_cliente'] = $obsCliente !== '' ? $obsCliente : null;
            }

            if (array_key_exists('excluir_comision', $datos)) {
                $lineaUpdates['excluir_comision'] = filter_var($datos['excluir_comision'], FILTER_VALIDATE_BOOLEAN);
            }

            if (array_key_exists('envio_dex_unitario', $datos)) {
                $lineaUpdates['envio_dex_unitario'] = max(0, (int) $datos['envio_dex_unitario']);
            }

            if (! $this->lineaTieneCambios($linea, $lineaUpdates)) {
                return $softlandCambio;
            }

            NotaDetalle::query()
                ->where('nronota', $nota->nronota)
                ->where('prod_item', $prodItem)
                ->where('orden', $orden)
                ->update($lineaUpdates);

            $actualizada = NotaDetalle::query()
                ->where('nronota', $nota->nronota)
                ->where('prod_item', $prodItem)
                ->where('orden', $orden)
                ->first();

            if ($actualizada) {
                $this->sincronizarVinculoAgileMaeprod($actualizada, $usuarioUpd, VinculoOrigen::MANUAL);
            }

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    private function lineaTieneCambios(NotaDetalle $linea, array $updates): bool
    {
        foreach ($updates as $campo => $nuevo) {
            $actual = $linea->{$campo};

            if (in_array($campo, ['prod_valor', 'cantidad', 'prod_valor_costo', 'envio_dex_unitario'], true)) {
                if ((int) $actual !== (int) $nuevo) {
                    return true;
                }

                continue;
            }

            if ($campo === 'excluir_comision') {
                if ((bool) $actual !== (bool) $nuevo) {
                    return true;
                }

                continue;
            }

            if ($campo === 'prod_descripcion_maestro') {
                $actualNorm = AgileDescripcion::paraDetalle((string) ($actual ?? ''));
                if ($actualNorm !== $nuevo) {
                    return true;
                }

                continue;
            }

            if (in_array($campo, ['observacion', 'observacion_cliente'], true)) {
                $actualNorm = trim((string) ($actual ?? ''));
                $actualNorm = $actualNorm !== '' ? $actualNorm : null;
                if ($actualNorm !== $nuevo) {
                    return true;
                }

                continue;
            }

            if ($actual !== $nuevo) {
                return true;
            }
        }

        return false;
    }

    /**
     * Persiste agilemaeprod aprendiendo descripción → prod_item (no por codigo_producto MP).
     */
    public function sincronizarVinculoAgileMaeprod(
        NotaDetalle $linea,
        ?string $usuario = null,
        VinculoOrigen $origen = VinculoOrigen::SISTEMA,
    ): void {
        $descripcionAgile = trim((string) ($linea->prod_descripcion_agile ?? ''));
        $agileId = trim((string) ($linea->prod_item_agile ?? ''));

        if ($descripcionAgile === '' && $agileId === '') {
            return;
        }

        $codigoInterno = $linea->codigoProducto();
        if (
            $codigoInterno === ''
            || $codigoInterno === '0'
            || $codigoInterno === $agileId
            || self::esCodigoNokPendiente($codigoInterno)
            || self::esObservacionPack($linea->observacion)
        ) {
            return;
        }

        if ($descripcionAgile !== '') {
            $this->agileMaeprodService->registrarSiNoExiste($agileId, $descripcionAgile);
        }

        if (! Maeprod::query()->where('prod_item', $codigoInterno)->exists()) {
            return;
        }

        $nronota = (int) ($linea->nronota ?? 0);

        $this->agileMaeprodService->vincularCodigoInternoConDescripcion(
            $agileId,
            $codigoInterno,
            $descripcionAgile !== '' ? $descripcionAgile : null,
            $agileId !== '' ? $agileId : null,
            $usuario,
            $origen,
            $nronota > 0 ? $nronota : null,
        );
    }

    /**
     * Confirma aprendizaje descripción Agile → prod_item según el estado actual de la nota.
     * Usado al grabar (vía actualizarLinea) y al generar PDF.
     */
    public function confirmarAprendizajeDeNota(
        Nota $nota,
        ?string $usuario = null,
        VinculoOrigen $origen = VinculoOrigen::MANUAL,
    ): int {
        $lineas = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->orderBy('orden')
            ->get();

        $confirmadas = 0;
        foreach ($lineas as $linea) {
            if (self::lineaPendienteVinculo($linea)) {
                continue;
            }

            $codigo = $linea->codigoProducto();
            $desc = trim((string) ($linea->prod_descripcion_agile ?? ''));
            if ($codigo === '' || $desc === '') {
                continue;
            }

            $this->sincronizarVinculoAgileMaeprod($linea, $usuario, $origen);
            $confirmadas++;
        }

        return $confirmadas;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lineas
     * @return array{actualizadas: int, omitidas: int, recibidas: int, fallidas: list<string>}
     */
    public function guardarLineas(Nota $nota, array $lineas, ?string $usuarioUpd = null): array
    {
        $actualizadas = 0;
        $omitidas = 0;
        $recibidas = 0;
        $fallidas = [];

        foreach ($lineas as $data) {
            if (empty($data['prod_item']) || ! isset($data['orden'])) {
                continue;
            }
            $recibidas++;
            try {
                if ($this->actualizarLinea(
                    $nota,
                    (string) $data['prod_item'],
                    (int) $data['orden'],
                    $data,
                    $usuarioUpd,
                )) {
                    $actualizadas++;
                } else {
                    $omitidas++;
                }
            } catch (\InvalidArgumentException $e) {
                $fallidas[] = $e->getMessage();
            }
        }

        if ($actualizadas > 0) {
            $this->auditoria->registrarModificar($nota, $usuarioUpd, 'Modificación de líneas');
        }

        if ($fallidas !== [] && $actualizadas === 0 && $omitidas === 0) {
            throw new \InvalidArgumentException($fallidas[0]);
        }

        return [
            'actualizadas' => $actualizadas,
            'omitidas' => $omitidas,
            'recibidas' => $recibidas,
            'fallidas' => $fallidas,
        ];
    }

    /**
     * Precio de venta de la nota: costo × factor (sin tocar maeprod).
     */
    /**
     * Costo de un producto sin costo en el maestro: su precio ya trae el factor de la Metropolitana,
     * así que se descuenta. Se busca el costo que con ese factor devuelve exactamente el precio.
     */
    public static function costoDesdePrecioRm(int $precio): int
    {
        $factor = round((float) config('cotiz.factor_precio_venta_rm', 1.22), 2);
        if ($precio <= 0 || $factor <= 0) {
            return 0;
        }
        $costo = (int) round($precio / $factor);
        foreach ([$costo, $costo - 1, $costo + 1] as $candidato) {
            if ($candidato > 0 && (int) round($candidato * $factor) === $precio) {
                return $candidato;
            }
        }

        return max(1, $costo);
    }

    public function precioVentaSegunFactor(Nota $nota, int $costo, ?int $fallbackCatalogo = null, ?float $factorOverride = null): int
    {
        $factor = $factorOverride !== null
            ? round($factorOverride, 2)
            : round((float) ($nota->factor_precio_venta ?? config('cotiz.factor_precio_venta', 1.22)), 2);

        if ($costo > 0 && $factor > 0) {
            return (int) round($costo * $factor);
        }

        return (int) ($fallbackCatalogo ?? 0);
    }

    /**
     * @return array{ok: int, total: int, factor: float, lineas: array<int, array{orden: int, prod_item: string, prod_valor: int, prod_valor_costo: int, subtotal: int}>}
     */
    public function aplicarFactorPrecioVenta(Nota $nota, float $factor, ?string $usuarioUpd = null, bool $factorManual = false): array
    {
        return DB::transaction(function () use ($nota, $factor, $usuarioUpd, $factorManual) {
            $factor = round($factor, 2);
            $nota->update(['factor_precio_venta' => $factor] + $nota->registroFactorAdmin($factor, $usuarioUpd, $factorManual));

            $lineas = NotaDetalle::query()
                ->where('nronota', $nota->nronota)
                ->orderBy('orden')
                ->get();

            $okCount = 0;
            $actualizadas = [];

            foreach ($lineas as $linea) {
                $costo = (int) ($linea->prod_valor_costo ?? 0);
                $valorActual = (int) $linea->prod_valor;
                $nuevoValor = $costo > 0
                    ? $this->precioVentaSegunFactor($nota, $costo, $valorActual, $factor)
                    : $valorActual;

                $this->actualizarLinea($nota, $linea->prod_item, (int) $linea->orden, [
                    'prod_valor' => $nuevoValor,
                    'cantidad' => $linea->cantidad,
                    'prod_valor_costo' => $costo,
                    'prod_item_softland' => $linea->resolveProducto()?->prod_item_softland ?? '',
                ], $usuarioUpd);

                $actualizadas[] = [
                    'orden' => (int) $linea->orden,
                    'prod_item' => (string) $linea->prod_item,
                    'prod_valor' => $nuevoValor,
                    'prod_valor_costo' => $costo,
                    'subtotal' => $nuevoValor * (int) $linea->cantidad,
                ];

                $okCount++;
            }

            $this->auditoria->registrarModificar($nota, $usuarioUpd, 'Aplicación de factor de precio');

            return [
                'ok' => $okCount,
                'total' => $lineas->count(),
                'factor' => $factor,
                'lineas' => $actualizadas,
            ];
        });
    }

    public function agregarLinea(
        Nota $nota,
        string $prodItem,
        int $cantidad,
        int $prodValor,
        ?int $prodValorCosto = null,
        ?string $usuarioUpd = null,
        ?string $prodItemAgile = null,
        ?string $prodDescripcionAgile = null,
    ): NotaDetalle {
        return DB::transaction(function () use ($nota, $prodItem, $cantidad, $prodValor, $prodValorCosto, $usuarioUpd, $prodItemAgile, $prodDescripcionAgile) {
            $producto = Maeprod::encontrarPorCodigo($prodItem);
            $prodItem = trim((string) ($producto?->prod_item ?? $prodItem));
            $costo = $prodValorCosto ?? $producto?->prod_valor_costo ?? 0;

            $orden = ((int) NotaDetalle::query()
                ->where('nronota', $nota->nronota)
                ->max('orden')) + 1;

            $agileId = trim((string) $prodItemAgile);
            $agileDesc = trim((string) $prodDescripcionAgile);
            // Vinculado: descripción maestro = nombre maeprod. Sin nombre (o sin vínculo): copiar Agile.
            $nombreMaestro = trim((string) ($producto?->prod_nombre ?? ''));
            $descripcionMaestro = $nombreMaestro !== ''
                ? $nombreMaestro
                : ($agileDesc !== '' ? $agileDesc : null);

            $detalle = NotaDetalle::create([
                'nronota' => $nota->nronota,
                'prod_item' => trim($prodItem),
                'prod_valor' => $prodValor,
                'cantidad' => $cantidad,
                'fechahora' => now(),
                'orden' => $orden ?: 1,
                'prod_valor_costo' => $costo,
                'prod_item_agile' => $agileId !== '' ? $agileId : null,
                'prod_descripcion_agile' => $agileDesc !== '' ? $agileDesc : null,
                'prod_descripcion_maestro' => $descripcionMaestro,
            ]);

            $this->auditoria->registrarModificar($nota, $usuarioUpd, 'Alta de línea de producto');

            return $detalle;
        });
    }

    public static function esCodigoNokPendiente(string $prodItem): bool
    {
        return str_starts_with(strtoupper(trim($prodItem)), 'NOK-');
    }

    /**
     * Prefijo de sitio para códigos pendientes: Reicol = RE, Romulo = RO.
     * Se resuelve por cotiz.empresa_rut vs reicol_rut / romulo_rut.
     */
    public static function prefijoSitioNok(): string
    {
        $normalizar = static function (string $rut): string {
            return strtoupper((string) preg_replace('/[^0-9Kk]/', '', $rut));
        };

        $empresa = $normalizar((string) config('cotiz.empresa_rut', ''));
        $romulo = $normalizar((string) config('cotiz.romulo_rut', '76.185.139-K'));
        $reicol = $normalizar((string) config('cotiz.reicol_rut', '76.356.855-5'));

        if ($empresa !== '' && $empresa === $romulo) {
            return 'RO';
        }

        if ($empresa !== '' && $empresa === $reicol) {
            return 'RE';
        }

        // Instancia por defecto del proyecto = Reicol.
        return 'RE';
    }

    /**
     * Línea que cotiza un pack de N con N unidades del producto: su precio no es el del producto,
     * así que no se aprende como vínculo 1 a 1 descripción → producto.
     */
    public static function observacionPack(int $unidades, string $prodItem): string
    {
        return "Pack de {$unidades}: se cotizan {$unidades} x {$prodItem} por cada unidad solicitada.";
    }

    public static function esObservacionPack(?string $observacion): bool
    {
        return preg_match('/^Pack de \d+:/', trim((string) $observacion)) === 1;
    }

    /**
     * Código temporal sin match en maestro: NOK-{RE|RO}-{nronota}-{orden}.
     */
    public static function codigoNokParaOrden(int $orden, int $nronota = 0): string
    {
        $orden = max(1, $orden);
        $nronota = max(0, $nronota);

        return 'NOK-'.self::prefijoSitioNok().'-'.$nronota.'-'.$orden;
    }

    public static function lineaPendienteVinculo(
        NotaDetalle $linea,
        ?Maeprod $producto = null,
        bool $productoYaResuelto = false,
    ): bool {
        $agile = trim((string) ($linea->prod_item_agile ?? ''));
        if ($agile === '') {
            return false;
        }

        $codigo = trim((string) $linea->prod_item);
        if ($codigo === '' || $codigo === '0' || $codigo === $agile) {
            return true;
        }

        if (self::esCodigoNokPendiente($codigo)) {
            return true;
        }

        if ($productoYaResuelto) {
            return $producto === null;
        }

        return ($producto ?? $linea->resolveProducto()) === null;
    }

    /**
     * Línea sin match en maestro: código NOK-{RE|RO}-{nronota}-{orden}, descripción Agile en la línea.
     * No crea maeprod ni guarda aprendizaje de vínculo.
     */
    public function agregarLineaAgilePendiente(
        Nota $nota,
        string $idAgile,
        string $descripcionAgile,
        int $cantidad,
        ?string $usuarioUpd = null,
    ): NotaDetalle {
        return DB::transaction(function () use ($nota, $idAgile, $descripcionAgile, $cantidad, $usuarioUpd) {
            $orden = ((int) NotaDetalle::query()
                ->where('nronota', $nota->nronota)
                ->max('orden')) + 1;
            if ($orden < 1) {
                $orden = 1;
            }

            $prodItem = self::codigoNokParaOrden($orden, (int) $nota->nronota);
            $agileId = trim($idAgile);
            $agileDesc = trim($descripcionAgile);

            $detalle = NotaDetalle::create([
                'nronota' => $nota->nronota,
                'prod_item' => $prodItem,
                'prod_valor' => 0,
                'cantidad' => max(1, $cantidad),
                'fechahora' => now(),
                'orden' => $orden,
                'prod_valor_costo' => 0,
                'prod_item_agile' => $agileId !== '' ? $agileId : null,
                'prod_descripcion_agile' => $agileDesc !== '' ? $agileDesc : null,
                'prod_descripcion_maestro' => $agileDesc !== '' ? $agileDesc : null,
            ]);

            $this->auditoria->registrarModificar($nota, $usuarioUpd, 'Alta de línea pendiente Agile');

            return $detalle;
        });
    }

    /**
     * Alta masiva de líneas (import Compra Ágil): un MAX(orden), maeprod en batch
     * e inserts por chunk. Sin auditoría: el alta masiva no es un “cambio” manual.
     *
     * @param  list<array{
     *   pendiente?: bool,
     *   prod_item?: string,
     *   cantidad: int,
     *   prod_valor?: int,
     *   prod_valor_costo?: int,
     *   prod_item_agile?: string|null,
     *   prod_descripcion_agile?: string|null,
     *   prod_nombre?: string|null,
     *   observacion?: string|null
     * }>  $lineas  pendiente puede traer prod_valor_costo/prod_valor (referencia de precio externa)
     */
    public function agregarLineasImportacionLote(Nota $nota, array $lineas): int
    {
        if ($lineas === []) {
            return 0;
        }

        return (int) DB::transaction(function () use ($nota, $lineas) {
            $orden = ((int) NotaDetalle::query()
                ->where('nronota', $nota->nronota)
                ->max('orden')) + 1;
            if ($orden < 1) {
                $orden = 1;
            }

            $codigos = [];
            foreach ($lineas as $linea) {
                if (! empty($linea['pendiente'])) {
                    continue;
                }
                $codigo = trim((string) ($linea['prod_item'] ?? ''));
                if ($codigo !== '') {
                    $codigos[$codigo] = true;
                }
            }

            $maeprods = $codigos === []
                ? collect()
                : Maeprod::mapPorCodigos(array_keys($codigos));

            $ahora = now();
            $rows = [];

            foreach ($lineas as $linea) {
                $agileId = trim((string) ($linea['prod_item_agile'] ?? ''));
                $agileDesc = AgileDescripcion::paraDetalle($linea['prod_descripcion_agile'] ?? null);
                $cantidad = max(1, (int) ($linea['cantidad'] ?? 1));
                $observacion = trim((string) ($linea['observacion'] ?? ''));

                if (! empty($linea['pendiente'])) {
                    $prodItem = self::codigoNokParaOrden($orden, (int) $nota->nronota);
                    $row = [
                        'nronota' => $nota->nronota,
                        'prod_item' => $prodItem,
                        'prod_valor' => max(0, (int) ($linea['prod_valor'] ?? 0)),
                        'cantidad' => $cantidad,
                        'fechahora' => $ahora,
                        'orden' => $orden,
                        'prod_valor_costo' => max(0, (int) ($linea['prod_valor_costo'] ?? 0)),
                        'prod_item_agile' => $agileId !== '' ? $agileId : null,
                        'prod_descripcion_agile' => $agileDesc,
                        'prod_descripcion_maestro' => $agileDesc,
                    ];
                    $imagenRef = trim((string) ($linea['imagen_ref'] ?? ''));
                    if ($imagenRef !== '') {
                        $row['imagen_ref'] = mb_substr($imagenRef, 0, 300);
                    }
                } else {
                    $prodItem = trim((string) ($linea['prod_item'] ?? ''));
                    /** @var Maeprod|null $producto */
                    $producto = Maeprod::desdeMapa($maeprods, $prodItem);
                    if ($producto) {
                        $prodItem = trim((string) $producto->prod_item);
                    }
                    $costo = array_key_exists('prod_valor_costo', $linea)
                        ? (int) $linea['prod_valor_costo']
                        : (int) ($producto?->prod_valor_costo ?? 0);
                    $nombreMaestro = trim((string) ($producto?->prod_nombre ?? $linea['prod_nombre'] ?? ''));
                    $descripcionMaestro = $nombreMaestro !== ''
                        ? AgileDescripcion::paraDetalle($nombreMaestro)
                        : $agileDesc;

                    $row = [
                        'nronota' => $nota->nronota,
                        'prod_item' => $prodItem,
                        'prod_valor' => (int) ($linea['prod_valor'] ?? 0),
                        'cantidad' => $cantidad,
                        'fechahora' => $ahora,
                        'orden' => $orden,
                        'prod_valor_costo' => $costo,
                        'prod_item_agile' => $agileId !== '' ? $agileId : null,
                        'prod_descripcion_agile' => $agileDesc,
                        'prod_descripcion_maestro' => $descripcionMaestro,
                    ];
                }

                if ($observacion !== '') {
                    $row['observacion'] = $observacion;
                }
                $rows[] = $row;
                $orden++;
            }

            // insert() por chunk exige las mismas columnas en todas las filas.
            foreach (['observacion', 'imagen_ref'] as $columna) {
                if ($this->algunaTieneColumna($rows, $columna)) {
                    foreach ($rows as $i => $row) {
                        $rows[$i][$columna] ??= null;
                    }
                }
            }

            foreach (array_chunk($rows, 100) as $chunk) {
                NotaDetalle::query()->insert($chunk);
            }

            return count($rows);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function algunaTieneColumna(array $rows, string $columna): bool
    {
        foreach ($rows as $row) {
            if (array_key_exists($columna, $row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{
     *   prod_item: string,
     *   prod_nombre: string,
     *   prod_valor: int,
     *   prod_valor_costo: int,
     *   prod_valor_fecha_fmt: string,
     *   prod_valor_fecha_antigua: bool,
     *   subtotal: int
     * }
     */
    public function vincularLineaAgile(
        Nota $nota,
        int $orden,
        string $prodItemAgile,
        string $prodItemInterno,
        ?string $usuarioUpd = null,
        ?int $prodValor = null,
        ?float $factorOverride = null,
        ?string $prodItemAnterior = null,
    ): array {
        $agileId = trim($prodItemAgile);
        $codigo = trim($prodItemInterno);
        $prodItemAnterior = trim((string) $prodItemAnterior);

        if ($codigo === '' || $codigo === '0') {
            throw new \InvalidArgumentException('Debe seleccionar un producto del maestro.');
        }

        if ($agileId !== '') {
            $linea = NotaDetalle::query()
                ->where('nronota', $nota->nronota)
                ->where('orden', $orden)
                ->where('prod_item_agile', $agileId)
                ->first();
            if (! $linea) {
                throw new \InvalidArgumentException('Línea Agile no encontrada.');
            }
        } else {
            $linea = $this->resolverLineaPorOrden(
                $nota,
                $orden,
                $prodItemAnterior !== '' ? $prodItemAnterior : null,
            );
        }

        $producto = Maeprod::encontrarPorCodigo($codigo);
        if (! $producto) {
            throw new \InvalidArgumentException('Producto no encontrado.');
        }

        $codigo = trim((string) $producto->prod_item);

        $costo = (int) ($producto->prod_valor_costo ?? 0);
        if ($costo <= 0) {
            $costo = (int) ($producto->prod_valor ?? 0);
        }

        $valor = $prodValor ?? $this->precioVentaSegunFactor(
            $nota,
            $costo,
            (int) ($producto->prod_valor ?? 0),
            $factorOverride,
        );

        return DB::transaction(function () use ($nota, $linea, $agileId, $codigo, $producto, $costo, $valor, $usuarioUpd) {
            $nombreMaestro = trim((string) $producto->prod_nombre);
            $descripcionMaestro = $nombreMaestro !== ''
                ? $nombreMaestro
                : trim((string) ($linea->prod_descripcion_maestro ?? ''));

            $payload = [
                'nronota' => $nota->nronota,
                'prod_item' => $codigo,
                'prod_valor' => $valor,
                'cantidad' => (int) $linea->cantidad,
                'fechahora' => $linea->fechahora ?? now(),
                'orden' => (int) $linea->orden,
                'prod_valor_costo' => $costo,
                'prod_item_agile' => $linea->prod_item_agile,
                'prod_descripcion_agile' => $linea->prod_descripcion_agile,
                'prod_descripcion_maestro' => $descripcionMaestro !== '' ? $descripcionMaestro : null,
                'observacion' => $linea->observacion,
                'observacion_cliente' => $linea->observacion_cliente,
            ];

            if ($linea->prod_item !== $codigo) {
                NotaDetalle::query()
                    ->where('nronota', $nota->nronota)
                    ->where('prod_item', $linea->prod_item)
                    ->where('orden', $linea->orden)
                    ->delete();

                NotaDetalle::query()->create($payload);
            } else {
                NotaDetalle::query()
                    ->where('nronota', $nota->nronota)
                    ->where('prod_item', $codigo)
                    ->where('orden', $linea->orden)
                    ->update([
                        'prod_valor' => $valor,
                        'prod_valor_costo' => $costo,
                        'prod_descripcion_maestro' => $payload['prod_descripcion_maestro'],
                    ]);
            }

            $actualizada = NotaDetalle::query()
                ->where('nronota', $nota->nronota)
                ->where('orden', (int) $linea->orden)
                ->where('prod_item', $codigo)
                ->first();
            if (! $actualizada) {
                throw new \InvalidArgumentException('No se pudo actualizar la línea del detalle.');
            }

            $this->auditoria->registrarModificar(
                $nota,
                $usuarioUpd,
                $agileId !== '' ? 'Vinculación de línea Agile' : 'Cambio de producto en línea',
            );

            // Aprendizaje se confirma al grabar o al generar PDF (no al seleccionar).
            // Precios de la nota no se vuelcan a maeprod.

            [$fechaFmt, $fechaAntigua] = ProdValorFechaUi::textoYAntigua($producto->prod_valor_fecha);

            return [
                'prod_item' => $codigo,
                'prod_item_softland' => (string) ($producto->prod_item_softland ?? ''),
                'prod_nombre' => (string) $producto->prod_nombre,
                'prod_descripcion_maestro' => $actualizada->prod_descripcion_maestro,
                'prod_valor' => $valor,
                'prod_valor_costo' => $costo,
                'prod_valor_fecha_fmt' => $fechaFmt,
                'prod_valor_fecha_antigua' => $fechaAntigua,
                'prod_item_agile' => $linea->prod_item_agile,
                'prod_descripcion_agile' => $linea->prod_descripcion_agile,
                'image_url' => $producto->imageUrl(),
                'peso_kg' => $producto->peso_kg !== null ? (float) $producto->peso_kg : null,
                'subtotal' => $valor * (int) $linea->cantidad,
            ];
        });
    }

    public function eliminarLinea(Nota $nota, int $orden, ?string $prodItem = null, ?string $usuarioUpd = null): void
    {
        DB::transaction(function () use ($nota, $orden, $prodItem, $usuarioUpd) {
            $linea = $this->resolverLineaPorOrden($nota, $orden, $prodItem);

            $eliminadas = NotaDetalle::query()
                ->where('nronota', $nota->nronota)
                ->where('prod_item', $linea->prod_item)
                ->where('orden', (int) $linea->orden)
                ->delete();

            if ($eliminadas === 0) {
                throw new \InvalidArgumentException('Línea no encontrada.');
            }

            $quedan = NotaDetalle::query()
                ->where('nronota', $nota->nronota)
                ->orderBy('orden')
                ->get();

            $this->persistirOrdenLineas($nota->nronota, $quedan);
            $this->auditoria->registrarModificar($nota, $usuarioUpd, 'Eliminación de línea');
        });
    }

    /**
     * @return list<array{prod_item: string, orden: int, prod_item_agile: string|null}>
     */
    public function lineasOrdenJson(Nota $nota): array
    {
        return NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->orderBy('orden')
            ->get(['prod_item', 'orden', 'prod_item_agile'])
            ->map(fn (NotaDetalle $linea) => [
                'prod_item' => $linea->prod_item,
                'orden' => (int) $linea->orden,
                'prod_item_agile' => $linea->prod_item_agile,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{total: int, con_agile: int, sin_agile: int}
     */
    public function resumenLineasNota(Nota $nota): array
    {
        $lineas = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->get(['prod_item_agile']);

        return $this->resumenDesdeColeccionLineas($lineas);
    }

    /**
     * Resumen a partir de filas ya mapeadas por lineasDeNota() (evita reconsultar BD).
     *
     * @param  Collection<int, array<string, mixed>|NotaDetalle>  $lineas
     * @return array{total: int, con_agile: int, sin_agile: int}
     */
    public function resumenDesdeColeccionLineas(Collection $lineas): array
    {
        $conAgile = $lineas->filter(function ($linea): bool {
            if ($linea instanceof NotaDetalle) {
                return trim((string) ($linea->prod_item_agile ?? '')) !== '';
            }

            $agile = $linea['prod_item_agile'] ?? '';

            return trim((string) $agile) !== '';
        })->count();
        $total = $lineas->count();

        return [
            'total' => $total,
            'con_agile' => $conAgile,
            'sin_agile' => $total - $conAgile,
        ];
    }

    public function eliminarTodasLineasAgile(Nota $nota): int
    {
        $lineas = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->orderBy('orden')
            ->get();

        $aEliminar = $lineas->filter(function (NotaDetalle $linea) {
            return trim((string) ($linea->prod_item_agile ?? '')) !== '';
        });

        $eliminadas = $aEliminar->count();
        if ($eliminadas === 0) {
            return 0;
        }

        $quedan = $lineas->reject(
            fn (NotaDetalle $linea) => trim((string) ($linea->prod_item_agile ?? '')) !== ''
        )->values();

        DB::transaction(function () use ($nota, $aEliminar, $quedan) {
            foreach ($aEliminar as $linea) {
                NotaDetalle::query()
                    ->where('nronota', $nota->nronota)
                    ->where('prod_item', $linea->prod_item)
                    ->where('orden', (int) $linea->orden)
                    ->delete();
            }

            if ($quedan->isNotEmpty()) {
                $this->persistirOrdenLineas($nota->nronota, $quedan);
            }
        });

        return $eliminadas;
    }

    /**
     * @param  array<int, string>  $idsAgile
     * @return array<int, string>
     */
    public function idsAgileExistentesEnNota(Nota $nota, array $idsAgile): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($id) => trim((string) $id),
            $idsAgile,
        ))));

        if ($ids === []) {
            return [];
        }

        return NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->whereNotNull('prod_item_agile')
            ->get()
            ->map(fn (NotaDetalle $linea) => trim((string) $linea->prod_item_agile))
            ->filter(fn (string $agile) => $agile !== '' && in_array($agile, $ids, true))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $idsAgile
     */
    public function eliminarLineasPorAgileIds(Nota $nota, array $idsAgile): int
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($id) => trim((string) $id),
            $idsAgile,
        ))));

        if ($ids === []) {
            return 0;
        }

        $lineas = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->orderBy('orden')
            ->get();

        $quedan = $lineas->filter(function (NotaDetalle $linea) use ($ids) {
            $agile = trim((string) ($linea->prod_item_agile ?? ''));

            return $agile === '' || ! in_array($agile, $ids, true);
        })->values();

        $eliminadas = $lineas->count() - $quedan->count();
        if ($eliminadas === 0) {
            return 0;
        }

        $aEliminar = $lineas->reject(function (NotaDetalle $linea) use ($ids) {
            $agile = trim((string) ($linea->prod_item_agile ?? ''));

            return $agile === '' || ! in_array($agile, $ids, true);
        });

        DB::transaction(function () use ($nota, $aEliminar, $quedan) {
            foreach ($aEliminar as $linea) {
                NotaDetalle::query()
                    ->where('nronota', $nota->nronota)
                    ->where('prod_item', $linea->prod_item)
                    ->where('orden', (int) $linea->orden)
                    ->delete();
            }

            if ($quedan->isNotEmpty()) {
                $this->persistirOrdenLineas($nota->nronota, $quedan);
            }
        });

        return $eliminadas;
    }

    public function cambiarOrden(Nota $nota, string $prodItem, int $ordenAnterior, int $ordenNuevo): void
    {
        if ($ordenNuevo < 1) {
            throw new \InvalidArgumentException('El valor debe ser mayor a 0.');
        }

        $lineas = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->orderBy('orden')
            ->get()
            ->values();

        $totalLineas = $lineas->count();

        if ($ordenNuevo > $totalLineas) {
            throw new \InvalidArgumentException('El valor debe ser menor o igual al último número de orden.');
        }

        if ($ordenAnterior === $ordenNuevo) {
            return;
        }

        $lineaObjetivo = $this->resolverLineaPorOrden($nota, $ordenAnterior, $prodItem);

        $fromIndex = $lineas->search(
            fn (NotaDetalle $linea) => $linea->prod_item === $lineaObjetivo->prod_item
                && (int) $linea->orden === (int) $lineaObjetivo->orden
        );

        if ($fromIndex === false) {
            throw new \InvalidArgumentException('Línea no encontrada.');
        }

        $moving = $lineas->splice($fromIndex, 1)->first();
        $toIndex = max(0, min($ordenNuevo - 1, $lineas->count()));
        $lineas->splice($toIndex, 0, [$moving]);

        DB::transaction(fn () => $this->persistirOrdenLineas($nota->nronota, $lineas));
    }

    public function moverLineaRelativo(Nota $nota, string $prodItem, int $orden, int $delta): void
    {
        if ($delta === 0) {
            return;
        }

        $this->cambiarOrden($nota, $prodItem, $orden, $orden + $delta);
    }

    /**
     * Reasigna orden sin borrar filas (la PK incluye orden; dos fases con valores negativos).
     *
     * @param  Collection<int, NotaDetalle>  $lineasOrdenadas
     */
    private function persistirOrdenLineas(int $nronota, Collection $lineasOrdenadas): void
    {
        $lineas = $lineasOrdenadas->values();

        if ($lineas->isEmpty()) {
            NotaDetalle::query()->where('nronota', $nronota)->delete();

            return;
        }

        foreach ($lineas as $index => $linea) {
            $tempOrden = -($index + 1);
            $actualizado = NotaDetalle::query()
                ->where('nronota', $nronota)
                ->where('prod_item', $linea->prod_item)
                ->where('orden', (int) $linea->orden)
                ->update(['orden' => $tempOrden]);

            if ($actualizado === 0) {
                throw new \InvalidArgumentException('Línea no encontrada al reordenar.');
            }
        }

        foreach ($lineas as $index => $linea) {
            $finalOrden = $index + 1;
            $tempOrden = -($index + 1);

            NotaDetalle::query()
                ->where('nronota', $nronota)
                ->where('prod_item', $linea->prod_item)
                ->where('orden', $tempOrden)
                ->update(['orden' => $finalOrden]);
        }
    }

    /**
     * Localiza una línea del detalle por posición (orden) dentro de la cotización.
     * prod_item es opcional y solo se usa si hubiera más de una fila con el mismo orden.
     */
    private function resolverLineaPorOrden(Nota $nota, int $orden, ?string $prodItem = null): NotaDetalle
    {
        $candidatas = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->where('orden', $orden)
            ->get();

        if ($candidatas->isEmpty()) {
            throw new \InvalidArgumentException('Línea no encontrada.');
        }

        $prodItem = trim((string) $prodItem);
        if ($prodItem !== '') {
            $porProd = $this->primeraLineaConCodigo($candidatas, $prodItem);
            if ($porProd) {
                return $porProd;
            }
        }

        if ($candidatas->count() === 1) {
            return $candidatas->first();
        }

        throw new \InvalidArgumentException('Línea no encontrada.');
    }

    /**
     * Softland vive en maeprod: si la fila de la nota está desfasada pero el código existe
     * en el maestro, igual se persiste el Softland en lugar de abortar el grabar.
     *
     * @param  array<string, mixed>  $datos
     */
    private function aplicarSoftlandSiProductoExiste(
        Nota $nota,
        string $prodItem,
        array $datos,
        ?string $usuarioUpd,
        \InvalidArgumentException $errorLinea,
    ): bool {
        if (! array_key_exists('prod_item_softland', $datos)) {
            throw $errorLinea;
        }

        $producto = Maeprod::encontrarPorCodigo($prodItem);
        if (! $producto) {
            throw $errorLinea;
        }

        return $this->softlandService->aplicar(
            $producto,
            (string) $datos['prod_item_softland'],
            $usuarioUpd,
            MaeprodSoftlandOrigen::COTIZACION,
            (int) $nota->nronota,
        );
    }

    /**
     * Resuelve la fila a actualizar tolerando desajustes prod_item/orden tras vincular Agile o reordenar.
     * Compara códigos con trim y sin distinguir mayúsculas (CARTSU ≡ cartsu).
     */
    private function resolverLineaParaGuardar(Nota $nota, string $prodItem, int $orden): NotaDetalle
    {
        $prodItem = trim($prodItem);

        $lineas = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->get();

        $porOrden = $lineas->filter(fn (NotaDetalle $linea) => (int) $linea->orden === $orden);

        if ($prodItem !== '') {
            $porClave = $this->primeraLineaConCodigo($porOrden, $prodItem);
            if ($porClave) {
                return $porClave;
            }
        }

        if ($porOrden->count() === 1) {
            return $porOrden->first();
        }

        if ($prodItem !== '') {
            $porProd = $lineas->filter(
                fn (NotaDetalle $linea) => ProductCodeNormalizer::equals($linea->prod_item, $prodItem)
            );

            if ($porProd->count() === 1) {
                return $porProd->first();
            }
        }

        throw new \InvalidArgumentException(
            'No se encontró la línea (producto «'.$prodItem.'», orden '.$orden.'). Recargue la página e intente de nuevo.',
        );
    }

    /**
     * @param  Collection<int, NotaDetalle>  $lineas
     */
    private function primeraLineaConCodigo(Collection $lineas, string $prodItem): ?NotaDetalle
    {
        return $lineas->first(
            fn (NotaDetalle $linea) => ProductCodeNormalizer::equals($linea->prod_item, $prodItem)
        );
    }

    public function buscarProductos(?string $term, ?string $familia = null, ?int $limit = null): Collection
    {
        $term = trim((string) $term);
        $minChars = max(1, (int) config('cotiz.buscar_productos_min_chars', 2));

        if (mb_strlen($term) < $minChars) {
            return collect();
        }

        $limit = $limit ?? (int) config('cotiz.buscar_productos_limite', 15);
        $maxLimite = max(1, (int) config('cotiz.buscar_productos_max_limite', 50));
        $limit = min(max(1, $limit), $maxLimite);

        return $this->busquedaSimilitud->buscar($term, $familia, $limit);
    }

    /**
     * Búsqueda literal por texto en código/nombre (sin ranking por similitud ni tope de 50).
     * Con varias palabras exige que cada término significativo exista en el producto, sin importar el orden.
     */
    public function buscarProductosPorTexto(?string $term, ?string $familia = null): Collection
    {
        $term = trim((string) $term);
        $minChars = max(1, (int) config('cotiz.buscar_productos_min_chars', 2));

        if (mb_strlen($term) < $minChars) {
            return collect();
        }

        $query = Maeprod::query()
            ->whereNotNull('prod_nombre')
            ->where('prod_nombre', '!=', '')
            ->whereNotNull('prod_item')
            ->where('prod_item', '!=', '');

        $norm = $this->busquedaSimilitud->normalizarTexto($term);
        $tokens = $this->busquedaSimilitud->tokensSignificativos($norm);
        if ($tokens === []) {
            $tokens = preg_split('/\s+/u', mb_strtolower($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $textoCombinado = "LOWER(COALESCE(prod_item, '') || ' ' || COALESCE(prod_nombre, '') || ' ' || COALESCE(prod_item_softland, ''))";

        if (count($tokens) > 1) {
            foreach ($tokens as $token) {
                $token = mb_strtolower(trim((string) $token), 'UTF-8');
                if ($token === '') {
                    continue;
                }
                $query->whereRaw($textoCombinado.' LIKE ?', ['%'.$token.'%']);
            }
        } else {
            $needle = mb_strtolower($tokens[0] ?? $term, 'UTF-8');
            $query->whereRaw($textoCombinado.' LIKE ?', ['%'.$needle.'%']);
        }

        if ($familia) {
            $query->where('prod_familia', trim($familia));
        }

        return $query->orderBy('prod_nombre')->orderBy('prod_item')->get();
    }
}
