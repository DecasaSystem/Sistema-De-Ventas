<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Una nota crédito hecha desde el sistema contra una factura electrónica. */
class NotaCreditoElectronica extends Model
{
    protected $table = 'notas_credito_electronicas';

    /** Cómo los llama Alegra (Colombia) y cómo se le dicen a la gente. */
    public const TIPOS = [
        'VOID_ELECTRONIC_INVOICE'          => 'Anular la factura',
        'PARTIALL_DEVOLUTION'              => 'Devolución de parte de lo facturado',
        'REDUCTION_DISCOUNT_PARTIAL_TOTAL' => 'Rebaja o descuento',
        'OTHER'                            => 'Otro',
    ];

    /** Las que ya cuentan contra la factura (o pueden contar: incierta = no se sabe). */
    public const VIGENTES = ['enviando', 'borrador_alegra', 'emitida', 'pendiente_dian', 'incierta'];

    protected $fillable = ['factura_electronica_id', 'orden_id', 'tipo', 'motivo', 'total', 'estado', 'modo', 'alegra_id',
                           'numero', 'cufe', 'estado_dian', 'envio', 'respuesta', 'error', 'usuario_id', 'emitida_at'];

    protected function casts(): array
    {
        return [
            'total'      => 'decimal:2',
            'envio'      => 'array',
            'respuesta'  => 'array',
            'emitida_at' => 'datetime',
        ];
    }

    public function factura() { return $this->belongsTo(FacturaElectronica::class, 'factura_electronica_id'); }
    public function usuario() { return $this->belongsTo(Usuario::class); }
}
