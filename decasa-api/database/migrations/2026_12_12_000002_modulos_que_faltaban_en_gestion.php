<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gestión → Módulos solo muestra las filas de `modulos`, que se llenaron una
 * vez (2026-09-12). Lo que se hizo después no quedó ahí (usuario, 2026-12-12:
 * "no aparecen todos"). Esta migración:
 *
 *  - agrega Carga de trabajo (antes salía en el Inicio sin clave de módulo);
 *  - la fila "facturacion" era de la Facturación vieja, quitada el 2026-11-14:
 *    ahora la usa la Facturación electrónica. Si nadie le cambió el nombre ni
 *    el icono, toma los de la nueva;
 *  - "Comisiones" pasa a "Bonificaciones" (dueño, 2026-11-05: en pantalla se
 *    dice Bonificaciones), solo si nadie le puso otro nombre a mano.
 *
 * Solo agrega y renombra lo que sigue con el nombre de fábrica; no toca
 * permisos ni lo que la empresa ya personalizó.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('modulos')) return;
        $ahora = now();

        if (! DB::table('modulos')->where('clave', 'carga-trabajo')->exists()) {
            $orden = DB::table('modulos')->where('clave', 'produccion')->value('orden');
            DB::table('modulos')->insert([
                'clave' => 'carga-trabajo', 'nombre' => 'Carga de trabajo', 'icono' => 'QueueListIcon',
                'visible' => true, 'orden' => $orden !== null ? (int) $orden : (int) DB::table('modulos')->max('orden') + 1,
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
        }

        DB::table('modulos')->where('clave', 'facturacion')->where('nombre', 'Facturación')
            ->update(['nombre' => 'Fact. electrónica', 'updated_at' => $ahora]);
        DB::table('modulos')->where('clave', 'facturacion')->where('icono', 'DocumentCurrencyDollarIcon')
            ->update(['icono' => 'DocumentCheckIcon', 'updated_at' => $ahora]);

        DB::table('modulos')->where('clave', 'comisiones')->where('nombre', 'Comisiones')
            ->update(['nombre' => 'Bonificaciones', 'updated_at' => $ahora]);

        // Gestión no se apaga (de ahí se encienden los demás): si alguien la
        // apagó, vuelve a quedar prendida.
        DB::table('modulos')->where('clave', 'gestion')->update(['visible' => true]);
    }

    public function down(): void
    {
        // Solo se agregaron cosas o se cambiaron nombres de fábrica: nada que deshacer.
    }
};
