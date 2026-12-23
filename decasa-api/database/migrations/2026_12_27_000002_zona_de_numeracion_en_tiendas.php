<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La zona de numeración pasa a ser un dato de la tienda (Fase 5, usuario
 * 2026-12-23: sin datos de una empresa en el código).
 *
 * Antes `OrdenController::GRUPOS_SECUENCIA` buscaba las tiendas por nombre. Se
 * llena `tiendas.grupo_secuencia` con esa misma lista y la misma comparación
 * (nombre exacto), así ninguna orden cambia de consecutivo: la que estaba en la
 * lista queda con su zona y la que no estaba queda sin zona, que numera con la
 * zona por defecto (Armenia, lo mismo de antes, con el mismo aviso en el log).
 *
 * Solo agrega una columna y una fila de `configuracion`. No toca números.
 */
return new class extends Migration
{
    /** La lista que estaba en el código el 2026-12-23. */
    private const DE_DECASA = [
        'pereira' => ['Decasa Unicentro Pereira', 'Decasa Circunvalar'],
        'armenia' => ['Decasa Norte', 'Decasa Vía El Edén', 'Decasa Vía Jardines', 'Bodega Fábrica', 'Tienda Virtual', 'Independientes'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('tiendas')) return;

        if (! Schema::hasColumn('tiendas', 'grupo_secuencia')) {
            Schema::table('tiendas', fn (Blueprint $t) => $t->string('grupo_secuencia', 30)->nullable());

            // Igual que in_array(..., true): nombre exacto. En MySQL el = no
            // distingue mayúsculas ni tildes, así que se compara en PHP.
            foreach (DB::table('tiendas')->get(['id', 'nombre']) as $tienda) {
                foreach (self::DE_DECASA as $zona => $nombres) {
                    if (in_array($tienda->nombre, $nombres, true)) {
                        DB::table('tiendas')->where('id', $tienda->id)->update(['grupo_secuencia' => $zona]);
                        break;
                    }
                }
            }
        }

        // Lo que se hacía con una tienda sin zona: numerar con Armenia. Solo si
        // esa zona ya existe (es una base de Decasa); una base nueva arranca sin.
        if (Schema::hasTable('configuracion')
            && ! DB::table('configuracion')->where('clave', 'numeracion_zona_por_defecto')->exists()
            && Schema::hasTable('orden_secuencias')
            && DB::table('orden_secuencias')->where('grupo', 'armenia')->exists()) {
            DB::table('configuracion')->insert(['clave' => 'numeracion_zona_por_defecto', 'valor' => 'armenia']);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('configuracion')) {
            DB::table('configuracion')->where('clave', 'numeracion_zona_por_defecto')->delete();
        }
        if (Schema::hasTable('tiendas') && Schema::hasColumn('tiendas', 'grupo_secuencia')) {
            Schema::table('tiendas', fn (Blueprint $t) => $t->dropColumn('grupo_secuencia'));
        }
    }
};
