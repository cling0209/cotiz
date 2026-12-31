<?php

namespace App\Models;

use App\Notifications\AdminResetPasswordNotification;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['username', 'nombre', 'apellidop', 'apellidom', 'correo', 'perfil', 'puede_gestionar_frases', 'activo', 'empresa', 'ccosto', 'password', 'comision_porcentaje'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const PERFIL_PEDIDOS = 1;

    public const PERFIL_ADMIN_CLIENTE = 2;

    public const PERFIL_SUPERADMIN = 3;

    public const PERFIL_EJECUTIVO = 4;

    public function fullName(): string
    {
        return trim(implode(' ', array_filter([
            $this->nombre,
            $this->apellidop,
            $this->apellidom,
        ])));
    }

    public function isSuperAdmin(): bool
    {
        return $this->perfil === self::PERFIL_SUPERADMIN;
    }

    public function isEjecutivo(): bool
    {
        return $this->perfil === self::PERFIL_EJECUTIVO;
    }

    public function canAccessPanel(): bool
    {
        return in_array($this->perfil, [self::PERFIL_SUPERADMIN, self::PERFIL_EJECUTIVO], true);
    }

    public function isActivo(): bool
    {
        return (bool) $this->activo;
    }

    public function puedeIngresar(): bool
    {
        return $this->isActivo() && $this->canAccessPanel();
    }

    public function isAdmin(): bool
    {
        return $this->canAccessPanel();
    }

    public function canAccessCompraAgilAnalisis(): bool
    {
        return $this->username === 'admin'
            && config('cotiz.mercadopublico.analisis_admin_habilitado', false);
    }

    /**
     * Buscar oportunidades en Mercado Público.
     * Cualquier superadministrador si MERCADOPUBLICO_ANALISIS_ADMIN=true (sitio que busca).
     */
    public function canAccessOportunidades(): bool
    {
        return $this->isSuperAdmin()
            && config('cotiz.mercadopublico.analisis_admin_habilitado', false);
    }

    /**
     * Ver y gestionar palabras clave de oportunidades.
     * Solo en el sitio de búsqueda (MERCADOPUBLICO_ANALISIS_ADMIN=true).
     */
    public function canAccessPalabrasClave(): bool
    {
        return $this->isSuperAdmin()
            && config('cotiz.mercadopublico.analisis_admin_habilitado', false);
    }

    /**
     * Ver listado de oportunidades (incluye las sincronizadas desde el sitio con análisis).
     * Superadministradores y ejecutivos (solo listado / Ir a cotizar; buscar requiere canAccessOportunidades).
     */
    public function canVerOportunidades(): bool
    {
        return $this->isSuperAdmin() || $this->isEjecutivo();
    }

    public function canAccessCompraAgilResultados(): bool
    {
        return in_array($this->perfil, [self::PERFIL_SUPERADMIN, self::PERFIL_ADMIN_CLIENTE], true)
            && config('cotiz.mercadopublico.resultados_admin_habilitado', true);
    }

    /**
     * Reporte de comisiones en Resultados Compra Ágil.
     * Solo superadmin y admin cliente.
     */
    public function canAccessCompraAgilComisiones(): bool
    {
        return $this->canAccessCompraAgilResultados()
            && in_array($this->perfil, [self::PERFIL_SUPERADMIN, self::PERFIL_ADMIN_CLIENTE], true);
    }

    /**
     * Cambiar el factor de precio venta de una nota.
     * Con región (factor fijado por zona) solo superadmin y admin cliente; sin región, cualquiera.
     */
    public function puedeCambiarFactorNota(Nota $nota): bool
    {
        if (! $nota->tieneFactorPorRegion()) {
            return true;
        }

        return $this->esAdminFactor();
    }

    public function esAdminFactor(): bool
    {
        return $this->isSuperAdmin()
            || $this->perfil === self::PERFIL_ADMIN_CLIENTE;
    }

    /**
     * Único valor al que un usuario sin permiso libre puede llevar el factor: el de la región,
     * cuando la nota quedó con otro. Null si no corresponde ofrecer la corrección.
     */
    public function factorCorreccionNota(Nota $nota): ?float
    {
        return $this->puedeCambiarFactorNota($nota) ? null : $nota->factorCorreccionPorRegion();
    }

    /** Marcar líneas «sin comisión» en cotización ganada/aceptada. */
    public function canMarcarLineaSinComision(): bool
    {
        return $this->isSuperAdmin()
            || $this->perfil === self::PERFIL_ADMIN_CLIENTE;
    }

    /**
     * % propio de comisión (ej. 14). Null = default config (20%).
     * Comisión (utilidad): ese % sobre la utilidad. La primera Comisión lo aplica sobre venta 1.2.
     */
    public function comisionPorcentajeCustom(): ?float
    {
        if ($this->comision_porcentaje === null || $this->comision_porcentaje === '') {
            return null;
        }

        $pct = (float) $this->comision_porcentaje;

        return $pct > 0 ? $pct : null;
    }

    /**
     * Agregar/quitar frases de vinculación Agile en productos.
     * Superadmin siempre; ejecutivo solo si se le otorgó el permiso en Usuarios.
     */
    public function canManageMaeprodFrases(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->isEjecutivo() && (bool) $this->puede_gestionar_frases;
    }

    public function getEmailForPasswordReset(): string
    {
        return (string) ($this->correo ?? '');
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new AdminResetPasswordNotification($token));
    }

    public function getEmailAttribute(): ?string
    {
        return $this->correo;
    }

    public function setEmailAttribute(?string $value): void
    {
        $this->attributes['correo'] = $value;
    }

    public function getNameAttribute(): string
    {
        return $this->fullName() ?: $this->username;
    }

    public function perfilLabel(): string
    {
        return match ($this->perfil) {
            self::PERFIL_SUPERADMIN => 'Superadmin',
            self::PERFIL_EJECUTIVO => 'Ejecutivo',
            self::PERFIL_ADMIN_CLIENTE => 'Admin cliente',
            self::PERFIL_PEDIDOS => 'Pedidos',
            default => 'Perfil '.$this->perfil,
        };
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'perfil' => 'integer',
            'puede_gestionar_frases' => 'boolean',
            'activo' => 'boolean',
            'comision_porcentaje' => 'decimal:2',
        ];
    }
}
