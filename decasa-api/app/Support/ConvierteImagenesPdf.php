<?php

namespace App\Support;

/**
 * Conversión de imágenes a base64 para DomPDF, que no resuelve URLs remotas
 * ni formatos AVIF por sí solo.
 */
trait ConvierteImagenesPdf
{
    protected function urlToBase64(?string $url): ?string
    {
        if (! $url) return null;

        // Un comprobante o un anexo puede ser un PDF (raw de Cloudinary): no
        // es una imagen y DomPDF no lo puede pintar. Quien lo muestre, que
        // ponga el enlace.
        $ruta = strtolower(parse_url($url, PHP_URL_PATH) ?? '');
        if (str_ends_with($ruta, '.pdf') || str_contains($ruta, '/raw/upload/')) return null;

        // Un video (boceto, garantía) no se puede pintar: va su primer cuadro.
        $url = VideosCloudinary::comoFoto($url);

        // Solo https de Cloudinary o S3 (ver UrlsPermitidas).
        if (! UrlsPermitidas::esFoto($url)) {
            \Log::warning('urlToBase64: URL de dominio no permitido', ['url' => $url]);
            return null;
        }

        try {
            $bytes = file_get_contents($url, false, stream_context_create([
                // Sin seguir redirecciones: un dominio permitido no puede
                // mandar al servidor a otra parte.
                'http' => ['timeout' => 5, 'follow_location' => 0],
                'ssl'  => ['verify_peer' => true],
            ]));
            return $bytes ? 'data:image/png;base64,' . base64_encode($bytes) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    protected function avifToPngBase64(string $path): ?string
    {
        if (! file_exists($path)) return null;
        try {
            $img = imagecreatefromavif($path);
            ob_start();
            imagepng($img);
            $data = ob_get_clean();
            imagedestroy($img);
            return 'data:image/png;base64,' . base64_encode($data);
        } catch (\Throwable) {
            return null;
        }
    }
}
