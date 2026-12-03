<?php

namespace Tests\Unit;

use App\Services\CotizacionListadoExportService;
use Illuminate\Support\Collection;
use ReflectionMethod;
use Tests\TestCase;

class CotizacionDespachosOcFechaMappingTest extends TestCase
{
    public function test_columna_a_usa_fecha_envio_oc_y_g_usa_fecha_salida(): void
    {
        $svc = app(CotizacionListadoExportService::class);
        $method = new ReflectionMethod($svc, 'mapearFilasDespachosOc');
        $method->setAccessible(true);

        $rows = new Collection([
            (object) [
                'fecha' => '2026-11-01',
                'fecha_envio_oc' => '2026-12-01',
                'fecha_salida' => '2026-12-05',
                'orden_compra' => '2440-2288-AG26',
                'nota_softland' => '999',
                'nronota' => 16341,
                'encargado' => '2440-1-COT26',
                'empresa' => 'I MUNICIPALIDAD DE CURICO',
                'nombre_region' => 'MAULE',
                'comuna' => 'CURICO',
                'direccion_entrega' => 'Calle 1',
                'usuario' => 'Myriam',
                'factor_precio_venta' => 1.22,
                'total' => 1190,
                'orden_envio' => '770003448290',
                'factura_guia' => null,
                'bultos' => 1,
                'estado_entrega' => 'EN TRANSITO',
                'fecha_entrega_real' => null,
                'observaciones_entrega' => null,
                'neto_resma' => 0,
                'monto_anulada' => null,
                'sin_comision' => 0,
                'observaciones_reporte' => null,
                'papel_fotografico' => 0,
                'papel_fotografico_cant' => 0,
                'papel_adhesivo' => 0,
                'papel_adhesivo_cant' => 0,
                'papel_magnetico' => 0,
                'papel_magnetico_cant' => 0,
            ],
        ]);

        /** @var list<list<mixed>> $filas */
        $filas = $method->invoke($svc, $rows, 'ROMULO');

        $this->assertCount(1, $filas);
        $this->assertSame('01/12/2026', $filas[0][0], 'A FECHA = fecha_envio_oc');
        $this->assertSame('ROMULO', $filas[0][1]);
        $this->assertSame('2440-2288-AG26', $filas[0][2]);
        $this->assertSame('05/12/2026', $filas[0][6], 'G FECHA DE SALIDA = fecha_salida');
        $this->assertSame('770003448290', $filas[0][7]);
    }

    public function test_columna_a_hace_fallback_a_fecha_si_no_hay_envio_oc(): void
    {
        $svc = app(CotizacionListadoExportService::class);
        $method = new ReflectionMethod($svc, 'mapearFilasDespachosOc');
        $method->setAccessible(true);

        $rows = new Collection([
            (object) [
                'fecha' => '2026-11-15',
                'fecha_envio_oc' => null,
                'fecha_salida' => null,
                'orden_compra' => 'X',
                'nota_softland' => '',
                'nronota' => 1,
                'encargado' => null,
                'empresa' => 'Cliente',
                'nombre_region' => null,
                'comuna' => null,
                'direccion_entrega' => null,
                'usuario' => 'u',
                'factor_precio_venta' => 1.22,
                'total' => 0,
                'orden_envio' => null,
                'factura_guia' => null,
                'bultos' => null,
                'estado_entrega' => null,
                'fecha_entrega_real' => null,
                'observaciones_entrega' => null,
                'neto_resma' => 0,
                'monto_anulada' => null,
                'sin_comision' => 0,
                'observaciones_reporte' => null,
                'papel_fotografico' => 0,
                'papel_fotografico_cant' => 0,
                'papel_adhesivo' => 0,
                'papel_adhesivo_cant' => 0,
                'papel_magnetico' => 0,
                'papel_magnetico_cant' => 0,
            ],
        ]);

        /** @var list<list<mixed>> $filas */
        $filas = $method->invoke($svc, $rows, 'REICOL');

        $this->assertSame('15/11/2026', $filas[0][0]);
        $this->assertSame('', $filas[0][6]);
    }
}
