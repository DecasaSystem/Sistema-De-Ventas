<?php

namespace App\Support;

use App\Services\RangoFechas;
use Illuminate\Validation\ValidationException;

/**
 * La fecha prometida al cliente no se pone en un día que ya pasó.
 *
 * Usuario, 2026-12-02: "a veces por equivocación ponen un día anterior,
 * entonces la orden ya se queda como atrasada" (la lista de Órdenes marca
 * atrasada toda fecha prometida anterior a hoy). La pantalla ya no deja
 * escoger esos días; esto lo frena también aquí.
 *
 * Solo se frena una fecha NUEVA o CAMBIADA: una orden vieja que ya tenía su
 * fecha prometida en el pasado se sigue editando por otra cosa (notas, fotos,
 * precio) sin que le exijan cambiarla. "Hoy" es el de Bogotá: después de las
 * 7 p. m. en UTC ya sería mañana.
 */
class FechaPrometida
{
    public const MENSAJE = 'La fecha prometida al cliente no puede ser anterior a hoy. Escoge hoy o un día después.';

    /**
     * @param  string|null  $nueva      Lo que llega (Y-m-d o con hora).
     * @param  array        $anteriores Fechas que ya tenía guardadas (no se frenan).
     * @param  string       $campo      Llave del error de validación.
     */
    public static function frenarSiYaPaso(?string $nueva, array $anteriores, string $campo): void
    {
        $nueva = $nueva ? substr(trim($nueva), 0, 10) : null;
        if (! $nueva) {
            return;
        }

        $anteriores = array_map(fn ($f) => substr((string) $f, 0, 10), array_filter($anteriores));
        if (in_array($nueva, $anteriores, true)) {
            return;
        }

        if ($nueva < RangoFechas::hoyTexto()) {
            throw ValidationException::withMessages([$campo => self::MENSAJE]);
        }
    }
}
