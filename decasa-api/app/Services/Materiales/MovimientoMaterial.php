<?php

namespace App\Services\Materiales;

use App\Models\Material;
use Illuminate\Support\Facades\DB;

/**
 * La única puerta para que cambien las existencias de un material (auditoría ERP, Fase 2;
 * usuario 2026-12-22). Cada entrada, salida, conteo o consumo por receta pasa por aquí y deja su
 * renglón en `material_movimientos` con el costo y el saldo que quedó: ese es el libro (kardex)
 * de cada material.
 *
 * Costo: **promedio ponderado** de lo comprado (decisión del usuario). Una entrada con costo
 * mueve el promedio; una salida sale al promedio de ese momento y no lo mueve. Si la existencia
 * estaba en cero o en negativo, el promedio pasa a ser el costo de lo que entra. El precio que
 * usan las recetas (`precio_unitario`) no se toca aquí: lo sigue poniendo la última factura en
 * Compras, como antes.
 *
 * Las existencias pueden quedar en negativo (se gastó más de lo anotado): así se ve que falta
 * comprar o contar. Nunca se frena la producción por eso.
 */
class MovimientoMaterial
{
    /** Entra material. $costoUnitario null = sin costo (no mueve el promedio). */
    public static function entrada(int $materialId, float $cantidad, ?float $costoUnitario, ?string $motivo, array $extra = []): array
    {
        return self::mover($materialId, 'entrada', abs($cantidad), $costoUnitario, $motivo, $extra);
    }

    /** Sale material a mano (lo que el taller saca, un daño, un regalo). */
    public static function salida(int $materialId, float $cantidad, ?string $motivo, array $extra = []): array
    {
        return self::mover($materialId, 'salida', -abs($cantidad), null, $motivo, $extra);
    }

    /** Lo que gastó una pieza según su receta (ConsumoMateriales, al terminarla). */
    public static function consumo(int $materialId, float $cantidad, ?string $motivo, array $extra = []): array
    {
        return self::mover($materialId, 'consumo', -abs($cantidad), null, $motivo, $extra);
    }

    /**
     * Vuelve material que una pieza no gastó (consumo real menor que lo descontado, orden de
     * producción 2026-12-22). Entra al costo promedio de ese momento: no lo mueve.
     */
    public static function devolucion(int $materialId, float $cantidad, ?string $motivo, array $extra = []): array
    {
        return self::mover($materialId, 'devolucion', abs($cantidad), null, $motivo, $extra);
    }

    /** Se contó lo que hay: la diferencia con el sistema queda como movimiento. */
    public static function conteo(int $materialId, float $contado, ?string $motivo, array $extra = []): array
    {
        return DB::transaction(function () use ($materialId, $contado, $motivo, $extra) {
            $m = Material::lockForUpdate()->findOrFail($materialId);
            $dif = round($contado - (float) $m->existencia, 4);

            return self::mover($materialId, 'conteo', $dif, null, $motivo, $extra, $m);
        });
    }

    private static function mover(int $materialId, string $tipo, float $cantidad, ?float $costo, ?string $motivo, array $extra, ?Material $bloqueado = null): array
    {
        return DB::transaction(function () use ($materialId, $tipo, $cantidad, $costo, $motivo, $extra, $bloqueado) {
            $m = $bloqueado ?? Material::lockForUpdate()->findOrFail($materialId);
            $antes    = (float) $m->existencia;
            $promedio = $m->costo_promedio !== null ? (float) $m->costo_promedio : null;

            if ($cantidad > 0 && $costo !== null) {
                $promedio = ($antes > 0 && $promedio !== null)
                    ? round(($antes * $promedio + $cantidad * $costo) / ($antes + $cantidad), 2)
                    : round($costo, 2);
            }
            $saldo = round($antes + $cantidad, 4);

            $m->forceFill(['existencia' => $saldo, 'costo_promedio' => $promedio])->save();

            $usuario = auth()->user();
            $mov = [
                'material_id'    => $m->id,
                'tipo'           => $tipo,
                'cantidad'       => round($cantidad, 4),
                // Una devolución entra sin costo propio: vale lo que vale el promedio.
                'costo_unitario' => $cantidad > 0 && $tipo !== 'devolucion' ? $costo : $promedio,
                'saldo'          => $saldo,
                'costo_promedio' => $promedio,
                'motivo'         => $motivo !== null ? mb_substr($motivo, 0, 200) : null,
                'compra_id'      => $extra['compra_id'] ?? null,
                'orden_id'       => $extra['orden_id'] ?? null,
                'orden_item_id'  => $extra['orden_item_id'] ?? null,
                'produccion_id'  => $extra['produccion_id'] ?? null,
                'usuario_id'     => $usuario?->id,
                'usuario_nombre' => $usuario?->nombre,
                'created_at'     => now(),
            ];
            // Del ciclo de compras (2026-12-22): de qué recepción o factura vino.
            foreach (['recepcion_compra_id', 'cuenta_por_pagar_id'] as $col) {
                if (isset($extra[$col]) && \App\Support\Esquema::columna('material_movimientos', $col)) $mov[$col] = $extra[$col];
            }
            $mov['id'] = DB::table('material_movimientos')->insertGetId($mov);

            return $mov;
        });
    }

