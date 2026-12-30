<?php

namespace App\Support;

/**
 * Buscar en una lista como lo hace el buscador de la app: palabra por palabra y
 * en cualquier orden. Cada palabra tiene que estar en alguna de las columnas.
 *
 * Con el texto pegado, el buscador recomendaba a "María Elena Gómez" al escribir
 * "maria gomez" y la lista salía vacía (usuario, 2026-12-30).
 */
class BuscarPorPalabras
{
    /** @param string[] $columnas  nombres escritos en el código, nunca lo que manda la app */
    public static function en($query, ?string $texto, array $columnas)
    {
        foreach (preg_split('/\s+/u', mb_strtolower(trim((string) $texto)), -1, PREG_SPLIT_NO_EMPTY) as $palabra) {
            $query->where(function ($q) use ($palabra, $columnas) {
                foreach ($columnas as $c) $q->orWhereRaw("LOWER({$c}) LIKE ?", ["%{$palabra}%"]);
            });
        }

        return $query;
    }
}
