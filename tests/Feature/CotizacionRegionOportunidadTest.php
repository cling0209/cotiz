<?php

namespace Tests\Feature;

use App\Models\Nota;
use App\Models\NotaDetalle;
use App\Models\OportunidadEncontrada;
use App\Models\User;
use App\Services\CompraAgilImportService;
use App\Services\CompraAgilRegionScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CotizacionRegionOportunidadTest extends TestCase
{
    use RefreshDatabase;

    private const CODIGO = 'COT-REGION-001';

    private const CODIGO_MP = '2400-77-COT26';

    private User $ejecutivo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        $this->ejecutivo = User::factory()->create([
            'username' => 'ejeregion',
            'perfil' => User::PERFIL_EJECUTIVO,
        ]);
    }

    public function test_codigo_region_desde_nombre(): void
    {
        $this->assertSame(13, CompraAgilRegionScope::codigoDesdeNombre('Región Metropolitana de Santiago'));
        $this->assertSame(5, CompraAgilRegionScope::codigoDesdeNombre('Valparaíso'));
        $this->assertSame(6, CompraAgilRegionScope::codigoDesdeNombre("Región del Libertador General Bernardo O'Higgins"));
        $this->assertSame(8, CompraAgilRegionScope::codigoDesdeNombre('Biobío'));
        $this->assertSame(14, CompraAgilRegionScope::codigoDesdeNombre('Los Ríos'));
        $this->assertSame(10, CompraAgilRegionScope::codigoDesdeNombre('Los Lagos'));
        $this->assertNull(CompraAgilRegionScope::codigoDesdeNombre(''));
        $this->assertNull(CompraAgilRegionScope::codigoDesdeNombre('Sin región'));
    }

    public function test_datos_nota_desde_oportunidad_deduce_region_y_factor(): void
    {
        $this->crearOportunidad(['region' => null, 'nombre_region' => 'Región de Valparaíso']);

        $datos = app(CompraAgilImportService::class)->datosNotaDesdeOportunidad(strtolower(self::CODIGO));

        $this->assertSame(5, $datos['region']);
        $this->assertSame('Región de Valparaíso', $datos['nombre_region']);
        $this->assertEquals(1.30, $datos['factor_precio_venta']);
        $this->assertSame(10, $datos['diashabiles']);
        $this->assertSame('Municipalidad de Viña', $datos['empresa']);
        $this->assertSame('69010100-0', $datos['rutempresa']);
        $this->assertSame('Viña del Mar', $datos['comuna']);
        $this->assertSame('Av. Libertad 1', $datos['direccion_entrega']);
    }

    public function test_ir_a_cotizar_precarga_region_y_factor_en_pantalla(): void
    {
        $this->withMiddleware();
        $this->crearOportunidad();
        $nota = $this->crearNota();

        $this->actingAs($this->ejecutivo)
            ->get(route('admin.cotizaciones.edit', [
                'nronota' => $nota->nronota,
                'codigo' => self::CODIGO,
                'from' => 'oportunidades',
            ]))
            ->assertOk()
            ->assertSee('id="region" value="5"', false)
            ->assertSee('Viña del Mar', false)
            ->assertSee('Av. Libertad 1', false);

        $this->assertNull($nota->fresh()->region);
    }

    public function test_grabar_nota_sin_region_completa_desde_oportunidad_y_recalcula_precios(): void
    {
        $this->crearOportunidad();
        $nota = $this->crearNota();
        NotaDetalle::query()->create([
            'nronota' => $nota->nronota,
            'prod_item' => 'P001',
            'prod_valor' => 1220,
            'prod_valor_costo' => 1000,
            'cantidad' => 2,
            'fechahora' => now(),
            'orden' => 1,
        ]);

        $this->actingAs($this->ejecutivo)->postJson(
            route('admin.cotizaciones.cabecera.store', $nota->nronota),
            [
                'descripcion' => 'Cabecera ejecutivo',
                'encargado' => self::CODIGO,
                'empresa' => '',
                'region' => '',
                'factor_precio_venta' => '1,22',
            ],
        )->assertOk();

        $fresh = $nota->fresh();
        $this->assertSame(5, (int) $fresh->region);
        $this->assertEquals(1.30, (float) $fresh->factor_precio_venta);
        $this->assertSame(10, (int) $fresh->diashabiles);
        $this->assertSame('Municipalidad de Viña', $fresh->empresa);
        $this->assertSame('Cabecera ejecutivo', $fresh->descripcion);
        $this->assertSame(1300, (int) NotaDetalle::query()->where('nronota', $nota->nronota)->value('prod_valor'));
        $this->assertFalse($this->ejecutivo->puedeCambiarFactorNota($fresh));
    }

    public function test_region_vacia_en_formulario_no_borra_region_existente(): void
    {
        $admin = User::factory()->create([
            'username' => 'adminregion',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);
        $this->crearOportunidad();
        $nota = $this->crearNota(['region' => 13, 'nombre_region' => 'Metropolitana']);

        $this->actingAs($admin)->postJson(
            route('admin.cotizaciones.cabecera.store', $nota->nronota),
            [
                'descripcion' => 'Otra',
                'encargado' => self::CODIGO,
                'region' => '',
            ],
        )->assertOk();

        $this->assertSame(13, (int) $nota->fresh()->region);
    }

    public function test_nueva_manual_sin_oportunidad_toma_region_y_factor_desde_mp(): void
    {
        $this->configurarMp();
        $this->fakeDetalleMp();

        $response = $this->actingAs($this->ejecutivo)->postJson(
            route('admin.cotizaciones.cabecera.store', 0),
            [
                'descripcion' => 'Nueva cotización',
                'encargado' => self::CODIGO_MP,
                'empresa' => '',
                'factor_precio_venta' => '1,22',
            ],
        )->assertOk()->assertJsonPath('recien_creada', true);

        $fresh = Nota::query()->findOrFail((int) $response->json('nronota'));
        $this->assertSame(5, (int) $fresh->region);
        $this->assertSame('Valparaíso', $fresh->nombre_region);
        $this->assertEquals(1.30, (float) $fresh->factor_precio_venta);
        $this->assertSame(10, (int) $fresh->diashabiles);
        $this->assertSame('Hospital Quilpué', $fresh->empresa);
        $this->assertSame('Compra insumos', $fresh->descripcion);
        $this->assertFalse($this->ejecutivo->puedeCambiarFactorNota($fresh));
    }

    public function test_grabar_nota_sin_region_completa_desde_mp_y_recalcula_precios(): void
    {
        $this->configurarMp();
        $this->fakeDetalleMp();
        $nota = $this->crearNota(['encargado' => self::CODIGO_MP]);
        NotaDetalle::query()->create([
            'nronota' => $nota->nronota,
            'prod_item' => 'P001',
            'prod_valor' => 1220,
            'prod_valor_costo' => 1000,
            'cantidad' => 2,
            'fechahora' => now(),
            'orden' => 1,
        ]);

        $this->actingAs($this->ejecutivo)->postJson(
            route('admin.cotizaciones.cabecera.store', $nota->nronota),
            [
                'descripcion' => 'Cabecera ejecutivo',
                'encargado' => self::CODIGO_MP,
                'region' => 13,
                'factor_precio_venta' => '1,22',
            ],
        )->assertOk();

        $fresh = $nota->fresh();
        $this->assertSame(5, (int) $fresh->region);
        $this->assertEquals(1.30, (float) $fresh->factor_precio_venta);
        $this->assertSame('Cabecera ejecutivo', $fresh->descripcion);
        $this->assertSame(1300, (int) NotaDetalle::query()->where('nronota', $nota->nronota)->value('prod_valor'));
    }

    public function test_si_mp_no_responde_graba_sin_region(): void
    {
        $this->configurarMp();
        Http::fake([
            'api2.mercadopublico.cl/*' => Http::response([], 500),
            'api.buscador.mercadopublico.cl/*' => Http::response([], 500),
        ]);
        $nota = $this->crearNota(['encargado' => self::CODIGO_MP]);

        $this->actingAs($this->ejecutivo)->postJson(
            route('admin.cotizaciones.cabecera.store', $nota->nronota),
            [
                'descripcion' => 'Sin MP',
                'encargado' => self::CODIGO_MP,
            ],
        )->assertOk();

        $fresh = $nota->fresh();
        $this->assertNull($fresh->region);
        $this->assertEquals(1.22, (float) $fresh->factor_precio_venta);
    }

    public function test_ejecutivo_no_cambia_nombre_region_de_nota_con_region(): void
    {
        $nota = $this->crearNota(['region' => 5, 'nombre_region' => 'Valparaíso', 'factor_precio_venta' => 1.30]);

        $this->actingAs($this->ejecutivo)->postJson(
            route('admin.cotizaciones.cabecera.store', $nota->nronota),
            [
                'descripcion' => 'Otra',
                'encargado' => self::CODIGO,
                'nombre_region' => 'Metropolitana',
                'factor_precio_venta' => '1,50',
            ],
        )->assertOk();

        $fresh = $nota->fresh();
        $this->assertSame(5, (int) $fresh->region);
        $this->assertSame('Valparaíso', $fresh->nombre_region);
        $this->assertEquals(1.30, (float) $fresh->factor_precio_venta);
    }

    public function test_ejecutivo_ve_region_solo_lectura_si_la_nota_ya_tiene_region(): void
    {
        $this->withMiddleware();
        $nota = $this->crearNota(['region' => 5, 'nombre_region' => 'Valparaíso', 'factor_precio_venta' => 1.30]);

        $html = $this->actingAs($this->ejecutivo)
            ->get(route('admin.cotizaciones.edit', $nota->nronota))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/id="nombre_region"[^>]*\breadonly\b/',
            $html,
        );
        $this->assertStringContainsString('solo un administrador puede cambiarla', $html);
    }

    public function test_superadmin_puede_editar_nombre_region_en_pantalla(): void
    {
        $this->withMiddleware();
        $admin = User::factory()->create([
            'username' => 'adminpantalla',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);
        $nota = $this->crearNota([
            'usuario' => 'adminpantalla',
            'region' => 5,
            'nombre_region' => 'Valparaíso',
            'factor_precio_venta' => 1.30,
        ]);

        $html = $this->actingAs($admin)
            ->get(route('admin.cotizaciones.edit', $nota->nronota))
            ->assertOk()
            ->getContent();

        $this->assertDoesNotMatchRegularExpression(
            '/id="nombre_region"[^>]*\breadonly\b/',
            $html,
        );
    }

    public function test_superadmin_cambia_factor_de_nota_con_region_desde_mp(): void
    {
        $admin = User::factory()->create([
            'username' => 'adminmp',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);
        $nota = $this->crearNota([
            'usuario' => 'adminmp',
            'region' => 5,
            'nombre_region' => 'Valparaíso',
            'factor_precio_venta' => 1.30,
        ]);

        $this->actingAs($admin)->postJson(
            route('admin.cotizaciones.cabecera.store', $nota->nronota),
            [
                'descripcion' => 'Admin',
                'encargado' => self::CODIGO,
                'nombre_region' => 'Región de Valparaíso',
                'factor_precio_venta' => '1,40',
            ],
        )->assertOk();

        $fresh = $nota->fresh();
        $this->assertSame('Región de Valparaíso', $fresh->nombre_region);
        $this->assertEquals(1.40, (float) $fresh->factor_precio_venta);
        $this->assertSame(5, (int) $fresh->region);
    }

    public function test_ejecutivo_importa_compra_agil_sin_cambiar_region_fija(): void
    {
        $this->configurarMp();
        $this->fakeDetalleMp(['region' => 13, 'nombre_region' => 'Metropolitana', 'comuna' => 'Santiago']);
        $nota = $this->crearNota([
            'encargado' => self::CODIGO_MP,
            'region' => 5,
            'nombre_region' => 'Valparaíso',
            'factor_precio_venta' => 1.30,
            'diashabiles' => 10,
        ]);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.importar', $nota->nronota), [
                'codigo' => self::CODIGO_MP,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $fresh = $nota->fresh();
        $this->assertSame(5, (int) $fresh->region);
        $this->assertSame('Valparaíso', $fresh->nombre_region);
        $this->assertEquals(1.30, (float) $fresh->factor_precio_venta);
        $this->assertSame(10, (int) $fresh->diashabiles);
    }

    public function test_superadmin_importa_compra_agil_y_cambia_region(): void
    {
        $admin = User::factory()->create([
            'username' => 'adminimp',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);
        $this->configurarMp();
        $this->fakeDetalleMp(['region' => 13, 'nombre_region' => 'Metropolitana', 'comuna' => 'Santiago']);
        $nota = $this->crearNota([
            'usuario' => 'adminimp',
            'encargado' => self::CODIGO_MP,
            'region' => 5,
            'nombre_region' => 'Valparaíso',
            'factor_precio_venta' => 1.30,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.cotizaciones.compra-agil-api.importar', $nota->nronota), [
                'codigo' => self::CODIGO_MP,
            ])
            ->assertOk();

        $fresh = $nota->fresh();
        $this->assertSame(13, (int) $fresh->region);
        $this->assertEquals(1.22, (float) $fresh->factor_precio_venta);
    }

    private function configurarMp(): void
    {
        config([
            'cotiz.mercadopublico.ticket' => 'test-ticket',
            'cotiz.mercadopublico.regiones' => [13, 5],
            'cotiz.api_nota.consulta_nro_cotizacion' => '',
            'cotiz.api_oportunidad_encontrada.url' => '',
            'cotiz.api_usuario.url' => '',
        ]);
    }

    private function fakeDetalleMp(array $institucion = []): void
    {
        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/'.self::CODIGO_MP => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => self::CODIGO_MP,
                    'nombre' => 'Compra insumos',
                    'institucion' => array_merge([
                        'organismo_comprador' => 'Hospital Quilpué',
                        'rut' => '61.606.000-7',
                        'region' => 5,
                        'nombre_region' => 'Valparaíso',
                        'comuna' => 'Quilpué',
                    ], $institucion),
                    'productos_solicitados' => [
                        ['codigo_producto' => '555', 'nombre' => 'Guantes', 'cantidad' => 4],
                    ],
                ],
                'errors' => null,
            ]),
        ]);
    }

    private function crearOportunidad(array $attrs = []): OportunidadEncontrada
    {
        return OportunidadEncontrada::query()->create(array_merge([
            'codigo' => self::CODIGO,
            'nombre' => 'Compra de útiles',
            'organismo' => 'Municipalidad de Viña',
            'rut_organismo' => '69010100-0',
            'region' => 5,
            'nombre_region' => 'Valparaíso',
            'comuna' => 'Viña del Mar',
            'direccion' => 'Av. Libertad 1',
            'fecha_busqueda' => now()->toDateString(),
            'palabras_coinciden' => ['utiles'],
            'indice_region_config' => 0,
        ], $attrs));
    }

    private function crearNota(array $attrs = []): Nota
    {
        return Nota::query()->create(array_merge([
            'nronota' => 310,
            'descripcion' => 'Cotización 310',
            'fecha' => now()->toDateString(),
            'usuario' => 'ejeregion',
            'empresa' => '',
            'encargado' => self::CODIGO,
            'nota_softland' => 20000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
            'region' => null,
        ], $attrs));
    }
}
