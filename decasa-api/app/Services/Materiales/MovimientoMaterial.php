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
                'costo_unitario' => $cantidad > 0 ? $costo : $promedio,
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
            $mov['id'] = DB::table('material_movimientos')->insertGetId($mov);

            return $mov;
        });
    }
}
