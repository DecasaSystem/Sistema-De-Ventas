<?php

namespace App\Support;

/**
 * Videos cortos que se adjuntan donde antes solo había fotos.
 *
 * Pedido del usuario (2026-12-02): poder mandar un video en los diseños
 * especiales (bocetos) y en las garantías, "comprimidos y de ciertos
 * segundos", recortándolo antes como en WhatsApp. El plan de Cloudinary es el
 * gratis: por eso el tope es corto y el video se guarda ya recortado y
 * reducido (ver UploadController::firmaVideo).
 *
 * El enlace del video se guarda en las mismas columnas de fotos
 * (`boceto_fotos`, `garantias.fotos`…): no hizo falta migración. Lo que no
 * sabe pintar un video —el PDF de DomPDF, la IA de costos— recibe un cuadro
 * del video como JPG, que Cloudinary saca solo cambiando el enlace.
 */
class VideosCloudinary
{
    /** Segundos que puede durar un video adjunto (pedido: "25, 30 segundos"). */
    public const SEGUNDOS_MAXIMOS = 30;

    /** Lado más largo con que se guarda (720p): se ve bien en el celular y pesa poco. */
    public const LADO_MAXIMO = 1280;

    /**
     * Carpetas que aceptan video. Las fotos de catálogo, telas y firmas no.
     * 2026-12-03 (usuario): también entregas y comprobantes ("facturas" es la
     * carpeta del comprobante del anticipo en Nueva orden).
     */
    public const CARPETAS = ['bocetos', 'garantias', 'entregas', 'comprobantes', 'facturas'];

    /**
     * ¿Es un video que se subió a NUESTRA cuenta de Cloudinary? Donde el
     * servidor recibe un enlace en vez del archivo (la entrega), solo se
     * acepta eso: nada de enlaces de otra parte.
     */
    public static function esVideoSubido(mixed $url): bool
    {
        if (! is_string($url) || strlen($url) > 500) return false;
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') return false;
        if (strtolower((string) parse_url($url, PHP_URL_HOST)) !== 'res.cloudinary.com') return false;

        $ruta  = (string) parse_url($url, PHP_URL_PATH);
        $nube  = (string) config('services.cloudinary.cloud_name');
        return str_contains($ruta, '/video/upload/')
            && ($nube === '' || str_starts_with($ruta, "/{$nube}/"));
    }

    /** ¿El enlace es un video de Cloudinary (o un archivo de video)? */
    public static function esVideo(?string $url): bool
    {
        if (! $url) return false;
        $ruta = strtolower((string) parse_url($url, PHP_URL_PATH));
        return str_contains($ruta, '/video/upload/')
            || (bool) preg_match('/\.(mp4|mov|webm|m4v|3gp)$/', $ruta);
    }

    /**
     * Un cuadro del video como JPG (el primero), para el PDF y para la IA.
     * Cloudinary lo saca del mismo video: basta con pedir el enlace en .jpg.
     */
    public static function cuadro(string $url, int $ancho = 1200): string
    {
        if (! str_contains($url, 'res.cloudinary.com') || ! str_contains($url, '/video/upload/')) {
            return $url;
        }
        [$antes, $despues] = explode('/video/upload/', $url, 2);
        $despues = preg_replace('/\.[a-z0-9]{2,4}$/i', '', strtok($despues, '?#'));
        return "{$antes}/video/upload/so_0,w_{$ancho},c_limit,q_auto/{$despues}.jpg";
    }

    /** El enlace tal cual si es foto; el cuadro si es video. */
    public static function comoFoto(?string $url): ?string
    {
        return $url && self::esVideo($url) ? self::cuadro($url) : $url;
    }

    /**
     * Lo que Cloudinary le hace al video al recibirlo, antes de guardarlo
     * ("incoming transformation"): queda solo el tramo escogido, a 720p como
     * máximo, en MP4/H.264 (el que reproducen Android, iPhone y el PC) y con
     * la calidad que Cloudinary ve suficiente. Así lo guardado nunca pasa del
     * tope aunque el celular no haya podido comprimirlo.
     */
    public static function transformacion(float $inicio, float $fin): string
    {
        $inicio = max(0, round($inicio, 2));
        $fin    = min(round($fin, 2), $inicio + self::SEGUNDOS_MAXIMOS);
        $lado   = self::LADO_MAXIMO;

        return "so_{$inicio},eo_{$fin},w_{$lado},h_{$lado},c_limit,q_auto:eco,vc_h264,ac_aac";
    }
}
