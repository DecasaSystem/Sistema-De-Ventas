<?php

namespace App\Services;

use App\Models\Cliente;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * "¿Este cliente ya existe?" antes de crearlo (usuario, 2026-12-15: que se
 * avise, se sugiera el que ya está y, si de verdad es otro, se deje seguir).
 *
 * Los datos se comparan como son y no como se escribieron: "+57 300 123 4567"
 * es el mismo celular que "3001234567", "1.094.555.666" la misma cédula que
 * "1094555666" y "Jose Pérez" puede ser "José Alberto Pérez Gómez". Antes se
 * pedía el texto casi igual y esos casos pasaban sin aviso.
 *
 * Es más estricta que NombresParecidos a propósito: esa es para buscar (mejor
 * que sobren), aquí una falsa alarma enseña a no leer el aviso.
 */
class ClientesRepetidos
{
    /** No dicen de quién se trata: "de la", "S.A.S.". */
    private const PALABRAS_SIN_PESO = ['de', 'del', 'la', 'las', 'los', 'el', 'y', 'sas', 'ltda', 'sa'];

    /** @return Collection<int, Cliente> con `motivo`, `peso`, `misma_cedula` y `ordenes_count` */
    public static function buscar(?string $nombre, ?string $cedula, ?string $telefono, ?string $email): Collection
    {
        $palabras = self::palabras((string) $nombre);
        $cedula   = self::documento($cedula);
        $telefono = self::telefono($telefono);
        $email    = mb_strtolower(trim((string) $email));

        if (! $palabras && $cedula === '' && $telefono === '' && $email === '') {
            return collect();
        }

        $encontrados = collect();
        $traer = fn ($query, int $tope) => $query->withCount('ordenes')->limit($tope)
            ->get(['id', 'nombre', 'telefono', 'email', 'cedula', 'tipo', 'direccion']);

        // Por documento, teléfono y correo. Va aparte del nombre para que los
        // cientos de "María" no dejen por fuera al que tiene la misma cédula.
        if ($cedula !== '' || $telefono !== '' || $email !== '') {
            $encontrados = $traer(Cliente::query()->where(function ($q) use ($cedula, $telefono, $email) {
                if ($cedula !== '')   $q->orWhereRaw(self::sinAdornos('cedula') . ' LIKE ?', [$cedula . '%']);
                if ($telefono !== '') $q->orWhereRaw(self::sinAdornos('telefono') . ' LIKE ?', ['%' . $telefono . '%']);
                if ($email !== '')    $q->orWhereRaw('LOWER(email) = ?', [$email]);
            }), 50);
        }

        // Por nombre: primero los que comparten más palabras.
        if ($palabras) {
            $comparten = implode(' + ', array_fill(0, count($palabras), 'CASE WHEN LOWER(nombre) LIKE ? THEN 1 ELSE 0 END'));
            $terminos  = array_map(fn ($p) => '%' . $p . '%', $palabras);
            $encontrados = $encontrados->concat($traer(
                Cliente::query()
                    ->where(function ($q) use ($terminos) {
                        foreach ($terminos as $t) $q->orWhereRaw('LOWER(nombre) LIKE ?', [$t]);
                    })
                    ->orderByRaw("($comparten) DESC", $terminos),
                100
            ));
        }

        return $encontrados->unique('id')
            ->map(fn (Cliente $c) => self::conMotivo($c, $palabras, $cedula, $telefono, $email))
            ->filter()
            ->sortByDesc('peso')
            ->take(5)
            ->values();
    }

