<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prefabricados: el inventario interno de la fábrica (usuario, 2026-12-11).
 *
 * "Los esqueletos de las sillas pero sin tapizar, asientos despegados…": piezas
 * a medio hacer que no se venden, solo se cuentan para saber cuántas y cuáles
 * hay y mandarlas a producción. Van en tablas aparte y NO en `productos` /
 * `inventario` a propósito: Elena, el catálogo público, Inventario, Nueva orden,
 * Surtir, el valor del inventario y Alegra leen esas tablas, y un esqueleto no
 * se le puede ofrecer a un cliente ni sumar como plata.
 *
 * - prefabricados: cada pieza. `etapa` = clave del paso del taller hasta donde
 *   llega normalmente (esqueleteria…), para sugerir después qué pasos saltar.
 *   La medida es opcional (usuario: "importa pero no es obligatorio").
 * - prefabricado_producto: una pieza puede servir para varios productos, o
 *   para ninguno en particular (usuario: "puede servir para varios").
 * - prefabricado_movimientos: cada entrada y salida, con quién y por qué. La
 *   cantidad nunca cambia sin dejar renglón.
 * - produccion.prefabricado_id: la fabricación que terminó en Prefabricados.
 *
 * Solo crea y agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('prefabricados')) {
            Schema::create('prefabricados', function (Blueprint $table) {
                $table->id();
                $table->string('nombre', 150);
                $table->string('etapa', 40)->nullable();
                $table->string('medida', 50)->nullable();
                $table->string('foto_url', 500)->nullable();
                $table->text('notas')->nullable();
                $table->unsignedInteger('cantidad')->default(0);
                $table->unsignedInteger('stock_minimo')->default(0);
                $table->boolean('activo')->default(true);
                $table->foreignId('creado_por')->nullable()->constrained('usuarios')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('prefabricado_producto')) {
            Schema::create('prefabricado_producto', function (Blueprint $table) {
                $table->id();
                $table->foreignId('prefabricado_id')->constrained('prefabricados')->cascadeOnDelete();
                $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
                $table->unique(['prefabricado_id', 'producto_id']);
            });
        }

        if (! Schema::hasTable('prefabricado_movimientos')) {
            Schema::create('prefabricado_movimientos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('prefabricado_id')->constrained('prefabricados')->cascadeOnDelete();
                // entrada (a mano) · taller (salió de una fabricación) · salida · ajuste (conteo)
                $table->string('tipo', 20);
                // Con signo: lo que entra suma, lo que sale resta.
                $table->integer('cantidad');
                // Cuántas quedaron después, para leer el historial sin sumar.
                $table->unsignedInteger('saldo');
                $table->string('motivo', 200)->nullable();
                $table->foreignId('produccion_id')->nullable()->constrained('produccion')->nullOnDelete();
                $table->foreignId('usuario_id')->nullable()->constrained('usuarios')->nullOnDelete();
                $table->timestamp('created_at')->nullable();
                $table->index(['prefabricado_id', 'created_at']);
            });
        }

        if (Schema::hasTable('produccion') && ! Schema::hasColumn('produccion', 'prefabricado_id')) {
            Schema::table('produccion', function (Blueprint $table) {
                $table->foreignId('prefabricado_id')->nullable()->constrained('prefabricados')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('produccion') && Schema::hasColumn('produccion', 'prefabricado_id')) {
            Schema::table('produccion', function (Blueprint $table) {
                $table->dropConstrainedForeignId('prefabricado_id');
            });
        }
        Schema::dropIfExists('prefabricado_movimientos');
        Schema::dropIfExists('prefabricado_producto');
        Schema::dropIfExists('prefabricados');
    }
};
