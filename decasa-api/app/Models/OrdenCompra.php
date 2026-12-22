<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * Una orden de compra al proveedor (ciclo de compras, auditoría ERP Fase 2; usuario 2026-12-22).
 * Las cuentas viven en `Services/Compras/CicloDeCompras`: aquí solo los datos.
 *
 * Estados: por_aprobar (pasa del tope y espera al supervisor) → aprobada (lista para mandarla y
 * recibir) → parcial (llegó una parte) → recibida (llegó todo). Una abierta se puede cerrar con
 * motivo (lo que falta ya no va a llegar) o anular si no ha llegado nada.
 */
class OrdenCompra extends Model
{
    use Auditable;

    protected $table = 'ordenes_compra';

    public const POR_APROBAR = 'por_aprobar';
    public const APROBADA    = 'aprobada';
    public const PARCIAL     = 'parcial';
    public const RECIBIDA    = 'recibida';
    public const CERRADA     = 'cerrada';
    public const ANULADA     = 'anulada';

    /** Las que todavía esperan mercancía. */
    public const ABIERTAS = [self::POR_APROBAR, self::APROBADA, self::PARCIAL];

    protected $fillable = [
        'numero', 'proveedor_id', 'proveedor_nombre', 'estado', 'fecha_entrega', 'dias_credito',
        'total', 'notas', 'creada_por', 'aprobada_por', 'aprobada_at', 'enviada_at',
        'cerrada_por', 'cerrada_at', 'motivo_cierre',
    ];

    protected function casts(): array
    {
        return [
            'total'         => 'decimal:2',
            'fecha_entrega' => 'date',
            'aprobada_at'   => 'datetime',
            'enviada_at'    => 'datetime',
            'cerrada_at'    => 'datetime',
        ];
    }

    public function proveedor()   { return $this->belongsTo(Proveedor::class); }
    public function items()       { return $this->hasMany(OrdenCompraItem::class)->orderBy('id'); }
    public function recepciones() { return $this->hasMany(RecepcionCompra::class)->orderBy('id'); }
    public function facturas()    { return $this->hasMany(CuentaPorPagar::class)->orderBy('id'); }
    public function creador()     { return $this->belongsTo(Usuario::class, 'creada_por'); }
    public function aprobador()   { return $this->belongsTo(Usuario::class, 'aprobada_por'); }

    public function referencia(): string
    {
        return 'OC-' . $this->numero;
    }

    public function nombreProveedor(): ?string
    {
        return $this->proveedor?->nombre ?? $this->proveedor_nombre;
    }

    public function estaAbierta(): bool
    {
        return in_array($this->estado, self::ABIERTAS, true);
    }
}
