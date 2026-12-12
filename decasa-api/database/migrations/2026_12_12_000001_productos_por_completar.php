<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prefabricados que no estaban en el inventario (usuario, 2026-12-12): al pasar
 * a Terminados (directo o al salir del taller a la Reserva) el sistema crea el
 * producto con el nombre que le pusieron. Queda `activo = 0` (Elena y el
 * catálogo solo leen activos: no lo ofrecen a $0) y `por_completar = 1` hasta
 * que alguien le pone precio, categoría, material… en "Completar producto".
 *
 * Solo agrega una columna; los agentes no la leen.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('productos') && ! Schema::hasColumn('productos', 'por_completar')) {
            Schema::table('productos', function (Blueprint $t) {
                $t->boolean('por_completar')->default(false)->after('activo');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('productos', 'por_completar')) {
            Schema::table('productos', fn (Blueprint $t) => $t->dropColumn('por_completar'));
        }
    }
};
