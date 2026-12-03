<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué avisos repetitivos le llegan a cada persona en UN resumen al día en vez
 * de uno por uno (productos atrasados, entregas de hoy, rutas atrasadas…).
 *
 * Una lista de claves de App\Support\TiposNotificacion::RESUMIBLES. Null o
 * vacía = todo llega uno por uno, como siempre. Pedido del usuario
 * (2026-12-03): "que el usuario elija".
 *
 * Solo agrega una columna.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('usuarios', 'notificaciones_resumen')) return;
        Schema::table('usuarios', function (Blueprint $table) {
            $table->json('notificaciones_resumen')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->dropColumn('notificaciones_resumen');
        });
    }
};
