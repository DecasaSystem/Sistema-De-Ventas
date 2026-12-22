<?php

namespace App\Support;

/**
 * Los estados de una pieza del taller (`produccion.estado`) y por dónde se
 * pasa de uno a otro. Ver TablaDeEstados para el vigilante.
 *
 * PASOS salió de anotar cada cambio real mientras corría toda la suite
 * (2026-12-22) y de leer los sitios que las pruebas no cubren: devolver un
 * paso, el aviso de las 7 a. m. (retrasado), mover la fecha (retrasado vuelve
 * a en proceso), el cambio a mano de la pantalla de Producción.
 *
 * El cambio a mano (`PATCH /produccion/{id}`) hoy deja escoger cualquiera de
 * pendiente, en proceso, listo, retrasado, entregado o cancelado desde
 * cualquier estado. Los pasos raros que eso permite (de Cancelado a Listo, de
 * Entregado a En proceso…) no están aquí a propósito: en producción solo se
 * anotan en el log; si se cierra el cambio a mano es decisión del usuario.
 */
final class EstadosProduccion extends TablaDeEstados
{
    public const NOMBRES = [
        'pendiente'             => 'Pendiente',
        'en_proceso'            => 'En proceso',
        'retrasado'             => 'Retrasado',
        'pendiente_despachador' => 'Por despachar',
        'listo'                 => 'Listo',
        'en_reserva'            => 'En la Reserva',
        'entregado'             => 'Entregado',
        'cancelado'             => 'Cancelado',
    ];

    /**
     * Por qué está cada uno, cuando no es obvio:
     *  - pendiente → listo / entregado: la pieza se da por hecha o se entrega
     *    sin pasar por el taller (se lo llevó de la tienda, marcada a mano).
     *  - pendiente → por despachar: garantía que solo tiene el paso de despacho.
     *  - en proceso / retrasado → pendiente: daño o devolución antes de
     *    entregar; vuelve a esperar arranque.
     *  - retrasado → en proceso: se le dio una fecha que todavía no llega
     *    (`Produccion::moverFechaCompromiso`) o se cambió a mano.
     *  - por despachar / listo → en proceso: devolver un paso con defecto o
     *    regresar del camión al taller (RetornoAlTaller).
     *  - listo → pendiente: se dañó antes de entregar (Devoluciones).
     *  - entregado → listo: se deshizo la entrega.
     *  - entregado → pendiente: garantía o devolución que se arregla.
     *  - cancelado → pendiente: "Descancelar".
     *  - en la Reserva: ya es stock de la fábrica; de aquí no se sale.
     */
    public const PASOS = [
        'pendiente'             => ['en_proceso', 'retrasado', 'pendiente_despachador', 'listo', 'entregado', 'cancelado'],
        'en_proceso'            => ['pendiente', 'retrasado', 'pendiente_despachador', 'listo', 'en_reserva', 'entregado', 'cancelado'],
        'retrasado'             => ['pendiente', 'en_proceso', 'pendiente_despachador', 'listo', 'en_reserva', 'entregado', 'cancelado'],
        'pendiente_despachador' => ['en_proceso', 'retrasado', 'listo', 'entregado', 'cancelado'],
        'listo'                 => ['pendiente', 'en_proceso', 'entregado', 'cancelado'],
        'en_reserva'            => [],
        'entregado'             => ['pendiente', 'listo'],
        'cancelado'             => ['pendiente'],
    ];

    protected static function que(): string
    {
        return 'una pieza del taller';
    }

    protected static function llave(): string
    {
        return 'produccion';
    }
}
