<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visitas y tareas asignadas a otra persona (módulo Citas).
 *
 * Pedido del usuario (2026-11-30): hay una persona que va a las casas a cotizar
 * restauraciones y los vendedores le asignan esas visitas. No es una cita con
 * hora fija: es algo que esa persona tiene que hacer, que se ve en el
 * calendario y que al final se marca realizada o no realizada con la razón.
 *
 * Tabla aparte y no columnas nuevas en `citas`: `citas` la llenan también los
 * agentes de WhatsApp/Instagram (vía Redes, ver docs/contrato-agentes.md) con
 * `dia`/`hora` obligatorios y otros estados. Mezclarlas obligaba a tocar ese
 * enum y cada consulta que cuenta citas del bot.
 *
 * Estados en texto (no enum) para no necesitar ALTER al agregar uno.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('visitas')) return;

        Schema::create('visitas', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 20)->default('visita');            // visita | tarea
            $table->string('titulo', 200);                            // "Cotizar restauración del sofá"
            $table->text('detalle')->nullable();
            $table->foreignId('asignado_a_id')->constrained('usuarios')->cascadeOnDelete();
            $table->foreignId('asignado_por_id')->nullable()->constrained('usuarios')->nullOnDelete();
            $table->foreignId('tienda_id')->nullable()->constrained('tiendas')->nullOnDelete();
            $table->string('nombre_cliente', 200)->nullable();
            $table->string('telefono', 30)->nullable();
            $table->string('direccion', 300)->nullable();
            $table->date('fecha')->nullable();                         // sin fecha = "cuando pueda"
            $table->string('hora', 10)->nullable();                    // opcional
            $table->foreignId('orden_id')->nullable()->constrained('ordenes')->nullOnDelete();
            $table->string('estado', 20)->default('pendiente');       // pendiente | realizada | no_realizada | cancelada
            $table->text('resultado')->nullable();                     // qué pasó, o por qué no se hizo / se canceló
            $table->timestamp('cerrada_at')->nullable();
            $table->foreignId('cerrada_por_id')->nullable()->constrained('usuarios')->nullOnDelete();
            $table->timestamps();

            $table->index(['asignado_a_id', 'estado']);
            $table->index(['asignado_por_id', 'estado']);
            $table->index('fecha');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitas');
    }
};
