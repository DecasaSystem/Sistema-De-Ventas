<?php

namespace App\Support;

/**
 * Los estados de un surtido (lo que la fábrica manda a varias tiendas) y por
 * dónde se pasa de uno a otro. Ver TablaDeEstados para el vigilante. Cada
 * tienda del surtido tiene los suyos: EstadosSurtidoTienda.
 *
 * El surtido cierra solo cuando ya no le queda ninguna tienda pendiente
 * (`SurtidoController`): completado si alguna recibió y ninguna rechazó,
 * rechazado en parte si alguna rechazó, cancelado si ninguna recibió ni
 * rechazó. Uno programado no se acepta antes de su fecha, pero sí se cancela.
 */
final class EstadosSurtido extends TablaDeEstados
{
    public const NOMBRES = [
        'programado'        => 'Programado',
        'enviado'           => 'Enviado',
        'completado'        => 'Completado',
        'rechazado_parcial' => 'Rechazado en parte',
        'cancelado'         => 'Cancelado',
    ];

    public const PASOS = [
        // El día que toca lo manda EnviarSurtidoProgramado.
        'programado'        => ['enviado', 'cancelado'],
        'enviado'           => ['completado', 'rechazado_parcial', 'cancelado'],
        'completado'        => [],
        'rechazado_parcial' => [],
        'cancelado'         => [],
    ];

    protected static function que(): string
    {
        return 'un surtido';
    }

    protected static function llave(): string
    {
        return 'surtido';
    }
}
