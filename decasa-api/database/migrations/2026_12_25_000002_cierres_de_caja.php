<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cierre diario de caja con arqueo (usuario, 2026-12-22).
 *
 * Una fila por sesión de caja: se abre con una base (el efectivo con que
 * arranca), y al cerrar se cuenta lo que hay y queda la diferencia. Las cifras
 * se guardan al cerrar: un día cerrado no se mueve aunque después se corrija
 * un pago viejo (la corrección entra en la sesión en que se hace).
 *
 * Es de una tienda (`tienda_id`) o de quien lleva caja propia
 * (`caja_usuario_id`), igual que la bitácora de la caja. Solo crea la tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('caja_cierres')) return;

        Schema::create('caja_cierres', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tienda_id')->nullable();
            $t->unsignedBigInteger('caja_usuario_id')->nullable();
            // Día de negocio (Bogotá) en que se abrió.
            $t->date('fecha');

            // Apertura
            $t->decimal('base', 14, 2)->default(0);
            // Lo que se contó en el cierre anterior: si la base es distinta,
            // la plata se movió por fuera del sistema entre un día y otro.
            $t->decimal('contado_anterior', 14, 2)->nullable();
            // El saldo que calcula el sistema (pagos en efectivo + ingresos −
            // egresos, desde siempre) en el momento de abrir y de cerrar.
            $t->decimal('saldo_sistema_apertura', 14, 2)->default(0);
            $t->unsignedBigInteger('abierta_por_id')->nullable();
            $t->timestamp('abierta_at')->nullable();
            $t->text('notas_apertura')->nullable();

            // Cierre
            $t->decimal('saldo_sistema_cierre', 14, 2)->nullable();
            $t->decimal('esperado', 14, 2)->nullable();
            $t->decimal('contado', 14, 2)->nullable();
            $t->decimal('diferencia', 14, 2)->nullable();
            $t->unsignedBigInteger('cerrada_por_id')->nullable();
            $t->timestamp('cerrada_at')->nullable();
            $t->text('notas_cierre')->nullable();

            $t->timestamps();
            $t->index(['tienda_id', 'cerrada_at']);
            $t->index(['caja_usuario_id', 'cerrada_at']);
        });
    }

    public function down(): void
    {
        // Solo hacia adelante: son registros de plata.
    }
};
