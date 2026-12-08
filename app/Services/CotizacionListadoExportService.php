<?php

namespace App\Services;

use App\Models\User;
use App\Support\CotizInstanciaPar;
use App\Support\SoftlandProductoImportLine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CotizacionListadoExportService
{
    /** OC manual de la nota; si está vacía, la resuelta desde MP (requiere join `seg`). */
    private const SQL_OCOMPRA_EFECTIVA = "COALESCE(NULLIF(TRIM(n.ocompra), ''), seg.ocompra_mp)";

    /**
     * @return Collection<int, object{prod_item: string, prod_nombre: string, prod_valor: int, valorconimpuesto: int}>
     */
    public function productosSinCodigoSoftland(): Collection
    {
        $rows = DB::select("
            SELECT prod_item, prod_nombre, prod_valor, valorconimpuesto
            FROM (
                SELECT
                    nd.prod_item,
                    m.prod_nombre,
                    nd.prod_valor,
                    ROUND(nd.prod_valor * 1.19)::int AS valorconimpuesto,
                    ROW_NUMBER() OVER (
                        PARTITION BY nd.prod_item
                        ORDER BY nd.fechahora DESC
                    ) AS rn
                FROM notasdetalle nd
                INNER JOIN notas n ON n.nronota = nd.nronota
                INNER JOIN maeprod m ON m.prod_item = nd.prod_item
                WHERE LOWER(COALESCE(n.estado, '')) = 'aceptada'
                  AND COALESCE(m.prod_item_softland, '') = ''
                  AND m.prod_item <> ''
            ) ranked
            WHERE rn = 1
            ORDER BY prod_item
        ");

        return collect($rows);
    }

    public function respuestaSinCodigoSoftlandTxt(string $username): StreamedResponse
    {
        $productos = $this->productosSinCodigoSoftland();
        $contenido = $productos
            ->map(fn ($p) => SoftlandProductoImportLine::build(
                (string) $p->prod_item,
                (string) $p->prod_nombre,
                (int) $p->prod_valor,
                (int) $p->valorconimpuesto,
            ))
            ->implode("\n");

        $nombre = 'sin_codigo_softland_'.$username.'_'.now()->format('YmdHis').'.TXT';

        return response()->streamDownload(
            static function () use ($contenido) {
                echo $contenido;
            },
            $nombre,
            ['Content-Type' => 'text/plain; charset=UTF-8'],
        );
    }

    /**
     * Detalle legible (CSV) de productos sin código Softland en cotizaciones aceptadas.
     * Una fila por producto × cotización, para comparar con Softland.
     *
     * @return Collection<int, object{
     *     prod_item: string,
     *     prod_nombre: string,
     *     prod_valor: int,
     *     valorconimpuesto: int,
     *     nronota: int,
     *     orden: int,
     *     fecha: mixed,
     *     empresa: ?string,
     *     encargado: ?string
     * }>
     */
    public function detalleProductosSinCodigoSoftland(): Collection
    {
        $rows = DB::select("
            SELECT
                nd.prod_item,
                m.prod_nombre,
                nd.prod_valor,
                ROUND(nd.prod_valor * 1.19)::int AS valorconimpuesto,
                n.nronota,
                nd.orden,
                n.fecha,
                n.empresa,
                n.encargado
            FROM notasdetalle nd
            INNER JOIN notas n ON n.nronota = nd.nronota
            INNER JOIN maeprod m ON m.prod_item = nd.prod_item
            WHERE LOWER(COALESCE(n.estado, '')) = 'aceptada'
              AND COALESCE(m.prod_item_softland, '') = ''
              AND m.prod_item <> ''
            ORDER BY nd.prod_item, n.nronota DESC, nd.orden
        ");

        return collect($rows);
    }

    public function respuestaDetalleSinCodigoSoftlandCsv(string $username): StreamedResponse
    {
        $nombre = 'detalle_sin_codigo_softland_'.$username.'_'.now()->format('YmdHis').'.csv';
        $filas = $this->detalleProductosSinCodigoSoftland();

        return response()->streamDownload(function () use ($filas) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'Código producto',
                'Nombre',
                'Precio neto',
                'Precio c/IVA',
                'Nota',
                'Línea',
                'Fecha',
                'Empresa',
                'Nro.Cotización',
            ], ';');

            foreach ($filas as $row) {
                fputcsv($out, [
                    $row->prod_item,
                    $row->prod_nombre,
                    (int) $row->prod_valor,
                    (int) $row->valorconimpuesto,
                    $row->nronota,
                    (int) $row->orden,
                    $row->fecha ? date('d/m/Y', strtotime((string) $row->fecha)) : '',
                    $row->empresa ?? '',
                    $row->encargado ?? '',
                ], ';');
            }

            fclose($out);
        }, $nombre, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  array{fechadesde?: ?string, fechahasta?: ?string}  $filtros
     */
    public function respuestaAceptadasCsv(array $filtros = []): StreamedResponse
    {
        $nombre = 'notaventa_aceptadas_'.now()->format('d-m-Y_His').'.csv';

        return response()->streamDownload(function () use ($filtros) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'Nota', 'Fecha', 'Empresa', 'Nro.Cotización', 'Total', 'Usuario', 'Fecha Aceptación', 'Usuario Aceptación',
            ], ';');

            $query = DB::table('notas as n')
                ->leftJoinSub(
                    DB::table('notasdetalle')
                        ->selectRaw('nronota, COALESCE(SUM(CAST(prod_valor AS BIGINT) * CAST(cantidad AS BIGINT)), 0) AS total')
                        ->groupBy('nronota'),
                    'nd_tot',
                    'nd_tot.nronota',
                    '=',
                    'n.nronota'
                )
                ->whereRaw("LOWER(COALESCE(n.estado, '')) = 'aceptada'");

            $this->aplicarFiltroFechaListado($query, $filtros);

            $rows = $query
                ->orderByDesc('n.nronota')
                ->limit(5000)
                ->get([
                    'n.nronota',
                    'n.fecha',
                    'n.empresa',
                    'n.encargado',
                    DB::raw('COALESCE(nd_tot.total, 0) AS total'),
                    'n.usuario',
                    'n.estadofecha',
                    'n.estadousuario',
                ]);

            foreach ($rows as $row) {
                $fecha = $row->fecha ? date('d/m/Y', strtotime((string) $row->fecha)) : '';
                $estadoFecha = $row->estadofecha
                    ? date('d/m/Y H:i:s', strtotime((string) $row->estadofecha))
                    : '';

                fputcsv($out, [
                    $row->nronota,
                    $fecha,
                    $row->empresa,
                    $row->encargado,
                    (int) $row->total,
                    $row->usuario,
                    $estadoFecha,
                    $row->estadousuario,
                ], ';');
            }

            fclose($out);
        }, $nombre, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Aceptadas sin salida a despacho (orden_envio vacío).
     * Une local + sitio par (REICOL y ROMULO) con columna Sitio.
     * Filtros: fecha_desde, fecha_hasta, tipo_fecha (cierre|publicacion|fecha_oc).
     *
     * @param  resource  $out
     * @param  array{fecha_desde?: ?string, fecha_hasta?: ?string, tipo_fecha?: ?string}  $filtros
     */
    public function escribirCsvAceptadasSinDespacho($out, array $filtros = []): int
    {
        $this->escribirPrefijoExcelCsv($out);
        $this->escribirFilaCsvExcel($out, $this->encabezadosAceptadasSinDespacho());

        $filas = $this->filasAceptadasSinDespachoCombinadas($filtros);
        foreach ($filas as $fila) {
            $this->escribirFilaCsvExcel($out, $fila);
        }

        return count($filas);
    }

    /**
     * Filas locales (sin consultar el par). Usado por API peer-to-peer.
     *
     * @param  array{fecha_desde?: ?string, fecha_hasta?: ?string, tipo_fecha?: ?string}  $filtros
     * @return list<list<mixed>>
     */
    public function filasAceptadasSinDespachoLocal(array $filtros = []): array
    {
        return $this->mapearFilasAceptadasSinDespacho(
            $this->consultarAceptadasSinDespachoLocal($filtros),
            $this->etiquetaEmpresaReporte()
        );
    }

    /**
     * Local + sitio par (si hay URL/credenciales).
     *
     * @param  array{fecha_desde?: ?string, fecha_hasta?: ?string, tipo_fecha?: ?string}  $filtros
     * @return list<list<mixed>>
     */
    public function filasAceptadasSinDespachoCombinadas(array $filtros = []): array
    {
        $local = $this->filasAceptadasSinDespachoLocal($filtros);
        $par = $this->filasAceptadasSinDespachoDesdePar($filtros);
        $todas = array_merge($local, $par);

        usort($todas, static function (array $a, array $b): int {
            $ta = self::timestampOrdenFechaCsv((string) ($a[2] ?? ''));
            $tb = self::timestampOrdenFechaCsv((string) ($b[2] ?? ''));
            if ($ta !== $tb) {
                return $tb <=> $ta;
            }

            return ((int) ($b[1] ?? 0)) <=> ((int) ($a[1] ?? 0));
        });

        return array_slice($todas, 0, 10000);
    }

    /**
     * @return list<string>
     */
    private function encabezadosAceptadasSinDespacho(): array
    {
        return [
            'Sitio',
            'Nota',
            'Fecha nota',
            'Fecha OC',
            'N° OC',
            'N° Cotización',
            'Cliente',
            'Región',
            'Comuna',
            'Dirección',
            'Total',
            'Ejecutivo',
            'Orden de envío',
            'Estado de entrega',
            'Fecha de salida',
            'Fecha de entrega',
        ];
    }

    /**
     * @param  array{fecha_desde?: ?string, fecha_hasta?: ?string, tipo_fecha?: ?string}  $filtros
     * @return Collection<int, object>
     */
    private function consultarAceptadasSinDespachoLocal(array $filtros): Collection
    {
        $query = DB::table('notas as n')
            ->leftJoin('nota_mp_seguimientos as seg', 'seg.nronota', '=', 'n.nronota')
            ->leftJoin('nota_despachos as d', 'd.nronota', '=', 'n.nronota')
            ->leftJoinSub(
                DB::table('notasdetalle')
                    ->selectRaw('nronota, COALESCE(SUM(CAST(prod_valor AS BIGINT) * CAST(cantidad AS BIGINT)), 0) AS total')
                    ->groupBy('nronota'),
                'nd_tot',
                'nd_tot.nronota',
                '=',
                'n.nronota'
            )
            ->whereRaw("LOWER(COALESCE(n.estado, '')) = 'aceptada'")
            ->where(function ($q) {
                $q->whereNull('d.nronota')
                    ->orWhereNull('d.orden_envio')
                    ->orWhereRaw("TRIM(COALESCE(d.orden_envio, '')) = ''");
            });

        $this->aplicarFiltroFechaTipoProductosGanados($query, $filtros);

        $exprFechaOc = DB::connection()->getDriverName() === 'pgsql'
            ? 'COALESCE(n.fecha_envio_oc::timestamp, seg.oc_fecha_envio)'
            : 'COALESCE(n.fecha_envio_oc, seg.oc_fecha_envio)';

        return $query
            ->orderByDesc('n.nronota')
            ->limit(10000)
            ->get([
                'n.nronota',
                'n.fecha',
                DB::raw("{$exprFechaOc} as fecha_oc"),
                'n.empresa',
                'n.encargado',
                'n.nombre_region',
                'n.comuna',
                'n.direccion_entrega',
                'n.usuario',
                DB::raw(self::SQL_OCOMPRA_EFECTIVA.' as orden_compra'),
                DB::raw('COALESCE(nd_tot.total, 0) AS total'),
                'd.orden_envio',
                'd.estado_entrega',
                'd.fecha_salida',
                'd.fecha_entrega_real',
            ]);
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return list<list<mixed>>
     */
    private function mapearFilasAceptadasSinDespacho(Collection $rows, string $sitio): array
    {
        $filas = [];
        foreach ($rows as $row) {
            $filas[] = [
                $sitio,
                $row->nronota,
                $row->fecha ? date('d/m/Y', strtotime((string) $row->fecha)) : '',
                $row->fecha_oc ? date('d/m/Y', strtotime((string) $row->fecha_oc)) : '',
                $row->orden_compra ?? '',
                $row->encargado ?? '',
                $row->empresa ?? '',
                $row->nombre_region ?? '',
                $row->comuna ?? '',
                $row->direccion_entrega ?? '',
                (int) $row->total,
                $row->usuario ?? '',
                $row->orden_envio ?? '',
                $row->estado_entrega ?? '',
                $row->fecha_salida ? date('d/m/Y', strtotime((string) $row->fecha_salida)) : '',
                $row->fecha_entrega_real ? date('d/m/Y', strtotime((string) $row->fecha_entrega_real)) : '',
            ];
        }

        return $filas;
    }

    /**
     * @param  array{fecha_desde?: ?string, fecha_hasta?: ?string, tipo_fecha?: ?string}  $filtros
     * @return list<list<mixed>>
     */
    private function filasAceptadasSinDespachoDesdePar(array $filtros): array
    {
        $url = CotizInstanciaPar::urlAceptadasSinDespacho();
        $user = trim((string) config('cotiz.api_nota.user', ''));
        $password = (string) config('cotiz.api_nota.password', '');

        if ($url === '' || $user === '' || $password === '') {
            return [];
        }

        $query = array_filter([
            'fecha_desde' => $filtros['fecha_desde'] ?? null,
            'fecha_hasta' => $filtros['fecha_hasta'] ?? null,
            'tipo_fecha' => $filtros['tipo_fecha'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '');

        $this->despertarSitioParDespachos();

        $maxIntentos = min(12, max(1, (int) config('cotiz.api_nota.consulta_par_max_intentos', 30)));
        $espera = max(1, (int) config('cotiz.api_nota.consulta_par_espera_segundos', 5));
        $timeout = max(20, (int) config('cotiz.api_nota.consulta_par_timeout', 15));

        for ($intento = 1; $intento <= $maxIntentos; $intento++) {
            try {
                $response = Http::timeout($timeout)
                    ->withBasicAuth($user, $password)
                    ->acceptJson()
                    ->get($url, $query);

                if ($response->successful()) {
                    $data = $response->json();
                    if (! is_array($data) || ($data['resultado'] ?? '') !== 'OK') {
                        Log::warning('Aceptadas sin despacho par: respuesta inválida', [
                            'url' => $url,
                            'intento' => $intento,
                            'status' => $response->status(),
                        ]);

                        return [];
                    }

                    $filas = $data['filas'] ?? [];
                    if (! is_array($filas)) {
                        return [];
                    }

                    $empresaPar = strtoupper(trim((string) ($data['empresa'] ?? '')));
                    $out = [];
                    foreach ($filas as $fila) {
                        if (! is_array($fila) || $fila === []) {
                            continue;
                        }
                        if ($empresaPar !== '' && isset($fila[0])) {
                            $fila[0] = $empresaPar;
                        }
                        $out[] = array_values($fila);
                    }

                    return $out;
                }

                if (in_array($response->status(), [401, 403], true)) {
                    Log::warning('Aceptadas sin despacho par: auth fallida', [
                        'url' => $url,
                        'status' => $response->status(),
                    ]);

                    return [];
                }

                Log::info('Aceptadas sin despacho par: sitio no listo, reintento', [
                    'url' => $url,
                    'status' => $response->status(),
                    'intento' => $intento,
                ]);
                $this->despertarSitioParDespachos();
            } catch (\Throwable $e) {
                Log::info('Aceptadas sin despacho par: excepción, reintento', [
                    'url' => $url,
                    'intento' => $intento,
                    'message' => $e->getMessage(),
                ]);
                $this->despertarSitioParDespachos();
            }

            if ($intento < $maxIntentos) {
                sleep($espera);
            }
        }

        Log::warning('Aceptadas sin despacho par: sin datos tras reintentos', ['url' => $url]);

        return [];
    }

    /**
     * Reporte operativo tipo OC_ENERO: aceptadas + despacho.
     * Superadmin une filas locales + sitio par (REICOL y ROMULO).
     *
     * @param  array{fechadesde?: ?string, fechahasta?: ?string}  $filtros
     */
    public function respuestaDespachosOcCsv(array $filtros = []): StreamedResponse
    {
        $nombre = 'oc_despachos_'.now()->format('d-m-Y_His').'.csv';
        $filas = $this->filasDespachosOcCombinadas($filtros);

        return response()->streamDownload(function () use ($filas) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            // sep=; + Windows-1252: Excel (doble clic) abre columnas y acentos bien.
            $this->escribirPrefijoExcelCsv($out);
            $this->escribirFilaCsvExcel($out, $this->encabezadosDespachosOc());

            foreach ($filas as $fila) {
                $this->escribirFilaCsvExcel($out, $fila);
            }

            fclose($out);
        }, $nombre, [
            'Content-Type' => 'text/csv; charset=Windows-1252',
        ]);
    }

    /**
     * Filas locales del reporte (sin consultar el par). Usado por API peer-to-peer.
     *
     * @param  array{fechadesde?: ?string, fechahasta?: ?string}  $filtros
     * @return list<list<mixed>>
     */
    public function filasDespachosOcLocal(array $filtros = []): array
    {
        return $this->mapearFilasDespachosOc($this->consultarDespachosOcLocal($filtros), $this->etiquetaEmpresaReporte());
    }

    public function etiquetaEmpresaReportePublica(): string
    {
        return $this->etiquetaEmpresaReporte();
    }

    /**
     * Local + sitio par (si hay URL/credenciales). Solo para descarga admin.
     *
     * @param  array{fechadesde?: ?string, fechahasta?: ?string}  $filtros
     * @return list<list<mixed>>
     */
    public function filasDespachosOcCombinadas(array $filtros = []): array
    {
        $local = $this->filasDespachosOcLocal($filtros);
        $par = $this->filasDespachosOcDesdePar($filtros);
        $todas = array_merge($local, $par);

        usort($todas, static function (array $a, array $b): int {
            // Columna FECHA (d/m/Y) + N° COT-INTERNA
            $ta = self::timestampOrdenFechaCsv((string) ($a[0] ?? ''));
            $tb = self::timestampOrdenFechaCsv((string) ($b[0] ?? ''));
            if ($ta !== $tb) {
                return $tb <=> $ta;
            }

            return ((int) ($b[4] ?? 0)) <=> ((int) ($a[4] ?? 0));
        });

        return $todas;
    }

    /**
     * @return list<string>
     */
    private function encabezadosDespachosOc(): array
    {
        return [
            'FECHA',
            'EMPRESA',
            'N° OC',
            'NV',
            'N° COT-INTERNA',
            'N° COT-CA',
            'FECHA DE SALIDA',
            'ORDEN DE ENVIO',
            'FACTURA/GUIA',
            'CLIENTE',
            'REGION',
            'COMUNA',
            'DIRECCION',
            'BULTOS',
            'VALOR',
            'ESTADO DE ENTREGA',
            'FECHA DE ENTREGA',
            'OBSERVACIONES DE ENTREGA',
            'EJECUTIVO',
            'NETO',
            'NETO RESMA',
            'ANULADA',
            'SIN COMICCION',
            'TOTAL NETO',
            '% COTIZACCION',
            'OBSERVACIONES',
            'PAPEL FOTOGRAFICO',
            'CANTIDAD',
            'PAPEL ADHESIVO',
            'CANTIDAD ',
            'PAPEL MAGNETICO ',
            'CANTIADAD',
            'TOTAL',
        ];
    }

    /**
     * @param  array{fechadesde?: ?string, fechahasta?: ?string}  $filtros
     * @return Collection<int, object>
     */
    private function consultarDespachosOcLocal(array $filtros): Collection
    {
        $query = DB::table('notas as n')
            ->leftJoin('nota_mp_seguimientos as seg', 'seg.nronota', '=', 'n.nronota')
            ->leftJoin('nota_despachos as d', 'd.nronota', '=', 'n.nronota')
            ->leftJoinSub(
                DB::table('notasdetalle')
                    ->selectRaw('nronota, COALESCE(SUM(CAST(prod_valor AS BIGINT) * CAST(cantidad AS BIGINT)), 0) AS total')
                    ->groupBy('nronota'),
                'nd_tot',
                'nd_tot.nronota',
                '=',
                'n.nronota'
            )
            ->whereRaw("LOWER(COALESCE(n.estado, '')) = 'aceptada'");

        // Columna A del reporte = fecha_envio_oc (no n.fecha).
        $this->aplicarFiltroFechaEnvioOc($query, $filtros);

        return $query
            ->orderByDesc('n.nronota')
            ->limit(10000)
            ->get([
                'n.fecha',
                'n.nota_softland',
                'n.nronota',
                'n.encargado',
                'n.fecha_envio_oc',
                'n.empresa',
                'n.nombre_region',
                'n.comuna',
                'n.direccion_entrega',
                'n.usuario',
                'n.factor_precio_venta',
                DB::raw(self::SQL_OCOMPRA_EFECTIVA.' as orden_compra'),
                DB::raw('COALESCE(nd_tot.total, 0) AS total'),
                'd.orden_envio',
                'd.fecha_salida',
                'd.factura_guia',
                'd.bultos',
                'd.estado_entrega',
                'd.fecha_entrega_real',
                'd.observaciones_entrega',
                'd.neto_resma',
                'd.monto_anulada',
                'd.sin_comision',
                'd.observaciones_reporte',
                'd.papel_fotografico',
                'd.papel_fotografico_cant',
                'd.papel_adhesivo',
                'd.papel_adhesivo_cant',
                'd.papel_magnetico',
                'd.papel_magnetico_cant',
            ]);
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return list<list<mixed>>
     */
    private function mapearFilasDespachosOc(Collection $rows, string $empresaReporte): array
    {
        $filas = [];
        foreach ($rows as $row) {
            $valor = (int) $row->total;
            $neto = $valor / 1.19;
            $netoResma = (int) ($row->neto_resma ?? 0);
            $sinComision = (int) ($row->sin_comision ?? 0);
            $estadoEntrega = strtoupper(trim((string) ($row->estado_entrega ?? '')));
            $montoAnulada = $row->monto_anulada;
            if ($montoAnulada === null && $estadoEntrega === 'ANULADA') {
                $montoAnulada = (int) round($neto);
            }
            $montoAnulada = (int) ($montoAnulada ?? 0);
            $totalNeto = $neto - $netoResma - $montoAnulada - $sinComision;
            $factor = round((float) ($row->factor_precio_venta ?? config('cotiz.factor_precio_venta', 1.22)), 2);
            $papelFoto = (int) ($row->papel_fotografico ?? 0);
            $papelFotoCant = (int) ($row->papel_fotografico_cant ?? 0);
            $papelAdh = (int) ($row->papel_adhesivo ?? 0);
            $papelAdhCant = (int) ($row->papel_adhesivo_cant ?? 0);
            $papelMag = (int) ($row->papel_magnetico ?? 0);
            $papelMagCant = (int) ($row->papel_magnetico_cant ?? 0);
            $totalPapel = ($papelFoto * $papelFotoCant) + ($papelAdh * $papelAdhCant) + ($papelMag * $papelMagCant);

            // A FECHA = envío OC; G FECHA DE SALIDA = despacho físico (no reutilizar envío OC).
            $fechaColA = $row->fecha_envio_oc ?: $row->fecha;
            $filas[] = [
                $fechaColA ? date('d/m/Y', strtotime((string) $fechaColA)) : '',
                $empresaReporte,
                $row->orden_compra ?? '',
                $row->nota_softland ?: '',
                $row->nronota,
                $row->encargado ?? '',
                $row->fecha_salida ? date('d/m/Y', strtotime((string) $row->fecha_salida)) : '',
                $row->orden_envio ?? '',
                $row->factura_guia ?? '',
                $row->empresa ?? '',
                $row->nombre_region ?? '',
                $row->comuna ?? '',
                $row->direccion_entrega ?? '',
                $row->bultos ?? '',
                $valor,
                $row->estado_entrega ?? '',
                $row->fecha_entrega_real ? date('d/m/Y', strtotime((string) $row->fecha_entrega_real)) : '',
                $row->observaciones_entrega ?? '',
                $row->usuario ?? '',
                $this->numeroExcelCl($neto),
                $this->numeroExcelCl($netoResma),
                $montoAnulada > 0 ? $this->numeroExcelCl($montoAnulada) : '',
                $sinComision > 0 ? $this->numeroExcelCl($sinComision) : '',
                $this->numeroExcelCl($totalNeto),
                $this->numeroExcelCl($factor),
                $row->observaciones_reporte ?? '',
                $papelFoto > 0 ? $papelFoto : '',
                $papelFotoCant > 0 ? $papelFotoCant : '',
                $papelAdh > 0 ? $papelAdh : '',
                $papelAdhCant > 0 ? $papelAdhCant : '',
                $papelMag > 0 ? $papelMag : '',
                $papelMagCant > 0 ? $papelMagCant : '',
                $totalPapel,
            ];
        }

        return $filas;
    }

    /**
     * @param  array{fechadesde?: ?string, fechahasta?: ?string}  $filtros
     * @return list<list<mixed>>
     */
    private function filasDespachosOcDesdePar(array $filtros): array
    {
        $url = CotizInstanciaPar::urlDespachosOc();
        $user = trim((string) config('cotiz.api_nota.user', ''));
        $password = (string) config('cotiz.api_nota.password', '');

        if ($url === '' || $user === '' || $password === '') {
            return [];
        }

        $query = array_filter([
            'fechadesde' => $filtros['fechadesde'] ?? null,
            'fechahasta' => $filtros['fechahasta'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '');

        $this->despertarSitioParDespachos();

        // Tope menor que consulta de encargado: el admin espera el CSV en el browser.
        $maxIntentos = min(12, max(1, (int) config('cotiz.api_nota.consulta_par_max_intentos', 30)));
        $espera = max(1, (int) config('cotiz.api_nota.consulta_par_espera_segundos', 5));
        $timeout = max(20, (int) config('cotiz.api_nota.consulta_par_timeout', 15));

        for ($intento = 1; $intento <= $maxIntentos; $intento++) {
            try {
                $response = Http::timeout($timeout)
                    ->withBasicAuth($user, $password)
                    ->acceptJson()
                    ->get($url, $query);

                if ($response->successful()) {
                    $data = $response->json();
                    if (! is_array($data) || ($data['resultado'] ?? '') !== 'OK') {
                        Log::warning('Despachos OC par: respuesta inválida', [
                            'url' => $url,
                            'intento' => $intento,
                            'status' => $response->status(),
                        ]);

                        return [];
                    }

                    $filas = $data['filas'] ?? [];
                    if (! is_array($filas)) {
                        return [];
                    }

                    $empresaPar = strtoupper(trim((string) ($data['empresa'] ?? '')));
                    $out = [];
                    foreach ($filas as $fila) {
                        if (! is_array($fila) || $fila === []) {
                            continue;
                        }
                        // Asegura EMPRESA del origen (columna B / índice 1).
                        if ($empresaPar !== '' && isset($fila[1])) {
                            $fila[1] = $empresaPar;
                        }
                        $out[] = array_values($fila);
                    }

                    return $out;
                }

                if (in_array($response->status(), [401, 403], true)) {
                    Log::warning('Despachos OC par: auth fallida', [
                        'url' => $url,
                        'status' => $response->status(),
                    ]);

                    return [];
                }

                Log::info('Despachos OC par: sitio no listo, reintento', [
                    'url' => $url,
                    'status' => $response->status(),
                    'intento' => $intento,
                ]);
                $this->despertarSitioParDespachos();
            } catch (\Throwable $e) {
                Log::info('Despachos OC par: excepción, reintento', [
                    'url' => $url,
                    'intento' => $intento,
                    'message' => $e->getMessage(),
                ]);
                $this->despertarSitioParDespachos();
            }

            if ($intento < $maxIntentos) {
                sleep($espera);
            }
        }

        Log::warning('Despachos OC par: sin datos tras reintentos', ['url' => $url]);

        return [];
    }

    private function despertarSitioParDespachos(): void
    {
        $url = CotizInstanciaPar::urlDespertarSitioPar();
        if ($url === '') {
            return;
        }

        try {
            Http::timeout(3)->withOptions(['http_errors' => false])->get($url);
        } catch (\Throwable) {
            // cold start
        }
    }

    private static function timestampOrdenFechaCsv(string $fechaDmY): int
    {
        if ($fechaDmY === '') {
            return 0;
        }
        $dt = \DateTime::createFromFormat('d/m/Y', $fechaDmY);

        return $dt ? (int) $dt->format('U') : 0;
    }

    /**
     * Pista de separador para que Excel (doble clic) use ";".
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

    /** Decimal con coma para Excel en es-CL (evita que ";" parta el número). */
    private function numeroExcelCl(float|int $valor): string
    {
        if (is_int($valor) || abs($valor - (int) $valor) < 0.0000001) {
            return (string) (int) round($valor);
        }

        return str_replace('.', ',', rtrim(rtrim(number_format($valor, 8, '.', ''), '0'), '.'));
    }

    /** ROMULO / REICOL según RUT de la instancia. */
    private function etiquetaEmpresaReporte(): string
    {
        $normalizar = static function (?string $rut): string {
            return strtoupper(preg_replace('/[^0-9Kk]/', '', (string) $rut) ?? '');
        };

        $empresa = $normalizar((string) config('cotiz.empresa_rut'));
        $romulo = $normalizar((string) config('cotiz.romulo_rut'));
        if ($empresa !== '' && $romulo !== '' && $empresa === $romulo) {
            return 'ROMULO';
        }

        return 'REICOL';
    }

    /**
     * @param  array{fechadesde?: ?string, fechahasta?: ?string}  $filtros
     */
    public function respuestaAceptadasTotalesPorProductoCsv(array $filtros = []): StreamedResponse
    {
        $nombre = 'notaventa_aceptadas_totales_producto_'.now()->format('d-m-Y_His').'.csv';
        $nombreProducto = $this->sqlNombreProductoExport();

        return response()->streamDownload(function () use ($nombreProducto, $filtros) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'Código producto',
                'Producto',
                'Cantidad acumulada',
                'Monto venta acumulado',
            ], ';');

            $query = DB::table('notasdetalle as nd')
                ->join('notas as n', 'n.nronota', '=', 'nd.nronota')
                ->leftJoin('maeprod as mp', 'mp.prod_item', '=', 'nd.prod_item')
                ->whereRaw("LOWER(COALESCE(n.estado, '')) = 'aceptada'");

            $this->aplicarFiltroFechaListado($query, $filtros);

            $rows = $query
                ->groupBy('nd.prod_item', DB::raw($nombreProducto))
                ->orderByDesc(DB::raw('SUM(CAST(nd.prod_valor AS BIGINT) * CAST(nd.cantidad AS BIGINT))'))
                ->orderBy('nd.prod_item')
                ->get([
                    'nd.prod_item as codigo_producto',
                    DB::raw("{$nombreProducto} as nombre_producto"),
                    DB::raw('SUM(nd.cantidad) as cantidad_acumulada'),
                    DB::raw('SUM(CAST(nd.prod_valor AS BIGINT) * CAST(nd.cantidad AS BIGINT)) as monto_venta_acumulado'),
                ]);

            foreach ($rows as $row) {
                fputcsv($out, [
                    $row->codigo_producto,
                    $row->nombre_producto,
                    (int) $row->cantidad_acumulada,
                    (int) $row->monto_venta_acumulado,
                ], ';');
            }

            fclose($out);
        }, $nombre, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  array{fechadesde?: ?string, fechahasta?: ?string}  $filtros
     */
    public function respuestaAceptadasDetallePorProductoCsv(array $filtros = []): StreamedResponse
    {
        $nombre = 'notaventa_aceptadas_detalle_producto_'.now()->format('d-m-Y_His').'.csv';
        $nombreProducto = $this->sqlNombreProductoExport();

        return response()->streamDownload(function () use ($nombreProducto, $filtros) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'Número nota',
                'Fecha',
                'Número cotización',
                'Orden de compra',
                'Código producto',
                'Producto',
                'Cantidad',
                'Valor',
                'Total',
            ], ';');

            $query = DB::table('notasdetalle as nd')
                ->join('notas as n', 'n.nronota', '=', 'nd.nronota')
                ->leftJoin('maeprod as mp', 'mp.prod_item', '=', 'nd.prod_item')
                ->leftJoin('nota_mp_seguimientos as seg', 'seg.nronota', '=', 'n.nronota')
                ->whereRaw("LOWER(COALESCE(n.estado, '')) = 'aceptada'");

            $this->aplicarFiltroFechaListado($query, $filtros);

            $rows = $query
                ->orderByDesc('nd.nronota')
                ->orderBy('nd.orden')
                ->get([
                    'nd.nronota',
                    'n.fecha',
                    'n.encargado as numero_cotizacion',
                    DB::raw(self::SQL_OCOMPRA_EFECTIVA.' as orden_compra'),
                    'nd.prod_item as codigo_producto',
                    DB::raw("{$nombreProducto} as nombre_producto"),
                    'nd.cantidad',
                    'nd.prod_valor as valor',
                    DB::raw('(CAST(nd.prod_valor AS BIGINT) * CAST(nd.cantidad AS BIGINT)) as total'),
                ]);

            foreach ($rows as $row) {
                fputcsv($out, [
                    $row->nronota,
                    $row->fecha ? date('d/m/Y', strtotime((string) $row->fecha)) : '',
                    $row->numero_cotizacion,
                    $row->orden_compra ?? '',
                    $row->codigo_producto,
                    $row->nombre_producto,
                    (int) $row->cantidad,
                    (int) $row->valor,
                    (int) $row->total,
                ], ';');
            }

            fclose($out);
        }, $nombre, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @param  array{fechadesde?: ?string, fechahasta?: ?string}  $filtros
     */
    private function aplicarFiltroFechaListado($query, array $filtros): void
    {
        $desde = trim((string) ($filtros['fechadesde'] ?? ''));
        $hasta = trim((string) ($filtros['fechahasta'] ?? ''));

        if ($desde !== '') {
            $query->whereDate('n.fecha', '>=', $desde);
        }
        if ($hasta !== '') {
            $query->whereDate('n.fecha', '<=', $hasta);
        }
    }

    /**
     * Filtro del reporte OC/despachos: columna A = fecha_envio_oc (fallback n.fecha).
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     * @param  array{fechadesde?: ?string, fechahasta?: ?string}  $filtros
     */
    private function aplicarFiltroFechaEnvioOc($query, array $filtros): void
    {
        $desde = trim((string) ($filtros['fechadesde'] ?? ''));
        $hasta = trim((string) ($filtros['fechahasta'] ?? ''));
        $fechaEfectiva = 'COALESCE(n.fecha_envio_oc, n.fecha)';

        if ($desde !== '') {
            $query->whereRaw("DATE({$fechaEfectiva}) >= ?", [$desde]);
        }
        if ($hasta !== '') {
            $query->whereRaw("DATE({$fechaEfectiva}) <= ?", [$hasta]);
        }
    }

    /**
     * Fechas del bloque Productos proveedor seleccionado (alias seg = nota_mp_seguimientos).
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     * @param  array{fecha_desde?: ?string, fecha_hasta?: ?string, tipo_fecha?: ?string}  $filtros
     */
    private function aplicarFiltroFechaTipoProductosGanados($query, array $filtros): void
    {
        $tipo = strtolower(trim((string) ($filtros['tipo_fecha'] ?? 'cierre')));
        $desdeRaw = trim((string) ($filtros['fecha_desde'] ?? ''));
        $hastaRaw = trim((string) ($filtros['fecha_hasta'] ?? ''));
        $desde = $desdeRaw !== '' ? $desdeRaw.' 00:00:00' : null;
        $hasta = $hastaRaw !== '' ? $hastaRaw.' 23:59:59' : null;

        if ($tipo === 'publicacion') {
            if ($desde !== null) {
                $query->where('seg.fecha_publicacion', '>=', $desde);
            }
            if ($hasta !== null) {
                $query->where('seg.fecha_publicacion', '<=', $hasta);
            }

            return;
        }

        if ($tipo === 'fecha_oc') {
            $exprOc = DB::connection()->getDriverName() === 'pgsql'
                ? 'COALESCE(n.fecha_envio_oc::timestamp, seg.oc_fecha_envio)'
                : 'COALESCE(n.fecha_envio_oc, seg.oc_fecha_envio)';
            if ($desde !== null) {
                $query->whereRaw("{$exprOc} >= ?", [$desde]);
            }
            if ($hasta !== null) {
                $query->whereRaw("{$exprOc} <= ?", [$hasta]);
            }

            return;
        }

        $exprCierre = 'COALESCE(seg.fecha_cierre, seg.fecha_cierre_segundo_llamado, seg.fecha_cierre_primer_llamado)';
        if ($desde !== null) {
            $query->whereRaw("{$exprCierre} >= ?", [$desde]);
        }
        if ($hasta !== null) {
            $query->whereRaw("{$exprCierre} <= ?", [$hasta]);
        }
    }

    private function sqlNombreProductoExport(): string
    {
        return "COALESCE("
            ."NULLIF(TRIM(mp.prod_nombre), ''), "
            ."NULLIF(TRIM(nd.prod_descripcion_maestro), ''), "
            ."NULLIF(TRIM(nd.prod_descripcion_agile), ''), "
            ."'')";
    }

    /**
     * @param  array{nronota: int, fechaentregadesde: ?string, fechaentregahasta: ?string}  $filtros
     */
    public function respuestaAceptadasDetalleCsv(User $user, array $filtros): StreamedResponse
    {
        $nombre = 'notaventa_aceptadas_detalle_'.now()->format('d-m-Y_His').'.csv';

        return response()->streamDownload(function () use ($user, $filtros) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'Nota', 'Fecha', 'Empresa', 'Nro.Cotización', 'Celular', 'Contacto', 'Correo',
                'Rut Empresa', 'Días Hábiles', 'Orden de Compra', 'Fecha Entrega', 'Descripción',
                'Usuario', 'Nombre Usuario', 'Código', 'Precio Costo', 'Precio Venta', 'Cantidad', 'Total',
            ], ';');

            $query = DB::table('notas as n')
                ->join('notasdetalle as nd', 'nd.nronota', '=', 'n.nronota')
                ->leftJoin('users as u', 'u.username', '=', 'n.usuario')
                ->leftJoin('nota_mp_seguimientos as seg', 'seg.nronota', '=', 'n.nronota')
                ->whereRaw("LOWER(COALESCE(n.estado, '')) = 'aceptada'")
                ->orderByDesc('n.nronota')
                ->orderBy('nd.orden');

            if ($user->username !== 'admin') {
                $query->where('n.usuario', '<>', 'admin');
            }

            if (! empty($filtros['nronota'])) {
                $query->where('n.nronota', (int) $filtros['nronota']);
            }

            $desde = $filtros['fechaentregadesde'] ?? null;
            $hasta = $filtros['fechaentregahasta'] ?? null;
            if ($desde && $hasta) {
                $query->whereDate('n.fechaentrega', '>=', $desde)
                    ->whereDate('n.fechaentrega', '<=', $hasta);
            }

            $rows = $query->get([
                'n.nronota',
                'n.fecha',
                'n.empresa',
                'n.encargado',
                'n.celular',
                'n.contacto',
                'n.contactocorreo',
                'n.rutempresa',
                'n.diashabiles',
                DB::raw(self::SQL_OCOMPRA_EFECTIVA.' as ocompra'),
                'n.fechaentrega',
                'n.descripcion',
                'n.usuario',
                DB::raw("TRIM(CONCAT(COALESCE(u.nombre, ''), ' ', COALESCE(u.apellidop, ''))) AS nombre_usuario"),
                'nd.prod_item',
                'nd.prod_valor_costo',
                'nd.prod_valor',
                'nd.cantidad',
                DB::raw('(CAST(nd.prod_valor AS BIGINT) * CAST(nd.cantidad AS BIGINT)) AS total'),
            ]);

            foreach ($rows as $row) {
                fputcsv($out, [
                    $row->nronota,
                    $row->fecha ? date('d/m/Y', strtotime((string) $row->fecha)) : '',
                    $row->empresa,
                    $row->encargado,
                    $row->celular,
                    $row->contacto,
                    $row->contactocorreo,
                    $this->rutEmpresaSinFormato($row->rutempresa),
                    $row->diashabiles,
                    $row->ocompra,
                    $row->fechaentrega ? date('d/m/Y', strtotime((string) $row->fechaentrega)) : '',
                    $this->descripcionOrdenCompraExport($row->descripcion),
                    $row->usuario,
                    trim((string) $row->nombre_usuario),
                    $row->prod_item,
                    (int) $row->prod_valor_costo,
                    (int) $row->prod_valor,
                    (int) $row->cantidad,
                    (int) $row->total,
                ], ';');
            }

            fclose($out);
        }, $nombre, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function rutEmpresaSinFormato(mixed $rut): string
    {
        $valor = trim((string) ($rut ?? ''));
        if ($valor === '') {
            return '';
        }

        return preg_replace('/[^0-9kK]/', '', str_replace('.', '', $valor)) ?? '';
    }

    private function descripcionOrdenCompraExport(mixed $descripcion): string
    {
        $valor = trim((string) ($descripcion ?? ''));
        if ($valor === '') {
            return '';
        }

        if (preg_match('/^O\/C\s*/i', $valor) === 1) {
            return $valor;
        }

        return 'O/C '.$valor;
    }
}
