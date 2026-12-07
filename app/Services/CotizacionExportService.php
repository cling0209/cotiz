<?php

namespace App\Services;

use App\Models\Nota;
use App\Models\NotaDetalle;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CotizacionExportService
{
    /** Nº orden de compra (cabecera NV), largo del layout Softland. */
    private const ORDEN_COMPRA_MAX = 20;

    /** Columna 10 (O/C + número), largo del layout Softland. */
    private const DESCRIPCION_NV_MAX = 50;

    /** Cliente (columna 13), largo del layout Softland. */
    private const CLIENTE_SOFTLAND_MAX = 60;

    public function __construct(
        protected NotaDetalleService $detalleService,
    ) {}

    public function cargarNota(int $nronota): Nota
    {
        return Nota::query()
            ->with([
                'detalle' => fn ($q) => $q->orderBy('orden'),
                'usuarioRel',
            ])
            ->findOrFail($nronota);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function lineasParaExport(Nota $nota): Collection
    {
        return $this->detalleService->lineasDeNota($nota);
    }

    public function datosPdf(Nota $nota): array
    {
        $lineas = $this->lineasParaExport($nota);
        $totalNeto = $lineas->sum(fn ($row) => $row['total']);
        $iva = (int) round($totalNeto * 19 / 100);

        return [
            'nota' => $nota,
            'lineas' => $lineas,
            'totalNeto' => $totalNeto,
            'iva' => $iva,
            'total' => $totalNeto + $iva,
            'fecha' => now()->format('d-m-Y'),
            'vendedor' => $nota->usuarioRel?->nombre ?? $nota->usuario,
        ];
    }

    public function respuestaSoftlandTxt(Nota $nota): StreamedResponse
    {
        $lineas = $this->lineasParaExport($nota);
        $contenido = $lineas
            ->map(fn ($row) => $this->filaSoftland(
                $nota,
                $row['linea'],
                (string) ($row['prod_item_softland'] ?? ''),
                (string) $row['prod_nombre'],
            ))
            ->implode("\n");

        $nombre = 'NOTA_'.$nota->nronota.'_'.now()->format('YmdHis').'.TXT';

        return $this->respuestaTexto($contenido, $nombre, 'text/plain; charset=UTF-8');
    }

    /**
     * Una fila Softland NV con cabecera libre (p. ej. transferencia mensual Reicol).
     *
     * @param  array{
     *   nota_softland: string,
     *   fecha?: string,
     *   fecha_entrega?: string,
     *   orden_compra?: string,
     *   codigo_cliente: string,
     *   codigo_vendedor?: string,
     *   codigo_lista?: string,
     *   descripcion?: string,
     *   codigo_contacto?: string,
     *   nombre_cliente: string,
     *   codigo_producto: string,
     *   cantidad: int|float|string,
     *   precio: int|float|string,
     *   nombre_producto: string
     * }  $datos
     */
    public function filaSoftlandDesdeDatos(array $datos): string
    {
        $fecha = (string) ($datos['fecha'] ?? '');
        $fechaEntrega = (string) ($datos['fecha_entrega'] ?? '');
        $numeroOrden = mb_substr(trim((string) ($datos['orden_compra'] ?? '')), 0, self::ORDEN_COMPRA_MAX);
        $descripcion = trim((string) ($datos['descripcion'] ?? ''));
        if ($descripcion === '' && $numeroOrden !== '') {
            $descripcion = $this->descripcionOrdenCompra($numeroOrden);
        }
        $descripcion = mb_substr($descripcion, 0, self::DESCRIPCION_NV_MAX);
        $cliente = mb_substr(trim((string) ($datos['nombre_cliente'] ?? '')), 0, self::CLIENTE_SOFTLAND_MAX);
        $vendedor = trim((string) ($datos['codigo_vendedor'] ?? '01'));
        $lista = trim((string) ($datos['codigo_lista'] ?? '01'));
        $contacto = trim((string) ($datos['codigo_contacto'] ?? '002'));
        $softland = trim((string) ($datos['codigo_producto'] ?? ''));

        $campos = array_merge(
            [
                (string) ($datos['nota_softland'] ?? ''),
                $this->entreComillas($fecha),
                $this->entreComillas($fechaEntrega),
                '',
                $this->entreComillas($numeroOrden),
                $this->entreComillas(trim((string) ($datos['codigo_cliente'] ?? ''))),
                $this->entreComillas($vendedor !== '' ? $vendedor : '01'),
                '',
                $this->entreComillas($lista !== '' ? $lista : '01'),
                $this->entreComillas($descripcion),
                '',
                $this->entreComillas($contacto !== '' ? $contacto : '002'),
                $this->entreComillas($cliente),
            ],
            array_fill(0, 22, ''),
            [
                $this->entreComillas($softland),
                '',
                (string) ($datos['cantidad'] ?? ''),
                (string) ($datos['precio'] ?? ''),
            ],
            array_fill(0, 13, ''),
            [
                $this->entreComillas(trim((string) ($datos['nombre_producto'] ?? ''))),
            ],
            array_fill(0, 4, ''),
        );

        return implode(';', $campos);
    }

    public function respuestaTextoPlano(string $contenido, string $nombre): StreamedResponse
    {
        return $this->respuestaTexto($contenido, $nombre, 'text/plain; charset=UTF-8');
    }

    public function respuestaGuiaTxt(Nota $nota): StreamedResponse
    {
        $lineas = $this->lineasParaExport($nota);
        $contenido = $lineas
            ->map(fn ($row) => $row['linea']->codigoProducto().str_repeat(';', 7).trim((string) $row['linea']->cantidad))
            ->implode("\n");

        $nombre = 'GUIA_'.$nota->nronota.'_'.now()->format('YmdHis').'.TXT';

        return $this->respuestaTexto($contenido, $nombre, 'text/plain; charset=UTF-8');
    }

    public function respuestaGuiaIngresoCsv(Nota $nota): StreamedResponse
    {
        $bodega = (string) config('cotiz.codigo_bodega', '01');
        $concepto = (string) config('cotiz.concepto_bodega', '26');
        $proveedor = (string) config('cotiz.codigo_proveedor', '76185139');
        $vacias = array_fill(0, 13, '');
        $folio = (string) $nota->nronota;
        $fecha = $nota->fecha?->format('d/m/Y') ?? now()->format('d/m/Y');

        $lineas = $this->lineasParaExport($nota);
        $nombre = 'notasguiaingreso_'.$nota->nronota.'_'.now()->format('YmdHis').'.csv';

        return response()->streamDownload(function () use ($lineas, $bodega, $concepto, $proveedor, $vacias, $folio, $fecha) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            foreach ($lineas as $row) {
                /** @var NotaDetalle $linea */
                $linea = $row['linea'];
                $codigo = trim((string) ($row['prod_item_softland'] ?? ''));
                $fila = array_merge(
                    [$bodega, $folio, $fecha, $concepto, '', $proveedor],
                    $vacias,
                    [$codigo, '', '', (string) $linea->cantidad],
                    ['', '', '', '', '', '', '', '']
                );
                fputcsv($out, $fila, ';', '"');
            }

            fclose($out);
        }, $nombre, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function respuestaExcel(Nota $nota): StreamedResponse
    {
        $lineas = $this->lineasParaExport($nota);
        $nombre = 'notaventa_'.$nota->nronota.'_'.now()->format('d-m-Y_His').'.csv';

        return response()->streamDownload(function () use ($nota, $lineas) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'Rut Empresa', 'Cliente', 'Cotización', 'Celular', 'Contacto', 'E-Mail',
            ], ';');
            fputcsv($out, [
                $nota->rutempresa ?? '',
                $nota->empresa ?? '',
                $nota->encargado ?? '',
                $nota->celular ?? '',
                $nota->contacto ?? '',
                $nota->contactocorreo ?? '',
            ], ';');

            fputcsv($out, [], ';');
            fputcsv($out, [
                'Código', 'Código Softland', 'Descripción Producto', 'Precio Unitario', 'Cantidad', 'Total',
            ], ';');

            foreach ($lineas as $row) {
                /** @var NotaDetalle $linea */
                $linea = $row['linea'];
                fputcsv($out, [
                    $linea->codigoProducto(),
                    $row['prod_item_softland'],
                    $row['prod_nombre'],
                    $linea->prod_valor,
                    $linea->cantidad,
                    $row['total'],
                ], ';');
            }

            fclose($out);
        }, $nombre, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function filaSoftland(Nota $nota, NotaDetalle $linea, string $prodItemSoftland, string $prodNombre): string
    {
        $fecha = $nota->fecha?->format('d/m/Y') ?? '';
        $fechaEntrega = $nota->fechaentrega?->format('d/m/Y') ?? '';
        $rut = $this->rutEmpresaSinFormato((string) ($nota->rutempresa ?? ''));
        $numeroOrden = $this->numeroOrdenCompra($nota);
        $cliente = mb_substr(trim((string) ($nota->empresa ?? '')), 0, self::CLIENTE_SOFTLAND_MAX);
        $softland = trim($prodItemSoftland);

        $campos = array_merge(
            [
                (string) ($nota->nota_softland ?? ''),
                $this->entreComillas($fecha),
                $this->entreComillas($fechaEntrega),
                '',
                $this->entreComillas($numeroOrden),
                $this->entreComillas($rut),
                $this->entreComillas('01'),
                '',
                $this->entreComillas('01'),
                $this->entreComillas($this->descripcionOrdenCompra($numeroOrden)),
                '',
                $this->entreComillas('002'),
                $this->entreComillas($cliente),
            ],
            array_fill(0, 22, ''),
            [
                $this->entreComillas($softland),
                '',
                (string) $linea->cantidad,
                (string) $linea->prod_valor,
            ],
            array_fill(0, 13, ''),
            [
                $this->entreComillas(trim($prodNombre)),
            ],
            array_fill(0, 4, ''),
        );

        return implode(';', $campos);
    }

    /**
     * Columna 5: solo el número de la orden, sin el prefijo O/C.
     */
    private function numeroOrdenCompra(Nota $nota): string
    {
        $codigo = trim($nota->ocompraEfectiva());
        $numero = trim((string) preg_replace('/^O\/C\s*/i', '', $codigo));

        return mb_substr($numero, 0, self::ORDEN_COMPRA_MAX);
    }

    /**
     * Columna 10: «O/C» más el número de la orden. Vacío si no hay orden.
     */
    private function descripcionOrdenCompra(string $numeroOrden): string
    {
        if ($numeroOrden === '') {
            return '';
        }

        return mb_substr('O/C '.$numeroOrden, 0, self::DESCRIPCION_NV_MAX);
    }

    private function rutEmpresaSinFormato(string $rut): string
    {
        $rut = str_replace('.', '', trim($rut));
        $cuerpo = explode('-', $rut, 2)[0];

        return preg_replace('/[^0-9]/', '', $cuerpo) ?? '';
    }

    private function entreComillas(string $valor): string
    {
        return '"'.str_replace('"', '""', $valor).'"';
    }

    private function respuestaTexto(string $contenido, string $nombre, string $contentType): StreamedResponse
    {
        return response()->streamDownload(
            static function () use ($contenido) {
                echo $contenido;
            },
            $nombre,
            ['Content-Type' => $contentType]
        );
    }
}
