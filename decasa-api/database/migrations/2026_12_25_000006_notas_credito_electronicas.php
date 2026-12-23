<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notas crédito desde el sistema (usuario, 2026-12-22): "el facturador, desde
 * Diferencias". Antes una orden facturada que bajaba de valor o se cancelaba
 * salía en Diferencias y la nota se hacía a mano en Alegra.
 *
 * Solo crea la tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notas_credito_electronicas')) return;

        Schema::create('notas_credito_electronicas', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('factura_electronica_id')->index();
            $t->unsignedBigInteger('orden_id')->nullable()->index();
            // VOID_ELECTRONIC_INVOICE | PARTIALL_DEVOLUTION | REDUCTION_DISCOUNT_PARTIAL_TOTAL | OTHER (así los llama Alegra)
            $t->string('tipo', 40);
            $t->text('motivo');
            $t->decimal('total', 15, 2);
            // enviando | borrador_alegra | emitida | pendiente_dian | rechazada | error | incierta
            $t->string('estado', 20)->default('enviando');
            $t->string('modo', 10)->nullable();
            $t->string('alegra_id', 40)->nullable();
            $t->string('numero', 40)->nullable();
            $t->string('cufe', 200)->nullable();
            $t->string('estado_dian', 60)->nullable();
            $t->json('envio')->nullable();
            $t->json('respuesta')->nullable();
            $t->text('error')->nullable();
            $t->unsignedBigInteger('usuario_id')->nullable();
            $t->timestamp('emitida_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notas_credito_electronicas');
    }
};
