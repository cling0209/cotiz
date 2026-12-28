<?php

namespace Tests\Feature;

use App\Models\Nota;
use App\Models\NotaDetalle;
use App\Models\OportunidadEncontrada;
use App\Models\User;
use App\Services\CompraAgilImportService;
use App\Services\CompraAgilRegionScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CotizacionRegionOportunidadTest extends TestCase
{
    use RefreshDatabase;

    private const CODIGO = 'COT-REGION-001';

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
