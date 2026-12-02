<?php

namespace App\Services;

use App\Models\User;
use App\Support\SoftlandProductoImportLine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
     * Reporte operativo tipo OC_ENERO: aceptadas + despacho.
     *
     * @param  array{fechadesde?: ?string, fechahasta?: ?string}  $filtros
     */
    public function respuestaDespachosOcCsv(array $filtros = []): StreamedResponse
    {
        $nombre = 'oc_despachos_'.now()->format('d-m-Y_His').'.csv';
        $empresaReporte = $this->etiquetaEmpresaReporte();

        return response()->streamDownload(function () use ($filtros, $empresaReporte) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            // sep=; + Windows-1252: Excel (doble clic) abre columnas y acentos bien.
            $this->escribirPrefijoExcelCsv($out);

            $this->escribirFilaCsvExcel($out, [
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
            ]);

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

            $this->aplicarFiltroFechaListado($query, $filtros);

            $rows = $query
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

                $this->escribirFilaCsvExcel($out, [
                    $row->fecha ? date('d/m/Y', strtotime((string) $row->fecha)) : '',
                    $empresaReporte,
                    $row->orden_compra ?? '',
                    $row->nota_softland ?: '',
                    $row->nronota,
                    $row->encargado ?? '',
                    $row->fecha_envio_oc ? date('d/m/Y', strtotime((string) $row->fecha_envio_oc)) : '',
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
                ]);
            }

            fclose($out);
        }, $nombre, [
            'Content-Type' => 'text/csv; charset=Windows-1252',
        ]);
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
