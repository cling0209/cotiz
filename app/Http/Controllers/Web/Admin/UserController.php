<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Support\ListadoPorPagina;
use App\Models\User;
use App\Services\UserRelayService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class UserController extends Controller
{
    public const PASSWORD_MAX_LENGTH = 20;

    public function __construct(
        protected UserRelayService $userRelay,
    ) {}

    public function index(Request $request): View
    {
        $porPagina = ListadoPorPagina::resolver($request);
        $usuarios = User::query()
            ->whereIn('perfil', [User::PERFIL_SUPERADMIN, User::PERFIL_EJECUTIVO])
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = '%'.$request->string('q')->trim().'%';

                return $query->where(function ($q) use ($term) {
                    $q->where('username', 'ilike', $term)
                        ->orWhere('nombre', 'ilike', $term)
                        ->orWhere('apellidop', 'ilike', $term)
                        ->orWhere('correo', 'ilike', $term);
                });
            })
            ->orderBy('username')
            ->paginate($porPagina)
            ->withQueryString();

        return view('admin.users.index', compact('usuarios'));
    }

    public function create(): View
    {
        return view('admin.users.form', [
            'usuario' => null,
            'passwordMaxLength' => self::PASSWORD_MAX_LENGTH,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $datos = $request->validate($this->reglasUsuario(true));

        $perfil = (int) $datos['perfil'];
        $puedeGestionarFrases = $perfil === User::PERFIL_EJECUTIVO
            && $request->boolean('puede_gestionar_frases');
        $activo = $request->boolean('activo', true);

        $usuarioCreado = User::query()->create([
            'username' => $datos['username'],
            'nombre' => $datos['nombre'],
            'apellidop' => $datos['apellidop'] ?? null,
            'apellidom' => $datos['apellidom'] ?? null,
            'correo' => $datos['correo'] ?? null,
            'perfil' => $perfil,
            'puede_gestionar_frases' => $puedeGestionarFrases,
            'activo' => $activo,
            'comision_porcentaje' => $this->normalizarComisionPorcentaje($datos['comision_porcentaje'] ?? null),
            'password' => $datos['password'],
        ]);

        $local = trim((string) config('cotiz.sistema', config('app.name', 'este sistema')));
        $mensajeLocal = 'Usuario creado en '.$local.'.';

        try {
            $mensajeRemoto = $this->userRelay->replicarDesdeLocal($usuarioCreado, $datos['password']);

            return redirect()
                ->route('admin.users.index')
                ->with('success', $mensajeLocal.' '.$mensajeRemoto);
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('admin.users.index')
                ->with('success', $mensajeLocal)
                ->with('error', $e->getMessage());
        }
    }

    public function edit(User $usuario): View
    {
        $this->asegurarUsuarioPanel($usuario);

        return view('admin.users.form', [
            'usuario' => $usuario,
            'passwordMaxLength' => self::PASSWORD_MAX_LENGTH,
        ]);
    }

    public function update(Request $request, User $usuario): RedirectResponse
    {
        $this->asegurarUsuarioPanel($usuario);

        $datos = $request->validate($this->reglasUsuario(false, $usuario));

        $perfil = (int) $datos['perfil'];
        $puedeGestionarFrases = $perfil === User::PERFIL_EJECUTIVO
            && $request->boolean('puede_gestionar_frases');
        $activo = $request->boolean('activo', true);
        if ($usuario->id === $request->user()->id) {
            $activo = true;
        }

        $updates = [
            'nombre' => $datos['nombre'],
            'apellidop' => $datos['apellidop'] ?? null,
            'apellidom' => $datos['apellidom'] ?? null,
            'correo' => $datos['correo'] ?? null,
            'perfil' => $perfil,
            'puede_gestionar_frases' => $puedeGestionarFrases,
            'activo' => $activo,
            'comision_porcentaje' => $this->normalizarComisionPorcentaje($datos['comision_porcentaje'] ?? null),
        ];

        if (! empty($datos['password'])) {
            $updates['password'] = $datos['password'];
        }

        if ($usuario->id === $request->user()->id && $perfil !== User::PERFIL_SUPERADMIN) {
            return back()
                ->withInput($request->except('password', 'password_confirmation'))
                ->with('error', 'No puedes quitarte el perfil de superadministrador.');
        }

        if ($usuario->id === $request->user()->id && ! $activo) {
            return back()
                ->withInput($request->except('password', 'password_confirmation'))
                ->with('error', 'No puedes deshabilitar tu propia cuenta.');
        }

        if ($usuario->isSuperAdmin()
            && $perfil !== User::PERFIL_SUPERADMIN
            && $this->cantidadSuperadmins() <= 1) {
            return back()
                ->withInput($request->except('password', 'password_confirmation'))
                ->with('error', 'Debe quedar al menos un superadministrador.');
        }

        if ($usuario->isSuperAdmin()
            && $usuario->isActivo()
            && ! $activo
            && $this->cantidadSuperadminsActivos() <= 1) {
            return back()
                ->withInput($request->except('password', 'password_confirmation'))
                ->with('error', 'Debe quedar al menos un superadministrador activo.');
        }

        $usuario->update($updates);

        return redirect()
            ->route('admin.users.edit', $usuario)
            ->with('success', 'Usuario actualizado.');
    }

    public function toggleActivo(Request $request, User $usuario): RedirectResponse
    {
        $this->asegurarUsuarioPanel($usuario);

        if ($usuario->id === $request->user()->id) {
            return redirect()
                ->route('admin.users.index')
                ->with('error', 'No puedes deshabilitar tu propia cuenta.');
        }

        $nuevoActivo = ! $usuario->isActivo();

        if ($usuario->isSuperAdmin()
            && $usuario->isActivo()
            && ! $nuevoActivo
            && $this->cantidadSuperadminsActivos() <= 1) {
            return redirect()
                ->route('admin.users.index')
                ->with('error', 'Debe quedar al menos un superadministrador activo.');
        }

        $usuario->update(['activo' => $nuevoActivo]);

        return redirect()
            ->route('admin.users.index')
            ->with(
                'success',
                $nuevoActivo
                    ? 'Usuario '.$usuario->username.' habilitado.'
                    : 'Usuario '.$usuario->username.' deshabilitado. No podrá ingresar.'
            );
    }

    public function destroy(Request $request, User $usuario): RedirectResponse
    {
        $this->asegurarUsuarioPanel($usuario);

        if ($usuario->id === $request->user()->id) {
            return redirect()
                ->route('admin.users.index')
                ->with('error', 'No puedes eliminar tu propia cuenta.');
        }

        if ($usuario->isSuperAdmin() && $this->cantidadSuperadmins() <= 1) {
            return redirect()
                ->route('admin.users.index')
                ->with('error', 'Debe quedar al menos un superadministrador.');
        }

        $usuario->delete();

        return redirect()
            ->route('admin.users.index')
            ->with('success', 'Usuario eliminado.');
    }

    private function asegurarUsuarioPanel(User $usuario): void
    {
        if (! in_array($usuario->perfil, [User::PERFIL_SUPERADMIN, User::PERFIL_EJECUTIVO], true)) {
            abort(404);
        }
    }

    private function cantidadSuperadmins(): int
    {
        return User::query()->where('perfil', User::PERFIL_SUPERADMIN)->count();
    }

    private function cantidadSuperadminsActivos(): int
    {
        return User::query()
            ->where('perfil', User::PERFIL_SUPERADMIN)
            ->where('activo', true)
            ->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function reglasUsuario(bool $esNuevo, ?User $usuario = null): array
    {
        $reglas = [
            'nombre' => ['required', 'string', 'max:20'],
            'apellidop' => ['nullable', 'string', 'max:30'],
            'apellidom' => ['nullable', 'string', 'max:20'],
            'correo' => ['nullable', 'email', 'max:60'],
            'perfil' => ['required', 'integer', Rule::in([User::PERFIL_SUPERADMIN, User::PERFIL_EJECUTIVO])],
            'puede_gestionar_frases' => ['sometimes', 'boolean'],
            'activo' => ['sometimes', 'boolean'],
            'comision_porcentaje' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];

        if ($esNuevo) {
            $reglas['username'] = ['required', 'string', 'max:20', 'alpha_dash', 'unique:users,username'];
            $reglas['password'] = $this->passwordRules(required: true);
        } else {
            $reglas['password'] = $this->passwordRules(required: false);
        }

        return $reglas;
    }

    /**
     * @return array<int, mixed>
     */
    private function passwordRules(bool $required): array
    {
        $rules = [
            $required ? 'required' : 'nullable',
            'confirmed',
            'max:'.self::PASSWORD_MAX_LENGTH,
            Password::min(8)->letters()->numbers(),
        ];

        return $rules;
    }

    private function normalizarComisionPorcentaje(mixed $valor): ?float
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        $pct = round((float) $valor, 2);

        return $pct > 0 ? $pct : null;
    }
}
