<?php

namespace Tests\Feature;

use App\Models\Nota;
use App\Models\NotaDespacho;
use App\Models\NotaMpSeguimiento;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class CorreosChileTrazabilidadTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $ejecutivo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'username' => 'admintraz',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);
        $this->ejecutivo = User::factory()->create([
            'username' => 'ejetraz',
            'perfil' => User::PERFIL_EJECUTIVO,
        ]);
    }

    public function test_ejecutivo_no_puede_entrar(): void
    {
        $this->actingAs($this->ejecutivo)
            ->get(route('admin.cotizaciones.trazabilidad-correos.index'))
            ->assertForbidden();
    }

    public function test_admin_ve_formulario(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.cotizaciones.trazabilidad-correos.index'))
            ->assertOk()
            ->assertSee('Cargar trazabilidad Correos')
            ->assertSee('Previsualizar')
            ->assertSee('Seleccionar archivo')
            ->assertSee('Ning&uacute;n archivo seleccionado', false)
            ->assertDontSee('Choose File')
            ->assertDontSee('No file chosen');
    }

    public function test_previsualizar_y_confirmar_actualiza_despacho_por_oc(): void
    {
        Nota::query()->create([
            'nronota' => 18001,
            'descripcion' => 'Nota trazabilidad',
            'fecha' => now()->toDateString(),
            'usuario' => 'admintraz',
            'empresa' => 'MUNICIPALIDAD DE VALLENAR',
            'encargado' => '18001-1-COT26',
            'enviadoapi' => 0,
            'estado' => 'aceptada',
            'ocompra' => '2322-1139-AG26',
            'factor_precio_venta' => 1.22,
        ]);

        Nota::query()->create([
            'nronota' => 18002,
            'descripcion' => 'Nota OC desde MP',
            'fecha' => now()->toDateString(),
            'usuario' => 'admintraz',
            'empresa' => 'MUNICIPALIDAD DE FUTRONO',
            'encargado' => '18002-1-COT26',
            'enviadoapi' => 0,
            'estado' => 'aceptada',
            'ocompra' => '',
            'factor_precio_venta' => 1.22,
        ]);
        NotaMpSeguimiento::query()->create([
            'nronota' => 18002,
            'codigo_proceso' => '18002-1-COT26',
            'ocompra_mp' => '2909-848-AG26',
            'resultado_propio' => 'cerrada',
            'finalizado' => true,
        ]);

        $archivo = $this->excelSubido([
            ['OC 2322-1139-AG26', '23-12-2026 00:00:00', '770004087688', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-23T18:00:00.000Z', '24-12-2026 09:10:00', 17],
            ['OC 2322-1139-AG26', '23-12-2026 00:00:00', '770004087688', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-23T18:00:00.000Z', '24-12-2026 09:10:00', 17],
            ['2909-848-AG26', '23-12-2026 00:00:00', '770004087687', '(WEB) WEB MANUAL', '', '', 33],
            ['OC 9999-1-AG26', '23-12-2026 00:00:00', '770000000001', '(PTE) PENDIENTE', '', '', 1],
        ]);

        $preview = $this->actingAs($this->admin)->post(
            route('admin.cotizaciones.trazabilidad-correos.previsualizar'),
            ['archivo' => $archivo],
        );

        $preview->assertOk()
            ->assertSee('Previsualización')
            ->assertSee('2322-1139-AG26')
            ->assertSee('#18001')
            ->assertSee('2909-848-AG26')
            ->assertSee('#18002')
            ->assertSee('9999-1-AG26')
            ->assertSee('Confirmar carga');

        preg_match('/name="previewToken" value="([^"]+)"/', $preview->getContent(), $tokenMatch);
        $this->assertNotEmpty($tokenMatch[1] ?? null);

        $this->actingAs($this->admin)->post(
            route('admin.cotizaciones.trazabilidad-correos.confirmar'),
            ['previewToken' => $tokenMatch[1]],
        )->assertRedirect(route('admin.cotizaciones.trazabilidad-correos.index'));

        $despacho1 = NotaDespacho::query()->find(18001);
        $this->assertNotNull($despacho1);
        $this->assertSame('770004087688', $despacho1->orden_envio);
        $this->assertSame('ENTREGADO', $despacho1->estado_entrega);
        $this->assertSame(17, $despacho1->bultos);
        $this->assertSame('2026-12-23', $despacho1->fecha_salida?->format('Y-m-d'));
        $this->assertSame('2026-12-24', $despacho1->fecha_entrega_real?->format('Y-m-d'));

        $despacho2 = NotaDespacho::query()->find(18002);
        $this->assertNotNull($despacho2);
        $this->assertSame('770004087687', $despacho2->orden_envio);
        $this->assertSame('EN TRANSITO', $despacho2->estado_entrega);
        $this->assertSame(33, $despacho2->bultos);
        $this->assertNull($despacho2->fecha_entrega_real);

        $this->assertNull(NotaDespacho::query()->find(18003));
    }

    public function test_recarga_no_pisa_despachos_ya_cargados_y_solo_avanza_a_entregado(): void
    {
        foreach ([18101 => '1111-1-AG26', 18102 => '2222-2-AG26', 18103 => '3333-3-AG26'] as $nro => $oc) {
            Nota::query()->create([
                'nronota' => $nro,
                'descripcion' => 'Nota '.$nro,
                'fecha' => now()->toDateString(),
                'usuario' => 'admintraz',
                'empresa' => 'MUNICIPALIDAD',
                'encargado' => $nro.'-1-COT26',
                'enviadoapi' => 0,
                'estado' => 'aceptada',
                'ocompra' => $oc,
                'factor_precio_venta' => 1.22,
            ]);
        }

        NotaDespacho::query()->create([
            'nronota' => 18101,
            'orden_envio' => 'MANUAL-1',
            'fecha_salida' => '2026-12-10',
            'bultos' => 5,
            'estado_entrega' => 'EN TRANSITO',
        ]);
        NotaDespacho::query()->create([
            'nronota' => 18102,
            'orden_envio' => 'MANUAL-2',
            'fecha_salida' => '2026-12-11',
            'bultos' => 2,
            'estado_entrega' => 'ENTREGADO',
            'fecha_entrega_real' => '2026-12-12',
        ]);
        NotaDespacho::query()->create([
            'nronota' => 18103,
            'orden_envio' => 'MANUAL-3',
            'fecha_salida' => '2026-12-13',
            'bultos' => 1,
            'estado_entrega' => 'DEVOLUCION',
        ]);

        $archivo = $this->excelSubido([
            ['OC 1111-1-AG26', '23-12-2026 00:00:00', '770000000011', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-23T18:00:00.000Z', '24-12-2026 09:10:00', 9],
            ['OC 2222-2-AG26', '23-12-2026 00:00:00', '770000000022', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-23T18:00:00.000Z', '24-12-2026 09:10:00', 9],
            ['OC 3333-3-AG26', '23-12-2026 00:00:00', '770000000033', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-23T18:00:00.000Z', '24-12-2026 09:10:00', 9],
        ]);

        $preview = $this->actingAs($this->admin)->post(
            route('admin.cotizaciones.trazabilidad-correos.previsualizar'),
            ['archivo' => $archivo],
        );
        $preview->assertOk()
            ->assertSee('MANUAL-1')
            ->assertSee('Ya cargado; solo se completa: estado, fecha entrega.')
            ->assertSee('Ya cargado; no se modifica.');

        preg_match('/name="previewToken" value="([^"]+)"/', $preview->getContent(), $tokenMatch);

        $this->actingAs($this->admin)->post(
            route('admin.cotizaciones.trazabilidad-correos.confirmar'),
            ['previewToken' => $tokenMatch[1]],
        )->assertSessionHas('success', 'Trazabilidad cargada. Se actualizaron 1 cotizaciones. 2 ya estaban cargadas y no se modificaron.');

        $d1 = NotaDespacho::query()->find(18101);
        $this->assertSame('MANUAL-1', $d1->orden_envio);
        $this->assertSame('2026-12-10', $d1->fecha_salida?->format('Y-m-d'));
        $this->assertSame(5, $d1->bultos);
        $this->assertSame('ENTREGADO', $d1->estado_entrega);
        $this->assertSame('2026-12-24', $d1->fecha_entrega_real?->format('Y-m-d'));

        $d2 = NotaDespacho::query()->find(18102);
        $this->assertSame('MANUAL-2', $d2->orden_envio);
        $this->assertSame('2026-12-12', $d2->fecha_entrega_real?->format('Y-m-d'));
        $this->assertSame(2, $d2->bultos);

        $d3 = NotaDespacho::query()->find(18103);
        $this->assertSame('MANUAL-3', $d3->orden_envio);
        $this->assertSame('DEVOLUCION', $d3->estado_entrega);
        $this->assertNull($d3->fecha_entrega_real);
    }

    public function test_completa_comuna_vacia_desde_comuna_destino_y_no_pisa_la_existente(): void
    {
        Nota::query()->create([
            'nronota' => 18201,
            'descripcion' => 'Nota sin comuna',
            'fecha' => now()->toDateString(),
            'usuario' => 'admintraz',
            'empresa' => 'MUNICIPALIDAD DE VALLENAR',
            'encargado' => '18201-1-COT26',
            'enviadoapi' => 0,
            'estado' => 'aceptada',
            'ocompra' => '1820-1-AG26',
            'comuna' => '',
            'factor_precio_venta' => 1.22,
        ]);
        Nota::query()->create([
            'nronota' => 18202,
            'descripcion' => 'Nota con comuna',
            'fecha' => now()->toDateString(),
            'usuario' => 'admintraz',
            'empresa' => 'MUNICIPALIDAD DE FUTRONO',
            'encargado' => '18202-1-COT26',
            'enviadoapi' => 0,
            'estado' => 'aceptada',
            'ocompra' => '1820-2-AG26',
            'comuna' => 'FUTRONO',
            'factor_precio_venta' => 1.22,
        ]);
        NotaDespacho::query()->create([
            'nronota' => 18202,
            'orden_envio' => 'MANUAL-COMUNA',
            'fecha_salida' => '2026-12-11',
            'bultos' => 2,
            'estado_entrega' => 'ENTREGADO',
            'fecha_entrega_real' => '2026-12-12',
        ]);
        Nota::query()->create([
            'nronota' => 18203,
            'descripcion' => 'Nota despacho cargado sin comuna',
            'fecha' => now()->toDateString(),
            'usuario' => 'admintraz',
            'empresa' => 'MUNICIPALIDAD DE CASTRO',
            'encargado' => '18203-1-COT26',
            'enviadoapi' => 0,
            'estado' => 'aceptada',
            'ocompra' => '1820-3-AG26',
            'comuna' => '',
            'factor_precio_venta' => 1.22,
        ]);
        NotaDespacho::query()->create([
            'nronota' => 18203,
            'orden_envio' => 'MANUAL-SIN-COMUNA',
            'fecha_salida' => '2026-12-11',
            'bultos' => 3,
            'estado_entrega' => 'ENTREGADO',
            'fecha_entrega_real' => '2026-12-12',
        ]);

        $archivo = $this->excelSubido([
            ['OC 1820-1-AG26', '23-12-2026 00:00:00', '770000000201', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-23T18:00:00.000Z', '24-12-2026 09:10:00', 4, 'VALLENAR'],
            ['OC 1820-2-AG26', '23-12-2026 00:00:00', '770000000202', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-23T18:00:00.000Z', '24-12-2026 09:10:00', 4, 'VALDIVIA'],
            ['OC 1820-3-AG26', '23-12-2026 00:00:00', '770000000203', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-23T18:00:00.000Z', '24-12-2026 09:10:00', 4, 'CASTRO'],
        ]);

        $preview = $this->actingAs($this->admin)->post(
            route('admin.cotizaciones.trazabilidad-correos.previsualizar'),
            ['archivo' => $archivo],
        );
        $preview->assertOk()
            ->assertSee('VALLENAR')
            ->assertSee('CASTRO')
            ->assertSee('Despacho nuevo.')
            ->assertSee('Ya cargado; solo se completa: comuna.')
            ->assertSee('Ya cargado; no se modifica.')
            ->assertSee('Nota: FUTRONO');

        preg_match('/name="previewToken" value="([^"]+)"/', $preview->getContent(), $tokenMatch);

        $this->actingAs($this->admin)->post(
            route('admin.cotizaciones.trazabilidad-correos.confirmar'),
            ['previewToken' => $tokenMatch[1]],
        )->assertRedirect(route('admin.cotizaciones.trazabilidad-correos.index'));

        $this->assertSame('VALLENAR', Nota::query()->find(18201)?->comuna);
        $this->assertSame('FUTRONO', Nota::query()->find(18202)?->comuna);
        $this->assertSame('CASTRO', Nota::query()->find(18203)?->comuna);
        $this->assertSame('MANUAL-COMUNA', NotaDespacho::query()->find(18202)?->orden_envio);
        $this->assertSame('MANUAL-SIN-COMUNA', NotaDespacho::query()->find(18203)?->orden_envio);
    }

    public function test_completa_factura_guia_desde_observaciones_si_la_nota_no_la_tiene(): void
    {
        Nota::query()->create([
            'nronota' => 18301,
            'descripcion' => 'Nota sin factura',
            'fecha' => now()->toDateString(),
            'usuario' => 'admintraz',
            'empresa' => 'MUNICIPALIDAD',
            'encargado' => '18301-1-COT26',
            'enviadoapi' => 0,
            'estado' => 'aceptada',
            'ocompra' => '1830-1-AG26',
            'factor_precio_venta' => 1.22,
        ]);
        Nota::query()->create([
            'nronota' => 18302,
            'descripcion' => 'Nota con factura',
            'fecha' => now()->toDateString(),
            'usuario' => 'admintraz',
            'empresa' => 'MUNICIPALIDAD',
            'encargado' => '18302-1-COT26',
            'enviadoapi' => 0,
            'estado' => 'aceptada',
            'ocompra' => '1830-2-AG26',
            'factor_precio_venta' => 1.22,
        ]);
        NotaDespacho::query()->create([
            'nronota' => 18302,
            'orden_envio' => 'MANUAL-FA',
            'factura_guia' => 'G-999',
            'fecha_salida' => '2026-12-11',
            'bultos' => 2,
            'estado_entrega' => 'ENTREGADO',
            'fecha_entrega_real' => '2026-12-12',
        ]);
        Nota::query()->create([
            'nronota' => 18303,
            'descripcion' => 'Nota despacho sin factura',
            'fecha' => now()->toDateString(),
            'usuario' => 'admintraz',
            'empresa' => 'MUNICIPALIDAD',
            'encargado' => '18303-1-COT26',
            'enviadoapi' => 0,
            'estado' => 'aceptada',
            'ocompra' => '1830-3-AG26',
            'factor_precio_venta' => 1.22,
        ]);
        NotaDespacho::query()->create([
            'nronota' => 18303,
            'orden_envio' => 'MANUAL-SIN-FA',
            'fecha_salida' => '2026-12-11',
            'bultos' => 3,
            'estado_entrega' => 'ENTREGADO',
            'fecha_entrega_real' => '2026-12-12',
        ]);

        $archivo = $this->excelSubido([
            ['OC 1830-1-AG26', '23-12-2026 00:00:00', '770000000301', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-23T18:00:00.000Z', '24-12-2026 09:10:00', 4, '', 'G-1125'],
            ['OC 1830-2-AG26', '23-12-2026 00:00:00', '770000000302', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-23T18:00:00.000Z', '24-12-2026 09:10:00', 4, '', 'G-1125'],
            ['OC 1830-3-AG26', '23-12-2026 00:00:00', '770000000303', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-23T18:00:00.000Z', '24-12-2026 09:10:00', 4, '', 'Guía G-7788'],
        ]);

        $preview = $this->actingAs($this->admin)->post(
            route('admin.cotizaciones.trazabilidad-correos.previsualizar'),
            ['archivo' => $archivo],
        );
        $preview->assertOk()
            ->assertSee('G-1125')
            ->assertSee('G-7788')
            ->assertSee('Ya cargado; solo se completa: factura/guia.')
            ->assertSee('Ya cargado; no se modifica.')
            ->assertSee('Nota: G-999');

        preg_match('/name="previewToken" value="([^"]+)"/', $preview->getContent(), $tokenMatch);

        $this->actingAs($this->admin)->post(
            route('admin.cotizaciones.trazabilidad-correos.confirmar'),
            ['previewToken' => $tokenMatch[1]],
        )->assertRedirect(route('admin.cotizaciones.trazabilidad-correos.index'));

        $this->assertSame('G-1125', NotaDespacho::query()->find(18301)?->factura_guia);
        $this->assertSame('G-999', NotaDespacho::query()->find(18302)?->factura_guia);
        $this->assertSame('G-7788', NotaDespacho::query()->find(18303)?->factura_guia);
        $this->assertSame('MANUAL-FA', NotaDespacho::query()->find(18302)?->orden_envio);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: int, 7?: string, 8?: string}>  $filas
     */
    private function excelSubido(array $filas): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Data');
        $sheet->fromArray([
            'Referencia Cliente', 'Fecha Expedicion', 'Numero envío', 'Estado', 'Observaciones',
            'Fecha Salida', 'Fecha llegada', 'Fecha objetivo', 'Fecha entrega', 'Nombre origen',
            'Direccion origen', 'Codigo postal origen', 'Comuna', 'Nombre destino', 'Direccion destino',
            'Codigo postal destino', 'Comuna destino', 'Telefono Destinatario', 'Num_bultos',
        ], null, 'A1');

        $row = 2;
        foreach ($filas as $fila) {
            $sheet->fromArray([
                $fila[0], $fila[1], $fila[2], $fila[3], $fila[8] ?? '-',
                $fila[4], $fila[5], '', '', 'COMERCIALIZADORA ROMULO LTDA',
                '', '', 'LAMPA', '', '', '', $fila[7] ?? '', '', $fila[6],
            ], null, 'A'.$row);
            $row++;
        }

        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'trazabilidad_feat_'.uniqid('', true).'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return new UploadedFile($path, 'Reporte-Trazabilidad.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }
}
