<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RecepcionCompraItem extends Model
{
    protected $table = 'recepcion_compra_items';

    protected $fillable = ['recepcion_compra_id', 'orden_compra_item_id', 'cantidad', 'costo_unitario', 'material_movimiento_id'];

    protected function casts(): array
    {
        return ['cantidad' => 'decimal:4', 'costo_unitario' => 'decimal:2'];
    }

    public function item() { return $this->belongsTo(OrdenCompraItem::class, 'orden_compra_item_id'); }
}
