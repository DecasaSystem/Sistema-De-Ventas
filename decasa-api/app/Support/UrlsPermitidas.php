<?php

namespace App\Support;

/**
 * Direcciones que el servidor puede descargar por su cuenta.
 *
 * Para meter una foto en un PDF, el servidor la descarga. Si aceptara
 * cualquier dirección, una "foto" escrita a mano lo mandaba a leer direcciones
 * internas o archivos del propio servidor. Antes la revisión era
 * `str_contains`, que dejaba pasar `s3.cualquier-sitio.com` o
 * `res.cloudinary.com.otro.com`, y el correo de la cotización no revisaba
 * nada (revisión de seguridad, 2026-11-14).
 */
class UrlsPermitidas
{
    /**
     * Solo https y solo de donde se guardan las fotos: Cloudinary y, si se
     * configura (AWS_BUCKET), nuestro balde de S3. Antes valía cualquier
     * amazonaws.com, que es de cualquiera (S12, 2026-12-26).
     *
     * De Cloudinary vale cualquier cuenta a propósito: es para PINTAR lo que ya
     * está guardado, y una foto vieja de otra cuenta desaparecería del PDF. Lo
     * que se guarda de aquí en adelante lo cuida UrlDeArchivo::esNuestro.
     */
    public static function esFoto(string $url): bool
    {
        if (preg_match('/[\x00-\x20\\\\]/', $url) || parse_url($url, PHP_URL_USER) !== null) return false;
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') return false;
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host === 'res.cloudinary.com') {
            // "fetch" trae la imagen de otro sitio: eso no es una foto subida.
            return ! preg_match('#^/[^/]+/[^/]+/fetch/#', (string) parse_url($url, PHP_URL_PATH));
        }

        $balde = strtolower((string) config('filesystems.disks.s3.bucket'));
        return $balde !== '' && preg_match('#^' . preg_quote($balde, '#') . '\.s3([.-][a-z0-9-]+)?\.amazonaws\.com$#', $host) === 1;
    }

    /**
     * El servicio de avisos push del navegador. El servidor le manda cada
     * aviso a la dirección que registró el aparato; sin esta lista cualquier
     * sesión podía registrar una dirección propia o interna y el servidor le
     * hacía peticiones.
     */
    public static function esServicioPush(string $url): bool
    {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') return false;
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        foreach (['fcm.googleapis.com', 'android.googleapis.com', 'updates.push.services.mozilla.com',
                  'push.services.mozilla.com', 'notify.windows.com', 'push.apple.com'] as $dominio) {
            if ($host === $dominio || str_ends_with($host, '.' . $dominio)) return true;
        }
        return false;
    }
}
