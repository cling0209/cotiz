<?php

namespace Tests\Feature;

use App\Models\Maeprod;
use App\Models\Nota;
use App\Models\OportunidadEncontrada;
use App\Models\User;
use App\Services\CompraAgilApiService;
use App\Services\CompraAgilPayloadMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class CompraAgilApiTest extends TestCase
{
    use RefreshDatabase;

    private User $ejecutivo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        config([
            'app.url' => 'http://localhost',
            'cotiz.sistema' => 'Cotiz',
            'cotiz.mercadopublico.ticket' => 'test-ticket',
            'cotiz.api_nota.consulta_nro_cotizacion' => '',
        ]);

        $this->ejecutivo = User::factory()->create([
            'username' => 'ejecapi',
            'perfil' => User::PERFIL_EJECUTIVO,
        ]);
    }

    public function test_mapper_convierte_detalle_api(): void
    {
        $mapper = app(CompraAgilPayloadMapper::class);
        $datos = $mapper->fromDetalle([
            'codigo' => '1161-172-COT26',
            'nombre' => 'Compra prueba',
            'institucion' => [
                'organismo_comprador' => 'Hospital Test',
                'rut' => '61.303.000-7',
            ],
            'productos_solicitados' => [
                [
                    'codigo_producto' => '31237835',
                    'nombre' => 'Limpiador',
                    'cantidad' => 10,
                    'unidad_medida' => 'EA',
                ],
            ],
        ]);

        $this->assertSame('1161-172-COT26', $datos['cabecera']['codigo_cotizacion']);
        $this->assertSame('Hospital Test', $datos['cabecera']['empresa']);
        $this->assertCount(1, $datos['lineas']);
        $this->assertSame('31237835', $datos['lineas'][0]['id_agile']);
        $this->assertSame(10, $datos['lineas'][0]['cantidad']);
    }

    public function test_buscar_api_requiere_ticket_configurado(): void
    {
        config(['cotiz.mercadopublico.ticket' => '']);

        $nota = $this->crearNota();

        $this->actingAs($this->ejecutivo)
            ->getJson(route('admin.cotizaciones.compra-agil-api.buscar', [
                'nronota' => $nota->nronota,
                'modo' => 'texto',
                'q' => 'papel',
                'region' => 13,
            ]))
            ->assertStatus(503);
    }

    public function test_buscar_texto_requiere_region(): void
    {
        config(['cotiz.mercadopublico.regiones' => [13]]);

        $nota = $this->crearNota();

        $this->actingAs($this->ejecutivo)
            ->getJson(route('admin.cotizaciones.compra-agil-api.buscar', [
                'nronota' => $nota->nronota,
                'modo' => 'texto',
                'q' => 'papel',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['region']);
    }

    public function test_buscar_texto_por_region(): void
    {
        config(['cotiz.mercadopublico.regiones' => [13]]);

        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil*' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'items' => [[
                        'codigo' => '1161-172-COT26',
                        'nombre' => 'Compra papel',
                        'institucion' => ['organismo_comprador' => 'Hospital', 'rut' => '61.303.000-7', 'region' => 13],
                        'montos' => ['monto_disponible_clp' => 100000, 'moneda' => 'CLP'],
                        'fechas' => ['fecha_publicacion' => '2026-06-01T12:00:00Z'],
                        'estado' => ['codigo' => 'publicada', 'nombre' => 'Publicada'],
                        'resumen' => ['cantidad_productos' => 1],
                    ]],
                    'paginacion' => ['total_resultados' => 1, 'numero_pagina' => 1, 'total_paginas' => 1],
                ],
                'errors' => null,
            ]),
        ]);

        $nota = $this->crearNota();

        $this->actingAs($this->ejecutivo)
            ->getJson(route('admin.cotizaciones.compra-agil-api.buscar', [
                'nronota' => $nota->nronota,
                'modo' => 'texto',
                'q' => 'papel',
                'region' => 13,
            ]))
            ->assertOk()
            ->assertJsonPath('items.0.codigo', '1161-172-COT26');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'region=13')
                && str_contains($request->url(), 'q=papel');
        });
    }

    public function test_preview_codigo_api(): void
    {
        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/1161-172-COT26' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '1161-172-COT26',
                    'nombre' => 'Compra prueba',
                    'institucion' => ['organismo_comprador' => 'Hospital', 'rut' => '61.303.000-7'],
                    'productos_solicitados' => [
                        ['codigo_producto' => '99', 'nombre' => 'Item', 'cantidad' => 2],
                    ],
                ],
                'errors' => null,
            ]),
        ]);

        Maeprod::query()->create([
            'prod_item' => 'P001',
            'prod_nombre' => 'Item catálogo',
            'prod_valor' => 1000,
            'prod_valor_costo' => 800,
            'prod_familia' => 'ASEO',
        ]);

        $nota = $this->crearNota(['encargado' => '']);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.preview', $nota->nronota), [
                'codigo' => '1161-172-COT26',
            ])
            ->assertOk()
            ->assertJsonPath('cabecera.codigo_cotizacion', '1161-172-COT26')
            ->assertJsonPath('resumen.total', 1);
    }

    public function test_preview_codigo_api_en_lotes_consulta_detalle_una_sola_vez(): void
    {
        Http::fake([
            'api2.mercadopublico.cl/v2/compra-agil/1161-172-COT26' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '1161-172-COT26',
                    'nombre' => 'Compra prueba',
                    'institucion' => ['organismo_comprador' => 'Hospital', 'rut' => '61.303.000-7'],
                    'productos_solicitados' => [
                        ['codigo_producto' => '1', 'nombre' => 'Item 1', 'cantidad' => 1],
                        ['codigo_producto' => '2', 'nombre' => 'Item 2', 'cantidad' => 1],
                    ],
                ],
                'errors' => null,
            ]),
        ]);

        $nota = $this->crearNota(['encargado' => '']);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.preview', $nota->nronota), [
                'codigo' => '1161-172-COT26',
                'desde' => 0,
                'hasta' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('total', 2);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.preview', $nota->nronota), [
                'codigo' => '1161-172-COT26',
                'desde' => 1,
                'hasta' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('completado', true);

        Http::assertSentCount(1);
    }

    public function test_preview_codigo_rechaza_duplicado_local_sin_llamar_api_mp(): void
    {
        Http::fake([
            'api2.mercadopublico.cl/*' => Http::response(['success' => 'OK'], 200),
        ]);

        Nota::query()->create([
            'nronota' => 300,
            'descripcion' => 'Cotización existente',
            'fecha' => now()->toDateString(),
            'usuario' => 'ejecapi',
            'empresa' => '',
            'encargado' => '1161-172-COT26',
            'nota_softland' => 30000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        $nota = $this->crearNota(['encargado' => '']);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.preview', $nota->nronota), [
                'codigo' => '1161-172-COT26',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', fn ($msg) => str_contains($msg, '1161-172-COT26'));

        Http::assertNothingSent();
    }

    public function test_preview_codigo_no_consulta_par_si_duplicado_alli(): void
    {
        config([
            'app.url' => 'https://cotiza.romulo.cl',
            'cotiz.sistema' => 'Romulo',
            'cotiz.mercadopublico.ticket' => 'test-ticket',
            'cotiz.api_nota.consulta_nro_cotizacion' => 'https://cotiza.reicol.cl/api/v1/nota-consulta',
            'cotiz.api_nota.user' => 'api_user',
            'cotiz.api_nota.password' => 'api_pass',
        ]);

        Http::fake([
            'cotiza.reicol.cl/*' => Http::response([
                'resultado' => 'OK',
                'mensaje' => 'La cotización «1161-172-COT26» ya existe (nota #99).',
                'nronota' => 99,
                'encargado' => '1161-172-COT26',
            ], 200),
            'api2.mercadopublico.cl/v2/compra-agil/1161-172-COT26' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '1161-172-COT26',
                    'nombre' => 'Compra prueba',
                    'institucion' => ['organismo_comprador' => 'Hospital', 'rut' => '61.303.000-7'],
                    'productos_solicitados' => [
                        ['codigo_producto' => '99', 'nombre' => 'Item', 'cantidad' => 2],
                    ],
                ],
                'errors' => null,
            ]),
        ]);

        $nota = $this->crearNota(['encargado' => '']);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.preview', $nota->nronota), [
                'codigo' => '1161-172-COT26',
            ])
            ->assertOk()
            ->assertJsonPath('cabecera.codigo_cotizacion', '1161-172-COT26');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'cotiza.reicol.cl'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'mercadopublico.cl'));
    }

    public function test_validar_codigo_no_consulta_par(): void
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
                'mensaje' => 'La cotización «1161-172-COT26» ya existe (nota #99).',
                'nronota' => 99,
            ], 200),
        ]);

        $nota = $this->crearNota(['encargado' => '1161-172-COT26']);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.validar', $nota->nronota), [
                'codigo' => '1161-172-COT26',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        Http::assertNothingSent();
    }

    public function test_buscar_por_codigo_rechaza_duplicado_local_sin_llamar_api_mp(): void
    {
        Http::fake([
            'api2.mercadopublico.cl/*' => Http::response(['success' => 'OK'], 200),
        ]);

        Nota::query()->create([
            'nronota' => 300,
            'descripcion' => 'Cotización existente',
            'fecha' => now()->toDateString(),
            'usuario' => 'ejecapi',
            'empresa' => '',
            'encargado' => '1161-172-COT26',
            'nota_softland' => 30000,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ]);

        $nota = $this->crearNota(['encargado' => '']);

        $this->actingAs($this->ejecutivo)
            ->getJson(route('admin.cotizaciones.compra-agil-api.buscar', [
                'nronota' => $nota->nronota,
                'modo' => 'codigo',
                'codigo' => '1161-172-COT26',
            ]))
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_importar_desde_preview_oportunidades_omite_mp_y_no_valida_par(): void
    {
        config([
            'app.url' => 'https://cotiza.romulo.cl',
            'cotiz.sistema' => 'Romulo',
            'cotiz.mercadopublico.ticket' => 'test-ticket',
            'cotiz.api_nota.consulta_nro_cotizacion' => 'https://cotiza.reicol.cl/api/v1/nota-consulta',
            'cotiz.api_nota.user' => 'api_user',
            'cotiz.api_nota.password' => 'api_pass',
        ]);

        Http::fake([
            'cotiza.reicol.cl/*' => Http::response([
                'resultado' => 'OK',
                'mensaje' => 'No existe',
                'nronota' => null,
            ], 200),
            'api2.mercadopublico.cl/*' => Http::response([], 404),
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '1161-172-COT26',
            'nombre' => 'Compra desde oportunidades',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => now()->toDateString(),
            'vinculo_completo' => true,
            'fecha_cierre' => now()->addDays(3),
        ]);

        $nota = $this->crearNota(['encargado' => '']);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.importar', $nota->nronota), [
                'codigo' => '1161-172-COT26',
                'lineas_json' => json_encode([
                    [
                        'id_agile' => '31237835',
                        'descripcion' => 'Limpiador',
                        'cantidad' => 2,
                        'categoria' => '',
                        'estado' => 'pendiente',
                        'es_sugerencia' => false,
                    ],
                ]),
                'cabecera_json' => json_encode([
                    'codigo_cotizacion' => '1161-172-COT26',
                    'empresa' => 'Hospital Test',
                    'rutempresa' => '61303000-7',
                    'nombre' => 'Compra desde oportunidades',
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('agregadas', 1);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'cotiza.reicol.cl'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'mercadopublico.cl'));

        $nota->refresh();
        $this->assertSame('1161-172-COT26', trim((string) $nota->encargado));
    }

    public function test_importar_desde_preview_oportunidades_permite_duplicado_en_par(): void
    {
        config([
            'app.url' => 'https://cotiza.romulo.cl',
            'cotiz.sistema' => 'Romulo',
            'cotiz.mercadopublico.ticket' => 'test-ticket',
            'cotiz.api_nota.consulta_nro_cotizacion' => 'https://cotiza.reicol.cl/api/v1/nota-consulta',
            'cotiz.api_nota.user' => 'api_user',
            'cotiz.api_nota.password' => 'api_pass',
        ]);

        Http::fake([
            'cotiza.reicol.cl/*' => Http::response([
                'resultado' => 'OK',
                'mensaje' => 'La cotización «1161-172-COT26» ya existe (nota #99).',
                'nronota' => 99,
            ], 200),
            'api2.mercadopublico.cl/*' => Http::response(['success' => 'OK'], 200),
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '1161-172-COT26',
            'nombre' => 'Compra desde oportunidades',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => now()->toDateString(),
            'vinculo_completo' => true,
            'fecha_cierre' => now()->addDays(3),
        ]);

        $nota = $this->crearNota(['encargado' => '']);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.importar', $nota->nronota), [
                'codigo' => '1161-172-COT26',
                'lineas_json' => json_encode([
                    [
                        'id_agile' => '31237835',
                        'descripcion' => 'Limpiador',
                        'cantidad' => 2,
                        'categoria' => '',
                    ],
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'cotiza.reicol.cl'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'mercadopublico.cl'));
    }

    public function test_importar_preview_oportunidades_codigo_cambiado_consulta_mp(): void
    {
        config([
            'app.url' => 'https://cotiza.romulo.cl',
            'cotiz.sistema' => 'Romulo',
            'cotiz.mercadopublico.ticket' => 'test-ticket',
            'cotiz.api_nota.consulta_nro_cotizacion' => 'https://cotiza.reicol.cl/api/v1/nota-consulta',
            'cotiz.api_nota.user' => 'api_user',
            'cotiz.api_nota.password' => 'api_pass',
        ]);

        Http::fake([
            'cotiza.reicol.cl/*' => Http::response([
                'resultado' => 'OK',
                'mensaje' => 'No existe',
                'nronota' => null,
            ], 200),
            'api2.mercadopublico.cl/v2/compra-agil/2200-50-COT26' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '2200-50-COT26',
                    'nombre' => 'Compra nueva',
                    'institucion' => ['organismo_comprador' => 'Hospital Nuevo', 'rut' => '61.303.000-7'],
                    'productos_solicitados' => [
                        ['codigo_producto' => '99', 'nombre' => 'Item MP nuevo', 'cantidad' => 3],
                    ],
                ],
                'errors' => null,
            ]),
            'api2.mercadopublico.cl/v2/compra-agil/1161-172-COT26' => Http::response([], 404),
        ]);

        $nota = $this->crearNota(['encargado' => '']);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.importar', $nota->nronota), [
                'codigo' => '2200-50-COT26',
                'lineas_json' => json_encode([
                    [
                        'id_agile' => '31237835',
                        'descripcion' => 'Limpiador preview viejo',
                        'cantidad' => 2,
                        'categoria' => '',
                    ],
                ]),
                'cabecera_json' => json_encode([
                    'codigo_cotizacion' => '1161-172-COT26',
                    'empresa' => 'Hospital Test',
                    'rutempresa' => '61303000-7',
                    'nombre' => 'Compra desde oportunidades',
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('agregadas', 1);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'mercadopublico.cl'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '2200-50-COT26'));

        $nota->refresh();
        $this->assertSame('2200-50-COT26', trim((string) $nota->encargado));
    }

    public function test_existe_local_codigo_cuando_esta_en_oportunidades(): void
    {
        OportunidadEncontrada::query()->create([
            'codigo' => '1161-172-COT26',
            'nombre' => 'Compra desde oportunidades',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => now()->toDateString(),
            'vinculo_completo' => true,
            'fecha_cierre' => now()->addDays(3),
        ]);

        $nota = $this->crearNota(['encargado' => '']);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.existe-local', $nota->nronota), [
                'codigo' => '1161-172-COT26',
            ])
            ->assertOk()
            ->assertJsonPath('codigo', '1161-172-COT26')
            ->assertJsonPath('existe_local', true);
    }

    public function test_existe_local_codigo_cuando_no_esta_registrado(): void
    {
        $nota = $this->crearNota(['encargado' => '']);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.existe-local', $nota->nronota), [
                'codigo' => '9999-999-COT26',
            ])
            ->assertOk()
            ->assertJsonPath('codigo', '9999-999-COT26')
            ->assertJsonPath('existe_local', false);
    }

    public function test_preview_oportunidades_devuelve_cache_vinculado(): void
    {
        OportunidadEncontrada::query()->create([
            'codigo' => '2328-858-COT26',
            'nombre' => 'Compra vinculada',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => now()->toDateString(),
            'vinculo_completo' => true,
            'fecha_cierre' => now()->addDays(3),
            'vinculo_preview_json' => [
                'cabecera' => [
                    'codigo_cotizacion' => '2328-858-COT26',
                    'empresa' => 'Hospital Test',
                ],
                'lineas' => [
                    [
                        'id_agile' => '31237835',
                        'descripcion' => 'Producto vinculado',
                        'cantidad' => 2,
                    ],
                ],
            ],
        ]);

        $nota = $this->crearNota(['encargado' => '']);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.preview-oportunidades', $nota->nronota), [
                'codigo' => '2328-858-COT26',
            ])
            ->assertOk()
            ->assertJsonPath('codigo', '2328-858-COT26')
            ->assertJsonPath('preview.desde_cache', true)
            ->assertJsonCount(1, 'preview.lineas');
    }

    public function test_preview_oportunidades_sin_vinculo_devuelve_null(): void
    {
        OportunidadEncontrada::query()->create([
            'codigo' => '2328-858-COT26',
            'nombre' => 'Compra sin vincular',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => now()->toDateString(),
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(3),
        ]);

        $nota = $this->crearNota(['encargado' => '']);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.preview-oportunidades', $nota->nronota), [
                'codigo' => '2328-858-COT26',
            ])
            ->assertOk()
            ->assertJsonPath('codigo', '2328-858-COT26')
            ->assertJsonPath('preview', null)
            ->assertJsonPath('existe_local', true)
            ->assertJsonPath('motivo', fn ($msg) => str_contains((string) $msg, 'Oportunidades'));
    }

    public function test_preview_oportunidades_usa_detalle_local_sin_reprocesar(): void
    {
        config(['cotiz.mercadopublico.ticket' => 'test-ticket']);

        Http::fake([
            'api2.mercadopublico.cl/*' => Http::response([], 500),
        ]);

        OportunidadEncontrada::query()->create([
            'codigo' => '2328-858-COT26',
            'nombre' => 'Compra con detalle local',
            'region' => 13,
            'nombre_region' => 'Metropolitana',
            'fecha_busqueda' => now()->toDateString(),
            'vinculo_completo' => false,
            'fecha_cierre' => now()->addDays(3),
            'vinculo_preview_json' => [
                'cabecera' => [
                    'codigo_cotizacion' => '2328-858-COT26',
                    'empresa' => 'Hospital Test',
                    'rutempresa' => '61303000-7',
                    'nombre' => 'Compra con detalle local',
                ],
                'lineas' => [
                    [
                        'id_agile' => '31237835',
                        'descripcion' => 'Producto local',
                        'cantidad' => 2,
                        'categoria' => '',
                        'estado' => 'pendiente',
                    ],
                ],
            ],
        ]);

        $nota = $this->crearNota(['encargado' => '']);

        $this->actingAs($this->ejecutivo)
            ->postJson(route('admin.cotizaciones.compra-agil-api.preview-oportunidades', $nota->nronota), [
                'codigo' => '2328-858-COT26',
            ])
            ->assertOk()
            ->assertJsonPath('codigo', '2328-858-COT26')
            ->assertJsonPath('preview.desde_cache', true)
            ->assertJsonCount(1, 'preview.lineas')
            ->assertJsonPath('preview.lineas.0.estado', 'pendiente');

        Http::assertNothingSent();
    }

    public function test_analisis_admin_solo_usuario_admin(): void
    {
        config(['cotiz.mercadopublico.analisis_admin_habilitado' => true]);
        $this->withMiddleware();

        $this->actingAs($this->ejecutivo)
            ->get(route('admin.compra-agil.analisis.index'))
            ->assertForbidden();

        $otroSuperadmin = User::factory()->create([
            'username' => 'otro_super',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        $this->actingAs($otroSuperadmin)
            ->get(route('admin.compra-agil.analisis.index'))
            ->assertForbidden();

        $admin = User::factory()->create([
            'username' => 'admin',
            'perfil' => User::PERFIL_SUPERADMIN,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.compra-agil.analisis.index'))
            ->assertOk();
    }

    public function test_vinculo_si_api2_falla_consulta_la_ficha_publica(): void
    {
        Cache::flush();
        config([
            'cotiz.mercadopublico.base_url' => 'https://api2.mercadopublico.cl',
            'cotiz.mercadopublico.buscador_api_base' => 'https://api.buscador.mercadopublico.cl',
            'cotiz.mercadopublico.detalle_respaldo_buscador' => true,
            'cotiz.mercadopublico.vinculo_api2_presupuesto_segundos' => 20,
        ]);

        Http::fake([
            'api2.mercadopublico.cl/*' => Http::response(['message' => 'timed out'], 504),
            'api.buscador.mercadopublico.cl/*' => Http::response([
                'success' => 'OK',
                'payload' => [
                    'codigo' => '2909-580-COT26',
                    'nombre' => 'Resmas de papel',
                    'productos_solicitados' => [
                        ['nombre' => 'Resma', 'descripcion' => 'Resma papel carta', 'cantidad' => 40],
                    ],
                ],
            ]),
        ]);

        $payload = app(CompraAgilApiService::class)->detalleParaVinculo('2909-580-COT26');

        $this->assertSame('2909-580-COT26', $payload['codigo']);
        $this->assertCount(1, $payload['productos_solicitados']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.buscador.mercadopublico.cl'));
    }

    public function test_vinculo_si_la_cotizacion_no_existe_no_consulta_la_ficha_publica(): void
    {
        Cache::flush();
        config([
            'cotiz.mercadopublico.base_url' => 'https://api2.mercadopublico.cl',
            'cotiz.mercadopublico.buscador_api_base' => 'https://api.buscador.mercadopublico.cl',
            'cotiz.mercadopublico.detalle_respaldo_buscador' => true,
        ]);

        Http::fake([
            'api2.mercadopublico.cl/*' => Http::response([], 404),
            'api.buscador.mercadopublico.cl/*' => Http::response([
                'success' => 'OK',
                'payload' => ['codigo' => '2909-580-COT26'],
            ]),
        ]);

        try {
            app(CompraAgilApiService::class)->detalleParaVinculo('2909-580-COT26');
            $this->fail('Debió rechazar la cotización que no existe en api2.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no existe', mb_strtolower($e->getMessage()));
        }

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.buscador.mercadopublico.cl'));
    }

    private function crearNota(array $attrs = []): Nota
    {
        return Nota::query()->create(array_merge([
            'nronota' => 301,
            'descripcion' => 'Test API MP',
            'fecha' => now()->toDateString(),
            'usuario' => 'ejecapi',
            'empresa' => '',
            'encargado' => 'COT-API-001',
            'nota_softland' => 30100,
            'enviadoapi' => 0,
            'factor_precio_venta' => 1.22,
        ], $attrs));
    }
}
