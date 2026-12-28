<?php

namespace App\Services;

use App\Models\Usuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * "Olvidé mi contraseña" (usuario, 2026-12-28).
 *
 * El enlace va firmado y no se guarda: lleva quién y hasta cuándo, y la firma
 * incluye la contraseña y el correo de ese momento. Por eso sirve una sola vez:
 * al cambiar cualquiera de los dos, por aquí o por otro lado, ya no cuadra.
 *
 * Solo se manda a correos CONFIRMADOS (App\Jobs\EnviarRecuperarClave): muchas
 * cuentas nacieron con correos inventados, y ese buzón puede ser de un extraño
 * que con el enlace se quedaba con la cuenta.
 */
final class RecuperarClave
{
    public const MINUTOS = 60;

    public static function llave(Usuario $u): string
    {
        $hasta = now()->addMinutes(self::MINUTOS)->timestamp;

        return "{$u->id}.{$hasta}." . self::firma($u, $hasta);
    }

    /** De quién es, o null si no sirve (vencida, usada, cambiada, cuenta apagada). */
    public static function deQuien(string $llave, bool $bloquear = false): ?Usuario
    {
        if (! preg_match('/^(\d{1,12})\.(\d{10})\.([0-9a-f]{64})$/D', $llave, $p) || (int) $p[2] < now()->timestamp) return null;
        $u = Usuario::query()->puedeEntrar()->when($bloquear, fn ($q) => $q->lockForUpdate())->find((int) $p[1]);

        return $u && hash_equals(self::firma($u, (int) $p[2]), $p[3]) ? $u : null;
    }

    /** Null si el enlace ya no sirve. Cierra las sesiones que tuviera abiertas. */
    public static function cambiar(string $llave, string $clave): ?Usuario
    {
        return DB::transaction(function () use ($llave, $clave) {
            // Con la fila bloqueada: dos toques seguidos no la usan dos veces.
            $u = self::deQuien($llave, true);
            if (! $u) return null;

            $u->forceFill(['password' => Hash::make($clave)])->save();
            $u->cortarAccesos();

            return $u;
        });
    }

    private static function firma(Usuario $u, int $hasta): string
    {
        return hash_hmac('sha256', implode('|', ['recuperar-clave', $u->id, $hasta, $u->password, mb_strtolower((string) $u->email)]),
            (string) config('app.key'));
    }
}
