<?php

namespace App\Jobs;

use App\Models\OrdenItem;
use App\Models\Produccion;
use App\Services\NotificacionService;
use App\Support\AjustesSistema;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class AlertarRetrasoProduccion implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * Todo dentro de un lote: a quien escogió el resumen del día (Perfil →
     * Avisos del día) le llega UNO por tipo con la lista; a los demás, uno
     * por uno como siempre (NotificacionService::agrupando).
     */
    public function handle(): void
    {
        NotificacionService::agrupando(fn () => $this->avisar());
    }

    /** Lo que se muestra al desplegar cada orden del resumen. */
    private static function detalle($orden, string $producto, string $cliente, $fecha): array
    {
        return [
            'orden_ref' => $orden->referencia,
            'cliente'   => $cliente,
            'producto'  => $producto,
            'tienda'    => $orden->tienda?->nombre,
            'vendedor'  => $orden->vendedor?->nombre,
            'fecha'     => $fecha ? \Carbon\Carbon::parse($fecha)->toDateString() : null,
        ];
    }

    private function avisar(): void
    {
        $hoy = now()->toDateString();

        // ── 1. Marcar como RETRASADO lo que ya venció ────────────────────────
        $vencidos = Produccion::where('estado', 'en_proceso')
            ->whereDate('fecha_compromiso', '<', $hoy)
            ->with([
                'ordenItem.producto:id,nombre',
                'ordenItem.orden.cliente:id,nombre,telefono',
                'ordenItem.orden.vendedor:id,nombre',
                'ordenItem.orden.tienda:id,nombre',
            ])
            ->get();

        foreach ($vencidos as $prod) {
            $prod->update(['estado' => 'retrasado']);

            $orden   = $prod->ordenItem->orden;
            $cliente = $orden->cliente?->nombre ?? 'Cliente';
            $producto = $prod->ordenItem->producto?->nombre ?? 'Producto';
            // Carbon 3 cambió el default de diffInDays() de absoluto a con
            // signo: sin el `true`, una fecha pasada da un número NEGATIVO
            // ("-9 días de retraso" en vez de "9"). Hay que pedirlo explícito.
            // Y en Carbon 3 devuelve días con decimales: comparar la hora de
            // ahora (7 a. m.) con la medianoche del compromiso daba
            // "1.2916666 día(s) de retraso". Se cuentan días enteros de
            // calendario, como en la sección 4.
            $dias    = (int) now()->startOfDay()->diffInDays(
                \Carbon\Carbon::parse($prod->fecha_compromiso)->startOfDay(), true
            );

            NotificacionService::crear(
                'retrasado',
                'Producción retrasada',
                "{$producto} — {$cliente} · {$dias} día(s) de retraso",
                ['produccion_id' => $prod->id, 'orden_id' => $orden->id, 'dias' => $dias]
                    + self::detalle($orden, $producto, $cliente, $prod->fecha_compromiso),
            );
            NotificacionService::crear(
                'retrasado',
                'Tu pedido está atrasado',
                "{$producto} para {$cliente} · {$dias} día(s) de retraso",
                ['produccion_id' => $prod->id, 'orden_id' => $orden->id, 'dias' => $dias]
                    + self::detalle($orden, $producto, $cliente, $prod->fecha_compromiso),
                $orden->vendedor_id,
            );

            Log::warning("[DECASA] Producción #{$prod->id} RETRASADA", [
                'producto'        => $producto,
                'cliente'         => $cliente,
                'telefono'        => $orden->cliente?->telefono,
                'vendedor'        => $orden->vendedor?->nombre,
                'tienda'          => $orden->tienda?->nombre,
                'fecha_compromiso'=> $prod->fecha_compromiso,
                'dias_retraso'    => $dias,
                'orden_id'        => $orden->id,
            ]);
        }

        // ── 1b. Lo que sigue atrasado de días anteriores (solo en resumen) ──
        // Uno por uno se avisa una sola vez, al quedar retrasado (después
        // sería la misma alerta todos los días). En el resumen del día se
        // quiere la lista completa: "tienes N órdenes atrasadas".
        if (\App\Support\TiposNotificacion::alguienConResumen('atrasados')) {
            $siguenAtrasados = Produccion::where('estado', 'retrasado')
                ->whereNotIn('id', $vencidos->pluck('id'))
                ->whereHas('ordenItem.orden', fn ($q) => $q->whereNotIn('estado', ['entregado', 'cancelado']))
                ->with([
                    'ordenItem.producto:id,nombre',
                    'ordenItem.orden.cliente:id,nombre,telefono',
                    'ordenItem.orden.vendedor:id,nombre',
                    'ordenItem.orden.tienda:id,nombre',
                ])
                ->get();

            foreach ($siguenAtrasados as $prod) {
                $orden = $prod->ordenItem?->orden;
                if (! $orden) continue;
                $cliente  = $orden->cliente?->nombre ?? 'Cliente';
                $producto = $prod->ordenItem->producto?->nombre ?? 'Producto';
                $dias = $prod->fecha_compromiso
                    ? (int) now()->startOfDay()->diffInDays(\Carbon\Carbon::parse($prod->fecha_compromiso)->startOfDay(), true)
                    : 0;
                $datos = ['produccion_id' => $prod->id, 'orden_id' => $orden->id, 'dias' => $dias]
                    + self::detalle($orden, $producto, $cliente, $prod->fecha_compromiso);

                NotificacionService::crear('retrasado', 'Producción retrasada',
                    "{$producto} — {$cliente} · {$dias} día(s) de retraso", $datos, null, false, true);
                if ($orden->vendedor_id) {
                    NotificacionService::crear('retrasado', 'Tu pedido está atrasado',
                        "{$producto} para {$cliente} · {$dias} día(s) de retraso", $datos, $orden->vendedor_id, false, true);
                }
            }
        }

        // ── 2. Alertar los que vencen en los días escogidos ─────────────────
        // Antes era fijo a 3, 2 y 1 día: cada pieza avisaba tres veces y la
        // campana se llenaba (dueño, 2026-11-03). Ahora se escoge en Gestión →
        // Ajustes; de fábrica, solo el día antes. Sin días escogidos no se
        // consulta nada (el "Entrega hoy" de abajo sigue igual).
        $diasAviso = AjustesSistema::diasAvisoEntrega();
        // Los días se cuentan ABIERTOS (CalendarioNegocio, usuario 2026-12-14): los
        // domingos y festivos no se mandan avisos, así que el sábado avisa también
        // lo que se entrega el lunes ("1 día antes" = el último día abierto antes).
        $distancias = self::distanciasDeAviso($diasAviso);
        $porVencer = empty($distancias) ? collect() : Produccion::where('estado', 'en_proceso')
            ->whereRaw('DATEDIFF(fecha_compromiso, CURDATE()) IN (' . implode(',', $distancias) . ')')
            ->with([
                'ordenItem.producto:id,nombre',
                'ordenItem.orden.cliente:id,nombre,telefono',
                'ordenItem.orden.vendedor:id,nombre',
                'ordenItem.orden.tienda:id,nombre',
            ])
            ->get();

        foreach ($porVencer as $prod) {
            $diasRestantes = (int) now()->startOfDay()
                ->diffInDays(\Carbon\Carbon::parse($prod->fecha_compromiso)->startOfDay(), false);

            $orden   = $prod->ordenItem->orden;
            $cliente = $orden->cliente?->nombre ?? 'Cliente';
            $productoNombre = $prod->ordenItem->producto?->nombre ?? 'Producto';

            NotificacionService::crear(
                'por_vencer',
                "Entrega próxima ({$diasRestantes}d)",
                "{$productoNombre} para {$cliente} — vence en {$diasRestantes} día(s)",
                ['produccion_id' => $prod->id, 'orden_id' => $orden->id, 'dias_restantes' => $diasRestantes]
                    + self::detalle($orden, $productoNombre, $cliente, $prod->fecha_compromiso),
            );
            NotificacionService::crear(
                'por_vencer',
                'Tu pedido vence pronto',
                "{$productoNombre} para {$cliente} — vence en {$diasRestantes} día(s)",
                ['produccion_id' => $prod->id, 'orden_id' => $orden->id, 'dias_restantes' => $diasRestantes]
                    + self::detalle($orden, $productoNombre, $cliente, $prod->fecha_compromiso),
                $orden->vendedor_id,
            );

            Log::info("[DECASA] Producción #{$prod->id} vence en {$diasRestantes} día(s)", [
                'producto'        => $productoNombre,
                'cliente'         => $cliente,
                'fecha_compromiso'=> $prod->fecha_compromiso,
                'orden_id'        => $orden->id,
            ]);
        }

        // ── 3. Alertar entregas que son HOY ──────────────────────────────────
        $entregasHoy = Produccion::whereIn('estado', ['pendiente', 'en_proceso', 'listo'])
            ->whereRaw('DATE(fecha_compromiso) = CURDATE()')
            ->with([
                'ordenItem.producto:id,nombre',
                'ordenItem.orden.cliente:id,nombre,telefono',
                'ordenItem.orden.vendedor:id,nombre',
                'ordenItem.orden.tienda:id,nombre',
            ])
            ->get();

        foreach ($entregasHoy as $prod) {
            $orden    = $prod->ordenItem->orden;
            $producto = $prod->ordenItem->producto?->nombre ?? 'Producto';
            $cliente  = $orden->cliente?->nombre ?? 'Cliente';

            NotificacionService::crear(
                'entrega_hoy',
                '📦 Entrega hoy',
                "{$producto} para {$cliente} se tiene que entregar hoy",
                ['produccion_id' => $prod->id, 'orden_id' => $orden->id]
                    + self::detalle($orden, $producto, $cliente, $prod->fecha_compromiso),
            );
            NotificacionService::crear(
                'entrega_hoy',
                '📦 Tu pedido se entrega hoy',
                "{$producto} para {$cliente} se tiene que entregar hoy",
                ['produccion_id' => $prod->id, 'orden_id' => $orden->id]
                    + self::detalle($orden, $producto, $cliente, $prod->fecha_compromiso),
                $orden->vendedor_id,
            );

            Log::info("[DECASA] Producción #{$prod->id} — entrega HOY", [
                'producto'        => $producto,
                'cliente'         => $cliente,
                'telefono'        => $orden->cliente?->telefono,
                'vendedor'        => $orden->vendedor?->nombre,
                'tienda'          => $orden->tienda?->nombre,
                'orden_id'        => $orden->id,
            ]);
        }

        // ── 4. Atrasados por fecha_entrega_prom (stock o listos para despacho) ─────
        // Cubre items sin producción (stock) y con producción en pendiente/listo/pendiente_despachador.
        // Los items 'en_proceso' ya son detectados por la sección 1.
        //
        // A diferencia de la 1, aquí nada cambia de estado al avisar: un item
        // "listo" esperando que lo despachen se queda "listo" días, así que
        // sin filtro esto le mandaba la misma alerta a soporte y al vendedor
        // TODOS los días, para siempre, mientras nadie lo despachara. Mismo
        // criterio que AvisarRevisionesEncargos: recién atrasado se avisa
        // siempre, lo que ya llevaba días atrasado se recuerda una vez por
        // semana, los lunes, para no volver ruido la lista de atrasados.
        $esLunes = now()->isMonday();

        // Solo lo que al cliente le falta: en una entrega parcial, lo que ya se
        // le entregó no está atrasado aunque su fecha haya pasado (#1328).
        $itemsEntregaAtrasada = OrdenItem::porEntregar()
            ->whereDate('fecha_entrega_prom', '<', $hoy)
            ->whereHas('orden', fn($q) => $q->whereNotIn('estado', ['entregado', 'cancelado']))
            ->where(function ($q) {
                $q->whereDoesntHave('produccion')
                  ->orWhereHas('produccion', fn($q2) =>
                      $q2->whereIn('estado', ['pendiente', 'listo', 'pendiente_despachador'])
                  );
            })
            ->with([
                'producto:id,nombre',
                'orden.cliente:id,nombre,telefono',
                'orden.vendedor:id,nombre',
                'orden.tienda:id,nombre',
            ])
            ->get();

        foreach ($itemsEntregaAtrasada as $item) {
            $orden    = $item->orden;
            $producto = $item->producto?->nombre ?? $item->nombre_custom ?? 'Producto';
            $cliente  = $orden->cliente?->nombre ?? 'Cliente';
            // Mismo cambio de Carbon 3: sin `true` esto daba negativo para
            // una fecha ya pasada, y de paso dejaba sin efecto el freno de
            // abajo (un negativo nunca es > 1).
            $dias     = (int) now()->startOfDay()->diffInDays(
                \Carbon\Carbon::parse($item->fecha_entrega_prom)->startOfDay(), true
            );

            // Lo que ya llevaba días: uno por uno solo los lunes; en el
            // resumen del día va siempre (es la lista de lo atrasado).
            $soloEnResumen = $dias > 1 && ! $esLunes;
            $datos = ['orden_item_id' => $item->id, 'orden_id' => $orden->id, 'dias' => $dias]
                + self::detalle($orden, $producto, $cliente, $item->fecha_entrega_prom);

            NotificacionService::crear(
                'retrasado',
                'Entrega retrasada',
                "{$producto} — {$cliente} · {$dias} día(s) de retraso (sin entregar)",
                $datos,
                null, false, $soloEnResumen,
            );
            NotificacionService::crear(
                'retrasado',
                'Tu pedido no ha sido entregado',
                "{$producto} para {$cliente} · {$dias} día(s) de retraso",
                $datos,
                $orden->vendedor_id, false, $soloEnResumen,
            );
            if ($soloEnResumen) continue;

            Log::warning("[DECASA] Entrega ATRASADA (sin producción activa)", [
                'orden_item_id'     => $item->id,
                'producto'          => $producto,
                'cliente'           => $cliente,
                'telefono'          => $orden->cliente?->telefono,
                'vendedor'          => $orden->vendedor?->nombre,
                'tienda'            => $orden->tienda?->nombre,
                'fecha_entrega_prom'=> $item->fecha_entrega_prom,
                'dias_retraso'      => $dias,
                'orden_id'          => $orden->id,
                'orden_estado'      => $orden->estado,
            ]);
        }

        Log::info('[DECASA] AlertarRetrasoProduccion completado', [
            'fecha'                  => $hoy,
            'marcados_retrasados'    => $vencidos->count(),
            'por_vencer'             => $porVencer->count(),
            'entregas_hoy'           => $entregasHoy->count(),
            'entrega_atrasada_stock' => $itemsEntregaAtrasada->count(),
        ]);
    }

    /**
     * Garantiza que solo haya un job pendiente a la vez en la queue.
     */
    public function uniqueId(): string
    {
        return 'alertar-retraso-produccion';
    }

    /**
     * A cuántos días de calendario están las entregas que hoy se avisan: las que
     * quedan a N días ABIERTOS (N de Gestión → Ajustes). Ej.: con 1 y hoy sábado,
     * el domingo (cerrado) y el lunes: entre hoy y el lunes no hay ningún día
     * abierto en que avisar. Sin días cerrados en medio, da lo mismo de antes.
     *
     * @param  int[]  $diasAviso
     * @return int[]
     */
    public static function distanciasDeAviso(array $diasAviso): array
    {
        if (empty($diasAviso)) return [];

        $hoy = \App\Services\RangoFechas::hoy()->startOfDay();
        $abiertosEnMedio = 0; // días abiertos entre hoy (sin contar) y el día k (sin contar)
        $distancias = [];
        for ($k = 1; $k <= max($diasAviso) + 15; $k++) {
            if (in_array($abiertosEnMedio + 1, $diasAviso, true)) $distancias[] = $k;
            if (\App\Support\CalendarioNegocio::estaAbierto($hoy->copy()->addDays($k))) $abiertosEnMedio++;
            if ($abiertosEnMedio + 1 > max($diasAviso)) break;
        }

        return $distancias;
    }
}
