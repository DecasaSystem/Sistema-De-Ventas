<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El flete (costo de envío) que se le cobra al cliente (usuario, 2026-12-04).
 *
 * Va dentro de `valor_total` —es lo que el cliente paga: saldo, cartera,
 * pagos y entregas lo cobran solos— y aparte en esta columna, para que la
 * bonificación, la meta y "lo vendido" lo dejen por fuera (no es venta) y
 * para que ningún descuento lo rebaje. Solo agrega; en 0 todo queda igual.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ordenes', 'costo_envio')) return;

        Schema::table('ordenes', function (Blueprint $table) {
            $table->decimal('costo_envio', 15, 2)->default(0)->after('descuento_condicionado');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('ordenes', 'costo_envio')) return;

        Schema::table('ordenes', function (Blueprint $table) {
            $table->dropColumn('costo_envio');
        });
    }
};
