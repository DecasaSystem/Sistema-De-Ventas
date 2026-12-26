<?php

namespace App\Services;

use App\Models\ConsultaCosto;
use App\Models\Usuario;
use App\Support\AjustesSistema;

/**
 * Bajar el precio que fábrica respondió en una consulta de costo.
 *
 * El vendedor que preguntó lo podía bajar solo a lo que quisiera (hasta 99 %, o
 * a $0 escribiendo el precio exacto), aunque el mismo cambio en Editar orden sí
 * pide aprobación. Decisión del usuario (2026-12-26): lo baja solo hasta un tope
 * (Gestión → Ajustes, 5 % de fábrica) y de ahí para abajo lo aprueba un
 * supervisor (SolicitudCambioController).
 *
 * El tope se cuenta siempre sobre lo que respondió fábrica (`precio_final`), no
 * sobre el precio de hoy: bajar 5 % varias veces no suma más de 5 %.
 */
final class RebajaDeConsulta
{
    /** Un peso de holgura: el 5 % de un precio con decimales no puede dar "se pasó". */
    private const HOLGURA = 1.0;

    /** @return array<int, float> consulta_item_id => precio nuevo, solo lo que cambia de verdad */
    public static function precios(ConsultaCosto $consulta, array $data): array
    {
        $consulta->loadMissing('items.ordenItem');
        $pedidos = collect($data['items'] ?? [])->keyBy(fn ($i) => (int) $i['consulta_item_id']);
        $nuevos  = [];

        foreach ($consulta->items as $ci) {
            if (! $ci->ordenItem) continue;

            if ($pedidos->isNotEmpty()) {
                if (! $pedidos->has($ci->id)) continue;
                $nuevo = round((float) $pedidos[$ci->id]['precio_ajustado'], 2);
            } else {
                $nuevo = round((float) $ci->precio_final * (1 - (float) ($data['descuento_pct'] ?? 0) / 100), 2);
            }

            if ($nuevo !== round((float) $ci->ordenItem->precio_unitario, 2)) $nuevos[$ci->id] = $nuevo;
        }

        return $nuevos;
    }

    /** ¿Esta persona necesita que un supervisor le apruebe estos precios? */
    public static function requiereAprobacion(Usuario $u, ConsultaCosto $consulta, array $precios): bool
    {
        if ($u->puede('cambios_plata.aprobar')) return false;

        $tope = AjustesSistema::topeRebajaConsulta();

        return $consulta->items->contains(function ($ci) use ($precios, $tope) {
            if (! array_key_exists($ci->id, $precios)) return false;
            // Subirlo, o dejarlo como un supervisor ya lo aprobó, no es una rebaja nueva.
            if ($precios[$ci->id] >= (float) $ci->ordenItem->precio_unitario) return false;

            return $precios[$ci->id] < (float) $ci->precio_final * (1 - $tope / 100) - self::HOLGURA;
        });
    }

    /** Las filas que ve el supervisor al aprobar: antes, después y cuánto es sobre lo de fábrica. */
    public static function filas(ConsultaCosto $consulta, array $precios): array
    {
        $consulta->loadMissing('items.ordenItem.producto:id,nombre');

        return $consulta->items->filter(fn ($ci) => array_key_exists($ci->id, $precios))->map(function ($ci) use ($precios) {
            $nombre  = $ci->ordenItem->nombre_custom ?: ($ci->ordenItem->producto?->nombre ?? "Producto #{$ci->orden_item_id}");
            $fabrica = (float) $ci->precio_final;
            $pct     = $fabrica > 0 ? round((1 - $precios[$ci->id] / $fabrica) * 100, 1) : 0;

            return [
                'label'   => "{$nombre} — precio" . ($pct > 0 ? ' (' . str_replace('.', ',', (string) $pct) . ' % menos de lo que respondió fábrica)' : ''),
                'antes'   => round((float) $ci->ordenItem->precio_unitario, 2),
                'despues' => $precios[$ci->id],
                'tipo'    => 'plata',
            ];
        })->values()->all();
    }

    /** Lo que se guarda en la solicitud (`cambios_orden`) y se aplica al aprobarla. */
    public static function pedido(ConsultaCosto $consulta, array $precios): array
    {
        return ['precio_consulta' => [
            'consulta_id' => $consulta->id,
            'items'       => collect($precios)->map(fn ($p, $id) => ['consulta_item_id' => $id, 'precio_ajustado' => $p])->values()->all(),
        ]];
    }
}
