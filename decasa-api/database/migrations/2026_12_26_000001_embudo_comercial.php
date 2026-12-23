<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Embudo comercial (usuario, 2026-12-23, Fase 4):
 * - clientes.origen: cómo nos conoció (obligatorio al crear un cliente nuevo en
 *   Nueva orden y Cotización; los de antes quedan sin dato).
 * - ordenes.motivo_perdida_lista y perdida_at: el motivo escogido de la lista de
 *   Gestión y cuándo se marcó (el texto libre de antes sigue en motivo_perdida).
 * - ordenes.conversacion_wa_id: de qué chat de Elena salió la venta.
 *
 * Solo agrega columnas opcionales.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('clientes') && ! Schema::hasColumn('clientes', 'origen')) {
            Schema::table('clientes', fn (Blueprint $t) => $t->string('origen', 60)->nullable()->index());
        }
        if (! Schema::hasTable('ordenes')) return;
        Schema::table('ordenes', function (Blueprint $t) {
            if (! Schema::hasColumn('ordenes', 'motivo_perdida_lista')) $t->string('motivo_perdida_lista', 60)->nullable();
            if (! Schema::hasColumn('ordenes', 'perdida_at')) $t->timestamp('perdida_at')->nullable();
            if (! Schema::hasColumn('ordenes', 'conversacion_wa_id')) $t->unsignedBigInteger('conversacion_wa_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('clientes', 'origen')) Schema::table('clientes', fn (Blueprint $t) => $t->dropColumn('origen'));
        foreach (['motivo_perdida_lista', 'perdida_at', 'conversacion_wa_id'] as $c) {
            if (Schema::hasColumn('ordenes', $c)) Schema::table('ordenes', fn (Blueprint $t) => $t->dropColumn($c));
        }
    }
};
