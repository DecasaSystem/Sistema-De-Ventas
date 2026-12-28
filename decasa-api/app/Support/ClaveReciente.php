<?php

namespace App\Support;

use App\Models\Usuario;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Para lo grave se vuelve a pedir la contraseña (auditoría de seguridad, S7;
 * usuario, 2026-12-26: cambiar roles, pagar nómina y cambiar correos). Quien
 * coja un celular con la sesión abierta puede mirar, pero no llevarse plata ni
 * quedarse con una cuenta.
 *
 * Se pide una vez y vale MINUTOS en esa sesión: pagar una nómina entera va en
 * varias peticiones. Recién entrado no se pide, que la acaba de escribir.
 *
 * Una ruta va con el middleware `clave`; si depende de qué se cambia (la ficha
 * manda todos los campos), `ClaveReciente::exigir()` en el controlador, antes
 * de guardar nada: la app repite la petición igual después de pedirla.
 */
final class ClaveReciente
{
    public const MINUTOS = 15;

    /** En el nombre de la sesión que abrió otra cuenta (perfiles alternos). */
    public const ABIERTA_DESDE = ' · desde la cuenta de ';

    public static function exigir(Request $request): void
    {
        if (self::tiene($request)) return;

        // 409 y no 403: no es que no pueda, falta que confirme. El mensaje es
        // para una app vieja abierta, que no sabe pedirla.
        throw new HttpResponseException(response()->json([
            'message'    => 'Este cambio pide tu contraseña. Recarga la página y vuelve a intentar.',
            'pide_clave' => true,
        ], 409));
    }

    public static function tiene(Request $request): bool
    {
        $yo = $request->user();
        $s  = $yo?->currentAccessToken();
        // Con sesión de verdad siempre hay token; las pruebas usan actingAs.
        if (! $s instanceof PersonalAccessToken) return app()->runningUnitTests();

        // La que abrió sola otra cuenta no cuenta como recién entrada: ahí
        // nadie escribió la contraseña de esta persona.
        if (! str_contains((string) $s->name, self::ABIERTA_DESDE) && $s->created_at?->gt(now()->subMinutes(self::MINUTOS))) {
            return true;
        }

        return self::cache()->get(self::llave($s)) === self::huella($yo);
    }

    /** Escribió bien la contraseña en esta sesión. */
    public static function anotar(Request $request): void
    {
        $s = $request->user()->currentAccessToken();
        if ($s instanceof PersonalAccessToken) {
            self::cache()->put(self::llave($s), self::huella($request->user()), now()->addMinutes(self::MINUTOS));
        }
    }

    private static function llave(PersonalAccessToken $s): string
    {
        return 'clave-reciente:' . $s->getKey();
    }

    /** Si le cambian la contraseña, lo confirmado con la de antes no vale. */
    private static function huella(Usuario $u): string
    {
        return hash('sha256', $u->id . '|' . $u->password);
    }

    /** La misma del freno de la entrada: archivos, sin viajes a la base. */
    private static function cache()
    {
        return Cache::store(config('cache.limiter'));
    }
}
