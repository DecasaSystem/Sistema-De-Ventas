<?php

namespace App\Services\Conciliacion;

use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as FechaExcel;

/**
 * Lee el extracto que se baja del banco o de Bold (Excel o CSV) y saca las
 * entradas de plata.
 *
 * Cada banco trae columnas distintas y nadie sabe todavía cuáles son las
 * cuentas (usuario, 2026-12-22), así que no se adivina el banco: la persona
 * dice una vez qué columna es la fecha, el valor (o crédito y débito) y la
 * descripción, y la cuenta lo recuerda (`cuentas_bancarias.columnas`). Aquí se
 * propone ese mapeo mirando los títulos.
 *
 * Solo se toman las ENTRADAS (valor > 0): lo que se cruza son los pagos de los
 * clientes. Las salidas (gastos, traslados, comisiones del banco) se cuentan
 * pero no se guardan.
 */
class LeerExtracto
{
    /** Filas del archivo como texto (las primeras $max), sin filas vacías del todo. */
    public static function filas(string $ruta, string $nombre, int $max = 5000): array
    {
        $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
        // El CSV se lee como texto, a mano: la librería de Excel convierte
        // "99.000" en 99 (toma el punto de miles por decimal) y la plata quedaba mal.
        if (in_array($ext, ['csv', 'txt'], true)) {
            $sep  = self::separador($ruta);
            $utf8 = self::esUtf8($ruta);
            $crudo = [];
            $h = fopen($ruta, 'r');
            while (($fila = fgetcsv($h, 0, $sep, '"', '')) !== false) {
                $crudo[] = array_map(function ($v) use ($utf8) {
                    $v = $utf8 ? (string) $v : mb_convert_encoding((string) $v, 'UTF-8', 'Windows-1252');
                    return preg_replace('/^\xEF\xBB\xBF/', '', $v);
                }, $fila);
                if (count($crudo) > $max + 50) break;
            }
            fclose($h);
        } else {
            $crudo = IOFactory::load($ruta)->getSheet(0)->toArray(null, true, false, false);
        }

        $filas = [];
        foreach ($crudo as $fila) {
            $fila = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $fila);
            if (count(array_filter($fila, fn ($v) => $v !== null && $v !== '')) === 0) continue;
            $filas[] = array_values($fila);
            if (count($filas) >= $max) break;
        }
        return $filas;
    }

    private static function separador(string $ruta): string
    {
        $linea = (string) fgets($f = fopen($ruta, 'r'));
        fclose($f);
        $cuenta = [';' => substr_count($linea, ';'), ',' => substr_count($linea, ','), "\t" => substr_count($linea, "\t"), '|' => substr_count($linea, '|')];
        arsort($cuenta);
        return array_key_first($cuenta);
    }

    private static function esUtf8(string $ruta): bool
    {
        return mb_check_encoding((string) file_get_contents($ruta, false, null, 0, 20000), 'UTF-8');
    }

    /**
     * El mapeo que se propone: la fila de los títulos y qué columna es cada cosa.
     * Busca la primera fila con un título de fecha y uno de valor/crédito.
     */
    public static function sugerirMapeo(array $filas): array
    {
        foreach (array_slice($filas, 0, 30) as $i => $fila) {
            $m = ['encabezado' => $i, 'fecha' => null, 'descripcion' => null, 'referencia' => null,
                  'valor' => null, 'credito' => null, 'debito' => null];
            foreach ($fila as $c => $titulo) {
                $t = self::normal((string) $titulo);
                if ($t === '') continue;
                if ($m['fecha'] === null && str_contains($t, 'fecha')) $m['fecha'] = $c;
                elseif ($m['descripcion'] === null && preg_match('/descrip|concepto|detalle|transacci|movimiento/', $t)) $m['descripcion'] = $c;
                elseif ($m['referencia'] === null && preg_match('/referencia|documento|\bref\b|comprobante|autorizaci/', $t)) $m['referencia'] = $c;
                elseif ($m['credito'] === null && preg_match('/credito|abono|ingreso|entrada|consignaci/', $t)) $m['credito'] = $c;
                elseif ($m['debito'] === null && preg_match('/debito|cargo|retiro|salida/', $t)) $m['debito'] = $c;
                elseif ($m['valor'] === null && preg_match('/valor|monto|importe|total/', $t)) $m['valor'] = $c;
            }
            if ($m['fecha'] !== null && ($m['valor'] !== null || $m['credito'] !== null)) return $m;
        }
        return ['encabezado' => 0, 'fecha' => null, 'descripcion' => null, 'referencia' => null,
                'valor' => null, 'credito' => null, 'debito' => null];
    }

    /**
     * Las entradas de plata con ese mapeo: [fecha Y-m-d, descripcion, referencia, valor].
     * Devuelve también cuántas filas se saltaron (salidas o sin fecha/valor).
     */
    public static function entradas(array $filas, array $m): array
    {
        $entradas = [];
        $salidas = 0;
        $malas = 0;
        // El periodo que cubre el extracto: todas las filas con fecha, también las salidas.
        $fechas = [];
        foreach (array_slice($filas, ((int) ($m['encabezado'] ?? 0)) + 1) as $fila) {
            $fecha = self::fecha($fila[$m['fecha']] ?? null);
            if ($fecha) $fechas[] = $fecha;
            if ($m['credito'] !== null && $m['credito'] !== '') {
                $valor = self::numero($fila[$m['credito']] ?? null);
                if (($valor === null || $valor == 0) && $m['debito'] !== null && $m['debito'] !== '') {
                    $deb = self::numero($fila[$m['debito']] ?? null);
                    if ($deb) { $salidas++; continue; }
                }
            } else {
                $valor = self::numero($fila[$m['valor']] ?? null);
            }
            if (! $fecha || $valor === null || $valor == 0) { $malas++; continue; }
            if ($valor < 0) { $salidas++; continue; }

            $entradas[] = [
                'fecha'       => $fecha,
                'descripcion' => self::texto($fila[$m['descripcion'] ?? -1] ?? null, 300),
                'referencia'  => self::texto($fila[$m['referencia'] ?? -1] ?? null, 120),
                'valor'       => round($valor, 2),
            ];
        }
        return ['entradas' => $entradas, 'salidas' => $salidas, 'sin_leer' => $malas,
                'desde' => $fechas ? min($fechas) : null, 'hasta' => $fechas ? max($fechas) : null];
    }

    private static function texto($v, int $max): ?string
    {
        if ($v === null || $v === '') return null;
        return mb_substr(trim((string) $v), 0, $max);
    }

    private static function normal(string $s): string
    {
        $s = mb_strtolower(trim($s));
        return strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);
    }

    /**
     * Un número escrito a la colombiana o a la gringa: "1.234.567,89",
     * "1,234,567.89", "$ 1.250.000", "(50.000)", 1250000.
     */
    public static function numero($v): ?float
    {
        if ($v === null || $v === '') return null;
        if (is_int($v) || is_float($v)) return (float) $v;
        $s = trim((string) $v);
        $neg = str_starts_with($s, '-') || (str_starts_with($s, '(') && str_ends_with($s, ')')) || str_ends_with($s, '-');
        $s = preg_replace('/[^0-9.,]/', '', $s);
        if ($s === '') return null;

        $punto = strrpos($s, '.');
        $coma  = strrpos($s, ',');
        if ($punto !== false && $coma !== false) {
            // El que va de último es el decimal.
            $dec = $punto > $coma ? '.' : ',';
            $mil = $dec === '.' ? ',' : '.';
            $s = str_replace($mil, '', $s);
            $s = str_replace($dec, '.', $s);
        } elseif ($coma !== false) {
            // "1.250,50" sin punto no pasa; "1250,50" = decimal; "1,250,000" = miles.
            $s = preg_match('/^\d{1,3}(,\d{3})+$/', $s) ? str_replace(',', '', $s) : str_replace(',', '.', $s);
        } elseif ($punto !== false) {
            // "1.250.000" o "250.000" = miles; "1250.5" = decimal.
            if (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) $s = str_replace('.', '', $s);
        }
        if (! is_numeric($s)) return null;
        return $neg ? -(float) $s : (float) $s;
    }

    /** Una fecha del extracto, día primero (como en Colombia). Y-m-d o null. */
    public static function fecha($v): ?string
    {
        if ($v === null || $v === '') return null;
        try {
            if (is_numeric($v) && (float) $v > 20000 && (float) $v < 80000) {
                return Carbon::instance(FechaExcel::excelToDateTimeObject((float) $v))->toDateString();
            }
            $s = trim((string) $v);
            $s = preg_replace('/\s+\d{1,2}:\d{2}(:\d{2})?(\s*[ap]\.?\s*m\.?)?$/i', '', $s);
            if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/', $s, $x)) {
                return checkdate((int) $x[2], (int) $x[3], (int) $x[1]) ? sprintf('%04d-%02d-%02d', $x[1], $x[2], $x[3]) : null;
            }
            if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2,4})$/', $s, $x)) {
                $anio = (int) $x[3] < 100 ? 2000 + (int) $x[3] : (int) $x[3];
                return checkdate((int) $x[2], (int) $x[1], $anio) ? sprintf('%04d-%02d-%02d', $anio, $x[2], $x[1]) : null;
            }
            if (preg_match('/^\d{8}$/', $s)) {
                $d = Carbon::createFromFormat('Ymd', $s);
                return $d ? $d->toDateString() : null;
            }
        } catch (\Throwable) {
            return null;
        }
        return null;
    }
}
