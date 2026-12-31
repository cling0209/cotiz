<?php

namespace Tests\Feature;

use App\Http\Controllers\Web\Admin\CotizacionController;
use App\Models\Nota;
use App\Models\NotaDetalle;
use App\Models\NotaMpSeguimiento;
use App\Models\User;
use App\Services\NotaAuditoriaService;
use App\Services\NotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\ViewErrorBag;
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
        view()->share('errors', new ViewErrorBag);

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

    public function test_ejecutivo_corrige_una_vez_al_factor_de_la_region(): void
    {
        $nota = $this->crearNota(['region' => 5, 'nombre_region' => 'Valparaíso', 'factor_precio_venta' => 1.22]);
        NotaDetalle::query()->create([
            'nronota' => $nota->nronota,
            'prod_item' => 'P001',
            'prod_valor' => 1220,
            'prod_valor_costo' => 1000,
            'cantidad' => 2,
            'fechahora' => now(),
            'orden' => 1,
        ]);

        $this->actingAs($this->ejecutivo)->get(route('admin.cotizaciones.edit', $nota->nronota))
            ->assertOk()
            ->assertSee('Corregir factor a 1,30');

        $url = route('admin.cotizaciones.factor', $nota->nronota);
        $this->actingAs($this->ejecutivo)->postJson($url, ['factor_precio_venta' => '1,50'])->assertForbidden();
        $this->assertEquals(1.22, (float) $nota->fresh()->factor_precio_venta);

        $this->actingAs($this->ejecutivo)->postJson($url, ['factor_precio_venta' => '1,30'])
            ->assertOk()
            ->assertJsonPath('factor_precio_venta_fmt', '1,30');

        $fresh = $nota->fresh();
        $this->assertEquals(1.30, (float) $fresh->factor_precio_venta);
        $this->assertNull($fresh->factor_admin_usuario);
        $this->assertSame(1300, (int) NotaDetalle::query()->where('nronota', $nota->nronota)->value('prod_valor'));

        // Ya coincide con la región: queda bloqueado.
        $this->actingAs($this->ejecutivo)->postJson($url, ['factor_precio_venta' => '1,30'])->assertForbidden();
        $this->actingAs($this->ejecutivo)->postJson($url, ['factor_precio_venta' => '1,22'])->assertForbidden();
        $this->actingAs($this->ejecutivo)->get(route('admin.cotizaciones.edit', $nota->nronota))
            ->assertOk()
            ->assertDontSee('id="btnFactorCorregir"', false);
    }

    public function test_correccion_disponible_con_cualquier_factor_distinto(): void
    {
        $rm = $this->crearNota(['region' => 13, 'factor_precio_venta' => 1.30]);
        $this->assertEquals(1.22, $this->ejecutivo->factorCorreccionNota($rm));
        $this->assertNull($this->admin->factorCorreccionNota($rm));

        $otra = $this->crearNota(['nronota' => 301, 'encargado' => 'COT-FACTOR-002', 'region' => 8, 'factor_precio_venta' => 1.25]);
        $this->assertEquals(1.30, $this->ejecutivo->factorCorreccionNota($otra));

        $this->actingAs($this->ejecutivo)->post(route('admin.cotizaciones.update', $otra->nronota), [
            'accion' => 'aplicar_factor',
            'factor_precio_venta' => '1,30',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals(1.30, (float) $otra->fresh()->factor_precio_venta);
    }

    public function test_factor_aplicado_por_admin_no_se_puede_corregir(): void
    {
        $nota = $this->crearNota(['region' => 13, 'factor_precio_venta' => 1.22]);
        $url = route('admin.cotizaciones.factor', $nota->nronota);

        $this->actingAs($this->admin)->postJson($url, ['factor_precio_venta' => '1,30'])->assertOk();
        $this->assertSame('admin', $nota->fresh()->factor_admin_usuario);

        $this->actingAs($this->ejecutivo)->postJson($url, ['factor_precio_venta' => '1,22'])->assertForbidden();
        $this->assertEquals(1.30, (float) $nota->fresh()->factor_precio_venta);

        $copia = app(NotaService::class)->duplicar($nota->fresh(), 'ejefactor');
        $this->assertSame('admin', $copia->fresh()->factor_admin_usuario);

        $this->actingAs($this->admin)->postJson($url, ['factor_precio_venta' => '1,22'])->assertOk();
        $this->assertNull($nota->fresh()->factor_admin_usuario);
    }

    public function test_admin_solo_marca_el_factor_si_lo_cambia_en_cabecera(): void
    {
        $nota = $this->crearNota(['region' => 5, 'factor_precio_venta' => 1.22]);
        $url = route('admin.cotizaciones.cabecera.store', $nota->nronota);
        $datos = ['descripcion' => 'Cabecera admin', 'encargado' => 'COT-FACTOR-001'];

        $this->actingAs($this->admin)->postJson($url, $datos + ['factor_precio_venta' => '1,22'])->assertOk();
        $this->assertNull($nota->fresh()->factor_admin_usuario);
        $this->assertEquals(1.30, $this->ejecutivo->factorCorreccionNota($nota->fresh()));

        $this->actingAs($this->admin)->postJson($url, $datos + ['factor_precio_venta' => '1,40'])->assertOk();
        $this->assertSame('admin', $nota->fresh()->factor_admin_usuario);
        $this->assertNull($this->ejecutivo->factorCorreccionNota($nota->fresh()));
    }

    public function test_sin_correccion_en_nota_aceptada_o_cerrada(): void
    {
        $aceptada = $this->crearNota(['region' => 5, 'estado' => 'aceptada']);
        $this->assertNull($this->ejecutivo->factorCorreccionNota($aceptada));

        $nota = $this->crearNota(['nronota' => 301, 'encargado' => 'COT-FACTOR-002', 'region' => 5]);
        $seg = NotaMpSeguimiento::query()->create([
            'nronota' => 301,
            'codigo_proceso' => 'COT-FACTOR-002',
            'resultado_propio' => 'pendiente',
        ]);
        $this->assertEquals(1.30, $this->ejecutivo->factorCorreccionNota($nota->fresh()));

        $seg->update(['resultado_propio' => 'cerrada']);
        $this->assertNull($this->ejecutivo->factorCorreccionNota($nota->fresh()));
    }

    public function test_migracion_respeta_factor_aplicado_antes_por_admin(): void
    {
        $nota = $this->crearNota(['region' => 13, 'factor_precio_venta' => 1.30]);
        app(NotaAuditoriaService::class)->registrarModificar($nota, 'admin', 'Aplicación de factor de precio');
        $otra = $this->crearNota(['nronota' => 301, 'encargado' => 'COT-FACTOR-002', 'region' => 5]);
        app(NotaAuditoriaService::class)->registrarModificar($otra, 'ejefactor', 'Aplicación de factor de precio');

        $migracion = require database_path('migrations/2026_12_30_000001_add_factor_admin_usuario_to_notas.php');
        $migracion->down();
        $migracion->up();

        $this->assertSame('admin', $nota->fresh()->factor_admin_usuario);
        $this->assertNull($otra->fresh()->factor_admin_usuario);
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
