<?php

namespace App\Support;

/**
 * Lo de cada tienda dentro de un surtido: espera, y la tienda lo recibe o lo
 * rechaza; quien tiene Surtir lo puede cancelar mientras espera. Una vez
 * respondido no cambia (aceptar ya movió el stock).
 */
final class EstadosSurtidoTienda extends TablaDeEstados
{
    public const NOMBRES = [
        'pendiente' => 'Pendiente',
        'aceptado'  => 'Recibido',
        'rechazado' => 'Rechazado',
        'cancelado' => 'Cancelado',
    ];

    public const PASOS = [
        'pendiente' => ['aceptado', 'rechazado', 'cancelado'],
        'aceptado'  => [],
        'rechazado' => [],
        'cancelado' => [],
    ];

    protected static function que(): string
    {
        return 'lo de una tienda en un surtido';
    }

    protected static function llave(): string
    {
        return 'surtido_tienda';
    }
}
