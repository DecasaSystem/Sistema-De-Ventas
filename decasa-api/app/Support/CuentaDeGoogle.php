<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;

/** De quién es la cuenta de Google con la que alguien acaba de tocar el botón. */
final class CuentaDeGoogle
{
    public static function configurado(): bool
    {
        return (bool) config('services.google.client_id');
    }

    /**
     * Comprueba el ID token con Google y devuelve de quién es (o null).
     *
     * Se le pregunta a Google en vez de validar la firma aquí para no sumar
     * una dependencia entera por un puñado de entradas al día: Google revisa
     * firma y vencimiento, y de este lado queda comprobar que el token sea
     * para ESTA aplicación y que el correo esté verificado. Sin lo primero,
     * cualquiera podría entrar con un token sacado de otra app.
     *
     * @return array{email:string, sub:string}|null
     */
    public static function de(string $credencial): ?array
    {
        if (! self::configurado()) return null;
        try {
            $res = Http::timeout(10)->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $credencial]);
        } catch (\Throwable) {
            return null;
        }
        if (! $res->successful()) return null;

        $datos = $res->json();
        if (($datos['aud'] ?? null) !== config('services.google.client_id')
            || empty($datos['email'])
            || empty($datos['sub'])
            || ! in_array($datos['email_verified'] ?? false, [true, 'true'], true)) {
            return null;
        }

        return ['email' => $datos['email'], 'sub' => $datos['sub']];
    }

    /**
     * ¿Es el mismo buzón? Gmail no mira los puntos ni lo que va después de un
     * "+": quien se escribió juan.perez@ puede tener la cuenta como juanperez@.
     */
    public static function mismoCorreo(string $a, string $b): bool
    {
        return self::buzon($a) === self::buzon($b);
    }

    private static function buzon(string $correo): string
    {
        [$nombre, $sitio] = explode('@', mb_strtolower(trim($correo)), 2) + ['', ''];
        if (in_array($sitio, ['gmail.com', 'googlemail.com'], true)) {
            return str_replace('.', '', explode('+', $nombre)[0]) . '@gmail.com';
        }

        return $nombre . '@' . $sitio;
    }
}
