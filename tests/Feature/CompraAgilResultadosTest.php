<?php

namespace Tests\Feature;

use App\Jobs\ProcessNotaMpCorridaJob;
use App\Models\Maeprod;
use App\Models\Nota;
use App\Models\NotaDetalle;
use App\Models\NotaMpCorrida;
use App\Models\NotaMpCorridaCambio;
use App\Models\NotaMpCorridaDetalle;
use App\Models\NotaMpOferta;
use App\Models\NotaMpOfertaLinea;
use App\Models\NotaMpSeguimiento;
use App\Models\OportunidadEncontrada;
use App\Models\OportunidadPalabraClave;
use App\Models\OportunidadBusquedaCorrida;
use App\Models\OportunidadVinculoCorrida;
use App\Models\User;
use App\Services\NotaMpResultadosService;
use App\Services\OportunidadBusquedaService;
use App\Services\OportunidadVinculoService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

class CompraAgilResultadosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cotiz.mercadopublico.ticket' => 'test-ticket',
            'cotiz.mercadopublico.resultados_admin_habilitado' => true,
            'cotiz.mercadopublico.resultados_delay_ms' => 0,
            'cotiz.empresa_rut' => '76.779.675-7',
        ]);
    }

    /**
     * BinaryFileResponse::getContent() no lee el archivo; hay que abrirlo.
     */
    private function contenidoDescargaCsv(TestResponse $response): string
    {
        $base = $response->baseResponse;
        if ($base instanceof BinaryFileResponse) {
            $path = $base->getFile()->getPathname();

            return is_file($path) ? (string) file_get_contents($path) : '';
        }

        return (string) $response->getContent();
    }

    public function test_solo_admin_ve_menu_resultados(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);
        $otro = User::factory()->create(['username' => 'ejecutivo1', 'perfil' => User::PERFIL_SUPERADMIN]);

        $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.index'))
            ->assertOk()
            ->assertSee('Resultados Compra Ágil', false);

        $this->actingAs($otro)
            ->get(route('admin.compra-agil.resultados.index'))
            ->assertForbidden();
    }

    public function test_novedades_recientes_limita_y_ordena_por_fecha_ultimo_cambio(): void
    {
        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now(),
            'fin' => now(),
            'estado' => 'ok',
            'total_notas' => 2,
            'notas_procesadas' => 2,
        ]);

        foreach ([801, 802] as $nronota) {
            Nota::query()->create([
                'nronota' => $nronota,
                'descripcion' => 'Test novedades '.$nronota,
                'fecha' => now()->toDateString(),
                'usuario' => 'admin',
                'empresa' => 'Cliente',
                'encargado' => $nronota.'-1-COT26',
                'nota_softland' => 80000 + $nronota,
                'enviadoapi' => 0,
                'factor_precio_venta' => 1.22,
            ]);
        }

        NotaMpSeguimiento::query()->create([
            'nronota' => 801,
            'codigo_proceso' => '801-1-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'rut_ganador' => '76779675-7',
            'razon_social_ganador' => 'INTEGRAMUNDO SPA',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'fecha_ultimo_cambio' => '2026-03-25 11:00:00',
            'ultima_corrida_id' => $corrida->id,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 802,
            'codigo_proceso' => '802-1-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'rut_ganador' => '11111111-1',
            'razon_social_ganador' => 'OTRO SPA',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'fecha_ultimo_cambio' => '2026-03-26 15:00:00',
            'ultima_corrida_id' => $corrida->id,
        ]);

        NotaMpCorridaCambio::query()->create([
            'corrida_id' => $corrida->id,
            'nronota' => 801,
            'codigo_proceso' => '801-1-COT26',
            'estado_anterior' => 'publicada',
            'estado_nuevo' => 'proveedor_seleccionado',
            'resultado_propio' => 'cerrada',
            'rut_ganador' => '76779675-7',
            'razon_social_ganador' => 'INTEGRAMUNDO SPA',
        ]);

        NotaMpCorridaCambio::query()->create([
            'corrida_id' => $corrida->id,
            'nronota' => 802,
            'codigo_proceso' => '802-1-COT26',
            'estado_anterior' => 'publicada',
            'estado_nuevo' => 'proveedor_seleccionado',
            'resultado_propio' => 'cerrada',
            'rut_ganador' => '11111111-1',
            'razon_social_ganador' => 'OTRO SPA',
        ]);

        $novedades = $this->app->make(NotaMpResultadosService::class)->novedadesRecientes();

        $this->assertCount(2, $novedades);
        $this->assertSame(802, $novedades->first()->nronota);
        $this->assertSame(801, $novedades->last()->nronota);
        $this->assertTrue($novedades->firstWhere('nronota', 801)->es_ganador_propio);
        $this->assertFalse($novedades->firstWhere('nronota', 802)->es_ganador_propio);
        $this->assertTrue($novedades->every(fn ($nov) => $nov->cambio_ultima_consulta));
    }

    public function test_novedades_muestra_solo_ultimo_cambio_por_nota(): void
    {
        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now(),
            'fin' => now(),
            'estado' => 'ok',
            'total_notas' => 1,
            'notas_procesadas' => 1,
        ]);

        Nota::query()->create([
            'nronota' => 804,
            'descripcion' => 'Test ultimo cambio',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '804-1-COT26',
            'nota_softland' => 80400,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 804,
            'codigo_proceso' => '804-1-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'rut_ganador' => '77399254-1',
            'razon_social_ganador' => 'LIBRERIA ANTU LIMITADA',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'fecha_ultimo_cambio' => '2026-07-06 11:00:00',
            'ultima_corrida_id' => $corrida->id,
        ]);

        NotaMpCorridaCambio::query()->create([
            'corrida_id' => $corrida->id,
            'nronota' => 804,
            'codigo_proceso' => '804-1-COT26',
            'estado_anterior' => null,
            'estado_nuevo' => 'cerrada',
            'resultado_propio' => 'pendiente',
        ]);

        NotaMpCorridaCambio::query()->create([
            'corrida_id' => $corrida->id,
            'nronota' => 804,
            'codigo_proceso' => '804-1-COT26',
            'estado_anterior' => 'cerrada',
            'estado_nuevo' => 'proveedor_seleccionado',
            'resultado_propio' => 'cerrada',
            'rut_ganador' => '77399254-1',
            'razon_social_ganador' => 'LIBRERIA ANTU LIMITADA',
        ]);

        $novedades = $this->app->make(NotaMpResultadosService::class)->novedadesRecientes();

        $this->assertCount(1, $novedades);
        $this->assertSame(804, $novedades->first()->nronota);
        $this->assertSame('proveedor_seleccionado', $novedades->first()->estado_nuevo);
        $this->assertSame('cerrada', $novedades->first()->estado_anterior);
    }

    public function test_novedades_no_marca_cambio_ultima_consulta_si_corrida_es_anterior(): void
    {
        $corridaAnterior = NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now()->subDay(),
            'fin' => now()->subDay(),
            'estado' => 'ok',
            'total_notas' => 1,
            'notas_procesadas' => 1,
        ]);

        NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now(),
            'fin' => now(),
            'estado' => 'ok',
            'total_notas' => 0,
            'notas_procesadas' => 0,
        ]);

        Nota::query()->create([
            'nronota' => 803,
            'descripcion' => 'Test corrida anterior',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '803-1-COT26',
            'nota_softland' => 80300,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 803,
            'codigo_proceso' => '803-1-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'fecha_ultimo_cambio' => '2026-03-27 10:00:00',
            'ultima_corrida_id' => $corridaAnterior->id,
        ]);

        NotaMpCorridaCambio::query()->create([
            'corrida_id' => $corridaAnterior->id,
            'nronota' => 803,
            'codigo_proceso' => '803-1-COT26',
            'estado_anterior' => 'publicada',
            'estado_nuevo' => 'proveedor_seleccionado',
            'resultado_propio' => 'cerrada',
        ]);

        $novedades = $this->app->make(NotaMpResultadosService::class)->novedadesRecientes();

        $this->assertCount(1, $novedades);
        $this->assertFalse($novedades->first()->cambio_ultima_consulta);
    }

    public function test_encolar_corrida_procesa_nota_y_guarda_seguimiento(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);
        $nota = Nota::query()->create([
            'nronota' => 501,
            'descripcion' => 'Test resultados MP',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente test',
            'encargado' => '3300-66-COT26',
            'nota_softland' => 50100,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/3300-66-COT26' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '3300-66-COT26',
                    'estado' => ['codigo' => 'proveedor_seleccionado', 'glosa' => 'Proveedor seleccionado'],
                    'id_orden_compra' => 55070937,
                    'institucion' => ['organismo_comprador' => 'Municipalidad'],
                    'fechas' => [
                        'fecha_publicacion' => '2026-03-20 16:19',
                        'fecha_cierre' => '2026-03-25 09:00',
                        'fecha_ultimo_cambio' => '2026-03-25 11:00',
                        'fecha_cancelacion' => null,
                    ],
                    'convocatoria' => [
                        'estado_convocatoria' => 1,
                        'descripcion' => 'Primer llamado',
                        'fecha_cierre_primer_llamado' => '2026-03-25 09:00',
                        'fecha_cierre_segundo_llamado' => '2026-03-26 16:07',
                    ],
                    'proveedores_cotizando' => [
                        [
                            'id_cotizacion' => 1,
                            'rut_proveedor' => '76.779.675-7',
                            'razon_social' => 'INTEGRAMUNDO SPA',
                            'proveedor_seleccionado' => 1,
                            'activo' => 1,
                            'id_oc' => 55070937,
                            'monto_total' => 298809,
                            'productos_cotizados' => [
                                ['codigo_producto' => '14111537', 'descripcion' => 'Etiqueta', 'cantidad' => 5, 'precio_unitario' => 2100, 'monto_total_producto' => 10500],
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.iniciar'))
            ->assertOk()
            ->assertJsonPath('estado.en_curso', false);

        $this->assertDatabaseHas('nota_mp_seguimientos', [
            'nronota' => $nota->nronota,
            'rut_ganador' => '76779675-7',
            'resultado_propio' => 'cerrada',
            // proveedor_seleccionado aún no corta consulta; solo oc_emitida.
            'finalizado' => false,
            'fecha_publicacion' => '2026-03-20 16:19:00',
            'fecha_cierre' => '2026-03-25 09:00:00',
            'fecha_ultimo_cambio' => '2026-03-25 11:00:00',
            'convocatoria_descripcion' => 'Primer llamado',
            'fecha_cierre_primer_llamado' => '2026-03-25 09:00:00',
            'fecha_cierre_segundo_llamado' => '2026-03-26 16:07:00',
        ]);

        $seg = NotaMpSeguimiento::query()->find($nota->nronota);
        $this->assertNotNull($seg);
        $this->assertNull($seg->fecha_cancelacion);

        $this->assertDatabaseHas('nota_mp_corridas', [
            'estado' => 'ok',
            'notas_procesadas' => 1,
            'total_notas' => 1,
        ]);

        $this->assertDatabaseHas('nota_mp_corrida_detalle', [
            'nronota' => $nota->nronota,
            'codigo_proceso' => '3300-66-COT26',
            'exito' => true,
            'resultado_propio' => 'cerrada',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.index'))
            ->assertOk()
            ->assertSee('Resultado por cotización', false)
            ->assertSee('3300-66-COT26', false);
    }

    public function test_consulta_publicada_guarda_fechas_y_convocatoria(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);
        $nota = Nota::query()->create([
            'nronota' => 510,
            'descripcion' => 'Test publicada MP',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente test',
            'encargado' => '1000-10-COT26',
            'nota_softland' => 51000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/1000-10-COT26' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '1000-10-COT26',
                    'estado' => ['codigo' => 'publicada', 'glosa' => 'Publicada'],
                    'institucion' => ['organismo_comprador' => 'Municipalidad'],
                    'fechas' => [
                        'fecha_publicacion' => '2026-07-03 12:52',
                        'fecha_cierre' => '2026-07-04 14:30',
                        'fecha_ultimo_cambio' => '2026-07-04 14:35',
                        'fecha_cancelacion' => null,
                    ],
                    'convocatoria' => [
                        'estado_convocatoria' => 1,
                        'descripcion' => 'Primer llamado',
                        'fecha_cierre_primer_llamado' => '2026-07-04 14:30',
                        'fecha_cierre_segundo_llamado' => '2026-07-05 16:07',
                    ],
                    'proveedores_cotizando' => [],
                ],
            ]),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.iniciar'))
            ->assertOk();

        $this->assertDatabaseHas('nota_mp_seguimientos', [
            'nronota' => $nota->nronota,
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'fecha_publicacion' => '2026-07-03 12:52:00',
            'fecha_cierre' => '2026-07-04 14:30:00',
            'fecha_ultimo_cambio' => '2026-07-04 14:35:00',
            'convocatoria_descripcion' => 'Primer llamado',
            'fecha_cierre_primer_llamado' => '2026-07-04 14:30:00',
            'fecha_cierre_segundo_llamado' => '2026-07-05 16:07:00',
        ]);

        $this->actingAs($admin)
            ->getJson(route('admin.compra-agil.resultados.detalle', ['nronota' => $nota->nronota]))
            ->assertOk()
            ->assertJsonPath('seguimiento.convocatoria_descripcion', 'Primer llamado')
            ->assertJsonPath('seguimiento.fecha_cierre_primer_llamado', fn ($v) => str_contains((string) $v, '2026-07-04'));
    }

    public function test_no_permite_dos_corridas_en_paralelo(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now(),
            'estado' => 'running',
            'total_notas' => 5,
            'notas_procesadas' => 1,
            'pendientes_json' => [['nronota' => 1, 'codigo' => '1-1-COT26']],
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.iniciar'))
            ->assertStatus(409)
            ->assertJsonPath('estado.en_curso', true);
    }

    public function test_estado_expone_progreso_de_corrida_activa(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now(),
            'estado' => 'running',
            'total_notas' => 10,
            'notas_procesadas' => 3,
            'codigo_actual' => '3300-66-COT26',
            'pendientes_json' => [
                ['nronota' => 3300, 'codigo' => '3300-66-COT26'],
            ],
        ]);

        $this->actingAs($admin)
            ->getJson(route('admin.compra-agil.resultados.estado'))
            ->assertOk()
            ->assertJsonPath('en_curso', true)
            ->assertJsonPath('procesadas', 3)
            ->assertJsonPath('total', 10)
            ->assertJsonPath('codigo_actual', '3300-66-COT26');
    }

    public function test_cancelar_corrida_en_curso(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now(),
            'estado' => 'running',
            'total_notas' => 10,
            'notas_procesadas' => 2,
            'codigo_actual' => '3300-66-COT26',
            'pendientes_json' => [['nronota' => 1, 'codigo' => '1-1-COT26']],
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.cancelar'))
            ->assertOk()
            ->assertJsonPath('estado.en_curso', false);

        $this->assertDatabaseHas('nota_mp_corridas', [
            'estado' => 'cancelled',
            'notas_procesadas' => 2,
        ]);

        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%ProcessNotaMpCorridaJob%')->count());

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.cancelar'))
            ->assertStatus(422);
    }

    public function test_encolar_tras_pipeline_retoma_corrida_cancelada(): void
    {
        config([
            'queue.default' => 'sync',
            'cotiz.mercadopublico.resultados_delay_ms' => 0,
        ]);

        $payloadMp = [
            'success' => 'OK',
            'payload' => [
                'codigo' => 'X',
                'estado' => ['codigo' => 'publicada', 'glosa' => 'Publicada'],
                'id_orden_compra' => null,
                'fechas' => [
                    'fecha_publicacion' => '2026-03-20 16:19',
                    'fecha_cierre' => '2026-03-25 09:00',
                    'fecha_ultimo_cambio' => '2026-03-25 11:00',
                    'fecha_cancelacion' => null,
                ],
                'convocatoria' => [
                    'estado_convocatoria' => 1,
                    'descripcion' => 'Primer llamado',
                    'fecha_cierre_primer_llamado' => '2026-03-25 09:00',
                    'fecha_cierre_segundo_llamado' => null,
                ],
                'proveedores_cotizando' => [],
            ],
        ];

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/702-1-COT26' => Http::response($payloadMp),
            'api2.mercadopublico.cl/v2/compra-agil/703-1-COT26' => Http::response($payloadMp),
        ]);

        foreach ([701, 702, 703] as $nronota) {
            Nota::query()->create([
                'nronota' => $nronota,
                'descripcion' => 'Retomo pipeline '.$nronota,
                'fecha' => '2026-08-26',
                'usuario' => 'admin',
                'empresa' => 'A',
                'encargado' => $nronota.'-1-COT26',
                'nota_softland' => $nronota * 100,
                'enviadoapi' => 0,
                'factor_precio_venta' => 1.22,
            ]);
        }

        $cancelada = NotaMpCorrida::query()->create([
            'usuario' => 'sistema',
            'inicio' => now()->subHours(2),
            'fin' => now()->subHour(),
            'estado' => 'cancelled',
            'mensaje' => NotaMpResultadosService::MENSAJE_CANCELADA_POR_PIPELINE,
            'total_notas' => 3,
            'notas_procesadas' => 1,
            'pendientes_json' => [
                ['nronota' => 701, 'codigo' => '701-1-COT26', 'empresa' => 'A'],
                ['nronota' => 702, 'codigo' => '702-1-COT26', 'empresa' => 'A'],
                ['nronota' => 703, 'codigo' => '703-1-COT26', 'empresa' => 'A'],
            ],
        ]);

        NotaMpCorridaDetalle::query()->create([
            'corrida_id' => $cancelada->id,
            'nronota' => 701,
            'codigo_proceso' => '701-1-COT26',
            'exito' => true,
            'mensaje' => 'OK',
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $nueva = $service->encolarCorridaTrasPipeline('sistema');

        $this->assertStringContainsString('Retomada desde corrida #'.$cancelada->id, (string) $nueva->mensaje);

        $pendientes = is_array($nueva->fresh()?->pendientes_json) ? $nueva->fresh()->pendientes_json : [];
        $this->assertSame(702, (int) ($pendientes[0]['nronota'] ?? 0));
        $this->assertSame(703, (int) ($pendientes[1]['nronota'] ?? 0));

        $cancelada->refresh();
        $this->assertStringContainsString('Retomada en corrida #'.$nueva->id, (string) $cancelada->mensaje);
    }

    public function test_continuar_pipeline_tras_purge_retoma_estados_antes_de_catch_up_oportunidades(): void
    {
        Queue::fake();
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.analisis_admin_habilitado' => true,
            'cotiz.mercadopublico.ticket' => 'test-ticket',
            'cotiz.mercadopublico.regiones' => [13],
            'cotiz.mercadopublico.fecha_inicio_busqueda' => '2026-08-24',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-08-25 12:00:00', 'America/Santiago'));

        $user = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);
        OportunidadPalabraClave::query()->create([
            'frase' => 'oficina',
            'orden' => 1,
            'created_by' => $user->id,
        ]);

        OportunidadBusquedaCorrida::query()->create([
            'usuario' => 'sistema',
            'fecha_busqueda' => '2026-08-24',
            'inicio' => Carbon::parse('2026-08-24 09:00:00', 'America/Santiago'),
            'fin' => Carbon::parse('2026-08-24 10:00:00', 'America/Santiago'),
            'estado' => OportunidadBusquedaService::ESTADO_COMPLETED,
            'total_pasos' => 1,
            'pasos_procesados' => 1,
            'pasos_fallidos' => 0,
            'oportunidades_encontradas' => 1,
            'plan_json' => [
                [
                    'frase' => '(todas)',
                    'region' => 13,
                    'region_nombre' => 'Metropolitana',
                    'estado' => 'ok',
                    'intentos' => 1,
                    'encontradas' => 1,
                ],
            ],
            'errores_json' => [],
            'mensaje' => 'Búsqueda terminada correctamente.',
        ]);

        foreach ([801, 802] as $nronota) {
            Nota::query()->create([
                'nronota' => $nronota,
                'descripcion' => 'Retomo purge '.$nronota,
                'fecha' => '2026-08-26',
                'usuario' => 'admin',
                'empresa' => 'A',
                'encargado' => $nronota.'-1-COT26',
                'nota_softland' => $nronota * 100,
                'enviadoapi' => 0,
                'factor_precio_venta' => 1.22,
            ]);
        }

        $cancelada = NotaMpCorrida::query()->create([
            'usuario' => 'sistema',
            'inicio' => now()->subHours(2),
            'fin' => now()->subHour(),
            'estado' => 'cancelled',
            'mensaje' => NotaMpResultadosService::MENSAJE_CANCELADA_POR_PIPELINE,
            'total_notas' => 2,
            'notas_procesadas' => 0,
            'pendientes_json' => [
                ['nronota' => 801, 'codigo' => '801-1-COT26', 'empresa' => 'A'],
                ['nronota' => 802, 'codigo' => '802-1-COT26', 'empresa' => 'A'],
            ],
        ]);

        $busquedasAntes = OportunidadBusquedaCorrida::query()->count();
        $corridasMpAntes = NotaMpCorrida::query()->count();

        $this->app->make(OportunidadBusquedaService::class)
            ->continuarPipelineTrasPurge('2026-08-24', 'sistema');

        $this->assertSame($busquedasAntes, OportunidadBusquedaCorrida::query()->count());
        $this->assertSame($corridasMpAntes + 1, NotaMpCorrida::query()->count());

        $nueva = NotaMpCorrida::query()->latest('id')->first();
        $this->assertNotNull($nueva);
        $this->assertNotSame($cancelada->id, $nueva->id);
        $this->assertStringContainsString('Retomada desde corrida #'.$cancelada->id, (string) $nueva->mensaje);

        Carbon::setTestNow();
    }

    public function test_corrida_cancelada_manual_no_es_retomable_por_pipeline(): void
    {
        NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now()->subHour(),
            'fin' => now(),
            'estado' => 'cancelled',
            'mensaje' => 'Cancelada por admin.',
            'total_notas' => 2,
            'notas_procesadas' => 1,
            'pendientes_json' => [
                ['nronota' => 711, 'codigo' => '711-1-COT26'],
                ['nronota' => 712, 'codigo' => '712-1-COT26'],
            ],
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $this->assertNull($service->corridaCanceladaPorPipelineRetomable());
    }

    public function test_corrida_marca_error_si_codigo_no_existe_en_mp(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);
        Nota::query()->create([
            'nronota' => 502,
            'descripcion' => 'Test fallo MP',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente test',
            'encargado' => '3300-66-COT26',
            'nota_softland' => 50200,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/3300-66-COT26' => Http::response([], 404),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.iniciar'))
            ->assertOk()
            ->assertJsonPath('estado.en_curso', false);

        $this->assertDatabaseHas('nota_mp_corridas', [
            'estado' => 'error',
            'notas_procesadas' => 1,
            'total_notas' => 1,
        ]);

        $this->assertDatabaseMissing('nota_mp_seguimientos', [
            'nronota' => 502,
        ]);

        $this->assertDatabaseHas('nota_mp_corrida_detalle', [
            'nronota' => 502,
            'exito' => false,
            'mensaje' => 'La cotización «3300-66-COT26» no existe en Mercado Público. No se puede cargar. (sin reintento)',
        ]);
    }

    public function test_corrida_masiva_no_reintenta_502_503_504_en_el_acto(): void
    {
        config([
            'cotiz.mercadopublico.api_reintentos_http' => 3,
            'cotiz.mercadopublico.api_espera_reintento_seg' => 0,
        ]);

        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        Nota::query()->create([
            'nronota' => 5031,
            'descripcion' => 'Test 503 sin reintento inmediato',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente test',
            'encargado' => '5031-1-COT26',
            'nota_softland' => 503100,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/5031-1-COT26' => Http::sequence()
                ->push([], 503)
                ->push([
                    'success' => 'OK',
                    'payload' => [
                        'codigo' => '5031-1-COT26',
                        'estado' => ['codigo' => 'publicada', 'glosa' => 'Publicada'],
                        'institucion' => ['organismo_comprador' => 'Test'],
                        'proveedores_cotizando' => [],
                    ],
                ]),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.iniciar'))
            ->assertOk()
            ->assertJsonPath('estado.en_curso', false);

        Http::assertSentCount(1);

        $this->assertDatabaseHas('nota_mp_corrida_detalle', [
            'nronota' => 5031,
            'exito' => false,
        ]);
        $this->assertDatabaseMissing('nota_mp_seguimientos', [
            'nronota' => 5031,
        ]);
    }

    public function test_corrida_masiva_no_reintenta_codigo_ruta_invalido_en_mp(): void
    {
        config([
            'cotiz.mercadopublico.api_reintentos_http' => 3,
            'cotiz.mercadopublico.api_espera_reintento_seg' => 0,
        ]);

        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        Nota::query()->create([
            'nronota' => 5032,
            'descripcion' => 'Codigo CA invalido para MP',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente test',
            'encargado' => '5032-1-COT26',
            'nota_softland' => 503200,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        $errorMp = "Parámetro de ruta 'codigo' inválido.";

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/5032-1-COT26' => Http::sequence()
                ->push(['success' => 'ERROR', 'errors' => [['mensaje' => $errorMp]]], 503)
                ->push(['success' => 'ERROR', 'errors' => [['mensaje' => $errorMp]]], 503)
                ->push(['success' => 'ERROR', 'errors' => [['mensaje' => $errorMp]]], 503),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.iniciar'))
            ->assertOk()
            ->assertJsonPath('estado.en_curso', false);

        Http::assertSentCount(1);

        $this->assertDatabaseHas('nota_mp_corrida_detalle', [
            'nronota' => 5032,
            'exito' => false,
            'mensaje' => $errorMp.' (sin reintento)',
        ]);
    }

    public function test_encolar_corrida_respeta_limite_solicitado(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        foreach ([601, 602, 603] as $i => $nronota) {
            Nota::query()->create([
                'nronota' => $nronota,
                'descripcion' => 'Test limite '.$nronota,
                'fecha' => now()->subDays(3 - $i)->toDateString(),
                'usuario' => 'admin',
                'empresa' => 'Cliente '.$nronota,
                'encargado' => '3300-66-COT2'.$i,
                'nota_softland' => 60000 + $nronota,
                'enviadoapi' => 0,
                'factor_precio_venta' => 1.22,
            ]);
        }

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/*' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '3300-66-COT26',
                    'estado' => ['codigo' => 'publicada', 'glosa' => 'Publicada'],
                    'institucion' => ['organismo_comprador' => 'Test'],
                    'proveedores_cotizando' => [],
                ],
            ]),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.iniciar'), ['limite' => 1])
            ->assertOk();

        $this->assertDatabaseHas('nota_mp_corridas', [
            'estado' => 'ok',
            'total_notas' => 1,
            'notas_procesadas' => 1,
        ]);
    }

    public function test_nota_colgada_se_recupera_automaticamente(): void
    {
        config(['cotiz.mercadopublico.resultados_nota_max_segundos' => 180]);

        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now()->subMinutes(10),
            'estado' => 'running',
            'total_notas' => 2,
            'notas_procesadas' => 0,
            'nronota_actual' => 900,
            'codigo_actual' => '900-1-COT26',
            'pendientes_json' => [
                ['nronota' => 900, 'codigo' => '900-1-COT26', 'empresa' => 'Test'],
                ['nronota' => 901, 'codigo' => '901-1-COT26', 'empresa' => 'Test 2'],
            ],
            'updated_at' => now()->subMinutes(4),
        ]);

        Nota::query()->create([
            'nronota' => 900,
            'descripcion' => 'Colgada',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Test',
            'encargado' => '900-1-COT26',
            'nota_softland' => 90000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $this->assertTrue($service->liberarNotaColgadaIfNeeded($corrida));

        $corrida->refresh();
        $this->assertSame(1, (int) $corrida->notas_procesadas);
        $this->assertSame('901-1-COT26', $corrida->codigo_actual);
        $this->assertNotNull($corrida->nota_inicio_at);
        $this->assertNotEmpty($corrida->en_curso_json);
        $this->assertDatabaseHas('nota_mp_corrida_detalle', [
            'corrida_id' => $corrida->id,
            'nronota' => 900,
            'exito' => false,
        ]);
    }

    public function test_nota_colgada_se_recupera_aun_con_job_reservado_si_supera_umbral(): void
    {
        config(['cotiz.mercadopublico.resultados_nota_max_segundos' => 180]);

        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now()->subMinutes(10),
            'estado' => 'running',
            'total_notas' => 1,
            'notas_procesadas' => 0,
            'nronota_actual' => 902,
            'codigo_actual' => '902-1-COT26',
            'pendientes_json' => [
                ['nronota' => 902, 'codigo' => '902-1-COT26', 'empresa' => 'Test'],
            ],
            'updated_at' => now()->subMinutes(4),
        ]);

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{"displayName":"App\\\\Jobs\\\\ProcessNotaMpCorridaJob","job":"Illuminate\\\\Queue\\\\CallQueuedHandler@call","data":{"commandName":"App\\\\Jobs\\\\ProcessNotaMpCorridaJob","command":"O:33:\"App\\\\Jobs\\\\ProcessNotaMpCorridaJob\":1:{s:8:\"corridaId\";i:'.$corrida->id.';}"}}',
            'attempts' => 1,
            'reserved_at' => time(),
            'available_at' => time(),
            'created_at' => time(),
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $this->assertTrue($service->liberarNotaColgadaIfNeeded($corrida));

        $corrida->refresh();
        $this->assertSame(1, (int) $corrida->notas_procesadas);
        $this->assertDatabaseHas('nota_mp_corrida_detalle', [
            'corrida_id' => $corrida->id,
            'nronota' => 902,
            'exito' => false,
        ]);
        $this->assertSame(0, $service->contarJobsResultadosMpReservados($corrida->id));
    }

    public function test_nota_colgada_no_se_recupera_con_job_reservado_antes_del_umbral(): void
    {
        config(['cotiz.mercadopublico.resultados_nota_max_segundos' => 180]);

        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now()->subMinutes(2),
            'estado' => 'running',
            'total_notas' => 1,
            'notas_procesadas' => 0,
            'nronota_actual' => 903,
            'codigo_actual' => '903-1-COT26',
            'nota_inicio_at' => now()->subSeconds(60),
            'pendientes_json' => [
                ['nronota' => 903, 'codigo' => '903-1-COT26', 'empresa' => 'Test'],
            ],
        ]);

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{"displayName":"App\\\\Jobs\\\\ProcessNotaMpCorridaJob","job":"Illuminate\\\\Queue\\\\CallQueuedHandler@call","data":{"commandName":"App\\\\Jobs\\\\ProcessNotaMpCorridaJob","command":"O:33:\"App\\\\Jobs\\\\ProcessNotaMpCorridaJob\":1:{s:8:\"corridaId\";i:'.$corrida->id.';}"}}',
            'attempts' => 1,
            'reserved_at' => time(),
            'available_at' => time(),
            'created_at' => time(),
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $this->assertFalse($service->liberarNotaColgadaIfNeeded($corrida));

        $corrida->refresh();
        $this->assertSame(0, (int) $corrida->notas_procesadas);
        $this->assertDatabaseMissing('nota_mp_corrida_detalle', [
            'corrida_id' => $corrida->id,
            'nronota' => 903,
        ]);
    }

    public function test_resultado_ultimo_proceso_muestra_consultar_mp_solo_en_filas_error(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now()->subHour(),
            'fin' => now(),
            'estado' => 'ok',
            'total_notas' => 2,
            'notas_procesadas' => 2,
            'pendientes_json' => [
                ['nronota' => 950, 'codigo' => '950-1-COT26', 'empresa' => 'Cliente error'],
                ['nronota' => 951, 'codigo' => '951-1-COT26', 'empresa' => 'Cliente ok'],
            ],
        ]);

        NotaMpCorridaDetalle::query()->create([
            'corrida_id' => $corrida->id,
            'nronota' => 950,
            'codigo_proceso' => '950-1-COT26',
            'empresa' => 'Cliente error',
            'exito' => false,
            'mensaje' => 'Tiempo máximo por nota excedido.',
        ]);

        NotaMpCorridaDetalle::query()->create([
            'corrida_id' => $corrida->id,
            'nronota' => 951,
            'codigo_proceso' => '951-1-COT26',
            'empresa' => 'Cliente ok',
            'exito' => true,
            'estado_mp_glosa' => 'Cerrada',
            'resultado_propio' => 'pendiente',
        ]);

        $html = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.resultado'))
            ->assertOk()
            ->assertSee('950-1-COT26', false)
            ->assertSee('951-1-COT26', false)
            ->assertSee('Consultar MP', false)
            ->getContent();

        $this->assertSame(1, substr_count($html, 'Consultar MP'));
        $this->assertSame(1, substr_count($html, 'btn-consultar-mp-individual'));
        $this->assertSame(1, substr_count($html, 'Comparar'));
    }

    public function test_corrida_colgada_se_reanuda_automaticamente(): void
    {
        config([
            'cotiz.mercadopublico.resultados_corrida_colgada_segundos' => 600,
            'cotiz.mercadopublico.resultados_nota_max_segundos' => 60,
        ]);

        \Illuminate\Support\Facades\Queue::fake();

        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now()->subMinutes(15),
            'estado' => 'running',
            'total_notas' => 50,
            'notas_procesadas' => 0,
            'codigo_actual' => null,
            'nota_inicio_at' => null,
            'pendientes_json' => [
                ['nronota' => 1, 'codigo' => '1048606-4-COT26'],
                ['nronota' => 2, 'codigo' => '1048607-4-COT26'],
            ],
            'updated_at' => now()->subMinutes(10),
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $this->assertFalse($service->liberarCorridaColgadaIfNeeded($corrida->fresh()));

        $corrida->refresh();
        $this->assertSame('running', $corrida->estado);
        $this->assertSame(0, (int) $corrida->notas_procesadas);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ProcessNotaMpCorridaJob::class, function ($job) use ($corrida) {
            return $job->corridaId === $corrida->id;
        });

        $enCurso = $service->corridaEnCurso();
        $this->assertNotNull($enCurso);
        $this->assertSame($corrida->id, $enCurso->id);
    }

    public function test_corrida_colgada_con_progreso_se_reanuda_sin_marcar_error(): void
    {
        config([
            'cotiz.mercadopublico.resultados_corrida_colgada_segundos' => 600,
            'cotiz.mercadopublico.resultados_nota_max_segundos' => 60,
        ]);

        \Illuminate\Support\Facades\Queue::fake();

        $pendientes = [];
        for ($i = 1; $i <= 146; $i++) {
            $pendientes[] = ['nronota' => $i, 'codigo' => $i.'-1-COT26'];
        }

        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'sistema',
            'inicio' => now()->subMinutes(904),
            'estado' => 'running',
            'total_notas' => 146,
            'notas_procesadas' => 59,
            'codigo_actual' => null,
            'nota_inicio_at' => null,
            'pendientes_json' => $pendientes,
            'updated_at' => now()->subMinutes(30),
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $this->assertFalse($service->liberarCorridaColgadaIfNeeded($corrida->fresh()));

        $corrida->refresh();
        $this->assertSame('running', $corrida->estado);
        $this->assertSame(59, (int) $corrida->notas_procesadas);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ProcessNotaMpCorridaJob::class, function ($job) use ($corrida) {
            return $job->corridaId === $corrida->id;
        });

        // Cooldown: no reencolar de inmediato en el siguiente poll.
        \Illuminate\Support\Facades\Queue::fake();
        $this->assertFalse($service->liberarCorridaColgadaIfNeeded($corrida->fresh()));
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }

    public function test_ultimo_slot_schedule_vencido_elige_hora_correcta(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_schedule_hours' => '10,19',
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);

        Carbon::setTestNow(Carbon::parse('2026-07-12 14:30:00', 'America/Santiago'));
        $slot = $service->ultimoSlotScheduleVencido();
        $this->assertNotNull($slot);
        $this->assertSame('2026-07-12 10:00:00', $slot->format('Y-m-d H:i:s'));

        Carbon::setTestNow(Carbon::parse('2026-07-12 08:00:00', 'America/Santiago'));
        $slot = $service->ultimoSlotScheduleVencido();
        $this->assertNotNull($slot);
        $this->assertSame('2026-07-11 19:00:00', $slot->format('Y-m-d H:i:s'));

        Carbon::setTestNow(Carbon::parse('2026-07-12 19:00:00', 'America/Santiago'));
        $slot = $service->ultimoSlotScheduleVencido();
        $this->assertNotNull($slot);
        $this->assertSame('2026-07-12 19:00:00', $slot->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_catch_up_schedule_omite_si_ya_hubo_corrida_desde_el_slot(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_schedule_habilitado' => true,
            'cotiz.mercadopublico.resultados_schedule_hours' => '10,19',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-12 14:00:00', 'America/Santiago'));

        NotaMpCorrida::query()->create([
            'usuario' => 'sistema',
            'inicio' => Carbon::parse('2026-07-12 10:05:00', 'America/Santiago'),
            'fin' => Carbon::parse('2026-07-12 11:00:00', 'America/Santiago'),
            'estado' => 'ok',
            'total_notas' => 2,
            'notas_procesadas' => 2,
            'pendientes_json' => [
                ['nronota' => 1, 'codigo' => '1-1-COT26'],
                ['nronota' => 2, 'codigo' => '2-1-COT26'],
            ],
        ]);

        $resultado = $this->app->make(NotaMpResultadosService::class)
            ->asegurarCorridaProgramadaSiCorresponde('sistema');

        $this->assertSame('omitido', $resultado['accion']);
        $this->assertStringContainsString('Ya hubo corrida masiva', $resultado['mensaje'] ?? '');

        Carbon::setTestNow();
    }

    public function test_catch_up_schedule_encola_si_slot_perdido(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_schedule_habilitado' => true,
            'cotiz.mercadopublico.resultados_schedule_hours' => '10,19',
            'queue.default' => 'sync',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-12 14:00:00', 'America/Santiago'));
        \Illuminate\Support\Facades\Queue::fake();

        Nota::query()->create([
            'nronota' => 88001,
            'descripcion' => 'Catch-up schedule',
            'fecha' => '2026-07-01',
            'empresa' => 'Test SA',
            'encargado' => '88001-1-COT26',
            'usuario' => 'admin',
            'nota_softland' => 8800100,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        $resultado = $this->app->make(NotaMpResultadosService::class)
            ->asegurarCorridaProgramadaSiCorresponde('sistema');

        $this->assertSame('encolada', $resultado['accion']);
        $this->assertArrayHasKey('corrida_id', $resultado);
        $this->assertDatabaseHas('nota_mp_corridas', [
            'id' => $resultado['corrida_id'],
            'usuario' => 'sistema',
            'estado' => 'running',
        ]);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ProcessNotaMpCorridaJob::class);

        Carbon::setTestNow();
    }

    public function test_catch_up_schedule_omite_si_vinculacion_en_curso_en_romulo(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.analisis_admin_habilitado' => true,
            'cotiz.mercadopublico.resultados_schedule_habilitado' => true,
            'cotiz.mercadopublico.resultados_schedule_hours' => '10,19',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-12 14:00:00', 'America/Santiago'));

        OportunidadVinculoCorrida::query()->create([
            'usuario' => 'admin',
            'fecha_busqueda' => '2026-07-12',
            'inicio' => now()->subMinutes(5),
            'estado' => OportunidadVinculoService::ESTADO_RUNNING,
            'total_pasos' => 49,
            'pasos_procesados' => 13,
            'pasos_fallidos' => 0,
            'plan_json' => [],
            'errores_json' => [],
            'mensaje' => 'Vinculadas 13/49…',
        ]);

        Nota::query()->create([
            'nronota' => 88002,
            'descripcion' => 'Catch-up bloqueado por vinculo',
            'fecha' => '2026-07-01',
            'empresa' => 'Test SA',
            'encargado' => '88002-1-COT26',
            'usuario' => 'admin',
            'nota_softland' => 8800200,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        $resultado = $this->app->make(NotaMpResultadosService::class)
            ->asegurarCorridaProgramadaSiCorresponde('sistema');

        $this->assertSame('pospuesto', $resultado['accion']);
        $this->assertStringContainsString('proceso anterior del pipeline', $resultado['mensaje'] ?? '');
        $this->assertDatabaseMissing('nota_mp_corridas', ['estado' => 'running']);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ReintentarCatchUpResultadosJob::class);

        Carbon::setTestNow();
    }

    public function test_comando_catch_up_exito(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_schedule_habilitado' => true,
            'cotiz.mercadopublico.resultados_schedule_hours' => '10,19',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-12 14:00:00', 'America/Santiago'));

        NotaMpCorrida::query()->create([
            'usuario' => 'sistema',
            'inicio' => Carbon::parse('2026-07-12 10:01:00', 'America/Santiago'),
            'estado' => 'ok',
            'total_notas' => 1,
            'notas_procesadas' => 1,
            'pendientes_json' => [['nronota' => 1, 'codigo' => '1-1-COT26']],
        ]);

        $this->artisan('compra-agil:consultar-resultados', ['--catch-up' => true])
            ->assertSuccessful();

        Carbon::setTestNow();
    }

    public function test_login_en_vps_no_encola_catch_up(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_schedule_habilitado' => true,
            'cotiz.mercadopublico.resultados_schedule_hours' => '4,16,21',
            'cotiz.mercadopublico.resultados_catchup_login' => false,
            'queue.default' => 'sync',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-08-19 07:47:00', 'America/Santiago'));
        \Illuminate\Support\Facades\Queue::fake();

        $user = User::factory()->create([
            'username' => 'ejecutivo-vps',
            'perfil' => User::PERFIL_EJECUTIVO,
            'password' => 'Ejec123!Secure',
        ]);

        Nota::query()->create([
            'nronota' => 88002,
            'descripcion' => 'Pendiente MP',
            'fecha' => '2026-08-01',
            'empresa' => 'Test SA',
            'encargado' => '88002-1-COT26',
            'usuario' => 'admin',
            'nota_softland' => 8800200,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        $this->post(route('admin.login.store'), [
            'username' => $user->username,
            'password' => 'Ejec123!Secure',
        ])->assertRedirect(route('admin.cotizaciones.index'));

        $this->assertSame(0, NotaMpCorrida::query()->count());
        \Illuminate\Support\Facades\Queue::assertNothingPushed();

        Carbon::setTestNow();
    }

    public function test_pendientes_omite_oportunidad_hoy_sin_seguimiento_mp(): void
    {
        config(['app.timezone' => 'America/Santiago']);

        Carbon::setTestNow(Carbon::parse('2026-08-26 21:45:00', 'America/Santiago'));

        Nota::query()->create([
            'nronota' => 901,
            'descripcion' => 'Oportunidad de hoy sin seguimiento',
            'fecha' => '2026-08-26',
            'usuario' => 'admin',
            'empresa' => 'A',
            'encargado' => '901-1-COT26',
            'nota_softland' => 90100,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);
        Nota::query()->create([
            'nronota' => 902,
            'descripcion' => 'Antigua sin seguimiento',
            'fecha' => '2026-08-20',
            'usuario' => 'admin',
            'empresa' => 'B',
            'encargado' => '902-1-COT26',
            'nota_softland' => 90200,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '901-1-COT26',
            'nombre' => 'Cotizacion hoy',
            'fecha_busqueda' => '2026-08-26',
        ]);
        OportunidadEncontrada::query()->create([
            'codigo' => '902-1-COT26',
            'nombre' => 'Cotizacion ayer',
            'fecha_busqueda' => '2026-08-25',
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $pendientes = $service->notasPendientesConsulta();

        $this->assertSame(1, $pendientes->count());
        $this->assertSame(902, $pendientes->first()['nronota']);

        Carbon::setTestNow();
    }

    public function test_pendientes_incluye_oportunidad_hoy_con_seguimiento_mp(): void
    {
        config(['app.timezone' => 'America/Santiago']);

        Carbon::setTestNow(Carbon::parse('2026-08-26 21:45:00', 'America/Santiago'));

        Nota::query()->create([
            'nronota' => 903,
            'descripcion' => 'Oportunidad de hoy ya con seguimiento',
            'fecha' => '2026-08-26',
            'usuario' => 'admin',
            'empresa' => 'A',
            'encargado' => '903-1-COT26',
            'nota_softland' => 90300,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '903-1-COT26',
            'nombre' => 'Cotizacion hoy',
            'fecha_busqueda' => '2026-08-26',
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 903,
            'codigo_proceso' => '903-1-COT26',
            'finalizado' => false,
            'ultimo_consultado_en' => Carbon::parse('2026-08-25 19:00:00', 'America/Santiago'),
        ]);

        $pendientes = $this->app->make(NotaMpResultadosService::class)->notasPendientesConsulta();

        $this->assertSame(1, $pendientes->count());
        $this->assertSame(903, $pendientes->first()['nronota']);

        Carbon::setTestNow();
    }

    public function test_pendientes_incluye_oportunidad_hoy_sin_seguimiento_si_fallo_previo(): void
    {
        config(['app.timezone' => 'America/Santiago']);

        Carbon::setTestNow(Carbon::parse('2026-08-26 21:45:00', 'America/Santiago'));

        Nota::query()->create([
            'nronota' => 904,
            'descripcion' => 'Oportunidad hoy con fallo previo',
            'fecha' => '2026-08-26',
            'usuario' => 'admin',
            'empresa' => 'A',
            'encargado' => '904-1-COT26',
            'nota_softland' => 90400,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '904-1-COT26',
            'nombre' => 'Cotizacion hoy',
            'fecha_busqueda' => '2026-08-26',
        ]);

        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now()->subHour(),
            'estado' => 'ok',
            'total_notas' => 1,
            'notas_procesadas' => 1,
        ]);

        NotaMpCorridaDetalle::query()->create([
            'corrida_id' => $corrida->id,
            'nronota' => 904,
            'codigo_proceso' => '904-1-COT26',
            'exito' => false,
            'mensaje' => 'Timeout MP',
        ]);

        $pendientes = $this->app->make(NotaMpResultadosService::class)->notasPendientesConsulta();

        $this->assertSame(1, $pendientes->count());
        $this->assertSame(904, $pendientes->first()['nronota']);

        Carbon::setTestNow();
    }

    public function test_pendientes_omite_consultadas_hoy(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_skip_consultadas_mismo_dia' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-12 15:00:00', 'America/Santiago'));

        Nota::query()->create([
            'nronota' => 701,
            'descripcion' => 'Ya consultada hoy',
            'fecha' => '2026-07-01',
            'usuario' => 'admin',
            'empresa' => 'A',
            'encargado' => '701-1-COT26',
            'nota_softland' => 70100,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);
        Nota::query()->create([
            'nronota' => 702,
            'descripcion' => 'Sin consultar hoy',
            'fecha' => '2026-07-02',
            'usuario' => 'admin',
            'empresa' => 'B',
            'encargado' => '702-1-COT26',
            'nota_softland' => 70200,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 701,
            'codigo_proceso' => '701-1-COT26',
            'finalizado' => false,
            'ultimo_consultado_en' => Carbon::parse('2026-07-12 10:30:00', 'America/Santiago'),
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => 702,
            'codigo_proceso' => '702-1-COT26',
            'finalizado' => false,
            'ultimo_consultado_en' => Carbon::parse('2026-07-11 19:00:00', 'America/Santiago'),
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $pendientes = $service->notasPendientesConsulta();

        $this->assertSame(1, $pendientes->count());
        $this->assertSame(702, $pendientes->first()['nronota']);
        $this->assertSame(1, $service->contarNotasPendientesConsulta());

        Carbon::setTestNow();
    }

    public function test_pendientes_omite_oc_emitida_sin_ocompra_si_ya_consultada_hoy(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.empresa_rut' => '76.356.855-5',
            'cotiz.mercadopublico.resultados_skip_consultadas_mismo_dia' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-12 19:00:00', 'America/Santiago'));

        Nota::query()->create([
            'nronota' => 705,
            'descripcion' => 'OC emitida sin ocompra',
            'fecha' => '2026-07-01',
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '705-1-COT26',
            'ocompra' => '',
            'nota_softland' => 70500,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 705,
            'codigo_proceso' => '705-1-COT26',
            'estado_mp_codigo' => 'oc_emitida',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'id_orden_compra' => 55258095,
            'rut_ganador' => '76356855-5',
            'ultimo_consultado_en' => Carbon::parse('2026-07-12 10:30:00', 'America/Santiago'),
        ]);

        $pendientes = $this->app->make(NotaMpResultadosService::class)->notasPendientesConsulta();

        $this->assertSame(0, $pendientes->count());

        Carbon::setTestNow();
    }

    public function test_pendientes_omite_cerrada_con_ocompra_aunque_finalizado_false(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_skip_consultadas_mismo_dia' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-13 10:00:00', 'America/Santiago'));

        Nota::query()->create([
            'nronota' => 11251,
            'descripcion' => 'Cerrada con código OC',
            'fecha' => '2026-07-01',
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '3560-69-COT26',
            'ocompra' => '3560-120-AG26',
            'nota_softland' => 1125100,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 11251,
            'codigo_proceso' => '3560-69-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'resultado_propio' => 'cerrada',
            // Legacy: proveedor_seleccionado deja finalizado=false aunque ya hay AG.
            'finalizado' => false,
            'id_orden_compra' => 54528069,
            'rut_ganador' => '11.111.111-1',
            'ultimo_consultado_en' => Carbon::parse('2026-07-12 10:30:00', 'America/Santiago'),
        ]);

        $pendientes = $this->app->make(NotaMpResultadosService::class)->notasPendientesConsulta();

        $this->assertSame(0, $pendientes->count());

        Carbon::setTestNow();
    }

    public function test_pendientes_no_revalida_cerrada_con_ocompra_mp(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_skip_consultadas_mismo_dia' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-10-01 10:00:00', 'America/Santiago'));

        $crear = function (int $nronota, string $estado) {
            Nota::query()->create([
                'nronota' => $nronota,
                'descripcion' => 'Cerrada con OC del proceso',
                'fecha' => '2026-09-20',
                'usuario' => 'admin',
                'empresa' => 'Cliente',
                'encargado' => '931-'.$nronota.'-COT26',
                'ocompra' => '',
                'estado' => $estado,
                'nota_softland' => $nronota * 100,
                'enviadoapi' => 0,
                'factor_precio_venta' => 1.30,
                'es_compra_agil' => true,
            ]);
            NotaMpSeguimiento::query()->create([
                'nronota' => $nronota,
                'codigo_proceso' => '931-'.$nronota.'-COT26',
                'estado_mp_codigo' => 'oc_emitida',
                'resultado_propio' => 'cerrada',
                'finalizado' => true,
                'id_orden_compra' => 55556573,
                'ocompra_mp' => '931-171-AG26',
                'rut_ganador' => '76.356.855-5',
                'ultimo_consultado_en' => Carbon::parse('2026-09-30 10:30:00', 'America/Santiago'),
            ]);
        };

        $crear(16319, '');
        $crear(16321, 'aceptada');

        $pendientes = $this->app->make(NotaMpResultadosService::class)->notasPendientesConsulta();

        $this->assertSame(0, $pendientes->count());

        Carbon::setTestNow();
    }

    public function test_pendientes_incluye_oc_emitida_sin_ocompra_al_dia_siguiente(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.empresa_rut' => '76.356.855-5',
            'cotiz.mercadopublico.resultados_skip_consultadas_mismo_dia' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-13 10:00:00', 'America/Santiago'));

        Nota::query()->create([
            'nronota' => 705,
            'descripcion' => 'OC emitida sin ocompra',
            'fecha' => '2026-07-01',
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '705-1-COT26',
            'ocompra' => '',
            'nota_softland' => 70500,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 705,
            'codigo_proceso' => '705-1-COT26',
            'estado_mp_codigo' => 'oc_emitida',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'id_orden_compra' => 55258095,
            'rut_ganador' => '76356855-5',
            'ultimo_consultado_en' => Carbon::parse('2026-07-12 10:30:00', 'America/Santiago'),
        ]);

        $pendientes = $this->app->make(NotaMpResultadosService::class)->notasPendientesConsulta();

        $this->assertSame(1, $pendientes->count());
        $this->assertSame(705, $pendientes->first()['nronota']);

        Carbon::setTestNow();
    }

    public function test_pendientes_omite_consultada_en_corrida_de_la_manana_en_la_tarde(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_schedule_hours' => '10,19',
            'cotiz.mercadopublico.resultados_skip_consultadas_mismo_dia' => true,
            'cotiz.mercadopublico.resultados_filtrar_por_ultimo_cambio' => true,
        ]);

        Nota::query()->create([
            'nronota' => 720,
            'descripcion' => 'Procesada a las 10; no repetir a las 19',
            'fecha' => '2026-07-01',
            'usuario' => 'admin',
            'empresa' => 'A',
            'encargado' => '720-1-COT26',
            'nota_softland' => 72000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 720,
            'codigo_proceso' => '720-1-COT26',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'fecha_ultimo_cambio' => Carbon::parse('2026-07-12 09:15:00', 'America/Santiago'),
            'ultimo_consultado_en' => Carbon::parse('2026-07-12 10:30:00', 'America/Santiago'),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-12 19:00:00', 'America/Santiago'));
        $service = $this->app->make(NotaMpResultadosService::class);
        $this->assertSame(0, $service->notasPendientesConsulta()->count());

        Carbon::setTestNow(Carbon::parse('2026-07-13 10:00:00', 'America/Santiago'));
        $pendientes = $service->notasPendientesConsulta();
        $this->assertSame(1, $pendientes->count());
        $this->assertSame(720, $pendientes->first()['nronota']);

        Carbon::setTestNow();
    }

    public function test_oc_emitida_no_finaliza_seguimiento_sin_ocompra_cuando_ganamos(): void
    {
        config([
            'cotiz.empresa_rut' => '76.356.855-5',
            'cotiz.mercadopublico.ticket' => 'test-ticket',
            'cotiz.mercadopublico.codigo_proveedor_por_rut' => [
                '763568555' => '1417881',
            ],
        ]);

        Carbon::setTestNow(Carbon::parse('2026-03-26 10:00:00', 'America/Santiago'));

        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);
        $nota = Nota::query()->create([
            'nronota' => 506,
            'descripcion' => 'OC emitida Reicol sin AG',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente test',
            'encargado' => '1411-882-COT26',
            'ocompra' => '',
            'nota_softland' => 50600,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/1411-882-COT26' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '1411-882-COT26',
                    'estado' => ['codigo' => 'oc_emitida', 'glosa' => 'OC emitida'],
                    'id_orden_compra' => 55258095,
                    'institucion' => ['organismo_comprador' => 'Municipalidad'],
                    'fechas' => [
                        'fecha_publicacion' => '2026-03-20 16:19',
                        'fecha_cierre' => '2026-03-25 09:00',
                        'fecha_ultimo_cambio' => '2026-03-25 11:00',
                    ],
                    'proveedores_cotizando' => [
                        [
                            'rut_proveedor' => '76.356.855-5',
                            'razon_social' => 'COMERCIALIZADORA REICOL SPA',
                            'proveedor_seleccionado' => 1,
                            'activo' => 1,
                            'id_oc' => 55258095,
                            'monto_total' => 120000,
                            'productos_cotizados' => [],
                        ],
                    ],
                ],
            ]),
            'api.mercadopublico.cl/servicios/v1/publico/ordenesdecompra.json*' => Http::response([
                'Cantidad' => 0,
                'Listado' => [],
            ]),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.iniciar'))
            ->assertOk();

        $this->assertDatabaseHas('nota_mp_seguimientos', [
            'nronota' => $nota->nronota,
            'estado_mp_codigo' => 'oc_emitida',
            'resultado_propio' => 'cerrada',
            'finalizado' => false,
            'id_orden_compra' => 55258095,
        ]);

        $this->assertDatabaseHas('notas', [
            'nronota' => $nota->nronota,
            'ocompra' => '',
        ]);

        Carbon::setTestNow();
    }

    public function test_pendientes_incluye_consultadas_hoy_si_skip_desactivado(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_skip_consultadas_mismo_dia' => false,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-12 15:00:00', 'America/Santiago'));

        Nota::query()->create([
            'nronota' => 703,
            'descripcion' => 'Consultada hoy',
            'fecha' => '2026-07-01',
            'usuario' => 'admin',
            'empresa' => 'C',
            'encargado' => '703-1-COT26',
            'nota_softland' => 70300,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 703,
            'codigo_proceso' => '703-1-COT26',
            'finalizado' => false,
            'ultimo_consultado_en' => Carbon::parse('2026-07-12 11:00:00', 'America/Santiago'),
        ]);

        $pendientes = $this->app->make(NotaMpResultadosService::class)->notasPendientesConsulta();

        $this->assertSame(1, $pendientes->count());
        $this->assertSame(703, $pendientes->first()['nronota']);

        Carbon::setTestNow();
    }

    public function test_pendientes_incluye_resultado_propio_pendiente_aunque_finalizado_true(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_skip_consultadas_mismo_dia' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-13 10:00:00', 'America/Santiago'));

        Nota::query()->create([
            'nronota' => 710,
            'descripcion' => 'Pendiente seguimiento inconsistente',
            'fecha' => '2026-07-01',
            'usuario' => 'admin',
            'empresa' => 'D',
            'encargado' => '710-1-COT26',
            'nota_softland' => 71000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 710,
            'codigo_proceso' => '710-1-COT26',
            'resultado_propio' => 'pendiente',
            // Inconsistencia legacy: badge pendiente pero finalizado=true
            'finalizado' => true,
            'ultimo_consultado_en' => Carbon::parse('2026-07-11 14:00:00', 'America/Santiago'),
        ]);

        $pendientes = $this->app->make(NotaMpResultadosService::class)->notasPendientesConsulta();

        $this->assertSame(1, $pendientes->count());
        $this->assertSame(710, $pendientes->first()['nronota']);

        Carbon::setTestNow();
    }

    public function test_pendientes_omite_ultimo_cambio_posterior_al_slot_manana(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_schedule_hours' => '10,19',
            'cotiz.mercadopublico.resultados_skip_consultadas_mismo_dia' => true,
            'cotiz.mercadopublico.resultados_filtrar_por_ultimo_cambio' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-22 10:00:00', 'America/Santiago'));

        Nota::query()->create([
            'nronota' => 13884,
            'descripcion' => 'Cambio 14:05 — diferir a las 19',
            'fecha' => '2026-07-21',
            'usuario' => 'admin',
            'empresa' => 'A',
            'encargado' => '1173430-112-COT26',
            'nota_softland' => 1388400,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);
        Nota::query()->create([
            'nronota' => 13890,
            'descripcion' => 'Cambio 09:00 — entra a las 10',
            'fecha' => '2026-07-21',
            'usuario' => 'admin',
            'empresa' => 'B',
            'encargado' => '2771-405-COT26',
            'nota_softland' => 1389000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 13884,
            'codigo_proceso' => '1173430-112-COT26',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'fecha_ultimo_cambio' => Carbon::parse('2026-07-22 14:05:00', 'America/Santiago'),
            'ultimo_consultado_en' => Carbon::parse('2026-07-21 19:00:00', 'America/Santiago'),
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => 13890,
            'codigo_proceso' => '2771-405-COT26',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'fecha_ultimo_cambio' => Carbon::parse('2026-07-22 09:00:00', 'America/Santiago'),
            'ultimo_consultado_en' => Carbon::parse('2026-07-21 19:00:00', 'America/Santiago'),
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $cutoff = $service->cutoffUltimoCambioCorrida();
        $this->assertTrue($cutoff->equalTo(Carbon::parse('2026-07-22 10:00:00', 'America/Santiago')));
        $this->assertTrue(
            $service->primerHorarioProcesoDesde(Carbon::parse('2026-07-22 14:05:00', 'America/Santiago'))
                ->equalTo(Carbon::parse('2026-07-22 19:00:00', 'America/Santiago')),
        );

        $pendientes = $service->notasPendientesConsulta();
        $this->assertSame(1, $pendientes->count());
        $this->assertSame(13890, $pendientes->first()['nronota']);

        Carbon::setTestNow();
    }

    public function test_pendientes_incluye_ultimo_cambio_en_slot_tarde(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_schedule_hours' => '10,19',
            'cotiz.mercadopublico.resultados_skip_consultadas_mismo_dia' => true,
            'cotiz.mercadopublico.resultados_filtrar_por_ultimo_cambio' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-22 19:00:00', 'America/Santiago'));

        Nota::query()->create([
            'nronota' => 13884,
            'descripcion' => 'Cambio 14:05 — entra a las 19',
            'fecha' => '2026-07-21',
            'usuario' => 'admin',
            'empresa' => 'A',
            'encargado' => '1173430-112-COT26',
            'nota_softland' => 1388400,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 13884,
            'codigo_proceso' => '1173430-112-COT26',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'fecha_ultimo_cambio' => Carbon::parse('2026-07-22 14:05:00', 'America/Santiago'),
            'ultimo_consultado_en' => Carbon::parse('2026-07-21 19:00:00', 'America/Santiago'),
        ]);

        $pendientes = $this->app->make(NotaMpResultadosService::class)->notasPendientesConsulta();

        $this->assertSame(1, $pendientes->count());
        $this->assertSame(13884, $pendientes->first()['nronota']);

        Carbon::setTestNow();
    }

    public function test_consultar_ahora_antes_del_slot_omite_cambio_17_05(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_schedule_hours' => '10,19',
            'cotiz.mercadopublico.resultados_skip_consultadas_mismo_dia' => true,
            'cotiz.mercadopublico.resultados_filtrar_por_ultimo_cambio' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-22 17:30:00', 'America/Santiago'));

        Nota::query()->create([
            'nronota' => 13609,
            'descripcion' => 'Cambio 17:05 — solo desde las 19',
            'fecha' => '2026-07-10',
            'usuario' => 'admin',
            'empresa' => 'A',
            'encargado' => '673721-4-COT26',
            'nota_softland' => 1360900,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 13609,
            'codigo_proceso' => '673721-4-COT26',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'fecha_ultimo_cambio' => Carbon::parse('2026-07-22 17:05:00', 'America/Santiago'),
            'ultimo_consultado_en' => Carbon::parse('2026-07-21 19:00:00', 'America/Santiago'),
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $this->assertTrue(
            $service->primerHorarioProcesoDesde(Carbon::parse('2026-07-22 17:05:00', 'America/Santiago'))
                ->equalTo(Carbon::parse('2026-07-22 19:00:00', 'America/Santiago')),
        );
        $this->assertSame(0, $service->notasPendientesConsulta()->count());

        Carbon::setTestNow();
    }

    public function test_pendientes_incluye_fallida_aunque_ultimo_cambio_posterior_al_slot(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_schedule_hours' => '10,19',
            'cotiz.mercadopublico.resultados_skip_consultadas_mismo_dia' => true,
            'cotiz.mercadopublico.resultados_filtrar_por_ultimo_cambio' => true,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-22 10:00:00', 'America/Santiago'));

        Nota::query()->create([
            'nronota' => 13900,
            'descripcion' => 'Fallida — reintento en corrida siguiente',
            'fecha' => '2026-07-21',
            'usuario' => 'admin',
            'empresa' => 'C',
            'encargado' => '13900-1-COT26',
            'nota_softland' => 1390000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 13900,
            'codigo_proceso' => '13900-1-COT26',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'fecha_ultimo_cambio' => Carbon::parse('2026-07-22 14:05:00', 'America/Santiago'),
            'ultimo_consultado_en' => Carbon::parse('2026-07-21 19:00:00', 'America/Santiago'),
        ]);

        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => Carbon::parse('2026-07-21 19:05:00', 'America/Santiago'),
            'fin' => Carbon::parse('2026-07-21 19:10:00', 'America/Santiago'),
            'estado' => 'error',
            'total_notas' => 1,
            'pendientes_json' => [],
            'notas_procesadas' => 1,
            'notas_con_cambio' => 0,
        ]);
        NotaMpCorridaDetalle::query()->create([
            'corrida_id' => $corrida->id,
            'nronota' => 13900,
            'codigo_proceso' => '13900-1-COT26',
            'exito' => false,
            'mensaje' => 'HTTP 504 Gateway Timeout',
        ]);

        $pendientes = $this->app->make(NotaMpResultadosService::class)->notasPendientesConsulta();

        $this->assertSame(1, $pendientes->count());
        $this->assertSame(13900, $pendientes->first()['nronota']);

        Carbon::setTestNow();
    }

    public function test_primer_horario_proceso_desde_mapea_slots(): void
    {
        config([
            'app.timezone' => 'America/Santiago',
            'cotiz.mercadopublico.resultados_schedule_hours' => '10,19',
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);

        $this->assertTrue(
            $service->primerHorarioProcesoDesde(Carbon::parse('2026-07-22 17:05:00', 'America/Santiago'))
                ->equalTo(Carbon::parse('2026-07-22 19:00:00', 'America/Santiago')),
        );
        $this->assertTrue(
            $service->primerHorarioProcesoDesde(Carbon::parse('2026-07-22 09:00:00', 'America/Santiago'))
                ->equalTo(Carbon::parse('2026-07-22 10:00:00', 'America/Santiago')),
        );
        $this->assertTrue(
            $service->primerHorarioProcesoDesde(Carbon::parse('2026-07-22 20:00:00', 'America/Santiago'))
                ->equalTo(Carbon::parse('2026-07-23 10:00:00', 'America/Santiago')),
        );
        $this->assertTrue(
            $service->primerHorarioProcesoDesde(Carbon::parse('2026-07-22 10:00:00', 'America/Santiago'))
                ->equalTo(Carbon::parse('2026-07-22 10:00:00', 'America/Santiago')),
        );
    }

    public function test_limpiar_en_curso_si_detalle_ya_existe(): void
    {
        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'sistema',
            'inicio' => now()->subHour(),
            'estado' => 'running',
            'total_notas' => 2,
            'notas_procesadas' => 1,
            'nronota_actual' => 5525,
            'codigo_actual' => '5525-117-COT26',
            'nota_inicio_at' => now()->subMinutes(3),
            'en_curso_json' => [[
                'nronota' => 5525,
                'codigo' => '5525-117-COT26',
                'started_at' => now()->subMinutes(3)->toIso8601String(),
            ]],
            'pendientes_json' => [
                ['nronota' => 5525, 'codigo' => '5525-117-COT26'],
                ['nronota' => 5526, 'codigo' => '5526-1-COT26'],
            ],
            'recientes_json' => [[
                'nronota' => 5525,
                'codigo' => '5525-117-COT26',
                'exito' => true,
                'ms' => 11300,
            ]],
        ]);

        NotaMpCorridaDetalle::query()->create([
            'corrida_id' => $corrida->id,
            'nronota' => 5525,
            'codigo_proceso' => '5525-117-COT26',
            'exito' => true,
            'mensaje' => 'OK',
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $service->limpiarEnCursoSiDetalleYaExiste($corrida->fresh());

        $corrida->refresh();
        $this->assertNull($corrida->codigo_actual);
        $this->assertNull($corrida->nronota_actual);
        $this->assertNull($corrida->en_curso_json);
    }

    public function test_avanzar_indice_si_detalle_ya_existe(): void
    {
        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'sistema',
            'inicio' => now()->subHour(),
            'estado' => 'running',
            'total_notas' => 2,
            'notas_procesadas' => 0,
            'codigo_actual' => '5525-117-COT26',
            'pendientes_json' => [
                ['nronota' => 5525, 'codigo' => '5525-117-COT26'],
                ['nronota' => 5526, 'codigo' => '5526-1-COT26'],
            ],
        ]);

        NotaMpCorridaDetalle::query()->create([
            'corrida_id' => $corrida->id,
            'nronota' => 5525,
            'codigo_proceso' => '5525-117-COT26',
            'exito' => true,
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $this->assertSame(1, $service->avanzarIndiceSiDetalleYaExiste($corrida->fresh()));

        $corrida->refresh();
        $this->assertSame(1, (int) $corrida->notas_procesadas);
    }

    public function test_estado_corrida_alerta_cuando_nota_actual_lleva_mas_de_tres_minutos(): void
    {
        config([
            'cotiz.mercadopublico.resultados_nota_alerta_segundos' => 180,
            'cotiz.mercadopublico.resultados_nota_max_segundos' => 180,
        ]);

        NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now()->subHour(),
            'estado' => 'running',
            'total_notas' => 100,
            'notas_procesadas' => 50,
            'codigo_actual' => '974556-11-COT26',
            'nronota_actual' => 999,
            'nota_inicio_at' => now()->subMinutes(4),
            'pendientes_json' => [],
            'updated_at' => now()->subMinutes(4),
        ]);

        $estado = $this->app->make(NotaMpResultadosService::class)->estadoCorrida();

        $this->assertTrue($estado['en_curso']);
        $this->assertNotNull($estado['alerta']);
        $this->assertStringContainsString('974556-11-COT26', $estado['alerta']);
        $this->assertStringContainsString('210 s', $estado['alerta']);
        $this->assertGreaterThanOrEqual(180, $estado['segundos_en_nota_actual']);
        $this->assertSame('lenta', $estado['stats']['estado_nota'] ?? null);
    }

    public function test_estado_corrida_inicio_en_hora_chile(): void
    {
        config(['app.timezone' => 'America/Santiago']);
        Carbon::setTestNow(Carbon::parse('2026-08-20 10:45:00', 'America/Santiago'));

        NotaMpCorrida::query()->create([
            'usuario' => 'sistema',
            'inicio' => Carbon::parse('2026-08-20 05:00:01', 'America/Santiago'),
            'estado' => 'running',
            'total_notas' => 460,
            'notas_procesadas' => 134,
            'pendientes_json' => [
                ['nronota' => 1, 'codigo' => '4294-49-COT26'],
            ],
        ]);

        $estado = $this->app->make(NotaMpResultadosService::class)->estadoCorrida();

        $this->assertTrue($estado['en_curso']);
        $this->assertSame('20/08/2026 05:00:01', $estado['inicio']);

        Carbon::setTestNow();
    }

    public function test_push_reciente_acumula_stats_corrida(): void
    {
        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now(),
            'estado' => 'running',
            'total_notas' => 3,
            'notas_procesadas' => 0,
            'pendientes_json' => [],
        ]);

        $service = $this->app->make(NotaMpResultadosService::class);
        $service->pushReciente($corrida, [
            'nronota' => 1,
            'codigo' => '100-1-COT26',
            'exito' => true,
            'ms' => 3000,
        ]);
        $service->pushReciente($corrida, [
            'nronota' => 2,
            'codigo' => '200-1-COT26',
            'exito' => false,
            'ms' => 180000,
            'mensaje' => '504',
        ]);

        $corrida->refresh();
        $stats = $corrida->stats_json;
        $this->assertSame(180000, (int) ($stats['max_ms'] ?? 0));
        $this->assertSame('200-1-COT26', $stats['max_codigo'] ?? null);
        $this->assertSame(2, (int) ($stats['count'] ?? 0));

        $resumen = $service->statsCorridaResumen($corrida, 2, 400, null);
        $this->assertSame(91500, $resumen['promedio_ms']);
        $this->assertSame(180000, $resumen['max_ms']);
    }

    public function test_estado_corrida_incluye_config_mp_efectiva(): void
    {
        config([
            'cotiz.mercadopublico.api_timeout_segundos' => 45,
            'cotiz.mercadopublico.api_low_speed_time_segundos' => 20,
            'cotiz.mercadopublico.api_reintentos_http' => 3,
            'cotiz.mercadopublico.resultados_delay_ms' => 500,
            'cotiz.mercadopublico.resultados_concurrencia' => 5,
        ]);

        NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now(),
            'estado' => 'running',
            'total_notas' => 1,
            'notas_procesadas' => 0,
            'codigo_actual' => '897-13-COT26',
            'en_curso_json' => [['nronota' => 1, 'codigo' => '897-13-COT26']],
            'pendientes_json' => [['nronota' => 1, 'codigo' => '897-13-COT26']],
        ]);

        $estado = $this->app->make(NotaMpResultadosService::class)->estadoCorrida();

        $this->assertArrayHasKey('config_mp', $estado);
        $this->assertSame(45, $estado['config_mp']['timeout_seg']);
        $this->assertSame(20, $estado['config_mp']['low_speed_seg']);
        $this->assertSame(3, $estado['config_mp']['reintentos']);
        $this->assertSame(500, $estado['config_mp']['delay_ms']);
        $this->assertSame(5, $estado['config_mp']['concurrencia']);
        $this->assertSame(5, $estado['concurrencia']);
        $this->assertCount(1, $estado['notas_en_curso']);
        $this->assertSame('897-13-COT26', $estado['notas_en_curso'][0]['codigo']);
    }

    public function test_concurrencia_resultados_respeta_tope_configurable(): void
    {
        config([
            'cotiz.mercadopublico.resultados_concurrencia' => 200,
            'cotiz.mercadopublico.resultados_concurrencia_max' => 25,
        ]);

        $this->assertSame(25, NotaMpResultadosService::concurrenciaResultadosEfectiva());
        $this->assertSame(25, NotaMpResultadosService::configMpEfectiva()['concurrencia']);

        config(['cotiz.mercadopublico.resultados_concurrencia' => 8]);

        $this->assertSame(8, NotaMpResultadosService::concurrenciaResultadosEfectiva());
    }

    public function test_corrida_masiva_consulta_lote_en_paralelo(): void
    {
        config([
            'cotiz.mercadopublico.resultados_concurrencia' => 5,
            'cotiz.mercadopublico.resultados_stagger_ms' => 0,
            'cotiz.mercadopublico.api_reintentos_http' => 1,
            'cotiz.mercadopublico.resultados_delay_ms' => 0,
        ]);

        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        foreach ([7101, 7102, 7103] as $i => $nronota) {
            Nota::query()->create([
                'nronota' => $nronota,
                'descripcion' => 'Lote paralelo '.$nronota,
                'fecha' => now()->subDays(3 - $i)->toDateString(),
                'usuario' => 'admin',
                'empresa' => 'Cliente '.$nronota,
                'encargado' => $nronota.'-1-COT26',
                'nota_softland' => 710000 + $nronota,
                'enviadoapi' => 0,
                'factor_precio_venta' => 1.22,
            ]);
        }

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
            $codigo = strtoupper(basename($path));

            return Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => $codigo,
                    'estado' => ['codigo' => 'publicada', 'glosa' => 'Publicada'],
                    'institucion' => ['organismo_comprador' => 'Test'],
                    'proveedores_cotizando' => [],
                ],
            ]);
        });

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.iniciar'))
            ->assertOk()
            ->assertJsonPath('estado.en_curso', false);

        $this->assertDatabaseHas('nota_mp_corridas', [
            'estado' => 'ok',
            'total_notas' => 3,
            'notas_procesadas' => 3,
        ]);

        Http::assertSentCount(3);

        foreach ([7101, 7102, 7103] as $nronota) {
            $this->assertDatabaseHas('nota_mp_seguimientos', [
                'nronota' => $nronota,
                'estado_mp_glosa' => 'Publicada',
            ]);
        }
    }

    public function test_config_mp_efectiva_respeta_tope_timeout_y_low_speed(): void
    {
        $efectiva = NotaMpResultadosService::configMpEfectiva();

        $this->assertLessThanOrEqual(45, $efectiva['timeout_seg']);
        $this->assertLessThanOrEqual(20, $efectiva['low_speed_seg']);
        $this->assertGreaterThanOrEqual(15, $efectiva['timeout_seg']);
        $this->assertGreaterThanOrEqual(5, $efectiva['low_speed_seg']);
    }

    public function test_consultar_nota_no_llama_api_si_deadline_ya_vencio(): void
    {
        $nota = Nota::query()->create([
            'nronota' => 777,
            'descripcion' => 'Deadline test',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '897-13-COT26',
            'nota_softland' => 77700,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now(),
            'estado' => 'running',
            'total_notas' => 1,
            'notas_procesadas' => 0,
            'pendientes_json' => [['nronota' => 777, 'codigo' => '897-13-COT26']],
        ]);

        Http::fake();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(NotaMpResultadosService::mensajeTiempoMaximoNota());

        $this->app->make(NotaMpResultadosService::class)->consultarNota(
            $nota->nronota,
            $corrida,
            'admin',
            microtime(true) - 1,
        );

        Http::assertNothingSent();
    }

    public function test_cerradas_muestra_ejecutivo_y_exporta_csv(): void
    {
        $admin = User::factory()->create([
            'username' => 'admin',
            'nombre' => 'Ana',
            'apellidop' => 'Ejecutiva',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        Nota::query()->create([
            'nronota' => 910,
            'descripcion' => 'Cerrada propia',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente ACME',
            'encargado' => '910-1-COT26',
            'nota_softland' => 91000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 910,
            'codigo_proceso' => '910-1-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'estado_mp_glosa' => 'Proveedor seleccionado',
            'organismo' => 'Municipalidad Test',
            'rut_ganador' => '76779675-7',
            'razon_social_ganador' => 'INTEGRAMUNDO SPA',
            'monto_total_ganador' => 150000,
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'fecha_publicacion' => '2026-04-01 10:00:00',
            'ultimo_consultado_en' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.cerradas'))
            ->assertOk()
            ->assertSee('Ejecutivo', false)
            ->assertSee('Ana Ejecutiva', false)
            ->assertSee('Descargar CSV', false);

        $response = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.cerradas.exportar'));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('910-1-COT26', $response->streamedContent());
        $this->assertStringContainsString('Ana Ejecutiva', $response->streamedContent());
        $this->assertStringContainsString('Sí', $response->streamedContent());
    }

    public function test_cerradas_ordena_y_filtra_por_fecha_ultimo_cambio(): void
    {
        $admin = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        foreach ([911, 912, 913] as $nronota) {
            Nota::query()->create([
                'nronota' => $nronota,
                'descripcion' => 'Cerrada '.$nronota,
                'fecha' => now()->toDateString(),
                'usuario' => 'admin',
                'empresa' => 'Cliente',
                'encargado' => $nronota.'-1-COT26',
                'nota_softland' => $nronota * 100,
                'enviadoapi' => 0,
                'factor_precio_venta' => 1.22,
            ]);
        }

        NotaMpSeguimiento::query()->create([
            'nronota' => 911,
            'codigo_proceso' => '911-1-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'fecha_ultimo_cambio' => '2026-06-01 10:00:00',
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => 912,
            'codigo_proceso' => '912-1-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'fecha_ultimo_cambio' => '2026-06-15 10:00:00',
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => 913,
            'codigo_proceso' => '913-1-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'fecha_ultimo_cambio' => '2026-05-01 10:00:00',
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.cerradas'));

        $response->assertOk();
        $pos912 = strpos($response->getContent(), '912-1-COT26');
        $pos911 = strpos($response->getContent(), '911-1-COT26');
        $pos913 = strpos($response->getContent(), '913-1-COT26');
        $this->assertNotFalse($pos912);
        $this->assertNotFalse($pos911);
        $this->assertNotFalse($pos913);
        $this->assertTrue($pos912 < $pos911);
        $this->assertTrue($pos911 < $pos913);

        $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.cerradas', [
                'cambio_desde' => '2026-06-01',
                'cambio_hasta' => '2026-06-30',
            ]))
            ->assertOk()
            ->assertSee('912-1-COT26', false)
            ->assertSee('911-1-COT26', false)
            ->assertDontSee('913-1-COT26', false);
    }

    public function test_pendientes_seguimiento_listado_y_boton_en_index(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        Nota::query()->create([
            'nronota' => 920,
            'descripcion' => 'Pendiente seguimiento sin prov',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '920-1-COT26',
            'nota_softland' => 92000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 920,
            'codigo_proceso' => '920-1-COT26',
            'estado_mp_codigo' => 'publicada',
            'estado_mp_glosa' => 'Publicada',
            'organismo' => 'Municipalidad Test',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'fecha_publicacion' => '2026-05-01 10:00:00',
            'fecha_ultimo_cambio' => '2026-05-02 11:00:00',
            'ultimo_consultado_en' => now(),
        ]);

        Nota::query()->create([
            'nronota' => 921,
            'descripcion' => 'Pendiente con prov seleccionado',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '921-1-COT26',
            'nota_softland' => 92100,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 921,
            'codigo_proceso' => '921-1-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'estado_mp_glosa' => 'Proveedor seleccionado',
            'organismo' => 'Municipalidad Test',
            'razon_social_ganador' => 'PROVEEDOR SPA',
            'rut_ganador' => '11111111-1',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'fecha_publicacion' => '2026-05-01 10:00:00',
            'fecha_ultimo_cambio' => '2026-05-03 11:00:00',
            'ultimo_consultado_en' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.index'))
            ->assertOk()
            ->assertSee('Pendientes seguimiento', false)
            ->assertSee('Segundo llamado', false)
            ->assertSee('920-1-COT26', false);

        $html = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.pendientes'))
            ->assertOk()
            ->assertSee('920-1-COT26', false)
            ->assertSee('921-1-COT26', false)
            ->assertSee('Consultar MP', false)
            ->getContent();

        $this->assertSame(2, substr_count($html, 'Consultar MP'));
        $this->assertSame(1, substr_count($html, 'Comparar'));
    }

    public function test_pendientes_ordena_por_columna_sort(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        Nota::query()->create([
            'nronota' => 930,
            'descripcion' => 'Pendiente A',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '930-1-COT26',
            'nota_softland' => 93000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => 930,
            'codigo_proceso' => '930-1-COT26',
            'estado_mp_codigo' => 'publicada',
            'estado_mp_glosa' => 'Publicada',
            'organismo' => 'Zeta Organismo',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'fecha_publicacion' => '2026-05-01 10:00:00',
            'fecha_ultimo_cambio' => '2026-05-10 11:00:00',
            'monto_total_ganador' => 1000,
            'ultimo_consultado_en' => now(),
        ]);

        Nota::query()->create([
            'nronota' => 931,
            'descripcion' => 'Pendiente B',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '931-1-COT26',
            'nota_softland' => 93100,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => 931,
            'codigo_proceso' => '931-1-COT26',
            'estado_mp_codigo' => 'publicada',
            'estado_mp_glosa' => 'Publicada',
            'organismo' => 'Alpha Organismo',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'fecha_publicacion' => '2026-05-01 10:00:00',
            'fecha_ultimo_cambio' => '2026-05-11 11:00:00',
            'monto_total_ganador' => 5000,
            'ultimo_consultado_en' => now(),
        ]);

        $asc = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.pendientes', [
                'sort' => 'organismo',
                'dir' => 'asc',
            ]))
            ->assertOk()
            ->assertSee('sort=organismo', false)
            ->getContent();

        $posAlpha = strpos($asc, 'Alpha Organismo');
        $posZeta = strpos($asc, 'Zeta Organismo');
        $this->assertNotFalse($posAlpha);
        $this->assertNotFalse($posZeta);
        $this->assertLessThan($posZeta, $posAlpha);

        $desc = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.pendientes', [
                'sort' => 'monto',
                'dir' => 'desc',
            ]))
            ->assertOk()
            ->getContent();

        $pos5000 = strpos($desc, '5.000');
        $pos1000 = strpos($desc, '1.000');
        $this->assertNotFalse($pos5000);
        $this->assertNotFalse($pos1000);
        $this->assertLessThan($pos1000, $pos5000);
    }

    public function test_segundo_llamado_listado_y_boton_en_index(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        Nota::query()->create([
            'nronota' => 940,
            'descripcion' => 'Segundo llamado publicada',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '940-1-COT26',
            'nota_softland' => 94000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => 940,
            'codigo_proceso' => '940-1-COT26',
            'estado_mp_codigo' => 'publicada',
            'estado_mp_glosa' => 'Publicada',
            'organismo' => 'Municipalidad Test',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'convocatoria_estado' => 2,
            'convocatoria_descripcion' => 'Segundo llamado',
            'fecha_cierre_segundo_llamado' => '2026-07-11 21:38:00',
            'fecha_publicacion' => '2026-05-01 10:00:00',
            'ultimo_consultado_en' => now(),
        ]);

        Nota::query()->create([
            'nronota' => 941,
            'descripcion' => 'Primer llamado no debe listarse',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '941-1-COT26',
            'nota_softland' => 94100,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => 941,
            'codigo_proceso' => '941-1-COT26',
            'estado_mp_codigo' => 'publicada',
            'estado_mp_glosa' => 'Publicada',
            'organismo' => 'Municipalidad Test',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'convocatoria_estado' => 1,
            'convocatoria_descripcion' => 'Primer llamado',
            'fecha_publicacion' => '2026-05-01 10:00:00',
            'ultimo_consultado_en' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.index'))
            ->assertOk()
            ->assertSee('Segundo llamado', false)
            ->assertSee(route('admin.compra-agil.resultados.segundo-llamado', [], false), false);

        $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.segundo-llamado'))
            ->assertOk()
            ->assertSee('940-1-COT26', false)
            ->assertSee('Segundo llamado', false)
            ->assertDontSee('941-1-COT26', false);
    }

    public function test_todas_las_notas_listado_exporta_y_boton_en_index(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        Nota::query()->create([
            'nronota' => 930,
            'descripcion' => 'Pendiente en listado todas',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '930-1-COT26',
            'nota_softland' => 93000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 930,
            'codigo_proceso' => '930-1-COT26',
            'estado_mp_codigo' => 'publicada',
            'estado_mp_glosa' => 'Publicada',
            'organismo' => 'Municipalidad Test',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'fecha_publicacion' => '2026-05-01 10:00:00',
            'fecha_ultimo_cambio' => '2026-05-02 11:00:00',
            'ultimo_consultado_en' => now(),
        ]);

        Nota::query()->create([
            'nronota' => 932,
            'descripcion' => 'Cerrada en listado todas',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '932-1-COT26',
            'nota_softland' => 93200,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 932,
            'codigo_proceso' => '932-1-COT26',
            'estado_mp_codigo' => 'cerrada',
            'estado_mp_glosa' => 'Cerrada',
            'organismo' => 'Municipalidad Test',
            'razon_social_ganador' => 'GANADOR SPA',
            'rut_ganador' => '22222222-2',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'fecha_publicacion' => '2026-04-01 10:00:00',
            'fecha_ultimo_cambio' => '2026-04-10 11:00:00',
            'ultimo_consultado_en' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.index'))
            ->assertOk()
            ->assertSee('Todas las notas', false);

        $html = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.todas'))
            ->assertOk()
            ->assertSee('930-1-COT26', false)
            ->assertSee('932-1-COT26', false)
            ->assertSee('Detalle', false)
            ->getContent();

        $this->assertSame(2, substr_count($html, 'Consultar MP'));
        $this->assertSame(1, substr_count($html, 'Comparar'));

        $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.todas', ['seguimiento' => 'cerrada']))
            ->assertOk()
            ->assertSee('932-1-COT26', false)
            ->assertDontSee('930-1-COT26', false);

        $csv = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.todas.exportar'))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->streamedContent();

        $this->assertStringContainsString('930-1-COT26', $csv);
        $this->assertStringContainsString('932-1-COT26', $csv);
        $this->assertStringContainsString('Seguimiento', $csv);
    }

    public function test_todas_filtra_por_ejecutivo(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);
        User::factory()->create([
            'username' => 'ejecutivo',
            'nombre' => 'Juan',
            'apellidop' => 'Pérez',
            'perfil' => User::PERFIL_EJECUTIVO,
        ]);
        User::factory()->create([
            'username' => 'otro_ej',
            'nombre' => 'Ana',
            'apellidop' => 'López',
            'perfil' => User::PERFIL_EJECUTIVO,
        ]);

        Nota::query()->create([
            'nronota' => 933,
            'descripcion' => 'De ejecutivo',
            'fecha' => now()->toDateString(),
            'usuario' => 'ejecutivo',
            'empresa' => 'Cliente Ejecutivo',
            'encargado' => '933-1-COT26',
            'nota_softland' => 93300,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        Nota::query()->create([
            'nronota' => 934,
            'descripcion' => 'De otro',
            'fecha' => now()->toDateString(),
            'usuario' => 'otro_ej',
            'empresa' => 'Cliente Otro',
            'encargado' => '934-1-COT26',
            'nota_softland' => 93400,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.todas', ['usuario' => 'ejecutivo']))
            ->assertOk()
            ->assertSee('name="usuario"', false)
            ->assertSee('933-1-COT26', false)
            ->assertDontSee('934-1-COT26', false)
            ->assertSee('Juan Pérez', false);
    }

    public function test_todas_incluye_nota_sin_consultar_mp_por_codigo_ca(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        Nota::query()->create([
            'nronota' => 13561,
            'descripcion' => 'Cotiz Quilpue sin consultar MP',
            'fecha' => '2026-07-05',
            'usuario' => 'admin',
            'empresa' => 'I MUNICIPALIDAD DE QUILPUE',
            'encargado' => '2428-902-COT26',
            'nota_softland' => 1356100,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        $html = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.todas', ['codigo_proceso' => '2428-902-COT26']))
            ->assertOk()
            ->assertSee('13561', false)
            ->assertSee('2428-902-COT26', false)
            ->assertSee('Sin consultar MP', false)
            ->assertSee('Consultar MP', false)
            ->getContent();

        $this->assertSame(0, substr_count($html, 'btn-detalle-mp'));
        $this->assertStringContainsString('dataRowTodas', $html);
        $this->assertStringContainsString('actualizarFilaTodas', $html);
    }

    public function test_consultar_individual_responde_cambio_estado(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        $nota = Nota::query()->create([
            'nronota' => 931,
            'descripcion' => 'Consulta individual cambio',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '931-1-COT26',
            'nota_softland' => 93100,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 931,
            'codigo_proceso' => '931-1-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'estado_mp_glosa' => 'Proveedor seleccionado',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'ultimo_consultado_en' => now()->subDay(),
        ]);

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/931-1-COT26' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '931-1-COT26',
                    'estado' => ['codigo' => 'proveedor_seleccionado', 'glosa' => 'Proveedor seleccionado'],
                    'id_orden_compra' => 55070998,
                    'institucion' => ['organismo_comprador' => 'Municipalidad'],
                    'fechas' => [
                        'fecha_publicacion' => '2026-05-01 10:00',
                        'fecha_cierre' => '2026-05-10 09:00',
                        'fecha_ultimo_cambio' => '2026-05-11 11:00',
                        'fecha_cancelacion' => null,
                    ],
                    'convocatoria' => [
                        'estado_convocatoria' => 1,
                        'descripcion' => 'Primer llamado',
                        'fecha_cierre_primer_llamado' => '2026-05-10 09:00',
                        'fecha_cierre_segundo_llamado' => null,
                    ],
                    'proveedores_cotizando' => [
                        [
                            'id_cotizacion' => 1,
                            'rut_proveedor' => '76.779.675-7',
                            'razon_social' => 'INTEGRAMUNDO SPA',
                            'proveedor_seleccionado' => 1,
                            'activo' => 1,
                            'id_oc' => 55070998,
                            'monto_total' => 120000,
                            'productos_cotizados' => [],
                        ],
                    ],
                ],
            ]),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.consultar-individual', ['nronota' => $nota->nronota]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('resultado.cambio', true)
            ->assertJsonPath('resultado.resultado_anterior', 'pendiente')
            ->assertJsonPath('resultado.resultado_propio', 'cerrada')
            ->assertJsonPath('resultado.estado_anterior', 'proveedor_seleccionado')
            ->assertJsonStructure([
                'resultado' => ['ms_total', 'ms_api', 'ms_guardado'],
            ]);
    }

    public function test_consultar_individual_actualiza_seguimiento(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        $nota = Nota::query()->create([
            'nronota' => 930,
            'descripcion' => 'Consulta individual',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '930-1-COT26',
            'nota_softland' => 93000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 930,
            'codigo_proceso' => '930-1-COT26',
            'estado_mp_codigo' => 'publicada',
            'estado_mp_glosa' => 'Publicada',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'ultimo_consultado_en' => now()->subDay(),
        ]);

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/930-1-COT26' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '930-1-COT26',
                    'estado' => ['codigo' => 'proveedor_seleccionado', 'glosa' => 'Proveedor seleccionado'],
                    'id_orden_compra' => 55070999,
                    'institucion' => ['organismo_comprador' => 'Municipalidad'],
                    'fechas' => [
                        'fecha_publicacion' => '2026-05-01 10:00',
                        'fecha_cierre' => '2026-05-10 09:00',
                        'fecha_ultimo_cambio' => '2026-05-11 11:00',
                        'fecha_cancelacion' => null,
                    ],
                    'convocatoria' => [
                        'estado_convocatoria' => 1,
                        'descripcion' => 'Primer llamado',
                        'fecha_cierre_primer_llamado' => '2026-05-10 09:00',
                        'fecha_cierre_segundo_llamado' => null,
                    ],
                    'proveedores_cotizando' => [
                        [
                            'id_cotizacion' => 1,
                            'rut_proveedor' => '76.779.675-7',
                            'razon_social' => 'INTEGRAMUNDO SPA',
                            'proveedor_seleccionado' => 1,
                            'activo' => 1,
                            'id_oc' => 55070999,
                            'monto_total' => 120000,
                            'productos_cotizados' => [],
                        ],
                    ],
                ],
            ]),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.consultar-individual', ['nronota' => $nota->nronota]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('resultado.resultado_propio', 'cerrada');

        $this->assertDatabaseHas('nota_mp_seguimientos', [
            'nronota' => $nota->nronota,
            'resultado_propio' => 'cerrada',
            'finalizado' => false,
        ]);
    }

    public function test_consultar_individual_oc_entregada_a_otra_empresa_del_grupo_finaliza_sin_buscar_codigo(): void
    {
        config([
            'cotiz.empresa_rut' => '76.356.855-5',
            'cotiz.reicol_rut' => '76.356.855-5',
            'cotiz.romulo_rut' => '76.185.139-K',
        ]);

        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        $nota = Nota::query()->create([
            'nronota' => 14726,
            'descripcion' => 'Ganada por Romulo',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '3482-106-COT26',
            'nota_softland' => 14726,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 14726,
            'codigo_proceso' => '3482-106-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'ultimo_consultado_en' => now()->subDay(),
        ]);

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/3482-106-COT26' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '3482-106-COT26',
                    'estado' => ['codigo' => 'oc_emitida', 'glosa' => 'OC emitida'],
                    'id_orden_compra' => 55258095,
                    'institucion' => ['organismo_comprador' => 'Municipalidad'],
                    'fechas' => [
                        'fecha_publicacion' => '2026-09-01 10:00',
                        'fecha_cierre' => '2026-09-05 09:00',
                        'fecha_ultimo_cambio' => '2026-09-08 11:00',
                        'fecha_cancelacion' => null,
                    ],
                    'convocatoria' => [
                        'estado_convocatoria' => 1,
                        'descripcion' => 'Primer llamado',
                        'fecha_cierre_primer_llamado' => '2026-09-05 09:00',
                        'fecha_cierre_segundo_llamado' => null,
                    ],
                    'proveedores_cotizando' => [
                        [
                            'id_cotizacion' => 1,
                            'rut_proveedor' => '76.185.139-K',
                            'razon_social' => 'COMERCIAL ROMULO SPA',
                            'proveedor_seleccionado' => 1,
                            'activo' => 1,
                            'id_oc' => 55258095,
                            'monto_total' => 120000,
                            'productos_cotizados' => [],
                        ],
                    ],
                ],
            ]),
            'api.mercadopublico.cl/*' => Http::response(['Listado' => []]),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.consultar-individual', ['nronota' => $nota->nronota]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('resultado.orden_compra_estado', 'otra_empresa')
            ->assertJsonPath('resultado.orden_compra_texto', 'OC entregada a otra empresa')
            ->assertJsonPath('resultado.es_ganador_propio', false);

        $this->assertDatabaseHas('nota_mp_seguimientos', [
            'nronota' => $nota->nronota,
            'id_orden_compra' => 55258095,
            'finalizado' => true,
        ]);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.mercadopublico.cl/servicios'));
    }

    public function test_cerrar_seguimientos_oc_resueltos_solo_otra_empresa_o_codigo_vencido(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-27 12:00:00', 'America/Santiago'));
        config([
            'cotiz.empresa_rut' => '76.356.855-5',
            'cotiz.mercadopublico.oc_codigo_plazo_dias' => 60,
        ]);

        foreach ([14726, 14727, 14728, 14729] as $nronota) {
            Nota::query()->create([
                'nronota' => $nronota,
                'descripcion' => 'Seguimiento '.$nronota,
                'fecha' => now()->toDateString(),
                'usuario' => 'admin',
                'empresa' => 'Cliente',
                'encargado' => $nronota.'-1-COT26',
                'nota_softland' => $nronota,
                'enviadoapi' => 0,
                'factor_precio_venta' => 1.22,
            ]);
        }

        $base = ['resultado_propio' => 'cerrada', 'finalizado' => false, 'estado_mp_codigo' => 'oc_emitida', 'id_orden_compra' => 55258095];
        // Otra empresa: se cierra.
        NotaMpSeguimiento::query()->create($base + ['nronota' => 14726, 'codigo_proceso' => '14726-1-COT26', 'rut_ganador' => '76185139-K', 'razon_social_ganador' => 'COMERCIAL ROMULO SPA', 'fecha_ultimo_cambio' => now()->subDays(5)]);
        // Propio con plazo vencido: se cierra.
        NotaMpSeguimiento::query()->create($base + ['nronota' => 14727, 'codigo_proceso' => '14727-1-COT26', 'rut_ganador' => '76356855-5', 'fecha_ultimo_cambio' => now()->subDays(90)]);
        // Propio dentro del plazo: sigue buscando.
        NotaMpSeguimiento::query()->create($base + ['nronota' => 14728, 'codigo_proceso' => '14728-1-COT26', 'rut_ganador' => '76356855-5', 'fecha_ultimo_cambio' => now()->subDays(5)]);
        // Propio con OC por emitir: sigue abierto.
        NotaMpSeguimiento::query()->create(['nronota' => 14729, 'codigo_proceso' => '14729-1-COT26', 'rut_ganador' => '76356855-5', 'estado_mp_codigo' => 'proveedor_seleccionado', 'id_orden_compra' => 55258096, 'resultado_propio' => 'cerrada', 'finalizado' => false]);

        $service = app(NotaMpResultadosService::class);

        $simulado = $service->cerrarSeguimientosOcResueltos(dryRun: true);
        $this->assertEqualsCanonicalizing([14726, 14727], array_column($simulado, 'nronota'));
        $this->assertSame(0, NotaMpSeguimiento::query()->where('finalizado', true)->count());

        $service->cerrarSeguimientosOcResueltos(dryRun: false);
        $this->assertEqualsCanonicalizing(
            [14726, 14727],
            NotaMpSeguimiento::query()->where('finalizado', true)->pluck('nronota')->map(fn ($n) => (int) $n)->all()
        );

        Carbon::setTestNow();
    }

    public function test_consultar_individual_permitido_con_corrida_masiva_en_curso(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        NotaMpCorrida::query()->create([
            'usuario' => 'admin',
            'inicio' => now()->subMinutes(5),
            'estado' => 'running',
            'total_notas' => 50,
            'notas_procesadas' => 10,
            'notas_con_cambio' => 2,
            'pendientes_json' => [
                ['nronota' => 900, 'codigo' => '900-1-COT26'],
                ['nronota' => 901, 'codigo' => '901-1-COT26'],
            ],
        ]);

        $nota = Nota::query()->create([
            'nronota' => 932,
            'descripcion' => 'Consulta individual con corrida masiva',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '932-1-COT26',
            'nota_softland' => 93200,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 932,
            'codigo_proceso' => '932-1-COT26',
            'estado_mp_codigo' => 'publicada',
            'estado_mp_glosa' => 'Publicada',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'ultimo_consultado_en' => now()->subDay(),
        ]);

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/932-1-COT26' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '932-1-COT26',
                    'estado' => ['codigo' => 'cerrada', 'glosa' => 'Cerrada'],
                    'id_orden_compra' => null,
                    'institucion' => ['organismo_comprador' => 'Ejercito'],
                    'fechas' => [
                        'fecha_publicacion' => '2026-07-01 10:00',
                        'fecha_cierre' => '2026-07-05 09:00',
                        'fecha_ultimo_cambio' => '2026-07-04 17:05',
                        'fecha_cancelacion' => null,
                    ],
                    'convocatoria' => [
                        'estado_convocatoria' => 1,
                        'descripcion' => 'Primer llamado',
                        'fecha_cierre_primer_llamado' => '2026-07-05 09:00',
                        'fecha_cierre_segundo_llamado' => null,
                    ],
                    'proveedores_cotizando' => [],
                ],
            ]),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.consultar-individual', ['nronota' => $nota->nronota]))
            ->assertOk()
            ->assertJsonPath('ok', true);

        $corridaMasiva = $this->app->make(NotaMpResultadosService::class)->corridaEnCurso();
        $this->assertNotNull($corridaMasiva);
        $this->assertSame(50, (int) $corridaMasiva->total_notas);
        $this->assertSame(10, (int) $corridaMasiva->notas_procesadas);

        $this->assertDatabaseHas('nota_mp_corridas', [
            'estado' => 'running',
            'total_notas' => 50,
        ]);
        $this->assertDatabaseHas('nota_mp_corridas', [
            'estado' => 'ok',
            'total_notas' => 1,
            'notas_procesadas' => 1,
        ]);
    }

    public function test_reporte_productos_ganados_filtra_por_fecha_y_ganador(): void
    {
        config([
            'cotiz.reicol_rut' => '76.356.855-5',
            'cotiz.romulo_rut' => '76.779.675-7',
        ]);

        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        Maeprod::query()->create([
            'prod_item' => 'P001',
            'prod_nombre' => 'Nombre maestro P001',
        ]);
        Maeprod::query()->create([
            'prod_item' => 'P002',
            'prod_nombre' => 'Nombre maestro P002',
        ]);

        foreach ([901, 902, 903] as $nronota) {
            Nota::query()->create([
                'nronota' => $nronota,
                'descripcion' => 'Test productos ganados '.$nronota,
                'fecha' => now()->toDateString(),
                'usuario' => 'admin',
                'empresa' => 'Cliente',
                'encargado' => $nronota.'-1-COT26',
                'ocompra' => $nronota === 901 ? 'OC-TEST-901' : '',
                'nota_softland' => 90000 + $nronota,
                'enviadoapi' => 0,
                'factor_precio_venta' => 1.22,
            ]);
        }

        NotaMpSeguimiento::query()->create([
            'nronota' => 901,
            'codigo_proceso' => '901-1-COT26',
            'fecha_publicacion' => '2026-02-01 10:00:00',
            'fecha_cierre' => '2026-03-15 18:00:00',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => 902,
            'codigo_proceso' => '902-1-COT26',
            'fecha_publicacion' => '2026-02-10 10:00:00',
            'fecha_cierre_primer_llamado' => '2026-03-22 18:00:00',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 903,
            'codigo_proceso' => '903-1-COT26',
            'fecha_publicacion' => '2026-03-05 10:00:00',
            'fecha_cierre' => '2026-03-18 18:00:00',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
        ]);

        NotaDetalle::query()->create([
            'nronota' => 901,
            'prod_item' => 'P001',
            'prod_valor' => 10000,
            'cantidad' => 5,
            'fechahora' => now(),
            'orden' => 1,
            'prod_item_agile' => '14111509',
            'prod_descripcion_agile' => 'GREDAS ESCOLARES DE 1 KILO',
        ]);

        NotaDetalle::query()->create([
            'nronota' => 902,
            'prod_item' => 'P002',
            'prod_valor' => 7500,
            'cantidad' => 2,
            'fechahora' => now(),
            'orden' => 1,
            'prod_item_agile' => '45101903',
            'prod_descripcion_agile' => 'PERFORADORA METAL 2 DEDOS',
        ]);

        $ofertaReicol = NotaMpOferta::query()->create([
            'nronota' => 901,
            'rut_proveedor' => '76356855-5',
            'razon_social' => 'REICOL SPA',
            'proveedor_seleccionado' => true,
            'monto_total' => 50000,
            'es_propio' => true,
        ]);
        NotaMpOfertaLinea::query()->create([
            'oferta_id' => $ofertaReicol->id,
            'codigo_producto' => '14111509',
            'nombre_producto' => 'Artículos de papelería',
            'descripcion' => 'GREDAS ESCOLARES DE 1 KILO',
            'cantidad' => 2,
            'precio_unitario' => 10000,
            'monto_total' => 20000,
        ]);
        NotaMpOfertaLinea::query()->create([
            'oferta_id' => $ofertaReicol->id,
            'codigo_producto' => '14111509',
            'nombre_producto' => 'Artículos de papelería',
            'descripcion' => 'GREDAS ESCOLARES DE 1 KILO',
            'cantidad' => 3,
            'precio_unitario' => 10000,
            'monto_total' => 30000,
        ]);

        $ofertaRomulo = NotaMpOferta::query()->create([
            'nronota' => 902,
            'rut_proveedor' => '99999999-9',
            'razon_social' => 'COMERCIALIZADORA ROMULO LIMITADA',
            'proveedor_seleccionado' => true,
            'monto_total' => 15000,
            'es_propio' => false,
        ]);
        NotaMpOfertaLinea::query()->create([
            'oferta_id' => $ofertaRomulo->id,
            'codigo_producto' => '45101903',
            'nombre_producto' => 'Perforadoras de papel',
            'descripcion' => 'PERFORADORA METAL 2 DEDOS',
            'cantidad' => 1,
            'precio_unitario' => 15000,
            'monto_total' => 15000,
        ]);

        $ofertaPendiente = NotaMpOferta::query()->create([
            'nronota' => 903,
            'rut_proveedor' => '76356855-5',
            'razon_social' => 'COMERCIALIZADORA REICOL SPA',
            'proveedor_seleccionado' => true,
            'monto_total' => 8000,
            'es_propio' => true,
        ]);
        NotaMpOfertaLinea::query()->create([
            'oferta_id' => $ofertaPendiente->id,
            'codigo_producto' => 'P003',
            'nombre_producto' => 'Producto pendiente',
            'cantidad' => 1,
            'precio_unitario' => 8000,
            'monto_total' => 8000,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.reportes'))
            ->assertOk()
            ->assertSee('Reportes', false)
            ->assertSee('Productos proveedor seleccionado', false)
            ->assertSee('Otros ganadores', false)
            ->assertSee('Todos', false)
            ->assertSee('Match Agile ↔ producto maestro', false)
            ->assertSee('Generar CSV', false)
            ->assertSee('Filtrar por', false)
            ->assertSee('Proveedor seleccionado', false);

        $encolar = $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.reportes.productos-ganados.generar'), [
                'fecha_desde' => '2026-03-01',
                'fecha_hasta' => '2026-03-31',
                'tipo_fecha' => 'cierre',
                'ganador' => 'reicol',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $jobId = $encolar->json('job_id');
        $this->assertNotEmpty($jobId);

        $estado = $this->actingAs($admin)
            ->getJson(route('admin.compra-agil.resultados.reportes.exportaciones.estado', ['jobId' => $jobId]))
            ->assertOk();

        $this->assertSame('completed', $estado->json('status'));
        $this->assertSame(100, $estado->json('percent'));
        $this->assertSame(1, (int) $estado->json('row_count'));

        $csv = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.reportes.exportaciones.descargar', ['jobId' => $jobId]))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=Windows-1252');

        $csvBody = $this->contenidoDescargaCsv($csv);
        $this->assertStringContainsString("sep=;\r\n", $csvBody);
        $this->assertStringContainsString('P001', $csvBody);
        $this->assertStringContainsString('Nombre maestro P001', $csvBody);
        $this->assertStringNotContainsString('Producto Agile (MP)', $csvBody);
        $this->assertStringNotContainsString('GREDAS ESCOLARES DE 1 KILO', $csvBody);
        $this->assertStringContainsString('5', $csvBody);
        $this->assertStringContainsString('50000', $csvBody);
        $this->assertStringNotContainsString('14111509', $csvBody);
        $this->assertStringNotContainsString(
            mb_convert_encoding('Artículos de papelería', 'Windows-1252', 'UTF-8'),
            $csvBody
        );
        $this->assertStringContainsString('Proveedor seleccionado', $csvBody);
        $this->assertStringNotContainsString('P002', $csvBody);
        $this->assertStringNotContainsString('45101903', $csvBody);

        $encolarRomulo = $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.reportes.productos-ganados.generar'), [
                'fecha_desde' => '2026-03-01',
                'fecha_hasta' => '2026-03-31',
                'tipo_fecha' => 'cierre',
                'ganador' => 'romulo',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $jobRomulo = $encolarRomulo->json('job_id');
        $csvRomulo = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.reportes.exportaciones.descargar', ['jobId' => $jobRomulo]))
            ->assertOk();

        $csvRomuloBody = $this->contenidoDescargaCsv($csvRomulo);
        $this->assertStringContainsString('P002', $csvRomuloBody);
        $this->assertStringContainsString('Nombre maestro P002', $csvRomuloBody);
        $this->assertStringNotContainsString('PERFORADORA METAL 2 DEDOS', $csvRomuloBody);
        $this->assertStringContainsString('15000', $csvRomuloBody);
        $this->assertStringNotContainsString('45101903', $csvRomuloBody);
        $this->assertStringNotContainsString('Perforadoras de papel', $csvRomuloBody);
        $this->assertStringNotContainsString('P001', $csvRomuloBody);

        $encolarDetalle = $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.reportes.productos-ganados.generar'), [
                'fecha_desde' => '2026-03-01',
                'fecha_hasta' => '2026-03-31',
                'tipo_fecha' => 'cierre',
                'ganador' => 'reicol',
                'formato' => 'detalle',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $jobDetalle = $encolarDetalle->json('job_id');
        $csvDetalle = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.reportes.exportaciones.descargar', ['jobId' => $jobDetalle]))
            ->assertOk();

        $detalleBody = $this->contenidoDescargaCsv($csvDetalle);
        $ansi = static fn (string $s): string => mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        $this->assertStringContainsString("sep=;\r\n", $detalleBody);
        $this->assertStringContainsString($ansi('Número nota'), $detalleBody);
        $this->assertStringContainsString($ansi('Número cotización'), $detalleBody);
        $this->assertStringContainsString('Orden de compra', $detalleBody);
        $this->assertStringContainsString('901', $detalleBody);
        $this->assertStringContainsString('901-1-COT26', $detalleBody);
        $this->assertStringContainsString('OC-TEST-901', $detalleBody);
        $this->assertStringContainsString('P001', $detalleBody);
        $this->assertStringContainsString('Nombre maestro P001', $detalleBody);
        $this->assertStringContainsString('Producto Agile (MP)', $detalleBody);
        $this->assertStringContainsString('GREDAS ESCOLARES DE 1 KILO', $detalleBody);
        $this->assertStringContainsString('50000', $detalleBody);
        $this->assertStringNotContainsString('14111509', $detalleBody);
        $this->assertStringNotContainsString('P002', $detalleBody);

        $this->actingAs($admin)
            ->getJson(route('admin.compra-agil.resultados.reportes.exportaciones.estado', ['jobId' => $jobId]))
            ->assertNotFound();
    }

    public function test_reporte_productos_ganados_aceptada_cuenta_como_proveedor_del_sitio(): void
    {
        config([
            'cotiz.empresa_rut' => '76.356.855-5',
            'cotiz.reicol_rut' => '76.356.855-5',
            'cotiz.romulo_rut' => '76.185.139-K',
        ]);

        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        Maeprod::query()->create([
            'prod_item' => 'ACEPT01',
            'prod_nombre' => 'Producto aceptada sitio',
        ]);

        Nota::query()->create([
            'nronota' => 17103,
            'descripcion' => 'Test aceptada otro ganador MP',
            'fecha' => '2026-11-09',
            'usuario' => 'admin',
            'empresa' => 'UNIVERSIDAD DE SANTIAGO DE CHILE',
            'encargado' => '867990-840-COT26',
            'ocompra' => '867990-858-AG26',
            'estado' => 'aceptada',
            'fecha_envio_oc' => '2026-11-12',
            'nota_softland' => 97103,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 17103,
            'codigo_proceso' => '867990-840-COT26',
            'fecha_publicacion' => '2026-11-01 10:00:00',
            'fecha_cierre' => '2026-11-10 18:00:00',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'rut_ganador' => '76275329-4',
            'razon_social_ganador' => 'COMERCIALIZADORA DE EQUIPAMIENTO MEDICO JOSE RODRIGO ECHEGOYEN BRAVO E',
        ]);

        NotaDetalle::query()->create([
            'nronota' => 17103,
            'prod_item' => 'ACEPT01',
            'prod_valor' => 1000,
            'cantidad' => 3,
            'fechahora' => now(),
            'orden' => 1,
        ]);

        NotaMpOferta::query()->create([
            'nronota' => 17103,
            'rut_proveedor' => '76275329-4',
            'razon_social' => 'COMERCIALIZADORA DE EQUIPAMIENTO MEDICO JOSE RODRIGO ECHEGOYEN BRAVO E',
            'proveedor_seleccionado' => true,
            'monto_total' => 3000,
            'es_propio' => false,
        ]);

        $svc = app(\App\Services\NotaMpResultadosService::class);
        $filtrosBase = [
            'fecha_desde' => '2026-11-01',
            'fecha_hasta' => '2026-11-30',
            'tipo_fecha' => 'cierre',
        ];

        $reicol = $svc->productosGanadosDetalleExportar($filtrosBase + ['ganador' => 'reicol']);
        $this->assertCount(1, $reicol);
        $this->assertSame(17103, (int) $reicol->first()->nronota);
        $this->assertSame('Reicol', $reicol->first()->proveedor_seleccionado);

        $otros = $svc->productosGanadosDetalleExportar($filtrosBase + ['ganador' => 'otros']);
        $this->assertTrue($otros->where('nronota', 17103)->isEmpty());

        $romulo = $svc->productosGanadosDetalleExportar($filtrosBase + ['ganador' => 'romulo']);
        $this->assertTrue($romulo->where('nronota', 17103)->isEmpty());

        $todos = $svc->productosGanadosDetalleExportar($filtrosBase + ['ganador' => 'todos']);
        $this->assertCount(1, $todos->where('nronota', 17103));
        $this->assertSame('Reicol', $todos->firstWhere('nronota', 17103)->proveedor_seleccionado);

        $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.reportes'))
            ->assertOk()
            ->assertSee('aceptada', false)
            ->assertSee('proveedor de esta instancia', false);
    }

    public function test_reporte_productos_ganados_incluye_aceptada_aunque_mp_este_cancelada(): void
    {
        config([
            'cotiz.empresa_rut' => '76.356.855-5',
            'cotiz.reicol_rut' => '76.356.855-5',
            'cotiz.romulo_rut' => '76.185.139-K',
        ]);

        Maeprod::query()->create([
            'prod_item' => 'ACEPT02',
            'prod_nombre' => 'Producto aceptada cancelada MP',
        ]);

        Nota::query()->create([
            'nronota' => 16694,
            'descripcion' => 'Test aceptada con MP cancelada',
            'fecha' => '2026-09-10',
            'usuario' => 'admin',
            'empresa' => 'ORGANISMO PRUEBA',
            'encargado' => '2429-1009-COT26',
            'ocompra' => '2429-1302-AG26',
            'estado' => 'aceptada',
            'fecha_envio_oc' => '2026-11-06',
            'nota_softland' => 96694,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 16694,
            'codigo_proceso' => '2429-1009-COT26',
            'fecha_publicacion' => '2026-09-10 20:01:00',
            'fecha_cierre' => '2026-09-11 20:30:00',
            'resultado_propio' => 'cancelada',
            'estado_mp_codigo' => 'cancelada',
            'estado_mp_glosa' => 'Cancelada',
            'finalizado' => true,
        ]);

        NotaDetalle::query()->create([
            'nronota' => 16694,
            'prod_item' => 'ACEPT02',
            'prod_valor' => 647,
            'cantidad' => 10,
            'fechahora' => now(),
            'orden' => 1,
        ]);

        $svc = app(\App\Services\NotaMpResultadosService::class);
        $filtrosBase = [
            'fecha_desde' => '2026-11-01',
            'fecha_hasta' => '2026-11-30',
            'tipo_fecha' => 'fecha_oc',
        ];

        $detalle = $svc->productosGanadosDetalleExportar($filtrosBase + ['ganador' => 'todos']);
        $mine = $detalle->where('nronota', 16694);
        $this->assertCount(1, $mine);
        $this->assertSame('Reicol', $mine->first()->proveedor_seleccionado);
        $this->assertSame('2429-1009-COT26', $mine->first()->numero_cotizacion);

        $reicol = $svc->productosGanadosDetalleExportar($filtrosBase + ['ganador' => 'reicol']);
        $this->assertCount(1, $reicol->where('nronota', 16694));

        $otros = $svc->productosGanadosDetalleExportar($filtrosBase + ['ganador' => 'otros']);
        $this->assertTrue($otros->where('nronota', 16694)->isEmpty());
    }

    public function test_reporte_productos_ganados_usa_descripcion_maestro_si_no_esta_en_maeprod(): void
    {
        config([
            'cotiz.reicol_rut' => '76.356.855-5',
            'cotiz.romulo_rut' => '76.779.675-7',
        ]);

        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        Nota::query()->create([
            'nronota' => 910,
            'descripcion' => 'Test sin maeprod',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '910-1-COT26',
            'ocompra' => 'OC-910',
            'nota_softland' => 90910,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 910,
            'codigo_proceso' => '910-1-COT26',
            'fecha_publicacion' => '2026-03-01 10:00:00',
            'fecha_cierre' => '2026-03-20 18:00:00',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
        ]);

        NotaDetalle::query()->create([
            'nronota' => 910,
            'prod_item' => 'SIN-MAE',
            'prod_valor' => 2000,
            'cantidad' => 3,
            'fechahora' => now(),
            'orden' => 1,
            'prod_item_agile' => '99999999',
            'prod_descripcion_agile' => 'Desc agile fallback',
            'prod_descripcion_maestro' => 'Desc maestro desde nota',
        ]);

        $oferta = NotaMpOferta::query()->create([
            'nronota' => 910,
            'rut_proveedor' => '76356855-5',
            'razon_social' => 'REICOL SPA',
            'proveedor_seleccionado' => true,
            'monto_total' => 6000,
            'es_propio' => true,
        ]);
        NotaMpOfertaLinea::query()->create([
            'oferta_id' => $oferta->id,
            'codigo_producto' => '99999999',
            'nombre_producto' => 'Ignorar nombre oferta',
            'descripcion' => 'Ignorar',
            'cantidad' => 3,
            'precio_unitario' => 2000,
            'monto_total' => 6000,
        ]);

        $encolarDetalle = $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.reportes.productos-ganados.generar'), [
                'fecha_desde' => '2026-03-01',
                'fecha_hasta' => '2026-03-31',
                'tipo_fecha' => 'cierre',
                'ganador' => 'reicol',
                'formato' => 'detalle',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $csvDetalle = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.reportes.exportaciones.descargar', [
                'jobId' => $encolarDetalle->json('job_id'),
            ]))
            ->assertOk();

        $detalleBody = $this->contenidoDescargaCsv($csvDetalle);
        $this->assertStringContainsString('SIN-MAE', $detalleBody);
        $this->assertStringContainsString('Desc maestro desde nota', $detalleBody);
        $this->assertStringContainsString('Desc agile fallback', $detalleBody);

        $encolarResumen = $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.reportes.productos-ganados.generar'), [
                'fecha_desde' => '2026-03-01',
                'fecha_hasta' => '2026-03-31',
                'tipo_fecha' => 'cierre',
                'ganador' => 'reicol',
                'formato' => 'resumen',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $csvResumen = $this->actingAs($admin)
            ->get(route('admin.compra-agil.resultados.reportes.exportaciones.descargar', [
                'jobId' => $encolarResumen->json('job_id'),
            ]))
            ->assertOk();

        $resumenBody = $this->contenidoDescargaCsv($csvResumen);
        $this->assertStringContainsString('SIN-MAE', $resumenBody);
        $this->assertStringContainsString('Desc maestro desde nota', $resumenBody);
        $this->assertStringNotContainsString('Desc agile fallback', $resumenBody);
        $this->assertStringNotContainsString('Producto Agile (MP)', $resumenBody);
        $this->assertStringContainsString('6000', $resumenBody);
    }

    public function test_reporte_productos_ganados_detalle_usa_solo_descripcion_agile_de_la_nota(): void
    {
        config([
            'cotiz.reicol_rut' => '76.356.855-5',
            'cotiz.romulo_rut' => '76.779.675-7',
        ]);

        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        Maeprod::query()->create([
            'prod_item' => 'FUNDA01',
            'prod_nombre' => 'FUNDA PLASTICA ADIX CARTA',
        ]);

        Nota::query()->create([
            'nronota' => 920,
            'descripcion' => 'Test agile solo desde nota',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => 'Cliente',
            'encargado' => '920-1-COT26',
            'ocompra' => '920-1-AG26',
            'nota_softland' => 90920,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 920,
            'codigo_proceso' => '920-1-COT26',
            'fecha_publicacion' => '2026-03-01 10:00:00',
            'fecha_cierre' => '2026-03-20 18:00:00',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
        ]);

        NotaDetalle::query()->create([
            'nronota' => 920,
            'prod_item' => 'FUNDA01',
            'prod_valor' => 150,
            'cantidad' => 10,
            'fechahora' => now(),
            'orden' => 1,
            'prod_item_agile' => '44122000',
            'prod_descripcion_agile' => 'FUNDA DESDE NOTADETALLE',
        ]);

        $oferta = NotaMpOferta::query()->create([
            'nronota' => 920,
            'rut_proveedor' => '99999999-9',
            'razon_social' => 'COMERCIALIZADORA ROMULO LIMITADA',
            'proveedor_seleccionado' => true,
            'monto_total' => 1500,
            'es_propio' => false,
        ]);
        NotaMpOfertaLinea::query()->create([
            'oferta_id' => $oferta->id,
            'codigo_producto' => '44122000',
            'nombre_producto' => 'Fundas plásticas',
            'descripcion' => 'FUNDA SOLO EN OFERTA NO DEBE SALIR',
            'cantidad' => 10,
            'precio_unitario' => 150,
            'monto_total' => 1500,
        ]);

        $encolar = $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.reportes.productos-ganados.generar'), [
                'fecha_desde' => '2026-03-01',
                'fecha_hasta' => '2026-03-31',
                'tipo_fecha' => 'cierre',
                'ganador' => 'romulo',
                'formato' => 'detalle',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $csv = $this->contenidoDescargaCsv(
            $this->actingAs($admin)
                ->get(route('admin.compra-agil.resultados.reportes.exportaciones.descargar', [
                    'jobId' => $encolar->json('job_id'),
                ]))
                ->assertOk()
        );

        $this->assertStringContainsString('FUNDA01', $csv);
        $this->assertStringContainsString('FUNDA PLASTICA ADIX CARTA', $csv);
        $this->assertStringContainsString('FUNDA DESDE NOTADETALLE', $csv);
        $this->assertStringNotContainsString('FUNDA SOLO EN OFERTA NO DEBE SALIR', $csv);
        $this->assertStringContainsString('Producto Agile (MP)', $csv);
    }

    public function test_reporte_match_agile_maestro_exporta_desde_agilemaeprod(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'perfil' => User::PERFIL_SUPERADMIN]);

        Maeprod::query()->create([
            'prod_item' => 'CALC01',
            'prod_nombre' => 'CALCULADORA BASICA OFICINA',
        ]);

        DB::table('agilemaeprod')->insert([
            'prod_item_agile' => '44101800',
            'prod_descripcion_agile' => 'CALCULADORA ELECTRONICA 12 DIGITOS MP',
            'prod_item' => 'CALC01',
        ]);

        $encolar = $this->actingAs($admin)
            ->postJson(route('admin.compra-agil.resultados.reportes.match-agile-maestro.generar'))
            ->assertOk()
            ->assertJsonPath('ok', true);

        $csv = $this->contenidoDescargaCsv(
            $this->actingAs($admin)
                ->get(route('admin.compra-agil.resultados.reportes.exportaciones.descargar', [
                    'jobId' => $encolar->json('job_id'),
                ]))
                ->assertOk()
        );

        $ansi = static fn (string $s): string => mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        $this->assertStringContainsString($ansi('Código producto maestro'), $csv);
        $this->assertStringContainsString($ansi('Descripción maestro'), $csv);
        $this->assertStringContainsString('Producto Agile (MP)', $csv);
        $this->assertStringContainsString('CALC01', $csv);
        $this->assertStringContainsString('CALCULADORA BASICA OFICINA', $csv);
        $this->assertStringContainsString('CALCULADORA ELECTRONICA 12 DIGITOS MP', $csv);

        // Excel: sep=; en la 1.ª línea; encabezados Windows-1252 en la 2.ª
        $lines = preg_split("/\r\n|\n|\r/", $csv) ?: [];
        $this->assertGreaterThanOrEqual(2, count($lines));
        $this->assertSame('sep=;', $lines[0]);
        $this->assertStringStartsWith(
            $ansi('Código producto maestro;Descripción maestro;Producto Agile (MP)'),
            trim($lines[1])
        );
    }

    public function test_consulta_running_sin_job_no_bloquea_el_pipeline_y_se_reanuda_si_esta_colgada(): void
    {
        Queue::fake();

        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'sistema',
            'inicio' => now()->subHours(6),
            'estado' => 'running',
            'total_notas' => 2,
            'notas_procesadas' => 1,
            'pendientes_json' => [
                ['nronota' => 1, 'codigo' => '1-1-COT26'],
                ['nronota' => 2, 'codigo' => '2-1-COT26'],
            ],
        ]);
        DB::table('nota_mp_corridas')->where('id', $corrida->id)->update([
            'inicio' => now()->subHours(6),
            'updated_at' => now()->subHours(6),
        ]);

        $service = app(NotaMpResultadosService::class);

        $this->assertFalse($service->consultaMasivaBloqueaPipeline());
        Queue::assertPushed(ProcessNotaMpCorridaJob::class, fn ($job) => $job->corridaId === $corrida->id);
    }

    public function test_consulta_running_con_job_en_cola_si_bloquea_el_pipeline(): void
    {
        $corrida = NotaMpCorrida::query()->create([
            'usuario' => 'sistema',
            'inicio' => now(),
            'estado' => 'running',
            'total_notas' => 2,
            'notas_procesadas' => 0,
            'pendientes_json' => [
                ['nronota' => 1, 'codigo' => '1-1-COT26'],
                ['nronota' => 2, 'codigo' => '2-1-COT26'],
            ],
        ]);

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => 'ProcessNotaMpCorridaJob i:'.$corrida->id.';',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ]);

        $this->assertTrue(app(NotaMpResultadosService::class)->consultaMasivaBloqueaPipeline());
        $this->assertSame('running', $corrida->fresh()->estado);
    }
}
