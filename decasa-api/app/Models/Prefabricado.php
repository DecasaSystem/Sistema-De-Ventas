<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una pieza a medio hacer que se guarda en la fábrica: el esqueleto de una
 * silla, un asiento sin tapizar… (usuario, 2026-12-11).
 *
 * No es un producto: no se vende ni se le muestra al cliente, y por eso vive
 * fuera de `productos` / `inventario` (los leen Elena, el catálogo, Nueva orden
 * y el valor del inventario). La cantidad solo se mueve con
 * App\Services\MovimientoPrefabricado, que deja el renglón del historial.
 */
class Prefabricado extends Model
{
    protected $table = 'prefabricados';

    protected $fillable = [
        'nombre',
        'etapa',
        'medida',
        'foto_url',
        'notas',
        'cantidad',
        'stock_minimo',
        'activo',
        'creado_por',
    ];

    protected function casts(): array
    {
        return [
            'cantidad'     => 'integer',
            'stock_minimo' => 'integer',
            'activo'       => 'boolean',
        ];
    }

    /** Los productos del inventario para los que sirve (puede ser ninguno). */
    public function productos()
    {
        return $this->belongsToMany(Producto::class, 'prefabricado_producto', 'prefabricado_id', 'producto_id');
    }

    public function movimientos()
    {
        return $this->hasMany(PrefabricadoMovimiento::class, 'prefabricado_id');
    }

    public function creador()
    {
        return $this->belongsTo(Usuario::class, 'creado_por');
    }

    /** ¿Bajó del mínimo? Sin mínimo puesto nunca avisa. */
    public function bajoMinimo(): bool
    {
        return $this->stock_minimo > 0 && $this->cantidad < $this->stock_minimo;
    }
}
