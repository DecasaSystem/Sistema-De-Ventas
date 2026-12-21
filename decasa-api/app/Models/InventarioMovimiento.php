<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventarioMovimiento extends Model
{
    protected $table = 'inventario_movimientos';

    /**
     * El motivo que se escribe aquí ("Entrega orden #12…") lo toma el kardex
     * para los cambios de saldo de la misma transacción (RegistroKardex).
     */
    protected static function booted(): void
    {
        static::created(fn (self $m) => \App\Support\RegistroKardex::motivoDelMovimiento(
            $m->producto_id, $m->variante_id, $m->tienda_id, $m->motivo
        ));
    }

    const UPDATED_AT = null;

    protected $fillable = [
        'producto_id',
        'tienda_id',
        'variante_id',
        'tipo',
        'cantidad',
        'motivo',
        'usuario_id',
    ];

    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function tienda()
    {
        return $this->belongsTo(Tienda::class, 'tienda_id');
    }

    public function usuario()
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function variante()
    {
        return $this->belongsTo(ProductoVariante::class, 'variante_id');
    }
}
