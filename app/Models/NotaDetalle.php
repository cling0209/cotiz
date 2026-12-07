<?php

namespace App\Models;

use App\Support\AgileDescripcion;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotaDetalle extends Model
{
    protected $table = 'notasdetalle';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'nronota', 'prod_item', 'prod_valor', 'cantidad', 'fechahora',
        'orden', 'prod_valor_costo', 'prod_item_agile', 'prod_descripcion_agile',
        'prod_descripcion_maestro', 'observacion', 'observacion_cliente', 'imagen_ref',
        'excluir_comision', 'envio_dex_unitario',
    ];

    protected function casts(): array
    {
        return [
            'fechahora' => 'datetime',
            'excluir_comision' => 'boolean',
            'envio_dex_unitario' => 'integer',
        ];
    }

    public function nota(): BelongsTo
    {
        return $this->belongsTo(Nota::class, 'nronota', 'nronota');
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Maeprod::class, 'prod_item', 'prod_item');
    }

    public function codigoProducto(): string
    {
        return trim((string) ($this->prod_item ?? ''));
    }

    public function resolveProducto(): ?Maeprod
    {
        $codigo = $this->codigoProducto();

        return $codigo !== '' ? Maeprod::encontrarPorCodigo($codigo) : null;
    }

    /** Foto de la referencia web aplicada (ruta relativa a products.image_base_url). */
    public function imagenRefUrl(): string
    {
        $ruta = trim((string) ($this->imagen_ref ?? ''));
        $base = rtrim((string) config('products.image_base_url'), '/');

        return $ruta !== '' && $base !== '' ? $base.'/'.ltrim($ruta, '/') : '';
    }

    public function lineTotal(): int
    {
        return $this->prod_valor * $this->cantidad;
    }

    public function descripcionMaestroVisible(): string
    {
        $maestro = trim((string) ($this->prod_descripcion_maestro ?? ''));
        if ($maestro !== '') {
            return $maestro;
        }

        return trim((string) ($this->prod_descripcion_agile ?? ''));
    }

    protected function prodDescripcionAgile(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => AgileDescripcion::paraDetalle($value),
        );
    }

    protected function prodDescripcionMaestro(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => AgileDescripcion::paraDetalle($value),
        );
    }
}
