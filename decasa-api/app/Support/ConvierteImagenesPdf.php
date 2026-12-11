<?php

namespace App\Support;

/**
 * Conversión de imágenes a base64 para DomPDF, que no resuelve URLs remotas
 * ni formatos AVIF por sí solo.
 */
trait ConvierteImagenesPdf
{
    /** Una foto de un PDF no pasa de esto; más es un error o un abuso. */
    private const MAX_BYTES_IMAGEN_PDF = 10 * 1024 * 1024;

    /**
     * ¿Es de donde guardamos las fotos? Cloudinary (donde sube todo
     * UploadController) y Amazon S3 (fotos viejas).
     *
     * Antes se miraba con str_contains, y pasaban hosts como
     * `res.cloudinary.com.atacante.tld` o `s3.10.0.0.5.nip.io`: el servidor
     * iba a buscar la "foto" a donde dijera el link, incluida la red interna
     * del contenedor. Ahora el host tiene que ser ese dominio o un subdominio
     * suyo. Revisión de seguridad, H6.
     */
    private function esHostDeFotos(string $host): bool
    {
        $host = strtolower(rtrim($host, '.'));

        foreach (['cloudinary.com', 'amazonaws.com'] as $dominio) {
            if ($host === $dominio || str_ends_with($host, '.' . $dominio)) {
                return true;
            }
        }

        return false;
    }

    protected function urlToBase64(?string $url): ?string
    {
        if (! $url) return null;

        $partes = parse_url($url);
        $host   = $partes['host'] ?? '';
        $scheme = strtolower($partes['scheme'] ?? '');

        if (! in_array($scheme, ['http', 'https'], true) || ! $this->esHostDeFotos($host)) {
            \Log::warning('urlToBase64: URL de dominio no permitido', ['url' => $url]);
            return null;
        }

        // Siempre por https: si quedó guardado un link viejo con http, se pide
        // el mismo por https (Cloudinary y S3 sirven los dos).
        if ($scheme === 'http') {
            $url = 'https://' . substr($url, strlen('http://'));
        }

        try {
            $contexto = stream_context_create([
                // Sin seguir redirecciones: un 302 podría mandar al servidor a
                // otra parte después de pasar el filtro de arriba.
                'http' => ['timeout' => 5, 'follow_location' => 0, 'ignore_errors' => false],
                'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);

            $fh = @fopen($url, 'rb', false, $contexto);
            if (! $fh) return null;
            $bytes = stream_get_contents($fh, self::MAX_BYTES_IMAGEN_PDF + 1);
            fclose($fh);

            if (! $bytes || strlen($bytes) > self::MAX_BYTES_IMAGEN_PDF) return null;

            // Que sea de verdad una imagen, y con su tipo real.
            $info = @getimagesizefromstring($bytes);
            if (! $info || empty($info['mime']) || ! str_starts_with($info['mime'], 'image/')) {
                return null;
            }

            return 'data:' . $info['mime'] . ';base64,' . base64_encode($bytes);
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
