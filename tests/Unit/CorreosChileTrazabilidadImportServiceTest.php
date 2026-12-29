<?php

namespace Tests\Unit;

use App\Services\CorreosChileTrazabilidadImportService;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class CorreosChileTrazabilidadImportServiceTest extends TestCase
{
    public function test_extrae_oc_con_prefijo_y_espacios(): void
    {
        $svc = new CorreosChileTrazabilidadImportService;

        $this->assertSame('2322-1139-AG26', $svc->extraerOc('2322-1139-AG26'));
        $this->assertSame('22324-1892-AG26', $svc->extraerOc('OC  22324-1892-AG26'));
        $this->assertSame('4709-22-AG26', $svc->extraerOc('oc 4709-22-AG26'));
        $this->assertNull($svc->extraerOc('sin codigo'));
    }

    public function test_mapea_estados_correos(): void
    {
        $svc = new CorreosChileTrazabilidadImportService;

        $this->assertSame('ENTREGADO', $svc->estadoCotiz('(ENT) EFECTUADA (ENTREGADA)'));
        $this->assertSame('EN TRANSITO', $svc->estadoCotiz('(CRR) EN REPARTO EN CRR'));
        $this->assertSame('EN TRANSITO', $svc->estadoCotiz('(PTE) PENDIENTE'));
        $this->assertSame('EN TRANSITO', $svc->estadoCotiz('(WEB) WEB MANUAL'));
        $this->assertNull($svc->estadoCotiz('(INC) INCOMPLETA'));
    }

    public function test_extrae_factura_guia_desde_observaciones(): void
    {
        $svc = new CorreosChileTrazabilidadImportService;

        $this->assertSame('', $svc->extraerFacturaGuia('-'));
        $this->assertSame('', $svc->extraerFacturaGuia(''));
        $this->assertSame('', $svc->extraerFacturaGuia('Entregar en bodega'));
        $this->assertSame('G-1125', $svc->extraerFacturaGuia('G-1125'));
        $this->assertSame('G-1125', $svc->extraerFacturaGuia('Guía G-1125'));
        $this->assertSame('12441', $svc->extraerFacturaGuia('12441'));
        $this->assertSame('FA 4455', $svc->extraerFacturaGuia('Factura FA 4455'));
        $this->assertSame('G-953-F:13512', $svc->extraerFacturaGuia('G-953-F:13512'));
    }

    public function test_agrupa_filas_duplicadas_y_varios_envios(): void
    {
        $svc = new CorreosChileTrazabilidadImportService;
        $path = $this->crearExcel([
            ['OC 1126922-2105-AG26', '21-12-2026 00:00:00', '770003998084', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-21T21:01:46.000Z', '22-12-2026 09:44:00', '', 16, 'VALLENAR'],
            ['OC 1126922-2105-AG26', '21-12-2026 00:00:00', '770003998084', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-21T21:01:46.000Z', '22-12-2026 09:44:00', '', 16, 'VALLENAR'],
            ['OC 2926-282-AG26', '11-12-2026 00:00:00', '770003723722', '(WEB) WEB MANUAL', '', '', '', 10, 'FUTRONO'],
            ['OC 2926-282-AG26', '14-12-2026 00:00:00', '770003726611', '(ENT) EFECTUADA (ENTREGADA)', '2026-12-14T22:19:51.000Z', '15-12-2026 10:53:41', '', 10, 'FUTRONO'],
        ]);

        $filas = $svc->parseSpreadsheet($path);
        $this->assertCount(4, $filas);

        $grupos = $svc->agruparPorOc($filas);
        $this->assertCount(2, $grupos);

        $porOc = [];
        foreach ($grupos as $grupo) {
            $porOc[$grupo['oc']] = $grupo;
        }

        $this->assertSame('770003998084', $porOc['1126922-2105-AG26']['orden_envio']);
        $this->assertSame('ENTREGADO', $porOc['1126922-2105-AG26']['estado_entrega']);
        $this->assertSame('2026-12-22', $porOc['1126922-2105-AG26']['fecha_entrega_real']);

        $this->assertTrue($porOc['2926-282-AG26']['varios_envios']);
        $this->assertSame('770003726611 / 770003723722', $porOc['2926-282-AG26']['orden_envio']);
        $this->assertSame('ENTREGADO', $porOc['2926-282-AG26']['estado_entrega']);
        $this->assertSame('2026-12-15', $porOc['2926-282-AG26']['fecha_entrega_real']);
        $this->assertSame('VALLENAR', $porOc['1126922-2105-AG26']['comuna']);
        $this->assertSame('FUTRONO', $porOc['2926-282-AG26']['comuna']);

        @unlink($path);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string, 7: int, 8?: string}>  $filas
     */
    private function crearExcel(array $filas): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Data');
        $sheet->fromArray([
            'Referencia Cliente',
            'Fecha Expedicion',
            'Numero envío',
            'Estado',
            'Observaciones',
            'Fecha Salida',
            'Fecha llegada',
            'Fecha objetivo',
            'Fecha entrega',
            'Nombre origen',
            'Direccion origen',
            'Codigo postal origen',
            'Comuna',
            'Nombre destino',
            'Direccion destino',
            'Codigo postal destino',
            'Comuna destino',
            'Telefono Destinatario',
            'Num_bultos',
        ], null, 'A1');

        $row = 2;
        foreach ($filas as $fila) {
            $sheet->fromArray([
                $fila[0],
                $fila[1],
                $fila[2],
                $fila[3],
                '-',
                $fila[4],
                $fila[5],
                '',
                $fila[6],
                'COMERCIALIZADORA ROMULO LTDA',
                '',
                '',
                'LAMPA',
                '',
                '',
                '',
                $fila[8] ?? '',
                '',
                $fila[7],
            ], null, 'A'.$row);
            $row++;
        }

        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'trazabilidad_test_'.uniqid('', true).'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }
}