    private static function conMotivo(Cliente $c, array $palabras, string $cedula, string $telefono, string $email): ?Cliente
    {
        $suCedula    = self::documento($c->cedula);
        $mismaCedula = $cedula !== '' && $suCedula === $cedula;

        $motivos = [];
        $peso    = 0;
        if ($mismaCedula) {
            $motivos[] = 'la misma cédula o NIT';
            $peso += 8;
        }
        if ($telefono !== '' && self::mismoTelefono((string) $c->telefono, $telefono)) {
            $motivos[] = 'el mismo teléfono';
            $peso += 4;
        }
        if ($email !== '' && mb_strtolower(trim((string) $c->email)) === $email) {
            $motivos[] = 'el mismo correo';
            $peso += 4;
        }

        $parecido = self::compararNombres($palabras, self::palabras((string) $c->nombre));
        if ($parecido === 'igual') {
            $motivos[] = 'el mismo nombre';
            $peso += 2;
        } elseif ($parecido === 'parecido') {
            // Solo se parece el nombre y las cédulas son distintas: son dos
            // personas ("Juan Pérez" y "Juan Carlos Pérez"). No se avisa.
            $otraPersona = ! $motivos && $cedula !== '' && $suCedula !== '';
            if (! $otraPersona) {
                $motivos[] = 'un nombre parecido';
                $peso += 1;
            }
        }

        if (! $motivos) return null;

        $c->motivo       = collect($motivos)->join(', ', ' y ');
        $c->peso         = $peso;
        // La cédula no se puede repetir: con esa no hay "es otra persona".
        $c->misma_cedula = $mismaCedula;

        return $c;
    }

    /**
     * 'igual' = las mismas palabras, en cualquier orden. 'parecido' = el más
     * corto cabe entero en el otro, con dos palabras o más ("José Pérez" en
     * "José Alberto Pérez"); una sola ("María") se parecería a medio mundo.
     */
    private static function compararNombres(array $a, array $b): ?string
    {
        if (! $a || ! $b) return null;

        sort($a);
        sort($b);
        if ($a === $b) return 'igual';

        [$corto, $largo] = count($a) <= count($b) ? [$a, $b] : [$b, $a];
        if (count($corto) < 2) return null;

        foreach ($corto as $palabra) {
            $cual = null;
            foreach ($largo as $i => $otra) {
                if ($palabra === $otra) { $cual = $i; break; }
                if ($cual === null && self::errorDeDedo($palabra, $otra)) $cual = $i;
            }
            if ($cual === null) return null;
            unset($largo[$cual]);
        }

        return 'parecido';
    }

    /** Una letra de diferencia en una palabra larga, salvo Fernando / Fernanda. */
    private static function errorDeDedo(string $a, string $b): bool
    {
        if (min(strlen($a), strlen($b)) < 6 || levenshtein($a, $b) !== 1) return false;

        $finales = [substr($a, -1), substr($b, -1)];
        sort($finales);

        return ! ($finales === ['a', 'o'] && substr($a, 0, -1) === substr($b, 0, -1));
    }

    /** "José PÉREZ de la Cruz" → [jose, perez, cruz] */
    private static function palabras(string $nombre): array
    {
        $limpio = preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($nombre)));

        return array_values(array_unique(array_filter(
            explode(' ', trim($limpio)),
            fn ($p) => strlen($p) >= 2 && ! in_array($p, self::PALABRAS_SIN_PESO, true)
        )));
    }

    /** Solo los dígitos; de un NIT "900.123.456-7", sin el de verificación. */
    private static function documento(?string $doc): string
    {
        $doc = preg_replace('/-\s*\d\s*$/', '', trim((string) $doc));

        return preg_replace('/\D/', '', $doc);
    }

    /** Solo los dígitos y sin indicativo: los últimos 10. */
    private static function telefono(?string $tel): string
    {
        return substr(preg_replace('/\D/', '', (string) $tel), -10);
    }

    /** Con 10 dígitos basta que esté: hay fichas con dos teléfonos en el campo. */
    private static function mismoTelefono(string $guardado, string $buscado): bool
    {
        $digitos = preg_replace('/\D/', '', $guardado);

        return strlen($buscado) === 10 ? str_contains($digitos, $buscado) : $digitos === $buscado;
    }

    /** La columna sin los espacios, puntos, guiones y paréntesis con que se escribió. */
    private static function sinAdornos(string $columna): string
    {
        $sql = $columna;
        foreach ([' ', '.', '-', '(', ')', '+', '/'] as $signo) {
            $sql = "REPLACE($sql, '$signo', '')";
        }

        return $sql;
    }
}
