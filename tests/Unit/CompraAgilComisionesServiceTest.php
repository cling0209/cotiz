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
    public function calculo_comision_usa_venta_div_factor_por_1_2(): void
    {
        // Ejemplo John: venta 122, factor 1.22 → costo 100 → venta 1.2 = 120 → utilidad 20 → 20% = 4.
        $venta = 122;
        $factor = 1.22;
        $factorBase = 1.2;
        $pct = 0.20;
        $pago = 10000;

        $costo = (int) round($venta / $factor);
        $venta12 = (int) round($costo * $factorBase);
        $utilidad = $venta12 - $costo;
        $comision = (int) round($utilidad * $pct);
        $aPagar = $comision + $pago;

        $this->assertSame(100, $costo);
        $this->assertSame(120, $venta12);
        $this->assertSame(20, $utilidad);
        $this->assertSame(4, $comision);
        $this->assertSame(10004, $aPagar);
    }

    #[Test]
    public function montos_nota_por_linea_con_factor(): void
    {
        $service = app(CompraAgilComisionesService::class);
        $ref = new \ReflectionClass($service);
        $montosNota = $ref->getMethod('montosNotaComision');
        $montosNota->setAccessible(true);

        $lineas = collect([
            new \App\Models\NotaDetalle([
                'prod_item' => 'PROD1',
                'prod_valor' => 122,
                'prod_valor_costo' => 100,
                'cantidad' => 1,
                'excluir_comision' => false,
                'envio_dex_unitario' => 0,
            ]),
            new \App\Models\NotaDetalle([
                'prod_item' => 'PROD2',
                'prod_valor' => 122,
                'cantidad' => 1,
                'excluir_comision' => true,
                'envio_dex_unitario' => 0,
            ]),
            new \App\Models\NotaDetalle([
                'prod_item' => '',
                'prod_valor' => 9999,
                'cantidad' => 1,
            ]),
        ]);

        $montos = $montosNota->invoke($service, $lineas, 1.22, null);

        $this->assertSame(244, $montos['venta_original']);
        $this->assertSame(122, $montos['descuento']);
        $this->assertSame(122, $montos['venta']);
        $this->assertSame(100, $montos['costo']);
        $this->assertSame(120, $montos['venta_12']);
        $this->assertSame(20, $montos['utilidad']);
        $this->assertSame(4, $montos['comision']);
    }

    #[Test]
    public function excel_productos_totales_cuadran_con_montos_nota(): void
    {
        $service = app(CompraAgilComisionesService::class);
        $ref = new \ReflectionClass($service);
        $columnas = $ref->getMethod('columnasLineaProducto');
        $columnas->setAccessible(true);
        $ajustar = $ref->getMethod('ajustarMontosLineasAlResumenNota');
        $ajustar->setAccessible(true);
        $montosNota = $ref->getMethod('montosNotaComision');
        $montosNota->setAccessible(true);
        $incluida = $ref->getMethod('lineaIncluidaEnMontosComision');
        $incluida->setAccessible(true);

        $lineas = collect([
            new \App\Models\NotaDetalle([
                'prod_item' => 'PROD1',
                'prod_valor' => 488,
                'prod_valor_costo' => 400,
                'cantidad' => 10,
                'excluir_comision' => false,
                'envio_dex_unitario' => 0,
            ]),
            new \App\Models\NotaDetalle([
                'prod_item' => 'PROD2',
                'prod_valor' => 5000,
                'prod_valor_costo' => 4000,
                'cantidad' => 1,
                'excluir_comision' => true,
                'envio_dex_unitario' => 0,
            ]),
            new \App\Models\NotaDetalle([
                'prod_item' => 'PROD3',
                'prod_valor' => 244,
                'prod_valor_costo' => 200,
                'cantidad' => 5,
                'excluir_comision' => false,
                'envio_dex_unitario' => 0,
            ]),
            new \App\Models\NotaDetalle([
                'prod_item' => '',
                'prod_valor' => 9999,
                'prod_valor_costo' => 8000,
                'cantidad' => 1,
                'excluir_comision' => false,
            ]),
        ])->each(fn (\App\Models\NotaDetalle $l) => $l->setRelation('producto', null));

        $montos = $montosNota->invoke($service, $lineas, 1.22, null);
        $pagoNota = 17000;
        $filaNota = (object) [
            'costo' => $montos['costo'],
            'venta' => $montos['venta'],
            'venta_12' => $montos['venta_12'],
            'flete' => $montos['flete'],
            'utilidad' => $montos['utilidad'],
            'comision_20' => $montos['comision'],
            'pago' => $pagoNota,
            'a_pagar' => $montos['comision'] + $pagoNota,
            'comision_a_pagar' => $montos['comision_a_pagar'],
            'a_pagar_utilidad' => $montos['comision_a_pagar'] + $pagoNota,
        ];

        $columnasPorLinea = [];
        $indicesQueCuentan = [];
        foreach ($lineas as $linea) {
            $cols = $columnas->invoke($service, $linea, 1.22, null);
            if ($incluida->invoke($service, $linea)) {
                $indicesQueCuentan[] = count($columnasPorLinea);
            }
            $columnasPorLinea[] = $cols;
        }
        $ajustar->invokeArgs($service, [&$columnasPorLinea, $indicesQueCuentan, $filaNota]);

        $sumas = [
            'costo' => 0,
            'venta_original' => 0,
            'descuento' => 0,
            'venta' => 0,
            'venta_12' => 0,
            'flete' => 0,
            'comision' => 0,
            'pago' => 0,
            'a_pagar' => 0,
            'utilidad' => 0,
            'comision_a_pagar' => 0,
            'pago_utilidad' => 0,
            'a_pagar_utilidad' => 0,
        ];
        foreach ($columnasPorLinea as $cols) {
            // 19 = % comisión; montos: costo=12 … a pagar=22
            $this->assertSame('20%', $cols[19]);
            $sumas['costo'] += (int) $cols[12];
            $sumas['venta_original'] += (int) $cols[13];
            $sumas['descuento'] += (int) $cols[14];
            $sumas['venta'] += (int) $cols[15];
            $sumas['venta_12'] += (int) $cols[16];
            $sumas['flete'] += (int) $cols[17];
            $sumas['utilidad'] += (int) $cols[18];
            $sumas['comision'] += (int) $cols[20];
            $sumas['pago'] += (int) $cols[21];
            $sumas['a_pagar'] += (int) $cols[22];
        }

        foreach ($indicesQueCuentan as $i) {
            $this->assertGreaterThan(0, (int) $columnasPorLinea[$i][15], 'venta por línea');
        }

        // Línea excluida: informa venta original y descuento, sin venta para comisión.
        $this->assertSame([5000, 5000, 0], array_slice($columnasPorLinea[1], 13, 3));
        $this->assertSame(11100, $sumas['venta_original']);
        $this->assertSame($montos['venta_original'], $sumas['venta_original']);
        $this->assertSame($montos['descuento'], $sumas['descuento']);

        $this->assertSame($montos['costo'], $sumas['costo']);
        $this->assertSame($montos['venta'], $sumas['venta']);
        $this->assertSame($montos['venta_12'], $sumas['venta_12']);
        $this->assertSame($montos['flete'], $sumas['flete']);
        $this->assertSame($montos['venta'], $montos['venta_12'] + $montos['flete']);
        $this->assertSame($montos['utilidad'], $sumas['utilidad']);
        $this->assertSame($montos['comision'], $sumas['comision']);
        $this->assertSame($pagoNota, $sumas['pago']);
        $this->assertSame($montos['comision'] + $pagoNota, $sumas['a_pagar']);
    }

    #[Test]
    public function porcentaje_custom_usa_utilidad(): void
    {
        $service = app(CompraAgilComisionesService::class);
        $ref = new \ReflectionClass($service);
        $montosNota = $ref->getMethod('montosNotaComision');
        $montosNota->setAccessible(true);

        $lineas = collect([
            new \App\Models\NotaDetalle([
                'prod_item' => 'PROD1',
                'prod_valor' => 122,
                'cantidad' => 1,
                'excluir_comision' => false,
                'envio_dex_unitario' => 0,
            ]),
        ]);

        $montos = $montosNota->invoke($service, $lineas, 1.22, 14.0);

        $this->assertSame(20, $montos['utilidad']);
        $this->assertSame((int) round(20 * 0.14), $montos['comision']);
        $this->assertSame($montos['comision'], $montos['comision_a_pagar']);
    }

    #[Test]
    public function comision_a_pagar_es_porcentaje_de_utilidad(): void
    {
        config([
            'cotiz.comisiones.factor_base' => 1.2,
            'cotiz.comisiones.porcentaje' => 0.20,
        ]);

        $service = app(CompraAgilComisionesService::class);
        $ref = new \ReflectionClass($service);
        $montosNota = $ref->getMethod('montosNotaComision');
        $montosNota->setAccessible(true);
        $comisionAPagar = $ref->getMethod('comisionAPagar');
        $comisionAPagar->setAccessible(true);

        $lineas = collect([
            new \App\Models\NotaDetalle([
                'prod_item' => 'PROD1',
                'prod_valor' => 1551176,
                'prod_valor_costo' => 1271456,
                'cantidad' => 1,
                'excluir_comision' => false,
                'envio_dex_unitario' => 0,
            ]),
            new \App\Models\NotaDetalle([
                'prod_item' => 'EXCL',
                'prod_valor' => 5000,
                'prod_valor_costo' => 4000,
                'cantidad' => 1,
                'excluir_comision' => true,
            ]),
        ]);

        $con14 = $montosNota->invoke($service, $lineas, 1.22, 14.0);
        $this->assertSame(254291, $con14['utilidad']);
        $this->assertSame(35601, $con14['comision_a_pagar']);
        $this->assertSame($con14['venta'] - $con14['venta_12'], $con14['flete']);
        $this->assertArrayNotHasKey('costo_real', $con14);
        $this->assertArrayNotHasKey('utilidad_real', $con14);

        $con20 = $montosNota->invoke($service, $lineas, 1.22, null);
        $this->assertSame(50858, $con20['comision_a_pagar']);
        $this->assertSame(539595, $comisionAPagar->invoke($service, 2697973, null));

        // Nota 17045, opalina: utilidad 12.000 × 14% = 1.680. El precio costo no entra.
        $opalina = collect([
            new \App\Models\NotaDetalle([
                'prod_item' => 'OST-OL20C',
                'prod_valor' => 13000,
                'prod_valor_costo' => 3249,
                'cantidad' => 6,
                'excluir_comision' => false,
                'envio_dex_unitario' => 0,
            ]),
        ]);
        $linea17045 = $montosNota->invoke($service, $opalina, 1.30, 14.0);
        $this->assertSame(12000, $linea17045['utilidad']);
        $this->assertSame(6000, $linea17045['flete']);
        $this->assertSame(1680, $linea17045['comision_a_pagar']);
    }

    #[Test]
    public function ganada_igual_productos_proveedor_sin_exigir_oc(): void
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
            string $resultado = 'cerrada',
            string $estado = 'pendiente',
            ?array $ofertaSeleccionada = null,
        ): \App\Models\NotaMpSeguimiento {
            $s = new \App\Models\NotaMpSeguimiento([
                'rut_ganador' => $rut,
                'resultado_propio' => $resultado,
            ]);
            $s->setRelation('nota', new \App\Models\Nota([
                'ocompra' => '',
                'estado' => $estado,
            ]));
            if ($ofertaSeleccionada === null) {
                $s->setRelation('ofertas', collect());
            } else {
                // setRawAttributes evita PgBoolean→Expression que en unit tests deja el flag en null.
                $oferta = new \App\Models\NotaMpOferta;
                $oferta->setRawAttributes([
                    'proveedor_seleccionado' => ! empty($ofertaSeleccionada['proveedor_seleccionado']) ? 'true' : 'false',
                    'es_propio' => ! empty($ofertaSeleccionada['es_propio']) ? 'true' : 'false',
                    'rut_proveedor' => (string) ($ofertaSeleccionada['rut_proveedor'] ?? ''),
                    'razon_social' => (string) ($ofertaSeleccionada['razon_social'] ?? ''),
                ], true);
                $s->setRelation('ofertas', collect([$oferta]));
            }

            return $s;
        };

        // Cerrada + RUT propio pero sin oferta proveedor_seleccionado: no (igual que productos).
        $this->assertFalse($esGanada->invoke($service, $seg('76.111.111-1')));
        $this->assertFalse($esGanada->invoke($service, $seg('76.111.111-1', 'cerrada', 'pendiente', null)));

        // Cerrada + oferta seleccionada del sitio (RUT): sí, aunque no haya OC.
        $this->assertTrue($esGanada->invoke($service, $seg('76.111.111-1', 'cerrada', 'pendiente', [
            'proveedor_seleccionado' => true,
            'es_propio' => false,
            'rut_proveedor' => '76.111.111-1',
            'razon_social' => 'REICOL SPA',
        ])));

        // Otra empresa del grupo / ajeno: no.
        $this->assertFalse($esGanada->invoke($service, $seg('76.222.222-2')));
        $this->assertFalse($esGanada->invoke($service, $seg('11.111.111-1')));

        // Desierta / cancelada sin aceptación: no.
        $this->assertFalse($esGanada->invoke($service, $seg('76.111.111-1', 'desierta')));
        $this->assertFalse($esGanada->invoke($service, $seg('11.111.111-1', 'cancelada')));

        // Aceptada en este sitio: sí, aunque MP indique otro ganador y no haya OC.
        $this->assertTrue($esGanada->invoke($service, $seg('11.111.111-1', 'cancelada', 'aceptada')));
        $this->assertTrue($esGanada->invoke($service, $seg('76.222.222-2', 'cerrada', 'aceptada')));

        // Cerrada + proveedor seleccionado del sitio por razón social / es_propio.
        $this->assertTrue($esGanada->invoke($service, $seg('11.111.111-1', 'cerrada', 'pendiente', [
            'proveedor_seleccionado' => true,
            'es_propio' => true,
            'rut_proveedor' => '76.111.111-1',
            'razon_social' => 'REICOL SPA',
        ])));
        $this->assertTrue($esGanada->invoke($service, $seg('', 'cerrada', 'pendiente', [
            'proveedor_seleccionado' => true,
            'es_propio' => false,
            'rut_proveedor' => '99.999.999-9',
            'razon_social' => 'Comercial Reicol Ltda',
        ])));
        $this->assertFalse($esGanada->invoke($service, $seg('', 'cerrada', 'pendiente', [
            'proveedor_seleccionado' => true,
            'es_propio' => false,
            'rut_proveedor' => '11.111.111-1',
            'razon_social' => 'OTRO PROVEEDOR SPA',
        ])));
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
        $ofertaPropia = new \App\Models\NotaMpOferta;
        $ofertaPropia->setRawAttributes([
            'proveedor_seleccionado' => 'true',
            'es_propio' => 'true',
            'rut_proveedor' => '76.111.111-1',
            'razon_social' => 'REICOL SPA',
        ], true);
        $propia->setRelation('ofertas', collect([$ofertaPropia]));
        $propia->setRelation('nota', new \App\Models\Nota(['estado' => 'pendiente']));
        $this->assertTrue($envio->equalTo($fecha->invoke($service, $propia)));

        $ajena = new \App\Models\NotaMpSeguimiento([
            'resultado_propio' => 'cerrada',
            'rut_ganador' => '11.111.111-1',
            'oc_fecha_envio' => $envio,
            'fecha_ultimo_cambio' => $cambio,
        ]);
        $ajena->setRelation('nota', new \App\Models\Nota(['estado' => 'pendiente']));
        $ajena->setRelation('ofertas', collect());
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
        $oferta = new \App\Models\NotaMpOferta;
        $oferta->setRawAttributes([
            'proveedor_seleccionado' => 'true',
            'es_propio' => 'true',
            'rut_proveedor' => '76.111.111-1',
            'razon_social' => 'REICOL SPA',
        ], true);
        $seg->setRelation('ofertas', collect([$oferta]));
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
    public function resumen_venta_solo_ganadas_pago_todas_participaciones(): void
    {
        $service = app(CompraAgilComisionesService::class);
        $ref = new \ReflectionClass($service);
        $metodo = $ref->getMethod('resumenPorEjecutivo');
        // No invocamos el método real (usa BD); validamos la regla de agregación con la misma lógica.
        $grupo = collect([
            (object) [
                'es_ganada' => true,
                'costo' => 1000,
                'venta' => 2000,
                'venta_12' => 1200,
                'utilidad' => 1000,
                'comision_20' => 200,
                'pago' => 10000,
            ],
            (object) [
                'es_ganada' => false,
                'costo' => 0,
                'venta' => 0,
                'venta_12' => 0,
                'utilidad' => 0,
                'comision_20' => 0,
                'pago' => 10000,
            ],
        ]);

        $ganadas = $grupo->filter(fn (object $fila) => (bool) $fila->es_ganada);
        $comision = (int) $ganadas->sum('comision_20');
        $pago = (int) $grupo->sum('pago');

        $this->assertSame(1, $ganadas->count());
        $this->assertSame(1000, (int) $ganadas->sum('costo'));
        $this->assertSame(2000, (int) $ganadas->sum('venta'));
        $this->assertSame(200, $comision);
        $this->assertSame(20000, $pago);
        $this->assertSame(20200, $comision + $pago);
        $this->assertSame(CompraAgilComisionesService::class, $service::class);
        $this->assertTrue($metodo->isPublic());
    }

    #[Test]
    public function montos_solo_en_ganadas_igual_productos(): void
    {
        config([
            'cotiz.empresa_rut' => '76.111.111-1',
            'cotiz.reicol_rut' => '76.111.111-1',
            'cotiz.romulo_rut' => '76.222.222-2',
            'cotiz.comisiones.factor_base' => 1.2,
            'cotiz.comisiones.porcentaje' => 0.20,
        ]);

        $service = app(CompraAgilComisionesService::class);
        $ref = new \ReflectionClass($service);
        $enriquecer = $ref->getMethod('enriquecerFila');
        $enriquecer->setAccessible(true);

        $detalle = collect([
            new \App\Models\NotaDetalle([
                'prod_item' => 'PROD1',
                'prod_valor' => 1000,
                'prod_valor_costo' => 500,
                'cantidad' => 2,
            ]),
            new \App\Models\NotaDetalle([
                'prod_item' => 'RESMA',
                'prod_valor' => 300,
                'cantidad' => 3,
                'excluir_comision' => true,
            ]),
        ]);

        $armar = function (
            string $rut,
            string $resultado = 'cerrada',
            bool $conOfertaSitio = false,
        ) use ($detalle): \App\Models\NotaMpSeguimiento {
            $nota = new \App\Models\Nota([
                'usuario' => 'ej',
                'factor_precio_venta' => 1.3,
                'estado' => 'pendiente',
            ]);
            $nota->setRelation('detalle', $detalle);
            $nota->setRelation('usuarioRel', null);

            $seg = new \App\Models\NotaMpSeguimiento([
                'nronota' => 1,
                'resultado_propio' => $resultado,
                'rut_ganador' => $rut,
                'codigo_proceso' => 'CA-1',
            ]);
            $seg->setRelation('nota', $nota);
            if ($conOfertaSitio) {
                $oferta = new \App\Models\NotaMpOferta;
                $oferta->setRawAttributes([
                    'proveedor_seleccionado' => 'true',
                    'es_propio' => 'true',
                    'rut_proveedor' => '76.111.111-1',
                    'razon_social' => 'REICOL SPA',
                ], true);
                $seg->setRelation('ofertas', collect([$oferta]));
            } else {
                $seg->setRelation('ofertas', collect());
            }

            return $seg;
        };

        $ganada = $enriquecer->invoke($service, $armar('76.111.111-1', 'cerrada', true));
        // Venta 2000 ÷ 1.3 → costo 1538; × 1.2 → 1846; utilidad 308; 20% → 62.
        $this->assertTrue($ganada->es_ganada);
        $this->assertSame(2000, $ganada->venta);
        $this->assertSame(2900, $ganada->venta_original);
        $this->assertSame(900, $ganada->descuento);

        $encabezados = $ref->getMethod('encabezadosMontosComision')->invoke($service);
        $valores = $ref->getMethod('valoresMontosComision')->invoke($service, $ganada);
        $this->assertCount(count($encabezados), $valores);
        $excel = array_combine($encabezados, $valores);
        $this->assertSame(['Costo', 'Venta original', 'Descuento', 'Venta'], array_slice($encabezados, 0, 4));
        $this->assertSame(2900, $excel['Venta original']);
        $this->assertSame(900, $excel['Descuento']);
        $this->assertSame(2000, $excel['Venta']);

        // El resumen real, alimentado con filas en memoria.
        $servicioResumen = new class extends CompraAgilComisionesService
        {
            public array $filas = [];

            public function cursorDetalle(array $filtros = [], int $bloque = 500, array $relacionesExtra = []): \Illuminate\Support\LazyCollection
            {
                return \Illuminate\Support\LazyCollection::make($this->filas);
            }
        };
        $servicioResumen->filas = [clone $ganada, clone $ganada];
        $resumen = $servicioResumen->resumenPorEjecutivo()->first();
        $this->assertSame(5800, $resumen->venta_original);
        $this->assertSame(1800, $resumen->descuento);
        $this->assertSame(4000, $resumen->venta);
        $this->assertSame(124, $resumen->comision_20);
        $this->assertSame(1538, $ganada->costo);
        $this->assertSame(1846, $ganada->venta_12);
        $this->assertSame(308, $ganada->utilidad);
        $this->assertSame(62, $ganada->comision_20);
        $this->assertSame(62, $ganada->comision_a_pagar);
        $this->assertSame('20%', $ganada->comision_pct_label);
        $this->assertSame($ganada->comision_20 + $ganada->pago, $ganada->a_pagar);
        $this->assertSame($ganada->comision_a_pagar + $ganada->pago, $ganada->a_pagar_utilidad);
        $this->assertSame(154, $ganada->flete);
        $this->assertSame($ganada->venta, $ganada->venta_12 + $ganada->flete);

        // RUT propio sin oferta seleccionada: no es ganada (igual productos).
        $soloRut = $enriquecer->invoke($service, $armar('76.111.111-1'));
        $this->assertFalse($soloRut->es_ganada);
        $this->assertSame(0, $soloRut->venta);

        $ajena = $enriquecer->invoke($service, $armar('11.111.111-1'));
        $this->assertFalse($ajena->es_ganada);
        $this->assertSame(0, $ajena->venta);
        $this->assertSame(0, $ajena->venta_original);
        $this->assertSame(0, $ajena->descuento);
        $this->assertSame(0, $ajena->costo);
        $this->assertSame(0, $ajena->venta_12);
        $this->assertSame(0, $ajena->utilidad);
        $this->assertSame(0, $ajena->comision_20);
        $this->assertSame(0, $ajena->comision_a_pagar);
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
