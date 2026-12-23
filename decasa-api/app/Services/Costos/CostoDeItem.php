<?php

namespace App\Services\Costos;

use App\Models\FichaTecnica;
use App\Models\OrdenItem;
use App\Support\Esquema;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * El costo de fabricación de un producto vendido (mejoras 1 y 2 del análisis de Costos,
 * usuario 2026-12-04).
 *
 * 1. **Por medida.** La receta que vale es la de la medida que se vendió
 *    (`orden_items.combo_config_id` = `fichas_tecnicas.variante_config_id`); si esa medida no
 *    tiene receta, la general del producto; si tampoco, el promedio de las que tenga. Antes
 *    Finanzas promediaba todas las del producto: la cama de 1.40 costaba como el promedio de
 *    la 1.40, la 1.60 y la plantilla.
 * 2. **Congelado el día de la venta.** Cada renglón guarda lo que costaba fabricarlo ese día
 *    (`costo_unitario`, `costo_materiales_unitario`, de qué receta salió). Si mañana sube la
 *    espuma, el margen de lo que ya se vendió no cambia. Lo que no tiene costo congelado (lo
 *    vendido antes de esto) sigue con el de la receta de hoy.
 *
 * "Materiales" incluye el desperdicio (es material que se compra); la mano de obra no, porque
 * Finanzas ya la cuenta en la nómina real. `costo_unitario` es el costo completo de la receta.
 */
class CostoDeItem
{
    public static function hayCongelado(): bool
    {
        return Esquema::columna('orden_items', 'costo_unitario');
    }

    /**
     * Las recetas con costo de varios productos, en una sola consulta:
     * [producto_id => fichas en orden de id]. Para pasárselas a recetaDe() cuando se
     * recorre una lista larga (margen de lo vendido).
     */
    public static function fichasDe(array $productoIds): array
    {
        if (! Esquema::columna('fichas_tecnicas', 'producto_id')) return [];

        $cols = ['id', 'producto_id', 'costo_total', 'costo_materiales'];
        if (FichaTecnica::hayExtras()) $cols[] = 'costo_desperdicio';
        if (Esquema::columna('fichas_tecnicas', 'variante_config_id')) $cols[] = 'variante_config_id';

        $ids = array_values(array_unique(array_map('intval', $productoIds)));
        if (! $ids) return [];

        return FichaTecnica::vigentes(DB::table('fichas_tecnicas'))
            ->whereIntegerInRaw('producto_id', $ids)
            ->where('costo_total', '>', 0)
            ->orderBy('id')
            ->get($cols)
            ->groupBy('producto_id')
            ->all();
    }

    /**
     * La receta de un producto en una medida: [ficha_id, costo_total, costo_materiales]
     * por unidad, o null si el producto no tiene ninguna con costo. `$cargadas`: lo de
     * fichasDe(), para no preguntar otra vez.
     */
    public static function recetaDe(?int $productoId, ?int $configId, ?array $cargadas = null): ?array
    {
        if (! $productoId || ! Esquema::columna('fichas_tecnicas', 'producto_id')) return null;

        $conDesp = FichaTecnica::hayExtras();
        $hayVersiones = Esquema::columna('fichas_tecnicas', 'variante_config_id');

        $fichas = ($cargadas ?? self::fichasDe([$productoId]))[$productoId] ?? null;
        if (! $fichas || $fichas->isEmpty()) return null;


        $mat = fn ($f) => round((float) $f->costo_materiales + ($conDesp ? (float) $f->costo_desperdicio : 0), 2);

        $elegida = null;
        if ($hayVersiones) {
            $elegida = ($configId ? $fichas->firstWhere('variante_config_id', $configId) : null)
                ?? $fichas->whereNull('variante_config_id')->first();
        } else {
            $elegida = $fichas->first();
        }

        if ($elegida) {
            return ['ficha_id' => (int) $elegida->id, 'costo' => round((float) $elegida->costo_total, 2), 'materiales' => $mat($elegida)];
        }

        // Ni la medida ni la general: el promedio de las medidas que sí tienen receta
        return [
            'ficha_id'   => null,
            'costo'      => round((float) $fichas->avg('costo_total'), 2),
            'materiales' => round((float) $fichas->avg($mat), 2),
        ];
    }

