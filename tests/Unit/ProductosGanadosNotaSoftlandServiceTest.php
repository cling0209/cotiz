<?php

namespace Tests\Unit;

use App\Services\CotizacionExportService;
use App\Services\NotaDetalleService;
use App\Services\NotaMpResultadosService;
use App\Services\NotaService;
use App\Services\ProductosGanadosNotaSoftlandService;
use App\Support\SoftlandProductoImportLine;
use Tests\TestCase;

class ProductosGanadosNotaSoftlandServiceTest extends TestCase
{
    public function test_precio_unitario_aplica_factor_y_divide_por_cantidad(): void
    {
        $service = $this->makeService();

        // (1000 × 1.05) / 10 = 105
        $this->assertSame(105, $service->precioUnitario(1000, 10, 1.05));
        $this->assertNull($service->precioUnitario(1000, 0, 1.05));
        $this->assertNull($service->precioUnitario(1000, 10, 0));
    }

    public function test_periodo_usa_fecha_hasta(): void
    {
        $service = $this->makeService();

        $this->assertSame('NOV-2026', $service->periodoDesdeFiltros([
            'fecha_hasta' => '2026-11-30',
        ]));
    }

    public function test_descripcion_reemplaza_periodo(): void
    {
        config([
            'cotiz.nv_transferencia.descripcion_plantilla' => 'Compras en Romulo Vendidas en Reicol {periodo}',
        ]);

        $service = $this->makeService();

        $this->assertSame(
            'Compras en Romulo Vendidas en Reicol NOV-2026',
            $service->descripcionParaPeriodo('NOV-2026')
        );
    }

    public function test_precio_resma03_ejemplo_john(): void
    {
        $service = $this->makeService();

        // (4.217.658 × 1.05) / 1191 ≈ 3718.34 → 3718; c/IVA = round(3718 × 1.19) = 4424
        $this->assertSame(3718, $service->precioUnitario(4217658, 1191, 1.05));
        $this->assertSame(4424, (int) round(3718 * 1.19));
    }

    public function test_linea_alta_productos_softland_incluye_codigo_y_precios(): void
    {
        $linea = SoftlandProductoImportLine::build('RESMA03', 'RESMA PAPEL', 3718, 4424);
        $columnas = str_getcsv($linea, ';', '"', '\\');

        $this->assertSame('RESMA03', $columnas[0]);
        $this->assertSame('RESMA PAPEL', $columnas[1]);
        $this->assertSame('3718', $columnas[17]);
        $this->assertSame('4424', $columnas[20]);
    }

    public function test_fila_softland_transferencia_usa_config_y_popup(): void
    {
        $detalle = $this->createMock(NotaDetalleService::class);
        $export = new CotizacionExportService($detalle);

        $fila = $export->filaSoftlandDesdeDatos([
            'nota_softland' => '5229136',
            'fecha' => '30/11/2026',
            'codigo_cliente' => '76356855',
            'codigo_vendedor' => '98',
            'codigo_lista' => '01',
            'descripcion' => 'Compras en Romulo Vendidas en Reicol NOV-2026',
            'codigo_contacto' => '002',
            'nombre_cliente' => 'Comercializadora Reicol SPA',
            'codigo_producto' => '42192',
            'cantidad' => 10,
            'precio' => 105,
            'nombre_producto' => 'Producto demo',
        ]);

        $columnas = str_getcsv($fila, ';', '"', '\\');

        $this->assertCount(57, $columnas);
        $this->assertSame('5229136', $columnas[0]);
        $this->assertSame('30/11/2026', $columnas[1]);
        $this->assertSame('76356855', $columnas[5]);
        $this->assertSame('98', $columnas[6]);
        $this->assertSame('01', $columnas[8]);
        $this->assertSame('Compras en Romulo Vendidas en Reicol NOV-2026', $columnas[9]);
        $this->assertSame('002', $columnas[11]);
        $this->assertSame('Comercializadora Reicol SPA', $columnas[12]);
        $this->assertSame('42192', $columnas[35]);
        $this->assertSame('10', $columnas[37]);
        $this->assertSame('105', $columnas[38]);
        $this->assertSame('Producto demo', $columnas[52]);
    }

    private function makeService(): ProductosGanadosNotaSoftlandService
    {
        return new ProductosGanadosNotaSoftlandService(
            $this->createMock(NotaMpResultadosService::class),
            new CotizacionExportService($this->createMock(NotaDetalleService::class)),
            $this->createMock(NotaService::class),
        );
    }
}
