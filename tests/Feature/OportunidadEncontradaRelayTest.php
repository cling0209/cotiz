<?php

namespace Tests\Feature;

use App\Models\OportunidadEncontrada;
use App\Models\OportunidadTomada;
use App\Models\User;
use App\Services\NotaService;
use App\Services\OportunidadEncontradaRelayService;
use App\Services\OportunidadParaCotizarService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class OportunidadEncontradaRelayTest extends TestCase
{
    use RefreshDatabase;

    public function test_guardar_replica_al_sitio_par(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.sistema' => 'Romulo',
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-16 12:00:00', 'America/Santiago'));

        Http::fake([
            'cotiza.reicol.cl/api/v1/oportunidad-encontrada' => Http::response([
                'resultado' => 'OK',
                'recibidos' => 1,
            ], 200),
        ]);

        $svc = $this->app->make(OportunidadParaCotizarService::class);
        $svc->guardarEncontradas([
            [
                'codigo' => '2403-1-COT26',
                'nombre' => 'Servicio de aseo',
                'organismo' => 'Municipalidad',
                'region' => 13,
                'nombre_region' => 'Metropolitana',
                'monto_presupuesto_clp' => 100000,
                'palabras_coinciden' => ['aseo'],
                'cantidad_productos' => 2,
                'indice_region_config' => 0,
            ],
        ], null);

        $this->assertDatabaseHas('oportunidad_encontradas', [
            'codigo' => '2403-1-COT26',
        ]);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://cotiza.reicol.cl/api/v1/oportunidad-encontrada'
                && ($request['accion'] ?? null) === 'graba'
                && is_array($request['items'] ?? null)
                && ($request['items'][0]['codigo'] ?? null) === '2403-1-COT26';
        });
    }

    public function test_recibir_no_vincula_si_codigo_y_fecha_ya_existen(): void
    {
        $ahora = now();
        DB::table('oportunidad_encontradas')->insert([
            'codigo' => '3181-501-COT26',
            'nombre' => 'Ya existe',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => '2026-11-26',
            'indice_region_config' => 0,
            'vinculo_completo' => 0,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);

        Schema::table('oportunidad_encontradas', function (Blueprint $table) {
            $table->dropUnique(['codigo', 'fecha_busqueda']);
        });
        DB::table('oportunidad_encontradas')->insert([
            'codigo' => '3181-501-COT26',
            'nombre' => 'Duplicada',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => '2026-11-26',
            'indice_region_config' => 0,
            'vinculo_completo' => 0,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);

        $resultado = $this->app->make(OportunidadEncontradaRelayService::class)->recibir([[
            'codigo' => '3181-501-COT26',
            'fecha_busqueda' => '2026-11-26',
            'nombre' => 'No debe pisar',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'vinculo_completo' => true,
            'indice_region_config' => 0,
        ]]);

        $this->assertTrue($resultado['ok']);
        $this->assertSame(1, $resultado['recibidos']);
        $filas = OportunidadEncontrada::query()->where('codigo', '3181-501-COT26')->get();
        $this->assertCount(2, $filas);
        $this->assertTrue($filas->every(fn (OportunidadEncontrada $fila) => ! (bool) $fila->vinculo_completo));
    }

    public function test_api_recibe_y_graba_sin_reenviar(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-16 12:00:00', 'America/Santiago'));

        Http::fake();

        $response = $this->withBasicAuth('api', 'secret')
            ->postJson('/api/v1/oportunidad-encontrada', [
                'accion' => 'graba',
                'replicacion' => true,
                'items' => [
                    [
                        'codigo' => '9999-1-COT26',
                        'nombre' => 'Papel',
                        'fecha_busqueda' => '2026-07-16',
                        'palabras_coinciden' => ['papel'],
                        'region' => 13,
                        'monto_presupuesto_clp' => 50000,
                        'cantidad_productos' => 1,
                        'indice_region_config' => 0,
                    ],
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('resultado', 'OK')
            ->assertJsonPath('recibidos', 1);

        $this->assertDatabaseHas('oportunidad_encontradas', [
            'codigo' => '9999-1-COT26',
        ]);

        Http::assertNothingSent();
    }

    public function test_api_no_registra_zona_excluida_isla_de_pascua(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-16 12:00:00', 'America/Santiago'));

        $this->withBasicAuth('api', 'secret')
            ->postJson('/api/v1/oportunidad-encontrada', [
                'accion' => 'graba',
                'replicacion' => true,
                'items' => [
                    [
                        'codigo' => '8888-1-COT26',
                        'nombre' => 'Papel',
                        'fecha_busqueda' => '2026-07-16',
                        'region' => 5,
                        'comuna' => 'Isla de Pascua',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('resultado', 'OK')
            ->assertJsonPath('recibidos', 0);

        $this->assertDatabaseMissing('oportunidad_encontradas', [
            'codigo' => '8888-1-COT26',
        ]);
    }

    public function test_sync_pendientes_reintenta_cola(): void
    {
        config([
            'cotiz.sistema' => 'Romulo',
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        Http::fake([
            'cotiza.reicol.cl/up' => Http::response('ok', 200),
            'cotiza.reicol.cl/api/v1/oportunidad-encontrada' => Http::response([
                'resultado' => 'OK',
                'recibidos' => 1,
            ], 200),
        ]);

        $relay = $this->app->make(OportunidadEncontradaRelayService::class);
        $relay->encolarPendiente([
            [
                'codigo' => '1111-1-COT26',
                'nombre' => 'Pendiente',
                'fecha_busqueda' => '2026-07-16',
                'palabras_coinciden' => ['x'],
            ],
        ], 'peer down');

        $this->artisan('oportunidad:sync-encontradas-par', ['--sin-wake' => true])
            ->assertSuccessful();

        $this->assertDatabaseCount('oportunidad_encontrada_sync_pendientes', 0);
    }

    public function test_sync_tras_proceso_despierta_y_vacia_pendientes(): void
    {
        config([
            'cotiz.sistema' => 'Romulo',
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
            'cotiz.api_oportunidad_encontrada.sync_wake_espera_seg' => 0,
        ]);

        Http::fake([
            'cotiza.reicol.cl/up' => Http::response('ok', 200),
            'cotiza.reicol.cl/api/v1/oportunidad-encontrada' => Http::response([
                'resultado' => 'OK',
                'recibidos' => 1,
            ], 200),
        ]);

        $relay = $this->app->make(OportunidadEncontradaRelayService::class);
        $relay->encolarPendiente([
            [
                'codigo' => '3333-1-COT26',
                'nombre' => 'Tras proceso',
                'fecha_busqueda' => '2026-07-16',
                'palabras_coinciden' => ['oficina'],
                'vinculo_completo' => true,
                'productos_vinculados' => 0,
                'porcentaje_vinculo' => 0,
            ],
        ], 'peer down');

        $resultado = $relay->sincronizarPendientesTrasProceso('vinculación');

        $this->assertTrue($resultado['ok']);
        $this->assertSame(1, $resultado['pendientes_ok']);
        $this->assertDatabaseCount('oportunidad_encontrada_sync_pendientes', 0);

        Http::assertSent(fn ($request) => str_ends_with(rtrim($request->url(), '/'), '/up'));
        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'oportunidad-encontrada')
                && ($request['items'][0]['codigo'] ?? null) === '3333-1-COT26'
                && ($request['items'][0]['vinculo_completo'] ?? null) === true;
        });
    }

    public function test_sitio_sin_analisis_ve_listado_sin_palabras(): void
    {
        config([
            'cotiz.mercadopublico.analisis_admin_habilitado' => false,
        ]);

        $user = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '2222-1-COT26',
            'nombre' => 'Sync',
            'fecha_busqueda' => now()->toDateString(),
            'palabras_coinciden' => ['aseo'],
            'indice_region_config' => 0,
        ]);

        $this->actingAs($user)
            ->get(route('admin.oportunidades.para-cotizar.index'))
            ->assertOk()
            ->assertSee('sincronizadas desde el sitio', false)
            ->assertDontSee('Buscar cotizaciones', false)
            ->assertDontSee('Palabras clave cotización', false);

        $this->actingAs($user)
            ->get(route('admin.oportunidades.palabras-clave.index'))
            ->assertForbidden();
    }

    public function test_otro_superadmin_sin_analisis_ve_listado(): void
    {
        config([
            'cotiz.mercadopublico.analisis_admin_habilitado' => false,
        ]);

        $user = User::factory()->create([
            'username' => 'otro_admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '3333-1-COT26',
            'nombre' => 'Sync otro',
            'fecha_busqueda' => now()->toDateString(),
            'palabras_coinciden' => ['aseo'],
            'indice_region_config' => 0,
        ]);

        $this->actingAs($user)
            ->get(route('admin.oportunidades.para-cotizar.index'))
            ->assertOk()
            ->assertSee('3333-1-COT26', false)
            ->assertDontSee('Buscar cotizaciones', false);
    }

    public function test_superadmin_sin_analisis_no_accede_a_palabras_clave(): void
    {
        config([
            'cotiz.mercadopublico.analisis_admin_habilitado' => false,
        ]);

        $user = User::factory()->create([
            'username' => 'otro_admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        $this->actingAs($user)
            ->get(route('admin.oportunidades.palabras-clave.index'))
            ->assertForbidden();
    }

    public function test_ejecutivo_no_accede_a_palabras_clave(): void
    {
        $user = User::factory()->create([
            'username' => 'ejecutivo',
            'perfil' => User::PERFIL_EJECUTIVO,
        ]);

        $this->actingAs($user)
            ->get(route('admin.oportunidades.palabras-clave.index'))
            ->assertForbidden();
    }

    public function test_listado_oculta_vencidas_y_tomadas_local_o_remotamente(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.api_usuario.url' => '',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-16 12:00:00', 'America/Santiago'));

        foreach ([
            ['codigo' => '1000-1-COT26', 'fecha_cierre' => '2026-07-16 13:00:00'],
            ['codigo' => '1000-2-COT26', 'fecha_cierre' => '2026-07-16 11:59:59'],
            ['codigo' => '1000-3-COT26', 'fecha_cierre' => '2026-07-16 13:00:00'],
            ['codigo' => '1000-4-COT26', 'fecha_cierre' => '2026-07-16 13:00:00'],
        ] as $item) {
            OportunidadEncontrada::query()->create([
                'codigo' => $item['codigo'],
                'nombre' => $item['codigo'],
                'fecha_busqueda' => '2026-07-16',
                'fecha_cierre' => $item['fecha_cierre'],
                'palabras_coinciden' => ['aseo'],
                'indice_region_config' => 0,
            ]);
        }

        $notaService = $this->app->make(NotaService::class);
        $notaLocal = $notaService->crear('ejecutivo');
        $notaLocal->update(['encargado' => '1000-3-COT26']);

        OportunidadTomada::query()->create([
            'codigo' => '1000-4-COT26',
            'sistema' => 'Reicol',
            'usuario' => 'otro',
            'tomada_at' => now(),
        ]);

        $items = $this->app->make(OportunidadParaCotizarService::class)->listarGuardadasHoy();

        $this->assertSame(['1000-1-COT26'], array_column($items, 'codigo'));
    }

    public function test_asignar_codigo_reserva_solo_local_sin_sync_par(): void
    {
        config([
            'cotiz.sistema' => 'Romulo',
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        Http::fake([
            'cotiza.reicol.cl/*' => Http::response(['resultado' => 'ERROR'], 500),
        ]);

        $notaService = $this->app->make(NotaService::class);
        $nota = $notaService->crear('ejecutivo');
        $notaService->modificarCabecera($nota, ['encargado' => '2000-1-COT26']);

        $this->assertDatabaseHas('oportunidad_tomadas', [
            'codigo' => '2000-1-COT26',
            'sistema' => 'Romulo',
            'usuario' => 'ejecutivo',
        ]);
        $this->assertSame('2000-1-COT26', strtoupper(trim((string) $nota->fresh()->encargado)));

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'oportunidad-encontrada'));
    }

    public function test_asignar_codigo_local_no_depends_on_par(): void
    {
        config([
            'cotiz.sistema' => 'Romulo',
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        Http::fake([
            'cotiza.reicol.cl/api/v1/oportunidad-encontrada' => Http::response([
                'resultado' => 'ERROR',
                'mensaje' => 'La cotización «2000-2-COT26» ya fue tomada en Reicol.',
            ], 409),
        ]);

        $notaService = $this->app->make(NotaService::class);
        $nota = $notaService->crear('ejecutivo');
        $notaService->modificarCabecera($nota, ['encargado' => '2000-2-COT26']);

        $this->assertSame('2000-2-COT26', strtoupper(trim((string) $nota->fresh()->encargado)));
        $this->assertDatabaseHas('oportunidad_tomadas', [
            'codigo' => '2000-2-COT26',
            'sistema' => 'Romulo',
        ]);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'oportunidad-encontrada'));
    }

    public function test_api_recibe_reserva_atomica_y_rechaza_conflicto(): void
    {
        config([
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
            'cotiz.sistema' => 'Romulo',
        ]);

        $this->withBasicAuth('api', 'secret')
            ->postJson('/api/v1/oportunidad-encontrada', [
                'accion' => 'tomada',
                'codigo' => '3000-1-COT26',
                'usuario' => 'ejecutivo-remoto',
                'origen_sistema' => 'Reicol',
            ])
            ->assertOk()
            ->assertJsonPath('resultado', 'OK')
            ->assertJsonPath('codigo', '3000-1-COT26');

        $this->assertDatabaseHas('oportunidad_tomadas', [
            'codigo' => '3000-1-COT26',
            'sistema' => 'Reicol',
            'usuario' => 'ejecutivo-remoto',
        ]);

        $this->withBasicAuth('api', 'secret')
            ->postJson('/api/v1/oportunidad-encontrada', [
                'accion' => 'tomada',
                'codigo' => '3000-1-COT26',
                'usuario' => 'otro',
                'origen_sistema' => 'Romulo',
            ])
            ->assertStatus(409)
            ->assertJsonPath('resultado', 'ERROR');
    }

    public function test_resumen_sync_par_separa_cotizaciones_y_vinculaciones(): void
    {
        config([
            'cotiz.sistema' => 'Romulo',
            'cotiz.mercadopublico.analisis_admin_habilitado' => true,
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        $relay = $this->app->make(OportunidadEncontradaRelayService::class);
        $relay->encolarPendiente([
            [
                'codigo' => '4000-1-COT26',
                'nombre' => 'Solo cotiz',
                'fecha_busqueda' => '2026-07-16',
                'palabras_coinciden' => ['papel'],
                'vinculo_completo' => false,
            ],
        ], 'peer down', OportunidadEncontradaRelayService::ACCION_GRABA);

        $relay->encolarPendiente([
            [
                'codigo' => '4000-2-COT26',
                'nombre' => 'Con vinculo',
                'fecha_busqueda' => '2026-07-16',
                'palabras_coinciden' => ['papel'],
                'vinculo_completo' => true,
                'productos_vinculados' => 2,
                'porcentaje_vinculo' => 100,
            ],
        ], 'peer down', OportunidadEncontradaRelayService::ACCION_VINCULO);

        $resumen = $relay->resumenSyncPar();

        $this->assertTrue($resumen['habilitado']);
        $this->assertSame(1, $resumen['cotizaciones']['pendientes']);
        $this->assertSame(['4000-1-COT26'], $resumen['cotizaciones']['codigos']);
        $this->assertSame(1, $resumen['vinculaciones']['pendientes']);
        $this->assertSame(['4000-2-COT26'], $resumen['vinculaciones']['codigos']);
    }

    public function test_sincronizar_pendientes_por_tipo_solo_vinculaciones(): void
    {
        config([
            'cotiz.sistema' => 'Romulo',
            'cotiz.mercadopublico.analisis_admin_habilitado' => true,
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        Http::fake([
            'cotiza.reicol.cl/up' => Http::response('ok', 200),
            'cotiza.reicol.cl/api/v1/oportunidad-encontrada' => Http::response([
                'resultado' => 'OK',
                'recibidos' => 1,
            ], 200),
        ]);

        $relay = $this->app->make(OportunidadEncontradaRelayService::class);
        $relay->encolarPendiente([
            [
                'codigo' => '5000-1-COT26',
                'nombre' => 'Cotiz',
                'fecha_busqueda' => '2026-07-16',
                'palabras_coinciden' => ['x'],
            ],
        ], 'down', OportunidadEncontradaRelayService::ACCION_GRABA);
        $relay->encolarPendiente([
            [
                'codigo' => '5000-2-COT26',
                'nombre' => 'Vinc',
                'fecha_busqueda' => '2026-07-16',
                'palabras_coinciden' => ['x'],
                'vinculo_completo' => true,
            ],
        ], 'down', OportunidadEncontradaRelayService::ACCION_VINCULO);

        $resultado = $relay->sincronizarPendientesPorTipo('vinculaciones', false);

        $this->assertTrue($resultado['ok']);
        $this->assertSame(1, $resultado['pendientes_ok']);
        $this->assertSame(1, $resultado['sync_par']['cotizaciones']['pendientes']);
        $this->assertSame(0, $resultado['sync_par']['vinculaciones']['pendientes']);
    }

    public function test_api_recibe_vinculo_preview_json(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.sistema' => 'Reicol',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        $preview = [
            'cabecera' => ['codigo_cotizacion' => '6000-1-COT26'],
            'lineas' => [
                ['id_agile' => '1', 'descripcion' => 'Producto test', 'cantidad' => 2],
            ],
            'resumen' => ['total' => 1, 'vinculados' => 0, 'pendientes' => 1],
        ];

        $this->withBasicAuth('api', 'secret')
            ->postJson('/api/v1/oportunidad-encontrada', [
                'accion' => 'graba',
                'replicacion' => true,
                'items' => [[
                    'codigo' => '6000-1-COT26',
                    'nombre' => 'Con preview',
                    'fecha_busqueda' => '2026-07-16',
                    'palabras_coinciden' => ['oficina'],
                    'vinculo_completo' => true,
                    'productos_vinculados' => 0,
                    'porcentaje_vinculo' => 0,
                    'cantidad_productos' => 1,
                    'vinculo_preview_json' => $preview,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('resultado', 'OK');

        $row = \App\Models\OportunidadEncontrada::query()->where('codigo', '6000-1-COT26')->first();
        $this->assertNotNull($row);
        $this->assertTrue((bool) $row->vinculo_completo);
        $this->assertIsArray($row->vinculo_preview_json);
        $this->assertSame('Producto test', $row->vinculo_preview_json['lineas'][0]['descripcion'] ?? null);
    }

    public function test_eliminar_replica_al_sitio_par(): void
    {
        config([
            'cotiz.sistema' => 'Romulo',
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '7000-1-COT26',
            'nombre' => 'Para borrar',
            'organismo' => 'Municipalidad',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'monto_presupuesto_clp' => 50000,
            'palabras_coinciden' => ['papel'],
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
        ]);

        Http::fake([
            'cotiza.reicol.cl/api/v1/oportunidad-encontrada' => Http::response([
                'resultado' => 'OK',
                'codigo' => '7000-1-COT26',
                'eliminados' => 1,
            ], 200),
        ]);

        $relay = $this->app->make(OportunidadEncontradaRelayService::class);
        $resultado = $relay->eliminarYReplicar('7000-1-COT26');

        $this->assertTrue($resultado['ok']);
        $this->assertTrue($resultado['existia']);
        $this->assertTrue($resultado['replicado']);
        $this->assertFalse($resultado['pendiente_sync']);
        $this->assertDatabaseMissing('oportunidad_encontradas', [
            'codigo' => '7000-1-COT26',
        ]);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://cotiza.reicol.cl/api/v1/oportunidad-encontrada'
                && ($request['accion'] ?? null) === 'eliminar'
                && ($request['codigo'] ?? null) === '7000-1-COT26';
        });
    }

    public function test_si_par_falla_eliminar_queda_pendiente(): void
    {
        config([
            'cotiz.sistema' => 'Romulo',
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '7000-2-COT26',
            'nombre' => 'Para borrar con fallo',
            'organismo' => 'Municipalidad',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'monto_presupuesto_clp' => 50000,
            'palabras_coinciden' => ['papel'],
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
        ]);

        Http::fake([
            'cotiza.reicol.cl/api/v1/oportunidad-encontrada' => Http::response([
                'resultado' => 'ERROR',
                'mensaje' => 'par caído',
            ], 503),
        ]);

        $relay = $this->app->make(OportunidadEncontradaRelayService::class);
        $resultado = $relay->eliminarYReplicar('7000-2-COT26');

        $this->assertTrue($resultado['ok']);
        $this->assertFalse($resultado['replicado']);
        $this->assertTrue($resultado['pendiente_sync']);
        $this->assertDatabaseMissing('oportunidad_encontradas', [
            'codigo' => '7000-2-COT26',
        ]);
        $this->assertDatabaseHas('oportunidad_encontrada_sync_pendientes', [
            'accion' => OportunidadEncontradaRelayService::ACCION_ELIMINAR,
        ]);
    }

    public function test_api_recibe_eliminacion_idempotente(): void
    {
        config([
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '7000-3-COT26',
            'nombre' => 'Remota',
            'organismo' => 'Municipalidad',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'monto_presupuesto_clp' => 50000,
            'palabras_coinciden' => ['papel'],
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
        ]);

        $this->withBasicAuth('api', 'secret')
            ->postJson('/api/v1/oportunidad-encontrada', [
                'accion' => 'eliminar',
                'codigo' => '7000-3-COT26',
                'origen_sistema' => 'Reicol',
            ])
            ->assertOk()
            ->assertJsonPath('resultado', 'OK')
            ->assertJsonPath('eliminados', 1);

        $this->assertDatabaseMissing('oportunidad_encontradas', [
            'codigo' => '7000-3-COT26',
        ]);

        $this->withBasicAuth('api', 'secret')
            ->postJson('/api/v1/oportunidad-encontrada', [
                'accion' => 'eliminar',
                'codigo' => '7000-3-COT26',
                'origen_sistema' => 'Reicol',
            ])
            ->assertOk()
            ->assertJsonPath('resultado', 'OK')
            ->assertJsonPath('eliminados', 0);
    }

    public function test_api_consultar_vinculo_devuelve_item_procesado(): void
    {
        config([
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '8888-1-COT26',
            'nombre' => 'Con vínculo',
            'region' => 13,
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => true,
            'cantidad_productos' => 1,
            'productos_vinculados' => 1,
            'porcentaje_vinculo' => 100,
            'vinculo_at' => now(),
            'vinculo_preview_json' => [
                'cabecera' => [],
                'lineas' => [['id_agile' => '1', 'estado' => 'vinculado']],
                'resumen' => ['total' => 1, 'vinculados' => 1],
            ],
        ]);

        $this->withBasicAuth('api', 'secret')
            ->postJson('/api/v1/oportunidad-encontrada', [
                'accion' => 'consultar_vinculo',
                'codigo' => '8888-1-COT26',
            ])
            ->assertOk()
            ->assertJsonPath('resultado', 'OK')
            ->assertJsonPath('encontrado', true)
            ->assertJsonPath('item.codigo', '8888-1-COT26')
            ->assertJsonPath('item.vinculo_completo', true);
    }

    public function test_api_consultar_vinculo_sin_procesar(): void
    {
        config([
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '8888-2-COT26',
            'nombre' => 'Sin vínculo',
            'region' => 13,
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
        ]);

        $this->withBasicAuth('api', 'secret')
            ->postJson('/api/v1/oportunidad-encontrada', [
                'accion' => 'consultar_vinculo',
                'codigo' => '8888-2-COT26',
            ])
            ->assertOk()
            ->assertJsonPath('resultado', 'OK')
            ->assertJsonPath('encontrado', false)
            ->assertJsonPath('item', null);
    }

    public function test_reenvio_vinculo_marca_sync_par_ok(): void
    {
        config([
            'cotiz.sistema' => 'Romulo',
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
            'cotiz.api_oportunidad_encontrada.sync_wake_espera_seg' => 0,
            'cotiz.api_oportunidad_encontrada.sync_wake_poll_max_seg' => 0,
        ]);

        $row = OportunidadEncontrada::query()->create([
            'codigo' => '9001-1-COT26',
            'nombre' => 'Con preview',
            'region' => 13,
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => true,
            'cantidad_productos' => 1,
            'productos_vinculados' => 1,
            'porcentaje_vinculo' => 100,
            'vinculo_preview_json' => [
                'cabecera' => [],
                'lineas' => [['id_agile' => '1', 'estado' => 'vinculado']],
                'resumen' => ['total' => 1, 'vinculados' => 1],
            ],
            'fecha_cierre' => now()->addDays(3),
        ]);

        Http::fake([
            'cotiza.reicol.cl/*' => Http::sequence()
                ->push('ok', 200) // /up wake
                ->push(['resultado' => 'OK', 'recibidos' => 1], 200),
        ]);

        $relay = $this->app->make(OportunidadEncontradaRelayService::class);
        $lote = $relay->reenviarLocalesLote(0, 5);

        $this->assertSame(1, $lote['enviados']);
        $this->assertSame(0, $lote['fallidos']);

        $row->refresh();
        $this->assertTrue((bool) $row->sync_par_ok);
        $this->assertNull($row->sync_par_error);
        $this->assertNotNull($row->sync_par_at);
        $this->assertSame('ok', $row->estadoSyncParUi());
        $this->assertSame('ok', $row->toResumen()['sync_par_estado']);
    }

    public function test_reenvio_vinculo_marca_sync_par_error_si_par_falla(): void
    {
        config([
            'cotiz.sistema' => 'Romulo',
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
            'cotiz.api_oportunidad_encontrada.sync_wake_espera_seg' => 0,
            'cotiz.api_oportunidad_encontrada.sync_wake_poll_max_seg' => 0,
        ]);

        $row = OportunidadEncontrada::query()->create([
            'codigo' => '9001-2-COT26',
            'nombre' => 'Falla sync',
            'region' => 13,
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => true,
            'cantidad_productos' => 1,
            'productos_vinculados' => 1,
            'porcentaje_vinculo' => 100,
            'vinculo_preview_json' => [
                'lineas' => [['id_agile' => '1']],
            ],
            'fecha_cierre' => now()->addDays(3),
        ]);

        Http::fake([
            'cotiza.reicol.cl/*' => Http::response(['resultado' => 'ERROR', 'mensaje' => 'Auth inválida'], 401),
        ]);

        $relay = $this->app->make(OportunidadEncontradaRelayService::class);
        $lote = $relay->reenviarLocalesLote(0, 5);

        $this->assertSame(0, $lote['enviados']);
        $this->assertSame(1, $lote['fallidos']);

        $row->refresh();
        $this->assertFalse((bool) $row->sync_par_ok);
        $this->assertNotEmpty($row->sync_par_error);
        $this->assertSame('error', $row->estadoSyncParUi());
    }

    public function test_sin_preview_se_marca_omitido_y_no_cuenta_en_reenvio(): void
    {
        config([
            'cotiz.sistema' => 'Romulo',
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
            'cotiz.api_oportunidad_encontrada.sync_wake_espera_seg' => 0,
            'cotiz.api_oportunidad_encontrada.sync_wake_poll_max_seg' => 0,
        ]);

        $sinPreview = OportunidadEncontrada::query()->create([
            'codigo' => '9001-3-COT26',
            'nombre' => 'Sin preview',
            'region' => 13,
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => true,
            'vinculo_preview_json' => null,
            'fecha_cierre' => now()->addDays(3),
        ]);

        Http::fake([
            'cotiza.reicol.cl/*' => Http::response('ok', 200),
        ]);

        $relay = $this->app->make(OportunidadEncontradaRelayService::class);
        $prep = $relay->prepararSyncPorLotes('vinculaciones');

        $this->assertSame(0, $prep['reenvio_total']);
        $this->assertSame(1, $relay->contarVinculosLocalesSinPreview());

        $sinPreview->refresh();
        $this->assertFalse((bool) $sinPreview->sync_par_ok);
        $this->assertStringContainsString('Sin preview', (string) $sinPreview->sync_par_error);
        $this->assertSame('omitido', $sinPreview->estadoSyncParUi());
    }

    public function test_pipeline_sin_vinculacion_interna_omite_sync_vinculaciones(): void
    {
        config([
            'cotiz.sistema' => 'Romulo',
            'cotiz.mercadopublico.analisis_admin_habilitado' => true,
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
            'cotiz.api_oportunidad_encontrada.sync_wake_espera_seg' => 0,
        ]);

        Http::fake([
            'cotiza.reicol.cl/up' => Http::response('ok', 200),
            'cotiza.reicol.cl/api/v1/oportunidad-encontrada' => Http::response([
                'resultado' => 'OK',
                'recibidos' => 1,
            ], 200),
        ]);

        $relay = $this->app->make(OportunidadEncontradaRelayService::class);
        $relay->encolarPendiente([
            [
                'codigo' => '5000-1-COT26',
                'nombre' => 'Solo cotiz',
                'fecha_busqueda' => '2026-07-16',
                'palabras_coinciden' => ['papel'],
                'vinculo_completo' => false,
            ],
        ], 'peer down', OportunidadEncontradaRelayService::ACCION_GRABA);
        $relay->encolarPendiente([
            [
                'codigo' => '5000-2-COT26',
                'nombre' => 'Con vinculo',
                'fecha_busqueda' => '2026-07-16',
                'palabras_coinciden' => ['papel'],
                'vinculo_completo' => true,
                'productos_vinculados' => 2,
                'porcentaje_vinculo' => 100,
            ],
        ], 'peer down', OportunidadEncontradaRelayService::ACCION_VINCULO);

        $resultado = $relay->sincronizarPipelineTrasVinculacion('búsqueda-sin-vinculo', incluirVinculaciones: false);

        $this->assertTrue($resultado['ok']);
        $this->assertStringContainsString('vinculaciones omitidas', $resultado['mensaje']);
        $this->assertDatabaseMissing('oportunidad_encontrada_sync_pendientes', [
            'accion' => OportunidadEncontradaRelayService::ACCION_GRABA,
        ]);
        $this->assertDatabaseHas('oportunidad_encontrada_sync_pendientes', [
            'accion' => OportunidadEncontradaRelayService::ACCION_VINCULO,
        ]);
    }

    public function test_ultimo_proceso_sync_par_expone_inicio_fin_y_duracion(): void
    {
        config([
            'cotiz.sistema' => 'Romulo',
            'cotiz.mercadopublico.analisis_admin_habilitado' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-08-22 23:00:00', 'America/Santiago'));

        $relay = $this->app->make(OportunidadEncontradaRelayService::class);
        $relay->iniciarProcesoAcumulado(OportunidadEncontradaRelayService::ACCION_GRABA);

        $enCurso = $relay->resumenSyncPar()['cotizaciones']['ultimo_proceso'];
        $this->assertTrue($enCurso['en_progreso']);
        $this->assertNotEmpty($enCurso['inicio']);
        $this->assertNull($enCurso['fin']);
        $inicio = $enCurso['inicio'];

        Carbon::setTestNow(Carbon::parse('2026-08-22 23:01:00', 'America/Santiago'));
        $relay->registrarLoteProcesado(
            OportunidadEncontradaRelayService::ACCION_GRABA,
            2,
            0,
            ['2721-385-COT26'],
            false,
        );

        $parcial = $relay->resumenSyncPar()['cotizaciones']['ultimo_proceso'];
        $this->assertTrue($parcial['en_progreso']);
        $this->assertSame($inicio, $parcial['inicio']);
        $this->assertNull($parcial['fin']);
        $this->assertSame(60, $parcial['duracion_segundos']);

        Carbon::setTestNow(Carbon::parse('2026-08-22 23:02:30', 'America/Santiago'));
        $relay->registrarLoteProcesado(
            OportunidadEncontradaRelayService::ACCION_GRABA,
            1,
            0,
            ['2721-386-COT26'],
            true,
        );

        $cerrado = $relay->resumenSyncPar()['cotizaciones']['ultimo_proceso'];
        $this->assertFalse($cerrado['en_progreso']);
        $this->assertSame($inicio, $cerrado['inicio']);
        $this->assertNotEmpty($cerrado['fin']);
        $this->assertSame(150, $cerrado['duracion_segundos']);
        $this->assertSame('2m 30s', $cerrado['duracion_texto']);
        $this->assertSame(3, $cerrado['procesados']);
    }
}
