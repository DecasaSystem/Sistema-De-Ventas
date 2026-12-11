<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "No se hacen devoluciones de dinero" en los anexos (usuario, 2026-11-30: la
 * orden de papel lo traía y la del sistema no).
 *
 * El texto de fábrica ya trae la sección (App\Support\NoDevolucionesDeDinero),
 * pero si el negocio guardó su propia versión en Gestión → Documentos, esa es
 * la que firma el cliente y no la tiene. Aquí se le agrega como VERSIÓN NUEVA
 * (nunca se pisa una guardada: hay anexos firmados con cada texto).
 *
 * Solo inserta. No hace nada si no hay versiones guardadas o si la última ya
 * habla de devoluciones de dinero.
 */
return new class extends Migration
{
    private const ID = 'no_devoluciones_dinero';

    public function up(): void
    {
        if (! Schema::hasTable('plantillas_documento')) return;

        $seccion = [
            'id'       => self::ID,
            'titulo'   => 'No se hacen devoluciones de dinero',
            'parrafos' => ['No se hacen devoluciones de dinero. Los anticipos, abonos y pagos hechos a esta orden no se devuelven.'],
        ];

        foreach (['anexo_garantia', 'anexo_restauracion'] as $clave) {
            $ultima = DB::table('plantillas_documento')->where('clave', $clave)->orderByDesc('id')->first();
            if (! $ultima) continue;   // usa el de fábrica, que ya la trae

            $contenido = json_decode($ultima->contenido, true);
            if (! is_array($contenido) || ! is_array($contenido['secciones'] ?? null)) continue;

            $yaLaTiene = collect($contenido['secciones'])->contains(function ($s) {
                $todo = mb_strtolower(($s['titulo'] ?? '') . ' ' . implode(' ', (array) ($s['parrafos'] ?? [])));
                return ($s['id'] ?? null) === self::ID || str_contains($todo, 'devoluciones de dinero');
            });
            if ($yaLaTiene) continue;

            // En el de restauraciones va antes de "Aceptación"; si no hay, al final.
            $secciones = $contenido['secciones'];
            $pos = collect($secciones)->search(fn ($s) => ($s['id'] ?? null) === 'aceptacion');
            $pos === false ? $secciones[] = $seccion : array_splice($secciones, $pos, 0, [$seccion]);
            $contenido['secciones'] = array_values($secciones);

            $hoy     = now('America/Bogota')->format('Y-m-d');
            $usadas  = DB::table('plantillas_documento')->where('clave', $clave)->where('version', 'like', "$hoy%")->pluck('version')->all();
            $version = $hoy;
            for ($n = 2; in_array($version, $usadas, true); $n++) $version = "$hoy.$n";

            DB::table('plantillas_documento')->insert([
                'clave'      => $clave,
                'version'    => $version,
                'contenido'  => json_encode($contenido, JSON_UNESCAPED_UNICODE),
                'nota'       => 'Se agregó "No se hacen devoluciones de dinero"',
                'creado_por' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Solo hacia adelante: las versiones no se borran (puede haber anexos firmados con ella).
    }
};
