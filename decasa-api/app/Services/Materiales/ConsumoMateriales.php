<?php

namespace App\Services\Materiales;

use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\Produccion;
use App\Services\Costos\CostoDeItem;
use App\Support\Esquema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Las existencias de materiales se mueven solas con Producción, según la receta de Costos
 * (usuario, 2026-12-22: "conectarlo con producción y con costos… cuando se mande a hacer o a
 * producir más para los almacenes, o se marque como terminado, se baje; y la opción de ponerlo a
 * mano; que se active y desactive lo automático").
 *
 * Es la misma idea de las telas (ConsumoTelas), con la receta en vez del consumo por producto:
 *  - Al mandar una pieza al taller (orden que se confirma o se edita, o "Producir" para la
 *    Reserva) se APARTA lo que dice su receta, multiplicado por la cantidad.
 *  - Al terminar la pieza (listo, entregado o entra a la Reserva) se DESCUENTA lo apartado
 *    (MovimientoMaterial::consumo, queda en el libro del material).
 *  - Si la pieza o la orden se cancela, o entra a Prefabricados, se SUELTA. Lo que entra a
 *    Prefabricados todavía no es un mueble: el material se descuenta cuando se termine el mueble
 *    que lo use, igual que la tela. Así nada se cuenta dos veces.
 *
 * Qué receta: la misma que ya pone el costo de la venta (`CostoDeItem`): la congelada en el
 * renglón (`costo_ficha_id`) o la de la medida vendida, o la general del producto. Sin receta (o
 * con el promedio de varias, que no es ninguna en concreto) no se aparta nada. De la receta solo
 * cuentan los renglones enlazados a un material que lleva existencias; la mano de obra no.
 *
 * Qué piezas: lo que va al taller con producto del catálogo para fabricarse (para fabricar,
 * personalizado). Un cambio de tela (retapizar) no lleva la receta entera: no aparta materiales.
 *
 * Interruptor `materiales_consumo_auto` (de fábrica apagado). Apagado, aquí no se mueve nada y
 * apagarlo suelta lo apartado; las entradas, salidas y conteos a mano funcionan siempre.
 * Prenderlo no aparta lo que ya estaba en el taller (igual que las telas): eso se descuenta a mano.
 *
 * Nunca frena una venta ni una producción: si no alcanza, se aparta igual y lo libre queda en
 * negativo, que es como se ve que falta comprar.
 */
class ConsumoMateriales
{
    public const CLAVE = 'materiales_consumo_auto';

    private const PRODUCCION_TERMINADA = ['listo', 'entregado', 'en_reserva'];
    private const ORDEN_SIN_RESERVA = ['cotizacion', 'borrador', 'cancelado'];

    private static ?bool $cacheActivo = null;

    public static function activo(): bool
    {
        if (self::$cacheActivo !== null) return self::$cacheActivo;
        if (! Schema::hasTable('configuracion') || ! Schema::hasTable('material_reservas')) {
            return self::$cacheActivo = false;
        }

        return self::$cacheActivo = DB::table('configuracion')->where('clave', self::CLAVE)->value('valor') === '1';
    }

    /** Prende o apaga lo automático. Apagarlo suelta todo lo apartado; devuelve cuántos renglones soltó. */
    public static function definir(bool $activo): int
    {
        return DB::transaction(function () use ($activo) {
            DB::table('configuracion')->updateOrInsert(['clave' => self::CLAVE], ['valor' => $activo ? '1' : '0']);
            self::$cacheActivo = $activo;
            if ($activo) return 0;

            $vivas = DB::table('material_reservas')->where('estado', 'apartada')->get();
            self::liberar($vivas);
            return $vivas->count();
        });
    }

    public static function olvidarCache(): void
    {
        self::$cacheActivo = null;
    }

    // ── Qué necesita cada pieza ──────────────────────────────────────────────

    /**
     * @return array{ficha_id: int, lineas: array<int, float>, detalle: string}|null  lineas: material_id => cantidad
     */
    public static function necesidadDe(OrdenItem $item): ?array
    {
        if (! $item->producto_id || ! $item->vaAlTaller() || $item->retapizar) return null;

        $fichaId = $item->costo_ficha_id
            ?: (CostoDeItem::recetaDe((int) $item->producto_id, $item->combo_config_id ? (int) $item->combo_config_id : null)['ficha_id'] ?? null);

        $nombre = $item->producto?->nombre ?? $item->nombre_custom ?? "Producto #{$item->producto_id}";
        return self::deLaReceta($fichaId ? (int) $fichaId : null, (float) $item->cantidad,
            "{$nombre} ×{$item->cantidad}" . ($item->variante_detalle ? " · {$item->variante_detalle}" : ''));
    }

    public static function necesidadDeProduccion(Produccion $p): ?array
    {
        if (! $p->producto_id) return null;
        $fichaId = CostoDeItem::recetaDe((int) $p->producto_id, $p->combo_config_id ? (int) $p->combo_config_id : null)['ficha_id'] ?? null;

        $nombre = $p->producto?->nombre ?? "Producto #{$p->producto_id}";
        return self::deLaReceta($fichaId ? (int) $fichaId : null, (float) $p->cantidad,
            "{$nombre} ×{$p->cantidad}" . ($p->variante_detalle ? " · {$p->variante_detalle}" : '') . ' (Reserva)');
    }

    private static function deLaReceta(?int $fichaId, float $cantidad, string $detalle): ?array
    {
        if (! $fichaId || $cantidad <= 0 || ! Esquema::columna('ficha_tecnica_items', 'material_id')) return null;

        $lineas = DB::table('ficha_tecnica_items as fi')
            ->join('materiales as m', 'm.id', '=', 'fi.material_id')
            ->where('fi.ficha_tecnica_id', $fichaId)
            ->where('fi.es_mano_obra', false)
            ->where('m.lleva_existencias', true)
            ->groupBy('fi.material_id')
            ->selectRaw('fi.material_id, SUM(fi.cantidad) AS cantidad')
            ->pluck('cantidad', 'material_id')
            ->map(fn ($c) => round((float) $c * $cantidad, 4))
            ->filter(fn ($c) => $c > 0)
            ->all();
        if (! $lineas) return null;

        return ['ficha_id' => $fichaId, 'lineas' => $lineas, 'detalle' => mb_substr($detalle, 0, 200)];
    }

    // ── Piezas de una orden ──────────────────────────────────────────────────

    /** Deja lo apartado de la orden como dicen sus ítems de hoy. Se llama al confirmarla y al editarla. */
    public static function sincronizarOrden(Orden $orden): void
    {
        if (! self::activo()) return;
        $orden->loadMissing('items.produccion', 'items.producto');
        foreach ($orden->items as $item) self::sincronizarItem($item, $orden);
    }

    public static function sincronizarItem(OrdenItem $item, Orden $orden): void
    {
        if (! self::activo()) return;

        $vivas = self::vivas('orden_item_id', (int) $item->id);
        $produccion = $item->relationLoaded('produccion') ? $item->produccion : $item->produccion()->first();

        // Pieza ya terminada con material apartado: se gastó.
        if ($produccion && in_array($produccion->estado, self::PRODUCCION_TERMINADA, true)) {
            self::consumir($vivas);
            return;
        }

        $debe = ! in_array($orden->estado, self::ORDEN_SIN_RESERVA, true)
            && $item->estaVivo()
            && ! ($produccion && $produccion->estado === 'cancelado');

        // El taller ya dijo lo que de verdad gastó (orden de producción, 2026-12-22): lo apartado
        // es eso y no la receta. Editar la orden no lo devuelve a la receta.
        if ($debe && $produccion && self::consumoConfirmado($produccion)) return;
        $quiere = $debe ? self::necesidadDe($item) : null;

        if (self::igual($vivas, $quiere)) return;
        self::liberar($vivas);
        if ($quiere) self::reservar(['orden_item_id' => (int) $item->id], $quiere);
    }

    public static function consumirItem(int $ordenItemId): void
    {
        if (self::activo()) self::consumir(self::vivas('orden_item_id', $ordenItemId));
    }

    public static function liberarItem(int $ordenItemId): void
    {
        if (self::activo()) self::liberar(self::vivas('orden_item_id', $ordenItemId));
    }

    public static function liberarOrden(Orden $orden): void
    {
        if (! self::activo()) return;
        $ids = $orden->items()->pluck('id');
        self::liberar(DB::table('material_reservas')->where('estado', 'apartada')->whereIn('orden_item_id', $ids)->get());
    }

    // ── Producir para la Reserva (sin orden) ─────────────────────────────────

    public static function reservarProduccion(Produccion $p): void
    {
        if (! self::activo() || ! $p->esReserva()) return;
        if (in_array($p->estado, [...self::PRODUCCION_TERMINADA, 'cancelado'], true)) return;

        $vivas  = self::vivas('produccion_id', (int) $p->id);
        if (self::consumoConfirmado($p)) return;
        $quiere = self::necesidadDeProduccion($p);
        if (self::igual($vivas, $quiere)) return;
        self::liberar($vivas);
        if ($quiere) self::reservar(['produccion_id' => (int) $p->id], $quiere);
    }

    public static function consumirProduccion(int $produccionId): void
    {
        if (self::activo()) self::consumir(self::vivas('produccion_id', $produccionId));
    }

    public static function liberarProduccion(int $produccionId): void
    {
        if (self::activo()) self::liberar(self::vivas('produccion_id', $produccionId));
    }

    // ── Consumo real (orden de producción, 2026-12-22) ─────────────────────

    /**
     * El taller confirmó lo que de verdad gastó una pieza (OrdenDeProduccion::confirmarConsumo).
     * $real = material_id => cantidad, solo materiales que llevan existencias.
     *
     * - Si la pieza todavía tiene material apartado (no ha salido del taller), lo apartado pasa a
     *   ser lo real: al terminarla se descuenta eso y no la receta.
     * - Si ya se descontó, se mueve solo la diferencia con lo que el libro dice que se le
     *   descontó a esta pieza: lo que gastó de más sale como consumo, lo que sobró vuelve como
     *   devolución (al costo promedio, sin moverlo).
     *
     * Con lo automático apagado no se mueve nada: las existencias se llevan a mano y el consumo
     * real queda solo para el costo.
     *
     * @return array<int, float>  material_id => cantidad movida (+ salió, − volvió)
     */
    public static function ajustarAlConsumoReal(Produccion $p, array $real, ?int $fichaId, string $detalle): array
    {
        if (! self::activo()) return [];

        $duenio = $p->orden_item_id ? ['orden_item_id' => (int) $p->orden_item_id] : ['produccion_id' => (int) $p->id];
        $col    = array_key_first($duenio);
        $vivas  = self::vivas($col, $duenio[$col]);
        $real   = array_filter(array_map(fn ($c) => round((float) $c, 4), $real), fn ($c) => $c > 0);

        if ($vivas->isNotEmpty() && ! in_array($p->estado, self::PRODUCCION_TERMINADA, true)) {
            self::liberar($vivas);
            if ($real) self::reservar($duenio, ['ficha_id' => $fichaId, 'lineas' => $real, 'detalle' => mb_substr($detalle, 0, 200)]);
            return [];
        }
        // Terminada con algo apartado todavía (dos ganchos a la vez): primero se descuenta eso.
        if ($vivas->isNotEmpty()) self::consumir($vivas);

        $ya = self::yaDescontado($p);
        $ordenId = $p->orden_item_id ? DB::table('orden_items')->where('id', $p->orden_item_id)->value('orden_id') : null;
        $extra = ['orden_id' => $ordenId, 'orden_item_id' => $p->orden_item_id, 'produccion_id' => $p->orden_item_id ? null : $p->id];
        $movido = [];
        foreach (array_unique([...array_keys($real), ...array_keys($ya)]) as $materialId) {
            $dif = round(($real[$materialId] ?? 0) - ($ya[$materialId] ?? 0), 4);
            if (abs($dif) < 0.00005) continue;
            $dif > 0
                ? MovimientoMaterial::consumo((int) $materialId, $dif, 'Consumo real: ' . $detalle, $extra)
                : MovimientoMaterial::devolucion((int) $materialId, -$dif, 'Sobró (consumo real): ' . $detalle, $extra);
            $movido[(int) $materialId] = $dif;
        }

        return $movido;
    }

    /** Lo que el libro de materiales dice que ya se le descontó a esta pieza (consumos − devoluciones). */
    public static function yaDescontado(Produccion $p): array
    {
        if (! Schema::hasTable('material_movimientos')) return [];
        $q = DB::table('material_movimientos')->whereIn('tipo', ['consumo', 'devolucion']);
        $p->orden_item_id
            ? $q->where('orden_item_id', $p->orden_item_id)
            : $q->where('produccion_id', $p->id)->whereNull('orden_item_id');

        return $q->groupBy('material_id')->selectRaw('material_id, -SUM(cantidad) AS c')->pluck('c', 'material_id')
            ->map(fn ($c) => round((float) $c, 4))->filter(fn ($c) => abs($c) > 0.00005)->all();
    }

    private static function consumoConfirmado(Produccion $p): bool
    {
        return Esquema::columna('produccion', 'consumo_confirmado_at') && $p->consumo_confirmado_at !== null;
    }

    // ── Privados ─────────────────────────────────────────────────────────────

    private static function vivas(string $columna, int $id)
    {
        return DB::table('material_reservas')->where('estado', 'apartada')->where($columna, $id)->get();
    }

    private static function igual($vivas, ?array $quiere): bool
    {
        if (! $quiere) return $vivas->isEmpty();
        $hoy = $vivas->mapWithKeys(fn ($r) => [(int) $r->material_id => round((float) $r->cantidad, 4)])->all();
        ksort($hoy);
        $pide = $quiere['lineas'];
        ksort($pide);
        return $hoy == $pide;
    }

    /** @param array $duenio ['orden_item_id' => id] o ['produccion_id' => id] */
    private static function reservar(array $duenio, array $quiere): void
    {
        DB::transaction(function () use ($duenio, $quiere) {
            foreach ($quiere['lineas'] as $materialId => $cantidad) {
                DB::table('materiales')->where('id', $materialId)->increment('apartado', $cantidad);
                DB::table('material_reservas')->insert($duenio + [
                    'material_id'      => $materialId,
                    'ficha_tecnica_id' => $quiere['ficha_id'],
                    'cantidad'         => $cantidad,
                    'estado'           => 'apartada',
                    'detalle'          => $quiere['detalle'],
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
            }
        });
    }

    private static function consumir($vivas): void
    {
        foreach ($vivas as $r) {
            DB::transaction(function () use ($r) {
                // Solo si sigue apartada (dos ganchos seguidos no descuentan dos veces).
                $cambio = DB::table('material_reservas')->where('id', $r->id)->where('estado', 'apartada')
                    ->update(['estado' => 'consumida', 'updated_at' => now()]);
                if (! $cambio) return;

                DB::table('materiales')->where('id', $r->material_id)->decrement('apartado', (float) $r->cantidad);
                $ordenId = $r->orden_item_id ? DB::table('orden_items')->where('id', $r->orden_item_id)->value('orden_id') : null;
                MovimientoMaterial::consumo((int) $r->material_id, (float) $r->cantidad, 'Receta: ' . ($r->detalle ?? ''), [
                    'orden_id' => $ordenId, 'orden_item_id' => $r->orden_item_id, 'produccion_id' => $r->produccion_id,
                ]);
            });
        }
    }

    private static function liberar($vivas): void
    {
        foreach ($vivas as $r) {
            $cambio = DB::table('material_reservas')->where('id', $r->id)->where('estado', 'apartada')
                ->update(['estado' => 'liberada', 'updated_at' => now()]);
            if ($cambio) DB::table('materiales')->where('id', $r->material_id)->decrement('apartado', (float) $r->cantidad);
        }
    }
}
