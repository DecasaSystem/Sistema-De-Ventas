<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Producto extends Model
{
    use Auditable;

    const UPDATED_AT = null;

    protected $fillable = [
        'nombre',
        'categoria',
        'precio_base',
        'personalizable',
        'es_tapizado',
        'tiene_tallas',
        // Se vende en juego (unas mesas de a 2). El stock va en piezas; ver
        // la migración venta_por_juego. Se cambia por ProductoController::
        // ventaPorJuego, no por update: puede tener que convertir el stock.
        'piezas_por_juego',
        'precio_pieza',
        'descripcion',
        'foto_url',
        'foto_url_2',
        'medidas',
        'material',
        'activo',
        // Lo creó el sistema desde un prefabricado y falta ponerle precio y datos
        // (apagado hasta entonces). Ver PrefabricadoController::productoPendiente.
        'por_completar',
    ];

    /**
     * Renombrar el producto renombra sus recetas en Costos: la ficha vinculada se llama
     * como el producto (ver RecetasDeProductos::camposAlVincular). Si falla, el producto se
     * guarda igual: es un nombre de Costos, no puede tumbar Inventario.
     */
    protected static function booted(): void
    {
        static::updated(function (Producto $producto) {
            if (! $producto->wasChanged('nombre')) return;

            try {
                $ids = app(\App\Services\Costos\RecetasDeProductos::class)->renombrarRecetasDe($producto->id);
                foreach ($ids as $id) {
                    dispatch(fn () => app(\App\Services\Costos\FichaRetriever::class)->indexarFicha($id))->afterResponse();
                }
            } catch (\Throwable $e) {
                \Log::warning('Producto: no se renombraron sus recetas', ['producto' => $producto->id, 'err' => $e->getMessage()]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'precio_base'    => 'decimal:2',
            'personalizable' => 'boolean',
            'es_tapizado'    => 'boolean',
            'tiene_tallas'   => 'boolean',
            'por_completar'  => 'boolean',
            'piezas_por_juego' => 'integer',
            'precio_pieza'   => 'decimal:2',
            'activo'         => 'boolean',
        ];
    }

    /** ¿Se vende en juego de varias piezas? */
    public function seVendeEnJuego(): bool
    {
        return (int) $this->piezas_por_juego > 1;
    }

    /**
     * Piezas del juego de lo que se vende: el de la opción elegida si tiene
     * uno propio, si no el del producto. 0 si no se vende en juego.
     */
    public function piezasDelJuego(?int $configId = null): int
    {
        if (! $this->seVendeEnJuego()) return 0;
        if ($configId) {
            $propio = (int) DB::table('producto_variante_configs')
                ->where('id', $configId)->where('producto_id', $this->id)
                ->value('piezas_por_juego');
            if ($propio > 1) return $propio;
        }
        return (int) $this->piezas_por_juego;
    }

    /** Precio de una pieza suelta: el propio, o el del juego repartido. */
    public function precioPieza(): float
    {
        if ($this->precio_pieza !== null) return (float) $this->precio_pieza;
        $n = max(1, (int) $this->piezas_por_juego);
        return floor((float) $this->precio_base / $n * 100) / 100;
    }

    public function inventarios()
    {
        return $this->hasMany(Inventario::class, 'producto_id');
    }

    public function ordenItems()
    {
        return $this->hasMany(OrdenItem::class, 'producto_id');
    }
}
