<?php

namespace Tests\Feature;

use App\Enums\VinculoOrigen;
use App\Models\AgileMaeprod;
use App\Models\Maeprod;
use App\Models\Nota;
use App\Models\NotaDetalle;
use App\Models\User;
use App\Services\NotaDetalleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CompraAgilImportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $textoMp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        config([
            'app.url' => 'http://localhost',
            'cotiz.sistema' => 'Cotiz',
            'cotiz.api_nota.consulta_nro_cotizacion' => '',
            // Evitar llamadas reales a MP: el ticket de .env de Docker suele estar configurado.
            'cotiz.mercadopublico.ticket' => '',
        ]);

        $this->admin = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        Maeprod::query()->create([
            'prod_item' => 'ASEO001',
            'prod_nombre' => 'LIMPIADOR DE PISOS CON AROMAS 5 LTS',
            'prod_valor' => 4500,
            'prod_valor_costo' => 3200,
            'prod_familia' => 'ASEO',
        ]);

        Maeprod::query()->create([
            'prod_item' => 'ASEO002',
            'prod_nombre' => 'LIMPIADOR PISO FLOTANTE 1 LITRO',
            'prod_valor' => 2800,
            'prod_valor_costo' => 2100,
            'prod_familia' => 'ASEO',
        ]);

        $this->textoMp = <<<'TXT'
