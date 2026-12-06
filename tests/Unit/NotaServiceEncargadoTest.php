<?php

namespace Tests\Unit;

use App\Models\Nota;
use App\Models\NotaMpOferta;
use App\Models\NotaMpSeguimiento;
use App\Services\NotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NotaServiceEncargadoTest extends TestCase
{
    use RefreshDatabase;

    public function test_validar_disponible_no_consulta_par(): void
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
                'mensaje' => 'La cotización «2686-279-COT26» ya existe (nota #99).',
                'nronota' => 99,
            ], 200),
        ]);

        $nota = Nota::query()->create([
            'nronota' => 100,
            'descripcion' => 'Test',
            'fecha' => now()->toDateString(),
            'usuario' => 'u1',
            'empresa' => '',
            'encargado' => '',
            'nota_softland' => 10000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        $service = app(NotaService::class);
        $error = $service->validarNumeroCotizacionDisponible($nota, '2686-279-COT26', true);

        $this->assertNull($error);
        Http::assertNothingSent();
    }

    public function test_envio_rechaza_duplicado_en_par(): void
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
                'mensaje' => 'La cotización «2686-279-COT26» ya existe (nota #99).',
                'nronota' => 99,
            ], 200),
        ]);

        $nota = Nota::query()->create([
            'nronota' => 100,
            'descripcion' => 'Test',
            'fecha' => now()->toDateString(),
            'usuario' => 'u1',
            'empresa' => '',
            'encargado' => '2686-279-COT26',
            'nota_softland' => 10000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        $service = app(NotaService::class);
        $error = $service->errorSiEncargadoExisteEnParParaEnvio($nota);

        $this->assertSame('La cotización «2686-279-COT26» ya existe (nota #99).', $error);
        Http::assertSentCount(1);
    }

    public function test_modificar_encargado_sincroniza_codigo_proceso_del_seguimiento(): void
    {
        $nota = Nota::query()->create([
            'nronota' => 16707,
            'descripcion' => 'Test sync seguimiento',
            'fecha' => now()->toDateString(),
            'usuario' => 'u1',
            'empresa' => 'Cliente',
            'encargado' => '1392207-18-COT26',
            'celular' => '',
            'contacto' => '',
            'contactocorreo' => '',
            'nota_softland' => 16707,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
            'es_compra_agil' => true,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 16707,
            'codigo_proceso' => '1392207-18-COT26',
            'estado_mp_codigo' => 'proveedor_seleccionado',
            'estado_mp_glosa' => 'Proveedor seleccionado',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
            'rut_ganador' => '11111111-1',
            'razon_social_ganador' => 'OTRO SPA',
            'monto_total_ganador' => 1000,
        ]);

        NotaMpOferta::query()->create([
            'nronota' => 16707,
            'razon_social' => 'OTRO SPA',
            'proveedor_seleccionado' => true,
            'es_propio' => false,
            'inadmisible' => false,
        ]);

        $service = app(NotaService::class);
        $service->modificarCabecera($nota, [
            'encargado' => '1392207-20-COT26',
            'empresa' => 'Cliente',
        ], 'u1');

        $seg = NotaMpSeguimiento::query()->find(16707);
        $this->assertNotNull($seg);
        $this->assertSame('1392207-20-COT26', $seg->codigo_proceso);
        $this->assertSame('pendiente', $seg->resultado_propio);
        $this->assertFalse((bool) $seg->finalizado);
        $this->assertNull($seg->rut_ganador);
        $this->assertSame(0, NotaMpOferta::query()->where('nronota', 16707)->count());

        $nota->refresh();
        $this->assertSame('1392207-20-COT26', $nota->encargado);
    }

    public function test_meta_cambio_encargado_detecta_seguimiento_cerrado(): void
    {
        $nota = Nota::query()->create([
            'nronota' => 16708,
            'descripcion' => 'Test meta',
            'fecha' => now()->toDateString(),
            'usuario' => 'u1',
            'empresa' => 'Cliente',
            'encargado' => '1392207-18-COT26',
            'celular' => '',
            'contacto' => '',
            'contactocorreo' => '',
            'nota_softland' => 16708,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
            'es_compra_agil' => true,
        ]);

        NotaMpSeguimiento::query()->create([
            'nronota' => 16708,
            'codigo_proceso' => '1392207-18-COT26',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
        ]);

        $service = app(NotaService::class);
        $meta = $service->metaCambioEncargadoParaMp($nota, '1392207-20-COT26');

        $this->assertTrue($meta['cambiado']);
        $this->assertTrue($meta['tenia_seguimiento']);
        $this->assertTrue($meta['estaba_cerrada']);

        $sinCambio = $service->metaCambioEncargadoParaMp($nota, '1392207-18-COT26');
        $this->assertFalse($sinCambio['cambiado']);
    }
}
