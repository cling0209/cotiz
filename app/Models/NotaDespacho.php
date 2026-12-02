<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotaDespacho extends Model
{
    protected $table = 'nota_despachos';

    protected $primaryKey = 'nronota';

    public $incrementing = false;

    protected $keyType = 'int';

    public const ESTADOS_ENTREGA = [
        'ENTREGADO',
        'EN TRANSITO',
        'EN RETIRO',
        'EN HUB',
        'EN HUB DESTINO',
        'ENTREGADO CON ERROR DE PRODUCTO O PENDIENTE',
        'DEVOLUCION',
        'NO ENTREGADO',
        'ANULADA',
    ];

    protected $fillable = [
        'nronota',
        'orden_envio',
        'factura_guia',
        'bultos',
        'estado_entrega',
        'fecha_entrega_real',
        'observaciones_entrega',
        'actualizado_por',
    ];

    protected function casts(): array
    {
        return [
            'nronota' => 'integer',
            'bultos' => 'integer',
            'fecha_entrega_real' => 'date',
        ];
    }

    public function nota(): BelongsTo
    {
        return $this->belongsTo(Nota::class, 'nronota', 'nronota');
    }
}