Detalle de la cotización 1161-172-COT26
Nombre
COMPRA DE MATERIALES DE ASEO
SERVICIO AGRICOLA Y GANADERO
RUT 61.303.000-7
Limpiadores de uso general ID: 31237835
LIMPIADOR DE PISOS CON AROMAS 5 LTS. CADA UNO
5 Litro
Limpiadores de uso general ID: 31237836
LIMPIADOR PISO FLOTANTE
24 Litro
TXT;
    }

    public function test_preview_detecta_cabecera_y_sugerencias(): void
    {
        $nota = $this->crearNota();

        $response = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil.preview', $nota->nronota),
            ['texto' => $this->textoMp],
        );

        $response->assertOk();
        $response->assertJsonPath('cabecera.codigo_cotizacion', '1161-172-COT26');
        $response->assertJsonPath('cabecera.empresa', 'SERVICIO AGRICOLA Y GANADERO');
        $response->assertJsonPath('cabecera.rutempresa', '61303000-7');
        $response->assertJsonPath('resumen.total', 2);
        $response->assertJsonPath('resumen.pendientes', 2);
        $this->assertGreaterThanOrEqual(1, $response->json('resumen.con_sugerencia'));
    }

    public function test_importar_actualiza_cabecera_y_agrega_lineas_pendientes(): void
    {
        $nota = $this->crearNota(['encargado' => '1161-172-COT26']);

        $response = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil', $nota->nronota),
            ['texto' => $this->textoMp],
        );

        $response->assertOk();
        $response->assertJsonPath('ok', true);
        $response->assertJsonPath('agregadas', 2);
        $response->assertJsonPath('vinculadas', 0);
        $response->assertJsonPath('pendientes', 2);

        $nota->refresh();
        $this->assertSame('1161-172-COT26', trim((string) $nota->encargado));
        $this->assertSame('SERVICIO AGRICOLA Y GANADERO', trim((string) $nota->empresa));
        $this->assertSame('61303000-7', trim((string) $nota->rutempresa));

        $lineas = NotaDetalle::query()->where('nronota', $nota->nronota)->orderBy('orden')->get();
        $this->assertCount(2, $lineas);
        $this->assertTrue(NotaDetalleService::lineaPendienteVinculo($lineas->first()));
        $this->assertSame(
            NotaDetalleService::codigoNokParaOrden(1, (int) $nota->nronota),
            $lineas->first()->prod_item,
        );
        $this->assertSame(
            NotaDetalleService::codigoNokParaOrden(2, (int) $nota->nronota),
            $lineas->get(1)->prod_item,
        );
        $this->assertStringContainsString('LIMPIADOR', (string) $lineas->first()->prod_descripcion_agile);
        $this->assertFalse(
            Maeprod::query()->where('prod_item', 'like', 'NOK-%')->exists(),
        );
        $this->assertFalse(
            AgileMaeprod::query()
                ->whereIn('prod_item', [
                    NotaDetalleService::codigoNokParaOrden(1, (int) $nota->nronota),
                    NotaDetalleService::codigoNokParaOrden(2, (int) $nota->nronota),
                ])
                ->exists(),
        );
    }

    public function test_preview_prioriza_vinculo_aprendido_por_descripcion(): void
    {
        app(\App\Services\AgileVinculoAprendizajeService::class)->guardarAprendizaje(
            'LIMPIADOR DE PISOS CON AROMAS 5 LTS. CADA UNO',
            'ASEO002',
            '31237835',
        );

        $nota = $this->crearNota();

        $response = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil.preview', $nota->nronota),
            ['texto' => $this->textoMp],
        );

        $response->assertOk();
        $lineaVinculada = collect($response->json('lineas'))
            ->firstWhere('id_agile', '31237835');

        $this->assertNotNull($lineaVinculada);
        $this->assertSame('vinculado', $lineaVinculada['estado']);
        $this->assertFalse($lineaVinculada['es_sugerencia']);
        $this->assertSame('ASEO002', $lineaVinculada['producto']['prod_item']);
    }

    public function test_preview_propone_similitud_si_no_hay_vinculo_agilemaeprod(): void
    {
        $nota = $this->crearNota();

        $response = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil.preview', $nota->nronota),
            ['texto' => $this->textoMp],
        );

        $response->assertOk();
        $linea = collect($response->json('lineas'))->firstWhere('id_agile', '31237835');

        $this->assertNotNull($linea);
        $this->assertSame('pendiente', $linea['estado']);
        $this->assertTrue($linea['es_sugerencia']);
        $this->assertSame('ASEO001', $linea['producto']['prod_item']);
    }

    public function test_importar_vincula_lineas_con_maestro_previo(): void
    {
        app(\App\Services\AgileVinculoAprendizajeService::class)->guardarAprendizaje(
            'LIMPIADOR DE PISOS CON AROMAS 5 LTS. CADA UNO',
            'ASEO001',
            '31237835',
        );

        $nota = $this->crearNota(['encargado' => '1161-172-COT26']);

        $response = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil', $nota->nronota),
            ['texto' => $this->textoMp],
        );

        $response->assertOk();
        $this->assertGreaterThanOrEqual(1, (int) $response->json('vinculadas'));

        $vinculada = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->where('prod_item_agile', '31237835')
            ->first();

        $this->assertNotNull($vinculada);
        $this->assertSame('ASEO001', $vinculada->prod_item);
        $this->assertFalse(NotaDetalleService::lineaPendienteVinculo($vinculada));
        $this->assertSame(
            'LIMPIADOR DE PISOS CON AROMAS 5 LTS',
            $vinculada->prod_descripcion_maestro,
            'Al vincular, descripción maestro debe ser prod_nombre (no copiar Agile)',
        );
        $this->assertNotSame(
            $vinculada->prod_descripcion_agile,
            $vinculada->prod_descripcion_maestro,
            'Descripción Agile (MP) y maestro deben diferir cuando hay vínculo',
        );

        $segunda = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->where('prod_item_agile', '31237836')
            ->first();

        $this->assertNotNull($segunda);
        if (NotaDetalleService::lineaPendienteVinculo($segunda)) {
            $this->assertTrue(str_starts_with((string) $segunda->prod_item, 'NOK-'));
            $this->assertSame(
                $segunda->prod_descripcion_agile,
                $segunda->prod_descripcion_maestro,
                'Sin vínculo: maestro debe copiar Agile',
            );
        } else {
            $nombreMaestro = (string) Maeprod::query()
                ->where('prod_item', $segunda->prod_item)
                ->value('prod_nombre');
            $this->assertSame(
                $nombreMaestro,
                $segunda->prod_descripcion_maestro,
                'Con vínculo: maestro debe ser prod_nombre',
            );
        }
    }

    public function test_vincular_linea_agile_asigna_producto_maestro(): void
    {
        $nota = $this->crearNota();

        NotaDetalle::query()->create([
            'nronota' => $nota->nronota,
            'prod_item' => 'NOK-1',
            'prod_valor' => 0,
            'cantidad' => 5,
            'fechahora' => now(),
            'orden' => 1,
            'prod_valor_costo' => 0,
            'prod_item_agile' => '31237835',
            'prod_descripcion_agile' => 'BOTELLA TINTA NEGRA CANON Gi-16 136 ML',
            'prod_descripcion_maestro' => 'BOTELLA TINTA NEGRA CANON Gi-16 136 ML',
        ]);

        $response = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.lineas.vincular-agile', $nota->nronota),
            [
                'orden' => 1,
                'prod_item_agile' => '31237835',
                'prod_item' => 'ASEO002',
            ],
        );

        $response->assertOk();
        $response->assertJsonPath('linea.prod_item', 'ASEO002');
        $response->assertJsonPath('linea.prod_nombre', 'LIMPIADOR PISO FLOTANTE 1 LITRO');
        $response->assertJsonPath('linea.prod_descripcion_maestro', 'LIMPIADOR PISO FLOTANTE 1 LITRO');
        $response->assertJsonPath(
            'linea.prod_descripcion_agile',
            'BOTELLA TINTA NEGRA CANON Gi-16 136 ML',
        );

        $linea = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->where('orden', 1)
            ->where('prod_item', 'ASEO002')
            ->first();

        $this->assertNotNull($linea);
        $this->assertFalse(NotaDetalleService::lineaPendienteVinculo($linea));
        $this->assertSame('LIMPIADOR PISO FLOTANTE 1 LITRO', $linea->prod_descripcion_maestro);
        $this->assertSame(
            'BOTELLA TINTA NEGRA CANON Gi-16 136 ML',
            $linea->prod_descripcion_agile,
        );

        $hash = app(\App\Services\AgileVinculoAprendizajeService::class)
            ->hashDescripcion('BOTELLA TINTA NEGRA CANON Gi-16 136 ML');
        $this->assertNull(
            AgileMaeprod::query()->where('descripcion_norm_hash', $hash)->value('prod_item'),
            'Seleccionar no debe confirmar aprendizaje; solo al grabar o PDF',
        );
    }

    public function test_grabar_confirma_aprendizaje_del_producto_vinculado(): void
    {
        $nota = $this->crearNota();

        NotaDetalle::query()->create([
            'nronota' => $nota->nronota,
            'prod_item' => 'ASEO001',
            'prod_valor' => 4500,
            'cantidad' => 5,
            'fechahora' => now(),
            'orden' => 1,
            'prod_valor_costo' => 3200,
            'prod_item_agile' => '31237835',
            'prod_descripcion_agile' => 'LIMPIADOR DE PISOS CON AROMAS 5 LTS',
        ]);

        $hash = app(\App\Services\AgileVinculoAprendizajeService::class)
            ->hashDescripcion('LIMPIADOR DE PISOS CON AROMAS 5 LTS');
        $this->assertNull(
            AgileMaeprod::query()->where('descripcion_norm_hash', $hash)->value('prod_item'),
        );

        $this->actingAs($this->admin)->post(
            route('admin.cotizaciones.update', $nota->nronota),
            [
                'accion' => 'grabar',
                'descripcion' => $nota->descripcion,
                'encargado' => $nota->encargado,
                'empresa' => $nota->empresa,
                'celular' => '',
                'contacto' => '',
                'contactocorreo' => '',
                'rutempresa' => '',
                'diashabiles' => 2,
                'ocompra' => '',
                'lineas' => [
                    [
                        'prod_item' => 'ASEO001',
                        'orden' => 1,
                        'cantidad' => 5,
                        'prod_valor' => 4500,
                        'prod_valor_costo' => 3200,
                    ],
                ],
            ],
        )->assertRedirect();

        $this->assertSame(
            'ASEO001',
            AgileMaeprod::query()->where('descripcion_norm_hash', $hash)->value('prod_item'),
        );
    }

    public function test_confirmar_aprendizaje_de_nota_origen_pdf(): void
    {
        $nota = $this->crearNota();

        NotaDetalle::query()->create([
            'nronota' => $nota->nronota,
            'prod_item' => 'ASEO002',
            'prod_valor' => 2800,
            'cantidad' => 3,
            'fechahora' => now(),
            'orden' => 1,
            'prod_valor_costo' => 2100,
            'prod_item_agile' => '31237836',
            'prod_descripcion_agile' => 'LIMPIADOR PISO FLOTANTE 1 LITRO ESPECIAL',
        ]);

        NotaDetalle::query()->create([
            'nronota' => $nota->nronota,
            'prod_item' => 'NOK-2',
            'prod_valor' => 0,
            'cantidad' => 1,
            'fechahora' => now(),
            'orden' => 2,
            'prod_valor_costo' => 0,
            'prod_item_agile' => '99990099',
            'prod_descripcion_agile' => 'PRODUCTO SIN VINCULAR NOK',
        ]);

        $hash = app(\App\Services\AgileVinculoAprendizajeService::class)
            ->hashDescripcion('LIMPIADOR PISO FLOTANTE 1 LITRO ESPECIAL');
        $hashNok = app(\App\Services\AgileVinculoAprendizajeService::class)
            ->hashDescripcion('PRODUCTO SIN VINCULAR NOK');

        $confirmadas = app(NotaDetalleService::class)->confirmarAprendizajeDeNota(
            $nota,
            'admin',
            VinculoOrigen::PDF,
        );

        $this->assertSame(1, $confirmadas);
        $this->assertSame(
            'ASEO002',
            AgileMaeprod::query()->where('descripcion_norm_hash', $hash)->value('prod_item'),
        );
        $this->assertSame(
            'pdf',
            AgileMaeprod::query()->where('descripcion_norm_hash', $hash)->value('vinculado_origen'),
        );
        $this->assertNull(
            AgileMaeprod::query()->where('descripcion_norm_hash', $hashNok)->value('prod_item'),
        );
    }

    public function test_importar_permite_sin_numero_cotizacion_si_texto_no_lo_trae(): void
    {
        $nota = $this->crearNota(['encargado' => '']);

        $texto = <<<'TXT'
SERVICIO AGRICOLA Y GANADERO
RUT 61.303.000-7
Limpiadores ID: 31237835
LIMPIADOR DE PISOS CON AROMAS 5 LTS
5 Litro
TXT;

        $response = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil', $nota->nronota),
            ['texto' => $texto],
        );

        $response->assertOk();
        $this->assertSame(1, NotaDetalle::query()->where('nronota', $nota->nronota)->count());
    }

    public function test_importar_sin_numero_guardado_usa_codigo_del_texto(): void
    {
        $nota = $this->crearNota(['encargado' => '']);

        $response = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil', $nota->nronota),
            ['texto' => $this->textoMp],
        );

        $response->assertOk();
        $nota->refresh();
        $this->assertSame('1161-172-COT26', trim((string) $nota->encargado));
        $this->assertSame(2, NotaDetalle::query()->where('nronota', $nota->nronota)->count());
    }

    public function test_preview_permite_sin_numero_cotizacion_guardado(): void
    {
        $nota = $this->crearNota(['encargado' => '']);

        $response = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil.preview', $nota->nronota),
            ['texto' => $this->textoMp],
        );

        $response->assertOk();
        $response->assertJsonPath('cabecera.codigo_cotizacion', '1161-172-COT26');
        $response->assertJsonPath('resumen.total', 2);
    }

    public function test_preview_advierte_cotizacion_duplicada(): void
    {
        $this->crearNota([
            'nronota' => 2,
            'encargado' => '1161-172-COT26',
        ]);

        $nota = $this->crearNota(['encargado' => 'COT-NUEVA-001']);

        $response = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil.preview', $nota->nronota),
            ['texto' => $this->textoMp],
        );

        $response->assertOk();
        $response->assertJsonPath('puede_importar', false);
        $response->assertJsonPath('error_cabecera', 'La cotización «1161-172-COT26» ya existe (nota #2). No se puede duplicar.');
        $response->assertJsonPath('resumen.total', 2);
    }

    public function test_importar_por_lotes_agrega_todas_las_lineas(): void
    {
        $nota = $this->crearNota(['encargado' => '1161-172-COT26']);

        $response1 = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil', $nota->nronota),
            ['texto' => $this->textoMp, 'desde' => 0, 'hasta' => 1],
        );
        $response1->assertOk();
        $response1->assertJsonPath('procesadas', 1);
        $response1->assertJsonPath('completado', false);

        $response2 = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil', $nota->nronota),
            ['texto' => $this->textoMp, 'desde' => 1, 'hasta' => 2],
        );
        $response2->assertOk();
        $response2->assertJsonPath('completado', true);

        $this->assertSame(2, NotaDetalle::query()->where('nronota', $nota->nronota)->count());
    }

    public function test_preview_por_lotes_analiza_todas_las_lineas(): void
    {
        $nota = $this->crearNota();

        $response1 = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil.preview', $nota->nronota),
            ['texto' => $this->textoMp, 'desde' => 0, 'hasta' => 1],
        );

        $response1->assertOk();
        $response1->assertJsonPath('total', 2);
        $response1->assertJsonPath('completado', false);
        $response1->assertJsonCount(1, 'lineas');

        $response2 = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil.preview', $nota->nronota),
            ['texto' => $this->textoMp, 'desde' => 1, 'hasta' => 2],
        );

        $response2->assertOk();
        $response2->assertJsonPath('completado', true);
        $response2->assertJsonCount(1, 'lineas');
    }

    public function test_preview_texto_rechaza_duplicado_local(): void
    {
        Nota::query()->create([
            'nronota' => 300,
            'descripcion' => 'Cotización existente',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => '',
            'encargado' => '1161-172-COT26',
            'nota_softland' => 30000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        $nota = $this->crearNota(['encargado' => 'COT-NUEVA-002']);

        $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil.preview', $nota->nronota),
            ['texto' => $this->textoMp],
        )
            ->assertOk()
            ->assertJsonPath('puede_importar', false)
            ->assertJsonPath('error_cabecera', fn ($msg) => str_contains($msg, '1161-172-COT26'));
    }

    public function test_preview_texto_no_consulta_par_si_duplicado_alli(): void
    {
        config([
            'app.url' => 'https://cotiza.romulo.cl',
            'cotiz.sistema' => 'Romulo',
            'cotiz.api_nota.consulta_nro_cotizacion' => 'https://cotiza.reicol.cl/api/v1/nota-consulta',
            'cotiz.api_nota.user' => 'api_user',
            'cotiz.api_nota.password' => 'api_pass',
        ]);

        Http::fake([
            'cotiza.reicol.cl/*' => Http::response([
                'resultado' => 'OK',
                'nronota' => 99,
            ], 200),
        ]);

        $nota = $this->crearNota(['encargado' => 'COT-NUEVA-003']);

        $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil.preview', $nota->nronota),
            ['texto' => $this->textoMp],
        )
            ->assertOk()
            ->assertJsonPath('puede_importar', true);

        Http::assertNothingSent();
    }

    public function test_importar_texto_no_consulta_par_si_duplicado_alli(): void
    {
        config([
            'app.url' => 'https://cotiza.romulo.cl',
            'cotiz.sistema' => 'Romulo',
            'cotiz.api_nota.consulta_nro_cotizacion' => 'https://cotiza.reicol.cl/api/v1/nota-consulta',
            'cotiz.api_nota.user' => 'api_user',
            'cotiz.api_nota.password' => 'api_pass',
        ]);

        Http::fake([
            'cotiza.reicol.cl/*' => Http::response([
                'resultado' => 'OK',
                'nronota' => 99,
            ], 200),
        ]);

        $nota = $this->crearNota(['encargado' => '1161-172-COT26']);

        $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil', $nota->nronota),
            ['texto' => $this->textoMp],
        )
            ->assertOk();

        Http::assertNothingSent();
    }

    public function test_preview_texto_rechaza_si_no_existe_en_mp(): void
    {
        config(['cotiz.mercadopublico.ticket' => 'ticket-test']);

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/1161-172-COT26' => Http::response([], 404),
        ]);

        $nota = $this->crearNota(['encargado' => 'COT-NUEVA-MP']);

        $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil.preview', $nota->nronota),
            ['texto' => $this->textoMp],
        )
            ->assertOk()
            ->assertJsonPath('puede_importar', false)
            ->assertJsonPath('error_cabecera', fn ($msg) => str_contains((string) $msg, 'no existe en Mercado Público'));
    }

    public function test_importar_texto_rechaza_si_no_existe_en_mp(): void
    {
        config(['cotiz.mercadopublico.ticket' => 'ticket-test']);

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/1161-172-COT26' => Http::response([], 404),
        ]);

        $nota = $this->crearNota(['encargado' => 'COT-NUEVA-MP2']);

        $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil', $nota->nronota),
            ['texto' => $this->textoMp],
        )
            ->assertStatus(422)
            ->assertJsonPath('error', fn ($msg) => str_contains((string) $msg, 'no existe en Mercado Público'));
    }

    public function test_limpiar_elimina_todas_las_lineas_agile_al_reanalizar(): void
    {
        $nota = $this->crearNota();

        NotaDetalle::query()->create([
            'nronota' => $nota->nronota,
            'prod_item' => '31237835',
            'prod_valor' => 0,
            'cantidad' => 5,
            'fechahora' => now(),
            'orden' => 1,
            'prod_valor_costo' => 0,
            'prod_item_agile' => '31237835',
            'prod_descripcion_agile' => 'LIMPIADOR DE PISOS',
        ]);

        NotaDetalle::query()->create([
            'nronota' => $nota->nronota,
            'prod_item' => 'DEMO001',
            'prod_valor' => 1000,
            'cantidad' => 2,
            'fechahora' => now(),
            'orden' => 2,
            'prod_valor_costo' => 800,
            'prod_item_agile' => null,
        ]);

        $coincidencias = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil.coincidencias', $nota->nronota),
            ['texto' => $this->textoMp],
        );
        $coincidencias->assertOk();
        $coincidencias->assertJsonPath('con_agile', 1);
        $coincidencias->assertJsonPath('detalle.total', 2);
        $coincidencias->assertJsonPath('detalle.sin_agile', 1);

        $limpiar = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil.limpiar-agile', $nota->nronota),
        );
        $limpiar->assertOk();
        $limpiar->assertJsonPath('eliminadas', 1);
        $limpiar->assertJsonPath('detalle.total', 1);
        $limpiar->assertJsonPath('detalle.sin_agile', 1);
        $limpiar->assertJsonPath('detalle.con_agile', 0);

        $this->assertSame(1, NotaDetalle::query()->where('nronota', $nota->nronota)->count());
        $this->assertDatabaseHas('notasdetalle', [
            'nronota' => $nota->nronota,
            'prod_item' => 'DEMO001',
            'orden' => 1,
        ]);
    }

    public function test_importar_guarda_descripcion_agile_en_linea(): void
    {
        $nota = $this->crearNota(['encargado' => '1161-172-COT26']);

        $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil', $nota->nronota),
            ['texto' => $this->textoMp],
        )->assertOk();

        $linea = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->where('prod_item_agile', '31237835')
            ->first();

        $this->assertNotNull($linea);
        $this->assertNotSame('', trim((string) $linea->prod_descripcion_agile));
        $this->assertStringContainsString('LIMPIADOR', (string) $linea->prod_descripcion_agile);
    }

    public function test_importar_sin_match_usa_codigo_nok_por_orden(): void
    {
        $nota = $this->crearNota(['encargado' => '9999-001-COT26']);

        $texto = <<<'TXT'
Detalle de la cotización 9999-001-COT26
Nombre
COMPRA DE MATERIALES VARIOS
EMPRESA DEMO SPA
RUT 76.123.456-0
Productos varios ID: 99990001
TORNILLO HEXAGONAL M8X20 GALVANIZADO CAJA 100 UNIDADES
10 Unidad
Productos varios ID: 99990002
CINTA AISLADORA NEGRA 18MM X 20M ROLLO INDUSTRIAL
3 Unidad
TXT;

        $response = $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.importar-compra-agil', $nota->nronota),
            ['texto' => $texto],
        );

        $response->assertOk();
        $response->assertJsonPath('agregadas', 2);
        $response->assertJsonPath('pendientes', 2);
        $response->assertJsonPath('vinculadas', 0);

        $lineas = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->orderBy('orden')
            ->get();

        $this->assertCount(2, $lineas);
        $this->assertSame(
            NotaDetalleService::codigoNokParaOrden(1, (int) $nota->nronota),
            $lineas[0]->prod_item,
        );
        $this->assertSame(1, (int) $lineas[0]->orden);
        $this->assertSame('99990001', $lineas[0]->prod_item_agile);
        $this->assertStringContainsString('TORNILLO', (string) $lineas[0]->prod_descripcion_agile);
        $this->assertStringContainsString('TORNILLO', (string) $lineas[0]->prod_descripcion_maestro);
        $this->assertTrue(NotaDetalleService::lineaPendienteVinculo($lineas[0]));

        $this->assertSame(
            NotaDetalleService::codigoNokParaOrden(2, (int) $nota->nronota),
            $lineas[1]->prod_item,
        );
        $this->assertSame(2, (int) $lineas[1]->orden);
        $this->assertTrue(NotaDetalleService::lineaPendienteVinculo($lineas[1]));

        $this->assertFalse(
            Maeprod::query()->where('prod_item', 'like', 'NOK-%')->exists(),
            'No debe crear productos NOK en el maestro',
        );
        $this->assertFalse(
            AgileMaeprod::query()
                ->whereIn('prod_item', [
                    NotaDetalleService::codigoNokParaOrden(1, (int) $nota->nronota),
                    NotaDetalleService::codigoNokParaOrden(2, (int) $nota->nronota),
                ])
                ->exists(),
            'No debe guardar aprendizaje con códigos NOK',
        );
    }

    public function test_guardar_permite_editar_descripcion_maestro_en_linea_nok(): void
    {
        $nota = $this->crearNota();

        NotaDetalle::query()->create([
            'nronota' => $nota->nronota,
            'prod_item' => 'NOK-1',
            'prod_valor' => 0,
            'cantidad' => 2,
            'fechahora' => now(),
            'orden' => 1,
            'prod_valor_costo' => 0,
            'prod_item_agile' => '99990001',
            'prod_descripcion_agile' => 'DESCRIPCION ORIGINAL AGILE',
            'prod_descripcion_maestro' => 'DESCRIPCION ORIGINAL AGILE',
        ]);

        $this->actingAs($this->admin)->post(
            route('admin.cotizaciones.update', $nota->nronota),
            [
                'accion' => 'grabar',
                'descripcion' => $nota->descripcion,
                'encargado' => $nota->encargado,
                'empresa' => $nota->empresa,
                'celular' => '',
                'contacto' => '',
                'contactocorreo' => '',
                'rutempresa' => '',
                'diashabiles' => 2,
                'ocompra' => '',
                'lineas' => [
                    [
                        'prod_item' => 'NOK-1',
                        'orden' => 1,
                        'cantidad' => 2,
                        'prod_valor' => 100,
                        'prod_valor_costo' => 0,
                        'prod_descripcion_maestro' => 'DESCRIPCION MAESTRO EDITADA',
                    ],
                ],
            ],
        )->assertRedirect();

        $linea = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->where('orden', 1)
            ->first();

        $this->assertSame('NOK-1', $linea->prod_item);
        $this->assertSame('DESCRIPCION ORIGINAL AGILE', $linea->prod_descripcion_agile);
        $this->assertSame('DESCRIPCION MAESTRO EDITADA', $linea->prod_descripcion_maestro);
        $this->assertSame(100, (int) $linea->prod_valor);
        $this->assertFalse(
            AgileMaeprod::query()->where('prod_item', 'NOK-1')->exists(),
        );
    }

    public function test_guardar_permite_editar_descripcion_maestro_en_linea_vinculada(): void
    {
        $nota = $this->crearNota();

        NotaDetalle::query()->create([
            'nronota' => $nota->nronota,
            'prod_item' => 'ASEO001',
            'prod_valor' => 4500,
            'cantidad' => 1,
            'fechahora' => now(),
            'orden' => 1,
            'prod_valor_costo' => 3200,
            'prod_item_agile' => '31237835',
            'prod_descripcion_agile' => 'LIMPIADOR DE PISOS CON AROMAS 5 LTS. CADA UNO',
            'prod_descripcion_maestro' => 'LIMPIADOR DE PISOS CON AROMAS 5 LTS',
        ]);

        $this->actingAs($this->admin)->post(
            route('admin.cotizaciones.update', $nota->nronota),
            [
                'accion' => 'grabar',
                'descripcion' => $nota->descripcion,
                'encargado' => $nota->encargado,
                'empresa' => $nota->empresa,
                'celular' => '',
                'contacto' => '',
                'contactocorreo' => '',
                'rutempresa' => '',
                'diashabiles' => 2,
                'ocompra' => '',
                'lineas' => [
                    [
                        'prod_item' => 'ASEO001',
                        'orden' => 1,
                        'cantidad' => 1,
                        'prod_valor' => 4500,
                        'prod_valor_costo' => 3200,
                        'prod_descripcion_maestro' => 'DESCRIPCION MAESTRO EDITADA VINCULADA',
                    ],
                ],
            ],
        )->assertRedirect();

        $linea = NotaDetalle::query()
            ->where('nronota', $nota->nronota)
            ->where('orden', 1)
            ->first();

        $this->assertSame('ASEO001', $linea->prod_item);
        $this->assertSame(
            'LIMPIADOR DE PISOS CON AROMAS 5 LTS. CADA UNO',
            $linea->prod_descripcion_agile,
        );
        $this->assertSame(
            'DESCRIPCION MAESTRO EDITADA VINCULADA',
            $linea->prod_descripcion_maestro,
        );
        $this->assertSame(
            'LIMPIADOR DE PISOS CON AROMAS 5 LTS',
            Maeprod::query()->where('prod_item', 'ASEO001')->value('prod_nombre'),
        );
    }

    public function test_grabar_lineas_sincroniza_vinculo_agilemaeprod(): void
    {
        $nota = $this->crearNota();

        NotaDetalle::query()->create([
            'nronota' => $nota->nronota,
            'prod_item' => 'ASEO001',
            'prod_valor' => 4500,
            'cantidad' => 5,
            'fechahora' => now(),
            'orden' => 1,
            'prod_valor_costo' => 3200,
            'prod_item_agile' => '31237835',
            'prod_descripcion_agile' => 'LIMPIADOR DE PISOS CON AROMAS 5 LTS',
        ]);

        $this->assertFalse(
            AgileMaeprod::query()
                ->where('prod_item_agile', '31237835')
                ->where('prod_item', 'ASEO001')
                ->exists()
        );

        $response = $this->actingAs($this->admin)->post(
            route('admin.cotizaciones.update', $nota->nronota),
            [
                'accion' => 'grabar',
                'descripcion' => $nota->descripcion,
                'encargado' => $nota->encargado,
                'empresa' => $nota->empresa,
                'celular' => '',
                'contacto' => '',
                'contactocorreo' => '',
                'rutempresa' => '',
                'diashabiles' => 2,
                'ocompra' => '',
                'lineas' => [
                    [
                        'prod_item' => 'ASEO001',
                        'orden' => 1,
                        'cantidad' => 5,
                        'prod_valor' => 4600,
                        'prod_valor_costo' => 3200,
                    ],
                ],
            ],
        );

        $response->assertRedirect();
        $hash = app(\App\Services\AgileVinculoAprendizajeService::class)
            ->hashDescripcion('LIMPIADOR DE PISOS CON AROMAS 5 LTS');
        $this->assertSame(
            'ASEO001',
            AgileMaeprod::query()->where('descripcion_norm_hash', $hash)->value('prod_item'),
        );
    }

    private function crearNota(array $attrs = []): Nota
    {
        return Nota::query()->create(array_merge([
            'nronota' => 200,
            'descripcion' => 'Test import MP',
            'fecha' => now()->toDateString(),
            'usuario' => 'admin',
            'empresa' => '',
            'encargado' => 'COT-IMPORT-001',
            'nota_softland' => 20000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ], $attrs));
    }
}
