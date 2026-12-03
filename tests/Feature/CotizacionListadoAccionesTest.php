<?php

namespace Tests\Feature;

use App\Models\Maeprod;
use App\Models\Nota;
use App\Models\NotaMpSeguimiento;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CotizacionListadoAccionesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $ejecutivo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        $this->admin = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        $this->ejecutivo = User::factory()->create([
            'username' => 'ejecutivo',
            'perfil' => User::PERFIL_EJECUTIVO,
        ]);
    }

    public function test_superadmin_puede_aceptar_cotizacion(): void
    {
        $nota = $this->crearNota(['usuario' => 'ejecutivo', 'estado' => '']);

        $response = $this->actingAs($this->admin)->post(route('admin.cotizaciones.aceptar', $nota->nronota), [
            'ocompra' => '1234567890',
            'fecha_envio_oc' => '2026-10-15',
        ]);

        $response->assertRedirect(route('admin.cotizaciones.index'));
        $this->assertDatabaseHas('notas', [
            'nronota' => $nota->nronota,
            'estado' => 'aceptada',
            'estadousuario' => 'admin',
            'ocompra' => '1234567890',
            'ocompra_usuario' => 'admin',
            'fecha_envio_oc_usuario' => 'admin',
        ]);
        $nota->refresh();
        $this->assertSame('2026-10-15', $nota->fecha_envio_oc?->format('Y-m-d'));
        $this->assertNotNull($nota->ocompra_registrada_en);
    }

    public function test_aceptar_no_copia_ocompra_mp_a_manual(): void
    {
        $nota = $this->crearNota(['usuario' => 'ejecutivo', 'estado' => '']);
        NotaMpSeguimiento::query()->create([
            'nronota' => $nota->nronota,
            'codigo_proceso' => '100-1-COT26',
            'ocompra_mp' => '9876543210',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
        ]);

        $this->actingAs($this->admin)->post(route('admin.cotizaciones.aceptar', $nota->nronota), [
            'ocompra' => '9876543210',
            'fecha_envio_oc' => '2026-10-01T10:00',
        ]);

        $nota->refresh();
        $this->assertSame('', trim((string) $nota->ocompra));
        $this->assertTrue($nota->ocompraDesdeApi());
        $this->assertSame('9876543210', $nota->ocompraEfectiva());
    }

    public function test_aceptar_guarda_fecha_y_oc_modificadas_aunque_vengan_de_mp(): void
    {
        $nota = $this->crearNota(['usuario' => 'ejecutivo', 'estado' => '']);
        NotaMpSeguimiento::query()->create([
            'nronota' => $nota->nronota,
            'codigo_proceso' => '100-1-COT26',
            'ocompra_mp' => '2961-633-AG26',
            'oc_fecha_envio' => '2026-09-02 17:24:14',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.cotizaciones.aceptar', $nota->nronota), [
            'ocompra' => '1111-222-AG26',
            'fecha_envio_oc' => '2026-10-01',
        ]);

        $response->assertRedirect(route('admin.cotizaciones.index'));
        $nota->refresh();
        $this->assertTrue($nota->estaAceptada());
        $this->assertSame('1111-222-AG26', $nota->ocompra);
        $this->assertSame('1111-222-AG26', $nota->ocompraEfectiva());
        $this->assertSame('2026-10-01', $nota->fecha_envio_oc?->format('Y-m-d'));
        $this->assertSame('01/10/2026', $nota->formatoFechaEnvioOcEfectiva());
    }

    public function test_aceptar_usa_fecha_envio_de_mp_si_no_se_envia_manual(): void
    {
        $nota = $this->crearNota(['usuario' => 'ejecutivo', 'estado' => '']);
        NotaMpSeguimiento::query()->create([
            'nronota' => $nota->nronota,
            'codigo_proceso' => '100-1-COT26',
            'oc_fecha_envio' => '2026-09-02 17:24:14',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
        ]);

        $this->actingAs($this->admin)->post(route('admin.cotizaciones.aceptar', $nota->nronota));

        $nota->refresh();
        $this->assertTrue($nota->estaAceptada());
        $this->assertSame('2026-09-02', $nota->fecha_envio_oc?->format('Y-m-d'));
        $this->assertFalse($nota->fechaEnvioOcDesdeApi());
        $this->assertSame('2026-09-02', $nota->fechaEnvioOcEfectiva()?->format('Y-m-d'));
    }

    public function test_aceptada_sin_fecha_manual_muestra_fecha_mp_en_efectiva(): void
    {
        $nota = $this->crearNota(['usuario' => 'ejecutivo', 'estado' => 'aceptada']);
        NotaMpSeguimiento::query()->create([
            'nronota' => $nota->nronota,
            'codigo_proceso' => '100-1-COT26',
            'oc_fecha_envio' => '2026-09-02 17:24:14',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
        ]);

        $nota->load('mpSeguimiento');
        $this->assertTrue($nota->fechaEnvioOcDesdeApi());
        $this->assertSame('2026-09-02 17:24:14', $nota->fechaEnvioOcEfectiva()?->format('Y-m-d H:i:s'));
    }

    public function test_ejecutivo_no_puede_aceptar_cotizacion(): void
    {
        $nota = $this->crearNota(['usuario' => 'ejecutivo', 'estado' => '']);

        $response = $this->actingAs($this->ejecutivo)->post(route('admin.cotizaciones.aceptar', $nota->nronota));

        $response->assertForbidden();
    }

    public function test_enviar_marca_enviadoapi_cuando_api_responde_ok(): void
    {
        config([
            'cotiz.api_nota_envio.url' => 'https://api.test/nota',
            'cotiz.api_nota_envio.user' => 'apiuser',
            'cotiz.api_nota_envio.password' => 'secret',
        ]);

        Http::fake([
            'https://api.test/nota' => Http::response(['resultado' => 'OK'], 200),
        ]);

        $nota = $this->crearNota(['usuario' => 'ejecutivo', 'enviadoapi' => 0]);

        $response = $this->actingAs($this->ejecutivo)->post(route('admin.cotizaciones.enviar', $nota->nronota));

        $response->assertRedirect(route('admin.cotizaciones.index'));
        $this->assertDatabaseHas('notas', [
            'nronota' => $nota->nronota,
            'enviadoapi' => 1,
        ]);
    }

    public function test_no_puede_enviar_cotizacion_recibida_por_api(): void
    {
        Http::fake();

        $nota = $this->crearNota([
            'usuario' => 'ejecutivo',
            'enviadoapi' => 0,
            'notaorigen' => 99,
            'sistema' => 'Reicol',
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.cotizaciones.enviar', $nota->nronota));

        $response->assertRedirect(route('admin.cotizaciones.index'));
        $response->assertSessionHas('error', 'No se puede enviar una cotización recibida de otra instancia.');
        $this->assertDatabaseHas('notas', [
            'nronota' => $nota->nronota,
            'enviadoapi' => 0,
        ]);
        Http::assertNothingSent();
    }

    public function test_enviar_relay_usa_usuario_dueno_no_quien_envia_ni_credencial_api(): void
    {
        config([
            'cotiz.api_nota.url' => 'https://destino.test/api/v1/nota',
            'cotiz.api_nota.user' => 'api_nota_user',
            'cotiz.api_nota.password' => 'api_nota_secret',
            'cotiz.api_nota_envio.url' => '',
            'products.image_base_url' => '',
        ]);

        Http::fake([
            'destino.test/*' => Http::response(['resultado' => 'OK', 'nronota' => 88], 200),
        ]);

        $nota = $this->crearNota(['usuario' => 'ejecutivo', 'enviadoapi' => 0]);

        Maeprod::query()->create([
            'prod_item' => 'DEMO001',
            'prod_nombre' => 'Papel bond',
            'prod_familia' => 'PAPEL',
            'prod_valor' => 1000,
            'prod_valor_costo' => 800,
        ]);

        DB::table('notasdetalle')->insert([
            'nronota' => $nota->nronota,
            'prod_item' => 'DEMO001',
            'prod_valor' => 1000,
            'cantidad' => 1,
            'fechahora' => now(),
            'orden' => 1,
            'prod_valor_costo' => 800,
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.cotizaciones.enviar', $nota->nronota));

        $response->assertRedirect(route('admin.cotizaciones.index'));

        Http::assertSent(function ($request) {
            $data = $request->data();

            return $request->url() === 'https://destino.test/api/v1/nota'
                && ($data['accion'] ?? '') === 'graba_resumen'
                && ($data['usuario'] ?? '') === 'ejecutivo';
        });
    }

    public function test_enviar_relay_muestra_mensaje_remoto_cuando_par_responde_400(): void
    {
        config([
            'cotiz.api_nota.url' => 'https://cotiza.romulo.cl/api/v1/nota',
            'cotiz.api_nota.user' => 'api_nota_user',
            'cotiz.api_nota.password' => 'api_nota_secret',
            'cotiz.api_nota_envio.url' => '',
            'cotiz.sistema' => 'Reicol',
            'products.image_base_url' => '',
        ]);

        Http::fake([
            'cotiza.romulo.cl/up' => Http::response('ok', 200),
            'cotiza.romulo.cl/*' => Http::response([
                'resultado' => 'ERROR',
                'mensaje' => 'Usuario no existe: Invitado18CS',
            ], 400),
        ]);

        $nota = $this->crearNota([
            'usuario' => 'Invitado18CS',
            'encargado' => '2294-1487-COT26',
            'enviadoapi' => 0,
        ]);

        Maeprod::query()->create([
            'prod_item' => 'DEMO001',
            'prod_nombre' => 'Papel bond',
            'prod_familia' => 'PAPEL',
            'prod_valor' => 1000,
            'prod_valor_costo' => 800,
        ]);

        DB::table('notasdetalle')->insert([
            'nronota' => $nota->nronota,
            'prod_item' => 'DEMO001',
            'prod_valor' => 1000,
            'cantidad' => 1,
            'fechahora' => now(),
            'orden' => 1,
            'prod_valor_costo' => 800,
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.cotizaciones.enviar', $nota->nronota));

        $response->assertRedirect(route('admin.cotizaciones.index'));
        $response->assertSessionHas('error', 'Romulo: Usuario no existe: Invitado18CS');
        $this->assertDatabaseHas('notas', [
            'nronota' => $nota->nronota,
            'enviadoapi' => 0,
        ]);
    }

    public function test_enviar_rechaza_si_codigo_ya_existe_en_par(): void
    {
        config([
            'app.url' => 'https://cotiza.romulo.cl',
            'cotiz.sistema' => 'Romulo',
            'cotiz.api_nota.consulta_nro_cotizacion' => 'https://cotiza.reicol.cl/api/v1/nota-consulta',
            'cotiz.api_nota.user' => 'api_user',
            'cotiz.api_nota.password' => 'api_pass',
            'cotiz.api_nota.url' => '',
            'cotiz.api_nota_envio.url' => '',
        ]);

        Http::fake([
            'cotiza.reicol.cl/*' => Http::response([
                'resultado' => 'OK',
                'mensaje' => 'La cotización «2294-1487-COT26» ya existe (nota #99).',
                'nronota' => 99,
            ], 200),
        ]);

        $nota = $this->crearNota([
            'usuario' => 'ejecutivo',
            'encargado' => '2294-1487-COT26',
            'enviadoapi' => 0,
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.cotizaciones.enviar', $nota->nronota));

        $response->assertRedirect(route('admin.cotizaciones.index'));
        $response->assertSessionHas('error', 'La cotización «2294-1487-COT26» ya existe (nota #99).');
        $this->assertDatabaseHas('notas', [
            'nronota' => $nota->nronota,
            'enviadoapi' => 0,
        ]);
    }

    public function test_export_aceptadas_requiere_superadmin(): void
    {
        $this->actingAs($this->ejecutivo)
            ->get(route('admin.cotizaciones.export.aceptadas'))
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->get(route('admin.cotizaciones.export.aceptadas'))
            ->assertOk()
            ->assertHeader('content-disposition');
    }

    public function test_export_aceptadas_totales_por_producto_agrupa_lineas(): void
    {
        $this->actingAs($this->ejecutivo)
            ->get(route('admin.cotizaciones.export.aceptadas-totales-producto'))
            ->assertForbidden();

        $aceptada = $this->crearNota([
            'nronota' => 501,
            'usuario' => 'ejecutivo',
            'estado' => 'aceptada',
            'encargado' => 'COT-TOT',
            'fecha' => '2026-06-15',
        ]);
        $fueraRango = $this->crearNota([
            'nronota' => 503,
            'usuario' => 'ejecutivo',
            'estado' => 'aceptada',
            'encargado' => 'COT-OLD',
            'fecha' => '2025-01-10',
        ]);
        $pendiente = $this->crearNota([
            'nronota' => 502,
            'usuario' => 'ejecutivo',
            'estado' => null,
            'encargado' => 'COT-PEND',
            'fecha' => '2026-06-15',
        ]);

        Maeprod::query()->create([
            'prod_item' => 'PROD-TOT',
            'prod_nombre' => 'Producto totales',
            'prod_valor' => 1000,
            'prod_valor_costo' => 800,
        ]);

        DB::table('notasdetalle')->insert([
            [
                'nronota' => $aceptada->nronota,
                'prod_item' => 'PROD-TOT',
                'prod_valor' => 1000,
                'cantidad' => 2,
                'fechahora' => now(),
                'orden' => 1,
                'prod_valor_costo' => 800,
            ],
            [
                'nronota' => $aceptada->nronota,
                'prod_item' => 'PROD-TOT',
                'prod_valor' => 1000,
                'cantidad' => 3,
                'fechahora' => now(),
                'orden' => 2,
                'prod_valor_costo' => 800,
            ],
            [
                'nronota' => $fueraRango->nronota,
                'prod_item' => 'PROD-TOT',
                'prod_valor' => 1000,
                'cantidad' => 7,
                'fechahora' => now(),
                'orden' => 1,
                'prod_valor_costo' => 800,
            ],
            [
                'nronota' => $pendiente->nronota,
                'prod_item' => 'PROD-TOT',
                'prod_valor' => 1000,
                'cantidad' => 10,
                'fechahora' => now(),
                'orden' => 1,
                'prod_valor_costo' => 800,
            ],
        ]);

        $response = $this->actingAs($this->admin)
            ->get(route('admin.cotizaciones.export.aceptadas-totales-producto', [
                'fechadesde' => '2026-06-01',
                'fechahasta' => '2026-06-30',
            ]));

        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Código producto', $csv);
        $this->assertStringContainsString('PROD-TOT', $csv);
        $this->assertStringContainsString('Producto totales', $csv);
        $this->assertStringContainsString(';5;', $csv);
        $this->assertStringContainsString('5000', $csv);
        $this->assertStringNotContainsString('COT-PEND', $csv);
        $this->assertStringNotContainsString(';7;', $csv);
    }

    public function test_export_aceptadas_detalle_por_producto_incluye_lineas(): void
    {
        $this->actingAs($this->ejecutivo)
            ->get(route('admin.cotizaciones.export.aceptadas-detalle-producto'))
            ->assertForbidden();

        $aceptada = $this->crearNota([
            'nronota' => 601,
            'usuario' => 'ejecutivo',
            'estado' => 'aceptada',
            'encargado' => 'COT-DET',
            'ocompra' => 'OC-99',
            'fecha' => '2026-06-12',
        ]);
        $fueraRango = $this->crearNota([
            'nronota' => 603,
            'usuario' => 'ejecutivo',
            'estado' => 'aceptada',
            'encargado' => 'COT-OLD',
            'fecha' => '2025-02-01',
        ]);
        $pendiente = $this->crearNota([
            'nronota' => 602,
            'usuario' => 'ejecutivo',
            'estado' => null,
            'encargado' => 'COT-NO',
            'fecha' => '2026-06-12',
        ]);

        Maeprod::query()->create([
            'prod_item' => 'PROD-DET',
            'prod_nombre' => 'Producto detalle',
            'prod_valor' => 1500,
            'prod_valor_costo' => 900,
        ]);

        DB::table('notasdetalle')->insert([
            [
                'nronota' => $aceptada->nronota,
                'prod_item' => 'PROD-DET',
                'prod_valor' => 1500,
                'cantidad' => 2,
                'fechahora' => now(),
                'orden' => 1,
                'prod_valor_costo' => 900,
            ],
            [
                'nronota' => $fueraRango->nronota,
                'prod_item' => 'PROD-DET',
                'prod_valor' => 1500,
                'cantidad' => 1,
                'fechahora' => now(),
                'orden' => 1,
                'prod_valor_costo' => 900,
            ],
            [
                'nronota' => $pendiente->nronota,
                'prod_item' => 'PROD-DET',
                'prod_valor' => 1500,
                'cantidad' => 4,
                'fechahora' => now(),
                'orden' => 1,
                'prod_valor_costo' => 900,
            ],
        ]);

        $response = $this->actingAs($this->admin)
            ->get(route('admin.cotizaciones.export.aceptadas-detalle-producto', [
                'fechadesde' => '2026-06-01',
                'fechahasta' => '2026-06-30',
            ]));

        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Número nota', $csv);
        $this->assertStringContainsString('Fecha', $csv);
        $this->assertStringContainsString('12/06/2026', $csv);
        $this->assertStringContainsString('COT-DET', $csv);
        $this->assertStringContainsString('OC-99', $csv);
        $this->assertStringContainsString('PROD-DET', $csv);
        $this->assertStringContainsString('Producto detalle', $csv);
        $this->assertStringContainsString('3000', $csv);
        $this->assertStringNotContainsString('COT-NO', $csv);
        $this->assertStringNotContainsString('COT-OLD', $csv);
        $this->assertStringNotContainsString('01/02/2025', $csv);
    }

    public function test_listado_muestra_botones_export_aceptadas_producto(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.cotizaciones.index'))
            ->assertOk()
            ->assertSee('Descargar aceptadas totales por producto', false)
            ->assertSee('Descargar aceptadas detalle por producto', false);
    }

    public function test_export_sin_codigo_softland_vacio_sin_cotizaciones_aceptadas(): void
    {
        $nota = $this->crearNota(['usuario' => 'ejecutivo', 'estado' => null]);

        Maeprod::query()->create([
            'prod_item' => 'SINCOD02',
            'prod_nombre' => 'PRODUCTO PENDIENTE',
            'prod_valor' => 1000,
            'prod_valor_costo' => 800,
            'prod_item_softland' => null,
        ]);

        DB::table('notasdetalle')->insert([
            'nronota' => $nota->nronota,
            'prod_item' => 'SINCOD02',
            'prod_valor' => 1000,
            'cantidad' => 1,
            'fechahora' => now(),
            'orden' => 1,
            'prod_valor_costo' => 800,
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.cotizaciones.export.sin-codigo-softland'))
            ->assertRedirect(route('admin.cotizaciones.index'))
            ->assertSessionHas('warning');
    }

    public function test_export_sin_codigo_softland_incluye_producto_aceptado_sin_softland(): void
    {
        $nota = $this->crearNota(['usuario' => 'ejecutivo', 'estado' => 'aceptada']);

        Maeprod::query()->create([
            'prod_item' => 'SINCOD01',
            'prod_nombre' => 'PRODUCTO SIN SOFTLAND',
            'prod_valor' => 1000,
            'prod_valor_costo' => 800,
            'prod_item_softland' => null,
        ]);

        DB::table('notasdetalle')->insert([
            'nronota' => $nota->nronota,
            'prod_item' => 'SINCOD01',
            'prod_valor' => 1000,
            'cantidad' => 1,
            'fechahora' => now(),
            'orden' => 1,
            'prod_valor_costo' => 800,
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.cotizaciones.export.sin-codigo-softland'));

        $response->assertOk();
        $contenido = $response->streamedContent();
        $this->assertStringContainsString('SINCOD01', $contenido);
        $this->assertStringContainsString('PRODUCTO SIN SOFTLAND', $contenido);
    }

    public function test_export_detalle_sin_codigo_softland_vacio_sin_aceptadas(): void
    {
        $nota = $this->crearNota(['usuario' => 'ejecutivo', 'estado' => null]);

        Maeprod::query()->create([
            'prod_item' => 'DETSOFT02',
            'prod_nombre' => 'PRODUCTO PENDIENTE DETALLE',
            'prod_valor' => 1000,
            'prod_valor_costo' => 800,
            'prod_item_softland' => null,
        ]);

        DB::table('notasdetalle')->insert([
            'nronota' => $nota->nronota,
            'prod_item' => 'DETSOFT02',
            'prod_valor' => 1000,
            'cantidad' => 1,
            'fechahora' => now(),
            'orden' => 1,
            'prod_valor_costo' => 800,
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.cotizaciones.export.detalle-sin-codigo-softland'))
            ->assertRedirect(route('admin.cotizaciones.index'))
            ->assertSessionHas('warning');
    }

    public function test_export_detalle_sin_codigo_softland_csv_incluye_columnas_y_cotizacion(): void
    {
        $nota = $this->crearNota([
            'usuario' => 'ejecutivo',
            'estado' => 'aceptada',
            'empresa' => 'EMPRESA DETALLE SOFTLAND',
            'encargado' => '9999-1-COT26',
        ]);

        Maeprod::query()->create([
            'prod_item' => 'DETSOFT01',
            'prod_nombre' => 'PRODUCTO DETALLE SOFTLAND',
            'prod_valor' => 1000,
            'prod_valor_costo' => 800,
            'prod_item_softland' => null,
        ]);

        DB::table('notasdetalle')->insert([
            'nronota' => $nota->nronota,
            'prod_item' => 'DETSOFT01',
            'prod_valor' => 1000,
            'cantidad' => 1,
            'fechahora' => now(),
            'orden' => 1,
            'prod_valor_costo' => 800,
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.cotizaciones.export.detalle-sin-codigo-softland'));

        $response->assertOk();
        $contenido = $response->streamedContent();
        $this->assertStringContainsString('Código producto', $contenido);
        $this->assertStringContainsString('Línea', $contenido);
        $this->assertStringContainsString('Nro.Cotización', $contenido);
        $this->assertStringContainsString('DETSOFT01', $contenido);
        $this->assertStringContainsString('PRODUCTO DETALLE SOFTLAND', $contenido);
        $this->assertStringContainsString('EMPRESA DETALLE SOFTLAND', $contenido);
        $this->assertStringContainsString('9999-1-COT26', $contenido);
        $this->assertStringContainsString('1190', $contenido);
        $this->assertStringContainsString(';'.$nota->nronota.';1;', $contenido);
    }

    public function test_listado_muestra_alerta_segundo_llamado_solo_del_ejecutivo_logueado(): void
    {
        $propia = $this->crearNota([
            'nronota' => 201,
            'usuario' => 'ejecutivo',
            'encargado' => '201-1-COT26',
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => $propia->nronota,
            'codigo_proceso' => '201-1-COT26',
            'estado_mp_codigo' => 'publicada',
            'estado_mp_glosa' => 'Publicada',
            'organismo' => 'Municipalidad Test',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'convocatoria_estado' => 2,
            'convocatoria_descripcion' => 'Segundo llamado',
            'fecha_cierre_segundo_llamado' => '2026-07-11 21:38:00',
            'ultimo_consultado_en' => now(),
        ]);

        $ajena = $this->crearNota([
            'nronota' => 202,
            'usuario' => 'otro',
            'encargado' => '202-1-COT26',
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => $ajena->nronota,
            'codigo_proceso' => '202-1-COT26',
            'estado_mp_codigo' => 'publicada',
            'estado_mp_glosa' => 'Publicada',
            'organismo' => 'Municipalidad Test',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'convocatoria_estado' => 2,
            'convocatoria_descripcion' => 'Segundo llamado',
            'fecha_cierre_segundo_llamado' => '2026-07-12 10:00:00',
            'ultimo_consultado_en' => now(),
        ]);

        $primerLlamado = $this->crearNota([
            'nronota' => 203,
            'usuario' => 'ejecutivo',
            'encargado' => '203-1-COT26',
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => $primerLlamado->nronota,
            'codigo_proceso' => '203-1-COT26',
            'estado_mp_codigo' => 'publicada',
            'estado_mp_glosa' => 'Publicada',
            'organismo' => 'Municipalidad Test',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'convocatoria_estado' => 1,
            'convocatoria_descripcion' => 'Primer llamado',
            'ultimo_consultado_en' => now(),
        ]);

        $response = $this->actingAs($this->ejecutivo)->get(route('admin.cotizaciones.index'));

        $response->assertOk();
        $response->assertSee('hay 1 cotización lista para postular a segundo llamado.', false);
        $response->assertSee('Atención:', false);
        $response->assertSee('#201', false);
        $response->assertSee('201-1-COT26', false);
        $response->assertSee('cierre 2° llamado: 11/07/2026 21:38', false);
        $response->assertSee('2° llamado', false);
        $response->assertDontSee('#202', false);
    }

    public function test_listado_no_muestra_alerta_segundo_llamado_sin_coincidencias(): void
    {
        $this->crearNota(['nronota' => 210, 'usuario' => 'ejecutivo']);

        $response = $this->actingAs($this->ejecutivo)->get(route('admin.cotizaciones.index'));

        $response->assertOk();
        $response->assertDontSee('postular a segundo llamado', false);
    }

    public function test_admin_ve_columna_y_filtro_estado_mp(): void
    {
        $nota = $this->crearNota([
            'nronota' => 301,
            'usuario' => 'ejecutivo',
            'fecha' => now()->toDateString(),
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => $nota->nronota,
            'codigo_proceso' => '301-1-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'estado_mp_glosa' => 'Proveedor seleccionado',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'ultimo_consultado_en' => now(),
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.cotizaciones.index', [
            'fechadesde' => now()->subDay()->toDateString(),
            'fechahasta' => now()->toDateString(),
        ]));

        $response->assertOk();
        $response->assertSee('Estado MP', false);
        $response->assertSee('name="estado_mp"', false);
        $response->assertSee('Cerrada', false);
    }

    public function test_cerrada_muestra_columna_ganador_propio_con_destello_sin_rut(): void
    {
        config(['cotiz.empresa_rut' => '76.356.855-5']);

        $nota = $this->crearNota([
            'nronota' => 305,
            'usuario' => 'ejecutivo',
            'fecha' => now()->toDateString(),
            'encargado' => '305-GANADA',
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => $nota->nronota,
            'codigo_proceso' => '305-GANADA',
            'resultado_propio' => 'cerrada',
            'rut_ganador' => '76356855-5',
            'razon_social_ganador' => 'Comercializadora Reicol SPA',
            'finalizado' => true,
            'ultimo_consultado_en' => now(),
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.cotizaciones.index', [
            'fechadesde' => now()->subDay()->toDateString(),
            'fechahasta' => now()->toDateString(),
        ]));

        $response->assertOk();
        $response->assertSee('>Ganador propio</th>', false);
        $response->assertSee('badge-ganador-propio-destello', false);
        $response->assertSee('value="ganada_propio"', false);
        $response->assertDontSee('76356855', false);
        $response->assertDontSee('76.356.855', false);
    }

    public function test_filtro_ganada_propio_solo_muestra_ganadoras(): void
    {
        config(['cotiz.empresa_rut' => '76.356.855-5']);

        $propia = $this->crearNota([
            'nronota' => 306,
            'usuario' => 'ejecutivo',
            'fecha' => now()->toDateString(),
            'encargado' => '306-PROPIA',
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => $propia->nronota,
            'codigo_proceso' => '306-PROPIA',
            'resultado_propio' => 'cerrada',
            'rut_ganador' => '76.356.855-5',
            'finalizado' => true,
            'ultimo_consultado_en' => now(),
        ]);

        $ajena = $this->crearNota([
            'nronota' => 307,
            'usuario' => 'ejecutivo',
            'fecha' => now()->toDateString(),
            'encargado' => '307-AJENA',
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => $ajena->nronota,
            'codigo_proceso' => '307-AJENA',
            'resultado_propio' => 'cerrada',
            'rut_ganador' => '11.111.111-1',
            'finalizado' => true,
            'ultimo_consultado_en' => now(),
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.cotizaciones.index', [
            'fechadesde' => now()->subDay()->toDateString(),
            'fechahasta' => now()->toDateString(),
            'estado_mp' => 'ganada_propio',
        ]));

        $response->assertOk();
        $response->assertSee('306-PROPIA', false);
        $response->assertDontSee('307-AJENA', false);
    }

    public function test_ejecutivo_ve_columna_y_filtro_estado_mp(): void
    {
        $cerrada = $this->crearNota([
            'nronota' => 303,
            'usuario' => 'ejecutivo',
            'fecha' => now()->toDateString(),
            'encargado' => '303-CERRADA',
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => $cerrada->nronota,
            'codigo_proceso' => '303-CERRADA',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'ultimo_consultado_en' => now(),
        ]);

        $pendiente = $this->crearNota([
            'nronota' => 304,
            'usuario' => 'ejecutivo',
            'fecha' => now()->toDateString(),
            'encargado' => '304-PEND',
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => $pendiente->nronota,
            'codigo_proceso' => '304-PEND',
            'resultado_propio' => 'pendiente',
            'finalizado' => false,
            'ultimo_consultado_en' => now(),
        ]);

        $response = $this->actingAs($this->ejecutivo)->get(route('admin.cotizaciones.index', [
            'fechadesde' => now()->subDay()->toDateString(),
            'fechahasta' => now()->toDateString(),
            'estado_mp' => 'cerrada',
        ]));

        $response->assertOk();
        $response->assertSee('Estado MP', false);
        $response->assertSee('filtro-estado-mp', false);
        $response->assertSee('303-CERRADA', false);
        $response->assertDontSee('304-PEND', false);
    }

    public function test_filtro_por_orden_compra_manual_y_mp(): void
    {
        $this->crearNota([
            'nronota' => 401,
            'usuario' => 'ejecutivo',
            'fecha' => now()->subYear()->toDateString(),
            'encargado' => '401-MANUAL',
            'ocompra' => '2440-2288-AG26',
            'empresa' => 'Empresa OC Manual',
        ]);

        $conOcMp = $this->crearNota([
            'nronota' => 402,
            'usuario' => 'ejecutivo',
            'fecha' => now()->subYear()->toDateString(),
            'encargado' => '402-MP',
            'ocompra' => '',
            'empresa' => 'Empresa OC MP',
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => $conOcMp->nronota,
            'codigo_proceso' => '402-MP',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'ocompra_mp' => '931-171-AG26',
            'ultimo_consultado_en' => now(),
        ]);

        $this->crearNota([
            'nronota' => 403,
            'usuario' => 'ejecutivo',
            'fecha' => now()->toDateString(),
            'encargado' => '403-SIN',
            'empresa' => 'Empresa Sin OC',
        ]);

        $listado = $this->app->make(\App\Services\NotaListadoService::class);

        $idsManual = $listado->listar($this->ejecutivo, [
            'ocompra' => '2440-2288',
            'orden_campo' => 'nronota',
            'orden_dir' => 'desc',
        ], 20)->getCollection()->pluck('nronota')->map(fn ($n) => (int) $n)->all();

        $this->assertSame([401], $idsManual);

        $idsMp = $listado->listar($this->ejecutivo, [
            'ocompra' => '931-171',
            'orden_campo' => 'nronota',
            'orden_dir' => 'desc',
        ], 20)->getCollection()->pluck('nronota')->map(fn ($n) => (int) $n)->all();

        $this->assertSame([402], $idsMp);
    }

    private function crearNota(array $attrs = []): Nota
    {
        return Nota::query()->create(array_merge([
            'nronota' => 100,
            'descripcion' => 'Test',
            'fecha' => now()->toDateString(),
            'usuario' => 'ejecutivo',
            'empresa' => 'Cliente Test',
            'encargado' => 'COT-TEST-001',
            'nota_softland' => 10000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ], $attrs));
    }
}
