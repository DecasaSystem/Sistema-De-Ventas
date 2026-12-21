<?php

namespace App\Models;

use App\Models\Concerns\LlevaKardex;
use Illuminate\Database\Eloquent\Model;

class Inventario extends Model
{
    // Todo cambio de saldo queda en el kardex (App\Support\RegistroKardex).
    use LlevaKardex;

    public static function kardexDefinicion(): array
    {
        return [
            'nivel'  => 'producto',
            'llave'  => ['producto_id' => 'producto_id', 'tienda_id' => 'tienda_id'],
            'campos' => ['cantidad_disponible' => 'disponible', 'cantidad_reservada' => 'reservada'],
        ];
    }

    protected $table = 'inventario';

    public $timestamps = false;

    protected $fillable = [
        'producto_id',
        'tienda_id',
        'cantidad_disponible',
        'cantidad_reservada',
        'stock_minimo',
    ];

    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function tienda()
    {
        return $this->belongsTo(Tienda::class, 'tienda_id');
    }
}
