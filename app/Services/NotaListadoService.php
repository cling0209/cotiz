<?php

namespace App\Services;

use App\Models\Nota;
use App\Models\NotaCotizarIaAplicacion;
use App\Models\User;
use App\Services\CotizarIaService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class NotaListadoService
{
    /** Estados de seguimiento MP disponibles en filtro/columna del listado. */
    public const ESTADOS_MP_FILTRO = [
        'sin_consultar' => 'Sin consultar MP',
        'pendiente' => 'Pendiente seguimiento',
        'cerrada' => 'Cerrada',
        'ganada_propio' => 'Ganador propio',
        'desierta' => 'Desierta',
        'cancelada' => 'Cancelada',
        'no_encontrada' => 'No existe en MP',
    ];

    public function __construct(
        protected CompraAgilGanadorResolver $ganadorResolver,
    ) {}

    public function listar(User $user, array $filtros, int $porPagina): LengthAwarePaginator
    {
        $ordenarPorTotal = ($filtros['orden_campo'] ?? 'nronota') === 'total';
        $query = $this->baseQuery($user, $filtros, incluirTotal: $ordenarPorTotal);

        $campo = $filtros['orden_campo'] ?? 'nronota';
        $dir = strtolower($filtros['orden_dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        if ($campo === 'total') {
            $query->orderBy('total_calculado', $dir)->orderByDesc('notas.nronota');
        } elseif ($campo === 'fecha') {
            $query->orderBy('notas.fecha', $dir)->orderByDesc('notas.nronota');
        } else {
            $query->orderBy('notas.nronota', $dir);
        }

        $paginado = $query->paginate($porPagina)->withQueryString();

        if (! $ordenarPorTotal) {
            $this->hidratarTotalesPagina($paginado->getCollection());
        }

        $this->marcarGanadorPropio($paginado->getCollection());
        if ($this->puedeVerMetricasCotizarIa($user)) {
            $this->hidratarCotizarIaAplicada($paginado->getCollection());
        }

        return $paginado;
    }

    /** Métricas de uso de «Cotizar con IA» en listados (solo admin y pame). */
    public function puedeVerMetricasCotizarIa(User $user): bool
    {
        return CotizarIaService::usuarioVeConsumo((string) $user->username);
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Collection<int, Nota>  $notas
     */
    private function hidratarCotizarIaAplicada(\Illuminate\Database\Eloquent\Collection $notas): void
    {
        if ($notas->isEmpty()) {
            return;
        }

        if (! \Illuminate\Support\Facades\Schema::hasTable('nota_cotizar_ia_aplicaciones')) {
            foreach ($notas as $nota) {
                $nota->setAttribute('cotizar_ia_aplicaciones_nota', 0);
                $nota->setAttribute('cotizar_ia_ultima_aplicacion_at', null);
            }

            return;
        }

        $ids = $notas->pluck('nronota')->all();
        $conteos = NotaCotizarIaAplicacion::query()
            ->selectRaw('nronota, count(*) as total, max(aplicado_at) as ultima')
            ->whereIn('nronota', $ids)
            ->groupBy('nronota')
            ->get()
            ->keyBy('nronota');

        foreach ($notas as $nota) {
            $row = $conteos->get($nota->nronota);
            $nota->setAttribute('cotizar_ia_aplicaciones_nota', (int) ($row?->total ?? 0));
            $nota->setAttribute('cotizar_ia_ultima_aplicacion_at', $row?->ultima ?? null);
        }
    }

    /**
     * Totales solo para las filas de la página (evita selectSub correlacionado en cada fila del resultado).
     *
     * @param  Collection<int, Nota>  $notas
     */
    private function hidratarTotalesPagina(Collection $notas): void
    {
        if ($notas->isEmpty()) {
            return;
        }

        $ids = $notas->pluck('nronota')->all();
        $totales = DB::table('notasdetalle')
            // CAST a BIGINT: en PostgreSQL prod_valor*cantidad (integer) desborda int32 y tira 500.
            ->selectRaw('nronota, COALESCE(SUM(CAST(prod_valor AS BIGINT) * CAST(cantidad AS BIGINT)), 0) as total_calculado')
            ->whereIn('nronota', $ids)
            ->groupBy('nronota')
            ->pluck('total_calculado', 'nronota');

        foreach ($notas as $nota) {
            $nota->setAttribute('total_calculado', (int) ($totales[$nota->nronota] ?? 0));
        }
    }

    /**
     * @param  Collection<int, Nota>  $notas
     */
    private function marcarGanadorPropio(Collection $notas): void
    {
        $rutPropio = $this->ganadorResolver->rutEmpresaPropia();

        foreach ($notas as $nota) {
            $seg = $nota->mpSeguimiento;
            if ($seg === null) {
                continue;
            }

            $seg->es_ganador_propio = $rutPropio !== ''
                && $this->ganadorResolver->rutsCoinciden($seg->rut_ganador, $rutPropio);
        }
    }

    /** Columna y filtro de estado MP: superadmin y ejecutivos (mismo acceso que Oportunidades). */
    public function puedeVerEstadoMp(User $user): bool
    {
        return $user->canVerOportunidades();
    }

    /**
     * Cotizaciones subidas por el usuario con seguimiento pendiente,
     * estado MP publicada y convocatoria en segundo llamado (listas para postular).
     *
     * @return Collection<int, Nota>
     */
    public function cotizacionesSegundoLlamadoParaPostular(User $user): Collection
    {
        // v2: solo arrays serializables (cachear Eloquent provoca __PHP_Incomplete_Class).
        $cacheKey = 'cotiz.segundo_llamado.v2.'.$user->username;

        /** @var list<array{nronota: int, encargado: mixed, empresa: mixed, fecha_cierre_segundo_llamado: mixed}> $rows */
        $rows = Cache::remember($cacheKey, 60, function () use ($user): array {
            return Nota::query()
                ->select(
                    'notas.nronota',
                    'notas.encargado',
                    'notas.empresa',
                    'seg.fecha_cierre_segundo_llamado',
                )
                ->join('nota_mp_seguimientos as seg', 'seg.nronota', '=', 'notas.nronota')
                ->where('notas.usuario', $user->username)
                ->where('seg.resultado_propio', 'pendiente')
                ->where(function ($q): void {
                    $q->whereRaw('lower(seg.estado_mp_glosa) like ?', ['%publicada%'])
                        ->orWhereRaw('lower(seg.estado_mp_codigo) like ?', ['%publicada%']);
                })
                ->whereRaw('lower(seg.convocatoria_descripcion) like ?', ['%segundo llamado%'])
                ->orderByDesc('notas.nronota')
                ->get()
                ->map(static fn (Nota $n): array => [
                    'nronota' => (int) $n->nronota,
                    'encargado' => $n->encargado,
                    'empresa' => $n->empresa,
                    'fecha_cierre_segundo_llamado' => $n->getAttribute('fecha_cierre_segundo_llamado'),
                ])
                ->all();
        });

        return new Collection(array_map(static function (array $row): Nota {
            $nota = new Nota([
                'nronota' => $row['nronota'],
                'encargado' => $row['encargado'],
                'empresa' => $row['empresa'],
            ]);
            $nota->exists = true;
            $nota->setAttribute('fecha_cierre_segundo_llamado', $row['fecha_cierre_segundo_llamado'] ?? null);

            return $nota;
        }, $rows));
    }

    private function baseQuery(User $user, array $filtros, bool $incluirTotal = true): Builder
    {
        $query = Nota::query()
            ->select('notas.*')
            ->with(['usuarioRel', 'asignadoPorRel', 'mpSeguimiento.nota']);

        if ($incluirTotal) {
            // Solo necesario al ordenar por total (el planner debe calcularlo para todo el set filtrado).
            $query->selectSub(
                DB::table('notasdetalle')
                    ->selectRaw('COALESCE(SUM(CAST(prod_valor AS BIGINT) * CAST(cantidad AS BIGINT)), 0)')
                    ->whereColumn('notasdetalle.nronota', 'notas.nronota'),
                'total_calculado'
            );
        }

        $this->aplicarReglasPerfil($query, $user);
        $this->aplicarFiltroEstadoMp($query, $user, $filtros);

        if (! empty($filtros['solo_asignadas'])) {
            $query->where(function (Builder $q) {
                $q->whereNotNull('notas.asignado_por')
                    ->whereRaw("trim(coalesce(notas.asignado_por, '')) <> ''");
            });
        }

        if (! empty($filtros['solo_ia_aplicada']) && $this->puedeVerMetricasCotizarIa($user)) {
            if (\Illuminate\Support\Facades\Schema::hasTable('nota_cotizar_ia_aplicaciones')) {
                $query->whereExists(function ($q): void {
                    $q->selectRaw('1')
                        ->from('nota_cotizar_ia_aplicaciones as ia')
                        ->whereColumn('ia.nronota', 'notas.nronota');
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if (! empty($filtros['nronota'])) {
            $query->where('notas.nronota', (int) $filtros['nronota']);
        } elseif (! empty($filtros['cotizacion'])) {
            $term = trim($filtros['cotizacion']);
            $query->whereRaw('lower(trim(notas.encargado)) like lower(?)', ['%'.$term.'%']);
        } elseif (! empty($filtros['ocompra'])) {
            $this->aplicarFiltroOrdenCompra($query, (string) $filtros['ocompra']);
        } else {
            // fecha es DATE: comparación directa usa el índice (whereDate envuelve en DATE()).
            if (! empty($filtros['fechadesde'])) {
                $query->where('notas.fecha', '>=', $filtros['fechadesde']);
            }
            if (! empty($filtros['fechahasta'])) {
                $query->where('notas.fecha', '<=', $filtros['fechahasta']);
            }
        }

        return $query;
    }

    /**
     * Busca por OC efectiva: notas.ocompra (manual) o seg.ocompra_mp (Mercado Público).
     */
    private function aplicarFiltroOrdenCompra(Builder $query, string $ocompra): void
    {
        $term = trim($ocompra);
        if ($term === '') {
            return;
        }

        $like = '%'.$term.'%';
        $query->where(function (Builder $q) use ($like): void {
            $q->whereRaw('lower(trim(coalesce(notas.ocompra, \'\'))) like lower(?)', [$like])
                ->orWhereExists(function ($sub) use ($like): void {
                    $sub->selectRaw('1')
                        ->from('nota_mp_seguimientos as seg')
                        ->whereColumn('seg.nronota', 'notas.nronota')
                        ->whereRaw('lower(trim(coalesce(seg.ocompra_mp, \'\'))) like lower(?)', [$like]);
                });
        });
    }

    private function aplicarFiltroEstadoMp(Builder $query, User $user, array $filtros): void
    {
        $estado = (string) ($filtros['estado_mp'] ?? '');
        if ($estado === '' || ! $this->puedeVerEstadoMp($user)) {
            return;
        }

        if (! array_key_exists($estado, self::ESTADOS_MP_FILTRO)) {
            return;
        }

        if ($estado === 'sin_consultar') {
            $query->where('notas.es_compra_agil', true)
                ->whereNotExists(function ($q): void {
                $q->selectRaw('1')
                    ->from('nota_mp_seguimientos as seg')
                    ->whereColumn('seg.nronota', 'notas.nronota');
            });

            return;
        }

        if ($estado === 'ganada_propio') {
            $this->aplicarFiltroGanadorPropio($query);

            return;
        }

        $query->whereExists(function ($q) use ($estado): void {
            $q->selectRaw('1')
                ->from('nota_mp_seguimientos as seg')
                ->whereColumn('seg.nronota', 'notas.nronota')
                ->where('seg.resultado_propio', $estado);
        });
    }

    private function aplicarFiltroGanadorPropio(Builder $query): void
    {
        $rutPropio = $this->ganadorResolver->rutEmpresaPropia();
        $rutNorm = preg_replace('/[^0-9kK]/', '', $rutPropio) ?? '';
        if ($rutNorm === '') {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereExists(function ($q) use ($rutNorm): void {
            $q->selectRaw('1')
                ->from('nota_mp_seguimientos as seg')
                ->whereColumn('seg.nronota', 'notas.nronota')
                ->where('seg.resultado_propio', 'cerrada')
                ->whereNotNull('seg.rut_ganador')
                ->whereRaw(
                    "replace(replace(replace(replace(lower(coalesce(seg.rut_ganador, '')), '.', ''), '-', ''), ' ', ''), '/', '') = ?",
                    [mb_strtolower($rutNorm)]
                );
        });
    }

    private function aplicarReglasPerfil(Builder $query, User $user): void
    {
        if ($user->perfil === User::PERFIL_SUPERADMIN) {
            if ($user->username !== 'admin') {
                $query->where('notas.usuario', '<>', 'admin');
            }

            return;
        }

        if ($user->perfil === User::PERFIL_EJECUTIVO) {
            $query->where('notas.usuario', $user->username);

            return;
        }

        $query->where('notas.usuario', $user->username);
    }

    public function puedeVer(User $user, Nota $nota): bool
    {
        if ($user->perfil === User::PERFIL_SUPERADMIN) {
            if ($user->username === 'admin') {
                return true;
            }

            return strcasecmp((string) $nota->usuario, 'admin') !== 0;
        }

        return strcasecmp((string) $nota->usuario, $user->username) === 0;
    }

    public function puedeGestionar(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    /**
     * @return Collection<int, User>
     */
    public function usuariosParaAsignar(): Collection
    {
        return $this->usuariosParaFiltroEjecutivo();
    }

    /**
     * Usuarios que pueden figurar como dueño de una nota (filtro combo).
     *
     * @return Collection<int, User>
     */
    public function usuariosParaFiltroEjecutivo(): Collection
    {
        return User::query()
            ->whereIn('perfil', [User::PERFIL_SUPERADMIN, User::PERFIL_EJECUTIVO])
            ->orderBy('nombre')
            ->orderBy('apellidop')
            ->orderBy('username')
            ->get();
    }
}
