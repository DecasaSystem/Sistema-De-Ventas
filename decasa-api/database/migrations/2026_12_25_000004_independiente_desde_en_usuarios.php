<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Desde cuándo vende por su cuenta (usuario, 2026-12-22).
 *
 * Al marcar a alguien independiente, todo el efectivo que había cobrado antes
 * salía de la caja de su tienda y pasaba a su caja propia (se miraba quién es
 * independiente HOY): pasó el 13 de noviembre con Margarita, Juan Peláez y
 * Nicolás. Decisión del usuario: lo cobrado antes se queda en la tienda donde
 * entró; solo lo de después va a su caja propia.
 *
 * Solo agrega la columna. Quien ya es independiente queda con null = "desde
 * siempre", que es como se contaba hasta hoy: su caja no se mueve.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('usuarios', 'independiente_desde')) {
            Schema::table('usuarios', function (Blueprint $table) {
                $table->timestamp('independiente_desde')->nullable()->after('independiente');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('usuarios', 'independiente_desde')) {
            Schema::table('usuarios', fn (Blueprint $table) => $table->dropColumn('independiente_desde'));
        }
    }
};
