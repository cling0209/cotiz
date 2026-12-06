<?php

namespace App\Services;

/**
 * Resuelve proveedor ganador desde payload detalle Compra Ágil v2.
 */
class CompraAgilGanadorResolver
{
    public function __construct(
        protected CompraAgilTextoParserService $parser,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public function proveedoresAdjudicados(array $payload): array
    {
        $proveedores = is_array($payload['proveedores_cotizando'] ?? null)
            ? $payload['proveedores_cotizando']
            : [];
        $idOrdenCompra = isset($payload['id_orden_compra']) ? (int) $payload['id_orden_compra'] : null;

        // Preferir selección explícita de MP sobre coincidencia por id_oc.
        // Si no, un proveedor con id_oc = id_orden_compra (p. ej. AITRUST) podía
        // quedar como ganador aunque la UI de MP muestre otro seleccionado (Reicol).
        $porSeleccion = [];
        $porOc = [];
        foreach ($proveedores as $prov) {
            if (! is_array($prov)) {
                continue;
            }
            if ($this->tieneSeleccionExplicita($prov)) {
                $porSeleccion[] = $prov;
            } elseif ($this->coincideIdOcConOrden($prov, $idOrdenCompra)) {
                $porOc[] = $prov;
            }
        }

        if ($porSeleccion !== []) {
            return $porSeleccion;
        }

        if ($porOc !== []) {
            return $porOc;
        }

        if (count($proveedores) === 1 && is_array($proveedores[0])) {
            return [$proveedores[0]];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function tieneProveedorAdjudicado(array $payload): bool
    {
        return $this->proveedoresAdjudicados($payload) !== [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function ganadorPrincipal(array $payload): ?array
    {
        $adjudicados = $this->proveedoresAdjudicados($payload);

        return $adjudicados[0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function rutGanador(array $payload): ?string
    {
        $ganador = $this->ganadorPrincipal($payload);
        if ($ganador === null) {
            return null;
        }
        $rut = trim((string) ($ganador['rut_proveedor'] ?? ''));
        if ($rut === '') {
            return null;
        }

        return $this->parser->normalizarRut($rut);
    }

    /**
     * @param  array<string, mixed>  $prov
     */
    public function esProveedorGanador(array $prov, ?int $idOrdenCompra = null): bool
    {
        return $this->tieneSeleccionExplicita($prov)
            || $this->coincideIdOcConOrden($prov, $idOrdenCompra);
    }

    /**
     * Flag de selección del comprador en la API (plano o anidado).
     *
     * @param  array<string, mixed>  $prov
     */
    public function tieneSeleccionExplicita(array $prov): bool
    {
        if (! empty($prov['seleccion']['proveedor_seleccionado'])) {
            return true;
        }

        $flag = $prov['proveedor_seleccionado'] ?? null;
        if ($flag === null || $flag === '' || $flag === false) {
            return false;
        }

        if (is_bool($flag)) {
            return $flag;
        }

        if (is_int($flag) || is_float($flag)) {
            return (int) $flag === 1;
        }

        $str = strtolower(trim((string) $flag));

        return in_array($str, ['1', 'true', 't', 'yes', 'si', 'sí'], true);
    }

    /**
     * @param  array<string, mixed>  $prov
     */
    private function coincideIdOcConOrden(array $prov, ?int $idOrdenCompra): bool
    {
        if ($idOrdenCompra === null || $idOrdenCompra <= 0) {
            return false;
        }

        $activo = (int) ($prov['activo'] ?? 0) === 1;
        $idOc = isset($prov['id_oc']) ? (int) $prov['id_oc'] : null;

        return $activo && $idOc === $idOrdenCompra;
    }

    /**
     * ¿Este proveedor está entre los adjudicados preferidos del payload?
     *
     * @param  array<string, mixed>  $prov
     * @param  list<array<string, mixed>>  $adjudicados
     */
    public function proveedorEstaEntreAdjudicados(array $prov, array $adjudicados): bool
    {
        $rut = trim((string) ($prov['rut_proveedor'] ?? ''));
        $idCot = isset($prov['id_cotizacion']) ? (int) $prov['id_cotizacion'] : null;

        foreach ($adjudicados as $adj) {
            if (! is_array($adj)) {
                continue;
            }
            if ($rut !== '' && $this->rutsCoinciden($rut, (string) ($adj['rut_proveedor'] ?? ''))) {
                return true;
            }
            $idCotAdj = isset($adj['id_cotizacion']) ? (int) $adj['id_cotizacion'] : null;
            if ($idCot !== null && $idCot > 0 && $idCot === $idCotAdj) {
                return true;
            }
        }

        return false;
    }

    public function rutEmpresaPropia(): string
    {
        $rut = trim((string) config('cotiz.empresa_rut', ''));

        return $rut !== '' ? $this->parser->normalizarRut($rut) : '';
    }

    public function rutsCoinciden(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null || $a === '' || $b === '') {
            return false;
        }

        $na = preg_replace('/[^0-9kK]/', '', $this->parser->normalizarRut($a)) ?? '';
        $nb = preg_replace('/[^0-9kK]/', '', $this->parser->normalizarRut($b)) ?? '';

        return $na !== '' && $na === $nb;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, float>
     */
    public function preciosGanadorPorProducto(array $payload): array
    {
        $out = [];
        foreach ($this->proveedoresAdjudicados($payload) as $prov) {
            $productos = is_array($prov['productos_cotizados'] ?? null) ? $prov['productos_cotizados'] : [];
            foreach ($productos as $linea) {
                if (! is_array($linea)) {
                    continue;
                }
                $cod = trim((string) ($linea['codigo_producto'] ?? ''));
                $precio = $linea['precio_unitario'] ?? null;
                if ($cod !== '' && $precio !== null && ! isset($out[$cod])) {
                    $out[$cod] = (float) $precio;
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function codigoEstadoMp(array $payload): string
    {
        $estado = is_array($payload['estado'] ?? null) ? $payload['estado'] : [];

        return trim((string) ($estado['codigo'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function glosaEstadoMp(array $payload): string
    {
        $estado = is_array($payload['estado'] ?? null) ? $payload['estado'] : [];

        return trim((string) ($estado['glosa'] ?? ''));
    }

    /**
     * Seguimiento cerrado: deja de consultar MP.
     * Solo OC emitida (o desierta/cancelada). proveedor_seleccionado / cerrada+adjudicado
     * aún pueden cambiar en MP, así que siguen en consulta.
     *
     * @param  array<string, mixed>  $payload
     */
    public function esEstadoFinal(array $payload): bool
    {
        $codigo = $this->codigoEstadoMp($payload);

        return in_array($codigo, [
            'oc_emitida',
            'desierta',
            'cancelada',
        ], true);
    }

    /**
     * Clasificación de seguimiento (sin ganada/perdida).
     * "cerrada" = ya hay resultado visible (adjudicado / proveedor seleccionado / OC);
     * el corte de consulta lo define esEstadoFinal().
     *
     * @param  array<string, mixed>  $payload
     */
    public function resultadoPropio(array $payload): string
    {
        $codigo = $this->codigoEstadoMp($payload);

        if ($codigo === 'desierta') {
            return 'desierta';
        }
        if ($codigo === 'cancelada') {
            return 'cancelada';
        }

        if (in_array($codigo, ['oc_emitida', 'proveedor_seleccionado'], true)) {
            return 'cerrada';
        }

        if ($codigo === 'cerrada' && $this->tieneProveedorAdjudicado($payload)) {
            return 'cerrada';
        }

        return 'pendiente';
    }
}
