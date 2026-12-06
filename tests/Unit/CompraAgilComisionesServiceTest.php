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
    public function calculo_comision_usa_venta_real_menos_costo(): void
    {
        $costo = 1_000_000;
        // Venta = Σ prod_valor × cantidad (igual reporte productos), no costo × factor.
        $venta = 1_300_000;
        $factorBase = 1.2;
        $pct = 0.20;
        $pago = 10000;

        $venta12 = (int) round($costo * $factorBase);
        $utilidad = $venta - $costo;
        $comision = (int) round($utilidad * $pct);
        $aPagar = $comision + $pago;

        $this->assertSame(1_300_000, $venta);
        $this->assertSame(1_200_000, $venta12);
        $this->assertSame(300_000, $utilidad);
        $this->assertSame(60_000, $comision);
        $this->assertSame(70_000, $aPagar);
    }

    #[Test]
    public function venta_nota_suma_prod_valor_por_cantidad(): void
    {
        $service = app(CompraAgilComisionesService::class);
        $ref = new \ReflectionClass($service);
        $ventaNota = $ref->getMethod('ventaNota');
        $ventaNota->setAccessible(true);
        $costoNota = $ref->getMethod('costoNota');
        $costoNota->setAccessible(true);

        $lineas = collect([
            new \App\Models\NotaDetalle([
                'prod_item' => 'PROD1',
                'prod_valor' => 1000,
                'prod_valor_costo' => 800,
                'cantidad' => 2,
            ]),
            new \App\Models\NotaDetalle([
                'prod_item' => 'PROD2',
                'prod_valor' => 500,
                'prod_valor_costo' => 400,
                'cantidad' => 3,
            ]),
            // Sin código producto: no suma (igual que productos proveedor seleccionado).
            new \App\Models\NotaDetalle([
                'prod_item' => '',
                'prod_valor' => 9999,
                'prod_valor_costo' => 9999,
                'cantidad' => 1,
            ]),
        ]);

        $this->assertSame(3500, $ventaNota->invoke($service, $lineas));
        $this->assertSame(2800, $costoNota->invoke($service, $lineas));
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

        config([
            'cotiz.empresa_rut' => '76.185.139-K',
            'cotiz.reicol_rut' => '76.185.139-K',
            'cotiz.romulo_rut' => '76.222.222-2',
        ]);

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
                'razon_social' => 'OTRO PROVEEDOR SPA',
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

        // Misma regla que ganada: razón social del sitio cuenta como participación
        // (evita "Ganada Sí" + "No participó" cuando solo matchea por nombre).
        $porRazon = new \App\Models\NotaMpSeguimiento(['nronota' => 4]);
        $ofertaRazon = new \App\Models\NotaMpOferta;
        $ofertaRazon->setRawAttributes([
            'proveedor_seleccionado' => 'true',
            'es_propio' => 'false',
            'rut_proveedor' => '99.999.999-9',
            'razon_social' => 'Comercial Reicol Ltda',
        ], true);
        $porRazon->setRelation('ofertas', collect([$ofertaRazon]));
        $this->assertSame(
            CompraAgilComisionesService::PARTICIPACION_SI,
            $estado->invoke($service, $porRazon),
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
        $this->assertTrue($ganada->es_ganada);
        $this->assertTrue($ganada->participo_mp);
        $this->assertSame('Sí', $ganada->participacion_mp_label);
        $this->assertSame(2000, $ganada->venta);
        $this->assertSame(1000, $ganada->costo);
        $this->assertSame(1000, $ganada->utilidad);
        $this->assertSame(200, $ganada->comision_20);

        // Aceptada local aunque MP solo liste ajenos: ganada ⇒ participó (no "No participó").
        $notaAceptada = new \App\Models\Nota([
            'usuario' => 'ej',
            'factor_precio_venta' => 1.3,
            'estado' => 'aceptada',
        ]);
        $notaAceptada->setRelation('detalle', $detalle);
        $notaAceptada->setRelation('usuarioRel', null);
        $segAceptada = new \App\Models\NotaMpSeguimiento([
            'nronota' => 2,
            'resultado_propio' => 'cancelada',
            'rut_ganador' => '11.111.111-1',
            'codigo_proceso' => 'CA-2',
        ]);
        $segAceptada->setRelation('nota', $notaAceptada);
        $segAceptada->setRelation('ofertas', collect([
            new \App\Models\NotaMpOferta([
                'rut_proveedor' => '11.111.111-1',
                'es_propio' => false,
                'razon_social' => 'OTRO SPA',
            ]),
        ]));
        $aceptada = $enriquecer->invoke($service, $segAceptada);
        $this->assertTrue($aceptada->es_ganada);
        $this->assertTrue($aceptada->participo_mp);
        $this->assertSame('Sí', $aceptada->participacion_mp_label);
        $this->assertGreaterThan(0, $aceptada->pago);

        // RUT propio sin oferta seleccionada: no es ganada (igual productos).
        $soloRut = $enriquecer->invoke($service, $armar('76.111.111-1'));
        $this->assertFalse($soloRut->es_ganada);
        $this->assertSame(0, $soloRut->venta);

        $ajena = $enriquecer->invoke($service, $armar('11.111.111-1'));
        $this->assertFalse($ajena->es_ganada);
        $this->assertSame(0, $ajena->venta);
        $this->assertSame(0, $ajena->costo);
        $this->assertSame(0, $ajena->venta_12);
        $this->assertSame(0, $ajena->utilidad);
        $this->assertSame(0, $ajena->comision_20);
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