    /**
     * Congela el costo de un renglón al crearse. No toca restauraciones (no tienen receta),
     * obsequios con producto sí (cuestan igual aunque se regalen), ni lo que ya traiga costo
     * (una consulta de costo respondida). Nunca frena la venta: si algo falla, se queda sin costo.
     */
    public static function congelar(OrdenItem $item, bool $forzar = false): void
    {
        if (! self::hayCongelado() || $item->es_restauracion) return;
        if (! $forzar && $item->costo_unitario !== null) return;

        try {
            $r = self::recetaDe($item->producto_id ? (int) $item->producto_id : null, $item->combo_config_id ? (int) $item->combo_config_id : null);
        } catch (\Throwable $e) {
            \Log::warning('CostoDeItem::congelar', ['err' => $e->getMessage()]);
            return;
        }

        $item->costo_unitario            = $r['costo'] ?? null;
        $item->costo_materiales_unitario = $r['materiales'] ?? null;
        $item->costo_ficha_id            = $r['ficha_id'] ?? null;
        $item->costo_congelado_at        = $r ? now() : null;
    }

    /**
     * Una cotización o un borrador que pasa a venta: el costo que vale es el de hoy, no el del
     * día en que se cotizó. Lo que vino de una consulta de costo (costo sin receta) se respeta.
     */
    public static function recongelarOrden(int $ordenId): void
    {
        if (! self::hayCongelado()) return;

        OrdenItem::where('orden_id', $ordenId)->get()->each(function (OrdenItem $item) {
            if ($item->costo_unitario !== null && $item->costo_ficha_id === null) return;
            self::congelar($item, true);
            $item->saveQuietly();
        });
    }

    /**
     * Para Finanzas: agrega a una consulta sobre `orden_items as {$oi}` lo necesario y devuelve
     * la expresión SQL del costo de MATERIALES por unidad (congelado, o el de la receta de la
     * medida, o la general, o el promedio del producto). NULL = sin receta.
     */
    public static function sqlMateriales(Builder $q, string $oi = 'oi'): string
    {
        $conDesp = FichaTecnica::hayExtras();
        $mat = $conDesp ? 'costo_materiales + costo_desperdicio' : 'costo_materiales';
        $hayVersiones = Esquema::columna('fichas_tecnicas', 'variante_config_id');
        $base = fn () => FichaTecnica::vigentes(DB::table('fichas_tecnicas'))
            ->whereNotNull('producto_id')->where('costo_materiales', '>', 0);

        // El promedio de todas (lo de antes), como último recurso
        $q->leftJoinSub($base()->groupBy('producto_id')->selectRaw("producto_id, AVG($mat) AS costo"),
            'cf_todas', 'cf_todas.producto_id', '=', "$oi.producto_id");
        $partes = [];

        // Un congelado en 0 (receta solo de mano de obra) no es "sin receta", pero Finanzas
        // nunca contó recetas sin materiales: se trata igual que antes.
        if (self::hayCongelado()) $partes[] = "NULLIF($oi.costo_materiales_unitario, 0)";

        if ($hayVersiones && Esquema::columna('orden_items', 'combo_config_id')) {
            $q->leftJoinSub($base()->whereNotNull('variante_config_id')->groupBy('producto_id', 'variante_config_id')
                    ->selectRaw("producto_id, variante_config_id, AVG($mat) AS costo"),
                'cf_medida', function ($j) use ($oi) {
                    $j->on('cf_medida.producto_id', '=', "$oi.producto_id")
                      ->on('cf_medida.variante_config_id', '=', "$oi.combo_config_id");
                });
            $q->leftJoinSub($base()->whereNull('variante_config_id')->groupBy('producto_id')
                    ->selectRaw("producto_id, AVG($mat) AS costo"),
                'cf_general', 'cf_general.producto_id', '=', "$oi.producto_id");
            $partes[] = 'cf_medida.costo';
            $partes[] = 'cf_general.costo';
        }
        $partes[] = 'cf_todas.costo';

        // SQLite no acepta COALESCE con un solo argumento
        return count($partes) === 1 ? $partes[0] : 'COALESCE(' . implode(', ', $partes) . ')';
    }
}
