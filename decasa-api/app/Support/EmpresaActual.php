<?php

namespace App\Support;

use App\Models\Empresa;

/**
 * La empresa de quien está usando el sistema (usuario, 2026-12-23, Fase 5).
 *
 * Con sesión, la de la persona (`usuarios.empresa_id`). Sin sesión (catálogo
 * público, firma del cliente, tareas de la noche, la cola) la primera empresa
 * activa: hoy hay una sola, Decasa. Cuando haya varias, lo público y las tareas
 * tendrán que decir de qué empresa son (enlace con la empresa, una vuelta por
 * empresa): eso está en docs/PLAN.md, Fase 5.
 *
 * Sin la tabla (pruebas que montan su propio esquema) devuelve un nombre
 * neutro: el código ya no trae el nombre de ninguna empresa.
 *
 * Se recuerda lo que dura la petición; `olvidar()` va en CachesDePeticion.
 */
class EmpresaActual
{
    /** El nombre que sale cuando no hay ninguna empresa registrada. */
    public const SIN_NOMBRE = 'Mi empresa';

    private static ?Empresa $empresa = null;
    private static ?int $deUsuario = null;
    private static bool $buscada = false;
    private static ?string $logoPdf = null;
    private static bool $logoBuscado = false;

    public static function get(): ?Empresa
    {
        $id = self::idDeLaSesion();

        if (self::$buscada && self::$deUsuario === $id) return self::$empresa;

        self::$buscada = true;
        self::$deUsuario = $id;
        self::$logoBuscado = false;
        self::$logoPdf = null;

        if (! Esquema::tabla('empresas')) return self::$empresa = null;

        try {
            $empresa = $id ? Empresa::find($id) : null;

            return self::$empresa = $empresa
                ?? Empresa::where('activa', true)->orderBy('id')->first()
                ?? Empresa::orderBy('id')->first();
        } catch (\Throwable) {
            return self::$empresa = null;
        }
    }

    public static function id(): ?int
    {
        return self::get()?->id;
    }

    /** El nombre corto: "Decasa". */
    public static function nombre(): string
    {
        return trim((string) self::get()?->nombre) ?: self::SIN_NOMBRE;
    }

    /** El nombre completo: "Decasa Muebles y Decoración" (o el corto si no tiene). */
    public static function nombreCompleto(): string
    {
        return trim((string) self::get()?->nombre_completo) ?: self::nombre();
    }

    /** A qué se dedica, para el asistente de IA ("fábrica de muebles con tiendas en…"). */
    public static function descripcion(): ?string
    {
        return trim((string) self::get()?->descripcion) ?: null;
    }

    /**
     * Quita el nombre de la empresa del comienzo del nombre de una tienda:
     * "Decasa Norte" → "Norte". Si queda vacío, devuelve el de siempre.
     */
    public static function sinNombreDeEmpresa(?string $tienda): string
    {
        $tienda = (string) $tienda;
        $nombre = trim((string) self::get()?->nombre);
        if ($nombre === '') return $tienda;

        $corto = trim((string) preg_replace('/^' . preg_quote($nombre, '/') . '\s+/iu', '', $tienda));

        return $corto !== '' ? $corto : $tienda;
    }

    /**
     * Lo que la app necesita para pintarla (sin nada interno). Al entrar
     * todavía no hay sesión: se pasa la empresa de quien entra.
     */
    public static function paraLaApp(?int $empresaId = null): array
    {
        $e = self::get();
        if ($empresaId && $e?->id !== $empresaId && Esquema::tabla('empresas')) {
            $e = Empresa::find($empresaId) ?? $e;
        }
        $nombre = trim((string) $e?->nombre) ?: self::SIN_NOMBRE;

        return [
            'id'              => $e?->id,
            'nombre'          => $nombre,
            'nombre_completo' => trim((string) $e?->nombre_completo) ?: $nombre,
            'logo_url'        => self::urlDelLogo($e),
        ];
    }

    /**
     * El logo como enlace para la app: https tal cual; una ruta de public/ (el
     * de Decasa, img/logo.avif) con APP_URL. No con url(): en Render la
     * petición llega sin el https del proxy y el enlace salía http://, que el
     * navegador bloquea dentro de una página https.
     */
    public static function urlDelLogo(?Empresa $e = null): ?string
    {
        $logo = trim((string) ($e ?? self::get())?->logo);
        if ($logo === '') return null;
        if (preg_match('#^https://#i', $logo)) return $logo;
        if (! file_exists(public_path($logo))) return null;

        $base = rtrim((string) config('app.url'), '/');

        return ($base !== '' ? $base : url('/')) . '/' . ltrim($logo, '/');
    }

    /**
     * El logo listo para un PDF de DomPDF (data URI). Una ruta de public/ (el
     * de Decasa es img/logo.avif) se lee del disco; un enlace https solo si es
     * de los dominios permitidos (UrlsPermitidas). Sin logo, null: los PDF ya
     * saben salir sin él.
     */
    public static function logoParaPdf(): ?string
    {
        self::get();
        if (self::$logoBuscado) return self::$logoPdf;
        self::$logoBuscado = true;

        $logo = trim((string) self::$empresa?->logo);
        if ($logo === '') return self::$logoPdf = null;

        try {
            if (preg_match('#^https://#i', $logo)) {
                if (! UrlsPermitidas::esFoto($logo)) return self::$logoPdf = null;
                $bytes = @file_get_contents(self::comoPng($logo), false, stream_context_create([
                    'http' => ['timeout' => 5, 'follow_location' => 0],
                    'ssl'  => ['verify_peer' => true],
                ]));
                if (! $bytes) return self::$logoPdf = null;

                // DomPDF pinta PNG, JPG y GIF: lo que no sea eso no se mete.
                $tipo = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
                if (! in_array($tipo, ['image/png', 'image/jpeg', 'image/gif'], true)) return self::$logoPdf = null;

                return self::$logoPdf = "data:{$tipo};base64," . base64_encode($bytes);
            }

            $ruta = public_path($logo);
            if (! is_file($ruta)) return self::$logoPdf = null;

            if (str_ends_with(strtolower($ruta), '.avif')) {
                $img = imagecreatefromavif($ruta);
                ob_start();
                imagepng($img);
                $data = ob_get_clean();
                imagedestroy($img);

                return self::$logoPdf = 'data:image/png;base64,' . base64_encode($data);
            }

            $tipo = mime_content_type($ruta) ?: 'image/png';

            return self::$logoPdf = "data:{$tipo};base64," . base64_encode(file_get_contents($ruta));
        } catch (\Throwable) {
            return self::$logoPdf = null;
        }
    }

    /**
     * Un logo de Cloudinary se pide en PNG y a 600 px: así llega aunque lo
     * hayan subido en WEBP o HEIC (DomPDF no los pinta) y no pesa de más.
     */
    public static function comoPng(string $url): string
    {
        return preg_replace('#(res\.cloudinary\.com/[^/]+/image/upload/)#i', '$1f_png,w_600,c_limit/', $url, 1) ?? $url;
    }

    public static function olvidar(): void
    {
        self::$empresa = null;
        self::$deUsuario = null;
        self::$buscada = false;
        self::$logoPdf = null;
        self::$logoBuscado = false;
    }

    /** La empresa de la persona con sesión, sin disparar la autenticación si no hay petición. */
    private static function idDeLaSesion(): ?int
    {
        try {
            $u = auth()->user();
        } catch (\Throwable) {
            return null;
        }

        return $u && isset($u->empresa_id) ? (int) $u->empresa_id : null;
    }
}
