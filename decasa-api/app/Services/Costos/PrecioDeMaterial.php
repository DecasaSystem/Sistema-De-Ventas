<?php

namespace App\Services\Costos;

use App\Models\FichaTecnica;
use App\Models\Material;
use Illuminate\Support\Facades\DB;

/**
 * Cambiar un material (precio, nombre o unidad) y llevar el cambio a todas las recetas que lo
 * usan. Una sola puerta: Costos → Materiales y la factura de Compras (mejora 5, usuario
 * 2026-12-04) pasan por aquí, así que la cuenta, el historial del material y el de cada
 * receta salen iguales vengan de donde vengan.
 */
class PrecioDeMaterial
{
    /**
     * @param  array   $data    campos validados del material (precio_unitario obligatorio)
     * @param  string  $origen  de dónde vino, para el historial de las recetas ("" = Materiales)
     * @return int  recetas que cambiaron
     */
    public static function aplicar(Material $material, array $data, ?int $usuarioId, string $origen = ''): int
    {
        $precioAnterior = (float) $material->precio_unitario;
        $precioNuevo    = (float) $data['precio_unitario'];
        $nombreAnterior = $material->nombre;
        $unidadAnterior = $material->unidad;

        // La unidad que ve el cotizador sigue a la escrita (antes se quedaba con la vieja)
        if (array_key_exists('unidad', $data) && $data['unidad'] !== $unidadAnterior
            && \App\Support\Esquema::columna('materiales', 'unidad_norm')) {
            $data['unidad_norm'] = \App\Support\UnidadMaterial::normalizar($data['unidad']);
        }

        return DB::transaction(function () use ($material, $data, $precioNuevo, $precioAnterior, $nombreAnterior, $unidadAnterior, $usuarioId, $origen) {
            // Se buscan antes del cambio: los que no tienen material_id todavía se
            // reconocen por el nombre que tenían ANTES (si no, un renombre los soltaría).
            $items = self::itemsDe($material->id, $nombreAnterior);

            $material->update($data);

            $renombrado = trim($material->nombre) !== trim($nombreAnterior);
            if ($precioNuevo === $precioAnterior && ! $renombrado && $material->unidad === $unidadAnterior) {
                return 0;
            }

            $fichaIds      = (clone $items)->distinct()->pluck('ficha_tecnica_id');
            $subtotalAntes = (float) (clone $items)->sum('subtotal');
            $cantidadTotal = (float) (clone $items)->sum('cantidad');

            if ($precioNuevo !== $precioAnterior) {
                DB::table('material_precio_historial')->insert([
                    'material_id'         => $material->id,
                    'material_nombre'     => $material->nombre,
                    'precio_anterior'     => $precioAnterior,
                    'precio_nuevo'        => $precioNuevo,
                    'productos_afectados' => $fichaIds->count(),
                    'impacto_total'       => round($cantidadTotal * $precioNuevo - $subtotalAntes, 2),
                    'usuario_id'          => $usuarioId,
                    'created_at'          => now(),
                ]);
            }

            $campos = [
                'material_id'     => $material->id,
                'descripcion'     => trim($material->nombre),
                'precio_unitario' => $precioNuevo,
                'subtotal'        => DB::raw('ROUND(cantidad * ' . $precioNuevo . ', 2)'),
                'updated_at'      => now(),
            ];
            // La unidad de cada ítem viene del Excel y puede variar; solo se pisa si la cambiaron aquí
            if ($material->unidad !== $unidadAnterior) $campos['unidad'] = $material->unidad;

            $items->update($campos);

            $motivo = $precioNuevo !== $precioAnterior
                ? 'Precio de ' . $material->nombre . ': ' . self::pesos($precioAnterior) . ' → ' . self::pesos($precioNuevo)
                : 'Se cambió el material ' . $material->nombre;
            if ($origen !== '') $motivo .= " ({$origen})";

            FichaTecnica::recalcularVarias($fichaIds->all(), $motivo);

            return $fichaIds->count();
        });
    }

    /**
     * Ítems de material de las fichas que son de este material: los enlazados por id y,
     * mientras queden ítems viejos sin enlazar, los que se llaman igual.
     */
    public static function itemsDe(int $materialId, string $nombre, string $alias = 'ficha_tecnica_items')
    {
        $tabla = $alias === 'ficha_tecnica_items' ? $alias : "ficha_tecnica_items as {$alias}";

        return DB::table($tabla)
            ->where("{$alias}.es_mano_obra", false)
            ->where(function ($q) use ($alias, $materialId, $nombre) {
                $q->where("{$alias}.material_id", $materialId)
                  ->orWhere(function ($q) use ($alias, $nombre) {
                      $q->whereNull("{$alias}.material_id")
                        ->whereRaw("LOWER(TRIM({$alias}.descripcion)) = ?", [mb_strtolower(trim($nombre))]);
                  });
            });
    }

    public static function pesos(float $n): string
    {
        return '$' . number_format($n, 0, ',', '.');
    }
}
