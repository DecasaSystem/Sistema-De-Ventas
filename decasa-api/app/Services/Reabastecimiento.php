<?php

namespace App\Services;

use App\Models\OrdenCompra;
use App\Services\Asistente\QueFabricar;
use App\Support\Esquema;
use Illuminate\Support\Facades\DB;

/**
 * Lo sugerido para reabastecer (auditoría ERP, Fase 2 paso 4; usuario 2026-12-22). Solo sugiere:
 * nada se compra, se fabrica ni se mueve solo; una persona escoge y confirma.
 *
 * - Materiales: los que llevan existencias y están bajo el mínimo o no alcanzan para lo apartado.
 *   Cuánto pedir = lo que se gastó en los últimos 30 días + el mínimo − lo libre − lo que ya viene
 *   en órdenes de compra abiertas. Sin gasto en el mes: dos veces el mínimo (lo que ya hacía
 *   "bajo el mínimo" en la orden de compra).
 * - Muebles para la Reserva: lo que dice QueFabricar (lo que se vende y no alcanza para 4 semanas,
 *   con lo libre en tiendas, en la fábrica y lo que el taller ya hace para la Reserva) más lo que
 *   está bajo el mínimo de la fábrica.
 * - Surtir tiendas: SurtidoController::recomendaciones (ya existía), con lo que hay en la Reserva.
 */
class Reabastecimiento
{
    public const DIAS_DE_GASTO = 30;

    /** @return array<int, array> */
    public static function materiales(): array
    {
        if (! Esquema::columna('materiales', 'lleva_existencias')) return [];

        $q = DB::table('materiales')->where('lleva_existencias', true);
        if (Esquema::columna('materiales', 'activo')) $q->where('activo', true);
        $mats = $q->get(['id', 'nombre', 'unidad', 'precio_unitario', 'existencia', 'apartado', 'stock_minimo'])->keyBy('id');
        if ($mats->isEmpty()) return [];

        // Lo que ya viene: lo pedido y no recibido en órdenes de compra abiertas.
        $enCamino = Esquema::tabla('orden_compra_items')
            ? DB::table('orden_compra_items as i')->join('ordenes_compra as o', 'o.id', '=', 'i.orden_compra_id')
                ->whereIn('o.estado', OrdenCompra::ABIERTAS)->whereNotNull('i.material_id')
                ->selectRaw('i.material_id, SUM(CASE WHEN i.cantidad > i.cantidad_recibida THEN i.cantidad - i.cantidad_recibida ELSE 0 END) AS falta')
                ->groupBy('i.material_id')->pluck('falta', 'material_id')
            : collect();

        // Lo que se gastó en el último mes: consumos y salidas, menos lo que volvió del taller.
        $gasto = Esquema::tabla('material_movimientos')
            ? DB::table('material_movimientos')->whereIn('tipo', ['consumo', 'salida', 'devolucion'])
                ->where('created_at', '>=', now()->subDays(self::DIAS_DE_GASTO))
                ->selectRaw('material_id, -SUM(cantidad) AS gasto')->groupBy('material_id')->pluck('gasto', 'material_id')
            : collect();

        // A quién se le compró la última vez (para escoger el proveedor de una).
        $ultimo = Esquema::tabla('orden_compra_items')
            ? DB::table('orden_compra_items as i')->join('ordenes_compra as o', 'o.id', '=', 'i.orden_compra_id')
                ->leftJoin('proveedores as p', 'p.id', '=', 'o.proveedor_id')
                ->whereIn('i.material_id', $mats->keys())->where('o.estado', '!=', OrdenCompra::ANULADA)
                ->orderByDesc('o.id')->get(['i.material_id', 'o.proveedor_id', 'p.nombre as proveedor', 'o.proveedor_nombre', 'i.precio'])
                ->unique('material_id')->keyBy('material_id')
            : collect();

        $filas = [];
        foreach ($mats as $m) {
            $libre   = round((float) $m->existencia - (float) $m->apartado, 4);
            $viene   = round((float) ($enCamino[$m->id] ?? 0), 4);
            $minimo  = $m->stock_minimo !== null ? (float) $m->stock_minimo : null;
            $gastoMes = max(0.0, round((float) ($gasto[$m->id] ?? 0), 4));
            $contando = $libre + $viene;

            $noAlcanza = $libre < 0 && $contando < 0;
            $bajo      = $minimo !== null && $minimo > 0 && $contando < $minimo;
            if (! $noAlcanza && ! $bajo) continue;

            $objetivo = $gastoMes > 0 ? $gastoMes + ($minimo ?? 0) : max(($minimo ?? 0) * 2, 0);
            $pedir    = max(1, (int) ceil($objetivo - $contando));
            $u        = $ultimo->get($m->id);

            $filas[] = [
                'material_id'   => (int) $m->id,
                'nombre'        => $m->nombre,
                'unidad'        => $m->unidad,
                'libre'         => $libre,
                'en_camino'     => $viene,
                'stock_minimo'  => $minimo,
                'gasto_mes'     => $gastoMes,
                'sugerido'      => $pedir,
                'motivo'        => $noAlcanza ? 'no_alcanza' : 'bajo_minimo',
                'precio'        => (float) ($u->precio ?? $m->precio_unitario),
                'proveedor_id'  => $u && $u->proveedor_id ? (int) $u->proveedor_id : null,
                'proveedor'     => $u ? ($u->proveedor ?? $u->proveedor_nombre) : null,
            ];
        }

        // Primero lo que ya no alcanza para lo apartado; luego lo que más falta contra su mínimo.
        usort($filas, fn ($a, $b) => [$a['motivo'] !== 'no_alcanza', $a['nombre']] <=> [$b['motivo'] !== 'no_alcanza', $b['nombre']]);

        return $filas;
    }

