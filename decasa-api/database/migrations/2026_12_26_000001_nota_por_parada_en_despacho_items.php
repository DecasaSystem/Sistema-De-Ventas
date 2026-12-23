<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una nota de Despacho para cada parada: "llega después de las 11 que la señora
 * no está", "timbrar en la portería".
 *
 * Va en la parada y no en la orden porque es de ESE viaje: si queda algo para
 * otra entrega, la siguiente empieza en blanco. Las notas de la orden son las
 * de la venta y salen en el papel que firma el cliente; las instrucciones son
 * de la ruta entera.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('despacho_items') || Schema::hasColumn('despacho_items', 'nota')) return;

        Schema::table('despacho_items', fn (Blueprint $t) => $t->string('nota', 500)->nullable());
    }

    public function down(): void
    {
        if (Schema::hasColumn('despacho_items', 'nota')) {
            Schema::table('despacho_items', fn (Blueprint $t) => $t->dropColumn('nota'));
        }
    }
};
