<?php

namespace App\Services;

use App\Models\Prefabricado;
use App\Models\PrefabricadoMovimiento;
use App\Models\Produccion;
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

        $antes = null;
        $pre = DB::transaction(function () use ($prefabricadoId, $tipo, $delta, $motivo, $usuarioId, $produccionId, &$antes) {
            $pre = Prefabricado::whereKey($prefabricadoId)->lockForUpdate()->firstOrFail();
            $antes = (int) $pre->cantidad;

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

            // Salieron piezas: lo ubicado en los apartados no puede pasar del total.
            if ($delta < 0) {
                SeccionesReserva::cuadrar(SeccionesReserva::PREFABRICADO, $pre->id, $nueva);
            }

            return $pre;
        });

        // Bajó del mínimo con este movimiento: aviso a Producción (2026-12-14).
        // Solo al cruzar la línea, no en cada salida mientras siga abajo.
        $min = (int) $pre->stock_minimo;
        if ($min > 0 && $antes >= $min && $pre->cantidad < $min) {
            self::avisarBajoMinimo($pre);
        }

        return $pre;
    }

    /**
     * "Quedan 3 esqueletos de la silla Bali 1.40 (mínimo 10)": a los
     * supervisores y a quien maneja Producción. Desde la tarjeta se repone.
     */
    public static function avisarBajoMinimo(Prefabricado $pre): void
    {
        $medida = $pre->medida ? " {$pre->medida}" : '';
        $texto  = "Quedan {$pre->cantidad} de \"{$pre->nombre}{$medida}\" (mínimo {$pre->stock_minimo}). Repónlos desde Reserva → Prefabricados.";
        $datos  = ['prefabricado_id' => $pre->id];

        try {
            \App\Services\NotificacionService::crear('prefabricado_bajo_minimo', 'Prefabricados bajo el mínimo', $texto, $datos);
            \App\Models\Usuario::where('activo', true)->where('rol', '!=', 'supervisor')
                ->where('gestiona_produccion', true)->pluck('id')
                ->each(fn ($id) => \App\Services\NotificacionService::crear('prefabricado_bajo_minimo', 'Prefabricados bajo el mínimo', $texto, $datos, (int) $id));
        } catch (\Throwable $e) {
            \Log::warning('[DECASA] Aviso de prefabricados bajo el mínimo', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Cuántas unidades de prefabricados tiene puestas una fabricación hoy: lo
     * que salió hacia ella menos lo que ya volvió.
     *
     * @return array<int, int> [prefabricado_id => unidades]
     */
    public static function enUso(int $produccionId): array
    {
        if (! \App\Support\Esquema::tabla('prefabricado_movimientos')) return [];

        return PrefabricadoMovimiento::where('produccion_id', $produccionId)
            ->whereIn('tipo', ['produccion', 'devuelto'])
            ->selectRaw('prefabricado_id, SUM(cantidad) as neto')
            ->groupBy('prefabricado_id')
            ->get()
            ->mapWithKeys(fn ($r) => [(int) $r->prefabricado_id => -(int) $r->neto])
            ->filter(fn ($n) => $n > 0)
            ->all();
    }

    /**
     * Fase 2 (usuario, 2026-12-11): al arrancar una pieza se escoge usar un
     * prefabricado ya hecho (el esqueleto) y se saltan los pasos que ya trae.
     * Descuenta las unidades y deja escrito a qué fabricación fueron y qué
     * pasos se saltaron. Una pieza usa un solo prefabricado a la vez.
     *
     * @param  string[]  $saltados  nombres de los pasos que no se hacen
     */
    public static function usarEn(Produccion $produccion, int $prefabricadoId, int $cantidad, array $saltados, ?int $usuarioId): Prefabricado
    {
        if (self::enUso($produccion->id)) {
            abort(422, 'Esta pieza ya usa un prefabricado.');
        }
        $pre = Prefabricado::find($prefabricadoId);
        if (! $pre || ! $pre->activo) {
            abort(422, 'Ese prefabricado no existe o está archivado.');
        }
        $max = max(1, (int) $produccion->cantidad);
        if ($cantidad < 1 || $cantidad > $max) {
            abort(422, "La pieza es de {$max} unidad(es): se pueden usar entre 1 y {$max} prefabricados.");
        }

        $motivo = "Fabricación #{$produccion->id}";
        $orden  = $produccion->ordenItem?->orden;
        if ($orden) $motivo .= " · orden {$orden->referencia}";
        if ($saltados) $motivo .= ' · se saltó: ' . implode(', ', $saltados);

        return self::mover($pre->id, 'produccion', -$cantidad, $motivo, $usuarioId, $produccion->id);
    }

    /**
     * Una fabricación que se cancela devuelve los prefabricados que usaba: la
     * pieza sigue en la fábrica tal como estaba. Si se dañó, se saca después
     * con una salida. Vale para cualquier camino de cancelar (el modelo y las
     * consultas directas lo llaman).
     */
    public static function devolverDe(iterable $produccionIds, ?int $usuarioId, string $porque = 'se canceló'): void
    {
        if (! \App\Support\Esquema::tabla('prefabricado_movimientos')) return;

        foreach (collect($produccionIds)->filter()->unique() as $id) {
            foreach (self::enUso((int) $id) as $preId => $n) {
                self::mover($preId, 'devuelto', $n, "Fabricación #{$id} {$porque}: vuelve a Prefabricados", $usuarioId, (int) $id);
            }
        }
    }
}
