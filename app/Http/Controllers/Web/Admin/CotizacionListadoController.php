<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Nota;
use App\Support\ListadoPorPagina;
use App\Services\CotizacionListadoExportService;
use App\Services\NotaEnvioApiService;
use App\Services\NotaListadoService;
use App\Services\NotaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CotizacionListadoController extends Controller
{
    public function __construct(
        protected NotaListadoService $listadoService,
        protected NotaService $notaService,
        protected NotaEnvioApiService $envioApiService,
        protected CotizacionListadoExportService $exportService,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $puedeVerEstadoMp = $this->listadoService->puedeVerEstadoMp($user);
        $puedeVerMetricasCotizarIa = $this->listadoService->puedeVerMetricasCotizarIa($user);
        $filtros = $this->normalizarFiltros($request, $puedeVerEstadoMp, $puedeVerMetricasCotizarIa);
        $porPagina = ListadoPorPagina::resolver($request);
        $cotizaciones = $this->listadoService->listar($user, $filtros, $porPagina);
        $segundoLlamado = $this->listadoService->cotizacionesSegundoLlamadoParaPostular($user);

        return view('admin.cotizaciones.index', [
            'cotizaciones' => $cotizaciones,
            'filtros' => $filtros,
            'puedeGestionar' => $this->listadoService->puedeGestionar($user),
            'puedeVerEstadoMp' => $puedeVerEstadoMp,
            'puedeVerMetricasCotizarIa' => $puedeVerMetricasCotizarIa,
            'estadosMpFiltro' => NotaListadoService::ESTADOS_MP_FILTRO,
            'segundoLlamadoParaPostular' => $segundoLlamado,
            'nronotasSegundoLlamado' => $segundoLlamado->pluck('nronota')->all(),
            'parEnvioPorNota' => $this->notaService->consultaParEnvioPorNotas($cotizaciones),
        ]);
    }

    public function enviar(Request $request, int $nronota): RedirectResponse
    {
        $nota = Nota::query()->findOrFail($nronota);
        $user = $request->user();

        if (! $this->listadoService->puedeVer($user, $nota)) {
            abort(403);
        }

        if ($nota->fueRecibidaPorApi()) {
            return $this->volverListado($request)->with('error', 'No se puede enviar una cotización recibida de otra instancia.');
        }

        if ((int) $nota->enviadoapi !== 0) {
            return $this->volverListado($request)->with('error', 'La cotización ya fue enviada.');
        }

        if ($errorPar = $this->notaService->errorSiEncargadoExisteEnParParaEnvio($nota)) {
            return $this->volverListado($request)->with('error', $errorPar);
        }

        $this->notaService->marcarEnviadoApi($nota, 1);

        try {
            $this->envioApiService->enviar($nota->fresh(), $user->username);
        } catch (RuntimeException $e) {
            $this->notaService->marcarEnviadoApi($nota, 0);

            return $this->volverListado($request)->with('error', $e->getMessage());
        }

        return $this->volverListado($request)->with('success', 'Cotización enviada correctamente.');
    }

    public function aceptar(Request $request, int $nronota): RedirectResponse
    {
        $nota = $this->notaGestionable($request, $nronota);

        if ($this->notaService->estaAceptada($nota)) {
            return $this->volverListado($request)->with('info', 'La cotización ya está aceptada.');
        }

        $nota->loadMissing('mpSeguimiento');

        $fechaEnvioOc = $request->filled('fecha_envio_oc')
            ? Nota::normalizarFechaEnvioOcManual((string) $request->input('fecha_envio_oc'))
            : null;

        $ocompra = $request->has('ocompra') ? (string) $request->input('ocompra') : null;

        try {
            $this->notaService->aceptar($nota, $request->user()->username, $fechaEnvioOc, $ocompra);
        } catch (\InvalidArgumentException $e) {
            return $this->volverListado($request)->with('error', $e->getMessage());
        }

        return $this->volverListado($request)->with('success', 'Cotización aceptada.');
    }

    public function noAceptar(Request $request, int $nronota): RedirectResponse
    {
        $nota = $this->notaGestionable($request, $nronota);

        if (! $this->notaService->estaAceptada($nota)) {
            return $this->volverListado($request)->with('info', 'La cotización no está aceptada.');
        }

        $this->notaService->noAceptar($nota, $request->user()->username);

        return $this->volverListado($request)->with('success', 'Cotización marcada como no aceptada.');
    }

    public function duplicar(Request $request, int $nronota): RedirectResponse
    {
        $nota = Nota::query()->findOrFail($nronota);

        if (! $this->listadoService->puedeVer($request->user(), $nota)) {
            abort(403);
        }

        if (trim((string) $nota->encargado) === '') {
            return $this->volverListado($request)
                ->with('error', 'Solo se pueden duplicar cotizaciones que ya tienen número de cotización.');
        }

        $copiarDetalle = $request->boolean('copiar_detalle', true);

        if ($copiarDetalle && ! $nota->esCotizacionInterna()) {
            $par = $this->notaService->parIdenticoDelCodigo((string) $nota->encargado);
            if ($par !== null) {
                [$original, $sinCambios] = $par;

                return $this->volverListado($request)->with('error', sprintf(
                    'La cotización #%d no tiene cambios respecto de la #%d: mismos productos, cantidades y precios. '
                        . 'Modifíquela antes de crear otra copia del código «%s».',
                    $sinCambios->nronota,
                    $original->nronota,
                    trim((string) $nota->encargado),
                ));
            }
        }

        $copia = $this->notaService->duplicar($nota, $request->user()->username, $copiarDetalle);

        $mensaje = sprintf(
            'Cotización #%d duplicada en la #%d con el mismo código «%s» (copia %d).',
            $nota->nronota,
            $copia->nronota,
            trim((string) $copia->encargado),
            $copia->correlativo,
        );
        if (! $copiarDetalle) {
            $mensaje .= ' Se copió solo el encabezado.';
        }

        $dueno = trim((string) $copia->usuario);
        if ($dueno !== '' && strcasecmp($dueno, (string) $request->user()->username) !== 0) {
            $copia->loadMissing('usuarioRel');
            $nombreDueno = $copia->usuarioRel?->fullName() ?: $dueno;
            $mensaje .= sprintf(' Quedó asignada a %s (%s).', $nombreDueno, $dueno);
        }

        return redirect()
            ->route('admin.cotizaciones.edit', $copia->nronota)
            ->with('success', $mensaje);
    }

    public function asignarForm(Request $request, int $nronota): View|RedirectResponse
    {
        $nota = $this->notaGestionable($request, $nronota);

        if (trim((string) $nota->usuario) !== '') {
            return redirect()
                ->route('admin.cotizaciones.index')
                ->with('info', 'La cotización ya tiene usuario asignado.');
        }

        return view('admin.cotizaciones.asignar', [
            'nota' => $nota,
            'usuarios' => $this->listadoService->usuariosParaAsignar(),
        ]);
    }

    public function asignar(Request $request, int $nronota): RedirectResponse
    {
        $nota = $this->notaGestionable($request, $nronota);

        $validated = $request->validate([
            'usuario' => ['required', 'string', 'max:20', 'exists:users,username'],
        ]);

        $this->notaService->asignarUsuario($nota, $validated['usuario']);

        return redirect()
            ->route('admin.cotizaciones.index')
            ->with('success', 'Cotización asignada a ' . $validated['usuario'] . '.');
    }

    public function exportSinCodigoSoftland(Request $request): StreamedResponse|RedirectResponse
    {
        if (! $this->listadoService->puedeGestionar($request->user())) {
            abort(403);
        }

        if ($this->exportService->productosSinCodigoSoftland()->isEmpty()) {
            return redirect()
                ->route('admin.cotizaciones.index')
                ->with(
                    'warning',
                    'No hay productos sin código Softland en cotizaciones aceptadas. '
                        . 'Use el botón Aceptar en la cotización y vuelva a descargar.',
                );
        }

        return $this->exportService->respuestaSinCodigoSoftlandTxt($request->user()->username);
    }

    public function exportDetalleSinCodigoSoftland(Request $request): StreamedResponse|RedirectResponse
    {
        if (! $this->listadoService->puedeGestionar($request->user())) {
            abort(403);
        }

        if ($this->exportService->detalleProductosSinCodigoSoftland()->isEmpty()) {
            return redirect()
                ->route('admin.cotizaciones.index')
                ->with(
                    'warning',
                    'No hay productos sin código Softland en cotizaciones aceptadas. '
                        . 'Use el botón Aceptar en la cotización y vuelva a descargar.',
                );
        }

        return $this->exportService->respuestaDetalleSinCodigoSoftlandCsv($request->user()->username);
    }

    public function exportAceptadas(Request $request): StreamedResponse
    {
        if (! $this->listadoService->puedeGestionar($request->user())) {
            abort(403);
        }

        return $this->exportService->respuestaAceptadasCsv($this->filtrosFechaExport($request));
    }

    public function exportDespachosOc(Request $request): StreamedResponse
    {
        if (! $this->listadoService->puedeGestionar($request->user())) {
            abort(403);
        }

        return $this->exportService->respuestaDespachosOcCsv($this->filtrosFechaExport($request));
    }

    public function exportAceptadasSinDespacho(Request $request): StreamedResponse
    {
        if (! $this->listadoService->puedeGestionar($request->user())) {
            abort(403);
        }

        return $this->exportService->respuestaAceptadasSinDespachoCsv($this->filtrosFechaExport($request));
    }

    public function exportAceptadasTotalesPorProducto(Request $request): StreamedResponse
    {
        if (! $this->listadoService->puedeGestionar($request->user())) {
            abort(403);
        }

        return $this->exportService->respuestaAceptadasTotalesPorProductoCsv($this->filtrosFechaExport($request));
    }

    public function exportAceptadasDetallePorProducto(Request $request): StreamedResponse
    {
        if (! $this->listadoService->puedeGestionar($request->user())) {
            abort(403);
        }

        return $this->exportService->respuestaAceptadasDetallePorProductoCsv($this->filtrosFechaExport($request));
    }

    /**
     * @return array{fechadesde: ?string, fechahasta: ?string}
     */
    private function filtrosFechaExport(Request $request): array
    {
        $desde = trim((string) $request->input('fechadesde', ''));
        $hasta = trim((string) $request->input('fechahasta', ''));

        return [
            'fechadesde' => $desde !== '' ? $desde : null,
            'fechahasta' => $hasta !== '' ? $hasta : null,
        ];
    }

    private function notaGestionable(Request $request, int $nronota): Nota
    {
        $nota = Nota::query()->findOrFail($nronota);

        if (! $this->listadoService->puedeGestionar($request->user())) {
            abort(403);
        }

        if (! $this->listadoService->puedeVer($request->user(), $nota)) {
            abort(403);
        }

        return $nota;
    }

    private function volverListado(Request $request): RedirectResponse
    {
        $query = array_filter([
            'fechadesde' => $request->input('fechadesde'),
            'fechahasta' => $request->input('fechahasta'),
            'nronota' => $request->input('nronota'),
            'cotizacion' => $request->input('cotizacion'),
            'ocompra' => $request->input('ocompra'),
            'estado_mp' => $request->input('estado_mp'),
            'solo_asignadas' => $request->boolean('solo_asignadas') ? '1' : null,
            'solo_ia_aplicada' => $request->boolean('solo_ia_aplicada') ? '1' : null,
            'orden_campo' => $request->input('orden_campo'),
            'orden_dir' => $request->input('orden_dir'),
            'page' => $request->input('page'),
        ], fn($v) => $v !== null && $v !== '');

        return redirect()->route('admin.cotizaciones.index', $query);
    }

    private function normalizarFiltros(Request $request, bool $puedeVerEstadoMp = false, bool $puedeVerMetricasCotizarIa = false): array
    {
        $nronota = (int) $request->input('nronota', 0);
        $cotizacion = trim((string) $request->input('cotizacion', ''));
        $ocompra = trim((string) $request->input('ocompra', ''));

        $fechadesde = $request->input('fechadesde');
        $fechahasta = $request->input('fechahasta');

        if ($nronota === 0 && $cotizacion === '' && $ocompra === '') {
            $fechahasta = $fechahasta ?: now()->toDateString();
            $fechadesde = $fechadesde ?: now()->subMonths(7)->toDateString();
        }

        $ordenCampo = $request->input('orden_campo', 'nronota');
        if (! in_array($ordenCampo, ['nronota', 'fecha', 'total'], true)) {
            $ordenCampo = 'nronota';
        }

        $ordenDir = strtoupper((string) $request->input('orden_dir', 'DESC'));
        if (! in_array($ordenDir, ['ASC', 'DESC'], true)) {
            $ordenDir = 'DESC';
        }

        $estadoMp = '';
        if ($puedeVerEstadoMp) {
            $estadoMp = trim((string) $request->input('estado_mp', ''));
            if ($estadoMp !== '' && ! array_key_exists($estadoMp, NotaListadoService::ESTADOS_MP_FILTRO)) {
                $estadoMp = '';
            }
        }

        return [
            'nronota' => $nronota,
            'cotizacion' => $cotizacion,
            'ocompra' => $ocompra,
            'fechadesde' => $fechadesde,
            'fechahasta' => $fechahasta,
            'estado_mp' => $estadoMp,
            'solo_asignadas' => $request->boolean('solo_asignadas'),
            'solo_ia_aplicada' => $puedeVerMetricasCotizarIa && $request->boolean('solo_ia_aplicada'),
            'orden_campo' => $ordenCampo,
            'orden_dir' => $ordenDir,
        ];
    }
}
