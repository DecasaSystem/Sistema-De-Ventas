<?php

namespace App\Services;

use App\Models\DespachoItem;
use App\Models\Orden;
use App\Models\OrdenEdicion;
use App\Models\Usuario;
use App\Support\Esquema;
use Illuminate\Support\Facades\DB;

/**
 * El flete de cada viaje extra de una orden que sale por partes.
 *
 * Usuario, 2026-12-10 ("un flete por viaje"): el flete de Nueva orden cubre
 * el primer viaje. Si la orden sale en varios (la sala hoy, el comedor cuando
 * salga del taller), desde el segundo cada viaje cobra su propio flete. Lo
 * escribe Despacho al programar el viaje, prellenado con el flete de la
 * orden; si el viaje extra fue culpa de la fábrica lo deja en $0. Lo que el
 * cliente se llevó del mostrador no cuenta como viaje: ahí arranca en $0.
 *
 * El flete del viaje se le suma a la orden solo cuando la entrega se hace de
 * verdad (al registrar la entrega): una parada que se quita de la ruta, una
 * ruta borrada o un cliente que no estaba no le cobran nada a nadie. Se suma
 * a `costo_envio` y a `valor_total`, igual que el de Nueva orden, así que no
 * es venta (no suma a la meta, al pool ni a la bonificación; ver
 * `Orden::costoEnvio`) y el saldo, la cartera y los pagos lo cobran solos.
 *
 * `despacho_items.flete` es lo que escribió Despacho; `flete_cobrado` lo que
 * ya quedó sumado a la orden. Cobrar dos veces no suma dos veces, y deshacer
 * la entrega quita exacto lo que se sumó.
 */
class FleteDeViaje
{
    public static function hayColumnas(): bool
    {
        return Esquema::columna('despacho_items', 'flete')
            && Esquema::columna('despacho_items', 'flete_cobrado')
            && Esquema::columna('ordenes', 'costo_envio');
    }

    /**
     * ¿La orden ya tuvo alguna entrega? Entonces a este viaje se le puede
     * poner flete. Si no, es el primero y lo cubre el de Nueva orden.
     */
    public static function esViajeExtra(Orden $orden): bool
    {
        return $orden->loadMissing('items')->items
            ->contains(fn ($i) => (int) $i->cantidad_entregada > 0);
    }

    /**
     * ¿Ya salió un camión con algo de esta orden? Lo que el cliente se llevó
     * del mostrador al vender, o una entrega directa del vendedor, no fue un
     * viaje: el flete de Nueva orden todavía no se ha gastado.
     */
    public static function yaTuvoViajeEnCamion(Orden $orden): bool
    {
        return DespachoItem::where('orden_id', $orden->id)
            ->where('estado', 'entregado')
            ->whereHas('despacho', fn ($q) => $q->where(fn ($w) => $w->whereNull('tipo')->orWhere('tipo', '!=', 'directa')))
            ->exists();
    }

    /**
     * El flete con que arranca un viaje extra: el que se cobró en Nueva orden
     * (sin los de otros viajes ya sumados). En $0 si todavía no ha salido un
     * camión con algo de la orden: el primer viaje ya va en la orden.
     */
    public static function sugerido(Orden $orden): float
    {
        if (! self::hayColumnas() || ! self::esViajeExtra($orden) || ! self::yaTuvoViajeEnCamion($orden)) return 0.0;

        $deViajes = (float) DespachoItem::where('orden_id', $orden->id)->sum('flete_cobrado');

        return round(max(0.0, $orden->costoEnvio() - $deViajes), 2);
    }

    /**
     * El flete de un viaje que se está programando: lo que escribió Despacho,
     * o el sugerido si no mandó nada (una pantalla vieja). El primer viaje
     * nunca lleva: ya lo cubre el flete de Nueva orden.
     */
    public static function leer(mixed $valor, Orden $orden): float
    {
        if (! self::hayColumnas() || ! self::esViajeExtra($orden)) return 0.0;
        if ($valor === null || $valor === '') return self::sugerido($orden);

        return round(max(0.0, (float) $valor), 2);
    }

    /** Lo que falta sumarle a la orden por este viaje (0 si ya se sumó o no lleva). */
    public static function sinCobrar(DespachoItem $item): float
    {
        if (! self::hayColumnas() || $item->estado !== 'pendiente') return 0.0;

        return round(max(0.0, (float) $item->flete - (float) $item->flete_cobrado), 2);
    }

    /** Le suma a la orden el flete de este viaje. Repetirlo no suma otra vez. */
    public static function cobrar(DespachoItem $item, ?Usuario $quien): void
    {
        $falta = self::sinCobrar($item);
        if ($falta < 0.01) return;

        DB::transaction(function () use ($item, $quien, $falta) {
            $orden = Orden::lockForUpdate()->findOrFail($item->orden_id);
            $antes = $orden->costoEnvio();

            $orden->update([
                'costo_envio' => round($antes + $falta, 2),
                'valor_total' => round((float) $orden->valor_total + $falta, 2),
            ]);
            $item->update(['flete_cobrado' => round((float) $item->flete_cobrado + $falta, 2)]);

            OrdenEdicion::create([
                'orden_id'   => $orden->id,
                'usuario_id' => $quien?->id,
                'cambios'    => [[
                    'campo'   => 'costo_envio',
                    'label'   => 'Flete de otro viaje (entrega por partes)',
                    'antes'   => $antes,
                    'despues' => round($antes + $falta, 2),
                ]],
            ]);
        });

        $item->setRelation('orden', $item->orden()->first());
    }

    /**
     * Le quita a la orden el flete que sumó este viaje: la entrega se
     * deshizo, el viaje no cuenta. Nunca baja el flete de la orden de 0 (si
     * alguien lo rebajó a mano en Editar orden, se quita solo lo que queda).
     */
    public static function devolver(DespachoItem $item, ?Usuario $quien): void
    {
        if (! self::hayColumnas()) return;

        $cobrado = round((float) $item->flete_cobrado, 2);
        if ($cobrado < 0.01) return;

        DB::transaction(function () use ($item, $quien, $cobrado) {
            $orden  = Orden::lockForUpdate()->findOrFail($item->orden_id);
            $antes  = $orden->costoEnvio();
            $quitar = min($cobrado, $antes);

            $orden->update([
                'costo_envio' => round($antes - $quitar, 2),
                'valor_total' => round(max(0.0, (float) $orden->valor_total - $quitar), 2),
            ]);
            $item->update(['flete_cobrado' => 0]);

            OrdenEdicion::create([
                'orden_id'   => $orden->id,
                'usuario_id' => $quien?->id,
                'cambios'    => [[
                    'campo'   => 'costo_envio',
                    'label'   => 'Flete de otro viaje quitado (se deshizo la entrega)',
                    'antes'   => $antes,
                    'despues' => round($antes - $quitar, 2),
                ]],
            ]);
        });
    }
}
