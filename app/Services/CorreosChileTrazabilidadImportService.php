<?php

namespace App\Services;

use App\Models\Nota;
use App\Models\NotaDespacho;
use App\Support\HoraChile;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;

class CorreosChileTrazabilidadImportService
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    private const OC_REGEX = '/(\d{3,7}-\d{1,5}-AG\d{2})/i';

    /** Estados que Correos puede hacer avanzar a ENTREGADO; los demás (finales o manuales) no se tocan. */
    private const ESTADOS_EN_CURSO = [
        'EN TRANSITO',
        'EN RETIRO',
        'EN HUB',
        'EN HUB DESTINO',
    ];

    /**
     * @return array{filas: int, envios: int, ocs: int, grupos: list<array<string, mixed>>}
     */
    public function previsualizar(UploadedFile $archivo): array
    {
        $this->validarArchivo($archivo);

        $ruta = $archivo->getRealPath();
        if ($ruta === false || ! is_readable($ruta)) {
            throw new RuntimeException('No se pudo leer el archivo subido.');
        }

        $filas = $this->parseSpreadsheet($ruta);
        $grupos = $this->agruparPorOc($filas);
        $grupos = $this->cruzarConNotas($grupos);

        return [
            'filas' => count($filas),
            'envios' => count(array_unique(array_column($filas, 'numero_envio'))),
            'ocs' => count($grupos),
            'grupos' => $grupos,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $grupos
     * @return array{actualizadas: int, sin_cambios: int, omitidas: int, no_encontradas: int, ambiguas: int, no_aceptadas: int}
     */
    public function aplicar(array $grupos, string $usuario): array
    {
        $stats = [
            'actualizadas' => 0,
            'sin_cambios' => 0,
            'omitidas' => 0,
            'no_encontradas' => 0,
            'ambiguas' => 0,
            'no_aceptadas' => 0,
        ];

        DB::transaction(function () use ($grupos, $usuario, &$stats): void {
            foreach ($grupos as $grupo) {
                $estadoCruce = (string) ($grupo['cruce'] ?? '');
                if ($estadoCruce === 'no_encontrada') {
                    $stats['no_encontradas']++;
                    $stats['omitidas']++;
                    continue;
                }
                if ($estadoCruce === 'ambigua') {
                    $stats['ambiguas']++;
                    $stats['omitidas']++;
                    continue;
                }
                if ($estadoCruce === 'no_aceptada') {
                    $stats['no_aceptadas']++;
                    $stats['omitidas']++;
                    continue;
                }
                if ($estadoCruce !== 'ok') {
                    $stats['omitidas']++;
                    continue;
                }

                $nronota = (int) ($grupo['nronota'] ?? 0);
                $nota = Nota::query()->find($nronota);
                if (! $nota || ! $nota->estaAceptada()) {
                    $stats['omitidas']++;
                    continue;
                }

                $cambioDespacho = $this->guardarDespacho($nota, $grupo, $usuario);
                $cambioComuna = $this->guardarComuna($nota, $grupo);
                if ($cambioDespacho || $cambioComuna) {
                    $stats['actualizadas']++;
                } else {
                    $stats['sin_cambios']++;
                }
            }
        });

        return $stats;
    }

    public function validarArchivo(UploadedFile $archivo): void
    {
        $ext = strtolower((string) $archivo->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx', 'xls'], true)) {
            throw new RuntimeException('El archivo debe ser Excel (.xlsx o .xls) del reporte de trazabilidad de Correos de Chile.');
        }
        if ($archivo->getSize() > self::MAX_BYTES) {
            throw new RuntimeException('El archivo supera el tamaño máximo de 10 MB.');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function parseSpreadsheet(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        if (method_exists($reader, 'setReadDataOnly')) {
            $reader->setReadDataOnly(true);
        }

        $spreadsheet = $reader->load($path);
        $sheet = $spreadsheet->getSheetByName('Data') ?? $spreadsheet->getActiveSheet();
        $highestRow = (int) $sheet->getHighestDataRow();
        $highestColumnIndex = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        $headerRow = null;
        $map = null;
        for ($row = 1; $row <= min($highestRow, 20); $row++) {
            $values = $this->readRow($sheet, $row, $highestColumnIndex);
            $candidate = $this->detectHeaderMap($values);
            if ($candidate !== null) {
                $headerRow = $row;
                $map = $candidate;
                break;
            }
        }

        if ($headerRow === null || $map === null) {
            throw new RuntimeException(
                'No se encontró el encabezado del reporte de trazabilidad (Referencia Cliente, Numero envío y Estado).'
            );
        }

        $filas = [];
        for ($row = $headerRow + 1; $row <= $highestRow; $row++) {
            $values = $this->readRow($sheet, $row, $highestColumnIndex);
            $referencia = trim((string) ($values[$map['referencia']] ?? ''));
            $envio = $this->normalizarEnvio($values[$map['envio']] ?? null);
            if ($referencia === '' && $envio === '') {
                continue;
            }

            $oc = $this->extraerOc($referencia);
            if ($oc === null) {
                continue;
            }
            if ($envio === '') {
                continue;
            }

            $filas[] = [
                'excel_row' => $row,
                'referencia' => $referencia,
                'oc' => $oc,
                'numero_envio' => $envio,
                'estado_correos' => trim((string) ($values[$map['estado']] ?? '')),
                'fecha_expedicion' => $this->parseFecha($values[$map['fecha_expedicion']] ?? null),
                'fecha_salida' => $this->parseFecha($values[$map['fecha_salida']] ?? null),
                'fecha_llegada' => $this->parseFecha($values[$map['fecha_llegada']] ?? null),
                'fecha_entrega' => $this->parseFecha($values[$map['fecha_entrega']] ?? null),
                'bultos' => $this->parseEntero($values[$map['bultos']] ?? null),
                'comuna' => $this->parseTexto($values[$map['comuna_destino']] ?? null, 120),
                'factura_guia' => $this->extraerFacturaGuia((string) ($values[$map['observaciones']] ?? '')),
            ];
        }

        if ($filas === []) {
            throw new RuntimeException('El Excel no tiene filas con O/C y número de envío.');
        }

        return $filas;
    }

    public function extraerOc(string $referencia): ?string
    {
        if (preg_match(self::OC_REGEX, strtoupper($referencia), $m) !== 1) {
            return null;
        }

        return strtoupper($m[1]);
    }

    /**
     * Saca factura o guía desde Observaciones. Ignora vacíos, "-" y comentarios sin documento.
     */
    public function extraerFacturaGuia(string $observacion): string
    {
        $texto = trim($observacion);
        if ($texto === '' || $texto === '-') {
            return '';
        }

        if (preg_match('/^\d{3,12}$/', $texto) === 1) {
            return $texto;
        }

        $patrones = [
            '/\bG\s*-?\s*\d+(?:\s*-\s*F\s*:?\s*\d+)?/iu',
            '/\b(?:FACTURA|FACT|FA)\s*(?:N[°º.]?\s*)?[:\-]?\s*[A-Z]?\d[\w\/-]*/iu',
            '/\b(?:GU[IÍ]A|GD)\s*(?:N[°º.]?\s*)?[:\-]?\s*[A-Z]?\d[\w\/-]*/iu',
            '/\bF\s*[:\-]\s*\d+/iu',
        ];
        foreach ($patrones as $patron) {
            if (preg_match($patron, $texto, $m) === 1) {
                return mb_substr(preg_replace('/\s+/', ' ', trim($m[0])) ?? trim($m[0]), 0, 120);
            }
        }

        if (preg_match('/^[A-Z0-9][A-Z0-9 .:_\/-]{0,40}$/iu', $texto) === 1
            && preg_match('/\d/', $texto) === 1
            && preg_match('/(?:factura|gu[ií]a|fa\b|gd\b|g\s*-?\s*\d|f\s*[:\-]\s*\d)/iu', $texto) === 1) {
            return mb_substr($texto, 0, 120);
        }

        return '';
    }

    /**
     * @param  list<array<string, mixed>>  $filas
     * @return list<array<string, mixed>>
     */
    public function agruparPorOc(array $filas): array
    {
        $porEnvio = [];
        foreach ($filas as $fila) {
            $envio = (string) $fila['numero_envio'];
            if (! isset($porEnvio[$envio])) {
                $porEnvio[$envio] = $fila;
                continue;
            }
            if (trim((string) ($porEnvio[$envio]['factura_guia'] ?? '')) === ''
                && trim((string) ($fila['factura_guia'] ?? '')) !== '') {
                $porEnvio[$envio]['factura_guia'] = $fila['factura_guia'];
            }
            if (trim((string) ($porEnvio[$envio]['comuna'] ?? '')) === ''
                && trim((string) ($fila['comuna'] ?? '')) !== '') {
                $porEnvio[$envio]['comuna'] = $fila['comuna'];
            }
        }

        $porOc = [];
        foreach ($porEnvio as $fila) {
            $oc = (string) $fila['oc'];
            $porOc[$oc][] = $fila;
        }

        $grupos = [];
        foreach ($porOc as $oc => $envios) {
            usort($envios, function (array $a, array $b): int {
                $fa = (string) ($a['fecha_expedicion'] ?? '');
                $fb = (string) ($b['fecha_expedicion'] ?? '');
                if ($fa !== $fb) {
                    return $fb <=> $fa;
                }
                $ea = $this->estadoCotiz((string) $a['estado_correos']) === 'ENTREGADO' ? 1 : 0;
                $eb = $this->estadoCotiz((string) $b['estado_correos']) === 'ENTREGADO' ? 1 : 0;

                return $eb <=> $ea;
            });

            $principal = $envios[0];
            $trackings = [];
            foreach ($envios as $envio) {
                $nro = (string) $envio['numero_envio'];
                if ($nro !== '' && ! in_array($nro, $trackings, true)) {
                    $trackings[] = $nro;
                }
            }

            $estadoCotiz = $this->estadoCotiz((string) $principal['estado_correos']);
            $fechaSalida = $principal['fecha_salida'] ?: $principal['fecha_expedicion'];
            $fechaEntrega = null;
            if ($estadoCotiz === 'ENTREGADO') {
                $fechaEntrega = $principal['fecha_entrega'] ?: $principal['fecha_llegada'];
            }

            $comuna = trim((string) ($principal['comuna'] ?? ''));
            if ($comuna === '') {
                foreach ($envios as $envio) {
                    $candidata = trim((string) ($envio['comuna'] ?? ''));
                    if ($candidata !== '') {
                        $comuna = $candidata;
                        break;
                    }
                }
            }

            $facturaGuia = trim((string) ($principal['factura_guia'] ?? ''));
            if ($facturaGuia === '') {
                foreach ($envios as $envio) {
                    $candidata = trim((string) ($envio['factura_guia'] ?? ''));
                    if ($candidata !== '') {
                        $facturaGuia = $candidata;
                        break;
                    }
                }
            }

            $grupos[] = [
                'oc' => $oc,
                'referencia' => (string) $principal['referencia'],
                'orden_envio' => mb_substr(implode(' / ', $trackings), 0, 80),
                'envios' => $trackings,
                'varios_envios' => count($trackings) > 1,
                'estado_correos' => (string) $principal['estado_correos'],
                'estado_entrega' => $estadoCotiz,
                'fecha_salida' => $fechaSalida,
                'fecha_entrega_real' => $fechaEntrega,
                'bultos' => $principal['bultos'],
                'comuna' => $comuna,
                'destino' => $comuna,
                'factura_guia' => $facturaGuia,
            ];
        }

        usort($grupos, static fn (array $a, array $b): int => strcmp((string) $a['oc'], (string) $b['oc']));

        return $grupos;
    }

    public function estadoCotiz(string $estadoCorreos): ?string
    {
        $codigo = strtoupper(trim($estadoCorreos));
        if (preg_match('/^\(([A-Z]+)\)/', $codigo, $m) === 1) {
            $codigo = $m[1];
        }

        return match ($codigo) {
            'ENT' => 'ENTREGADO',
            'CRR', 'PTE', 'WEB' => 'EN TRANSITO',
            default => null,
        };
    }

    /**
     * @param  list<array<string, mixed>>  $grupos
     * @return list<array<string, mixed>>
     */
    private function cruzarConNotas(array $grupos): array
    {
        $indice = $this->indiceNotasPorOc();

        foreach ($grupos as &$grupo) {
            $oc = (string) $grupo['oc'];
            $candidatas = $indice[$oc] ?? [];
            if ($candidatas === []) {
                $grupo['cruce'] = 'no_encontrada';
                $grupo['nronota'] = null;
                $grupo['nota_estado'] = null;
                $grupo['mensaje'] = 'No hay cotización en este sitio con esa O/C.';
                continue;
            }
            if (count($candidatas) > 1) {
                $grupo['cruce'] = 'ambigua';
                $grupo['nronota'] = null;
                $grupo['nota_estado'] = null;
                $grupo['mensaje'] = 'Hay más de una cotización con esa O/C: '.implode(', ', array_map(
                    static fn (Nota $n): string => '#'.$n->nronota,
                    $candidatas
                ));
                continue;
            }

            $nota = $candidatas[0];
            $despacho = $nota->despacho;
            $grupo['nronota'] = (int) $nota->nronota;
            $grupo['nota_estado'] = (string) $nota->estado;
            $grupo['despacho_actual'] = $despacho?->orden_envio;
            $grupo['despacho_actual_estado'] = $despacho?->estado_entrega;
            $grupo['comuna_actual'] = trim((string) ($nota->comuna ?? ''));
            $grupo['factura_guia_actual'] = trim((string) ($despacho?->factura_guia ?? ''));
            if (! $nota->estaAceptada()) {
                $grupo['cruce'] = 'no_aceptada';
                $grupo['mensaje'] = 'La cotización #'.$nota->nronota.' no está aceptada.';
                continue;
            }

            $grupo['cruce'] = 'ok';
            $cambios = $this->cambiosDespacho($despacho, $grupo);
            $cambiosNota = $this->cambiosNota($nota, $grupo);
            $camposCambio = array_merge(array_keys($cambios), array_keys($cambiosNota));
            $grupo['accion'] = $despacho === null ? 'nuevo' : ($camposCambio === [] ? 'sin_cambios' : 'completar');
            $grupo['cambios'] = array_values(array_map(
                static fn (string $campo): string => self::etiquetaCampo($campo),
                $camposCambio,
            ));

            $avisos = [];
            if ($grupo['accion'] === 'nuevo') {
                $avisos[] = 'Despacho nuevo.';
            } elseif ($grupo['accion'] === 'sin_cambios') {
                $avisos[] = 'Ya cargado; no se modifica.';
            } else {
                $avisos[] = 'Ya cargado; solo se completa: '.implode(', ', $grupo['cambios']).'.';
            }
            if ($grupo['varios_envios']) {
                $avisos[] = 'Varios envíos; se usa el más reciente y se guardan todos los tracking.';
            }
            if ($grupo['estado_entrega'] === null) {
                $avisos[] = 'Estado Correos sin equivalencia; no se cambia el estado de entrega.';
            }
            $grupo['mensaje'] = implode(' ', $avisos);
        }
        unset($grupo);

        return $grupos;
    }

    /**
     * @return array<string, list<Nota>>
     */
    private function indiceNotasPorOc(): array
    {
        $notas = Nota::query()
            ->with(['mpSeguimiento', 'despacho'])
            ->where(function ($q): void {
                $q->whereRaw("trim(coalesce(ocompra, '')) <> ''")
                    ->orWhereHas('mpSeguimiento', function ($seg): void {
                        $seg->whereRaw("trim(coalesce(ocompra_mp, '')) <> ''");
                    });
            })
            ->get();

        $indice = [];
        foreach ($notas as $nota) {
            $oc = $this->extraerOc($nota->ocompraEfectiva()) ?? strtoupper(trim($nota->ocompraEfectiva()));
            if ($oc === '') {
                continue;
            }
            $indice[$oc][] = $nota;
        }

        return $indice;
    }

    /**
     * @param  array<string, mixed>  $grupo
     */
    private function guardarDespacho(Nota $nota, array $grupo, string $usuario): bool
    {
        $existente = NotaDespacho::query()->find((int) $nota->nronota);
        $cambios = $this->cambiosDespacho($existente, $grupo);
        if ($cambios === []) {
            return false;
        }

        $despacho = $existente ?? new NotaDespacho(['nronota' => (int) $nota->nronota]);
        foreach ($cambios as $campo => $valor) {
            $despacho->{$campo} = $valor;
        }

        $usuario = trim($usuario);
        $despacho->actualizado_por = $usuario !== '' ? mb_substr($usuario, 0, 50) : $despacho->actualizado_por;
        $despacho->save();

        return true;
    }

    /**
     * Completa notas.comuna con Comuna destino del Excel solo si la nota la tiene vacía.
     *
     * @param  array<string, mixed>  $grupo
     */
    private function guardarComuna(Nota $nota, array $grupo): bool
    {
        $cambios = $this->cambiosNota($nota, $grupo);
        if ($cambios === []) {
            return false;
        }

        $nota->comuna = $cambios['comuna'];
        $nota->save();

        return true;
    }

    /**
     * @param  array<string, mixed>  $grupo
     * @return array<string, string>
     */
    public function cambiosNota(Nota $nota, array $grupo): array
    {
        $comunaExcel = trim((string) ($grupo['comuna'] ?? ''));
        if ($comunaExcel === '' || trim((string) ($nota->comuna ?? '')) !== '') {
            return [];
        }

        return ['comuna' => mb_substr($comunaExcel, 0, 120)];
    }

    /**
     * Campos del Excel que se escriben sin pisar lo ya cargado:
     * solo se completan vacíos y el estado solo avanza de "en curso" a ENTREGADO.
     *
     * @param  array<string, mixed>  $grupo
     * @return array<string, mixed>
     */
    public function cambiosDespacho(?NotaDespacho $actual, array $grupo): array
    {
        $cambios = [];

        $tracking = trim((string) ($grupo['orden_envio'] ?? ''));
        if ($tracking !== '' && trim((string) ($actual?->orden_envio ?? '')) === '') {
            $cambios['orden_envio'] = $tracking;
        }

        $facturaGuia = trim((string) ($grupo['factura_guia'] ?? ''));
        if ($facturaGuia !== '' && trim((string) ($actual?->factura_guia ?? '')) === '') {
            $cambios['factura_guia'] = mb_substr($facturaGuia, 0, 120);
        }

        if (! empty($grupo['fecha_salida']) && $actual?->fecha_salida === null) {
            $cambios['fecha_salida'] = $grupo['fecha_salida'];
        }

        $bultos = $grupo['bultos'] ?? null;
        if ($bultos !== null && $bultos !== '' && (int) $bultos > 0 && (int) ($actual?->bultos ?? 0) <= 0) {
            $cambios['bultos'] = (int) $bultos;
        }

        $estadoNuevo = (string) ($grupo['estado_entrega'] ?? '');
        $estadoActual = trim((string) ($actual?->estado_entrega ?? ''));
        if ($estadoNuevo !== '' && in_array($estadoNuevo, NotaDespacho::ESTADOS_ENTREGA, true)) {
            $avanza = $estadoActual === ''
                || ($estadoNuevo === 'ENTREGADO' && in_array($estadoActual, self::ESTADOS_EN_CURSO, true));
            if ($avanza && $estadoNuevo !== $estadoActual) {
                $cambios['estado_entrega'] = $estadoNuevo;
            }
        }

        $estadoFinal = $cambios['estado_entrega'] ?? $estadoActual;
        if (! empty($grupo['fecha_entrega_real'])
            && $estadoFinal === 'ENTREGADO'
            && $actual?->fecha_entrega_real === null) {
            $cambios['fecha_entrega_real'] = $grupo['fecha_entrega_real'];
        }

        return $cambios;
    }

    private static function etiquetaCampo(string $campo): string
    {
        return match ($campo) {
            'orden_envio' => 'tracking',
            'factura_guia' => 'factura/guia',
            'fecha_salida' => 'fecha salida',
            'bultos' => 'bultos',
            'estado_entrega' => 'estado',
            'fecha_entrega_real' => 'fecha entrega',
            'comuna' => 'comuna',
            default => $campo,
        };
    }

    /**
     * @param  list<mixed>  $values
     * @return array<string, int>|null
     */
    private function detectHeaderMap(array $values): ?array
    {
        $norm = [];
        foreach ($values as $i => $value) {
            $norm[$i] = $this->normalizarEncabezado((string) $value);
        }

        $referencia = $this->indiceEncabezado($norm, ['referencia cliente', 'referencia']);
        $envio = $this->indiceEncabezado($norm, ['numero envio', 'n envio', 'numero de envio']);
        $estado = $this->indiceEncabezado($norm, ['estado']);
        if ($referencia === null || $envio === null || $estado === null) {
            return null;
        }

        return [
            'referencia' => $referencia,
            'envio' => $envio,
            'estado' => $estado,
            'fecha_expedicion' => $this->indiceEncabezado($norm, ['fecha expedicion']) ?? 1,
            'observaciones' => $this->indiceEncabezado($norm, ['observaciones', 'observacion']) ?? 4,
            'fecha_salida' => $this->indiceEncabezado($norm, ['fecha salida']) ?? 5,
            'fecha_llegada' => $this->indiceEncabezado($norm, ['fecha llegada']) ?? 6,
            'fecha_entrega' => $this->indiceEncabezado($norm, ['fecha entrega']) ?? 8,
            'comuna_destino' => $this->indiceEncabezado($norm, ['comuna destino']) ?? 16,
            'bultos' => $this->indiceEncabezado($norm, ['num bultos', 'numbultos', 'bultos']) ?? 18,
        ];
    }

    /**
     * @param  array<int, string>  $norm
     * @param  list<string>  $candidatos
     */
    private function indiceEncabezado(array $norm, array $candidatos): ?int
    {
        foreach ($norm as $i => $texto) {
            if (in_array($texto, $candidatos, true)) {
                return $i;
            }
        }

        return null;
    }

    private function normalizarEncabezado(string $texto): string
    {
        $texto = mb_strtolower(trim($texto));
        $texto = strtr($texto, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n',
            'ü' => 'u',
        ]);
        $texto = preg_replace('/[^a-z0-9]+/', ' ', $texto) ?? $texto;

        return trim($texto);
    }

    /**
     * @return list<mixed>
     */
    private function readRow(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $row, int $highestColumnIndex): array
    {
        $values = [];
        for ($col = 1; $col <= $highestColumnIndex; $col++) {
            $values[] = $sheet->getCell([$col, $row])->getValue();
        }

        return $values;
    }

    private function normalizarEnvio(mixed $valor): string
    {
        if ($valor === null || $valor === '') {
            return '';
        }
        if (is_int($valor) || is_float($valor)) {
            return preg_replace('/\D+/', '', sprintf('%.0f', $valor)) ?? '';
        }

        return preg_replace('/\s+/', '', trim((string) $valor)) ?? '';
    }

    private function parseTexto(mixed $valor, int $max): string
    {
        $texto = trim((string) ($valor ?? ''));
        if ($texto === '' || $texto === '-') {
            return '';
        }

        return mb_substr($texto, 0, $max);
    }

    private function parseEntero(mixed $valor): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (is_numeric($valor)) {
            return max(0, (int) round((float) $valor));
        }

        return null;
    }

    private function parseFecha(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        try {
            if ($valor instanceof DateTimeInterface) {
                return Carbon::instance(\DateTime::createFromInterface($valor))
                    ->timezone(HoraChile::timezone())
                    ->toDateString();
            }
            if (is_numeric($valor) && (float) $valor > 20000) {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $valor))
                    ->timezone(HoraChile::timezone())
                    ->toDateString();
            }

            $texto = trim((string) $valor);
            if ($texto === '' || $texto === '-') {
                return null;
            }

            foreach (['!d-m-Y H:i:s', '!d-m-Y H:i', '!d-m-Y', '!d/m/Y H:i:s', '!d/m/Y'] as $formato) {
                try {
                    $dt = Carbon::createFromFormat($formato, $texto, HoraChile::timezone());
                    if ($dt instanceof Carbon) {
                        return $dt->toDateString();
                    }
                } catch (\Throwable) {
                    continue;
                }
            }

            return Carbon::parse($texto)->timezone(HoraChile::timezone())->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
