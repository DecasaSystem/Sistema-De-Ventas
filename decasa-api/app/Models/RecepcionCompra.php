<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lo que llegó de una orden de compra un día (total o parcial). */
class RecepcionCompra extends Model
{
    protected $table = 'recepciones_compra';

    protected $fillable = ['orden_compra_id', 'fecha', 'cuenta_por_pagar_id', 'fotos', 'notas', 'recibida_por'];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'fotos' => 'array'];
    }

    public function orden()      { return $this->belongsTo(OrdenCompra::class, 'orden_compra_id'); }
    public function items()      { return $this->hasMany(RecepcionCompraItem::class); }
    public function recibidaPor() { return $this->belongsTo(Usuario::class, 'recibida_por'); }
    public function factura()    { return $this->belongsTo(CuentaPorPagar::class, 'cuenta_por_pagar_id'); }
}
