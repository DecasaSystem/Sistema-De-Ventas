<?php

namespace App\Models;

use App\Models\Concerns\LlevaKardex;
use Illuminate\Database\Eloquent\Model;

class InventarioVarianteConfig extends Model
{
    // Todo cambio de saldo queda en el kardex (App\Support\RegistroKardex).
    use LlevaKardex;

    public static function kardexDefinicion(): array
    {
        return [
            'nivel'  => 'medida',
            'llave'  => ['config_id' => 'config_id', 'tienda_id' => 'tienda_id'],
            'campos' => ['cantidad_disponible' => 'disponible', 'cantidad_reservada' => 'reservada'],
        ];
    }

    protected $table    = 'inventario_variante_configs';
    protected $fillable = ['config_id', 'tienda_id', 'cantidad_disponible', 'cantidad_reservada'];

    public function config()
    {
        return $this->belongsTo(ProductoVarianteConfig::class, 'config_id');
    }
}
