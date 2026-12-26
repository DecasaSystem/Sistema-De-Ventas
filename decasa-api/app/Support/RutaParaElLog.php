<?php

namespace App\Support;

/**
 * La ruta como se puede anotar en el log: sin las llaves que van en ella. Quien
 * leyera el log con un enlace de invitación o de firma vivo podría usarlo.
 */
final class RutaParaElLog
{
    public static function limpia(string $ruta): string
    {
        return preg_replace('~(?<=/)[A-Za-z0-9_-]{32,}(?=/|$)~', '…', $ruta) ?? '';
    }
}
