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
            ->assertSee('Ningún archivo seleccionado')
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

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: int}>  $filas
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
                $fila[0], $fila[1], $fila[2], $fila[3], '-',
                $fila[4], $fila[5], '', '', 'COMERCIALIZADORA ROMULO LTDA',
                '', '', 'LAMPA', '', '', '', '', '', $fila[6],
            ], null, 'A'.$row);
            $row++;
        }

        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'trazabilidad_feat_'.uniqid('', true).'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return new UploadedFile($path, 'Reporte-Trazabilidad.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }
}
