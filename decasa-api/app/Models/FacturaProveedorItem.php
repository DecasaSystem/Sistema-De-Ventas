<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un renglón de la factura del proveedor (la factura misma es la `CuentaPorPagar` de Finanzas).
 * Sirve para cuadrar contra la orden de compra y lo recibido, y es el historial de precio de
 * compra de cada material.
 */
class FacturaProveedorItem extends Model
{
    protected $table = 'factura_proveedor_items';

    protected $fillable = ['cuenta_por_pagar_id', 'orden_compra_item_id', 'material_id', 'cantidad', 'precio'];

    protected function casts(): array
    {
        return ['cantidad' => 'decimal:4', 'precio' => 'decimal:2'];
    }

    public function factura() { return $this->belongsTo(CuentaPorPagar::class, 'cuenta_por_pagar_id'); }
    public function item()    { return $this->belongsTo(OrdenCompraItem::class, 'orden_compra_item_id'); }
}
