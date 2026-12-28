<?php

namespace App\Services;

use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Tienda;
use App\Models\Usuario;

/**
 * "Agregar producto" en el detalle de la orden, para quien vende (usuario,
 * 2026-12-28): el cliente ya compró y después dice "quiero una silla más". Con
 * la orden pasada de los días de la garantía el vendedor ya no tenía cómo
 * agregarla y le tocaba hacerlo a un supervisor.
 *
 * No la agrega él: la arma con todo lo de Nueva orden y sale como una solicitud
 * a quien escoja (SolicitudCambioController). No tiene límite de días. Al
 * aprobarla entra por Editar orden, la misma puerta de siempre, así que aparta
 * inventario, va al taller, sube el total y la bonificación igual.
 *
 * Se reconoce porque la solicitud trae solo `items_nuevos`.
 */
class PedirProductosNuevos
{
    /**
     * Dónde se puede. Una entregada ya se cerró: lo que quiera después es una
     * venta nueva. "Lista para entregar" sí, aunque Editar orden ahí no deje
     * tocar productos (ver MARCA).
     */
    private const ESTADOS = ['pendiente_anticipo', 'en_produccion', 'listo_entrega'];

    /**
     * Con esto `OrdenController::update` acepta productos nuevos en una orden
     * lista para entregar. Va en los atributos de la petición, que no se pueden
     * mandar desde afuera: solo la pone quien aprueba la solicitud.
     */
    public const MARCA = 'productos_nuevos_aprobados';

    /** ¿Esta solicitud es solo para agregar productos? */
    public static function es(?array $cambiosOrden, ?array $cambioPago = null): bool
    {
        return ! $cambioPago && ! empty($cambiosOrden['items_nuevos']) && count($cambiosOrden) === 1;
    }

    /** Por qué a esta orden no se le agregan productos así, o null si sí se puede. */
    public static function porQueNo(Orden $orden): ?string
    {
        if ($orden->estado === 'entregado') {
            return 'Esta orden ya se entregó: lo que el cliente quiera ahora va en una orden nueva.';
        }
        if (! in_array($orden->estado, self::ESTADOS, true)) {
            return 'A esta orden no se le pueden agregar productos en el estado en que está.';
        }
        if ($orden->estado === 'listo_entrega' && $orden->tieneDespachoActivo()) {
            return 'Esta orden ya está en una ruta o en una entrega en curso. Pídele a Despacho que la saque antes.';
        }

        return null;
    }

    /** ¿Se le ofrece el botón a esta persona? El supervisor los agrega en Editar orden. */
    public static function puede(Usuario $usuario, Orden $orden): bool
    {
        return CambiosDePlata::requiereAprobacion($usuario, $orden)
            && $orden->laPuedeEditar($usuario)
            && self::porQueNo($orden) === null;
    }

    /**
     * Las filas del resumen: cada producto con lo que quien aprueba necesita
     * ver, y en cuánto queda la orden.
     */
    public static function resumen(Orden $orden, array $filas, array $nuevos): array
    {
        // Agregar solo suma: los descuentos y el flete de la orden no cambian.
        $suma = collect($nuevos)->sum(fn ($n) => (int) ($n['cantidad'] ?? 1) * (float) ($n['precio_unitario'] ?? 0));

        return array_merge($filas, [[
            'label'   => 'Total de la orden',
            'antes'   => round((float) $orden->valor_total, 2),
            'despues' => round((float) $orden->valor_total + $suma, 2),
            'tipo'    => 'plata',
        ]]);
    }

    /**
     * Lo que se pide de un producto, para mostrarlo entero al aprobar. Antes
     * solo salía "Silla × 1 @ $300.000": no se sabía si iba con descuento, si
     * había que fabricarla ni de qué tienda salía.
     */
    public static function detalle(Orden $orden, array $n): array
    {
        $producto   = ! empty($n['producto_id']) ? Producto::find($n['producto_id']) : null;
        $deStock    = $producto && empty($n['es_personalizado']);
        $origenId   = (int) ($n['tienda_origen_id'] ?? $orden->tienda_id);
        $descuento  = (float) ($n['descuento_unitario'] ?? 0);
        $specs      = (array) ($n['specs_personalizacion'] ?? []);

        return [
            'nombre'    => $producto?->nombre ?? ($n['nombre_custom'] ?? 'Producto'),
            'cantidad'  => (int) ($n['cantidad'] ?? 1),
            'precio'    => (float) ($n['precio_unitario'] ?? 0),
            'como_va'   => match (true) {
                ! empty($n['es_restauracion'])               => 'Restauración',
                ! $producto && ! empty($n['producto_unico']) => 'Mueble único',
                ! $producto                                  => 'Diseño especial',
                ! empty($n['fabricar_pedido'])               => 'Para fabricar',
                ! empty($n['es_personalizado'])              => 'Personalizado',
                ! empty($n['retapizar'])                     => OrdenItem::TRABAJOS_FABRICA[OrdenItem::trabajoFabrica($specs)] . ' en fábrica',
                default                                      => 'Del catálogo',
            },
            'variante'  => $producto ? OrdenItem::detalleDeVariante(
                $n['variante_detalle'] ?? null, $n['combo_config_id'] ?? null, $n['variante_id'] ?? null) : null,
            'sale_de'   => $deStock ? Tienda::whereKey($origenId)->value('nombre') : null,
            'juego'     => $n['venta_juego'] ?? null,
            'obsequio'  => ! empty($n['es_regalo']),
            'descuento' => $descuento > 0 ? $descuento : null,
            'descuento_pct' => $descuento > 0 ? ($n['descuento_pct'] ?? null) : null,
            'promocion' => ! empty($n['promocion_id']) ? (Promocion::whereKey($n['promocion_id'])->value('nombre') ?: 'Promoción') : null,
            'fecha'     => ! empty($n['fecha_entrega_prom']) ? substr((string) $n['fecha_entrega_prom'], 0, 10) : null,
            'categoria' => $producto?->categoria ?? ($n['categoria_custom'] ?? null),
            'specs'     => $specs ?: null,
            'fotos'     => array_values(array_filter($n['boceto_urls'] ?? [])),
        ];
    }

    /** "2 × Silla Nube y 1 × Cojín", para los avisos. */
    public static function lista(array $nuevos): string
    {
        return collect($nuevos)->map(fn ($n) => (int) ($n['cantidad'] ?? 1) . ' × '
            . (! empty($n['producto_id']) ? Producto::whereKey($n['producto_id'])->value('nombre') : ($n['nombre_custom'] ?? 'Producto')))
            ->join(', ', ' y ');
    }
}
