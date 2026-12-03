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
        'fecha_salida',
        'factura_guia',
        'bultos',
        'estado_entrega',
        'fecha_entrega_real',
        'observaciones_entrega',
        'neto_resma',
        'monto_anulada',
        'sin_comision',
        'observaciones_reporte',
        'papel_fotografico',
        'papel_fotografico_cant',
        'papel_adhesivo',
        'papel_adhesivo_cant',
        'papel_magnetico',
        'papel_magnetico_cant',
        'actualizado_por',
    ];

    protected function casts(): array
    {
        return [
            'nronota' => 'integer',
            'bultos' => 'integer',
            'fecha_salida' => 'date',
            'fecha_entrega_real' => 'date',
            'neto_resma' => 'integer',
            'monto_anulada' => 'integer',
            'sin_comision' => 'integer',
            'papel_fotografico' => 'integer',
            'papel_fotografico_cant' => 'integer',
            'papel_adhesivo' => 'integer',
            'papel_adhesivo_cant' => 'integer',
            'papel_magnetico' => 'integer',
            'papel_magnetico_cant' => 'integer',
        ];
    }

    public function nota(): BelongsTo
    {
        return $this->belongsTo(Nota::class, 'nronota', 'nronota');
    }
}
