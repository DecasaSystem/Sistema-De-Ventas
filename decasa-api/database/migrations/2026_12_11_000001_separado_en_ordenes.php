<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Separado": orden pagada sin fecha de entrega todavía (usuario, 2026-12-11).
 *
 * Muchos clientes pagan al hacer la orden pero no dicen para cuándo: es como
 * un separado, y más adelante avisan cuándo quieren que se empiece a fabricar
 * para entregarlo en tal fecha. La orden queda sin fecha, no sale atrasada ni
 * le pide la fecha a nadie con urgencia; un supervisor se la pone después en
 * "Fechas de entrega" del detalle y deja de ser separado.
 *
 * Solo agrega la columna.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ordenes', 'es_separado')) return;

        Schema::table('ordenes', function (Blueprint $table) {
            $table->boolean('es_separado')->default(false)->after('recoge_en_tienda');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('ordenes', 'es_separado')) return;

        Schema::table('ordenes', fn (Blueprint $t) => $t->dropColumn('es_separado'));
    }
};