    /**
     * La factura del proveedor llegó después de recibir, con otro precio (ciclo de compras,
     * decisión del usuario 2026-12-22): lo recibido entró al precio de la orden de compra y ahora
     * se corrige el costo promedio. No mueve la cantidad.
     *
     * $diferenciaPorUnidad = precio de la factura − costo al que entró; $cantidad = lo recibido
     * que esa factura cobra. Solo se reparte sobre lo que todavía está en existencias: si ya se
     * gastó en el taller, esa parte de la diferencia ya no está en el inventario y el promedio de
     * lo que queda no cambia por ella.
     */
    public static function ajusteDeCosto(int $materialId, float $cantidad, float $diferenciaPorUnidad, ?string $motivo, array $extra = []): ?array
    {
        if (abs($diferenciaPorUnidad) < 0.005 || $cantidad <= 0) return null;

        return self::ajustar($materialId, fn (float $existencia) => min($existencia, $cantidad) * $diferenciaPorUnidad,
            $diferenciaPorUnidad, $motivo, $extra);
    }

    /**
     * Deshacer un ajuste de costo (se anuló la factura que lo hizo): se quitan los mismos pesos
     * que ese ajuste le sumó al inventario, repartidos en lo que hay hoy.
     */
    public static function deshacerAjusteDeCosto(object $ajuste, ?string $motivo, array $extra = []): ?array
    {
        $antes = DB::table('material_movimientos')->where('material_id', $ajuste->material_id)
            ->where('id', '<', $ajuste->id)->orderByDesc('id')->value('costo_promedio');
        $pesos = ((float) $ajuste->costo_promedio - (float) ($antes ?? $ajuste->costo_promedio)) * (float) $ajuste->saldo;
        if (abs($pesos) < 0.5) return null;

        return self::ajustar((int) $ajuste->material_id, fn () => -$pesos, -(float) $ajuste->costo_unitario, $motivo, $extra);
    }

    /** $pesos(existencia) = cuánta plata se le suma (o resta) a lo que hay en existencias. */
    private static function ajustar(int $materialId, \Closure $pesos, float $porUnidad, ?string $motivo, array $extra): array
    {
        return DB::transaction(function () use ($materialId, $pesos, $porUnidad, $motivo, $extra) {
            $m = Material::lockForUpdate()->findOrFail($materialId);
            $existencia = (float) $m->existencia;
            $promedio   = $m->costo_promedio !== null ? (float) $m->costo_promedio : null;
            $diferenciaPorUnidad = $porUnidad;

            $nuevo = $promedio;
            if ($existencia > 0 && $promedio !== null) {
                $nuevo = max(0, round(($existencia * $promedio + $pesos($existencia)) / $existencia, 2));
            }
            $m->forceFill(['costo_promedio' => $nuevo])->save();

            $usuario = auth()->user();
            $mov = [
                'material_id'    => $m->id,
                'tipo'           => 'ajuste_costo',
                'cantidad'       => 0,
                // Cuánto cambió por unidad lo que se compró (no el promedio).
                'costo_unitario' => round($diferenciaPorUnidad, 2),
                'saldo'          => $existencia,
                'costo_promedio' => $nuevo,
                'motivo'         => $motivo !== null ? mb_substr($motivo, 0, 200) : null,
                'compra_id'      => $extra['compra_id'] ?? null,
                'usuario_id'     => $usuario?->id,
                'usuario_nombre' => $usuario?->nombre,
                'created_at'     => now(),
            ];
            foreach (['recepcion_compra_id', 'cuenta_por_pagar_id'] as $col) {
                if (isset($extra[$col]) && \App\Support\Esquema::columna('material_movimientos', $col)) $mov[$col] = $extra[$col];
            }
            $mov['id'] = DB::table('material_movimientos')->insertGetId($mov);

            return $mov;
        });
    }
}
