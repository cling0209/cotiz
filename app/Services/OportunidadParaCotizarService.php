<?php

namespace App\Services;

use App\Models\Nota;
use App\Models\OportunidadEncontrada;
use App\Models\OportunidadPalabraClave;
use App\Models\OportunidadTomada;
use App\Models\NotaCotizarIaAplicacion;
use App\Models\OportunidadCotizarIa;
use App\Models\OportunidadVisita;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class OportunidadParaCotizarService
{
    private const CACHE_SEGUNDOS = 60;

    /** Tope de tiempo para abrir fichas dentro de una página del listado. */
    private ?float $fichaPresupuestoHasta = null;

    public const REGION_TAMANO_PAGINA = 50;

    /** Tope de seguridad (10.000 ítems). Se para antes si la página viene incompleta. */
    public const REGION_MAX_PAGINAS_SEGURIDAD = 500;

    public static function maxPaginasRegion(): int
    {
        $n = (int) config('cotiz.mercadopublico.oportunidad_max_paginas', self::REGION_MAX_PAGINAS_SEGURIDAD);

        return max(1, min(self::REGION_MAX_PAGINAS_SEGURIDAD, $n));
    }

    public function __construct(
        protected CompraAgilApiService $api,
        protected CompraAgilOportunidadService $oportunidad,
        protected CompraAgilPayloadMapper $mapper,
        protected OportunidadEncontradaRelayService $encontradaRelay,
        protected NotaService $notaService,
    ) {}

    public function apiConfigurada(): bool
    {
        return $this->api->isConfigured();
    }

    /**
     * @return list<string>
     */
    public function palabrasClave(): array
    {
        return OportunidadPalabraClave::query()
            ->orderByRaw('LOWER(frase) ASC')
            ->orderBy('id')
            ->pluck('frase')
            ->map(fn ($f) => trim((string) $f))
            ->filter(fn ($f) => $f !== '')
            ->values()
            ->all();
    }

    /**
     * Frases que aplican a una región: sin restricción (todas) + las que incluyen el código.
     *
     * @return list<string>
     */
    public function palabrasClaveParaRegion(int $region): array
    {
        if ($region < 1) {
            return [];
        }

        $out = [];
        foreach ($this->palabrasClaveConRegiones() as $row) {
            $frase = trim((string) ($row['frase'] ?? ''));
            if ($frase === '') {
                continue;
            }

            $codigos = $row['regiones'] ?? [];
            if ($codigos === [] || in_array($region, $codigos, true)) {
                $out[] = $frase;
            }
        }

        return array_values(array_unique($out));
    }

    public function regionTienePalabrasClave(int $region): bool
    {
        return $this->palabrasClaveParaRegion($region) !== [];
    }

    /**
     * Términos a excluir por frase (solo frases que tienen alguno).
     *
     * @return array<string, list<string>>
     */
    public function exclusionesPorFrase(): array
    {
        $out = [];
        foreach ($this->palabrasClaveConRegiones() as $row) {
            if (($row['excluir'] ?? []) !== []) {
                $out[$row['frase']] = $row['excluir'];
            }
        }

        return $out;
    }

    /**
     * @return list<array{frase: string, regiones: list<int>, excluir: list<string>}>
     */
    private function palabrasClaveConRegiones(): array
    {
        return OportunidadPalabraClave::query()
            ->with('regiones')
            ->orderByRaw('LOWER(frase) ASC')
            ->orderBy('id')
            ->get()
            ->map(fn (OportunidadPalabraClave $p) => [
                'frase' => trim((string) $p->frase),
                'regiones' => $p->codigosRegion(),
                'excluir' => $p->terminosExcluidos(),
            ])
            ->filter(fn (array $row) => ($row['frase'] ?? '') !== '')
            ->values()
            ->all();
    }

    public function fechaBusquedaHoy(): string
    {
        return now()->timezone(config('app.timezone'))->toDateString();
    }

    /**
     * Normaliza una fecha de búsqueda (Y-m-d). Si viene vacía, usa hoy.
     */
    public function normalizarFechaBusqueda(mixed $fecha = null): string
    {
        $texto = trim((string) ($fecha ?? ''));
        if ($texto === '') {
            return $this->fechaBusquedaHoy();
        }

        try {
            return Carbon::parse($texto)
                ->timezone(config('app.timezone'))
                ->toDateString();
        } catch (\Throwable) {
            return $this->fechaBusquedaHoy();
        }
    }

    /**
     * Oportunidades ya grabadas hoy (para mostrar al abrir la pantalla).
     *
     * @return list<array<string, mixed>>
     */
    public function listarGuardadasHoy(): array
    {
        return $this->listarGuardadasEn($this->fechaBusquedaHoy());
    }

    /**
     * Vigentes acumuladas desde la fecha de inicio de búsqueda (catch-up),
     * sin duplicar código si aparece en más de un día.
     *
     * @return list<array<string, mixed>>
     */
    public function listarGuardadasVigentesDesde(?string $desde = null, ?int $userId = null, bool $incluirCotizarIaVeces = false): array
    {
        $desde = $this->normalizarFechaBusqueda(
            $desde ?? config('cotiz.mercadopublico.fecha_inicio_busqueda', '2026-07-14'),
        );
        $hasta = $this->fechaBusquedaHoy();
        $codigosTomados = $this->codigosTomadosNormalizados();

        $rows = OportunidadEncontrada::query()
            ->whereDate('fecha_busqueda', '>=', $desde)
            ->whereDate('fecha_busqueda', '<=', $hasta)
            ->where(function ($query) {
                $query->whereNull('fecha_cierre')
                    ->orWhere('fecha_cierre', '>', now());
            })
            ->when(
                $codigosTomados !== [],
                fn ($query) => $query->whereNotIn('codigo', $codigosTomados),
            )
            ->orderByDesc('fecha_busqueda')
            ->orderByDesc('monto_presupuesto_clp')
            ->orderByRaw('cantidad_productos ASC NULLS LAST')
            ->orderBy('codigo')
            ->get();

        $porCodigo = [];
        foreach ($rows as $row) {
            $codigo = strtoupper(trim((string) $row->codigo));
            if ($codigo === '' || isset($porCodigo[$codigo])) {
                continue;
            }
            $porCodigo[$codigo] = $row->toResumen();
        }

        $items = array_values($porCodigo);
        usort($items, [$this, 'compararOportunidades']);

        $items = $this->adjuntarVisitasUsuario($items, $userId);
        if ($incluirCotizarIaVeces) {
            $items = $this->adjuntarCotizarIaVeces($items);
        }

        return $items;
    }

    /**
     * Códigos vigentes únicos (mismo universo que el listado para cotizar).
     *
     * @return list<string>
     */
    public function codigosVigentesUnicos(?string $desde = null): array
    {
        $desde = $this->normalizarFechaBusqueda(
            $desde ?? config('cotiz.mercadopublico.fecha_inicio_busqueda', '2026-07-14'),
        );
        $hasta = $this->fechaBusquedaHoy();
        $codigosTomados = $this->codigosTomadosNormalizados();

        $codigos = OportunidadEncontrada::query()
            ->whereDate('fecha_busqueda', '>=', $desde)
            ->whereDate('fecha_busqueda', '<=', $hasta)
            ->where(function ($query) {
                $query->whereNull('fecha_cierre')
                    ->orWhere('fecha_cierre', '>', now());
            })
            ->when(
                $codigosTomados !== [],
                fn ($query) => $query->whereNotIn('codigo', $codigosTomados),
            )
            ->pluck('codigo')
            ->map(fn ($c) => strtoupper(trim((string) $c)))
            ->filter(fn ($c) => $c !== '')
            ->unique()
            ->values()
            ->all();

        return $codigos;
    }

    /**
     * Vigentes con vínculo (mismo universo que el plan de adjuntos MP).
     *
     * @return list<string>
     */
    public function codigosVigentesConVinculoUnicos(?string $desde = null): array
    {
        $desde = $this->normalizarFechaBusqueda(
            $desde ?? config('cotiz.mercadopublico.fecha_inicio_busqueda', '2026-07-14'),
        );
        $hasta = $this->fechaBusquedaHoy();
        $codigosTomados = $this->codigosTomadosNormalizados();

        return OportunidadEncontrada::query()
            ->whereDate('fecha_busqueda', '>=', $desde)
            ->whereDate('fecha_busqueda', '<=', $hasta)
            ->where(function ($query) {
                $query->whereRaw('vinculo_completo IS TRUE')
                    ->orWhereNotNull('vinculo_preview_json');
            })
            ->where(function ($query) {
                $query->whereNull('fecha_cierre')
                    ->orWhere('fecha_cierre', '>', now());
            })
            ->when(
                $codigosTomados !== [],
                fn ($query) => $query->whereNotIn('codigo', $codigosTomados),
            )
            ->pluck('codigo')
            ->map(fn ($c) => strtoupper(trim((string) $c)))
            ->filter(fn ($c) => $c !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Registra una visita del usuario a una oportunidad (Ir a cotizar).
     */
    public function registrarVisita(int $userId, string $codigo): int
    {
        $codigo = strtoupper(trim($codigo));
        if ($userId <= 0 || $codigo === '') {
            return 0;
        }

        if (! \Illuminate\Support\Facades\Schema::hasTable('oportunidad_visitas')) {
            return 0;
        }

        return (int) DB::transaction(function () use ($userId, $codigo) {
            $visita = OportunidadVisita::query()->firstOrNew([
                'user_id' => $userId,
                'codigo' => $codigo,
            ]);
            $visita->veces = (int) ($visita->veces ?? 0) + 1;
            $visita->ultima_visita_at = now();
            $visita->save();

            return (int) $visita->veces;
        });
    }

    /**
     * Ejecución exitosa de la vista previa «Cotizar con IA» (botón / preview por código MP).
     *
     * @return array{cotizar_ia_veces: int, cotizar_ia_aplicadas_veces: int}
     */
    public function registrarCotizarIaEjecucion(string $codigo): array
    {
        $codigo = strtoupper(trim($codigo));
        if ($codigo === '') {
            return ['cotizar_ia_veces' => 0, 'cotizar_ia_aplicadas_veces' => 0];
        }

        if (! \Illuminate\Support\Facades\Schema::hasTable('oportunidad_cotizar_ia')) {
            return ['cotizar_ia_veces' => 0, 'cotizar_ia_aplicadas_veces' => 0];
        }

        return DB::transaction(function () use ($codigo) {
            $row = OportunidadCotizarIa::query()->firstOrNew([
                'codigo' => $codigo,
            ]);
            $row->veces = (int) ($row->veces ?? 0) + 1;
            $row->ultimo_uso_at = now();
            $row->save();

            return [
                'cotizar_ia_veces' => (int) $row->veces,
                'cotizar_ia_aplicadas_veces' => (int) ($row->veces_aplicada ?? 0),
            ];
        });
    }

    /**
     * Aplicación exitosa de líneas «Cotizar con IA» en una nota (contador por oportunidad + historial por nota).
     *
     * @return array{cotizar_ia_veces: int, cotizar_ia_aplicadas_veces: int, cotizar_ia_aplicaciones_nota: int}
     */
    public function registrarCotizarIaAplicacion(string $codigo, int $nronota, string $usuario, int $lineasAgregadas): array
    {
        $codigo = strtoupper(trim($codigo));
        $usuario = trim($usuario);
        if ($codigo === '' || $nronota <= 0 || $usuario === '') {
            return [
                'cotizar_ia_veces' => 0,
                'cotizar_ia_aplicadas_veces' => 0,
                'cotizar_ia_aplicaciones_nota' => 0,
            ];
        }

        $lineasAgregadas = max(0, $lineasAgregadas);
        $ahora = now();

        return DB::transaction(function () use ($codigo, $nronota, $usuario, $lineasAgregadas, $ahora) {
            $vecesEjec = 0;
            $vecesAplic = 0;

            if (\Illuminate\Support\Facades\Schema::hasTable('oportunidad_cotizar_ia')) {
                $row = OportunidadCotizarIa::query()->firstOrNew(['codigo' => $codigo]);
                $row->veces_aplicada = (int) ($row->veces_aplicada ?? 0) + 1;
                $row->ultima_aplicacion_at = $ahora;
                $row->save();
                $vecesEjec = (int) ($row->veces ?? 0);
                $vecesAplic = (int) $row->veces_aplicada;
            }

            $aplicacionesNota = 0;
            if (\Illuminate\Support\Facades\Schema::hasTable('nota_cotizar_ia_aplicaciones')) {
                NotaCotizarIaAplicacion::query()->create([
                    'nronota' => $nronota,
                    'codigo' => $codigo,
                    'usuario' => $usuario,
                    'lineas_agregadas' => $lineasAgregadas,
                    'aplicado_at' => $ahora,
                ]);
                $aplicacionesNota = (int) NotaCotizarIaAplicacion::query()
                    ->where('nronota', $nronota)
                    ->count();
            }

            return [
                'cotizar_ia_veces' => $vecesEjec,
                'cotizar_ia_aplicadas_veces' => $vecesAplic,
                'cotizar_ia_aplicaciones_nota' => $aplicacionesNota,
            ];
        });
    }

    /**
     * Ejecutivos activos (no bloqueados) disponibles para asignar una oportunidad.
     *
     * @return Collection<int, User>
     */
    public function ejecutivosParaAsignar(): Collection
    {
        return User::query()
            ->where('perfil', User::PERFIL_EJECUTIVO)
            ->where('activo', true)
            ->orderBy('nombre')
            ->orderBy('apellidop')
            ->orderBy('username')
            ->get();
    }

    public function encontrarVigentePorCodigo(string $codigo): ?OportunidadEncontrada
    {
        $codigo = strtoupper(trim($codigo));
        if ($codigo === '') {
            return null;
        }

        return OportunidadEncontrada::query()
            ->whereRaw('upper(trim(codigo)) = ?', [$codigo])
            ->where(function ($query) {
                $query->whereNull('fecha_cierre')
                    ->orWhere('fecha_cierre', '>', now());
            })
            ->orderByDesc('fecha_busqueda')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Crea una cotización asignada al ejecutivo, reserva el código y saca la oportunidad del listado.
     */
    public function asignarAEjecutivo(string $codigo, User $ejecutivo, User $asignador): Nota
    {
        $codigo = strtoupper(trim($codigo));
        if ($codigo === '') {
            throw new RuntimeException('Código de oportunidad inválido.');
        }

        if (! $asignador->isSuperAdmin()) {
            throw new RuntimeException('Solo un administrador puede asignar oportunidades.');
        }

        if (! $ejecutivo->isEjecutivo() || ! $ejecutivo->isActivo()) {
            throw new RuntimeException('Seleccione un ejecutivo activo (no bloqueado).');
        }

        $oportunidad = $this->encontrarVigentePorCodigo($codigo);
        if (! $oportunidad) {
            throw new RuntimeException('No se encontró la oportunidad vigente «'.$codigo.'».');
        }

        $tomados = array_fill_keys($this->codigosTomadosNormalizados(), true);
        if (isset($tomados[$codigo])) {
            throw new RuntimeException('La oportunidad «'.$codigo.'» ya fue tomada o cotizada.');
        }

        return DB::transaction(function () use ($codigo, $ejecutivo, $asignador, $oportunidad) {
            $nota = $this->notaService->crear($ejecutivo->username);

            if ($error = $this->notaService->validarNumeroCotizacion($nota, $codigo)) {
                throw new RuntimeException($error);
            }

            $descripcion = trim((string) ($oportunidad->nombre ?? ''));
            if ($descripcion === '') {
                $descripcion = 'Cotización '.$codigo;
            }

            $nota = $this->notaService->modificarCabecera($nota, [
                'encargado' => $codigo,
                'descripcion' => mb_substr($descripcion, 0, 500),
                'empresa' => mb_substr(trim((string) ($oportunidad->organismo ?? '')), 0, 100),
                'rutempresa' => mb_substr(trim((string) ($oportunidad->rut_organismo ?? '')), 0, 10),
                'direccion_entrega' => mb_substr(trim((string) ($oportunidad->direccion ?? '')), 0, 255),
                'region' => $oportunidad->region,
                'nombre_region' => trim((string) ($oportunidad->nombre_region ?? '')),
                'comuna' => trim((string) ($oportunidad->comuna ?? '')),
            ], $asignador->username);

            $nota->update([
                'asignado_por' => $asignador->username,
                'asignado_at' => now(),
            ]);

            return $nota->fresh(['usuarioRel', 'asignadoPorRel']);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function adjuntarVisitasUsuario(array $items, ?int $userId): array
    {
        if ($userId === null || $userId <= 0 || $items === []) {
            foreach ($items as &$item) {
                $item['visitas_usuario'] = 0;
            }
            unset($item);

            return $items;
        }

        $codigos = [];
        foreach ($items as $item) {
            $codigo = strtoupper(trim((string) ($item['codigo'] ?? '')));
            if ($codigo !== '') {
                $codigos[$codigo] = true;
            }
        }

        if ($codigos === []) {
            return $items;
        }

        try {
            $conteos = OportunidadVisita::query()
                ->where('user_id', $userId)
                ->whereIn('codigo', array_keys($codigos))
                ->pluck('veces', 'codigo')
                ->all();
        } catch (\Throwable) {
            $conteos = [];
        }

        foreach ($items as &$item) {
            $codigo = strtoupper(trim((string) ($item['codigo'] ?? '')));
            $item['visitas_usuario'] = (int) ($conteos[$codigo] ?? 0);
        }
        unset($item);

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function adjuntarCotizarIaVeces(array $items): array
    {
        if ($items === []) {
            return $items;
        }

        $codigos = [];
        foreach ($items as $item) {
            $codigo = strtoupper(trim((string) ($item['codigo'] ?? '')));
            if ($codigo !== '') {
                $codigos[$codigo] = true;
            }
        }

        if ($codigos === []) {
            return $items;
        }

        try {
            $filas = OportunidadCotizarIa::query()
                ->whereIn('codigo', array_keys($codigos))
                ->get()
                ->keyBy('codigo');
        } catch (\Throwable) {
            $filas = collect();
        }

        foreach ($items as &$item) {
            $codigo = strtoupper(trim((string) ($item['codigo'] ?? '')));
            $row = $filas->get($codigo);
            $item['cotizar_ia_veces'] = (int) ($row?->veces ?? 0);
            $item['cotizar_ia_aplicadas_veces'] = (int) ($row?->veces_aplicada ?? 0);
        }
        unset($item);

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listarGuardadasEn(mixed $fechaBusqueda = null): array
    {
        $dia = $this->normalizarFechaBusqueda($fechaBusqueda);
        $codigosTomados = $this->codigosTomadosNormalizados();

        $items = OportunidadEncontrada::query()
            ->whereDate('fecha_busqueda', $dia)
            ->where(function ($query) {
                $query->whereNull('fecha_cierre')
                    ->orWhere('fecha_cierre', '>', now());
            })
            ->when(
                $codigosTomados !== [],
                fn ($query) => $query->whereNotIn('codigo', $codigosTomados),
            )
            ->orderByDesc('monto_presupuesto_clp')
            ->orderByRaw('cantidad_productos ASC NULLS LAST')
            ->orderBy('codigo')
            ->get()
            ->map(fn (OportunidadEncontrada $row) => $row->toResumen())
            ->all();

        usort($items, [$this, 'compararOportunidades']);

        return $items;
    }

    /**
     * Códigos ya tomados (tabla oportunidad_tomadas + notas con encargado).
     *
     * @return list<string>
     */
    public function codigosTomadosNormalizados(): array
    {
        return OportunidadTomada::query()
            ->pluck('codigo')
            ->merge(
                Nota::query()
                    ->whereRaw("trim(coalesce(encargado, '')) <> ''")
                    ->pluck('encargado'),
            )
            ->map(fn ($codigo) => strtoupper(trim((string) $codigo)))
            ->filter(fn ($codigo) => $codigo !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    public function codigosGuardadosHoy(): array
    {
        return $this->codigosGuardadosEn($this->fechaBusquedaHoy());
    }

    /**
     * @return list<string>
     */
    public function codigosGuardadosEn(mixed $fechaBusqueda = null): array
    {
        $dia = $this->normalizarFechaBusqueda($fechaBusqueda);

        return OportunidadEncontrada::query()
            ->whereDate('fecha_busqueda', $dia)
            ->pluck('codigo')
            ->map(fn ($c) => strtoupper(trim((string) $c)))
            ->filter(fn ($c) => $c !== '')
            ->values()
            ->all();
    }

    /**
     * Persiste oportunidades encontradas (upsert por código + día).
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function guardarEncontradas(array $items, ?int $userId = null, mixed $fechaBusqueda = null): int
    {
        $dia = $this->normalizarFechaBusqueda($fechaBusqueda);
        $guardadas = 0;
        $paraSync = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $codigo = strtoupper(trim((string) ($item['codigo'] ?? '')));
            if ($codigo === '') {
                continue;
            }

            if (! $this->estaVigente($item['fecha_cierre'] ?? null) || $this->estaTomada($codigo)) {
                continue;
            }

            $palabras = array_values(array_unique(array_filter(array_map(
                static fn ($p) => trim((string) $p),
                is_array($item['palabras_coinciden'] ?? null) ? $item['palabras_coinciden'] : [],
            ))));

            $existente = OportunidadEncontrada::query()
                ->where('codigo', $codigo)
                ->whereDate('fecha_busqueda', $dia)
                ->first();

            if ($existente !== null) {
                $prev = is_array($existente->palabras_coinciden) ? $existente->palabras_coinciden : [];
                $merged = array_values(array_unique(array_merge($prev, $palabras)));
                $attrs = $this->atributosDesdeResumen($item, $dia, $userId, $merged);
                // No borrar cantidad ya obtenida del detalle si el resumen no la trae.
                if (($attrs['cantidad_productos'] ?? null) === null && $existente->cantidad_productos !== null) {
                    unset($attrs['cantidad_productos']);
                }
                if (($existente->coincidencia_origen ?? '') === 'titulo' && ($attrs['coincidencia_origen'] ?? '') === 'detalle') {
                    unset($attrs['coincidencia_origen'], $attrs['coincidencia_detalle']);
                }
                $existente->fill($attrs);
                $existente->save();
                $guardadas++;
                $paraSync[] = $existente->toResumen() + ['fecha_busqueda' => $dia];

                continue;
            }

            $creada = OportunidadEncontrada::query()->create(
                $this->atributosDesdeResumen($item, $dia, $userId, $palabras),
            );
            $guardadas++;
            $paraSync[] = $creada->toResumen() + ['fecha_busqueda' => $dia];
        }

        if ($paraSync !== []) {
            $this->encontradaRelay->replicarItems($paraSync);
        }

        return $guardadas;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  list<string>  $palabras
     * @return array<string, mixed>
     */
    private function atributosDesdeResumen(array $item, string $dia, ?int $userId, array $palabras): array
    {
        $region = isset($item['region']) ? (int) $item['region'] : null;

        $attrs = [
            'codigo' => strtoupper(trim((string) ($item['codigo'] ?? ''))),
            'nombre' => mb_substr(trim((string) ($item['nombre'] ?? '')), 0, 500) ?: null,
            'organismo' => mb_substr(trim((string) ($item['organismo'] ?? '')), 0, 500) ?: null,
            'rut_organismo' => mb_substr(trim((string) ($item['rut_organismo'] ?? '')), 0, 20) ?: null,
            'region' => $region,
            'nombre_region' => mb_substr(trim((string) ($item['nombre_region'] ?? '')), 0, 100) ?: null,
            'comuna' => mb_substr(trim((string) ($item['comuna'] ?? '')), 0, 120) ?: null,
            'direccion' => mb_substr(trim((string) ($item['direccion'] ?? $item['direccion_entrega'] ?? '')), 0, 255) ?: null,
            'monto_presupuesto_clp' => isset($item['monto_presupuesto_clp'])
                ? (int) $item['monto_presupuesto_clp']
                : null,
            'moneda' => mb_substr(trim((string) ($item['moneda'] ?? 'CLP')), 0, 10) ?: 'CLP',
            'fecha_publicacion' => $this->parseFechaNullable($item['fecha_publicacion'] ?? null),
            'fecha_cierre' => $this->parseFechaNullable($item['fecha_cierre'] ?? null),
            'estado_codigo' => mb_substr(trim((string) ($item['estado_codigo'] ?? '')), 0, 40) ?: null,
            'estado_glosa' => mb_substr(trim((string) ($item['estado_glosa'] ?? '')), 0, 120) ?: null,
            'palabras_coinciden' => $palabras,
            'cantidad_productos' => isset($item['cantidad_productos'])
                ? (int) $item['cantidad_productos']
                : null,
            'fecha_busqueda' => $dia,
            'indice_region_config' => (int) ($item['indice_region_config']
                ?? CompraAgilRegionScope::indiceEnConfig($region)),
            'found_by' => $userId,
        ];

        if (array_key_exists('coincidencia_origen', $item)) {
            $origen = (string) $item['coincidencia_origen'] === 'detalle' ? 'detalle' : 'titulo';
            $detalle = mb_substr(trim((string) ($item['coincidencia_detalle'] ?? '')), 0, 500);
            $attrs['coincidencia_origen'] = $origen;
            $attrs['coincidencia_detalle'] = $origen === 'detalle' && $detalle !== '' ? $detalle : null;
        }

        return $attrs;
    }

    private function parseFechaNullable(mixed $valor): ?Carbon
    {
        $valor = trim((string) $valor);
        if ($valor === '') {
            return null;
        }

        try {
            return Carbon::parse($valor);
        } catch (\Throwable) {
            return null;
        }
    }

    private function estaVigente(mixed $fechaCierre): bool
    {
        $fecha = $this->parseFechaNullable($fechaCierre);

        return $fecha === null || $fecha->isAfter(now());
    }

    private function estaTomada(string $codigo): bool
    {
        $codigo = strtoupper(trim($codigo));
        if ($codigo === '') {
            return false;
        }

        return OportunidadTomada::query()->where('codigo', $codigo)->exists()
            || Nota::query()
                ->whereRaw('upper(trim(encargado)) = ?', [$codigo])
                ->exists();
    }

    private function agregarPalabraAGuardada(string $codigo, string $frase, mixed $fechaBusqueda = null): void
    {
        $frase = trim($frase);
        if ($codigo === '' || $frase === '') {
            return;
        }

        $dia = $this->normalizarFechaBusqueda($fechaBusqueda);

        $row = OportunidadEncontrada::query()
            ->where('codigo', $codigo)
            ->whereDate('fecha_busqueda', $dia)
            ->first();

        if ($row === null) {
            return;
        }

        if (! $this->fraseApareceEnTexto($frase, $row->toResumen())) {
            return;
        }

        $prev = is_array($row->palabras_coinciden) ? $row->palabras_coinciden : [];
        if (in_array($frase, $prev, true)) {
            return;
        }

        $prev[] = $frase;
        $row->palabras_coinciden = array_values($prev);
        $row->save();

        $this->encontradaRelay->replicarItems([
            $row->toResumen() + ['fecha_busqueda' => $dia],
        ]);
    }

    private function completarCantidadProductosGuardada(string $codigo, mixed $fechaBusqueda = null): ?int
    {
        $dia = $this->normalizarFechaBusqueda($fechaBusqueda);

        $row = OportunidadEncontrada::query()
            ->where('codigo', $codigo)
            ->whereDate('fecha_busqueda', $dia)
            ->first();

        if ($row === null) {
            return null;
        }

        if ($row->cantidad_productos !== null) {
            return (int) $row->cantidad_productos;
        }

        $cantidad = $this->obtenerCantidadProductosReal($codigo);
        if ($cantidad !== null) {
            $row->cantidad_productos = $cantidad;
            $row->save();
        }

        return $cantidad;
    }

    private function obtenerCantidadProductosReal(string $codigo): ?int
    {
        try {
            // detalle() usa cache: como máximo una consulta real por código durante su TTL.
            $detalle = $this->api->detalle($codigo);

            return $this->mapper->cantidadProductosDetalle($detalle);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * La frase debe aparecer como palabra(s) completa(s) en nombre/organismo
     * (no como subcadena dentro de otra palabra). Acepta plurales simples en español.
     *
     * @param  array<string, mixed>  $resumen
     * @param  array<string, mixed>|null  $crudo  ítem crudo API (opcional)
     */
    /**
     * Frases que aparecen en el nombre o la descripción de un producto de la ficha pública.
     * No abre PDF, Word ni Excel. Null si no hay calce o la ficha no responde.
     *
     * @param  list<string>  $palabras
     * @param  array<string, list<string>>|null  $exclusiones
     * @return array{frases: list<string>, detalle: string, cantidad: int}|null
     */
    public function coincidirFrasesEnFichaPublica(string $codigo, array $palabras, ?array $exclusiones = null): ?array
    {
        $codigo = strtoupper(trim($codigo));
        if ($codigo === '' || $palabras === [] || ! $this->puedeAbrirFichaProducto()) {
            return null;
        }

        $cacheKey = 'oportunidad_ficha_publica:'.$codigo;
        $payload = Cache::get($cacheKey);
        if (! is_array($payload)) {
            try {
                $payload = $this->api->detalleDesdeBuscadorPublico(
                    $codigo,
                    (int) config('cotiz.mercadopublico.oportunidad_ficha_timeout_segundos', 8),
                );
            } catch (\Throwable $e) {
                Log::info('Oportunidad: ficha pública sin productos para el match', [
                    'codigo' => $codigo,
                    'error' => mb_substr($e->getMessage(), 0, 160),
                ]);

                return null;
            }
            Cache::put($cacheKey, $payload, now()->addHours(6));
        }

        $lineas = $this->mapper->fromDetalle($payload)['lineas'] ?? [];
        if (! is_array($lineas) || $lineas === []) {
            return null;
        }

        $frases = [];
        $textos = [];
        foreach ($lineas as $linea) {
            if (! is_array($linea)) {
                continue;
            }
            $texto = trim((string) ($linea['descripcion'] ?? ''));
            $categoria = trim((string) ($linea['categoria'] ?? ''));
            $busqueda = trim($texto.' '.$categoria);
            if ($busqueda === '') {
                continue;
            }
            $coinciden = $this->frasesQueCoinciden($palabras, [
                'nombre' => $busqueda,
                'organismo' => '',
                'comuna' => '',
                'nombre_region' => '',
            ], null, $exclusiones);
            if ($coinciden === []) {
                continue;
            }
            foreach ($coinciden as $frase) {
                $frases[$frase] = $frase;
            }
            $visible = $texto !== '' ? $texto : $categoria;
            if ($visible !== '' && ! in_array($visible, $textos, true)) {
                $textos[] = $visible;
            }
        }

        if ($frases === []) {
            return null;
        }

        return [
            'frases' => array_values($frases),
            'detalle' => mb_substr(implode(' · ', $textos), 0, 500),
            'cantidad' => count($lineas),
        ];
    }

    private function puedeAbrirFichaProducto(): bool
    {
        if (! (bool) config('cotiz.mercadopublico.oportunidad_buscar_en_ficha', true)) {
            return false;
        }

        if ($this->fichaPresupuestoHasta === null) {
            $seg = (int) config('cotiz.mercadopublico.oportunidad_ficha_presupuesto_segundos', 100);
            $this->fichaPresupuestoHasta = microtime(true) + $seg;
        }

        return microtime(true) < $this->fichaPresupuestoHasta;
    }

    public function fraseApareceEnTexto(string $frase, array $resumen, ?array $crudo = null): bool
    {
        $frase = trim($frase);
        if ($frase === '') {
            return false;
        }

        $haystackWords = $this->palabrasTextoOportunidad($resumen, $crudo);
        if ($haystackWords === []) {
            return false;
        }

        $needle = $this->normalizarTextoBusqueda($frase);
        if ($needle === '') {
            return false;
        }

        $needleTokens = array_values(array_filter(preg_split('/\s+/u', $needle) ?: []));
        if ($haystackWords === [] || $needleTokens === []) {
            return false;
        }

        // Frase completa en orden (ej. "servicio de aseo").
        if ($this->secuenciaPalabrasCoincide($needleTokens, $haystackWords)) {
            return true;
        }

        // Frase multi-palabra: todas las palabras ≥3 chars como palabra completa (con plural).
        $tokens = array_values(array_filter(
            $needleTokens,
            static fn (string $t) => mb_strlen($t, 'UTF-8') >= 3,
        ));

        if ($tokens === []) {
            return false;
        }

        foreach ($tokens as $token) {
            if (! $this->tokenApareceComoPalabra($token, $haystackWords)) {
                return false;
            }
        }

        return true;
    }

    /**
     * True si algún término aparece como palabra(s) completa(s), en orden, en el mismo
     * texto que se usa para el match de frases. Acepta plurales simples en español.
     *
     * @param  list<string>  $terminos
     * @param  array<string, mixed>  $resumen
     * @param  array<string, mixed>|null  $crudo
     */
    public function textoContieneExclusion(array $terminos, array $resumen, ?array $crudo = null): bool
    {
        if ($terminos === []) {
            return false;
        }

        $haystackWords = $this->palabrasTextoOportunidad($resumen, $crudo);
        if ($haystackWords === []) {
            return false;
        }

        foreach ($terminos as $termino) {
            $norm = $this->normalizarTextoBusqueda((string) $termino);
            $tokens = array_values(array_filter(preg_split('/\s+/u', $norm) ?: []));
            if ($tokens !== [] && $this->secuenciaPalabrasCoincide($tokens, $haystackWords)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $resumen
     * @param  array<string, mixed>|null  $crudo
     * @return list<string>
     */
    private function palabrasTextoOportunidad(array $resumen, ?array $crudo = null): array
    {
        $partes = [
            (string) ($resumen['nombre'] ?? ''),
            (string) ($resumen['organismo'] ?? ''),
            (string) ($resumen['comuna'] ?? ''),
            (string) ($resumen['nombre_region'] ?? ''),
        ];

        if (is_array($crudo)) {
            $partes[] = (string) ($crudo['nombre'] ?? '');
            $institucion = is_array($crudo['institucion'] ?? null) ? $crudo['institucion'] : [];
            $partes[] = (string) ($institucion['organismo_comprador'] ?? '');
            $partes[] = (string) ($institucion['comuna'] ?? $institucion['nombre_comuna'] ?? '');
        }

        $haystack = $this->normalizarTextoBusqueda(implode(' ', $partes));
        if ($haystack === '') {
            return [];
        }

        return array_values(array_filter(preg_split('/\s+/u', $haystack) ?: []));
    }

    /**
     * @param  list<string>  $needleTokens
     * @param  list<string>  $haystackWords
     */
    private function secuenciaPalabrasCoincide(array $needleTokens, array $haystackWords): bool
    {
        $n = count($needleTokens);
        $m = count($haystackWords);
        if ($n === 0 || $n > $m) {
            return false;
        }

        for ($i = 0; $i <= $m - $n; $i++) {
            $ok = true;
            for ($j = 0; $j < $n; $j++) {
                if (! $this->tokensEquivalentes($needleTokens[$j], $haystackWords[$i + $j])) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $haystackWords
     */
    private function tokenApareceComoPalabra(string $token, array $haystackWords): bool
    {
        foreach ($haystackWords as $word) {
            if ($this->tokensEquivalentes($token, $word)) {
                return true;
            }
        }

        return false;
    }

    private function tokensEquivalentes(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        $va = $this->variantesPluralSingular($a);
        $vb = $this->variantesPluralSingular($b);

        return array_intersect($va, $vb) !== [];
    }

    /**
     * Variantes singular/plural simples en español (tras normalizar acentos).
     *
     * @return list<string>
     */
    private function variantesPluralSingular(string $palabra): array
    {
        $palabra = trim($palabra);
        if ($palabra === '') {
            return [];
        }

        $out = [$palabra];
        $len = mb_strlen($palabra, 'UTF-8');
        if ($len < 2) {
            return $out;
        }

        $ultima = mb_substr($palabra, -1, 1, 'UTF-8');

        if (in_array($ultima, ['a', 'e', 'i', 'o', 'u'], true)) {
            $out[] = $palabra.'s';
        } elseif ($ultima === 'z') {
            $out[] = mb_substr($palabra, 0, -1, 'UTF-8').'ces';
        } elseif ($ultima !== 's') {
            $out[] = $palabra.'es';
        }

        if (str_ends_with($palabra, 'ces') && $len > 3) {
            $out[] = mb_substr($palabra, 0, -3, 'UTF-8').'z';
        } elseif (str_ends_with($palabra, 'es') && $len > 3) {
            $out[] = mb_substr($palabra, 0, -2, 'UTF-8');
        } elseif ($ultima === 's' && $len > 2) {
            $out[] = mb_substr($palabra, 0, -1, 'UTF-8');
        }

        return array_values(array_unique($out));
    }

    private function normalizarTextoBusqueda(string $texto): string
    {
        $texto = mb_strtolower(trim($texto), 'UTF-8');
        $texto = strtr($texto, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n',
        ]);
        $texto = preg_replace('/[^a-z0-9\s]+/u', ' ', $texto) ?? $texto;
        $texto = preg_replace('/\s+/u', ' ', $texto) ?? $texto;

        return trim($texto);
    }

    /**
     * Plan de consulta: un paso por región (orden MERCADOPUBLICO_REGIONES).
     * Las frases se cruzan en local al leer cada cotización (no van en la query a MP).
     *
     * @return array{
     *   palabras: list<string>,
     *   pasos: list<array{frase: string, region: int, region_nombre: string}>,
     *   total_pasos: int,
     *   fecha: string,
     *   api_configurada: bool,
     *   error: ?string
     * }
     */
    public function planBusqueda(): array
    {
        $palabras = $this->palabrasClave();
        $regiones = CompraAgilRegionScope::regionesIncluidas();
        $fecha = now()->timezone(config('app.timezone'))->toDateString();

        if ($palabras === []) {
            return [
                'palabras' => [],
                'pasos' => [],
                'total_pasos' => 0,
                'fecha' => $fecha,
                'api_configurada' => $this->api->isConfigured(),
                'error' => 'No hay palabras clave configuradas.',
            ];
        }

        if (! $this->api->isConfigured()) {
            return [
                'palabras' => $palabras,
                'pasos' => [],
                'total_pasos' => 0,
                'fecha' => $fecha,
                'api_configurada' => false,
                'error' => 'API Mercado Público no configurada. Defina MERCADOPUBLICO_TICKET en el servidor.',
            ];
        }

        $pasos = [];
        foreach ($regiones as $region) {
            $region = (int) $region;
            if (! $this->regionTienePalabrasClave($region)) {
                continue;
            }

            $pasos[] = [
                'frase' => '(todas)',
                'region' => $region,
                'region_nombre' => CompraAgilRegionScope::nombreRegion($region),
            ];
        }

        if ($pasos === []) {
            return [
                'palabras' => $palabras,
                'pasos' => [],
                'total_pasos' => 0,
                'fecha' => $fecha,
                'api_configurada' => true,
                'error' => 'Ninguna palabra clave aplica a las regiones configuradas.',
            ];
        }

        return [
            'palabras' => $palabras,
            'pasos' => $pasos,
            'total_pasos' => count($pasos),
            'fecha' => $fecha,
            'api_configurada' => true,
            'error' => null,
        ];
    }

    /**
     * Parámetros de listado por región (sin q): el match de frases se hace en local.
     * Limita la ventana con cambio_desde/cambio_hasta al día buscado (API Compra Ágil v2).
     *
     * @return array<string, mixed>
     */
    public function parametrosConsultaRegion(
        int $region,
        int $numeroPagina = 1,
        mixed $fechaBusqueda = null,
        mixed $cambioDesde = null,
    ): array {
        $params = [
            'estado' => 'publicada',
            'numero_pagina' => max(1, $numeroPagina),
            'ordenar_por' => 'FechaPublicacion',
            'region' => max(1, $region),
            'tamano_pagina' => self::REGION_TAMANO_PAGINA,
        ];

        $ventana = $this->ventanaCambioParaDia($fechaBusqueda, $cambioDesde);
        if ($ventana !== null) {
            $params['cambio_desde'] = $ventana['desde'];
            $params['cambio_hasta'] = $ventana['hasta'];
        }

        return $params;
    }

    /**
     * Ventana ISO8601 del día de búsqueda (timezone app) para filtro API cambio_*.
     * Si $cambioDesde viene informado (p. ej. última pub. + 1 min, aunque sea de otro día),
     * acota el inicio de la ventana hasta cambio_hasta = fin del día buscado.
     *
     * @return array{desde: string, hasta: string}|null
     */
    public function ventanaCambioParaDia(mixed $fechaBusqueda = null, mixed $cambioDesde = null): ?array
    {
        $dia = $this->normalizarFechaBusqueda($fechaBusqueda);
        try {
            $inicio = Carbon::parse($dia, config('app.timezone'))->startOfDay();
            $fin = Carbon::parse($dia, config('app.timezone'))->endOfDay();
        } catch (\Throwable) {
            return null;
        }

        if ($cambioDesde !== null && trim((string) $cambioDesde) !== '') {
            try {
                $desde = Carbon::parse($cambioDesde)->timezone((string) config('app.timezone'));
                // Permitir inicio en días anteriores (última Pub. previa al día buscado).
                if ($desde->lessThanOrEqualTo($fin)) {
                    $inicio = $desde->copy();
                }
            } catch (\Throwable) {
                // Mantener ventana completa del día.
            }
        }

        if ($inicio->greaterThan($fin)) {
            $inicio = $fin->copy();
        }

        return [
            'desde' => $inicio->toIso8601String(),
            'hasta' => $fin->toIso8601String(),
        ];
    }

    /**
     * Última fecha_publicacion conocida para el día (corrida incremental).
     */
    public function ultimaFechaPublicacionEn(mixed $fechaBusqueda = null): ?Carbon
    {
        $dia = $this->normalizarFechaBusqueda($fechaBusqueda);
        $valor = OportunidadEncontrada::query()
            ->whereDate('fecha_busqueda', $dia)
            ->whereNotNull('fecha_publicacion')
            ->max('fecha_publicacion');

        if ($valor === null || $valor === '') {
            return null;
        }

        try {
            return Carbon::parse($valor)->timezone((string) config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Última fecha_publicacion guardada (cualquier día). Fallback del cambio_desde
     * incremental si aún no hay último cambio visto en un barrido de región.
     */
    public function ultimaFechaPublicacionConocida(): ?Carbon
    {
        $valor = OportunidadEncontrada::query()
            ->whereNotNull('fecha_publicacion')
            ->max('fecha_publicacion');

        if ($valor === null || $valor === '') {
            return null;
        }

        try {
            return Carbon::parse($valor)->timezone((string) config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Último cambio de un ítem crudo de MP (listado o detalle).
     * Si no viene fecha_ultimo_cambio, usa fecha_publicacion.
     */
    public function fechaUltimoCambioDeItem(array $item): ?Carbon
    {
        $fechas = is_array($item['fechas'] ?? null) ? $item['fechas'] : [];
        $raw = trim((string) (
            $fechas['fecha_ultimo_cambio']
            ?? $item['fechaUltimoCambio']
            ?? $item['fecha_ultimo_cambio']
            ?? ''
        ));
        if ($raw === '') {
            $raw = trim((string) (
                $fechas['fecha_publicacion']
                ?? $item['fechaPublicacion']
                ?? $item['fecha_publicacion']
                ?? ''
            ));
        }
        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw)->timezone((string) config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  list<mixed>  $items
     */
    public function maxFechaUltimoCambioDeItems(array $items): ?Carbon
    {
        $referencia = $this->referenciaUltimoCambioDeItems($items);
        if ($referencia === null) {
            return null;
        }

        try {
            return Carbon::parse($referencia['fecha'])->timezone((string) config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Ítem del lote con la fecha de último cambio/publicación más reciente (cursor incremental).
     *
     * @param  list<mixed>  $items
     * @return array{codigo: string, fecha: string}|null
     */
    public function referenciaUltimoCambioDeItems(array $items): ?array
    {
        $mejorFecha = null;
        $mejorCodigo = null;

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $fecha = $this->fechaUltimoCambioDeItem($item);
            if ($fecha === null) {
                continue;
            }
            if ($mejorFecha === null || $fecha->greaterThan($mejorFecha)) {
                $mejorFecha = $fecha;
                $mejorCodigo = strtoupper(trim((string) ($item['codigo'] ?? '')));
            }
        }

        if ($mejorFecha === null) {
            return null;
        }

        return [
            'codigo' => $mejorCodigo !== '' ? $mejorCodigo : '—',
            'fecha' => $mejorFecha->toIso8601String(),
        ];
    }

    /**
     * Compatibilidad con endpoint /paso y debug: consulta con q=frase.
     *
     * @return array<string, mixed>
     */
    public function parametrosConsultaPaso(
        string $frase,
        int $region,
        mixed $fechaBusqueda = null,
        mixed $cambioDesde = null,
    ): array {
        $frase = trim($frase);
        $params = $this->parametrosConsultaRegion($region, 1, $fechaBusqueda, $cambioDesde);
        if ($frase !== '' && $frase !== '(todas)') {
            $params['q'] = $frase;
        }

        return $params;
    }

    /**
     * Ejecuta un paso de región: lista publicadas (paginado), filtra por día
     * y hace match local contra todas las palabras clave.
     *
     * @param  list<string>  $codigosExcluidos
     * @return array{
     *   items: list<array<string, mixed>>,
     *   consulta: array<string, mixed>,
     *   guardadas: int
     * }
     */
    /**
     * @param  list<string>  $codigosExcluidos
     * @param  (callable(int, int, int, array<string, mixed>): void)|null  $onProgreso
     * @return array{
     *   items: list<array<string, mixed>>,
     *   consulta: array<string, mixed>,
     *   guardadas: int
     * }
     */
    public function ejecutarPaso(
        string $frase,
        int $region,
        array $codigosExcluidos = [],
        ?int $userId = null,
        mixed $fechaBusqueda = null,
        ?callable $onProgreso = null,
        mixed $cambioDesde = null,
    ): array {
        $frase = trim($frase);
        // Plan nuevo: un paso = región completa. Frase vacía/"(todas)" → match local de todas.
        if ($frase === '' || $frase === '(todas)') {
            return $this->ejecutarPasoRegion(
                $region,
                $codigosExcluidos,
                $userId,
                $fechaBusqueda,
                $onProgreso,
                $cambioDesde,
            );
        }

        return $this->ejecutarPasoConFrase(
            $frase,
            $region,
            $codigosExcluidos,
            $userId,
            $fechaBusqueda,
            $onProgreso,
            $cambioDesde,
        );
    }

    /**
     * @param  list<string>  $codigosExcluidos
     * @param  (callable(int, int, int, array<string, mixed>): void)|null  $onProgreso
     * @return array{
     *   items: list<array<string, mixed>>,
     *   consulta: array<string, mixed>,
     *   guardadas: int
     * }
     */
    public function ejecutarPasoRegion(
        int $region,
        array $codigosExcluidos = [],
        ?int $userId = null,
        mixed $fechaBusqueda = null,
        ?callable $onProgreso = null,
        mixed $cambioDesde = null,
    ): array {
        $maxPaginas = self::maxPaginasRegion();
        $items = [];
        $crudosTotal = 0;
        $guardadas = 0;
        $consulta = $this->metaConsultaPaso('(todas)', $region, 0, 0, $fechaBusqueda, null, $cambioDesde, 1);

        for ($pagina = 1; $pagina <= $maxPaginas; $pagina++) {
            $resultado = $this->ejecutarPasoRegionPagina(
                $region,
                $pagina,
                $crudosTotal,
                $codigosExcluidos,
                $userId,
                $fechaBusqueda,
                $onProgreso,
                $cambioDesde,
            );
            $loteItems = is_array($resultado['items'] ?? null) ? $resultado['items'] : [];
            $items = array_merge($items, $loteItems);
            $guardadas += (int) ($resultado['guardadas'] ?? 0);
            $crudosTotal = (int) ($resultado['items_leidos'] ?? $crudosTotal);
            if (is_array($resultado['consulta'] ?? null)) {
                $consulta = $resultado['consulta'];
            }
            if (! ($resultado['continuar'] ?? false)) {
                break;
            }
        }

        return [
            'items' => $items,
            'consulta' => $consulta,
            'guardadas' => $guardadas,
        ];
    }

    /**
     * Una página MP de una región (unidad de trabajo del queue worker).
     *
     * @param  list<string>  $codigosExcluidos
     * @param  (callable(int, int, int, array<string, mixed>): void)|null  $onProgreso
     * @return array{
     *   items: list<array<string, mixed>>,
     *   consulta: array<string, mixed>,
     *   guardadas: int,
     *   pagina: int,
     *   items_pagina: int,
     *   items_leidos: int,
     *   continuar: bool
     * }
     */
    public function ejecutarPasoRegionPagina(
        int $region,
        int $pagina,
        int $itemsLeidosPrevios = 0,
        array $codigosExcluidos = [],
        ?int $userId = null,
        mixed $fechaBusqueda = null,
        ?callable $onProgreso = null,
        mixed $cambioDesde = null,
    ): array {
        $dia = $this->normalizarFechaBusqueda($fechaBusqueda);
        $pagina = max(1, $pagina);
        $palabras = $this->palabrasClaveParaRegion($region);
        $exclusiones = $this->exclusionesPorFrase();
        $maxPaginas = self::maxPaginasRegion();
        $vacio = [
            'items' => [],
            'consulta' => $this->metaConsultaPaso('(todas)', $region, $itemsLeidosPrevios, 0, $dia, null, $cambioDesde, $pagina),
            'guardadas' => 0,
            'pagina' => $pagina,
            'items_pagina' => 0,
            'items_leidos' => $itemsLeidosPrevios,
            'continuar' => false,
            'ultimo_cambio_visto' => null,
            'ultimo_cambio_visto_codigo' => null,
        ];

        if ($region < 1 || $palabras === [] || $pagina > $maxPaginas) {
            return $vacio;
        }

        if (! $this->api->isConfigured()) {
            throw new RuntimeException(
                'API Mercado Público no configurada. Defina MERCADOPUBLICO_TICKET en el servidor.'
            );
        }

        $yaVistos = [];
        foreach (array_merge($codigosExcluidos, $this->codigosGuardadosEn($dia)) as $codigo) {
            $norm = strtoupper(trim((string) $codigo));
            if ($norm !== '') {
                $yaVistos[$norm] = true;
            }
        }
        // Una sola carga: evita 2 queries Nota/tomadas por ítem (colgaba el match en 1/50).
        $tomadasSet = array_fill_keys($this->codigosTomadosNormalizados(), true);

        $ventanaKey = $this->ventanaCambioParaDia($dia, $cambioDesde);
        $cacheSufijo = is_array($ventanaKey)
            ? ':'.md5(($ventanaKey['desde'] ?? '').'|'.($ventanaKey['hasta'] ?? ''))
            : '';

        $params = $this->parametrosConsultaRegion($region, $pagina, $dia, $cambioDesde);
        if ($onProgreso) {
            $onProgreso(
                $pagina,
                0,
                $itemsLeidosPrevios,
                $this->metaConsultaPaso('(todas)', $region, $itemsLeidosPrevios, 0, $dia, null, $cambioDesde, $pagina),
            );
        }

        $cacheKey = 'oportunidad_para_cotizar:'.$dia.':region:'.$region.':p'.$pagina.$cacheSufijo;
        $lote = Cache::remember($cacheKey, self::CACHE_SEGUNDOS, function () use ($params) {
            $resultado = $this->api->listar($params);

            return is_array($resultado['items'] ?? null) ? $resultado['items'] : [];
        });

        $itemsLeidos = $itemsLeidosPrevios + count($lote);
        if ($onProgreso) {
            $consultaRecibida = $this->metaConsultaPaso(
                '(todas)',
                $region,
                $itemsLeidos,
                0,
                $dia,
                $this->muestraRespuestaCruda($lote),
                $cambioDesde,
                $pagina,
                count($lote),
            );
            // Página MP recibida; el match arranca a continuación.
            $consultaRecibida['fase'] = 'mp_recibida';
            $onProgreso(
                $pagina,
                count($lote),
                $itemsLeidos,
                $consultaRecibida,
            );
        }

        if ($lote === []) {
            return [
                'items' => [],
                'consulta' => $this->metaConsultaPaso(
                    '(todas)',
                    $region,
                    $itemsLeidosPrevios,
                    0,
                    $dia,
                    [],
                    $cambioDesde,
                    $pagina,
                    0,
                ),
                'guardadas' => 0,
                'pagina' => $pagina,
                'items_pagina' => 0,
                'items_leidos' => $itemsLeidosPrevios,
                'continuar' => false,
                'ultimo_cambio_visto' => null,
                'ultimo_cambio_visto_codigo' => null,
            ];
        }

        $items = [];
        $itemsPendientesGuardar = [];
        $porFrase = [];
        $codigosMatchPagina = [];
        $todasAnterioresAlDia = true;
        $algunaFechaParseable = false;
        $inicioMatch = microtime(true);
        $totalLote = count($lote);
        $ultimoTickMatch = 0;

        foreach ($lote as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }

            // Evaluar fecha de publicación sobre el ítem crudo (antes de excluir) para el corte de páginas.
            $fechaPubCruda = '';
            $fechasCrudas = is_array($item['fechas'] ?? null) ? $item['fechas'] : [];
            if (isset($fechasCrudas['fecha_publicacion'])) {
                $fechaPubCruda = trim((string) $fechasCrudas['fecha_publicacion']);
            } elseif (isset($item['fechaPublicacion'])) {
                $fechaPubCruda = trim((string) $item['fechaPublicacion']);
            } elseif (isset($item['fecha_publicacion'])) {
                $fechaPubCruda = trim((string) $item['fecha_publicacion']);
            }
            if ($fechaPubCruda !== '') {
                try {
                    $fechaPubDia = Carbon::parse($fechaPubCruda)
                        ->timezone(config('app.timezone'))
                        ->toDateString();
                    $algunaFechaParseable = true;
                    if ($fechaPubDia >= $dia) {
                        $todasAnterioresAlDia = false;
                    }
                } catch (\Throwable) {
                    // Sin fecha usable para el corte.
                }
            }

            if (CompraAgilRegionScope::debeExcluirItem($item)) {
                // sigue el tick de match más abajo
            } elseif (($codigo = strtoupper(trim((string) ($item['codigo'] ?? '')))) === '') {
                // sin código
            } else {
                // Sin score/Nota por ítem: enriquecerResumen hacía ~30s/ítem y nunca llegaba a pág 2.
                $resumen = $this->oportunidad->enriquecerResumenBasico(
                    $this->mapper->resumenListadoItem($item),
                );

                if ($this->esPublicadaEnVentanaBusqueda(
                    $resumen['fecha_publicacion'] ?? null,
                    $dia,
                    $cambioDesde,
                )) {
                    $coinciden = $this->frasesQueCoinciden($palabras, $resumen, $item, $exclusiones);
                    $origenCoincidencia = 'titulo';
                    $detalleCoincidencia = null;
                    $cantidadFicha = null;
                    if ($coinciden === []
                        && $this->estaVigente($resumen['fecha_cierre'] ?? null)
                        && ! isset($tomadasSet[$codigo])
                    ) {
                        $porFicha = $this->coincidirFrasesEnFichaPublica($codigo, $palabras, $exclusiones);
                        if ($porFicha !== null) {
                            $coinciden = $porFicha['frases'];
                            $origenCoincidencia = 'detalle';
                            $detalleCoincidencia = $porFicha['detalle'];
                            $cantidadFicha = $porFicha['cantidad'];
                        }
                    }
                    if ($coinciden !== []
                        && $this->estaVigente($resumen['fecha_cierre'] ?? null)
                        && ! isset($tomadasSet[$codigo])
                    ) {
                        $codigosMatchPagina[$codigo] = true;
                        foreach ($coinciden as $fraseOk) {
                            $clave = trim((string) $fraseOk);
                            if ($clave === '') {
                                continue;
                            }
                            $porFrase[$clave] = ($porFrase[$clave] ?? 0) + 1;
                        }

                        if (isset($yaVistos[$codigo])) {
                            foreach ($coinciden as $fraseOk) {
                                $this->agregarPalabraAGuardada($codigo, $fraseOk, $dia);
                            }
                        } else {
                            $regionItem = isset($resumen['region']) ? (int) $resumen['region'] : null;
                            $resumen['palabras_coinciden'] = $coinciden;
                            $resumen['coincidencia_origen'] = $origenCoincidencia;
                            $resumen['coincidencia_detalle'] = $detalleCoincidencia;
                            $resumen['cantidad_productos'] = $cantidadFicha;
                            $resumen['indice_region_config'] = CompraAgilRegionScope::indiceEnConfig($regionItem);
                            $resumen['distancia_santiago'] = CompraAgilRegionScope::distanciaASantiago($regionItem);
                            $resumen['guardada'] = true;
                            $items[] = $resumen;
                            $itemsPendientesGuardar[] = $resumen;
                            $yaVistos[$codigo] = true;
                        }
                    }
                }
            }

            $revisados = $idx + 1;
            if ($onProgreso && ($revisados === 1 || $revisados === $totalLote || $revisados - $ultimoTickMatch >= 5)) {
                $ultimoTickMatch = $revisados;
                if ($itemsPendientesGuardar !== []) {
                    $this->guardarEncontradas($itemsPendientesGuardar, $userId, $dia);
                    $itemsPendientesGuardar = [];
                }
                ksort($porFrase);
                $consultaMatch = $this->metaConsultaPaso(
                    '(todas)',
                    $region,
                    $itemsLeidos,
                    count($items),
                    $dia,
                    $this->muestraRespuestaCruda($lote),
                    $cambioDesde,
                    $pagina,
                    $totalLote,
                );
                $consultaMatch['fase'] = 'match';
                if (is_array($consultaMatch['respuesta'] ?? null)) {
                    $consultaMatch['respuesta']['match_revisados'] = $revisados;
                    $consultaMatch['respuesta']['match_total'] = $totalLote;
                    $consultaMatch['respuesta']['match_segundos'] = max(
                        0,
                        (int) round(microtime(true) - $inicioMatch),
                    );
                    // Nuevas de esta página + todas las que coincidieron (incluye ya guardadas).
                    $consultaMatch['respuesta']['encontradas_pagina'] = count($items);
                    $consultaMatch['respuesta']['encontradas_match_pagina'] = count($codigosMatchPagina);
                    $consultaMatch['respuesta']['encontradas_codigos'] = array_keys($codigosMatchPagina);
                    $consultaMatch['respuesta']['encontradas_por_frase'] = $porFrase;
                    $consultaMatch['respuesta']['encontradas_muestra'] = array_map(
                        static function (array $row): array {
                            return [
                                'codigo' => (string) ($row['codigo'] ?? ''),
                                'nombre' => mb_substr((string) ($row['nombre'] ?? ''), 0, 80),
                                'palabras_coinciden' => is_array($row['palabras_coinciden'] ?? null)
                                    ? array_values($row['palabras_coinciden'])
                                    : [],
                            ];
                        },
                        array_slice($items, 0, 15),
                    );
                }
                $onProgreso($pagina, $totalLote, $itemsLeidos, $consultaMatch);
            }
        }

        if ($itemsPendientesGuardar !== []) {
            $this->guardarEncontradas($itemsPendientesGuardar, $userId, $dia);
            $itemsPendientesGuardar = [];
        }

        $guardadas = count($items);
        // Re-guardar al cierre asegura sync/atributos finales (upsert idempotente).
        if ($items !== []) {
            $guardadas = $this->guardarEncontradas($items, $userId, $dia);
        }
        $referenciaUltimoCambio = $this->referenciaUltimoCambioDeItems($lote);
        $ultimoCambioVisto = $referenciaUltimoCambio !== null
            ? Carbon::parse($referenciaUltimoCambio['fecha'])->timezone((string) config('app.timezone'))
            : null;
        $paginaLlena = count($lote) >= self::REGION_TAMANO_PAGINA;
        $ventanaCambio = $this->ventanaCambioParaDia($dia, $cambioDesde);
        // Con ventana cambio_*: el API filtra por cambio, no por publicación. No cortar
        // porque la página traiga ítems publicados antes del día (antes se quedaba en 1/N).
        // Sin ventana: si toda la página es anterior al día (orden FechaPublicacion), parar.
        // Página llena ⇒ hay (o puede haber) más; no cortar en 20/20.
        $continuar = $paginaLlena
            && $pagina < self::maxPaginasRegion()
            && ($ventanaCambio !== null || ! $algunaFechaParseable || ! $todasAnterioresAlDia);

        ksort($porFrase);
        $consultaFinal = $this->metaConsultaPaso(
            '(todas)',
            $region,
            $itemsLeidos,
            count($items),
            $dia,
            $this->muestraRespuestaCruda($lote),
            $cambioDesde,
            $pagina,
            count($lote),
        );
        if (is_array($consultaFinal['respuesta'] ?? null)) {
            $consultaFinal['respuesta']['encontradas_pagina'] = count($items);
            $consultaFinal['respuesta']['encontradas_match_pagina'] = count($codigosMatchPagina);
            $consultaFinal['respuesta']['encontradas_codigos'] = array_keys($codigosMatchPagina);
            $consultaFinal['respuesta']['encontradas_por_frase'] = $porFrase;
            $consultaFinal['respuesta']['encontradas_muestra'] = array_map(
                static function (array $row): array {
                    return [
                        'codigo' => (string) ($row['codigo'] ?? ''),
                        'nombre' => mb_substr((string) ($row['nombre'] ?? ''), 0, 80),
                        'palabras_coinciden' => is_array($row['palabras_coinciden'] ?? null)
                            ? array_values($row['palabras_coinciden'])
                            : [],
                    ];
                },
                array_slice($items, 0, 15),
            );
            $consultaFinal['respuesta_json'] = json_encode(
                $consultaFinal['respuesta'],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ) ?: '{}';
        }

        return [
            'items' => $items,
            'consulta' => $consultaFinal,
            'encontradas_por_frase' => $porFrase,
            'encontradas_codigos' => array_keys($codigosMatchPagina),
            'guardadas' => $guardadas,
            'pagina' => $pagina,
            'items_pagina' => count($lote),
            'items_leidos' => $itemsLeidos,
            'continuar' => $continuar,
            'ultimo_cambio_visto' => $ultimoCambioVisto?->toIso8601String(),
            'ultimo_cambio_visto_codigo' => $referenciaUltimoCambio['codigo'] ?? null,
        ];
    }

    /**
     * @param  list<string>  $codigosExcluidos
     * @param  (callable(int, int, int, array<string, mixed>): void)|null  $onProgreso
     * @return array{
     *   items: list<array<string, mixed>>,
     *   consulta: array<string, mixed>,
     *   guardadas: int
     * }
     */
    private function ejecutarPasoConFrase(
        string $frase,
        int $region,
        array $codigosExcluidos = [],
        ?int $userId = null,
        mixed $fechaBusqueda = null,
        ?callable $onProgreso = null,
        mixed $cambioDesde = null,
    ): array {
        $frase = trim($frase);
        $dia = $this->normalizarFechaBusqueda($fechaBusqueda);
        if ($frase === '' || $region < 1) {
            return [
                'items' => [],
                'consulta' => $this->metaConsultaPaso($frase, $region, 0, 0, $dia, null, $cambioDesde),
                'guardadas' => 0,
            ];
        }

        if (! $this->api->isConfigured()) {
            throw new RuntimeException(
                'API Mercado Público no configurada. Defina MERCADOPUBLICO_TICKET en el servidor.'
            );
        }

        if ($onProgreso) {
            $onProgreso(1, 0, 0, $this->metaConsultaPaso($frase, $region, 0, 0, $dia, null, $cambioDesde));
        }

        $yaVistos = [];
        foreach (array_merge($codigosExcluidos, $this->codigosGuardadosEn($dia)) as $codigo) {
            $norm = strtoupper(trim((string) $codigo));
            if ($norm !== '') {
                $yaVistos[$norm] = true;
            }
        }
        $tomadasSet = array_fill_keys($this->codigosTomadosNormalizados(), true);
        $exclusiones = $this->exclusionesPorFrase();

        $ventanaKey = $this->ventanaCambioParaDia($dia, $cambioDesde);
        $cacheSufijo = is_array($ventanaKey)
            ? ':'.md5(($ventanaKey['desde'] ?? '').'|'.($ventanaKey['hasta'] ?? ''))
            : '';
        $cacheKey = 'oportunidad_para_cotizar:'.$dia.':'.md5(mb_strtolower($frase).'|'.$region).$cacheSufijo;
        $params = $this->parametrosConsultaPaso($frase, $region, $dia, $cambioDesde);

        $crudos = Cache::remember($cacheKey, self::CACHE_SEGUNDOS, function () use ($params) {
            $resultado = $this->api->listar($params);

            return $resultado['items'] ?? [];
        });

        $items = [];
        foreach ($crudos as $item) {
            if (! is_array($item) || CompraAgilRegionScope::debeExcluirItem($item)) {
                continue;
            }

            $codigo = strtoupper(trim((string) ($item['codigo'] ?? '')));
            if ($codigo === '') {
                continue;
            }

            $resumen = $this->oportunidad->enriquecerResumenBasico(
                $this->mapper->resumenListadoItem($item),
            );

            $coincidenFrase = $this->frasesQueCoinciden([$frase], $resumen, $item, $exclusiones);
            $origenCoincidencia = 'titulo';
            $detalleCoincidencia = null;
            $cantidadFicha = null;
            if ($coincidenFrase === []) {
                if (! $this->esPublicadaEnVentanaBusqueda(
                    $resumen['fecha_publicacion'] ?? null,
                    $dia,
                    $cambioDesde,
                ) || ! $this->estaVigente($resumen['fecha_cierre'] ?? null) || isset($tomadasSet[$codigo])) {
                    continue;
                }
                $porFicha = $this->coincidirFrasesEnFichaPublica($codigo, [$frase], $exclusiones);
                if ($porFicha === null) {
                    continue;
                }
                $coincidenFrase = $porFicha['frases'];
                $origenCoincidencia = 'detalle';
                $detalleCoincidencia = $porFicha['detalle'];
                $cantidadFicha = $porFicha['cantidad'];
            }

            if (! $this->esPublicadaEnVentanaBusqueda(
                $resumen['fecha_publicacion'] ?? null,
                $dia,
                $cambioDesde,
            )) {
                continue;
            }

            if (! $this->estaVigente($resumen['fecha_cierre'] ?? null) || isset($tomadasSet[$codigo])) {
                continue;
            }

            if (isset($yaVistos[$codigo])) {
                $this->agregarPalabraAGuardada($codigo, $frase, $dia);
                $this->completarCantidadProductosGuardada($codigo, $dia);

                continue;
            }

            $regionItem = isset($resumen['region']) ? (int) $resumen['region'] : null;
            $resumen['palabras_coinciden'] = $coincidenFrase !== [] ? $coincidenFrase : [$frase];
            $resumen['coincidencia_origen'] = $origenCoincidencia;
            $resumen['coincidencia_detalle'] = $detalleCoincidencia;
            $resumen['cantidad_productos'] = $cantidadFicha ?? $this->obtenerCantidadProductosReal($codigo);
            $resumen['indice_region_config'] = CompraAgilRegionScope::indiceEnConfig($regionItem);
            $resumen['distancia_santiago'] = CompraAgilRegionScope::distanciaASantiago($regionItem);
            $resumen['guardada'] = true;
            $items[] = $resumen;
            $yaVistos[$codigo] = true;
        }

        $guardadas = $this->guardarEncontradas($items, $userId, $dia);

        return [
            'items' => $items,
            'consulta' => $this->metaConsultaPaso(
                $frase,
                $region,
                count($crudos),
                count($items),
                $dia,
                $this->muestraRespuestaCruda(is_array($crudos) ? $crudos : []),
                $cambioDesde,
                1,
                is_array($crudos) ? count($crudos) : 0,
            ),
            'guardadas' => $guardadas,
        ];
    }

    /**
     * Frases que coinciden y cuyo texto no contiene ninguno de sus propios términos excluidos.
     *
     * @param  list<string>  $palabras
     * @param  array<string, mixed>  $resumen
     * @param  array<string, mixed>|null  $crudo
     * @param  array<string, list<string>>|null  $exclusiones  frase => términos; null = cargar de BD
     * @return list<string>
     */
    public function frasesQueCoinciden(
        array $palabras,
        array $resumen,
        ?array $crudo = null,
        ?array $exclusiones = null,
    ): array {
        $exclusiones ??= $this->exclusionesPorFrase();
        $out = [];
        foreach ($palabras as $frase) {
            $frase = trim((string) $frase);
            if ($frase === '') {
                continue;
            }
            if ($this->fraseApareceEnTexto($frase, $resumen, $crudo)
                && ! $this->textoContieneExclusion($exclusiones[$frase] ?? [], $resumen, $crudo)
            ) {
                $out[] = $frase;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Metadatos de depuración de la consulta MP (sin llamar a la API).
     *
     * @return array<string, mixed>
     */
    public function consultaDebugPaso(
        string $frase,
        int $region,
        ?int $totalApi = null,
        ?int $totalHoy = null,
        mixed $fechaBusqueda = null,
        mixed $cambioDesde = null,
        ?int $numeroPagina = null,
        ?string $errorMensaje = null,
        ?string $errorTipo = null,
    ): array {
        $meta = $this->metaConsultaPaso(
            $frase,
            $region,
            $totalApi ?? 0,
            $totalHoy ?? 0,
            $fechaBusqueda,
            null,
            $cambioDesde,
            $numeroPagina,
            null,
        );

        $mensaje = trim((string) ($errorMensaje ?? ''));
        if ($mensaje === '') {
            return $meta;
        }

        $respuesta = is_array($meta['respuesta'] ?? null) ? $meta['respuesta'] : [];
        $respuesta['error'] = true;
        $respuesta['error_tipo'] = trim((string) ($errorTipo ?? 'error')) ?: 'error';
        $respuesta['error_mensaje'] = mb_substr($mensaje, 0, 800);
        $meta['respuesta'] = $respuesta;
        $meta['respuesta_json'] = json_encode(
            $respuesta,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ) ?: '{}';

        return $meta;
    }

    /**
     * @param  list<array<string, mixed>>|null  $muestraRespuesta
     * @return array<string, mixed>
     */
    private function metaConsultaPaso(
        string $frase,
        int $region,
        int $totalApi,
        int $totalHoy,
        mixed $fechaBusqueda = null,
        ?array $muestraRespuesta = null,
        mixed $cambioDesde = null,
        ?int $numeroPagina = null,
        ?int $itemsPaginaActual = null,
    ): array {
        $fraseNorm = trim($frase);
        $pagina = max(1, (int) ($numeroPagina ?? 1));
        if ($fraseNorm === '' || $fraseNorm === '(todas)') {
            $params = $this->parametrosConsultaRegion($region, $pagina, $fechaBusqueda, $cambioDesde);
        } else {
            $params = $this->parametrosConsultaPaso($fraseNorm, $region, $fechaBusqueda, $cambioDesde);
        }
        ksort($params);

        $baseUrl = rtrim((string) config('cotiz.mercadopublico.base_url'), '/');
        $path = '/v2/compra-agil';
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $dia = $this->normalizarFechaBusqueda($fechaBusqueda);
        $muestra = is_array($muestraRespuesta) ? array_values($muestraRespuesta) : [];
        // Solo informar items_pagina cuando ya hubo respuesta MP (muestra o conteo explícito).
        $itemsPagina = null;
        if ($itemsPaginaActual !== null) {
            $itemsPagina = max(0, $itemsPaginaActual);
        } elseif ($muestraRespuesta !== null) {
            $itemsPagina = count($muestra);
        }

        $paraJson = [
            'endpoint' => $baseUrl.$path,
            'filtro_fecha' => $dia,
            'header_ticket' => '(configurado)',
            'metodo' => 'GET',
            'parametros' => $params,
            'total_api' => $totalApi,
            'total_publicadas_hoy' => $totalHoy,
            'url_completa' => $baseUrl.$path.'?'.$query,
        ];
        ksort($paraJson);

        $respuesta = [
            'pagina' => (int) ($params['numero_pagina'] ?? $pagina),
            'items_pagina' => $itemsPagina,
            'items_acumulados' => $totalApi,
            'items_recibidos' => $totalApi,
            'coinciden_hoy' => $totalHoy,
            'muestra' => $muestra,
        ];

        return array_merge($paraJson, [
            'respuesta' => $respuesta,
            'respuesta_json' => json_encode(
                $respuesta,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ) ?: '{}',
            'json' => json_encode(
                $paraJson,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ) ?: '{}',
        ]);
    }

    /**
     * Muestra compacta de la respuesta cruda de MP para depuración (máx. 15 ítems de la página).
     *
     * @param  list<mixed>  $crudos
     * @return list<array<string, mixed>>
     */
    private function muestraRespuestaCruda(array $crudos): array
    {
        $muestra = [];
        foreach (array_slice(array_values($crudos), 0, 15) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $fechas = is_array($item['fechas'] ?? null) ? $item['fechas'] : [];
            $institucion = is_array($item['institucion'] ?? null) ? $item['institucion'] : [];
            $muestra[] = [
                'codigo' => (string) ($item['codigo'] ?? ''),
                'nombre' => mb_substr((string) ($item['nombre'] ?? $item['Nombre'] ?? ''), 0, 120),
                'fecha_publicacion' => (string) ($fechas['fecha_publicacion'] ?? $item['fechaPublicacion'] ?? $item['fecha_publicacion'] ?? ''),
                'fecha_cierre' => (string) ($fechas['fecha_cierre'] ?? $item['fechaCierre'] ?? $item['fecha_cierre'] ?? ''),
                'region' => $institucion['region'] ?? $item['region'] ?? $item['Region'] ?? null,
            ];
        }

        return $muestra;
    }

    /**
     * Compatibilidad: búsqueda completa (sincrono). Solo publicadas hoy.
     *
     * @return array{
     *   items: list<array<string, mixed>>,
     *   palabras: list<string>,
     *   error: ?string,
     *   api_configurada: bool
     * }
     */
    public function listar(): array
    {
        $plan = $this->planBusqueda();

        if ($plan['error'] !== null) {
            return [
                'items' => [],
                'palabras' => $plan['palabras'],
                'error' => $plan['error'],
                'api_configurada' => $plan['api_configurada'],
            ];
        }

        try {
            $porCodigo = [];
            foreach ($plan['pasos'] as $paso) {
                $excluidos = array_keys($porCodigo);
                foreach ($this->ejecutarPaso($paso['frase'], $paso['region'], $excluidos)['items'] as $item) {
                    $codigo = strtoupper(trim((string) ($item['codigo'] ?? '')));
                    if ($codigo === '' || isset($porCodigo[$codigo])) {
                        continue;
                    }
                    $porCodigo[$codigo] = $item;
                }
            }

            $items = array_values($porCodigo);
            usort($items, [$this, 'compararOportunidades']);

            return [
                'items' => $items,
                'palabras' => $plan['palabras'],
                'error' => null,
                'api_configurada' => true,
            ];
        } catch (RuntimeException $e) {
            return [
                'items' => [],
                'palabras' => $plan['palabras'],
                'error' => $e->getMessage(),
                'api_configurada' => true,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public function compararOportunidades(array $a, array $b): int
    {
        $montoA = (int) ($a['monto_presupuesto_clp'] ?? 0);
        $montoB = (int) ($b['monto_presupuesto_clp'] ?? 0);
        if ($montoA !== $montoB) {
            return $montoB <=> $montoA;
        }

        $prodA = $a['cantidad_productos'] ?? null;
        $prodB = $b['cantidad_productos'] ?? null;
        $prodA = $prodA === null || $prodA === '' ? PHP_INT_MAX : (int) $prodA;
        $prodB = $prodB === null || $prodB === '' ? PHP_INT_MAX : (int) $prodB;
        if ($prodA !== $prodB) {
            return $prodA <=> $prodB;
        }

        return strcmp(
            strtoupper(trim((string) ($a['codigo'] ?? ''))),
            strtoupper(trim((string) ($b['codigo'] ?? ''))),
        );
    }

    public function esPublicadaHoy(mixed $fecha): bool
    {
        return $this->esPublicadaEnFecha($fecha, $this->fechaBusquedaHoy());
    }

    /**
     * Verifica si la fecha de publicación corresponde al día de búsqueda indicado.
     */
    public function esPublicadaEnFecha(mixed $fecha, mixed $fechaBusqueda = null): bool
    {
        return $this->esPublicadaEnVentanaBusqueda($fecha, $fechaBusqueda, null);
    }

    /**
     * Publicada el día de búsqueda, o en [fecha(Desde) .. día] si hay ventana incremental.
     * Ej.: Desde 31-07 y día 04-08 → acepta pubs del 31, 1, 2, 3 y 4.
     */
    public function esPublicadaEnVentanaBusqueda(
        mixed $fecha,
        mixed $fechaBusqueda = null,
        mixed $cambioDesde = null,
    ): bool {
        $fecha = trim((string) $fecha);
        if ($fecha === '') {
            return false;
        }

        $diaHasta = $this->normalizarFechaBusqueda($fechaBusqueda);

        try {
            $pubDia = Carbon::parse($fecha)
                ->timezone((string) config('app.timezone'))
                ->toDateString();
        } catch (\Throwable) {
            return false;
        }

        if ($cambioDesde === null || trim((string) $cambioDesde) === '') {
            return $pubDia === $diaHasta;
        }

        try {
            $diaDesde = Carbon::parse($cambioDesde)
                ->timezone((string) config('app.timezone'))
                ->toDateString();
        } catch (\Throwable) {
            return $pubDia === $diaHasta;
        }

        return $pubDia >= $diaDesde && $pubDia <= $diaHasta;
    }
}
