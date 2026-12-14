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

    /** "1,40 m" y "1.40" son la misma medida. */
    public static function normalizarMedida(?string $m): ?string
    {
        $m = mb_strtolower(trim((string) $m));
        if ($m === '') return null;
        $m = str_replace(',', '.', $m);
        return preg_replace('/\s+|m(ts?)?\.?$/u', '', $m) ?: null;
    }

    /** La fila de prefabricados de un producto en esa medida, o null. */
    public static function filaDe(int $productoId, ?string $medida): ?self
    {
        $m = self::normalizarMedida($medida);

        return self::where('activo', true)
            ->whereHas('productos', fn ($p) => $p->where('productos.id', $productoId))
            ->get()
            ->first(fn ($f) => self::normalizarMedida($f->medida) === $m);
    }

    /**
     * La fila del producto en esa medida; si no existe, se crea en 0 con el
     * nombre del producto (usuario, 2026-12-14: lo que sale del taller entra
     * solo a su fila, sin escogerla de una lista).
     */
    public static function filaParaProducto(int $productoId, ?string $medida, ?int $creadoPor = null): self
    {
        if ($fila = self::filaDe($productoId, $medida)) return $fila;

        $nombre = Producto::whereKey($productoId)->value('nombre') ?? 'Producto';
        $fila = self::create([
            'nombre'     => $nombre,
            'medida'     => trim((string) $medida) ?: null,
            'cantidad'   => 0,
            'activo'     => true,
            'creado_por' => $creadoPor,
        ]);
        $fila->productos()->sync([$productoId]);

        return $fila;
    }

    /** ¿Bajó del mínimo? Sin mínimo puesto nunca avisa. */
    public function bajoMinimo(): bool
    {
        return $this->stock_minimo > 0 && $this->cantidad < $this->stock_minimo;
    }
}
