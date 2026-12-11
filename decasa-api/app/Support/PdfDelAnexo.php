<?php

namespace App\Support;

use App\Models\AnexoGarantia;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;

/**
 * Los PDF de lo que el cliente firma con el anexo: el anexo de garantías (o
 * el de restauraciones) y, si la orden lleva diseños especiales, la
 * declaración. Una sola puerta para la descarga (AnexoGarantiaController) y
 * para el correo de la orden (CotizacionMail): pedido del usuario
 * (2026-12-04) de poder mandarle al cliente la orden, el anexo firmado o los
 * dos en un solo correo. Si cada uno armara su PDF, el del correo y el que se
 * descarga terminarían distintos.
 */
class PdfDelAnexo
{
    use ConvierteImagenesPdf;

    /** @return array{0: \Barryvdh\DomPDF\PDF, 1: string} el PDF y su nombre de archivo */
    public static function anexo(AnexoGarantia $anexo): array
    {
        return (new self)->armarAnexo($anexo);
    }

    /** @return array{0: \Barryvdh\DomPDF\PDF, 1: string} el PDF y su nombre de archivo */
    public static function declaracion(AnexoGarantia $anexo): array
    {
        return (new self)->armarDeclaracion($anexo);
    }

    private function armarAnexo(AnexoGarantia $anexo): array
    {
        ini_set('memory_limit', '512M');
        set_time_limit(120);

        $firma = $this->urlToBase64($anexo->firma_url);
        $logo  = $this->avifToPngBase64(public_path('img/logo.avif'));
        $texto = AnexoGarantiaTexto::delAnexo($anexo);

        $pdf = Pdf::loadView('pdf.anexo_garantia', compact('anexo', 'firma', 'logo', 'texto'))->setPaper('letter');

        $nombre = ($anexo->plantilla === PlantillasDocumento::ANEXO_RESTAURACION ? 'anexo-restauracion-' : 'anexo-garantias-')
            . ($anexo->orden?->referencia ?? $anexo->id);

        return [$pdf, Str::slug($nombre) . '.pdf'];
    }

    private function armarDeclaracion(AnexoGarantia $anexo): array
    {
        ini_set('memory_limit', '512M');
        set_time_limit(120);

        $firma = $this->urlToBase64($anexo->firma_url);
        $logo  = $this->avifToPngBase64(public_path('img/logo.avif'));
        $texto = DeclaracionEspeciales::deVersion($anexo->declaracion_version);

        // Los bocetos, en JPG y de un tamaño que quepa en la hoja: Cloudinary
        // los convierte (DomPDF no lee WebP ni AVIF).
        $productos = collect($anexo->especiales ?? [])->map(fn ($p) => [
            ...$p,
            'grupos'  => DeclaracionEspeciales::grupos($p['ficha'] ?? null),
            'imagenes' => collect($p['bocetos'] ?? [])->map(fn ($u) => $this->urlToBase64(self::comoJpg($u)))->filter()->values()->all(),
        ])->all();

        $pdf = Pdf::loadView('pdf.declaracion_especiales', compact('anexo', 'firma', 'logo', 'texto', 'productos'))->setPaper('letter');

        $nombre = 'declaracion-disenos-especiales-' . ($anexo->orden?->referencia ?? $anexo->id);

        return [$pdf, Str::slug($nombre) . '.pdf'];
    }

    /** Una imagen de Cloudinary pedida en JPG y a lo sumo 900 px de ancho. */
    private static function comoJpg(string $url): string
    {
        return str_contains($url, 'res.cloudinary.com') && str_contains($url, '/image/upload/')
            ? preg_replace('#/image/upload/#', '/image/upload/f_jpg,q_80,w_900,c_limit/', $url, 1)
            : $url;
    }
}
