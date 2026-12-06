<?php

namespace Tests\Unit;

use App\Services\CompraAgilComisionesService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CompraAgilComisionesServiceTest extends TestCase
{
    #[Test]
    public function constantes_comision_coinciden_con_planilla(): void
    {
        $service = app(CompraAgilComisionesService::class);

        $this->assertEqualsWithDelta(1.2, $service->factorComisionBase(), 0.001);
        $this->assertEqualsWithDelta(0.20, $service->porcentajeComision(), 0.001);
        $this->assertSame(10000, (int) config('cotiz.comisiones.pago_fijo', 10000));
    }

    #[Test]
    public function calculo_ejemplo_planilla_region(): void
    {
        $costo = 1_000_000;
        $factor = 1.30;
        $factorBase = 1.2;
        $pct = 0.20;
        $pago = 10000;

        $venta = (int) round($costo * $factor);
        $venta12 = (int) round($costo * $factorBase);
        $utilidad = $venta12 - $costo;
        $comision = (int) round($utilidad * $pct);
        $aPagar = $comision + $pago;

        $this->assertSame(1_300_000, $venta);
        $this->assertSame(1_200_000, $venta12);
        $this->assertSame(200_000, $utilidad);
        $this->assertSame(40_000, $comision);
        $this->assertSame(50_000, $aPagar);
    }

    #[Test]
    public function ganada_requiere_rut_propio_y_orden_compra(): void
    {
        config([
            'cotiz.empresa_rut' => '76.111.111-1',
            'cotiz.reicol_rut' => '76.111.111-1',
            'cotiz.romulo_rut' => '76.222.222-2',
        ]);

        $service = app(CompraAgilComisionesService::class);
        $ref = new \ReflectionClass($service);

        $esGanada = $ref->getMethod('esGanadaParaComision');
        $esGanada->setAccessible(true);

        $seg = function (
            string $rut,
            string $ocompraNota,
            ?string $ocompraMp = null,
            string $estado = 'pendiente',
        ): \App\Models\NotaMpSeguimiento {
            $s = new \App\Models\NotaMpSeguimiento(['rut_ganador' => $rut, 'ocompra_mp' => $ocompraMp]);
            $s->setRelation('nota', new \App\Models\Nota([
                'ocompra' => $ocompraNota,
                'estado' => $estado,
            ]));

            return $s;
        };

        $this->assertTrue($esGanada->invoke($service, $seg('76.111.111-1', '4500123456')));
        $this->assertFalse($esGanada->invoke($service, $seg('76.111.111-1', '')));
        // Sin código en la nota, cuenta el resuelto en MP.
        $this->assertTrue($esGanada->invoke($service, $seg('76.111.111-1', '', '911-171-AG26')));
        // La otra empresa del grupo no cuenta para la comisión de esta instancia.
        $this->assertFalse($esGanada->invoke($service, $seg('76.222.222-2', '4500123456')));
        $this->assertFalse($esGanada->invoke($service, $seg('11.111.111-1', '4500123456')));
        // Aceptada en este sitio cuenta como propia aunque MP indique otro ganador.
        $this->assertTrue($esGanada->invoke($service, $seg('11.111.111-1', '4500123456', null, 'aceptada')));
        $this->assertTrue($esGanada->invoke($service, $seg('76.222.222-2', '', '911-171-AG26', 'aceptada')));
        // Aceptada sin código OC efectivo no aplica comisión.
        $this->assertFalse($esGanada->invoke($service, $seg('11.111.111-1', '', null, 'aceptada')));
    }

    #[Test]
    public function participacion_mp_distingue_sin_proveedores_y_no_participo(): void
    {
        $service = app(CompraAgilComisionesService::class);
        $ref = new \ReflectionClass($service);
        $estado = $ref->getMethod('estadoParticipacionMp');
        $estado->setAccessible(true);

        config(['cotiz.empresa_rut' => '76.185.139-K']);

        $sinOfertas = new \App\Models\NotaMpSeguimiento(['nronota' => 1]);
        $sinOfertas->setRelation('ofertas', collect());
        $this->assertSame(
            CompraAgilComisionesService::PARTICIPACION_SIN_PROVEEDORES,
            $estado->invoke($service, $sinOfertas),
        );

        $ajeno = new \App\Models\NotaMpSeguimiento(['nronota' => 2]);
        $ajeno->setRelation('ofertas', collect([
            new \App\Models\NotaMpOferta([
                'rut_proveedor' => '76.111.111-1',
                'es_propio' => false,
            ]),
        ]));
        $this->assertSame(
            CompraAgilComisionesService::PARTICIPACION_NO,
            $estado->invoke($service, $ajeno),
        );

        $propio = new \App\Models\NotaMpSeguimiento(['nronota' => 3]);
        $propio->setRelation('ofertas', collect([
            new \App\Models\NotaMpOferta([
                'rut_proveedor' => '76.185.139-K',
                'es_propio' => true,
            ]),
        ]));
        $this->assertSame(
            CompraAgilComisionesService::PARTICIPACION_SI,
            $estado->invoke($service, $propio),
        );
    }

    #[Test]
    public function fecha_envio_usa_oc_en_cerrada_propia_y_ultimo_cambio_en_ajena(): void
    {
        config([
            'cotiz.empresa_rut' => '76.111.111-1',
            'cotiz.reicol_rut' => '76.111.111-1',
            'cotiz.romulo_rut' => '76.222.222-2',
        ]);

        $service = app(CompraAgilComisionesService::class);
        $ref = new \ReflectionClass($service);
        $fecha = $ref->getMethod('fechaEnvioOUltimaModificacion');
        $fecha->setAccessible(true);

        $envio = \Illuminate\Support\Carbon::parse('2026-09-01 10:00:00');
        $cambio = \Illuminate\Support\Carbon::parse('2026-09-05 15:30:00');

        $propia = new \App\Models\NotaMpSeguimiento([
            'resultado_propio' => 'cerrada',
            'rut_ganador' => '76.111.111-1',
            'oc_fecha_envio' => $envio,
            'fecha_ultimo_cambio' => $cambio,
        ]);
        $this->assertTrue($envio->equalTo($fecha->invoke($service, $propia)));

        $ajena = new \App\Models\NotaMpSeguimiento([
            'resultado_propio' => 'cerrada',
            'rut_ganador' => '11.111.111-1',
            'oc_fecha_envio' => $envio,
            'fecha_ultimo_cambio' => $cambio,
        ]);
        $ajena->setRelation('nota', new \App\Models\Nota(['estado' => 'pendiente']));
        $this->assertTrue($cambio->equalTo($fecha->invoke($service, $ajena)));

        $desierta = new \App\Models\NotaMpSeguimiento([
            'resultado_propio' => 'desierta',
            'rut_ganador' => null,
            'oc_fecha_envio' => $envio,
            'fecha_ultimo_cambio' => $cambio,
        ]);
        $desierta->setRelation('nota', new \App\Models\Nota(['estado' => 'pendiente']));
        $this->assertTrue($cambio->equalTo($fecha->invoke($service, $desierta)));

        // Aceptada local (aunque MP esté cancelada / con otro ganador): misma Fecha O/C del reporte productos.
        $aceptada = new \App\Models\NotaMpSeguimiento([
            'resultado_propio' => 'cancelada',
            'rut_ganador' => '11.111.111-1',
            'oc_fecha_envio' => $envio,
            'fecha_ultimo_cambio' => $cambio,
        ]);
        $aceptada->setRelation('nota', new \App\Models\Nota(['estado' => 'aceptada']));
        $this->assertTrue($envio->equalTo($fecha->invoke($service, $aceptada)));
    }

    #[Test]
    public function fecha_envio_cerrada_propia_prefiere_manual_sobre_mp(): void
    {
        config([
            'cotiz.empresa_rut' => '76.111.111-1',
            'cotiz.reicol_rut' => '76.111.111-1',
            'cotiz.romulo_rut' => '76.222.222-2',
        ]);

        $service = app(CompraAgilComisionesService::class);
        $ref = new \ReflectionClass($service);
        $metodo = $ref->getMethod('fechaEnvioOcParaFila');
        $metodo->setAccessible(true);

        $envioMp = \Illuminate\Support\Carbon::parse('2026-09-01 10:00:00');
        $manual = \Illuminate\Support\Carbon::parse('2026-10-15');
        $cambio = \Illuminate\Support\Carbon::parse('2026-09-05 15:30:00');

        $seg = new \App\Models\NotaMpSeguimiento([
            'resultado_propio' => 'cerrada',
            'rut_ganador' => '76.111.111-1',
            'oc_fecha_envio' => $envioMp,
            'fecha_ultimo_cambio' => $cambio,
        ]);
        $nota = new \App\Models\Nota(['fecha_envio_oc' => $manual]);
        $nota->setRelation('mpSeguimiento', $seg);

        $this->assertTrue($manual->equalTo($metodo->invoke($service, $nota, $seg)));

        $notaSinManual = new \App\Models\Nota();
        $notaSinManual->setRelation('mpSeguimiento', $seg);
        $this->assertTrue($envioMp->equalTo($metodo->invoke($service, $notaSinManual, $seg)));
    }

    #[Test]
    public function resultados_visibles_solo_cerrada_desierta_cancelada(): void
    {
        $this->assertSame(
            ['cerrada', 'desierta', 'cancelada'],
            CompraAgilComisionesService::RESULTADOS_VISIBLE,
        );
    }

    #[Test]
    public function csv_excel_usa_sep_y_windows_1252(): void
    {
        $service = app(CompraAgilComisionesService::class);
        $ref = new \ReflectionClass($service);
        $prefijo = $ref->getMethod('escribirPrefijoExcelCsv');
        $prefijo->setAccessible(true);
        $fila = $ref->getMethod('escribirFilaCsvExcel');
        $fila->setAccessible(true);

        $out = fopen('php://temp', 'r+');
        $this->assertNotFalse($out);
        $prefijo->invoke($service, $out);
        $fila->invoke($service, $out, ['Región', 'Sí']);
        rewind($out);
        $body = stream_get_contents($out);
        fclose($out);

        $this->assertIsString($body);
        $this->assertStringStartsWith("sep=;\r\n", $body);
        $ansiRegion = mb_convert_encoding('Región', 'Windows-1252', 'UTF-8');
        $ansiSi = mb_convert_encoding('Sí', 'Windows-1252', 'UTF-8');
        $this->assertStringContainsString($ansiRegion, $body);
        $this->assertStringContainsString($ansiSi, $body);
        $this->assertStringNotContainsString("\xEF\xBB\xBF", $body);
    }

    #[Test]
    public function zona_resumen_usa_region_o_factor_si_falta(): void
    {
        $service = app(CompraAgilComisionesService::class);
        $ref = new \ReflectionClass($service);
        $zona = $ref->getMethod('zonaResumenNota');
        $zona->setAccessible(true);

        config([
            'cotiz.factor_precio_venta_rm' => 1.22,
            'cotiz.factor_precio_venta_otras' => 1.30,
        ]);

        $rm = new \App\Models\Nota(['region' => 13]);
        $this->assertSame(
            CompraAgilComisionesService::ZONA_METROPOLITANA,
            $zona->invoke($service, $rm, 1.30),
        );

        $region = new \App\Models\Nota(['region' => 5]);
        $this->assertSame(
            CompraAgilComisionesService::ZONA_REGION,
            $zona->invoke($service, $region, 1.22),
        );

        $sinRegionRm = new \App\Models\Nota(['region' => null]);
        $this->assertSame(
            CompraAgilComisionesService::ZONA_METROPOLITANA,
            $zona->invoke($service, $sinRegionRm, 1.22),
        );

        $sinRegionOtras = new \App\Models\Nota(['region' => 0]);
        $this->assertSame(
            CompraAgilComisionesService::ZONA_REGION,
            $zona->invoke($service, $sinRegionOtras, 1.30),
        );
    }
}
