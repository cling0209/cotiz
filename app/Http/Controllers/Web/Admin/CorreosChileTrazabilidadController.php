<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Services\CorreosChileTrazabilidadImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

class CorreosChileTrazabilidadController extends Controller
{
    public function __construct(
        protected CorreosChileTrazabilidadImportService $importService,
    ) {}

    public function index(): View
    {
        return view('admin.cotizaciones.trazabilidad-correos');
    }

    public function previsualizar(Request $request): RedirectResponse|View
    {
        $request->validate([
            'archivo' => ['required', 'file'],
        ]);

        try {
            $preview = $this->importService->previsualizar($request->file('archivo'));
            $token = uniqid('trazabilidad_', true);

            $previewBag = session('preview_trazabilidad_correos', []);
            $previewBag[$token] = $preview;
            session(['preview_trazabilidad_correos' => $previewBag]);

            session()->flash('success', 'Previsualización generada. Revise el cruce por O/C y confirme para actualizar los despachos.');

            return view('admin.cotizaciones.trazabilidad-correos', [
                'preview' => [
                    'token' => $token,
                    'filas' => $preview['filas'],
                    'envios' => $preview['envios'],
                    'ocs' => $preview['ocs'],
                    'grupos' => $preview['grupos'],
                ],
            ]);
        } catch (RuntimeException $e) {
            return redirect()
                ->route('admin.cotizaciones.trazabilidad-correos.index')
                ->with('error', $e->getMessage());
        }
    }

    public function confirmar(Request $request): RedirectResponse
    {
        $token = trim((string) $request->input('previewToken', ''));
        $previewBag = session('preview_trazabilidad_correos', []);
        $preview = ($token !== '' && isset($previewBag[$token])) ? $previewBag[$token] : null;

        if ($preview === null || ! isset($preview['grupos']) || ! is_array($preview['grupos'])) {
            return redirect()
                ->route('admin.cotizaciones.trazabilidad-correos.index')
                ->with('error', 'No se encontró la previsualización o expiró. Vuelva a previsualizar el archivo.');
        }

        unset($previewBag[$token]);
        session(['preview_trazabilidad_correos' => $previewBag]);

        try {
            $stats = $this->importService->aplicar(
                $preview['grupos'],
                (string) $request->user()->username,
            );

            $mensaje = 'Trazabilidad cargada. Se actualizaron '.$stats['actualizadas'].' cotizaciones.';
            if ($stats['sin_cambios'] > 0) {
                $mensaje .= ' '.$stats['sin_cambios'].' ya estaban cargadas y no se modificaron.';
            }
            $omitidas = [];
            if ($stats['no_encontradas'] > 0) {
                $omitidas[] = $stats['no_encontradas'].' O/C no encontradas';
            }
            if ($stats['ambiguas'] > 0) {
                $omitidas[] = $stats['ambiguas'].' O/C ambiguas';
            }
            if ($stats['no_aceptadas'] > 0) {
                $omitidas[] = $stats['no_aceptadas'].' no aceptadas';
            }

            $redirect = redirect()
                ->route('admin.cotizaciones.trazabilidad-correos.index')
                ->with('success', $mensaje);

            if ($omitidas !== []) {
                $redirect->with('warning', 'No se actualizaron: '.implode(', ', $omitidas).'.');
            }

            return $redirect;
        } catch (RuntimeException $e) {
            return redirect()
                ->route('admin.cotizaciones.trazabilidad-correos.index')
                ->with('error', $e->getMessage());
        }
    }
}
