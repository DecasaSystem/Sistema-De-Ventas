<?php

namespace App\Support;

/**
 * Los códigos de 6 números de Google Authenticator y parecidas (TOTP, RFC 6238:
 * SHA-1, 30 segundos). Son veinte líneas de un estándar que no cambia: no valía
 * sumar una librería. Las pruebas usan los valores de la norma.
 */
final class CodigoDeApp
{
    private const LETRAS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const SEGUNDOS = 30;

    /** 160 bits en base32, lo que piden las apps. */
    public static function secretoNuevo(): string
    {
        $s = '';
        for ($i = 0; $i < 32; $i++) $s .= self::LETRAS[random_int(0, 31)];

        return $s;
    }

    /** Lo que lleva el QR. */
    public static function enlace(string $secreto, string $cuenta, string $programa): string
    {
        return 'otpauth://totp/' . rawurlencode($programa . ':' . $cuenta)
            . '?secret=' . $secreto . '&issuer=' . rawurlencode($programa) . '&digits=6&period=' . self::SEGUNDOS;
    }

    /**
     * A qué turno de 30 segundos corresponde el código, o null si no es bueno.
     * Se acepta el anterior y el siguiente: los relojes no van iguales.
     */
    public static function turno(string $secreto, string $codigo, ?int $ahora = null): ?int
    {
        if (! preg_match('/^\d{6}$/', $codigo)) return null;
        $este = intdiv($ahora ?? now()->timestamp, self::SEGUNDOS);

        foreach ([$este, $este - 1, $este + 1] as $turno) {
            if (hash_equals(self::en($secreto, $turno), $codigo)) return $turno;
        }

        return null;
    }

    public static function en(string $secreto, int $turno): string
    {
        $h = hash_hmac('sha1', pack('J', $turno), self::bytes($secreto), true);
        $n = unpack('N', substr($h, ord($h[19]) & 0xf, 4))[1] & 0x7fffffff;

        return str_pad((string) ($n % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    private static function bytes(string $base32): string
    {
        $bits = '';
        foreach (str_split($base32) as $l) $bits .= str_pad(decbin((int) strpos(self::LETRAS, $l)), 5, '0', STR_PAD_LEFT);

        return implode('', array_map(fn ($b) => chr(bindec($b)), str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8)));
    }
}