    /** Qué fabricar para la Reserva: lo que se vende y no alcanza + lo que está bajo el mínimo de la fábrica. */
    public static function fabricar(): array
    {
        $analisis = QueFabricar::analizar(['dias' => 90]);
        $filas = collect($analisis['fabricar_primero'] ?? [])->mapWithKeys(fn ($f) => [$f['producto_id'] => [
            'producto_id' => $f['producto_id'],
            'producto'    => $f['producto'],
            'categoria'   => $f['categoria'],
            'vendidas'    => $f['vendidas'],
            'por_semana'  => $f['por_semana'],
            'hay'         => $f['libre_en_tiendas'] + $f['libre_en_fabrica'] + $f['en_taller_para_stock'],
            'en_reserva'  => $f['libre_en_fabrica'],
            'en_taller'   => $f['en_taller_para_stock'],
            'semanas'     => $f['semanas_cubiertas'],
            'sugerido'    => $f['fabricar_sugerido'],
            'motivo'      => $f['estado'],   // urgente | pronto
            'prefabricados' => $f['prefabricados'] ?? [],
            'tiendas_sin'  => $f['tiendas_que_vendieron_y_no_tienen'] ?? [],
        ]]);

        // Bajo el mínimo de la fábrica (un mínimo puesto a mano, más de 1: con 1 nace todo).
        if (Esquema::columna('tiendas', 'es_fabrica')) {
            $fabricaId = DB::table('tiendas')->where('es_fabrica', true)->value('id');
            if ($fabricaId) {
                $enTaller = Esquema::columna('produccion', 'destino')
                    ? DB::table('produccion')->where('destino', 'reserva')->whereIn('estado', ['pendiente', 'en_proceso', 'retrasado', 'pendiente_despachador'])
                        ->whereNotNull('producto_id')->selectRaw('producto_id, SUM(cantidad) AS u')->groupBy('producto_id')->pluck('u', 'producto_id')
                    : collect();
                $bajos = DB::table('inventario as i')->join('productos as p', 'p.id', '=', 'i.producto_id')
                    ->where('i.tienda_id', $fabricaId)->where('p.activo', true)->where('i.stock_minimo', '>', 1)
                    ->get(['i.producto_id', 'p.nombre', 'p.categoria', 'i.cantidad_disponible', 'i.cantidad_reservada', 'i.stock_minimo']);
                foreach ($bajos as $b) {
                    $libre  = max(0, (int) $b->cantidad_disponible - (int) $b->cantidad_reservada);
                    $taller = (int) ($enTaller[$b->producto_id] ?? 0);
                    $falta  = (int) $b->stock_minimo - $libre - $taller;
                    if ($falta <= 0) continue;
                    if ($filas->has($b->producto_id)) {
                        $f = $filas->get($b->producto_id);
                        $f['sugerido'] = max($f['sugerido'], $falta);
                        $f['minimo']   = (int) $b->stock_minimo;
                        $filas->put($b->producto_id, $f);
                        continue;
                    }
                    $filas->put($b->producto_id, [
                        'producto_id' => (int) $b->producto_id, 'producto' => $b->nombre, 'categoria' => $b->categoria,
                        'vendidas' => 0, 'por_semana' => 0, 'hay' => $libre + $taller, 'en_reserva' => $libre, 'en_taller' => $taller,
                        'semanas' => null, 'sugerido' => $falta, 'motivo' => 'bajo_minimo', 'minimo' => (int) $b->stock_minimo,
                        'prefabricados' => [], 'tiendas_sin' => [],
                    ]);
                }
            }
        }

        $orden = ['urgente' => 0, 'pronto' => 1, 'bajo_minimo' => 2];

        return [
            'periodo' => $analisis['periodo'] ?? null,
            'semanas_objetivo' => QueFabricar::SEMANAS_OBJETIVO,
            'productos' => $filas->sortBy(fn ($f) => [$orden[$f['motivo']] ?? 3, -$f['sugerido']])->values()->all(),
        ];
    }
}
