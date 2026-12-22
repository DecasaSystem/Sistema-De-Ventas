<?php

namespace App\Support;

/**
 * Los estados de una orden y por dónde se puede pasar de uno a otro.
 *
 * Antes la regla estaba repartida: `OrdenController::updateEstado` tenía su
 * tabla, Despacho, Devoluciones, Garantías, el taller y las entregas cambiaban
 * el estado cada uno por su lado, y la pantalla del detalle tenía otra copia.
 * Nada impedía un salto sin sentido: una orden CANCELADA que se marca entregada
 * descuenta inventario que ya se había soltado (pasó en `updateEstado` antes de
 * que su tabla mirara las listas vacías).
 *
 * Aquí hay dos tablas:
 *
 *  - PASOS: todo lo que el SISTEMA puede hacer, por cualquier camino (entregar,
 *    devolver en el camión, garantía, cambio de producto, el taller…). Salió de
 *    anotar cada cambio de estado real mientras corría toda la suite de pruebas
 *    (2026-12-22, 1.777 pruebas) y de leer los sitios que las pruebas no cubren
 *    (Despacho pone "en camino").
 *  - A_MANO: lo que una persona puede pedir desde el detalle de la orden
 *    (`PATCH /ordenes/{id}/estado`). Es más corta a propósito: "en camino" y
 *    "devuelto" los maneja Despacho y Devoluciones, no un botón.
 *
 * Todo cambio de `ordenes.estado` pasa por `Orden` (no hay escrituras con
 * `DB::table('ordenes')` ni `Orden::where()->update()` que lo toquen), así
 * que el modelo lo vigila al guardar (`vigilar`, en TablaDeEstados): en las
 * pruebas un paso fuera de PASOS revienta y en producción queda en el log como
 * "[estado-orden]".
 *
 * Quién lo cambió y cuándo ya lo guarda la bitácora (`Auditable` en Orden).
 */
final class EstadosOrden extends TablaDeEstados
{
    /** Cómo se llama cada estado en pantalla (igual que BadgeEstado.vue). */
    public const NOMBRES = [
        'cotizacion'           => 'Cotización',
        'borrador'             => 'Borrador',
        'pendiente_cotizacion' => 'Pendiente costo',
        'pendiente_anticipo'   => 'En espera',
        'en_produccion'        => 'En producción',
        'listo_entrega'        => 'Listo entrega',
        'en_camino'            => 'En camino',
        'devuelto'             => 'Devuelto',
        'entregado'            => 'Entregado',
        'cancelado'            => 'Cancelado',
    ];

    /**
     * De cada estado, a cuáles puede pasar el sistema.
     *
     * Por qué está cada uno, cuando no es obvio:
     *  - cotizacion → borrador / pendiente_cotizacion: se convierte en su sitio
     *    desde Nueva orden; si se guarda para firmar a distancia queda borrador,
     *    y si trae algo sin precio queda esperando el costo.
     *  - en espera / en producción / listo → entregado: entrega directa ("se lo
     *    llevó de la tienda") y la última entrega de una entrega por partes.
     *  - en espera / en producción / listo → devuelto: lo que vuelve en el
     *    camión o el daño antes de entregar (Devoluciones).
     *  - en espera / en producción → en camino: una ruta lleva lo que esté
     *    listo aunque la orden tenga algo más en el taller.
     *  - en camino → en espera / en producción / listo: sacarla de la ruta;
     *    a dónde vuelve lo dice el taller (`estadoTrasEntrega`).
     *  - devuelto → …: la decisión de Devoluciones (vuelve al taller, se lleva
     *    otra vez, se cambia, se quita o se cancela).
     *  - entregado → en espera / en producción / listo: garantía que se arregla,
     *    cambio de producto que trae algo nuevo, deshacer una entrega.
     *  - entregado → cancelado: reembolso de garantía de todo lo que tenía.
     *  - cancelado: de aquí no se sale. Una venta cancelada soltó su inventario
     *    y su bonificación; revivirla los dejaría descuadrados.
     */
    public const PASOS = [
        'cotizacion'           => ['borrador', 'pendiente_cotizacion', 'pendiente_anticipo', 'cancelado'],
        'borrador'             => ['pendiente_cotizacion', 'pendiente_anticipo', 'cancelado'],
        'pendiente_cotizacion' => ['pendiente_anticipo', 'cancelado'],
        'pendiente_anticipo'   => ['en_produccion', 'listo_entrega', 'en_camino', 'devuelto', 'entregado', 'cancelado'],
        'en_produccion'        => ['pendiente_anticipo', 'listo_entrega', 'en_camino', 'devuelto', 'entregado', 'cancelado'],
        'listo_entrega'        => ['pendiente_anticipo', 'en_produccion', 'en_camino', 'devuelto', 'entregado', 'cancelado'],
        'en_camino'            => ['pendiente_anticipo', 'en_produccion', 'listo_entrega', 'devuelto', 'entregado'],
        'devuelto'             => ['pendiente_anticipo', 'en_produccion', 'listo_entrega', 'entregado', 'cancelado'],
        'entregado'            => ['pendiente_anticipo', 'en_produccion', 'listo_entrega', 'cancelado'],
        'cancelado'            => [],
    ];

    /**
     * Lo que se puede pedir a mano en `updateEstado` (antes estaba escrita
     * ahí mismo, con sus comentarios: se movió tal cual).
     *
     * 'entregado' directo es para cuando el cliente se llevó el producto de la
     * tienda al pagar y no se marcó entrega inmediata al hacer la orden. No
     * pasa por despacho porque no hubo transporte. Descuenta inventario igual
     * que una entrega normal.
     *
     * Una lista vacía significa "de este estado no se sale a mano", no "vale
     * cualquier cosa": con la comprobación de antes una orden CANCELADA se podía
     * marcar como entregada.
     */
    public const A_MANO = [
        'borrador'             => ['cancelado'],
        'pendiente_cotizacion' => ['cancelado'],
        'pendiente_anticipo'   => ['en_produccion', 'listo_entrega', 'entregado', 'cancelado'],
        'en_produccion'        => ['listo_entrega', 'entregado', 'cancelado'],
        // Se puede desmarcar (volver a la espera) o cancelar, las dos solo sin
        // despacho activo (ver updateEstado); lo demás lo maneja Despacho.
        'listo_entrega'        => ['pendiente_anticipo', 'en_produccion', 'cancelado'],
        'en_camino'            => [],
        // Volvió algo en el camión. De aquí se sale por la decisión que se tome
        // en Devoluciones —vuelve al taller o se cancela—, no a mano desde la
        // orden: cambiarlo por este lado dejaría la devolución abierta para
        // siempre y a nadie esperándola.
        'devuelto'             => [],
        // Estados finales a mano: de aquí no se sale.
        'entregado'            => [],
        'cancelado'            => [],
    ];

    /**
     * A qué estados se puede pedir pasar a mano desde `$de`, o null si `$de`
     * no está en la tabla (un estado que no se conoce no se frena aquí: lo
     * vigila `vigilar`).
     */
    public static function aMano(?string $de): ?array
    {
        return self::A_MANO[$de] ?? null;
    }

    protected static function que(): string
    {
        return 'una orden';
    }

    protected static function llave(): string
    {
        return 'orden';
    }
}
