<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los apartados de la Reserva (usuario, 2026-12-24).
 *
 * "Tenemos una sala que es la reserva, pero abajo hay otras cosas de reserva en
 * otra parte, y otras en otro almacén. Todo es reserva de la fábrica; es para
 * saber qué hay en cada parte." Los nombres los pone la empresa.
 *
 * No son tiendas ni bodegas aparte: solo dicen DÓNDE está una parte del stock
 * que ya es de la fábrica. El total sigue en `inventario` (terminados) y en
 * `prefabricados`; lo que no tenga apartado sale como "Sin apartado". Así
 * ventas, surtidos, traslados, el valor y Elena no se enteran.
 *
 * En pantalla se llaman "apartados" (la palabra del usuario). Aquí se llaman
 * "secciones" porque en el código "apartado" ya significa reservado para una
 * orden.
 *
 * Solo crea tablas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reserva_secciones')) {
            Schema::create('reserva_secciones', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empresa_id')->nullable()->index();
                $table->string('nombre', 60);
                $table->foreignId('creado_por')->nullable()->constrained('usuarios')->nullOnDelete();
                $table->timestamps();
            });
        }

        // Cuántas unidades de un producto terminado (producto_id) o de una fila
        // de prefabricados (prefabricado_id) hay en cada apartado. Va una de las
        // dos llaves, nunca las dos.
        if (! Schema::hasTable('reserva_seccion_existencias')) {
            Schema::create('reserva_seccion_existencias', function (Blueprint $table) {
                $table->id();
                $table->foreignId('seccion_id')->constrained('reserva_secciones')->cascadeOnDelete();
                $table->foreignId('producto_id')->nullable()->constrained('productos')->cascadeOnDelete();
                $table->foreignId('prefabricado_id')->nullable()->constrained('prefabricados')->cascadeOnDelete();
                $table->unsignedInteger('cantidad')->default(0);
                $table->unique(['seccion_id', 'producto_id']);
                $table->unique(['seccion_id', 'prefabricado_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reserva_seccion_existencias');
        Schema::dropIfExists('reserva_secciones');
    }
};
