<?php

namespace App\Support;

use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Los PDF en Helvetica (orden, cotización, entregas, ruta, surtido, nómina)
 * pintan "?" en todo carácter que esa letra no trae (usuario, 2026-12-03: "a
 * veces sale un signo de pregunta en el PDF o la imagen de la orden").
 *
 * Helvetica de DomPDF solo tiene Windows-1252: tildes, ñ, —, •, “ ”, ×, ·
 * sí; el menos de los descuentos (−), la flecha del cambio de tela
 * ("Azul → Rojo"), ✓, ≈ y los emojis que se escriben en notas o nombres no.
 * Se probó con un PDF de verdad leído de vuelta (2026-12-03).
 *
 * En vez de cambiar la letra (DejaVu es más ancha y movería el diseño y el
 * "cabe en una hoja" de la orden), aquí se cambia cada uno por uno que sí
 * exista, y lo que no tiene equivalente (emojis) se quita. Los anexos y la
 * declaración ya usan DejaVu Sans y no pasan por aquí.
 */
class TextoPdf
{
    /** Lo que Helvetica no tiene, con un equivalente que sí. */
    private const EQUIVALENTES = [
        '−' => '-',   // menos tipográfico (descuentos)
        '‐' => '-', '‑' => '-', '‒' => '–', '―' => '—',
        '→' => '>', '⟶' => '>', '➜' => '>', '➔' => '>', '←' => '<',
        '✓' => 'Sí', '✔' => 'Sí', '✗' => 'No', '✘' => 'No',
        '≈' => '~', '≤' => '<=', '≥' => '>=', '≠' => '<>',
        '′' => "'", '″' => '"',
        "\u{00A0}" => ' ', "\u{202F}" => ' ', "\u{2009}" => ' ', "\u{200B}" => '',
        '½' => '1/2', '¼' => '1/4', '¾' => '3/4',
    ];

    /** Lo de Windows-1252 por encima de U+00FF: estos sí se ven. */
    private const DE_WINDOWS_1252 = '€‚ƒ„…†‡ˆ‰Š‹ŒŽ‘’“”•–—˜™š›œžŸ';

    /** El PDF de una vista, con el texto ya limpio. Reemplaza Pdf::loadView. */
    public static function vista(string $vista, array $datos = [])
    {
        return Pdf::loadHTML(self::limpiar(view($vista, $datos)->render()));
    }

    /** El texto con lo que Helvetica no puede pintar cambiado o quitado. */
    public static function limpiar(string $html): string
    {
        $html = strtr($html, self::EQUIVALENTES);

        return preg_replace_callback('/[^\x{0000}-\x{00FF}]/u', function ($m) {
            // Selectores de variación y uniones de emojis, y lo demás que no
            // tiene letra: fuera. Lo de Windows-1252 se queda.
            return mb_strpos(self::DE_WINDOWS_1252, $m[0]) !== false ? $m[0] : '';
        }, $html) ?? $html;
    }
}
