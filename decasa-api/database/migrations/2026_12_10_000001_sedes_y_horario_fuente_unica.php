<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Las sedes y el horario de atención salen de un solo sitio: este sistema.
 *
 * Antes estaban repetidos en tres lugares que ya no coincidían (usuario,
 * 2026-12-09): la tabla `tiendas`, las filas escritas a mano de Herramientas
 * (sección "Sedes" y el texto "Horario de atención": L-V hasta las 5 pm) y el
 * `negocio.json` de los agentes (L-V hasta las 4:35 pm). Lo que copiaba el
 * asesor y lo que decía Elena se podían separar sin que nadie se enterara.
 *
 * Decisiones del usuario ese día:
 *  - Un solo horario, el del sistema de ventas, que es el que se cambia y el
 *    que van a leer los agentes. Se siembra con lo que decía Herramientas.
 *  - La dirección de cada sede es la de `tiendas` (Unicentro se queda como
 *    está; Circunvalar ya no existe).
 *  - Los teléfonos de `tiendas` son internos: no salen al cliente.
 *  - Las filas de Herramientas que quedan repetidas se desactivan (no se
 *    borran: se vuelven a prender en Gestión → Herramientas).
 *
 * Todo lo nuevo es opcional: sin estas columnas, sin la clave o sin la tabla,
 * el sistema y los agentes siguen como antes (ellos tienen su `negocio.json`
 * de respaldo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tiendas', function (Blueprint $table) {
            // ¿Es un lugar que el cliente puede visitar? Bodega, Tienda Virtual,
            // Independientes y Feria son tiendas del sistema, no sedes.
            if (! Schema::hasColumn('tiendas', 'visible_publico')) {
                $table->boolean('visible_publico')->default(false);
            }
            // Cómo se le dice al cliente ("Av. Bolívar", "Unicentro"). Sin él, `nombre`.
            if (! Schema::hasColumn('tiendas', 'nombre_publico')) {
                $table->string('nombre_publico', 80)->nullable();
            }
            if (! Schema::hasColumn('tiendas', 'maps_url')) {
                $table->string('maps_url', 500)->nullable();
            }
            // Solo si esta sede abre distinto del horario general (misma forma).
            if (! Schema::hasColumn('tiendas', 'horario')) {
                $table->json('horario')->nullable();
            }
        });

        // Las que tienen dirección y no son fábrica, independientes, virtual ni feria.
        DB::table('tiendas')
            ->whereNotNull('direccion')->where('direccion', '!=', '')
            ->where('es_fabrica', false)
            ->when(Schema::hasColumn('tiendas', 'es_independientes'), fn ($q) => $q->where('es_independientes', false))
            ->where('nombre', 'not like', '%virtual%')
            ->where('nombre', 'not like', '%feria%')
            ->update(['visible_publico' => true]);

        // Los nombres cortos que ya usaban Herramientas y los agentes. Se buscan
        // por la dirección o el nombre, no por id, y solo donde no hay uno.
        foreach ([
            ['direccion', '%bol_var%',   'Av. Bolívar'],
            ['direccion', '%ed_n%',      'Vía El Edén'],
            ['direccion', '%jardines%',  'Vía Jardines'],
            ['nombre',    '%unicentro%', 'Unicentro'],
        ] as [$columna, $patron, $nombre]) {
            DB::table('tiendas')
                ->where('activa', true)->where('visible_publico', true)->whereNull('nombre_publico')
                ->where($columna, 'like', $patron)
                ->update(['nombre_publico' => $nombre]);
        }

        // El horario general, estructurado. Lo que decía Herramientas; la última
        // cita, la que usaban los agentes (4 pm entre semana, 11 am el sábado).
        if (! DB::table('configuracion')->where('clave', 'horario_atencion')->exists()) DB::table('configuracion')->insert([
            'clave' => 'horario_atencion',
            'valor' => json_encode([
                'lunes_a_viernes'     => ['abre' => '08:00', 'cierra' => '17:00', 'ultima_cita' => '16:00'],
                'sabado'              => ['abre' => '08:00', 'cierra' => '12:00', 'ultima_cita' => '11:00'],
                'domingo'             => null,
                'cerrado_en_festivos' => true,
            ]),
        ]);

        // El 24 y el 31 de diciembre, un inventario, un cierre por obra. Los
        // festivos de Colombia no: los agentes ya los calculan solos.
        if (! Schema::hasTable('dias_especiales')) {
            Schema::create('dias_especiales', function (Blueprint $table) {
                $table->id();
                $table->date('fecha');
                $table->foreignId('tienda_id')->nullable()->constrained('tiendas')->cascadeOnDelete(); // null = todas
                $table->boolean('cerrado')->default(false);
                $table->string('abre', 5)->nullable();    // "HH:MM", hora de Colombia
                $table->string('cierra', 5)->nullable();
                $table->string('nota', 200)->nullable();
                $table->timestamps();
                $table->index('fecha');
            });
        }

        // Lo que ahora arma Herramientas sola, apagado (no borrado).
        if (Schema::hasTable('herramientas')) {
            DB::table('herramientas')->where('activo', true)
                ->where(fn ($q) => $q
                    ->where(fn ($s) => $s->where('seccion', 'Sedes')->where('tipo', 'direccion'))
                    ->orWhere('titulo', 'Horario de atención'))
                ->update(['activo' => false, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dias_especiales');
        DB::table('configuracion')->where('clave', 'horario_atencion')->delete();
        Schema::table('tiendas', function (Blueprint $table) {
            $table->dropColumn(['visible_publico', 'nombre_publico', 'maps_url', 'horario']);
        });
    }
};
