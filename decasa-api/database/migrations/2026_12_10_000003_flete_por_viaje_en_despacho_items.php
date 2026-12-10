<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El flete de cada viaje extra (usuario, 2026-12-10: "un flete por viaje").
 *
 * El flete de Nueva orden cubre el primer viaje. Cuando una orden sale por
 * partes, desde el segundo viaje Despacho escribe al programarlo cuánto vale
 * ese viaje (`flete`). Se le suma a la orden solo cuando la entrega se hace
 * de verdad, y `flete_cobrado` dice cuánto quedó sumado: así deshacer la
 * entrega lo quita exacto y repetir el cobro no lo suma dos veces.
 * Solo agrega; en 0 todo queda igual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('despacho_items', function (Blueprint $table) {
            if (! Schema::hasColumn('despacho_items', 'flete')) {
                $table->decimal('flete', 15, 2)->default(0);
            }
            if (! Schema::hasColumn('despacho_items', 'flete_cobrado')) {
                $table->decimal('flete_cobrado', 15, 2)->default(0);
            }
        });
    }

    public function down(): void
    {
        Schema::table('despacho_items', function (Blueprint $table) {
            foreach (['flete', 'flete_cobrado'] as $columna) {
                if (Schema::hasColumn('despacho_items', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
};
