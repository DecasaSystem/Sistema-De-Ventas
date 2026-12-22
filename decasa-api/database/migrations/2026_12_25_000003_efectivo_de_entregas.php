<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Caja del conductor, activable y APAGADA de fábrica (usuario, 2026-12-22:
 * "a ninguna, ellos no se quedan con ella, la pueden dar por ahí para la
 * gasolina u otras cosas y sería ponerles trabajo extra; pero pon la opción
 * que sea activable, por defecto desactivada").
 *
 * Con la opción prendida, el efectivo que alguien cobra al entregar queda a su
 * cargo hasta que lo entrega en la caja de una tienda. Cada entrega de esa
 * plata es una fila aquí, enlazada con el ingreso que entra a la caja que la
 * recibe. Solo crea la tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('efectivo_entregas_recibido')) return;

        Schema::create('efectivo_entregas_recibido', function (Blueprint $t) {
            $t->id();
            // Quien cobró en las entregas y trae la plata.
            $t->unsignedBigInteger('usuario_id');
            // La caja que la recibe y quien la recibió.
            $t->unsignedBigInteger('tienda_id');
            $t->unsignedBigInteger('recibido_por_id')->nullable();
            $t->decimal('monto', 14, 2);
            $t->text('notas')->nullable();
            // El ingreso que entró a la caja de la tienda.
            $t->unsignedBigInteger('caja_movimiento_id')->nullable();
            $t->timestamps();
            $t->index('usuario_id');
        });
    }

    public function down(): void
    {
        // Solo hacia adelante: son registros de plata.
    }
};
