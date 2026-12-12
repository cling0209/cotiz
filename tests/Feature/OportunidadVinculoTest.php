<?php

namespace Tests\Feature;

use App\Jobs\ProcessOportunidadPipelineTrasVinculoJob;
use App\Jobs\ProcessOportunidadVinculoJob;
use App\Models\Maeprod;
use App\Models\MaeprodFrase;
use App\Models\OportunidadEncontrada;
use App\Models\OportunidadVinculoCorrida;
use App\Models\User;
use App\Services\OportunidadEncontradaRelayService;
use App\Services\OportunidadVinculoService;
use Database\Seeders\FamprodSeeder;
use Database\Seeders\GramajeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OportunidadVinculoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.analisis_admin_habilitado' => true,
            'cotiz.mercadopublico.ticket' => 'ticket-test',
            'cotiz.mercadopublico.base_url' => 'https://api2.mercadopublico.cl',
            'cotiz.mercadopublico.regiones' => [3, 13],
            'cotiz.mercadopublico.fecha_inicio_busqueda' => '2026-07-14',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-07-16 12:00:00', 'America/Santiago'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_iniciar_tras_busqueda_encola_en_orden_de_regiones(): void
    {
        Queue::fake();

        OportunidadEncontrada::query()->create([
            'codigo' => 'B-RM-001',
            'nombre' => 'Metropolitana',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 1,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(3),
        ]);
        OportunidadEncontrada::query()->create([
            'codigo' => 'A-AT-001',
            'nombre' => 'Atacama',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'fecha_busqueda' => '2026-07-15',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(3),
        ]);
        // Cerrada: no debe entrar al plan.
        OportunidadEncontrada::query()->create([
            'codigo' => 'Z-CLOSED',
            'nombre' => 'Cerrada',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->subHour(),
        ]);
        // Tomada: no debe entrar al plan.
        OportunidadEncontrada::query()->create([
            'codigo' => 'Z-TOMADA',
            'nombre' => 'Tomada',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(3),
        ]);
        \App\Models\OportunidadTomada::query()->create([
            'codigo' => 'Z-TOMADA',
            'usuario' => 'admin',
            'tomada_at' => now(),
        ]);

        $corrida = $this->app->make(OportunidadVinculoService::class)
            ->iniciarTrasBusqueda('2026-07-16', 'admin');

        $this->assertNotNull($corrida);
        $this->assertSame('running', $corrida->estado);
        $plan = $corrida->plan_json;
        $this->assertCount(2, $plan);
        $this->assertSame('A-AT-001', $plan[0]['codigo']);
        $this->assertSame('B-RM-001', $plan[1]['codigo']);
        $codigos = array_column($plan, 'codigo');
        $this->assertNotContains('Z-CLOSED', $codigos);
        $this->assertNotContains('Z-TOMADA', $codigos);

        Queue::assertPushed(ProcessOportunidadVinculoJob::class);
    }

    public function test_asegurar_tras_busqueda_completa_reencola_si_hay_pendientes(): void
    {
        Queue::fake();

        OportunidadEncontrada::query()->create([
            'codigo' => 'C-AT-009',
            'nombre' => 'Atacama',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'fecha_busqueda' => '2026-07-14',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(2),
        ]);

        $corrida = $this->app->make(OportunidadVinculoService::class)
            ->asegurarTrasBusquedaCompletada('2026-07-16', 'admin');

        $this->assertNotNull($corrida);
        $this->assertSame('running', $corrida->estado);
        $this->assertSame('C-AT-009', $corrida->plan_json[0]['codigo']);
        Queue::assertPushed(ProcessOportunidadVinculoJob::class);
    }

    public function test_finalizar_vinculo_encadena_si_quedan_pendientes(): void
    {
        Queue::fake();

        OportunidadEncontrada::query()->create([
            'codigo' => 'CHAIN-NEW-001',
            'nombre' => 'Pendiente nueva',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(2),
        ]);

        $corrida = OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subMinutes(5),
            'estado' => OportunidadVinculoService::ESTADO_RUNNING,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'plan_json' => [
                [
                    'codigo' => 'ALREADY-OK',
                    'region' => 3,
                    'region_nombre' => 'Atacama',
                    'estado' => 'ok',
                ],
            ],
            'errores_json' => [],
            'mensaje' => 'Vinculadas 1/1…',
        ]);

        $continua = $this->app->make(OportunidadVinculoService::class)->procesarPaso($corrida);

        $this->assertFalse($continua);
        $corrida->refresh();
        $this->assertSame(OportunidadVinculoService::ESTADO_COMPLETED, $corrida->estado);

        $encadenada = OportunidadVinculoCorrida::query()
            ->where('id', '>', $corrida->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($encadenada);
        $this->assertSame(OportunidadVinculoService::ESTADO_RUNNING, $encadenada->estado);
        $this->assertSame('CHAIN-NEW-001', $encadenada->plan_json[0]['codigo'] ?? null);
        $this->assertTrue((bool) ($encadenada->errores_json[0]['encadenada'] ?? false));
        Queue::assertPushed(ProcessOportunidadVinculoJob::class, fn ($job) => $job->corridaId === $encadenada->id);
    }

    public function test_finalizar_con_cola_diferida_no_sincroniza_en_el_mismo_proceso(): void
    {
        config(['queue.default' => 'redis']);
        Queue::fake();

        $this->mock(OportunidadEncontradaRelayService::class, function ($mock) {
            $mock->shouldNotReceive('sincronizarPipelineTrasVinculacion');
        });

        $corrida = OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subMinutes(5),
            'estado' => OportunidadVinculoService::ESTADO_RUNNING,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'plan_json' => [
                [
                    'codigo' => 'YA-OK',
                    'region' => 3,
                    'region_nombre' => 'Atacama',
                    'estado' => 'ok',
                ],
            ],
            'errores_json' => [],
            'mensaje' => 'Vinculadas 1/1…',
        ]);

        $this->app->make(OportunidadVinculoService::class)->procesarPaso($corrida);

        $corrida->refresh();
        $this->assertSame(OportunidadVinculoService::ESTADO_COMPLETED, $corrida->estado);
        Queue::assertPushed(
            ProcessOportunidadPipelineTrasVinculoJob::class,
            fn ($job) => $job->corridaId === $corrida->id,
        );
    }

    public function test_finalizar_vinculo_encadenado_no_abre_tercera_corrida(): void
    {
        Queue::fake();

        OportunidadEncontrada::query()->create([
            'codigo' => 'CHAIN-STUCK-001',
            'nombre' => 'Sigue pendiente',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(2),
        ]);

        $corrida = OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subMinutes(5),
            'estado' => OportunidadVinculoService::ESTADO_RUNNING,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 1,
            'plan_json' => [
                [
                    'codigo' => 'CHAIN-STUCK-001',
                    'region' => 3,
                    'region_nombre' => 'Atacama',
                    'estado' => 'failed',
                    'error' => 'timeout',
                ],
            ],
            'errores_json' => [['encadenada' => true]],
            'mensaje' => 'Vinculadas 1/1…',
        ]);

        $antes = OportunidadVinculoCorrida::query()->count();
        $continua = $this->app->make(OportunidadVinculoService::class)->procesarPaso($corrida);

        $this->assertFalse($continua);
        $this->assertSame($antes, OportunidadVinculoCorrida::query()->count());
        Queue::assertNotPushed(ProcessOportunidadVinculoJob::class);
    }

    public function test_asegurar_tras_busqueda_no_reabre_encadenada_si_solo_quedan_fallidas_mp(): void
    {
        Queue::fake();

        OportunidadEncontrada::query()->create([
            'codigo' => 'LOOP-FAIL-001',
            'nombre' => 'Sigue fallida MP',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'vinculo_error' => 'Mercado Público no respondió a tiempo (HTTP 504 Gateway Timeout).',
            'fecha_cierre' => now()->addDays(2),
        ]);

        OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subMinutes(5),
            'fin' => now()->subMinute(),
            'estado' => OportunidadVinculoService::ESTADO_COMPLETED,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 1,
            'plan_json' => [
                [
                    'codigo' => 'LOOP-FAIL-001',
                    'region' => 3,
                    'region_nombre' => 'Atacama',
                    'estado' => 'failed',
                    'error' => '504',
                ],
            ],
            'errores_json' => [['encadenada' => true]],
            'mensaje' => 'Vinculación terminada con 1 fallo(s).',
        ]);

        $antes = OportunidadVinculoCorrida::query()->count();
        $corrida = $this->app->make(OportunidadVinculoService::class)
            ->asegurarTrasBusquedaCompletada('2026-07-16', 'admin');

        $this->assertNull($corrida);
        $this->assertSame($antes, OportunidadVinculoCorrida::query()->count());
        Queue::assertNotPushed(ProcessOportunidadVinculoJob::class);
    }

    public function test_interrupcion_worker_falla_paso_y_sigue_con_el_siguiente(): void
    {
        Queue::fake();

        $corrida = OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subMinutes(2),
            'estado' => OportunidadVinculoService::ESTADO_RUNNING,
            'total_pasos' => 2,
            'pasos_procesados' => 0,
            'pasos_fallidos' => 0,
            'plan_json' => [
                [
                    'codigo' => 'SKIP-ERR-001',
                    'region' => 3,
                    'region_nombre' => 'Atacama',
                    'estado' => 'running',
                    'inicio' => now()->subMinute()->toIso8601String(),
                ],
                [
                    'codigo' => 'NEXT-OK-001',
                    'region' => 3,
                    'region_nombre' => 'Atacama',
                    'estado' => 'pending',
                ],
            ],
            'errores_json' => [['encadenada' => true]],
            'mensaje' => 'Vinculando SKIP-ERR-001…',
        ]);

        $this->app->make(OportunidadVinculoService::class)
            ->continuarTrasInterrupcionWorker($corrida->id, 'HTTP 504 Gateway Timeout');

        $corrida->refresh();
        $plan = is_array($corrida->plan_json) ? $corrida->plan_json : [];
        $this->assertSame(OportunidadVinculoService::ESTADO_RUNNING, $corrida->estado);
        $this->assertSame('failed', $plan[0]['estado'] ?? null);
        $this->assertSame('pending', $plan[1]['estado'] ?? null);
        Queue::assertPushed(ProcessOportunidadVinculoJob::class, fn ($job) => $job->corridaId === $corrida->id);
    }

    public function test_iniciar_vinculo_endpoint_manual(): void
    {
        Queue::fake();

        $user = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => 'D-AT-010',
            'nombre' => 'Atacama',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(2),
        ]);

        \App\Models\OportunidadBusquedaCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subHour(),
            'fin' => now()->subMinutes(5),
            'estado' => \App\Services\OportunidadBusquedaService::ESTADO_COMPLETED,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'oportunidades_encontradas' => 1,
            'plan_json' => [],
            'errores_json' => [],
            'mensaje' => 'Búsqueda terminada.',
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.oportunidades.para-cotizar.iniciar-vinculo'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('corrida.vinculo.estado', 'running')
            ->assertJsonPath('corrida.vinculo.total_pasos', 1);

        Queue::assertPushed(ProcessOportunidadVinculoJob::class);
    }

    public function test_estado_reencola_vinculo_si_busqueda_completa_con_pendientes(): void
    {
        Queue::fake();

        $user = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => 'E-AT-011',
            'nombre' => 'Atacama',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(2),
        ]);

        \App\Models\OportunidadBusquedaCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subHour(),
            'fin' => now()->subMinutes(5),
            'estado' => \App\Services\OportunidadBusquedaService::ESTADO_COMPLETED,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'oportunidades_encontradas' => 1,
            'plan_json' => [],
            'errores_json' => [],
            'mensaje' => 'Búsqueda terminada.',
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.oportunidades.para-cotizar.estado'))
            ->assertOk()
            ->assertJsonPath('corrida.vinculo.estado', 'running');

        Queue::assertPushed(ProcessOportunidadVinculoJob::class);
    }

    public function test_aviso_pendientes_cuando_no_hay_corrida_de_vinculo(): void
    {
        OportunidadEncontrada::query()->create([
            'codigo' => 'F-AT-012',
            'nombre' => 'Atacama',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(2),
        ]);

        $aviso = $this->app->make(OportunidadVinculoService::class)
            ->avisoPendientes('2026-07-16');

        $this->assertNotNull($aviso);
        $this->assertSame(1, $aviso['pendientes']);
        $this->assertTrue($aviso['puede_iniciar']);
    }

    public function test_vincular_codigo_marca_completo_y_porcentaje(): void
    {
        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil*' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '607603-40-COT26',
                    'nombre' => 'Sillas escritorio',
                    'institucion' => [
                        'organismo_comprador' => 'UNIVERSIDAD DE ATACAMA',
                        'region' => 3,
                    ],
                    'productos_solicitados' => [
                        [
                            'codigo_producto' => '111',
                            'nombre' => 'Silla escritorio',
                            'descripcion' => 'Silla escritorio ergonómica',
                            'cantidad' => 10,
                        ],
                        [
                            'codigo_producto' => '222',
                            'nombre' => 'Producto raro xyz',
                            'descripcion' => 'Producto raro xyz sin match',
                            'cantidad' => 1,
                        ],
                    ],
                ],
            ]),
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '607603-40-COT26',
            'nombre' => 'Sillas',
            'region' => 3,
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(3),
        ]);

        $resultado = $this->app->make(OportunidadVinculoService::class)
            ->vincularCodigo('607603-40-COT26', '2026-07-16');

        $this->assertSame(2, $resultado['total']);
        $this->assertDatabaseHas('oportunidad_encontradas', [
            'codigo' => '607603-40-COT26',
            'vinculo_completo' => true,
            'cantidad_productos' => 2,
        ]);

        $row = OportunidadEncontrada::query()->where('codigo', '607603-40-COT26')->first();
        $this->assertTrue((bool) $row->vinculo_completo);
        $this->assertNotNull($row->porcentaje_vinculo);
        $this->assertIsArray($row->vinculo_preview_json);
        $this->assertArrayHasKey('lineas', $row->vinculo_preview_json);
        $this->assertCount(2, $row->vinculo_preview_json['lineas']);

        $cache = $this->app->make(OportunidadVinculoService::class)
            ->previewCacheado('607603-40-COT26');
        $this->assertNotNull($cache);
        $this->assertTrue($cache['desde_cache']);
        $this->assertCount(2, $cache['lineas']);

        $guardado = $this->app->make(OportunidadVinculoService::class)
            ->previewGuardado('607603-40-COT26');
        $this->assertNotNull($guardado);
        $this->assertSame('607603-40-COT26', $guardado['codigo']);
        $this->assertCount(2, $guardado['lineas']);

        $user = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);
        $this->actingAs($user)
            ->getJson(route('admin.oportunidades.para-cotizar.detalle-vinculo', [
                'codigo' => '607603-40-COT26',
            ]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('codigo', '607603-40-COT26')
            ->assertJsonCount(2, 'lineas');
    }

    public function test_detalle_vinculo_muestra_productos_mp_sin_preview_cache(): void
    {
        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil*' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '873233-66-COT26',
                    'nombre' => 'ADQUISICIÓN DE SILLAS DE ESCRITORIO',
                    'institucion' => [
                        'organismo_comprador' => 'POLICLINICO',
                        'region' => 3,
                    ],
                    'productos_solicitados' => [
                        [
                            'codigo_producto' => '111',
                            'nombre' => 'Silla escritorio',
                            'descripcion' => 'Silla escritorio ergonómica',
                            'cantidad' => 10,
                        ],
                        [
                            'codigo_producto' => '222',
                            'nombre' => 'Silla visita',
                            'descripcion' => 'Silla visita',
                            'cantidad' => 5,
                        ],
                    ],
                ],
            ]),
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '873233-66-COT26',
            'nombre' => 'Sillas',
            'region' => 3,
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'cantidad_productos' => 2,
            'productos_vinculados' => 0,
            'porcentaje_vinculo' => 0,
            'vinculo_preview_json' => null,
            'fecha_cierre' => now()->addDays(3),
        ]);

        $user = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.oportunidades.para-cotizar.detalle-vinculo', [
                'codigo' => '873233-66-COT26',
            ]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('codigo', '873233-66-COT26')
            ->assertJsonPath('cantidad_productos', 2)
            ->assertJsonCount(2, 'lineas');
    }

    public function test_plan_incluye_cerradas_sin_preview_por_fallo_mp(): void
    {
        Queue::fake();

        OportunidadEncontrada::query()->create([
            'codigo' => 'FAKE-0PCT-001',
            'nombre' => 'Sin preview por fallo MP',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => true,
            'productos_vinculados' => 0,
            'porcentaje_vinculo' => 0,
            'cantidad_productos' => 2,
            'vinculo_preview_json' => null,
            'fecha_cierre' => now()->addDays(3),
        ]);

        $corrida = $this->app->make(OportunidadVinculoService::class)
            ->iniciarTrasBusqueda('2026-07-16', 'admin');

        $this->assertNotNull($corrida);
        $plan = $corrida->plan_json;
        $this->assertCount(1, $plan);
        $this->assertSame('FAKE-0PCT-001', $plan[0]['codigo']);
    }

    public function test_plan_excluye_fallidas_con_vinculo_error(): void
    {
        Queue::fake();

        OportunidadEncontrada::query()->create([
            'codigo' => 'FAIL-504-001',
            'nombre' => 'Fallida MP',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'vinculo_error' => 'Mercado Público no respondió a tiempo (HTTP 504 Gateway Timeout).',
            'fecha_cierre' => now()->addDays(2),
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => 'SIGUIENTE-001',
            'nombre' => 'Siguiente pendiente',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(2),
        ]);

        $detalle = $this->app->make(OportunidadVinculoService::class)
            ->iniciarConDetalle('2026-07-16', 'admin', false);

        $corrida = $detalle['corrida'];
        $this->assertNotNull($corrida);
        $plan = $corrida->plan_json;
        $this->assertCount(1, $plan);
        $this->assertSame('SIGUIENTE-001', $plan[0]['codigo']);
    }

    public function test_corrida_encadenada_incluye_fallidas_mp_reintento(): void
    {
        Queue::fake();

        OportunidadEncontrada::query()->create([
            'codigo' => 'FAIL-ENC-001',
            'nombre' => 'Fallida MP',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'vinculo_error' => 'Mercado Público no respondió a tiempo (HTTP 504 Gateway Timeout).',
            'fecha_cierre' => now()->addDays(2),
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => 'PEND-ENC-001',
            'nombre' => 'Pendiente normal',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 1,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(2),
        ]);

        $detalle = $this->app->make(OportunidadVinculoService::class)
            ->iniciarConDetalle('2026-07-16', 'admin', true);

        $corrida = $detalle['corrida'];
        $this->assertNotNull($corrida);
        $codigos = array_column($corrida->plan_json, 'codigo');
        $this->assertContains('PEND-ENC-001', $codigos);
        $this->assertContains('FAIL-ENC-001', $codigos);
        $this->assertCount(2, $codigos);
        $this->assertTrue((bool) ($corrida->errores_json[0]['encadenada'] ?? false));
    }

    public function test_iniciar_tras_busqueda_incluye_fallidas_mp(): void
    {
        Queue::fake();

        OportunidadEncontrada::query()->create([
            'codigo' => 'FAIL-AFTER-SEARCH-001',
            'nombre' => 'Fallida MP tras búsqueda',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'vinculo_error' => 'Mercado Público no respondió a tiempo (HTTP 504 Gateway Timeout).',
            'fecha_cierre' => now()->addDays(2),
        ]);

        $corrida = $this->app->make(OportunidadVinculoService::class)
            ->iniciarTrasBusqueda('2026-07-16', 'admin');

        $this->assertNotNull($corrida);
        $codigos = array_column($corrida->plan_json, 'codigo');
        $this->assertContains('FAIL-AFTER-SEARCH-001', $codigos);
        $this->assertTrue((bool) ($corrida->errores_json[0]['encadenada'] ?? false));
    }

    public function test_finalizar_vinculo_encadena_si_solo_quedan_fallidas(): void
    {
        Queue::fake();

        OportunidadEncontrada::query()->create([
            'codigo' => 'ONLY-FAIL-001',
            'nombre' => 'Solo fallida',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'vinculo_error' => 'Mercado Público no respondió a tiempo (HTTP 504 Gateway Timeout).',
            'fecha_cierre' => now()->addDays(2),
        ]);

        $corrida = OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subMinutes(3),
            'estado' => OportunidadVinculoService::ESTADO_RUNNING,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 1,
            'plan_json' => [
                [
                    'codigo' => 'OTHER-OK-001',
                    'region' => 3,
                    'region_nombre' => 'Atacama',
                    'estado' => 'ok',
                ],
            ],
            'errores_json' => [],
            'mensaje' => 'Vinculadas 1/1…',
        ]);

        $continua = $this->app->make(OportunidadVinculoService::class)->procesarPaso($corrida);

        $this->assertFalse($continua);
        $corrida->refresh();
        $this->assertSame(OportunidadVinculoService::ESTADO_COMPLETED, $corrida->estado);

        $encadenada = OportunidadVinculoCorrida::query()
            ->where('id', '>', $corrida->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($encadenada);
        $this->assertSame('ONLY-FAIL-001', $encadenada->plan_json[0]['codigo'] ?? null);
        $this->assertTrue((bool) ($encadenada->errores_json[0]['encadenada'] ?? false));
        Queue::assertPushed(ProcessOportunidadVinculoJob::class, fn ($job) => $job->corridaId === $encadenada->id);
    }

    public function test_finalizar_vinculo_encadenado_no_abre_tercera_corrida_con_solo_fallidas(): void
    {
        Queue::fake();

        OportunidadEncontrada::query()->create([
            'codigo' => 'ONLY-FAIL-002',
            'nombre' => 'Solo fallida tras reintento',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'vinculo_error' => 'Mercado Público no respondió a tiempo (HTTP 504 Gateway Timeout).',
            'fecha_cierre' => now()->addDays(2),
        ]);

        $corrida = OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subMinutes(3),
            'estado' => OportunidadVinculoService::ESTADO_RUNNING,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 1,
            'plan_json' => [
                [
                    'codigo' => 'ONLY-FAIL-002',
                    'region' => 3,
                    'region_nombre' => 'Atacama',
                    'estado' => 'failed',
                    'error' => '504',
                ],
            ],
            'errores_json' => [['encadenada' => true]],
            'mensaje' => 'Vinculadas 1/1…',
        ]);

        $antes = OportunidadVinculoCorrida::query()->count();
        $continua = $this->app->make(OportunidadVinculoService::class)->procesarPaso($corrida);

        $this->assertFalse($continua);
        $this->assertSame($antes, OportunidadVinculoCorrida::query()->count());
        Queue::assertNotPushed(ProcessOportunidadVinculoJob::class);
    }

    public function test_asegurar_vinculo_codigo_marca_fallida_si_mp_falla(): void
    {
        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil*' => Http::response('timeout', 504),
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => 'FAIL-MP-001',
            'nombre' => 'Falla MP',
            'region' => 3,
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(3),
        ]);

        $resultado = $this->app->make(OportunidadVinculoService::class)
            ->asegurarVinculoCodigo('FAIL-MP-001');

        $this->assertFalse($resultado['ok']);
        $this->assertNotEmpty($resultado['error']);
        $this->assertDatabaseHas('oportunidad_encontradas', [
            'codigo' => 'FAIL-MP-001',
            'vinculo_completo' => false,
        ]);
        $row = OportunidadEncontrada::query()->where('codigo', 'FAIL-MP-001')->first();
        $this->assertSame('fallida', $row->estadoVinculoUi());
        $this->assertNotEmpty($row->vinculo_error);
    }

    public function test_vincular_codigo_actualiza_fila_de_dia_anterior(): void
    {
        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil*' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '2568-40-COT26',
                    'nombre' => 'Sillas',
                    'institucion' => [
                        'organismo_comprador' => 'CORP',
                        'region' => 6,
                    ],
                    'productos_solicitados' => [
                        [
                            'codigo_producto' => '1',
                            'nombre' => 'Silla',
                            'descripcion' => 'Silla escritorio',
                            'cantidad' => 1,
                        ],
                    ],
                ],
            ]),
        ]);

        // Encontrada en día anterior al de la corrida de vinculación.
        OportunidadEncontrada::query()->create([
            'codigo' => '2568-40-COT26',
            'nombre' => 'Sillas de escritorio',
            'region' => 6,
            'nombre_region' => "O'Higgins",
            'fecha_busqueda' => '2026-07-15',
            'indice_region_config' => 2,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(3),
        ]);

        $this->app->make(OportunidadVinculoService::class)
            ->vincularCodigo('2568-40-COT26', '2026-07-18');

        $row = OportunidadEncontrada::query()->where('codigo', '2568-40-COT26')->firstOrFail();
        $this->assertTrue((bool) $row->vinculo_completo);
        $this->assertSame('2026-07-15', Carbon::parse($row->fecha_busqueda)->toDateString());
    }

    public function test_estado_busqueda_incluye_vinculo(): void
    {
        $user = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        \App\Models\OportunidadBusquedaCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subMinutes(10),
            'fin' => now()->subMinutes(5),
            'estado' => \App\Services\OportunidadBusquedaService::ESTADO_COMPLETED,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'oportunidades_encontradas' => 0,
            'plan_json' => [
                [
                    'frase' => '(todas)',
                    'region' => 3,
                    'region_nombre' => 'Atacama',
                    'estado' => 'ok',
                    'intentos' => 1,
                    'encontradas' => 2,
                    'duracion_segundos' => 5,
                ],
            ],
            'errores_json' => [],
            'mensaje' => 'Búsqueda terminada.',
        ]);

        OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subMinute(),
            'estado' => OportunidadVinculoService::ESTADO_RUNNING,
            'total_pasos' => 2,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'plan_json' => [
                [
                    'codigo' => 'A-AT-001',
                    'region' => 3,
                    'region_nombre' => 'Atacama',
                    'estado' => 'ok',
                ],
                [
                    'codigo' => 'A-AT-002',
                    'region' => 3,
                    'region_nombre' => 'Atacama',
                    'estado' => 'pending',
                ],
            ],
            'errores_json' => [],
            'mensaje' => 'Vinculando…',
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.oportunidades.para-cotizar.estado'))
            ->assertOk()
            ->assertJsonPath('corrida.vinculo.estado', 'running')
            ->assertJsonPath('corrida.vinculo.total_pasos', 2)
            ->assertJsonPath('corrida.vinculo.progreso_por_region.3.hechos', 1)
            ->assertJsonPath('corrida.vinculo.progreso_por_region.3.total', 2)
            ->assertJsonPath('corrida.vinculo.progreso_por_region.3.porcentaje', 50)
            ->assertJsonPath('corrida.vinculo.progreso_por_region.3.region', 3)
            ->assertJsonPath('corrida.vinculo.progreso_por_region.3.region_nombre', 'Atacama')
            ->assertJsonPath('corrida.vinculo.progreso_por_region.3.indice_region_config', 0)
            ->assertJsonPath('corrida.vinculo.progreso_regiones.0.region', 3)
            ->assertJsonPath('corrida.vinculo.progreso_regiones.0.indice_region_config', 0)
            ->assertJsonPath('corrida.vinculo.ultimo_error', null);
    }

    public function test_estado_vinculo_incluye_contador_fallidas_mp_por_region(): void
    {
        Queue::fake();

        $user = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        \App\Models\OportunidadBusquedaCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subMinutes(10),
            'fin' => now()->subMinutes(5),
            'estado' => \App\Services\OportunidadBusquedaService::ESTADO_COMPLETED,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'oportunidades_encontradas' => 1,
            'plan_json' => [],
            'errores_json' => [],
            'mensaje' => 'Búsqueda terminada.',
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => 'FAIL-RM-001',
            'nombre' => 'Fallida RM',
            'region' => 13,
            'nombre_region' => 'Región Metropolitana de Santiago',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'vinculo_error' => 'Mercado Público no respondió a tiempo (HTTP 504 Gateway Timeout).',
            'fecha_cierre' => now()->addDays(2),
        ]);

        OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subMinute(),
            'fin' => now(),
            'estado' => OportunidadVinculoService::ESTADO_COMPLETED,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 1,
            'plan_json' => [
                [
                    'codigo' => 'FAIL-RM-001',
                    'region' => 13,
                    'region_nombre' => 'Región Metropolitana de Santiago',
                    'estado' => 'failed',
                    'error' => '504',
                ],
            ],
            'errores_json' => [],
            'mensaje' => 'Vinculación terminada con 1 fallo(s).',
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.oportunidades.para-cotizar.estado'))
            ->assertOk()
            ->assertJsonPath('corrida.vinculo.fallidas_mp_total', 1)
            ->assertJsonPath('corrida.vinculo.progreso_por_region.13.no_vinculadas_mp', 1)
            ->assertJsonPath('corrida.vinculo.progreso_regiones.0.no_vinculadas_mp', 1);
    }

    public function test_estado_vinculo_expone_ultimo_error_y_duracion(): void
    {
        $inicio = now()->subMinutes(3);
        $fin = now()->subMinute();
        OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => $inicio,
            'fin' => $fin,
            'estado' => OportunidadVinculoService::ESTADO_COMPLETED,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 1,
            'plan_json' => [
                ['codigo' => 'ERR-1-COT26', 'region' => 3, 'estado' => 'failed'],
            ],
            'errores_json' => [
                ['codigo' => 'ERR-1-COT26', 'error' => 'timeout MP', 'at' => now()->toIso8601String()],
            ],
            'mensaje' => 'Vinculación terminada con errores.',
        ]);

        $estado = $this->app->make(OportunidadVinculoService::class)->estado();

        $this->assertSame('timeout MP', $estado['ultimo_error']['mensaje'] ?? null);
        $this->assertSame('ERR-1-COT26', $estado['ultimo_error']['codigo'] ?? null);
        $this->assertSame(120, (int) $estado['duracion_segundos']);
        $this->assertNotEmpty($estado['duracion_texto']);
        $this->assertNotNull($estado['fin']);
    }

    public function test_estado_reencola_vinculo_colgado_sin_job(): void
    {
        config([
            'cotiz.mercadopublico.oportunidad_corrida_stalled_segundos' => 60,
            'queue.default' => 'database',
        ]);
        Queue::fake();

        $user = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        \App\Models\OportunidadBusquedaCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subHours(2),
            'fin' => now()->subHour(),
            'estado' => \App\Services\OportunidadBusquedaService::ESTADO_COMPLETED,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'oportunidades_encontradas' => 1,
            'plan_json' => [
                ['frase' => '(todas)', 'region' => 3, 'estado' => 'ok', 'intentos' => 1, 'encontradas' => 1],
            ],
            'errores_json' => [],
            'mensaje' => 'Búsqueda terminada.',
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '2324-684-COT26',
            'fecha_busqueda' => '2026-07-16',
            'region' => 3,
            'nombre_region' => 'Atacama',
            'indice_region_config' => 0,
            'nombre' => 'Cotización colgada',
            'vinculo_completo' => false,
        ]);

        $corrida = OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subHour(),
            'estado' => OportunidadVinculoService::ESTADO_RUNNING,
            'total_pasos' => 2,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'plan_json' => [
                [
                    'codigo' => 'A-AT-001',
                    'region' => 3,
                    'region_nombre' => 'Atacama',
                    'estado' => 'ok',
                ],
                [
                    'codigo' => '2324-684-COT26',
                    'region' => 3,
                    'region_nombre' => 'Atacama',
                    'estado' => 'running',
                    'inicio' => now()->subMinutes(10)->toIso8601String(),
                ],
            ],
            'errores_json' => [],
            'mensaje' => 'Vinculando 2324-684-COT26 (2/2)…',
        ]);
        OportunidadVinculoCorrida::query()->whereKey($corrida->id)->update([
            'updated_at' => now()->subMinutes(5),
        ]);
        $corrida->refresh();

        $this->actingAs($user)
            ->getJson(route('admin.oportunidades.para-cotizar.estado'))
            ->assertOk();

        $corrida->refresh();
        $this->assertSame(OportunidadVinculoService::ESTADO_COMPLETED, $corrida->estado);
        $plan = is_array($corrida->plan_json) ? $corrida->plan_json : [];
        $this->assertSame('failed', $plan[1]['estado'] ?? null);
        $this->assertFalse((bool) OportunidadEncontrada::query()->where('codigo', '2324-684-COT26')->value('vinculo_completo'));
        $this->assertNotEmpty(OportunidadEncontrada::query()->where('codigo', '2324-684-COT26')->value('vinculo_error'));
        Queue::assertNotPushed(ProcessOportunidadVinculoJob::class, fn ($job) => $job->corridaId === $corrida->id);
    }

    public function test_estado_reencola_vinculo_con_pasos_pendientes(): void
    {
        config([
            'cotiz.mercadopublico.oportunidad_corrida_stalled_segundos' => 60,
            'queue.default' => 'database',
        ]);
        Queue::fake();

        $user = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        \App\Models\OportunidadBusquedaCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subHours(2),
            'fin' => now()->subHour(),
            'estado' => \App\Services\OportunidadBusquedaService::ESTADO_COMPLETED,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'oportunidades_encontradas' => 0,
            'plan_json' => [
                ['frase' => '(todas)', 'region' => 3, 'estado' => 'ok', 'intentos' => 1, 'encontradas' => 0],
            ],
            'errores_json' => [],
            'mensaje' => 'Búsqueda terminada.',
        ]);

        $corrida = OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subHour(),
            'estado' => OportunidadVinculoService::ESTADO_RUNNING,
            'total_pasos' => 3,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'plan_json' => [
                [
                    'codigo' => 'A-AT-001',
                    'region' => 3,
                    'estado' => 'ok',
                ],
                [
                    'codigo' => 'A-AT-002',
                    'region' => 3,
                    'estado' => 'running',
                    'inicio' => now()->subMinutes(10)->toIso8601String(),
                ],
                [
                    'codigo' => 'A-AT-003',
                    'region' => 3,
                    'estado' => 'pending',
                ],
            ],
            'errores_json' => [],
            'mensaje' => 'Vinculando A-AT-002 (2/3)…',
        ]);
        OportunidadVinculoCorrida::query()->whereKey($corrida->id)->update([
            'updated_at' => now()->subMinutes(5),
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.oportunidades.para-cotizar.estado'))
            ->assertOk()
            ->assertJsonPath('corrida.vinculo.estado', 'running');

        Queue::assertPushed(ProcessOportunidadVinculoJob::class, fn ($job) => $job->corridaId === $corrida->id);

        $corrida->refresh();
        $plan = is_array($corrida->plan_json) ? $corrida->plan_json : [];
        $this->assertSame('failed', $plan[1]['estado'] ?? null);
        $this->assertSame('pending', $plan[2]['estado'] ?? null);
    }

    public function test_cancelar_vinculo_permite_reiniciar(): void
    {
        Queue::fake();

        $user = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        \App\Models\OportunidadBusquedaCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subHour(),
            'fin' => now()->subMinutes(10),
            'estado' => \App\Services\OportunidadBusquedaService::ESTADO_COMPLETED,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'oportunidades_encontradas' => 1,
            'plan_json' => [],
            'errores_json' => [],
            'mensaje' => 'Búsqueda terminada.',
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '1000-1-COT26',
            'nombre' => 'Pendiente',
            'region' => 3,
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(2),
        ]);

        $corrida = OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-16',
            'inicio' => now()->subMinutes(5),
            'estado' => OportunidadVinculoService::ESTADO_RUNNING,
            'total_pasos' => 2,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'plan_json' => [
                ['codigo' => 'A-OK-001', 'region' => 3, 'estado' => 'ok'],
                ['codigo' => '1000-1-COT26', 'region' => 3, 'estado' => 'running', 'inicio' => now()->toIso8601String()],
            ],
            'errores_json' => [],
            'mensaje' => 'Vinculando…',
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.oportunidades.para-cotizar.cancelar-vinculo'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('vinculo.estado', 'cancelled');

        $corrida->refresh();
        $this->assertSame(OportunidadVinculoService::ESTADO_CANCELLED, $corrida->estado);
        $plan = is_array($corrida->plan_json) ? $corrida->plan_json : [];
        $this->assertSame('ok', $plan[0]['estado'] ?? null);
        $this->assertSame('cancelled', $plan[1]['estado'] ?? null);

        $this->actingAs($user)
            ->postJson(route('admin.oportunidades.para-cotizar.iniciar-vinculo'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('corrida.vinculo.estado', 'running');

        Queue::assertPushed(ProcessOportunidadVinculoJob::class);
    }

    public function test_asegurar_vinculo_ya_procesado_no_refresca_frases(): void
    {
        $this->seed(GramajeSeeder::class);
        $this->seed(FamprodSeeder::class);

        Maeprod::query()->create([
            'prod_item' => 'MAT001',
            'prod_nombre' => 'MATERIAL EDUCATIVO',
            'prod_valor' => 1000,
            'prod_familia' => 'LIBR',
            'prod_gramaje' => 'unidad',
        ]);

        MaeprodFrase::query()->create([
            'prod_item' => 'MAT001',
            'frase' => 'material educativo',
            'frase_norm' => 'MATERIAL EDUCATIVO',
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '273-611-COT26',
            'nombre' => 'Material educativo',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 1,
            'vinculo_completo' => true,
            'cantidad_productos' => 2,
            'productos_vinculados' => 1,
            'porcentaje_vinculo' => 50,
            'vinculo_at' => now(),
            'fecha_cierre' => now()->addDays(3),
            'vinculo_preview_json' => [
                'cabecera' => ['codigo_cotizacion' => '273-611-COT26'],
                'lineas' => [
                    [
                        'id_agile' => '1',
                        'descripcion' => 'KIT MATERIAL EDUCATIVO BASICO',
                        'cantidad' => 2,
                        'categoria' => '',
                        'producto' => null,
                        'estado' => 'pendiente',
                        'es_sugerencia' => false,
                        'origen' => null,
                    ],
                ],
                'resumen' => [
                    'total' => 2,
                    'vinculados' => 1,
                    'pendientes' => 1,
                    'con_sugerencia' => 0,
                ],
            ],
        ]);

        $resultado = $this->app->make(OportunidadVinculoService::class)
            ->asegurarVinculoCodigo('273-611-COT26');

        $this->assertTrue($resultado['ok']);
        $this->assertTrue($resultado['ya_estaba']);
        $this->assertSame(0, $resultado['cambios_frase']);
        $this->assertSame(1, $resultado['vinculados']);
        $this->assertSame(50, $resultado['porcentaje']);

        $row = OportunidadEncontrada::query()->where('codigo', '273-611-COT26')->firstOrFail();
        $this->assertSame(1, (int) $row->productos_vinculados);
        $this->assertNull($row->vinculo_preview_json['lineas'][0]['producto'] ?? null);
    }

    public function test_asegurar_vinculo_importa_desde_par_sin_llamar_mp(): void
    {
        config([
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
            'cotiz.mercadopublico.ticket' => 'TICKET-TEST',
        ]);

        $preview = [
            'cabecera' => ['codigo_cotizacion' => '4323-127-COT26'],
            'lineas' => [
                [
                    'id_agile' => '1',
                    'descripcion' => 'Producto A',
                    'cantidad' => 1,
                    'producto' => ['codigo' => 'P1', 'nombre' => 'Prod'],
                    'estado' => 'vinculado',
                ],
            ],
            'resumen' => ['total' => 1, 'vinculados' => 1, 'pendientes' => 0],
        ];

        Http::fake([
            'cotiza.reicol.cl/api/v1/oportunidad-encontrada' => Http::response([
                'resultado' => 'OK',
                'encontrado' => true,
                'item' => [
                    'codigo' => '4323-127-COT26',
                    'nombre' => 'Cot desde par',
                    'vinculo_completo' => true,
                    'cantidad_productos' => 1,
                    'productos_vinculados' => 1,
                    'porcentaje_vinculo' => 100,
                    'vinculo_preview_json' => $preview,
                    'vinculo_at' => now()->toIso8601String(),
                    'fecha_busqueda' => '2026-07-10',
                ],
            ], 200),
            'api2.mercadopublico.cl/*' => Http::response('no debe llamarse', 500),
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '4323-127-COT26',
            'nombre' => 'Pendiente local',
            'region' => 13,
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(3),
        ]);

        $resultado = $this->app->make(OportunidadVinculoService::class)
            ->asegurarVinculoCodigo('4323-127-COT26');

        $this->assertTrue($resultado['ok']);
        $this->assertFalse($resultado['ya_estaba']);
        $this->assertTrue($resultado['desde_par']);
        $this->assertSame(1, $resultado['vinculados']);
        $this->assertSame(100, $resultado['porcentaje']);

        $row = OportunidadEncontrada::query()->where('codigo', '4323-127-COT26')->firstOrFail();
        $this->assertTrue((bool) $row->vinculo_completo);
        $this->assertSame('2026-07-16', $row->fecha_busqueda->toDateString());
        $this->assertSame('procesada', $row->estadoVinculoUi());

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'mercadopublico'));
    }

    public function test_asegurar_vinculo_cae_a_mp_si_par_no_tiene(): void
    {
        config([
            'cotiz.api_usuario.url' => 'https://cotiza.reicol.cl/api/v1/usuario',
            'cotiz.api_nota.user' => 'api',
            'cotiz.api_nota.password' => 'secret',
            'cotiz.mercadopublico.ticket' => 'TICKET-TEST',
        ]);

        Http::fake([
            'cotiza.reicol.cl/api/v1/oportunidad-encontrada' => Http::response([
                'resultado' => 'OK',
                'encontrado' => false,
                'item' => null,
            ], 200),
            'api2.mercadopublico.cl/v2/compra-agil*' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => 'PAR-FALLBACK-001',
                    'nombre' => 'Fallback MP',
                    'institucion' => [
                        'organismo_comprador' => 'CORP',
                        'region' => 13,
                    ],
                    'productos_solicitados' => [
                        [
                            'codigo_producto' => '1',
                            'nombre' => 'Item',
                            'descripcion' => 'Item uno',
                            'cantidad' => 1,
                        ],
                    ],
                ],
            ]),
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => 'PAR-FALLBACK-001',
            'nombre' => 'Sin vínculo',
            'region' => 13,
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 0,
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(3),
        ]);

        $resultado = $this->app->make(OportunidadVinculoService::class)
            ->asegurarVinculoCodigo('PAR-FALLBACK-001');

        $this->assertTrue($resultado['ok']);
        $this->assertFalse($resultado['desde_par']);
        $this->assertTrue((bool) OportunidadEncontrada::query()
            ->where('codigo', 'PAR-FALLBACK-001')
            ->value('vinculo_completo'));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'mercadopublico'));
    }

    public function test_refrescar_vinculos_por_frases_aplica_sin_vinculo_y_reasigna(): void
    {
        $this->seed(GramajeSeeder::class);
        $this->seed(FamprodSeeder::class);

        Maeprod::query()->create([
            'prod_item' => 'MAT001',
            'prod_nombre' => 'MATERIAL EDUCATIVO',
            'prod_valor' => 1000,
            'prod_familia' => 'LIBR',
            'prod_gramaje' => 'unidad',
        ]);
        Maeprod::query()->create([
            'prod_item' => 'OLD999',
            'prod_nombre' => 'PRODUCTO VIEJO',
            'prod_valor' => 500,
            'prod_familia' => 'LIBR',
            'prod_gramaje' => 'unidad',
        ]);

        MaeprodFrase::query()->create([
            'prod_item' => 'MAT001',
            'frase' => 'material educativo',
            'frase_norm' => 'MATERIAL EDUCATIVO',
        ]);
        MaeprodFrase::query()->create([
            'prod_item' => 'MAT001',
            'frase' => 'suplemento estimulacion',
            'frase_norm' => 'SUPLEMENTO ESTIMULACION',
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '273-611-COT26',
            'nombre' => 'Material educativo',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => '2026-07-16',
            'indice_region_config' => 1,
            'vinculo_completo' => true,
            'cantidad_productos' => 2,
            'productos_vinculados' => 1,
            'porcentaje_vinculo' => 50,
            'vinculo_at' => now(),
            'fecha_cierre' => now()->addDays(3),
            'vinculo_preview_json' => [
                'cabecera' => ['codigo_cotizacion' => '273-611-COT26'],
                'lineas' => [
                    [
                        'id_agile' => '1',
                        'descripcion' => 'SUPLEMENTO DE ESTIMULACION PARA NINOS',
                        'cantidad' => 1,
                        'categoria' => '',
                        'producto' => null,
                        'estado' => 'pendiente',
                        'es_sugerencia' => false,
                        'origen' => null,
                    ],
                    [
                        'id_agile' => '2',
                        'descripcion' => 'KIT MATERIAL EDUCATIVO BASICO',
                        'cantidad' => 2,
                        'categoria' => '',
                        'producto' => [
                            'prod_item' => 'OLD999',
                            'prod_nombre' => 'PRODUCTO VIEJO',
                            'prod_valor' => 500,
                            'prod_valor_costo' => 500,
                        ],
                        'estado' => 'vinculado',
                        'es_sugerencia' => false,
                        'origen' => 'aprendido_exacto',
                    ],
                ],
                'resumen' => [
                    'total' => 2,
                    'vinculados' => 1,
                    'pendientes' => 1,
                    'con_sugerencia' => 0,
                ],
            ],
        ]);

        $resultado = $this->app->make(OportunidadVinculoService::class)
            ->refrescarVinculosPorFrases('273-611-COT26');

        $this->assertSame(2, $resultado['cambios']);
        $this->assertSame(2, $resultado['vinculados']);
        $this->assertSame(100, $resultado['porcentaje']);

        $row = OportunidadEncontrada::query()->where('codigo', '273-611-COT26')->firstOrFail();
        $this->assertSame(2, (int) $row->productos_vinculados);
        $lineas = $row->vinculo_preview_json['lineas'];
        $this->assertSame('MAT001', $lineas[0]['producto']['prod_item']);
        $this->assertSame('frase_maeprod', $lineas[0]['origen']);
        $this->assertSame('MAT001', $lineas[1]['producto']['prod_item']);
        $this->assertSame('frase_maeprod', $lineas[1]['origen']);
    }
}
