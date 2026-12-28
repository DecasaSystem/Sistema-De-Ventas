<?php

namespace App\Support;

use App\Models\Usuario;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * La seña de que en este aparato ya entró esta persona alguna vez.
 *
 * El freno por cuenta (FrenoDeEntrada) tenía un lado malo: cualquiera que
 * supiera el correo de alguien podía fallar la contraseña a propósito y dejarlo
 * por fuera. Con el pase, el aparato conocido lleva su propia cuenta de
 * intentos y su propio cupo: lo que haga un extraño desde otro lado no lo toca.
 *
 * NO sirve para entrar: sin la contraseña no abre nada. Va firmado con la llave
 * de la aplicación, así que nadie se fabrica uno. Lo guarda la app y lo manda en
 * la cabecera X-Aparato al entrar.
 */
class PaseDeAparato
{
    public const CABECERA = 'X-Aparato';
    /** Los de todas las cuentas que han entrado ahí, separados por coma. */
    public const TODOS = 'X-Aparatos';

    public static function crear(Usuario $u): string
    {
        $base = $u->id . '.' . Str::random(24);

        return $base . '.' . self::firma($base);
    }

    /** De quién es el pase, o null si no trae o no es de verdad. */
    public static function dueno(?string $pase): ?int
    {
        if (! $pase || ! preg_match('/^(\d{1,10})\.[A-Za-z0-9]{24}\.[a-f0-9]{64}$/', $pase, $m)) return null;
        [$base, $firma] = [Str::beforeLast($pase, '.'), Str::afterLast($pase, '.')];

        return hash_equals(self::firma($base), $firma) ? (int) $m[1] : null;
    }

    /** El que viene en la petición, solo si es de verdad. */
    public static function deLaPeticion(Request $r): ?string
    {
        $pase = $r->header(self::CABECERA);

        return is_string($pase) && self::dueno($pase) !== null ? $pase : null;
    }

    /**
     * ¿Esta persona ya había entrado en este aparato? Mira todos los pases que
     * tiene guardados el navegador (X-Aparatos) y no solo el del correo escrito:
     * con Google no se sabe quién es hasta que Google contesta, y en un
     * computador compartido el último pase puede ser de otro.
     */
    public static function conocido(Usuario $u, Request $r): bool
    {
        return collect(explode(',', (string) $r->header(self::TODOS)))->take(10)
            ->push((string) $r->header(self::CABECERA))
            ->contains(fn ($p) => self::dueno(trim($p)) === (int) $u->id);
    }

    private static function firma(string $base): string
    {
        return hash_hmac('sha256', 'pase-de-aparato|' . $base, (string) config('app.key'));
    }
}
