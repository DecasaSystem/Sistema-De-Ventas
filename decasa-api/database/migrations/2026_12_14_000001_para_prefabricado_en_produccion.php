<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Reponer" prefabricados (usuario, 2026-12-14): una fabricación que se manda
 * para llenar una fila de Prefabricados (ej. "siempre 10 esqueletos de la
 * silla Bali 1.40") recuerda a cuál vuelve. Al cerrar el último paso entra
 * sola a esa fila.
 *
 * Aparte de `produccion.prefabricado_id`, que dice a cuál ENTRÓ (la pantalla
 * lo usa para mostrar "terminó en Prefabricados"). Solo agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('produccion', 'para_prefabricado_id')) {
            Schema::table('produccion', function (Blueprint $table) {
                $table->unsignedBigInteger('para_prefabricado_id')->nullable()->after('prefabricado_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('produccion', 'para_prefabricado_id')) {
            Schema::table('produccion', fn (Blueprint $t) => $t->dropColumn('para_prefabricado_id'));
        }
    }
};
