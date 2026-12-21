<?php

namespace App\Models;

use App\Models\Concerns\LlevaKardex;
use Illuminate\Database\Eloquent\Model;

class InventarioVarianteCombinacion extends Model
{
    // Todo cambio de saldo queda en el kardex (App\Support\RegistroKardex).
    use LlevaKardex;

    public static function kardexDefinicion(): array
    {
        return [
            'nivel'  => 'combinacion',
            'llave'  => ['variante_id' => 'variante_id', 'config_id' => 'config_id', 'tienda_id' => 'tienda_id'],
            'campos' => ['cantidad_disponible' => 'disponible', 'cantidad_reservada' => 'reservada'],
        ];
    }

    protected $table = 'inventario_variante_combinaciones';

    protected $fillable = [
        'variante_id',
        'config_id',
        'tienda_id',
        'cantidad_disponible',
        'cantidad_reservada',
    ];

    public function variante()
    {
        return $this->belongsTo(ProductoVariante::class, 'variante_id');
    }

    public function config()
    {
        return $this->belongsTo(ProductoVarianteConfig::class, 'config_id');
    }
}
