<?php

namespace App\Services;

use App\Models\Nota;
use App\Models\OportunidadEncontrada;
use App\Models\OportunidadEncontradaSyncPendiente;
use App\Models\OportunidadTomada;
use App\Models\OportunidadCotizarIa;
use App\Models\OportunidadVisita;
use App\Support\CotizInstanciaPar;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class OportunidadEncontradaRelayService
{
    public const ACCION_GRABA = 'graba';

    public const ACCION_VINCULO = 'vinculo';

    public const ACCION_TOMADA = 'tomada';

    public const ACCION_ELIMINAR = 'eliminar';

    private const CACHE_ULTIMO_OK_PREFIX = 'oportunidad_sync_par.ultimo_ok.';

    private const CACHE_ULTIMO_PROCESO_PREFIX = 'oportunidad_sync_par.ultimo_proceso.';

    private const CACHE_PROC_ACC_PREFIX = 'oportunidad_sync_par.proc_acc.';

    private const CACHE_COLA_PLAN_PREFIX = 'oportunidad_sync_par.cola_plan.';

    /**
     * Preview de vinculación ya procesada (para responder al sitio par).
     *
     * @return array<string, mixed>|null
     */
    public function itemVinculoProcesado(string $codigo): ?array
    {
        $codigo = strtoupper(trim($codigo));
        if ($codigo === '') {
            return null;
        }

        $row = OportunidadEncontrada::query()
            ->where('codigo', $codigo)
            ->orderByDesc('fecha_busqueda')
            ->orderByDesc('id')
            ->first();

        if ($row === null || $row->estadoVinculoUi() !== 'procesada') {
            return null;
        }

        return $row->toResumenConPreviewVinculo();
    }

    /**
     * Consulta al sitio par un vínculo ya procesado e intenta aplicarlo a la fila local.
     * Timeout corto (sin despertar el par): si no responde, el llamador puede vincular local.
     */
    public function importarVinculoDesdePar(string $codigo): bool
    {
        $codigo = strtoupper(trim($codigo));
        if ($codigo === '' || $this->urlDestino() === '') {
            return false;
        }

        $item = $this->consultarVinculoEnPar($codigo);
        if ($item === null) {
            return false;
        }

        if (! (bool) ($item['vinculo_completo'] ?? false)) {
            return false;
        }

        $preview = $item['vinculo_preview_json'] ?? null;
        if (! is_array($preview) || ! isset($preview['lineas']) || ! is_array($preview['lineas'])) {
            return false;
        }

        $local = OportunidadEncontrada::query()
            ->where('codigo', $codigo)
            ->orderByDesc('fecha_busqueda')
            ->orderByDesc('id')
            ->first();

        $attrs = [
            'vinculo_completo' => true,
            'productos_vinculados' => isset($item['productos_vinculados'])
                ? (int) $item['productos_vinculados']
                : null,
            'porcentaje_vinculo' => isset($item['porcentaje_vinculo'])
                ? (int) $item['porcentaje_vinculo']
                : null,
            'vinculo_preview_json' => $preview,
            'vinculo_at' => $this->parseFechaNullable($item['vinculo_at'] ?? null) ?? now(),
            'vinculo_error' => null,
        ];

        if (isset($item['cantidad_productos'])) {
            $attrs['cantidad_productos'] = (int) $item['cantidad_productos'];
        }

        if ($local !== null) {
            $local->fill($attrs);
            $local->save();

            return $local->estadoVinculoUi() === 'procesada';
        }

        $this->recibir([$item]);

        return $this->itemVinculoProcesado($codigo) !== null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function consultarVinculoEnPar(string $codigo): ?array
    {
        $codigo = strtoupper(trim($codigo));
        $destino = $this->urlDestino();
        if ($codigo === '' || $destino === '') {
            return null;
        }

        $userAuth = (string) config('cotiz.api_nota.user', '');
        $passwordAuth = (string) config('cotiz.api_nota.password', '');
        if ($userAuth === '' || $passwordAuth === '') {
            return null;
        }

        $timeout = max(3, (int) config('cotiz.api_oportunidad_encontrada.consultar_vinculo_timeout_seg', 12));

        try {
            $response = Http::timeout($timeout)
                ->asJson()
                ->withBasicAuth($userAuth, $passwordAuth)
                ->post($destino, [
                    'accion' => 'consultar_vinculo',
                    'codigo' => $codigo,
                    'replicacion' => true,
                    'origen_sistema' => (string) config('cotiz.sistema', config('app.name')),
                ]);
        } catch (\Throwable $e) {
            Log::info('Consultar vínculo en par: sin respuesta', [
                'codigo' => $codigo,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            Log::info('Consultar vínculo en par: HTTP no OK', [
                'codigo' => $codigo,
                'status' => $response->status(),
            ]);

            return null;
        }

        $data = $response->json();
        if (! is_array($data) || ($data['resultado'] ?? '') !== 'OK') {
            return null;
        }

        if (! ($data['encontrado'] ?? false)) {
            return null;
        }

        $item = $data['item'] ?? null;

        return is_array($item) ? $item : null;
    }

    /**
     * Replica oportunidades encontradas al sitio par (Romulo ↔ Reicol).
     * No lanza: encola si el par no responde.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  self::ACCION_GRABA|self::ACCION_VINCULO  $colaAccion  Tipo de sync en cola local (el POST al par sigue siendo graba).
     */
    public function replicarItems(array $items, string $colaAccion = self::ACCION_GRABA): void
    {
        $items = $this->normalizarItems($items);
        if ($items === [] || $this->urlDestino() === '') {
            return;
        }

        $colaAccion = $this->normalizarColaAccion($colaAccion);

        try {
            $this->enviar($items, true, $colaAccion);
            $this->registrarUltimoOk($colaAccion, count($items));
        } catch (\Throwable $e) {
            // enviar() ya marca sync_par_ok=false para ACCION_VINCULO.
            Log::warning('Sync oportunidad encontrada al par falló (queda pendiente)', [
                'error' => $e->getMessage(),
                'count' => count($items),
                'cola_accion' => $colaAccion,
            ]);
        }
    }

    /**
     * Despierta el par y reintenta pendientes.
     *
     * @return array{ok: bool, pendientes_ok: int, pendientes_fail: int, mensaje: string}
     */
    public function sincronizarPendientes(bool $despertar = true): array
    {
        if ($this->urlDestino() === '') {
            return [
                'ok' => false,
                'pendientes_ok' => 0,
                'pendientes_fail' => 0,
                'mensaje' => 'Sin URL del sitio par configurada.',
            ];
        }

        if ($despertar) {
            $this->despertarSitioPar();
        }

        $inicioCorrida = now()->toIso8601String();
        $pendientesOk = 0;
        $pendientesFail = 0;
        $stats = $this->nuevoAcumuladoProcesoPorCola();

        $pendientes = OportunidadEncontradaSyncPendiente::query()
            ->orderBy('id')
            ->get();

        foreach ($pendientes as $pendiente) {
            $payload = is_array($pendiente->payload) ? $pendiente->payload : [];
            $colaPend = $this->colaAccionDesdePendiente($pendiente);
            $codigosPend = $this->codigosDePayload($payload);
            try {
                if ($pendiente->accion === self::ACCION_TOMADA || $pendiente->accion === 'tomada') {
                    $this->enviarTomada(
                        (string) ($payload['codigo'] ?? ''),
                        (string) ($payload['usuario'] ?? ''),
                        (string) ($payload['sistema'] ?? ''),
                        false,
                    );
                } elseif ($pendiente->accion === self::ACCION_ELIMINAR || $pendiente->accion === 'eliminar') {
                    $this->enviarEliminar(
                        (string) ($payload['codigo'] ?? ''),
                        false,
                    );
                } else {
                    $items = $this->normalizarItems($payload);
                    $colaAccion = $this->colaAccionDesdePendiente($pendiente);
                    $this->enviar($items, false, $colaAccion);
                    $this->registrarUltimoOk($colaAccion, count($items));
                }
                $pendiente->delete();
                $pendientesOk++;
                $this->acumularProcesoOk($stats, $colaPend, $codigosPend);
            } catch (\Throwable $e) {
                $pendientesFail++;
                $pendiente->intentos = (int) $pendiente->intentos + 1;
                $pendiente->ultimo_error = mb_substr($e->getMessage(), 0, 1000);
                $pendiente->save();
                $this->acumularProcesoFail($stats, $colaPend, $e->getMessage());
                Log::warning('Sync oportunidad encontrada pendiente falló', [
                    'id' => $pendiente->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $ok = $pendientesFail === 0;
        $peer = $this->nombreInstanciaPar($this->urlDestino());

        $this->registrarUltimoProcesoDesdeStats($stats, [self::ACCION_GRABA, self::ACCION_VINCULO], $inicioCorrida);

        return [
            'ok' => $ok,
            'pendientes_ok' => $pendientesOk,
            'pendientes_fail' => $pendientesFail,
            'mensaje' => $ok
                ? 'Sincronización de oportunidades con '.$peer.' OK (pendientes: '.$pendientesOk.').'
                : 'Sincronización parcial con '.$peer.' (fallos: '.$pendientesFail.').',
        ];
    }

    /**
     * Tras terminar vinculación: despierta el par y sincroniza en orden estricto
     * (1) cotizaciones/graba, (2) vinculaciones + reenvío local.
     *
     * @return array{ok: bool, pendientes_ok: int, pendientes_fail: int, mensaje: string}
     */
    public function sincronizarPendientesTrasProceso(string $origen = ''): array
    {
        return $this->sincronizarPipelineTrasVinculacion($origen);
    }

    /**
     * Pipeline de sync al par: cotizaciones primero, luego vinculaciones.
     *
     * @return array{ok: bool, pendientes_ok: int, pendientes_fail: int, mensaje: string}
     */
    public function sincronizarPipelineTrasVinculacion(string $origen = '', bool $incluirVinculaciones = true): array
    {
        if ($this->urlDestino() === '') {
            return [
                'ok' => true,
                'pendientes_ok' => 0,
                'pendientes_fail' => 0,
                'mensaje' => 'Sin URL del sitio par; sync omitido.',
            ];
        }

        $etiqueta = trim($origen) !== '' ? trim($origen) : 'vinculación';
        Log::info('Pipeline sync al par tras '.$etiqueta.': despertando sitio par…', [
            'incluir_vinculaciones' => $incluirVinculaciones,
        ]);

        // Inicio de cotizaciones antes de despertar al par. Vinculaciones se marca
        // recién cuando esa cola termina, para que las tarjetas corran en orden.
        $this->iniciarProcesoAcumulado(self::ACCION_GRABA);

        $this->despertarSitioPar();

        $espera = max(0, (int) config('cotiz.api_oportunidad_encontrada.sync_wake_espera_seg', 25));
        if ($espera > 0) {
            sleep($espera);
        }

        $cotizaciones = $this->sincronizarPendientesPorTipo('cotizaciones', despertar: false);
        Log::info('Pipeline sync al par: cotizaciones', [
            'ok' => $cotizaciones['ok'],
            'pendientes_ok' => $cotizaciones['pendientes_ok'],
            'pendientes_fail' => $cotizaciones['pendientes_fail'],
        ]);

        if (! $incluirVinculaciones) {
            $pendientesOk = (int) ($cotizaciones['pendientes_ok'] ?? 0);
            $pendientesFail = (int) ($cotizaciones['pendientes_fail'] ?? 0);
            $ok = (bool) ($cotizaciones['ok'] ?? false);
            $mensaje = 'Pipeline sync tras '.$etiqueta
                .': cotizaciones ('.($cotizaciones['mensaje'] ?? '').'); '
                .'vinculaciones omitidas (sin vinculación interna pendiente).';

            return [
                'ok' => $ok,
                'pendientes_ok' => $pendientesOk,
                'pendientes_fail' => $pendientesFail,
                'mensaje' => $mensaje,
            ];
        }

        $this->iniciarProcesoAcumulado(self::ACCION_VINCULO);
        $vinculaciones = $this->sincronizarPendientesPorTipo('vinculaciones', despertar: false);
        Log::info('Pipeline sync al par: vinculaciones', [
            'ok' => $vinculaciones['ok'],
            'pendientes_ok' => $vinculaciones['pendientes_ok'],
            'pendientes_fail' => $vinculaciones['pendientes_fail'],
        ]);

        $pendientesOk = (int) ($cotizaciones['pendientes_ok'] ?? 0) + (int) ($vinculaciones['pendientes_ok'] ?? 0);
        $pendientesFail = (int) ($cotizaciones['pendientes_fail'] ?? 0) + (int) ($vinculaciones['pendientes_fail'] ?? 0);
        $ok = (bool) ($cotizaciones['ok'] ?? false) && (bool) ($vinculaciones['ok'] ?? false);

        $mensaje = 'Pipeline sync tras '.$etiqueta
            .': cotizaciones ('.($cotizaciones['mensaje'] ?? '').'); '
            .'vinculaciones ('.($vinculaciones['mensaje'] ?? '').').';

        return [
            'ok' => $ok,
            'pendientes_ok' => $pendientesOk,
            'pendientes_fail' => $pendientesFail,
            'mensaje' => $mensaje,
        ];
    }

    /**
     * Aplica recepción remota. Idempotente. No vuelve a relay.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{ok: bool, recibidos: int}
     */
    public function recibir(array $items): array
    {
        $items = $this->normalizarItems($items);
        $recibidos = 0;

        foreach ($items as $item) {
            $codigo = strtoupper(trim((string) ($item['codigo'] ?? '')));
            if ($codigo === '') {
                continue;
            }

            // Zona fuera del área de operación (ej. Isla de Pascua): no registrar.
            if (CompraAgilRegionScope::debeExcluirResumen($item)) {
                continue;
            }

            if (OportunidadTomada::query()->where('codigo', $codigo)->exists()) {
                continue;
            }

            $dia = $this->fechaBusquedaItem($item);
            $palabras = array_values(array_unique(array_filter(array_map(
                static fn ($p) => trim((string) $p),
                is_array($item['palabras_coinciden'] ?? null) ? $item['palabras_coinciden'] : [],
            ))));

            $existente = OportunidadEncontrada::query()
                ->where('codigo', $codigo)
                ->whereDate('fecha_busqueda', $dia)
                ->orderBy('id')
                ->first();

            // Ya hay fila para este código y fecha: no marcar vínculo (evita el unique).
            if ($existente !== null && (bool) ($item['vinculo_completo'] ?? false)) {
                $recibidos++;
                continue;
            }

            $attrs = $this->atributosDesdeItem($item, $dia, $palabras);

            if ($existente !== null) {
                $prev = is_array($existente->palabras_coinciden) ? $existente->palabras_coinciden : [];
                $attrs['palabras_coinciden'] = array_values(array_unique(array_merge($prev, $palabras)));
                if (($attrs['cantidad_productos'] ?? null) === null && $existente->cantidad_productos !== null) {
                    unset($attrs['cantidad_productos']);
                }
                // No pisar una vinculación ya procesada con un sync de cotización sin vínculo.
                if (
                    array_key_exists('vinculo_completo', $attrs)
                    && ! (bool) $attrs['vinculo_completo']
                    && (bool) $existente->vinculo_completo
                ) {
                    unset(
                        $attrs['vinculo_completo'],
                        $attrs['productos_vinculados'],
                        $attrs['porcentaje_vinculo'],
                        $attrs['vinculo_preview_json'],
                        $attrs['vinculo_at'],
                        $attrs['vinculo_error'],
                    );
                }
                // Si llega estado de vínculo sin preview, conservar el detalle local.
                if (
                    array_key_exists('vinculo_preview_json', $attrs)
                    && $attrs['vinculo_preview_json'] === null
                    && is_array($existente->vinculo_preview_json)
                ) {
                    unset($attrs['vinculo_preview_json']);
                }
                $existente->fill($attrs);
                $existente->save();
            } else {
                try {
                    OportunidadEncontrada::query()->create($attrs);
                } catch (QueryException $e) {
                    if (! $this->esViolacionUnicaCodigoFecha($e)) {
                        throw $e;
                    }
                    if ((bool) ($attrs['vinculo_completo'] ?? false)) {
                        $recibidos++;
                        continue;
                    }
                    $existente = OportunidadEncontrada::query()
                        ->where('codigo', $codigo)
                        ->whereDate('fecha_busqueda', $dia)
                        ->orderBy('id')
                        ->first();
                    if ($existente === null) {
                        throw $e;
                    }
                    $existente->fill($attrs);
                    $existente->save();
                }
            }

            $recibidos++;
        }

        return ['ok' => true, 'recibidos' => $recibidos];
    }

    private function esViolacionUnicaCodigoFecha(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        $msg = $e->getMessage();

        return $sqlState === '23505'
            || str_contains($msg, 'oportunidad_encontradas_codigo_fecha_busqueda_unique')
            || str_contains($msg, 'UNIQUE constraint failed');
    }

    /**
     * Reserva exclusiva del código CA en este sitio (oportunidad_tomadas).
     * No replica al sitio par: importar/cotizar aquí no oculta la oportunidad allá.
     */
    public function reservarExclusivo(string $codigo, ?string $usuario = null): void
    {
        $codigo = $this->normalizarCodigo($codigo);
        if ($codigo === '') {
            return;
        }

        $sistema = (string) config('cotiz.sistema', config('app.name'));
        $usuarioNorm = $usuario !== null ? trim($usuario) : '';

        if ($this->codigoTomadoPorNotaLocal($codigo)) {
            throw new RuntimeException(
                'La cotización «'.$codigo.'» ya está tomada en este sitio.'
            );
        }

        $existente = OportunidadTomada::query()->where('codigo', $codigo)->first();

        if ($existente !== null) {
            $sistemaExistente = trim((string) ($existente->sistema ?? ''));
            if ($sistemaExistente !== '' && strcasecmp($sistemaExistente, $sistema) !== 0) {
                throw new RuntimeException(
                    'La cotización «'.$codigo.'» ya fue tomada'
                    .($sistemaExistente !== '' ? ' en '.$sistemaExistente : '').'.'
                );
            }

            $existente->fill([
                'sistema' => $sistema,
                'usuario' => $usuarioNorm !== '' ? $usuarioNorm : $existente->usuario,
                'tomada_at' => now(),
            ]);
            $existente->save();
        } else {
            try {
                OportunidadTomada::query()->create([
                    'codigo' => $codigo,
                    'sistema' => $sistema,
                    'usuario' => $usuarioNorm !== '' ? $usuarioNorm : null,
                    'tomada_at' => now(),
                ]);
            } catch (QueryException) {
                throw new RuntimeException(
                    'La cotización «'.$codigo.'» ya está tomada.'
                );
            }
        }
    }

    /**
     * Reserva remota atómica. Idempotente solo si el origen es el mismo sistema.
     *
     * @return array{ok: bool, codigo: string, created: bool}
     */
    public function recibirTomada(string $codigo, ?string $usuario = null, ?string $sistema = null): array
    {
        $codigo = $this->normalizarCodigo($codigo);
        if ($codigo === '') {
            throw new RuntimeException('codigo inválido');
        }

        $origen = trim((string) ($sistema ?? ''));
        $usuarioNorm = $usuario !== null ? trim($usuario) : '';

        if ($this->codigoTomadoPorNotaLocal($codigo)) {
            throw new RuntimeException(
                'La cotización «'.$codigo.'» ya existe en este sitio.'
            );
        }

        $existente = OportunidadTomada::query()->where('codigo', $codigo)->first();
        if ($existente !== null) {
            $sistemaExistente = trim((string) ($existente->sistema ?? ''));
            if (
                $origen !== ''
                && $sistemaExistente !== ''
                && strcasecmp($sistemaExistente, $origen) === 0
            ) {
                return ['ok' => true, 'codigo' => $codigo, 'created' => false];
            }

            throw new RuntimeException(
                'La cotización «'.$codigo.'» ya fue tomada'
                .($sistemaExistente !== '' ? ' en '.$sistemaExistente : '').'.'
            );
        }

        try {
            OportunidadTomada::query()->create([
                'codigo' => $codigo,
                'sistema' => $origen !== '' ? $origen : null,
                'usuario' => $usuarioNorm !== '' ? $usuarioNorm : null,
                'tomada_at' => now(),
            ]);
        } catch (QueryException) {
            throw new RuntimeException(
                'La cotización «'.$codigo.'» ya está tomada.'
            );
        }

        return ['ok' => true, 'codigo' => $codigo, 'created' => true];
    }

    /**
     * Borra la oportunidad local y replica la eliminación al sitio par.
     * Si el par no responde, encola pendiente (accion=eliminar).
     *
     * @return array{ok: bool, codigo: string, existia: bool, replicado: bool, pendiente_sync: bool}
     */
    public function eliminarYReplicar(string $codigo): array
    {
        $codigo = $this->normalizarCodigo($codigo);
        if ($codigo === '') {
            throw new RuntimeException('codigo inválido');
        }

        $existia = OportunidadEncontrada::query()->where('codigo', $codigo)->exists();
        $this->borrarLocalPorCodigo($codigo);
        $this->purgarPendientesGrabaVinculoDeCodigo($codigo);

        $replicado = false;
        $pendienteSync = false;

        if ($this->urlDestino() === '') {
            return [
                'ok' => true,
                'codigo' => $codigo,
                'existia' => $existia,
                'replicado' => false,
                'pendiente_sync' => false,
            ];
        }

        try {
            $this->enviarEliminar($codigo, true);
            $replicado = true;
        } catch (\Throwable $e) {
            $pendienteSync = true;
            Log::warning('Sync eliminación oportunidad al par falló (queda pendiente)', [
                'codigo' => $codigo,
                'error' => $e->getMessage(),
            ]);
        }

        return [
            'ok' => true,
            'codigo' => $codigo,
            'existia' => $existia,
            'replicado' => $replicado,
            'pendiente_sync' => $pendienteSync,
        ];
    }

    /**
     * Eliminación remota idempotente (API del par).
     *
     * @return array{ok: bool, codigo: string, eliminados: int}
     */
    public function recibirEliminacion(string $codigo): array
    {
        $codigo = $this->normalizarCodigo($codigo);
        if ($codigo === '') {
            throw new RuntimeException('codigo inválido');
        }

        $eliminados = $this->borrarLocalPorCodigo($codigo);

        return ['ok' => true, 'codigo' => $codigo, 'eliminados' => $eliminados];
    }

    /**
     * Resumen de sync al par (solo útil en sitio ANALISIS_ADMIN).
     *
     * @return array{
     *   habilitado: bool,
     *   peer: string,
     *   url_configurada: bool,
     *   cotizaciones: array<string, mixed>,
     *   vinculaciones: array<string, mixed>
     * }
     */
    public function resumenSyncPar(): array
    {
        $habilitado = (bool) config('cotiz.mercadopublico.analisis_admin_habilitado', false);
        $destino = $this->urlDestino();
        $peer = $destino !== '' ? $this->nombreInstanciaPar($destino) : CotizInstanciaPar::nombrePar();

        return [
            'habilitado' => $habilitado,
            'peer' => $peer,
            'url_configurada' => $destino !== '',
            'cotizaciones' => $this->resumenColaSync(self::ACCION_GRABA),
            'vinculaciones' => $this->resumenColaSync(self::ACCION_VINCULO) + [
                'locales_procesadas' => $this->contarVinculosLocalesProcesados(),
                'locales_con_preview' => $this->contarVinculosLocalesConPreview(),
                'locales_sin_preview' => $this->contarVinculosLocalesSinPreview(),
                'locales_sync_ok' => $this->contarVinculosSyncPar(true),
                'locales_sync_error' => $this->contarVinculosSyncParError(),
                'locales_sync_omitidos' => $this->contarVinculosSyncParOmitidos(),
                'locales_sync_pendientes' => $this->contarVinculosSyncParPendientes(),
            ],
        ];
    }

    /**
     * Reintenta solo pendientes de cotizaciones (graba) o de vinculaciones (vinculo).
     *
     * @param  self::ACCION_GRABA|self::ACCION_VINCULO|'all'  $tipo
     * @return array{ok: bool, pendientes_ok: int, pendientes_fail: int, mensaje: string, sync_par: array<string, mixed>}
     */
    public function sincronizarPendientesPorTipo(string $tipo = 'all', bool $despertar = true): array
    {
        $tipo = strtolower(trim($tipo));
        if (! in_array($tipo, ['all', self::ACCION_GRABA, 'cotizaciones', self::ACCION_VINCULO, 'vinculaciones'], true)) {
            throw new RuntimeException('Tipo de sync inválido. Use cotizaciones, vinculaciones o all.');
        }

        if ($tipo === 'cotizaciones') {
            $tipo = self::ACCION_GRABA;
        } elseif ($tipo === 'vinculaciones') {
            $tipo = self::ACCION_VINCULO;
        }

        if ($this->urlDestino() === '') {
            return [
                'ok' => false,
                'pendientes_ok' => 0,
                'pendientes_fail' => 0,
                'mensaje' => 'Sin URL del sitio par configurada.',
                'sync_par' => $this->resumenSyncPar(),
            ];
        }

        if ($despertar) {
            $this->esperarSitioParDespierto();
        }

        $inicioCorrida = now()->toIso8601String();
        $pendientesOk = 0;
        $pendientesFail = 0;
        $stats = $this->nuevoAcumuladoProcesoPorCola();

        $pendientes = OportunidadEncontradaSyncPendiente::query()
            ->orderBy('id')
            ->get()
            ->filter(function (OportunidadEncontradaSyncPendiente $pendiente) use ($tipo) {
                if ($tipo === 'all') {
                    return in_array($this->colaAccionDesdePendiente($pendiente), [self::ACCION_GRABA, self::ACCION_VINCULO], true)
                        || $pendiente->accion === self::ACCION_TOMADA
                        || $pendiente->accion === self::ACCION_ELIMINAR;
                }

                return $this->colaAccionDesdePendiente($pendiente) === $tipo;
            });

        foreach ($pendientes as $pendiente) {
            $payload = is_array($pendiente->payload) ? $pendiente->payload : [];
            $colaPend = $this->colaAccionDesdePendiente($pendiente);
            $codigosPend = $this->codigosDePayload($payload);
            try {
                if ($pendiente->accion === self::ACCION_TOMADA) {
                    $this->enviarTomada(
                        (string) ($payload['codigo'] ?? ''),
                        (string) ($payload['usuario'] ?? ''),
                        (string) ($payload['sistema'] ?? ''),
                        false,
                    );
                } elseif ($pendiente->accion === self::ACCION_ELIMINAR) {
                    $this->enviarEliminar(
                        (string) ($payload['codigo'] ?? ''),
                        false,
                    );
                } else {
                    $items = $this->normalizarItems($payload);
                    $colaAccion = $this->colaAccionDesdePendiente($pendiente);
                    $this->enviar($items, false, $colaAccion);
                    $this->registrarUltimoOk($colaAccion, count($items));
                }
                $pendiente->delete();
                $pendientesOk++;
                $this->acumularProcesoOk($stats, $colaPend, $codigosPend);
            } catch (\Throwable $e) {
                $pendiente->intentos = (int) $pendiente->intentos + 1;
                $pendiente->ultimo_error = mb_substr($e->getMessage(), 0, 1000);
                $pendiente->save();
                $pendientesFail++;
                $this->acumularProcesoFail($stats, $colaPend, $e->getMessage());
            }
        }

        $peer = $this->nombreInstanciaPar($this->urlDestino());
        $ok = $pendientesFail === 0;
        $etiqueta = $tipo === self::ACCION_VINCULO
            ? 'vinculaciones'
            : ($tipo === self::ACCION_GRABA ? 'cotizaciones' : 'sync');

        $reenviados = 0;
        $reenvioFail = 0;
        if ($ok && ($tipo === self::ACCION_VINCULO || $tipo === 'all')) {
            $reenvio = $this->reenviarVinculosLocalesAlPar(despertar: false);
            $reenviados = (int) ($reenvio['enviados'] ?? 0);
            $reenvioFail = (int) ($reenvio['fallidos'] ?? 0);
            if ($reenvioFail > 0) {
                $ok = false;
            }
            $stats[self::ACCION_VINCULO]['ok'] += $reenviados;
            $stats[self::ACCION_VINCULO]['fail'] += $reenvioFail;
        }

        $partes = [];
        if ($pendientesOk > 0 || $pendientesFail > 0) {
            $partes[] = 'cola: '.$pendientesOk.' ok'
                .($pendientesFail > 0 ? ', '.$pendientesFail.' fallos' : '');
        } else {
            $partes[] = 'cola vacía';
        }
        if ($tipo === self::ACCION_VINCULO || $tipo === 'all') {
            if ($reenviados > 0) {
                $partes[] = 'reenviadas '.$reenviados.' vinculaciones locales';
            } elseif ($pendientesOk === 0) {
                $locales = $this->contarVinculosLocalesProcesados();
                $partes[] = $locales > 0
                    ? 'no se pudo reenviar ('.$locales.' locales procesadas)'
                    : 'no hay vinculaciones locales procesadas para reenviar';
            }
        }
        if ($reenvioFail > 0) {
            $partes[] = $reenvioFail.' fallos al reenviar';
        }

        $colasARegistrar = $tipo === 'all'
            ? [self::ACCION_GRABA, self::ACCION_VINCULO]
            : [$tipo];
        $this->registrarUltimoProcesoDesdeStats($stats, $colasARegistrar, $inicioCorrida);

        return [
            'ok' => $ok,
            'pendientes_ok' => $pendientesOk + $reenviados,
            'pendientes_fail' => $pendientesFail + $reenvioFail,
            'mensaje' => ($ok ? 'Sync '.$etiqueta.' con '.$peer.' OK' : 'Sync '.$etiqueta.' con '.$peer.' parcial')
                .' ('.implode('; ', $partes).').',
            'sync_par' => $this->resumenSyncPar(),
        ];
    }

    /**
     * Reenvía al par las oportunidades locales ya vinculadas (aunque la cola esté vacía).
     *
     * @return array{enviados: int, fallidos: int, locales: int}
     */
    public function reenviarVinculosLocalesAlPar(bool $despertar = true): array
    {
        if ($this->urlDestino() === '') {
            return ['enviados' => 0, 'fallidos' => 0, 'omitidos' => 0, 'locales' => 0];
        }

        if ($despertar) {
            $this->esperarSitioParDespierto();
        }

        $omitidos = $this->marcarVinculosLocalesSinPreviewOmitidos();

        $rows = $this->queryVinculosLocalesConPreview()
            ->limit(400)
            ->get();

        if ($rows->isEmpty()) {
            return [
                'enviados' => 0,
                'fallidos' => 0,
                'omitidos' => $omitidos,
                'locales' => $this->contarVinculosLocalesProcesados(),
            ];
        }

        $enviados = 0;
        $fallidos = 0;
        $chunk = [];
        $pausaMs = (int) config('cotiz.api_oportunidad_encontrada.sync_pausa_lote_ms', 1000);
        $primerLote = true;
        $flush = function () use (&$chunk, &$enviados, &$fallidos, &$primerLote, $pausaMs): void {
            if ($chunk === []) {
                return;
            }
            // Pausa entre lotes (no antes del primero) para no gatillar rate limit (429) del par.
            if (! $primerLote && $pausaMs > 0) {
                usleep($pausaMs * 1000);
            }
            $primerLote = false;
            try {
                $this->enviar($chunk, true, self::ACCION_VINCULO);
                $this->registrarUltimoOk(self::ACCION_VINCULO, count($chunk));
                $enviados += count($chunk);
            } catch (\Throwable $e) {
                Log::warning('Reenvío de vinculaciones locales al par falló', [
                    'count' => count($chunk),
                    'error' => $e->getMessage(),
                ]);
                $fallidos += count($chunk);
            }
            $chunk = [];
        };

        foreach ($rows as $row) {
            $chunk[] = $row->toResumenConPreviewVinculo() + [
                'fecha_busqueda' => $row->fecha_busqueda instanceof Carbon
                    ? $row->fecha_busqueda->toDateString()
                    : (string) $row->fecha_busqueda,
            ];
            // Preview de productos puede ser pesado: lotes chicos.
            if (count($chunk) >= 5) {
                $flush();
            }
        }
        $flush();

        return [
            'enviados' => $enviados,
            'fallidos' => $fallidos,
            'omitidos' => $omitidos,
            'locales' => $rows->count() + $omitidos,
        ];
    }

    public function contarVinculosLocalesProcesados(): int
    {
        return (int) $this->queryVinculosLocalesBase()->count();
    }

    public function contarVinculosLocalesConPreview(): int
    {
        return (int) $this->queryVinculosLocalesConPreview()->count();
    }

    public function contarVinculosLocalesSinPreview(): int
    {
        return (int) $this->queryVinculosLocalesSinPreview()->count();
    }

    public function contarVinculosSyncPar(?bool $ok): int
    {
        $q = $this->queryVinculosLocalesBase();
        if ($ok === true) {
            $q->whereRaw('sync_par_ok IS TRUE');
        } elseif ($ok === false) {
            $q->whereRaw('sync_par_ok IS FALSE');
        }

        return (int) $q->count();
    }

    public function contarVinculosSyncParOmitidos(): int
    {
        return (int) $this->queryVinculosLocalesBase()
            ->whereRaw('sync_par_ok IS FALSE')
            ->where(function ($q) {
                $q->where('sync_par_error', 'like', '%Sin preview%')
                    ->orWhere('sync_par_error', 'like', '%omitid%');
            })
            ->count();
    }

    public function contarVinculosSyncParError(): int
    {
        return max(0, $this->contarVinculosSyncPar(false) - $this->contarVinculosSyncParOmitidos());
    }

    public function contarVinculosSyncParPendientes(): int
    {
        return (int) $this->queryVinculosLocalesConPreview()
            ->where(function ($q) {
                $q->whereNull('sync_par_ok')
                    ->orWhereRaw('sync_par_ok IS FALSE');
            })
            // Los omitidos sin preview no entran en conPreview; errores de envío sí cuentan como pendientes de reintento.
            ->where(function ($q) {
                $q->whereNull('sync_par_error')
                    ->orWhere(function ($q2) {
                        $q2->where('sync_par_error', 'not like', '%Sin preview%')
                            ->where('sync_par_error', 'not like', '%omitid%');
                    });
            })
            ->count();
    }

    /**
     * Marca como omitidas las vinculaciones locales sin preview (no replicables como procesadas).
     */
    public function marcarVinculosLocalesSinPreviewOmitidos(): int
    {
        $rows = $this->queryVinculosLocalesSinPreview()->limit(2000)->get();
        $msg = 'Sin preview de productos; no se puede replicar al par como vinculación procesada.';
        foreach ($rows as $row) {
            $this->marcarSyncParFila($row, false, $msg);
        }

        return $rows->count();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\OportunidadEncontrada>
     */
    private function queryVinculosLocalesBase()
    {
        return OportunidadEncontrada::query()
            ->whereRaw('vinculo_completo IS TRUE')
            ->where(function ($q) {
                $q->whereNull('fecha_cierre')
                    ->orWhere('fecha_cierre', '>=', now());
            });
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\OportunidadEncontrada>
     */
    private function queryVinculosLocalesConPreview()
    {
        return $this->queryVinculosLocalesBase()
            ->whereNotNull('vinculo_preview_json')
            ->orderByDesc('fecha_busqueda')
            ->orderBy('id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\OportunidadEncontrada>
     */
    private function queryVinculosLocalesSinPreview()
    {
        return $this->queryVinculosLocalesBase()
            ->whereNull('vinculo_preview_json')
            ->orderByDesc('fecha_busqueda')
            ->orderBy('id');
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  bool  $encolarSiFalla
     * @param  self::ACCION_GRABA|self::ACCION_VINCULO  $colaAccion
     */
    private function enviar(array $items, bool $encolarSiFalla, string $colaAccion = self::ACCION_GRABA): void
    {
        $destino = $this->urlDestino();
        if ($destino === '') {
            throw new RuntimeException(
                'No hay URL del sitio par para oportunidades. Configure COTIZ_API_USUARIO_URL '
                .'(o COTIZ_API_OPORTUNIDAD_ENCONTRADA_URL) apuntando a la otra instancia.'
            );
        }

        $userAuth = (string) config('cotiz.api_nota.user', '');
        $passwordAuth = (string) config('cotiz.api_nota.password', '');
        if ($userAuth === '' || $passwordAuth === '') {
            throw new RuntimeException(
                'Faltan COTIZ_API_NOTA_USER o COTIZ_API_NOTA_PASSWORD (Basic Auth compartida con la otra instancia).'
            );
        }

        $peer = $this->nombreInstanciaPar($destino);
        $colaAccion = $this->normalizarColaAccion($colaAccion);

        $payload = [
            'accion' => self::ACCION_GRABA,
            'replicacion' => true,
            'origen_sistema' => (string) config('cotiz.sistema', config('app.name')),
            'items' => $items,
        ];

        $maxReintentos429 = (int) config('cotiz.api_oportunidad_encontrada.sync_reintentos_429', 3);
        $intento429 = 0;
        $response = null;
        while (true) {
            try {
                $response = Http::timeout(45)
                    ->asJson()
                    ->withBasicAuth($userAuth, $passwordAuth)
                    ->post($destino, $payload);
            } catch (\Throwable $e) {
                $mensaje = 'No se pudo conectar con '.$peer.' ('.$destino.'): '.$e->getMessage();
                if ($colaAccion === self::ACCION_VINCULO) {
                    $this->marcarSyncParItems($items, false, $mensaje);
                }
                if ($encolarSiFalla) {
                    $this->encolarPendiente($items, $mensaje, $colaAccion);
                }
                throw new RuntimeException($mensaje);
            }

            // 429 (rate limit): esperar (respetando Retry-After) y reintentar el mismo lote.
            if ($response->status() === 429 && $intento429 < $maxReintentos429) {
                $espera = $this->esperaBackoff429($response, $intento429);
                Log::info('Sync oportunidades: '.$peer.' respondió 429, reintentando lote', [
                    'intento' => $intento429 + 1,
                    'espera_seg' => $espera,
                    'count' => count($items),
                ]);
                if ($espera > 0) {
                    sleep($espera);
                }
                $intento429++;

                continue;
            }

            break;
        }

        if (! $response->successful()) {
            $mensaje = $this->mensajeErrorHttp($response, $destino, $peer);
            if ($colaAccion === self::ACCION_VINCULO) {
                $this->marcarSyncParItems($items, false, $mensaje);
            }
            if ($encolarSiFalla) {
                $this->encolarPendiente($items, $mensaje, $colaAccion);
            }
            throw new RuntimeException($mensaje);
        }

        $data = $response->json();
        if (! is_array($data) || ($data['resultado'] ?? '') !== 'OK') {
            $detalle = is_array($data) ? trim((string) ($data['mensaje'] ?? '')) : '';
            $mensaje = $detalle !== ''
                ? $peer.': '.$detalle
                : 'Respuesta inválida de '.$peer.'.';
            if ($colaAccion === self::ACCION_VINCULO) {
                $this->marcarSyncParItems($items, false, $mensaje);
            }
            if ($encolarSiFalla) {
                $this->encolarPendiente($items, $mensaje, $colaAccion);
            }
            throw new RuntimeException($mensaje);
        }

        if ($colaAccion === self::ACCION_VINCULO) {
            $this->marcarSyncParItems($items, true, null);
        }
    }

    private function enviarTomada(
        string $codigo,
        string $usuario,
        string $sistema,
        bool $encolarSiFalla,
    ): void {
        $codigo = $this->normalizarCodigo($codigo);
        $destino = $this->urlDestino();
        if ($codigo === '' || $destino === '') {
            return;
        }

        $userAuth = (string) config('cotiz.api_nota.user', '');
        $passwordAuth = (string) config('cotiz.api_nota.password', '');
        if ($userAuth === '' || $passwordAuth === '') {
            throw new RuntimeException(
                'Faltan COTIZ_API_NOTA_USER o COTIZ_API_NOTA_PASSWORD (Basic Auth compartida con la otra instancia).'
            );
        }

        $payload = [
            'accion' => 'tomada',
            'replicacion' => true,
            'origen_sistema' => $sistema,
            'codigo' => $codigo,
            'usuario' => $usuario,
        ];

        try {
            $response = Http::timeout(30)
                ->asJson()
                ->withBasicAuth($userAuth, $passwordAuth)
                ->post($destino, $payload);
        } catch (\Throwable $e) {
            $mensaje = 'No se pudo reservar en el sitio par ('.$codigo.'): '.$e->getMessage();
            if ($encolarSiFalla) {
                $this->encolarTomada($payload, $mensaje);
            }
            throw new RuntimeException($mensaje);
        }

        if (! $response->successful()) {
            $data = $response->json();
            $detalle = is_array($data) ? trim((string) ($data['mensaje'] ?? '')) : '';
            $mensaje = $detalle !== ''
                ? $detalle
                : $this->mensajeErrorHttp(
                    $response,
                    $destino,
                    $this->nombreInstanciaPar($destino),
                );
            if ($encolarSiFalla) {
                $this->encolarTomada($payload, $mensaje);
            }
            throw new RuntimeException($mensaje);
        }

        $data = $response->json();
        if (! is_array($data) || ($data['resultado'] ?? '') !== 'OK') {
            $mensaje = is_array($data)
                ? trim((string) ($data['mensaje'] ?? 'Respuesta inválida del sitio par.'))
                : 'Respuesta inválida del sitio par.';
            if ($encolarSiFalla) {
                $this->encolarTomada($payload, $mensaje);
            }
            throw new RuntimeException($mensaje);
        }
    }

    private function enviarEliminar(string $codigo, bool $encolarSiFalla): void
    {
        $codigo = $this->normalizarCodigo($codigo);
        $destino = $this->urlDestino();
        if ($codigo === '' || $destino === '') {
            return;
        }

        $userAuth = (string) config('cotiz.api_nota.user', '');
        $passwordAuth = (string) config('cotiz.api_nota.password', '');
        if ($userAuth === '' || $passwordAuth === '') {
            throw new RuntimeException(
                'Faltan COTIZ_API_NOTA_USER o COTIZ_API_NOTA_PASSWORD (Basic Auth compartida con la otra instancia).'
            );
        }

        $payload = [
            'accion' => self::ACCION_ELIMINAR,
            'replicacion' => true,
            'origen_sistema' => (string) config('cotiz.sistema', config('app.name')),
            'codigo' => $codigo,
        ];

        try {
            $response = Http::timeout(30)
                ->asJson()
                ->withBasicAuth($userAuth, $passwordAuth)
                ->post($destino, $payload);
        } catch (\Throwable $e) {
            $mensaje = 'No se pudo eliminar en el sitio par ('.$codigo.'): '.$e->getMessage();
            if ($encolarSiFalla) {
                $this->encolarEliminar($payload, $mensaje);
            }
            throw new RuntimeException($mensaje);
        }

        if (! $response->successful()) {
            $data = $response->json();
            $detalle = is_array($data) ? trim((string) ($data['mensaje'] ?? '')) : '';
            $mensaje = $detalle !== ''
                ? $detalle
                : $this->mensajeErrorHttp(
                    $response,
                    $destino,
                    $this->nombreInstanciaPar($destino),
                );
            if ($encolarSiFalla) {
                $this->encolarEliminar($payload, $mensaje);
            }
            throw new RuntimeException($mensaje);
        }

        $data = $response->json();
        if (! is_array($data) || ($data['resultado'] ?? '') !== 'OK') {
            $mensaje = is_array($data)
                ? trim((string) ($data['mensaje'] ?? 'Respuesta inválida del sitio par.'))
                : 'Respuesta inválida del sitio par.';
            if ($encolarSiFalla) {
                $this->encolarEliminar($payload, $mensaje);
            }
            throw new RuntimeException($mensaje);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  self::ACCION_GRABA|self::ACCION_VINCULO  $colaAccion
     */
    public function encolarPendiente(array $items, ?string $error = null, string $colaAccion = self::ACCION_GRABA): void
    {
        $items = $this->normalizarItems($items);
        if ($items === []) {
            return;
        }

        OportunidadEncontradaSyncPendiente::query()->create([
            'accion' => $this->normalizarColaAccion($colaAccion),
            'payload' => $items,
            'intentos' => 0,
            'ultimo_error' => $error !== null ? mb_substr($error, 0, 1000) : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function encolarTomada(array $payload, ?string $error = null): void
    {
        $codigo = $this->normalizarCodigo((string) ($payload['codigo'] ?? ''));
        if ($codigo === '') {
            return;
        }

        $payload['codigo'] = $codigo;
        OportunidadEncontradaSyncPendiente::query()->create([
            'accion' => self::ACCION_TOMADA,
            'payload' => $payload,
            'intentos' => 0,
            'ultimo_error' => $error !== null ? mb_substr($error, 0, 1000) : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function encolarEliminar(array $payload, ?string $error = null): void
    {
        $codigo = $this->normalizarCodigo((string) ($payload['codigo'] ?? ''));
        if ($codigo === '') {
            return;
        }

        $payload['codigo'] = $codigo;
        OportunidadEncontradaSyncPendiente::query()->create([
            'accion' => self::ACCION_ELIMINAR,
            'payload' => $payload,
            'intentos' => 0,
            'ultimo_error' => $error !== null ? mb_substr($error, 0, 1000) : null,
        ]);
    }

    /**
     * @return int Filas de oportunidad_encontradas borradas
     */
    private function borrarLocalPorCodigo(string $codigo): int
    {
        $codigo = $this->normalizarCodigo($codigo);
        if ($codigo === '') {
            return 0;
        }

        OportunidadVisita::query()->where('codigo', $codigo)->delete();
        OportunidadCotizarIa::query()->where('codigo', $codigo)->delete();

        return (int) OportunidadEncontrada::query()->where('codigo', $codigo)->delete();
    }

    /**
     * Quita el código de pendientes graba/vinculo para que un reintento no lo recree en el par.
     */
    private function purgarPendientesGrabaVinculoDeCodigo(string $codigo): void
    {
        $codigo = $this->normalizarCodigo($codigo);
        if ($codigo === '') {
            return;
        }

        $pendientes = OportunidadEncontradaSyncPendiente::query()
            ->orderBy('id')
            ->get();

        foreach ($pendientes as $pendiente) {
            $accion = strtolower(trim((string) ($pendiente->accion ?? '')));
            if ($accion === self::ACCION_TOMADA || $accion === self::ACCION_ELIMINAR) {
                continue;
            }

            $payload = is_array($pendiente->payload) ? $pendiente->payload : [];
            $items = $this->normalizarItems($payload);
            if ($items === []) {
                continue;
            }

            $filtrados = array_values(array_filter(
                $items,
                fn (array $item) => strtoupper(trim((string) ($item['codigo'] ?? ''))) !== $codigo,
            ));

            if (count($filtrados) === count($items)) {
                continue;
            }

            if ($filtrados === []) {
                $pendiente->delete();
            } else {
                $pendiente->payload = $filtrados;
                $pendiente->save();
            }
        }
    }

    /**
     * @return array{
     *   pendientes: int,
     *   codigos: list<string>,
     *   ultimo_error: string|null,
     *   ultimo_ok_at: string|null,
     *   ultimo_ok_count: int|null,
     *   ultimo_proceso: array{at: string, ok: bool, procesados: int, fallos: int, codigos: list<string>, ultimo_error: string|null, mensaje: string|null, en_progreso?: bool, inicio?: string|null, fin?: string|null, duracion_segundos?: int|null, duracion_texto?: string|null}|null,
     *   lotes: list<array{
     *     id: int,
     *     intentos: int,
     *     ultimo_error: string|null,
     *     created_at: string|null,
     *     updated_at: string|null,
     *     codigos: list<string>,
     *     items: int
     *   }>
     * }
     */
    private function resumenColaSync(string $colaAccion): array
    {
        $colaAccion = $this->normalizarColaAccion($colaAccion);
        $pendientes = OportunidadEncontradaSyncPendiente::query()
            ->orderBy('id')
            ->get()
            ->filter(fn (OportunidadEncontradaSyncPendiente $p) => $this->colaAccionDesdePendiente($p) === $colaAccion)
            ->values();

        $codigos = [];
        $ultimoError = null;
        $lotes = [];
        foreach ($pendientes as $pendiente) {
            $payload = is_array($pendiente->payload) ? $pendiente->payload : [];
            $items = $this->normalizarItems($payload);
            $codigosLote = [];
            foreach ($items as $item) {
                $codigo = strtoupper(trim((string) ($item['codigo'] ?? '')));
                if ($codigo === '') {
                    continue;
                }
                if (! in_array($codigo, $codigos, true)) {
                    $codigos[] = $codigo;
                }
                if (! in_array($codigo, $codigosLote, true)) {
                    $codigosLote[] = $codigo;
                }
            }
            $err = trim((string) ($pendiente->ultimo_error ?? ''));
            if ($err !== '') {
                $ultimoError = $err;
            }
            $lotes[] = [
                'id' => (int) $pendiente->id,
                'intentos' => (int) $pendiente->intentos,
                'ultimo_error' => $err !== '' ? $err : null,
                'created_at' => $pendiente->created_at?->toIso8601String(),
                'updated_at' => $pendiente->updated_at?->toIso8601String(),
                'codigos' => $codigosLote,
                'items' => count($items),
            ];
        }

        $ultimoOk = Cache::get(self::CACHE_ULTIMO_OK_PREFIX.$colaAccion);
        $ultimoProceso = Cache::get(self::CACHE_ULTIMO_PROCESO_PREFIX.$colaAccion);

        return [
            'pendientes' => $pendientes->count(),
            'codigos' => array_slice($codigos, 0, 40),
            'ultimo_error' => $ultimoError,
            'ultimo_ok_at' => is_array($ultimoOk) ? ($ultimoOk['at'] ?? null) : null,
            'ultimo_ok_count' => is_array($ultimoOk) && isset($ultimoOk['count'])
                ? (int) $ultimoOk['count']
                : null,
            'ultimo_proceso' => is_array($ultimoProceso)
                ? $this->enriquecerTiemposUltimoProceso($ultimoProceso)
                : null,
            'lotes' => $lotes,
        ];
    }

    private function colaAccionDesdePendiente(OportunidadEncontradaSyncPendiente $pendiente): string
    {
        $accion = strtolower(trim((string) ($pendiente->accion ?? '')));
        if ($accion === self::ACCION_VINCULO) {
            return self::ACCION_VINCULO;
        }
        if ($accion === self::ACCION_TOMADA || $accion === 'tomada') {
            return self::ACCION_TOMADA;
        }
        if ($accion === self::ACCION_ELIMINAR || $accion === 'eliminar') {
            return self::ACCION_ELIMINAR;
        }

        // Compat: pendientes viejos con accion=graba pero payload ya vinculado.
        $payload = is_array($pendiente->payload) ? $pendiente->payload : [];
        $items = $this->normalizarItems($payload);
        if ($items !== [] && $this->itemsSonVinculo($items)) {
            return self::ACCION_VINCULO;
        }

        return self::ACCION_GRABA;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function itemsSonVinculo(array $items): bool
    {
        if ($items === []) {
            return false;
        }

        foreach ($items as $item) {
            if (! (bool) ($item['vinculo_completo'] ?? false)) {
                return false;
            }
        }

        return true;
    }

    private function normalizarColaAccion(string $colaAccion): string
    {
        $colaAccion = strtolower(trim($colaAccion));

        return $colaAccion === self::ACCION_VINCULO
            ? self::ACCION_VINCULO
            : self::ACCION_GRABA;
    }

    private function registrarUltimoOk(string $colaAccion, int $count): void
    {
        $colaAccion = $this->normalizarColaAccion($colaAccion);
        Cache::put(self::CACHE_ULTIMO_OK_PREFIX.$colaAccion, [
            'at' => now()->toIso8601String(),
            'count' => max(0, $count),
        ], now()->addDays(7));
    }

    /**
     * @return array<string, array{ok: int, fail: int, codigos: list<string>, error: string|null}>
     */
    private function nuevoAcumuladoProcesoPorCola(): array
    {
        return [
            self::ACCION_GRABA => ['ok' => 0, 'fail' => 0, 'codigos' => [], 'error' => null],
            self::ACCION_VINCULO => ['ok' => 0, 'fail' => 0, 'codigos' => [], 'error' => null],
        ];
    }

    /**
     * @param  array<string, array{ok: int, fail: int, codigos: list<string>, error: string|null}>  $stats
     * @param  list<string>  $codigos
     */
    private function acumularProcesoOk(array &$stats, string $colaAccion, array $codigos): void
    {
        if (! isset($stats[$colaAccion])) {
            return;
        }
        $stats[$colaAccion]['ok']++;
        foreach ($codigos as $codigo) {
            if (! in_array($codigo, $stats[$colaAccion]['codigos'], true)) {
                $stats[$colaAccion]['codigos'][] = $codigo;
            }
        }
    }

    /**
     * @param  array<string, array{ok: int, fail: int, codigos: list<string>, error: string|null}>  $stats
     */
    private function acumularProcesoFail(array &$stats, string $colaAccion, string $error): void
    {
        if (! isset($stats[$colaAccion])) {
            return;
        }
        $stats[$colaAccion]['fail']++;
        $err = trim($error);
        if ($err !== '') {
            $stats[$colaAccion]['error'] = mb_substr($err, 0, 500);
        }
    }

    /**
     * @param  array<string, array{ok: int, fail: int, codigos: list<string>, error: string|null}>  $stats
     * @param  list<string>  $colas
     */
    private function registrarUltimoProcesoDesdeStats(array $stats, array $colas, ?string $inicioCorrida = null): void
    {
        foreach ($colas as $cola) {
            $cola = $this->normalizarColaAccion($cola);
            if (! isset($stats[$cola])) {
                continue;
            }
            $s = $stats[$cola];
            $procesados = (int) ($s['ok'] ?? 0);
            $fallos = (int) ($s['fail'] ?? 0);
            $ok = $fallos === 0;
            $mensaje = $procesados.' procesado(s)'
                .($fallos > 0 ? ', '.$fallos.' con error' : ' sin errores');
            $payload = [
                'ok' => $ok,
                'procesados' => $procesados,
                'fallos' => $fallos,
                'codigos' => is_array($s['codigos'] ?? null) ? $s['codigos'] : [],
                'ultimo_error' => $s['error'] ?? null,
                'mensaje' => $mensaje,
            ];
            if ($inicioCorrida !== null && $inicioCorrida !== '' && ($procesados > 0 || $fallos > 0)) {
                $payload['inicio'] = $inicioCorrida;
            }
            $this->registrarUltimoProceso($cola, $payload);
        }
    }

    /**
     * @param  array{ok?: bool, procesados?: int, fallos?: int, codigos?: list<string>, ultimo_error?: string|null, mensaje?: string|null, en_progreso?: bool, inicio?: string|null}  $datos
     */
    private function registrarUltimoProceso(string $colaAccion, array $datos): void
    {
        $colaAccion = $this->normalizarColaAccion($colaAccion);
        $codigos = is_array($datos['codigos'] ?? null) ? $datos['codigos'] : [];
        $codigos = array_slice(array_values(array_unique(array_filter(array_map(
            static fn ($c) => strtoupper(trim((string) $c)),
            $codigos,
        )))), 0, 60);
        $error = isset($datos['ultimo_error']) ? trim((string) $datos['ultimo_error']) : '';
        $mensaje = isset($datos['mensaje']) ? trim((string) $datos['mensaje']) : '';
        $ahora = now()->toIso8601String();
        $enProgreso = (bool) ($datos['en_progreso'] ?? false);
        $procesados = max(0, (int) ($datos['procesados'] ?? 0));
        $fallos = max(0, (int) ($datos['fallos'] ?? 0));

        $prev = Cache::get(self::CACHE_ULTIMO_PROCESO_PREFIX.$colaAccion);
        $prev = is_array($prev) ? $prev : [];
        $prevEnProgreso = (bool) ($prev['en_progreso'] ?? false);
        $inicioForzado = isset($datos['inicio']) ? trim((string) $datos['inicio']) : '';

        $cierreVacioSinCorridaPrevia = ! $enProgreso
            && $procesados === 0
            && $fallos === 0
            && ! $prevEnProgreso
            && $inicioForzado === ''
            && ! empty($prev['inicio']);

        if ($cierreVacioSinCorridaPrevia) {
            $inicio = (string) $prev['inicio'];
            $fin = isset($prev['fin']) && is_string($prev['fin']) && $prev['fin'] !== ''
                ? $prev['fin']
                : (isset($prev['at']) && is_string($prev['at']) ? $prev['at'] : $ahora);
        } elseif ($inicioForzado !== '') {
            $inicio = $inicioForzado;
            $fin = $enProgreso ? null : $ahora;
        } elseif ($enProgreso) {
            $inicio = $prevEnProgreso && ! empty($prev['inicio'])
                ? (string) $prev['inicio']
                : $ahora;
            $fin = null;
        } elseif ($prevEnProgreso && ! empty($prev['inicio'])) {
            $inicio = (string) $prev['inicio'];
            $fin = $ahora;
        } else {
            $inicio = ! empty($prev['inicio']) ? (string) $prev['inicio'] : $ahora;
            $fin = $ahora;
        }

        Cache::put(self::CACHE_ULTIMO_PROCESO_PREFIX.$colaAccion, [
            'at' => $ahora,
            'ok' => (bool) ($datos['ok'] ?? false),
            'procesados' => $procesados,
            'fallos' => $fallos,
            'codigos' => $codigos,
            'ultimo_error' => $error !== '' ? mb_substr($error, 0, 500) : null,
            'mensaje' => $mensaje !== '' ? mb_substr($mensaje, 0, 500) : null,
            'en_progreso' => $enProgreso,
            'inicio' => $inicio,
            'fin' => $fin,
        ], now()->addDays(30));
    }

    /**
     * Completa inicio/fin/duración para la UI (Inicio · Tiempo · Fin).
     *
     * @param  array<string, mixed>  $up
     * @return array<string, mixed>
     */
    private function enriquecerTiemposUltimoProceso(array $up): array
    {
        $enProgreso = (bool) ($up['en_progreso'] ?? false);
        $inicio = isset($up['inicio']) ? trim((string) $up['inicio']) : '';
        $fin = isset($up['fin']) ? trim((string) $up['fin']) : '';
        $at = isset($up['at']) ? trim((string) $up['at']) : '';

        if ($inicio === '' && $at !== '') {
            $inicio = $at;
        }
        if ($enProgreso) {
            $fin = '';
        } elseif ($fin === '') {
            $fin = $at !== '' ? $at : $inicio;
        }

        $hasta = $fin !== '' ? $fin : now()->toIso8601String();
        $segundos = null;
        if ($inicio !== '') {
            try {
                $segundos = max(0, (int) (Carbon::parse($hasta)->getTimestamp() - Carbon::parse($inicio)->getTimestamp()));
            } catch (\Throwable) {
                $segundos = null;
            }
        }

        $up['inicio'] = $inicio !== '' ? $inicio : null;
        $up['fin'] = $enProgreso ? null : ($fin !== '' ? $fin : null);
        $up['duracion_segundos'] = $segundos;
        $up['duracion_texto'] = $segundos !== null ? $this->formatearDuracionSegundosSync($segundos) : null;

        return $up;
    }

    private function formatearDuracionSegundosSync(int $segundos): string
    {
        $segundos = max(0, $segundos);
        $h = intdiv($segundos, 3600);
        $m = intdiv($segundos % 3600, 60);
        $s = $segundos % 60;
        if ($h > 0) {
            return sprintf('%dh %02dm %02ds', $h, $m, $s);
        }
        if ($m > 0) {
            return sprintf('%dm %02ds', $m, $s);
        }

        return $s.'s';
    }

    private function resetProcesoAcumulado(string $colaAccion): void
    {
        $colaAccion = $this->normalizarColaAccion($colaAccion);
        Cache::put(self::CACHE_PROC_ACC_PREFIX.$colaAccion, [
            'procesados' => 0,
            'fallos' => 0,
            'codigos' => [],
        ], now()->addHour());
    }

    /**
     * Suma un lote al acumulador en curso y actualiza "último proceso" (en_progreso salvo cierre).
     *
     * @param  list<string>  $codigos
     */
    private function acumularProcesoLote(string $colaAccion, int $procesados, int $fallos, array $codigos, bool $cerrar): void
    {
        $colaAccion = $this->normalizarColaAccion($colaAccion);
        $acc = Cache::get(self::CACHE_PROC_ACC_PREFIX.$colaAccion, [
            'procesados' => 0,
            'fallos' => 0,
            'codigos' => [],
        ]);
        $acc['procesados'] = (int) ($acc['procesados'] ?? 0) + max(0, $procesados);
        $acc['fallos'] = (int) ($acc['fallos'] ?? 0) + max(0, $fallos);
        $listaCodigos = is_array($acc['codigos'] ?? null) ? $acc['codigos'] : [];
        foreach ($codigos as $c) {
            $c = strtoupper(trim((string) $c));
            if ($c !== '' && ! in_array($c, $listaCodigos, true)) {
                $listaCodigos[] = $c;
            }
        }
        $acc['codigos'] = array_slice($listaCodigos, 0, 60);
        Cache::put(self::CACHE_PROC_ACC_PREFIX.$colaAccion, $acc, now()->addHour());

        $totalProc = (int) $acc['procesados'];
        $totalFail = (int) $acc['fallos'];
        $mensaje = $cerrar
            ? $totalProc.' procesado(s)'.($totalFail > 0 ? ', '.$totalFail.' con error' : ' sin errores')
            : 'Procesando… '.$totalProc.' enviado(s)'.($totalFail > 0 ? ', '.$totalFail.' con error' : '');

        $this->registrarUltimoProceso($colaAccion, [
            'ok' => $totalFail === 0,
            'procesados' => $totalProc,
            'fallos' => $totalFail,
            'codigos' => $acc['codigos'],
            'ultimo_error' => null,
            'mensaje' => $mensaje,
            'en_progreso' => ! $cerrar,
        ]);
    }

    /**
     * Procesa solo la cola pendiente del tipo indicado (sin reenvío de locales).
     * Pensado para orquestación por lotes desde el frontend con progreso visible.
     *
     * @return array{ok: bool, procesados: int, fallos: int, codigos: list<string>, error?: string}
     */
    private function normalizarTipoCola(string $tipo): string
    {
        $tipo = strtolower(trim($tipo));
        if ($tipo === 'cotizaciones') {
            return self::ACCION_GRABA;
        }
        if ($tipo === 'vinculaciones') {
            return self::ACCION_VINCULO;
        }
        if (! in_array($tipo, ['all', self::ACCION_GRABA, self::ACCION_VINCULO], true)) {
            throw new RuntimeException('Tipo de sync inválido. Use cotizaciones, vinculaciones o all.');
        }

        return $tipo;
    }

    private function pendienteEsDelTipo(OportunidadEncontradaSyncPendiente $pendiente, string $tipo): bool
    {
        if ($tipo === 'all') {
            return in_array($this->colaAccionDesdePendiente($pendiente), [self::ACCION_GRABA, self::ACCION_VINCULO], true)
                || $pendiente->accion === self::ACCION_TOMADA
                || $pendiente->accion === self::ACCION_ELIMINAR;
        }

        return $this->colaAccionDesdePendiente($pendiente) === $tipo;
    }

    /**
     * Procesa un pendiente de la cola (envía al par). Éxito → borra; error → suma intento.
     *
     * @return array{ok: bool, codigos: list<string>}
     */
    private function procesarUnPendiente(OportunidadEncontradaSyncPendiente $pendiente): array
    {
        $payload = is_array($pendiente->payload) ? $pendiente->payload : [];
        $codigos = $this->codigosDePayload($payload);
        try {
            if ($pendiente->accion === self::ACCION_TOMADA) {
                $this->enviarTomada(
                    (string) ($payload['codigo'] ?? ''),
                    (string) ($payload['usuario'] ?? ''),
                    (string) ($payload['sistema'] ?? ''),
                    false,
                );
            } elseif ($pendiente->accion === self::ACCION_ELIMINAR) {
                $this->enviarEliminar(
                    (string) ($payload['codigo'] ?? ''),
                    false,
                );
            } else {
                $items = $this->normalizarItems($payload);
                $colaAccion = $this->colaAccionDesdePendiente($pendiente);
                $this->enviar($items, false, $colaAccion);
                $this->registrarUltimoOk($colaAccion, count($items));
            }
            $pendiente->delete();

            return ['ok' => true, 'codigos' => $codigos];
        } catch (\Throwable $e) {
            $pendiente->intentos = (int) $pendiente->intentos + 1;
            $pendiente->ultimo_error = mb_substr($e->getMessage(), 0, 1000);
            $pendiente->save();

            return ['ok' => false, 'codigos' => $codigos];
        }
    }

    public function procesarColaPendiente(string $tipo = 'all', bool $despertar = true): array
    {
        $tipo = $this->normalizarTipoCola($tipo);

        if ($this->urlDestino() === '') {
            return ['ok' => false, 'procesados' => 0, 'fallos' => 0, 'codigos' => [], 'error' => 'Sin URL del sitio par configurada.'];
        }

        if ($despertar) {
            $this->esperarSitioParDespierto();
        }

        $pendientes = OportunidadEncontradaSyncPendiente::query()
            ->orderBy('id')
            ->get()
            ->filter(fn (OportunidadEncontradaSyncPendiente $p) => $this->pendienteEsDelTipo($p, $tipo));

        $ok = 0;
        $fail = 0;
        $codigos = [];
        foreach ($pendientes as $pendiente) {
            $res = $this->procesarUnPendiente($pendiente);
            if ($res['ok']) {
                $ok++;
                foreach ($res['codigos'] as $c) {
                    if (! in_array($c, $codigos, true)) {
                        $codigos[] = $c;
                    }
                }
            } else {
                $fail++;
            }
        }

        return ['ok' => $fail === 0, 'procesados' => $ok, 'fallos' => $fail, 'codigos' => $codigos];
    }

    /**
     * Prepara la sync por lotes: despierta el par, planifica la cola pendiente del tipo
     * y devuelve los totales a procesar (cola + reenvío de locales para vinculaciones).
     *
     * @return array{cola_total: int, reenvio_total: int, error?: string}
     */
    public function prepararSyncPorLotes(string $tipo): array
    {
        $colaTipo = $this->normalizarTipoCola($tipo);

        if ($this->urlDestino() === '') {
            return ['cola_total' => 0, 'reenvio_total' => 0, 'error' => 'Sin URL del sitio par configurada.'];
        }

        $this->esperarSitioParDespierto();

        $colaTotal = $this->iniciarColaPlan($colaTipo);
        $reenvioTotal = $colaTipo === self::ACCION_VINCULO
            ? $this->contarVinculosLocalesConPreview()
            : 0;

        // Marca explícita: locales “completas” sin preview no se pueden replicar como procesadas.
        if ($colaTipo === self::ACCION_VINCULO) {
            $this->marcarVinculosLocalesSinPreviewOmitidos();
        }

        return ['cola_total' => $colaTotal, 'reenvio_total' => $reenvioTotal];
    }

    /**
     * Guarda en caché el plan (IDs ordenados) de pendientes del tipo para procesarlos por lotes.
     */
    public function iniciarColaPlan(string $tipo): int
    {
        $tipo = $this->normalizarTipoCola($tipo);
        $ids = OportunidadEncontradaSyncPendiente::query()
            ->orderBy('id')
            ->get()
            ->filter(fn (OportunidadEncontradaSyncPendiente $p) => $this->pendienteEsDelTipo($p, $tipo))
            ->map(fn (OportunidadEncontradaSyncPendiente $p) => (int) $p->id)
            ->values()
            ->all();

        Cache::put(self::CACHE_COLA_PLAN_PREFIX.$tipo, $ids, now()->addHour());

        return count($ids);
    }

    /**
     * Procesa un lote (offset/limit sobre el plan) de la cola pendiente del tipo.
     *
     * @return array{total: int, offset: int, limit: int, procesados: int, fallos: int, codigos: list<string>, hay_mas: bool}
     */
    public function procesarColaLote(string $tipo, int $offset, int $limit): array
    {
        $tipo = $this->normalizarTipoCola($tipo);
        $offset = max(0, $offset);
        $limit = max(1, min(50, $limit));

        $ids = Cache::get(self::CACHE_COLA_PLAN_PREFIX.$tipo, []);
        $ids = is_array($ids) ? array_values($ids) : [];
        $total = count($ids);
        $slice = array_slice($ids, $offset, $limit);

        $ok = 0;
        $fail = 0;
        $codigos = [];
        if ($slice !== []) {
            $pendientes = OportunidadEncontradaSyncPendiente::query()
                ->whereIn('id', $slice)
                ->orderBy('id')
                ->get();
            foreach ($pendientes as $pendiente) {
                $res = $this->procesarUnPendiente($pendiente);
                if ($res['ok']) {
                    $ok++;
                    foreach ($res['codigos'] as $c) {
                        if (! in_array($c, $codigos, true)) {
                            $codigos[] = $c;
                        }
                    }
                } else {
                    $fail++;
                }
            }
        }

        return [
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'procesados' => $ok,
            'fallos' => $fail,
            'codigos' => $codigos,
            'hay_mas' => ($offset + $limit) < $total,
        ];
    }

    /**
     * Reenvía al par un lote (offset/limit) de vinculaciones locales ya procesadas CON preview.
     * Devuelve los códigos del lote para mostrar progreso en el frontend.
     *
     * @return array{total: int, offset: int, limit: int, enviados: int, fallidos: int, omitidos: int, codigos: list<string>, hay_mas: bool}
     */
    public function reenviarLocalesLote(int $offset, int $limit): array
    {
        $offset = max(0, $offset);
        $limit = max(1, min(50, $limit));

        if ($this->urlDestino() === '') {
            return [
                'total' => 0,
                'offset' => $offset,
                'limit' => $limit,
                'enviados' => 0,
                'fallidos' => 0,
                'omitidos' => 0,
                'codigos' => [],
                'hay_mas' => false,
            ];
        }

        $total = $this->contarVinculosLocalesConPreview();
        if ($offset >= $total) {
            return [
                'total' => $total,
                'offset' => $offset,
                'limit' => $limit,
                'enviados' => 0,
                'fallidos' => 0,
                'omitidos' => 0,
                'codigos' => [],
                'hay_mas' => false,
            ];
        }

        $rows = $this->queryVinculosLocalesConPreview()
            ->offset($offset)
            ->limit($limit)
            ->get();

        $chunk = [];
        $codigos = [];
        foreach ($rows as $row) {
            $chunk[] = $row->toResumenConPreviewVinculo() + [
                'fecha_busqueda' => $row->fecha_busqueda instanceof Carbon
                    ? $row->fecha_busqueda->toDateString()
                    : (string) $row->fecha_busqueda,
            ];
            $c = strtoupper(trim((string) $row->codigo));
            if ($c !== '' && ! in_array($c, $codigos, true)) {
                $codigos[] = $c;
            }
        }

        $enviados = 0;
        $fallidos = 0;
        if ($chunk !== []) {
            try {
                $this->enviar($chunk, true, self::ACCION_VINCULO);
                $this->registrarUltimoOk(self::ACCION_VINCULO, count($chunk));
                $enviados = count($chunk);
            } catch (\Throwable $e) {
                Log::warning('Reenvío de lote de vinculaciones locales al par falló', [
                    'offset' => $offset,
                    'limit' => $limit,
                    'error' => $e->getMessage(),
                ]);
                $fallidos = count($chunk);
                // enviar() ya marcó sync_par_error en las filas.
            }
        }

        return [
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'enviados' => $enviados,
            'fallidos' => $fallidos,
            'omitidos' => 0,
            'codigos' => $codigos,
            'hay_mas' => ($offset + $limit) < $total,
        ];
    }

    public function iniciarProcesoAcumulado(string $colaAccion): void
    {
        $this->resetProcesoAcumulado($colaAccion);
        $this->registrarUltimoProceso($colaAccion, [
            'ok' => true,
            'procesados' => 0,
            'fallos' => 0,
            'codigos' => [],
            'mensaje' => 'Procesando…',
            'en_progreso' => true,
            'inicio' => now()->toIso8601String(),
        ]);
    }

    /**
     * @param  list<string>  $codigos
     */
    public function registrarLoteProcesado(string $colaAccion, int $procesados, int $fallos, array $codigos, bool $cerrar): void
    {
        $this->acumularProcesoLote($colaAccion, $procesados, $fallos, $codigos, $cerrar);
    }

    /**
     * Extrae los códigos (cotización) de un payload de pendiente.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function codigosDePayload(array $payload): array
    {
        $codigos = [];
        foreach ($this->normalizarItems($payload) as $item) {
            $codigo = strtoupper(trim((string) ($item['codigo'] ?? '')));
            if ($codigo !== '' && ! in_array($codigo, $codigos, true)) {
                $codigos[] = $codigo;
            }
        }
        $directo = strtoupper(trim((string) ($payload['codigo'] ?? '')));
        if ($directo !== '' && ! in_array($directo, $codigos, true)) {
            $codigos[] = $directo;
        }

        return $codigos;
    }

    private function despertarSitioPar(): void
    {
        $url = CotizInstanciaPar::urlDespertarSitioPar();
        if ($url === '') {
            return;
        }

        try {
            Http::timeout(5)->get($url);
        } catch (\Throwable $e) {
            Log::info('Wake sitio par (/up) para sync oportunidades: sin respuesta aún', [
                'url' => $url,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Despierta el sitio par y espera (polling a /up) hasta que responda 200
     * antes de enviar. Evita mandar datos mientras el par está en cold start.
     *
     * @return bool  true si el par respondió sano dentro del tiempo máximo.
     */
    private function esperarSitioParDespierto(): bool
    {
        $url = CotizInstanciaPar::urlDespertarSitioPar();
        if ($url === '') {
            return true;
        }

        $maxSeg = (int) config('cotiz.api_oportunidad_encontrada.sync_wake_poll_max_seg', 40);
        $intervalo = max(1, (int) config('cotiz.api_oportunidad_encontrada.sync_wake_poll_intervalo_seg', 3));

        $inicio = time();
        $intentos = 0;
        while (true) {
            try {
                $resp = Http::timeout(8)->get($url);
                if ($resp->successful()) {
                    if ($intentos > 0) {
                        Log::info('Sync oportunidades: sitio par despierto', [
                            'url' => $url,
                            'intentos' => $intentos + 1,
                        ]);
                    }

                    return true;
                }
            } catch (\Throwable $e) {
                Log::info('Wake sitio par (/up): sin respuesta aún', [
                    'url' => $url,
                    'message' => $e->getMessage(),
                ]);
            }

            $intentos++;
            if (($maxSeg <= 0) || (((time() - $inicio) + $intervalo) > $maxSeg)) {
                Log::warning('Sync oportunidades: sitio par no despertó a tiempo, se intentará enviar igual', [
                    'url' => $url,
                    'max_seg' => $maxSeg,
                    'intentos' => $intentos,
                ]);

                return false;
            }

            sleep($intervalo);
        }
    }

    /**
     * Segundos a esperar tras un 429: respeta Retry-After si viene; si no,
     * backoff exponencial acotado a partir de sync_backoff_429_seg.
     */
    private function esperaBackoff429(Response $response, int $intento): int
    {
        $retryAfter = trim((string) $response->header('Retry-After'));
        if ($retryAfter !== '' && is_numeric($retryAfter)) {
            return max(1, min(60, (int) $retryAfter));
        }

        $base = max(1, (int) config('cotiz.api_oportunidad_encontrada.sync_backoff_429_seg', 3));

        return min(60, $base * (2 ** max(0, $intento)));
    }

    public function urlDestino(): string
    {
        $explicit = trim((string) config('cotiz.api_oportunidad_encontrada.url', ''));
        if ($explicit !== '') {
            return $explicit;
        }

        $usuarioUrl = trim((string) config('cotiz.api_usuario.url', ''));
        if ($usuarioUrl === '') {
            return '';
        }

        $derived = preg_replace('#/usuario/?$#i', '/oportunidad-encontrada', $usuarioUrl);

        return is_string($derived) ? $derived : '';
    }

    /**
     * @param  list<mixed>  $items
     * @return list<array<string, mixed>>
     */
    private function normalizarItems(array $items): array
    {
        $out = [];
        $vistos = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $codigo = strtoupper(trim((string) ($item['codigo'] ?? '')));
            if ($codigo === '') {
                continue;
            }
            $dia = $this->fechaBusquedaItem($item);
            $key = $codigo.'|'.$dia;
            if (isset($vistos[$key])) {
                continue;
            }
            $vistos[$key] = true;

            $palabras = array_values(array_unique(array_filter(array_map(
                static fn ($p) => trim((string) $p),
                is_array($item['palabras_coinciden'] ?? null) ? $item['palabras_coinciden'] : [],
            ))));

            $out[] = [
                'codigo' => $codigo,
                'nombre' => (string) ($item['nombre'] ?? ''),
                'organismo' => (string) ($item['organismo'] ?? ''),
                'rut_organismo' => (string) ($item['rut_organismo'] ?? ''),
                'region' => isset($item['region']) ? (int) $item['region'] : null,
                'nombre_region' => (string) ($item['nombre_region'] ?? ''),
                'comuna' => (string) ($item['comuna'] ?? ''),
                'direccion' => (string) ($item['direccion'] ?? $item['direccion_entrega'] ?? ''),
                'monto_presupuesto_clp' => isset($item['monto_presupuesto_clp'])
                    ? (int) $item['monto_presupuesto_clp']
                    : null,
                'moneda' => (string) ($item['moneda'] ?? 'CLP'),
                'fecha_publicacion' => $item['fecha_publicacion'] ?? null,
                'fecha_cierre' => $item['fecha_cierre'] ?? null,
                'estado_codigo' => (string) ($item['estado_codigo'] ?? ''),
                'estado_glosa' => (string) ($item['estado_glosa'] ?? ''),
                'palabras_coinciden' => $palabras,
                'coincidencia_origen' => (string) ($item['coincidencia_origen'] ?? ''),
                'coincidencia_detalle' => (string) ($item['coincidencia_detalle'] ?? ''),
                'cantidad_productos' => isset($item['cantidad_productos'])
                    ? (int) $item['cantidad_productos']
                    : null,
                'vinculo_completo' => (bool) ($item['vinculo_completo'] ?? false),
                'productos_vinculados' => isset($item['productos_vinculados'])
                    ? (int) $item['productos_vinculados']
                    : null,
                'porcentaje_vinculo' => isset($item['porcentaje_vinculo'])
                    ? (int) $item['porcentaje_vinculo']
                    : null,
                'vinculo_preview_json' => is_array($item['vinculo_preview_json'] ?? null)
                    ? $item['vinculo_preview_json']
                    : null,
                'vinculo_at' => $item['vinculo_at'] ?? null,
                'vinculo_error' => ($err = trim((string) ($item['vinculo_error'] ?? ''))) !== ''
                    ? mb_substr($err, 0, 500)
                    : null,
                'fecha_busqueda' => $dia,
                'indice_region_config' => (int) ($item['indice_region_config'] ?? 999),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function fechaBusquedaItem(array $item): string
    {
        $raw = trim((string) ($item['fecha_busqueda'] ?? ''));
        if ($raw !== '') {
            try {
                return Carbon::parse($raw)->toDateString();
            } catch (\Throwable) {
                // fallback hoy
            }
        }

        return now()->timezone(config('app.timezone'))->toDateString();
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  list<string>  $palabras
     * @return array<string, mixed>
     */
    private function atributosDesdeItem(array $item, string $dia, array $palabras): array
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
            'indice_region_config' => (int) ($item['indice_region_config'] ?? 999),
            'found_by' => null,
        ];

        $origen = (string) ($item['coincidencia_origen'] ?? '');
        if ($origen === 'titulo' || $origen === 'detalle') {
            $detalle = mb_substr(trim((string) ($item['coincidencia_detalle'] ?? '')), 0, 500);
            $attrs['coincidencia_origen'] = $origen;
            $attrs['coincidencia_detalle'] = $origen === 'detalle' && $detalle !== '' ? $detalle : null;
        }

        if (array_key_exists('vinculo_completo', $item)) {
            $attrs['vinculo_completo'] = (bool) $item['vinculo_completo'];
            $attrs['productos_vinculados'] = isset($item['productos_vinculados'])
                ? (int) $item['productos_vinculados']
                : null;
            $attrs['porcentaje_vinculo'] = isset($item['porcentaje_vinculo'])
                ? (int) $item['porcentaje_vinculo']
                : null;
        }

        if (array_key_exists('vinculo_preview_json', $item)) {
            $preview = $item['vinculo_preview_json'];
            $attrs['vinculo_preview_json'] = is_array($preview) ? $preview : null;
        }

        if (array_key_exists('vinculo_at', $item)) {
            $attrs['vinculo_at'] = $this->parseFechaNullable($item['vinculo_at'] ?? null);
        }

        if (array_key_exists('vinculo_error', $item)) {
            $err = trim((string) ($item['vinculo_error'] ?? ''));
            $attrs['vinculo_error'] = $err !== '' ? mb_substr($err, 0, 500) : null;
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

    /**
     * Persiste resultado de sync al par en las filas locales de cada item (solo origen).
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function marcarSyncParItems(array $items, bool $ok, ?string $error): void
    {
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $codigo = $this->normalizarCodigo((string) ($item['codigo'] ?? ''));
            if ($codigo === '') {
                continue;
            }
            $dia = $this->fechaBusquedaItem($item);
            $row = OportunidadEncontrada::query()
                ->where('codigo', $codigo)
                ->whereDate('fecha_busqueda', $dia)
                ->first();
            if ($row === null) {
                $row = OportunidadEncontrada::query()
                    ->where('codigo', $codigo)
                    ->orderByDesc('fecha_busqueda')
                    ->orderByDesc('id')
                    ->first();
            }
            if ($row === null) {
                continue;
            }
            $this->marcarSyncParFila($row, $ok, $error);
        }
    }

    private function marcarSyncParFila(OportunidadEncontrada $row, bool $ok, ?string $error): void
    {
        $mensaje = $error !== null ? mb_substr(trim($error), 0, 500) : '';
        $errorActual = trim((string) ($row->sync_par_error ?? ''));
        $okActual = $row->sync_par_ok;
        // Evitar reescrituras inútiles si ya está en el mismo estado.
        if (
            $okActual !== null
            && (bool) $okActual === $ok
            && $errorActual === ($ok ? '' : $mensaje)
            && $row->sync_par_at !== null
            && $row->sync_par_at->gt(now()->subMinutes(2))
        ) {
            return;
        }

        try {
            $row->fill([
                'sync_par_ok' => $ok,
                'sync_par_error' => $ok || $mensaje === '' ? null : $mensaje,
                'sync_par_at' => now(),
            ])->save();
        } catch (\Throwable $e) {
            Log::warning('No se pudo marcar sync_par en oportunidad_encontradas', [
                'id' => $row->id,
                'codigo' => $row->codigo,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function normalizarCodigo(string $codigo): string
    {
        $codigo = strtoupper(trim($codigo));

        return preg_match('/^\d+-\d+-COT\d+$/', $codigo) === 1 ? $codigo : '';
    }

    private function codigoTomadoPorNotaLocal(string $codigo): bool
    {
        return Nota::query()
            ->whereRaw('upper(trim(encargado)) = ?', [$codigo])
            ->exists();
    }

    private function mensajeErrorHttp(Response $response, string $destino, string $peer): string
    {
        $data = $response->json();
        if (is_array($data)) {
            $mensaje = trim((string) ($data['mensaje'] ?? ''));
            if ($mensaje !== '') {
                return $peer.': '.$mensaje;
            }
        }

        return match ($response->status()) {
            401 => $peer.': autorización rechazada (401). Verifique Basic Auth compartida.',
            404 => $peer.': ruta no encontrada (404). URL: '.$destino,
            default => $peer.': error HTTP '.$response->status().' al llamar '.$destino.'.',
        };
    }

    private function nombreInstanciaPar(string $url): string
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));

        if (str_contains($host, 'reicol')) {
            return 'Reicol';
        }
        if (str_contains($host, 'romulo')) {
            return 'Romulo';
        }

        return $host !== '' ? $host : 'la otra instancia';
    }
}
