<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El descuento que el vendedor le hace a UN producto en Nueva orden (usuario,
 * 2026-12-03). El precio del ítem ya se guardaba rebajado y el descuento no
 * quedaba en ningún lado: el detalle, el PDF y la imagen de la orden no decían
 * cuánto se le descontó (solo el descuento al total), y al seguir un borrador
 * el descuento desaparecía (el precio rebajado pasaba a ser el de lista).
 *
 * Solo agrega. No cambia ninguna cuenta: `precio_unitario` sigue siendo lo que
 * se cobra; esto solo deja escrito cuánto se rebajó (por unidad, en la misma
 * unidad que `precio_unitario`) y, si se escribió en %, cuál fue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orden_items', function (Blueprint $table) {
            if (! Schema::hasColumn('orden_items', 'descuento_unitario')) {
                $table->decimal('descuento_unitario', 12, 2)->default(0)->after('precio_unitario');
            }
            if (! Schema::hasColumn('orden_items', 'descuento_pct')) {
                $table->decimal('descuento_pct', 5, 2)->nullable()->after('descuento_unitario');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orden_items', function (Blueprint $table) {
            foreach (['descuento_pct', 'descuento_unitario'] as $col) {
                if (Schema::hasColumn('orden_items', $col)) $table->dropColumn($col);
            }
        });
    }
};
