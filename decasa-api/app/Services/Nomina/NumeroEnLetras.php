<?php

namespace App\Services\Nomina;

/**
 * "1.750.905" → "un millón setecientos cincuenta mil novecientos cinco pesos".
 * Lo pide el certificado laboral (la cifra va en número y en letras).
 */
class NumeroEnLetras
{
    private const UNIDADES = ['', 'uno', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve', 'diez',
        'once', 'doce', 'trece', 'catorce', 'quince', 'dieciséis', 'diecisiete', 'dieciocho', 'diecinueve', 'veinte',
        'veintiuno', 'veintidós', 'veintitrés', 'veinticuatro', 'veinticinco', 'veintiséis', 'veintisiete', 'veintiocho', 'veintinueve'];
    private const DECENAS = ['', '', '', 'treinta', 'cuarenta', 'cincuenta', 'sesenta', 'setenta', 'ochenta', 'noventa'];
    private const CENTENAS = ['', 'ciento', 'doscientos', 'trescientos', 'cuatrocientos', 'quinientos', 'seiscientos',
        'setecientos', 'ochocientos', 'novecientos'];

    public static function pesos(float $valor): string
    {
        $n = (int) round($valor);
        if ($n === 0) return 'cero pesos';
        $texto = self::numero($n);
        // "un millón de pesos", "dos millones de pesos", pero "un millón cien mil pesos".
        $de = $n % 1000000 === 0 ? ' de' : '';
        return $texto . $de . ' pesos';
    }

    public static function numero(int $n): string
    {
        if ($n >= 1000000) {
            $m = intdiv($n, 1000000);
            $resto = $n % 1000000;
            $millones = $m === 1 ? 'un millón' : self::apocopar(self::numero($m)) . ' millones';
            return trim($millones . ($resto ? ' ' . self::numero($resto) : ''));
        }
        if ($n >= 1000) {
            $m = intdiv($n, 1000);
            $resto = $n % 1000;
            $miles = $m === 1 ? 'mil' : self::apocopar(self::numero($m)) . ' mil';
            return trim($miles . ($resto ? ' ' . self::numero($resto) : ''));
        }
        if ($n === 100) return 'cien';
        if ($n > 100) {
            $resto = $n % 100;
            return trim(self::CENTENAS[intdiv($n, 100)] . ($resto ? ' ' . self::numero($resto) : ''));
        }
        if ($n < 30) return self::UNIDADES[$n];
        $u = $n % 10;
        return self::DECENAS[intdiv($n, 10)] . ($u ? ' y ' . self::UNIDADES[$u] : '');
    }

    /** "veintiuno mil" → "veintiún mil", "uno millones" no pasa (se trata aparte). */
    private static function apocopar(string $t): string
    {
        return preg_replace(['/veintiuno$/u', '/uno$/u'], ['veintiún', 'un'], $t);
    }
}
