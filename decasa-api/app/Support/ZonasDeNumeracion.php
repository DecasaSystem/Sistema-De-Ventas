<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Con qué consecutivo numera sus órdenes cada tienda (Fase 5, 2026-12-23).
 *
 * En Decasa hay dos: Armenia (Norte, Vía El Edén, Vía Jardines, la fábrica,
 * Tienda Virtual e Independientes) y Pereira (Unicentro y Circunvalar). Cada
 * uno lleva su contador en `orden_secuencias` (y `cot_<zona>` para las
 * cotizaciones). Antes `OrdenController::GRUPOS_SECUENCIA` buscaba las tiendas
 * por su nombre escrito en el código: renombrar una la sacaba de su
 * consecutivo sin avisar, y otra empresa no tenía cómo tener los suyos.
 *
 * Ahora es un dato de la tienda (`tiendas.grupo_secuencia`, Gestión →
 * Tiendas). Una tienda sin zona numera con la zona por defecto
 * (`configuracion.numeracion_zona_por_defecto`; en Decasa, Armenia, que es lo
 * que se hacía) y se deja aviso en el log, igual que antes.
 *
 * Las pruebas que montan `tiendas` a mano sin la columna dicen sus zonas con
 * `config('numeracion.zonas_por_nombre')` (TestCase); en producción esa
 * configuración no existe y manda la columna.
 */
class ZonasDeNumeracion
{
    public const CLAVE_POR_DEFECTO = 'numeracion_zona_por_defecto';

    /** Cuando nadie ha dicho nada: una sola zona para todo. */
    public const SIN_CONFIGURAR = 'general';

    /** La zona de una tienda, o null si no tiene. */
    public static function deTienda(?int $tiendaId): ?string
    {
        if (! $tiendaId) return null;

        if (Esquema::columna('tiendas', 'grupo_secuencia')) {
            $zona = DB::table('tiendas')->where('id', $tiendaId)->value('grupo_secuencia');
            if (is_string($zona) && trim($zona) !== '') return trim($zona);
        }

        // Solo pruebas: las que montan `tiendas` sin la columna, o crean
        // tiendas después de la migración. En producción no hay esta lista.
        $porNombre = (array) config('numeracion.zonas_por_nombre', []);
        if (! $porNombre) return null;

        $nombre = DB::table('tiendas')->where('id', $tiendaId)->value('nombre');
        foreach ($porNombre as $zona => $nombres) {
            if (in_array($nombre, (array) $nombres, true)) return $zona;
        }

        return null;
    }

    /** La zona con que numera una tienda que no tiene. */
    public static function porDefecto(): string
    {
        $valor = null;
        if (Esquema::tabla('configuracion')) {
            try {
                $valor = Configuracion::valor(self::CLAVE_POR_DEFECTO);
            } catch (\Throwable) {
                $valor = null;
            }
        }

        $valor = trim((string) ($valor ?? config('numeracion.zona_por_defecto', '')));

        return $valor !== '' ? $valor : self::SIN_CONFIGURAR;
    }

    /**
     * Limpia lo que llega de Gestión: minúsculas, sin tildes, con guion bajo
     * ("Eje Cafetero" → "eje_cafetero"). No puede ser el contador de una serie
     * (FV2, R, FB2) ni uno de cotizaciones (cot_…), porque se mezclarían.
     *
     * @throws ValidationException
     */
    public static function normalizar(?string $zona, string $campo = 'grupo_secuencia'): ?string
    {
        $zona = trim((string) $zona);
        if ($zona === '') return null;

        $zona = strtolower(\Illuminate\Support\Str::ascii($zona));
        $zona = trim((string) preg_replace('/[^a-z0-9]+/', '_', $zona), '_');

        $reservadas = ['fv2', 'r', 'fb2', 'normal'];
        if ($zona === '' || strlen($zona) > 30 || in_array($zona, $reservadas, true) || str_starts_with($zona, 'cot_')) {
            throw ValidationException::withMessages([
                $campo => 'Ese nombre de consecutivo no sirve: usa letras y números (por ejemplo "armenia" o "eje_cafetero"), sin "cot_" ni el nombre de una serie.',
            ]);
        }

        return $zona;
    }
}
