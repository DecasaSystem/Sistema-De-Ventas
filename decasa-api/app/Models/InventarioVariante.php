<?php

namespace App\Models;

use App\Models\Concerns\LlevaKardex;
use Illuminate\Database\Eloquent\Model;

class InventarioVariante extends Model
{
    // Todo cambio de saldo queda en el kardex (App\Support\RegistroKardex).
    use LlevaKardex;

    public static function kardexDefinicion(): array
    {
        return [
            'nivel'  => 'variante',
            'llave'  => ['variante_id' => 'variante_id', 'tienda_id' => 'tienda_id'],
            'campos' => ['cantidad_disponible' => 'disponible', 'cantidad_reservada' => 'reservada'],
        ];
    }

    protected $table    = 'inventario_variantes';
    public    $timestamps = false;

    protected $fillable = ['variante_id', 'tienda_id', 'cantidad_disponible', 'cantidad_reservada', 'stock_minimo'];

    public function variante()
    {
        return $this->belongsTo(ProductoVariante::class, 'variante_id');
    }

    public function tienda()
    {
        return $this->belongsTo(Tienda::class);
    }
}
