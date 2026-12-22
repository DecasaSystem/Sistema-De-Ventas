<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Existencias de materias primas (auditoría ERP, Fase 2 paso 1; usuario 2026-12-22).
 *
 * Decisiones del usuario: solo llevan existencias los materiales que se marquen; el costo es el
 * promedio de lo comprado; Telas y los módulos hechos de Telas siguen como están; y el consumo
 * va conectado con Producción y Costos: al mandar a fabricar se APARTA lo que dice la receta, al
 * terminar la pieza se DESCUENTA y si se cancela se SUELTA, con un interruptor para dejarlo solo a
 * mano (siempre se pueden anotar salidas a mano).
 *
 * Solo agrega: columnas nuevas en `materiales`, dos tablas y la clave del interruptor (apagado:
 * no cambia nada hasta que alguien lo prenda).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('materiales', function (Blueprint $t) {
            if (! Schema::hasColumn('materiales', 'lleva_existencias')) {
                $t->boolean('lleva_existencias')->default(false);
            }
            if (! Schema::hasColumn('materiales', 'existencia')) {
                // En la unidad del material (la de Costos). Puede quedar en negativo: falta comprar.
                $t->decimal('existencia', 14, 4)->default(0);
            }
            if (! Schema::hasColumn('materiales', 'apartado')) {
                $t->decimal('apartado', 14, 4)->default(0);
            }
            if (! Schema::hasColumn('materiales', 'costo_promedio')) {
                // Promedio ponderado de lo comprado. El precio de las recetas sigue siendo precio_unitario.
                $t->decimal('costo_promedio', 14, 2)->nullable();
            }
            if (! Schema::hasColumn('materiales', 'stock_minimo')) {
                $t->decimal('stock_minimo', 14, 4)->nullable();
            }
        });

        if (! Schema::hasTable('material_movimientos')) {
            // El libro de cada material: toda entrada y salida, con su costo y el saldo que dejó.
            Schema::create('material_movimientos', function (Blueprint $t) {
                $t->id();
                $t->foreignId('material_id')->constrained('materiales')->cascadeOnDelete();
                // entrada | salida | conteo | consumo (por receta al terminar una pieza)
                $t->string('tipo', 16);
                $t->decimal('cantidad', 14, 4);            // + entra, − sale
                $t->decimal('costo_unitario', 14, 2)->nullable();
                $t->decimal('saldo', 14, 4)->nullable();    // existencia después del movimiento
                $t->decimal('costo_promedio', 14, 2)->nullable(); // el promedio después del movimiento
                $t->string('motivo', 200)->nullable();
                $t->unsignedBigInteger('compra_id')->nullable();
                $t->unsignedBigInteger('orden_id')->nullable();
                $t->unsignedBigInteger('orden_item_id')->nullable();
                $t->unsignedBigInteger('produccion_id')->nullable();
                $t->unsignedBigInteger('usuario_id')->nullable();
                $t->string('usuario_nombre', 120)->nullable();
                $t->timestamp('created_at')->nullable();

                $t->index(['material_id', 'created_at']);
                $t->index('compra_id');
            });
        }

        if (! Schema::hasTable('material_reservas')) {
            // Lo apartado por la receta de una pieza, como `tela_reservas`: atado al ítem de la orden
            // o a la producción (cuando se fabrica para la Reserva sin orden).
            Schema::create('material_reservas', function (Blueprint $t) {
                $t->id();
                $t->foreignId('material_id')->constrained('materiales')->cascadeOnDelete();
                $t->unsignedBigInteger('orden_item_id')->nullable();
                $t->unsignedBigInteger('produccion_id')->nullable();
                $t->unsignedBigInteger('ficha_tecnica_id')->nullable();
                $t->decimal('cantidad', 14, 4);
                // apartada | consumida | liberada
                $t->string('estado', 12)->default('apartada');
                $t->string('detalle', 200)->nullable();
                $t->timestamps();

                $t->index(['orden_item_id', 'estado']);
                $t->index(['produccion_id', 'estado']);
                $t->index(['material_id', 'estado']);
            });
        }

        if (Schema::hasTable('configuracion') && ! DB::table('configuracion')->where('clave', 'materiales_consumo_auto')->exists()) {
            DB::table('configuracion')->insert(['clave' => 'materiales_consumo_auto', 'valor' => '0']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('material_reservas');
        Schema::dropIfExists('material_movimientos');
        Schema::table('materiales', function (Blueprint $t) {
            foreach (['lleva_existencias', 'existencia', 'apartado', 'costo_promedio', 'stock_minimo'] as $c) {
                if (Schema::hasColumn('materiales', $c)) $t->dropColumn($c);
            }
        });
        if (Schema::hasTable('configuracion')) DB::table('configuracion')->where('clave', 'materiales_consumo_auto')->delete();
    }
};
