<?php

namespace App\Services;

use App\Models\Prefabricado;
use App\Models\PrefabricadoMovimiento;
use Illuminate\Support\Facades\DB;

/**
 * La única puerta para cambiar cuántos prefabricados hay.
 *
 * Cada cambio deja su renglón en el historial (quién, por qué, de qué
 * fabricación) con lo que quedó después. Lección de la caja (2026-11-23): un
 * número que cambia sin rastro termina sin que nadie sepa por qué.
 */
class MovimientoPrefabricado
{
    /**
     * Suma (o resta, con $delta negativo) y anota el renglón. Nunca deja la
     * cantidad en negativo: 422 con cuántas hay.
     */
    public static function mover(
        int $prefabricadoId,
        string $tipo,
        int $delta,
        ?string $motivo,
        ?int $usuarioId,
        ?int $produccionId = null,
    ): Prefabricado {
        if (! in_array($tipo, PrefabricadoMovimiento::TIPOS, true)) {
            throw new \InvalidArgumentException("Tipo de movimiento desconocido: {$tipo}");
        }

        return DB::transaction(function () use ($prefabricadoId, $tipo, $delta, $motivo, $usuarioId, $produccionId) {
            $pre = Prefabricado::whereKey($prefabricadoId)->lockForUpdate()->firstOrFail();

            $nueva = $pre->cantidad + $delta;
            if ($nueva < 0) {
                abort(422, "Solo hay {$pre->cantidad} de \"{$pre->nombre}\".");
            }

            if ($delta !== 0) {
                $pre->update(['cantidad' => $nueva]);
            }

            PrefabricadoMovimiento::create([
                'prefabricado_id' => $pre->id,
                'tipo'            => $tipo,
                'cantidad'        => $delta,
                'saldo'           => $nueva,
                'motivo'          => $motivo ? mb_substr($motivo, 0, 200) : null,
                'produccion_id'   => $produccionId,
                'usuario_id'      => $usuarioId,
            ]);

            return $pre;
        });
    }
}
