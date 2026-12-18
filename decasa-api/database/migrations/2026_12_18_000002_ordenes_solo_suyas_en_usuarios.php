<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Al darle el módulo Órdenes a quien no es vendedor se escoge si ve todas
 * (solo para mirar) o solo las suyas. Arranca en "todas", lo de hoy.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('usuarios', 'ordenes_solo_suyas')) {
            Schema::table('usuarios', fn (Blueprint $t) => $t->boolean('ordenes_solo_suyas')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('usuarios', 'ordenes_solo_suyas')) {
            Schema::table('usuarios', fn (Blueprint $t) => $t->dropColumn('ordenes_solo_suyas'));
        }
    }
};
