<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un renglón de la orden de compra: qué, cuánto, a qué precio, y cuánto ha llegado y se ha facturado. */
class OrdenCompraItem extends Model
{
    protected $table = 'orden_compra_items';

    protected $fillable = [
        'orden_compra_id', 'material_id', 'compra_id', 'descripcion', 'unidad', 'cantidad', 'precio',
        'cantidad_recibida', 'cantidad_facturada', 'precio_facturado',
    ];

    protected function casts(): array
    {
        return [
            'cantidad'           => 'decimal:4',
            'precio'             => 'decimal:2',
            'cantidad_recibida'  => 'decimal:4',
            'cantidad_facturada' => 'decimal:4',
            'precio_facturado'   => 'decimal:2',
        ];
    }

    public function orden()    { return $this->belongsTo(OrdenCompra::class, 'orden_compra_id'); }
    public function material() { return $this->belongsTo(Material::class); }

    public function falta(): float
    {
        return max(0.0, round((float) $this->cantidad - (float) $this->cantidad_recibida, 4));
    }
}
