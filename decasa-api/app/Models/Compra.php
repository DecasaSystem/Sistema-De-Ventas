<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una fila de la lista de compras: nace como pedido ("hay que comprar 4
 * taladros") y la misma fila se completa cuando alguien la compra. No es un
 * catálogo con historial aparte — es una tarea que cambia de estado.
 */
class Compra extends Model
{
    protected $table = 'compras';

    protected $fillable = [
        'item', 'cantidad', 'notas', 'solicitado_por_id',
        'estado', 'comprador_nombre', 'precio', 'fecha_compra',
        'factura_foto_url', 'registrado_por_id', 'orden_compra_id',
        'material_id', 'cantidad_material', 'precio_material_actualizado',
    ];

    protected function casts(): array
    {
        return [
            'precio'       => 'decimal:2',
            'fecha_compra' => 'date',
        ];
    }

    public function solicitante()
    {
        return $this->belongsTo(Usuario::class, 'solicitado_por_id');
    }

    /** El material de Costos que se compró (opcional). */
    public function material()
    {
        return $this->belongsTo(Material::class);
    }

    /** La orden de compra a la que se pasó esta solicitud (ciclo de compras, 2026-12-22). */
    public function ordenCompra()
    {
        return $this->belongsTo(OrdenCompra::class, 'orden_compra_id');
    }

    public function registradoPor()
    {
        return $this->belongsTo(Usuario::class, 'registrado_por_id');
    }

    public function estaComprado(): bool
    {
        return $this->estado === 'comprado';
    }
}
