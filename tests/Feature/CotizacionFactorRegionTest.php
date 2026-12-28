<?php

namespace Tests\Feature;

use App\Http\Controllers\Web\Admin\CotizacionController;
use App\Models\Nota;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CotizacionFactorRegionTest extends TestCase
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
            'username' => 'ejefactor',
            'perfil' => User::PERFIL_EJECUTIVO,
        ]);
    }

    public function test_permiso_factor_segun_region_y_perfil(): void
    {
        $conRegion = new Nota(['region' => 13]);
        $sinRegion = new Nota(['region' => null]);
        $adminCliente = new User(['perfil' => User::PERFIL_ADMIN_CLIENTE]);

        $this->assertFalse($this->ejecutivo->puedeCambiarFactorNota($conRegion));
        $this->assertTrue($this->ejecutivo->puedeCambiarFactorNota($sinRegion));
        $this->assertTrue($this->admin->puedeCambiarFactorNota($conRegion));
        $this->assertTrue($adminCliente->puedeCambiarFactorNota($conRegion));
    }

    public function test_ejecutivo_no_puede_aplicar_factor_en_nota_con_region(): void
    {
        $nota = $this->crearNota(['region' => 5, 'nombre_region' => 'Valparaíso', 'factor_precio_venta' => 1.30]);

        $this->actingAs($this->ejecutivo)->postJson(
            route('admin.cotizaciones.factor', $nota->nronota),
            ['factor_precio_venta' => '1,50'],
        )
            ->assertForbidden()
            ->assertJsonPath('error', CotizacionController::MENSAJE_FACTOR_POR_REGION);

        $this->assertEquals(1.30, (float) $nota->fresh()->factor_precio_venta);
    }

    public function test_ejecutivo_puede_aplicar_factor_en_nota_sin_region(): void
    {
        $nota = $this->crearNota(['region' => null]);

        $this->actingAs($this->ejecutivo)->postJson(
            route('admin.cotizaciones.factor', $nota->nronota),
            ['factor_precio_venta' => '1,50'],
        )
            ->assertOk()
            ->assertJsonPath('factor_precio_venta_fmt', '1,50');

        $this->assertEquals(1.50, (float) $nota->fresh()->factor_precio_venta);
    }

    public function test_superadmin_puede_aplicar_factor_en_nota_con_region(): void
    {
        $nota = $this->crearNota(['region' => 13, 'factor_precio_venta' => 1.22]);

        $this->actingAs($this->admin)->postJson(
            route('admin.cotizaciones.factor', $nota->nronota),
            ['factor_precio_venta' => '1,40'],
        )->assertOk();

        $this->assertEquals(1.40, (float) $nota->fresh()->factor_precio_venta);
    }

    public function test_ejecutivo_al_guardar_cabecera_no_cambia_factor_ni_region(): void
    {
        $nota = $this->crearNota(['region' => 5, 'nombre_region' => 'Valparaíso', 'factor_precio_venta' => 1.30]);

        $this->actingAs($this->ejecutivo)->postJson(
            route('admin.cotizaciones.cabecera.store', $nota->nronota),
            [
                'descripcion' => 'Cabecera ejecutivo',
                'encargado' => 'COT-FACTOR-001',
                'factor_precio_venta' => '1,60',
                'region' => 13,
            ],
        )->assertOk();

        $fresh = $nota->fresh();
        $this->assertEquals(1.30, (float) $fresh->factor_precio_venta);
        $this->assertSame(5, (int) $fresh->region);
        $this->assertSame('Cabecera ejecutivo', $fresh->descripcion);
    }

    private function crearNota(array $attrs = []): Nota
    {
        return Nota::query()->create(array_merge([
            'nronota' => 300,
            'descripcion' => 'Test factor',
            'fecha' => now()->toDateString(),
            'usuario' => 'ejefactor',
            'empresa' => 'Cliente Test',
            'encargado' => 'COT-FACTOR-001',
            'nota_softland' => 20000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ], $attrs));
    }
}
