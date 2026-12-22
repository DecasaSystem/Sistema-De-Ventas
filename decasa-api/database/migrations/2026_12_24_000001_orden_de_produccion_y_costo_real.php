<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orden de producción, consumo real y costo real (auditoría ERP, Fase 2 paso 3; usuario
 * 2026-12-22). Cada pieza del taller es una orden de producción (OP-N = su id). Al terminar,
 * el taller confirma lo que de verdad se gastó (la receta viene llena y se corrige); con eso
 * queda el costo real de la pieza al lado del estimado.
 *
 * Solo agrega:
 * - `produccion_consumos`: lo que se gastó, renglón por renglón, con lo que pedía la receta;
 * - en `produccion`: cuándo y quién lo confirmó, y el costo estimado y real (para el informe);
 * - `configuracion.produccion_alerta_costo_pct` = 10: aviso si el real pasa al estimado en más de eso.
 * - `ordenes.fecha_taller_sugerida` (paso 5, capacidad del taller): si el vendedor prometió antes de
 *   lo que alcanzaba el taller y lo confirmó, para cuándo alcanzaba (queda anotado en la orden).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('produccion_consumos')) {
            Schema::create('produccion_consumos', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('produccion_id');
                $t->unsignedBigInteger('material_id')->nullable();
                $t->string('descripcion', 150);
                $t->string('unidad', 30)->nullable();
                $t->decimal('cantidad_receta', 12, 4)->default(0);
                $t->decimal('cantidad', 12, 4)->default(0);
                $t->decimal('costo_unitario', 14, 4)->default(0);
                $t->boolean('lleva_existencias')->default(false);
                $t->timestamps();
                $t->index('produccion_id');
                $t->index('material_id');
            });
        }

        if (Schema::hasTable('produccion')) {
            Schema::table('produccion', function (Blueprint $t) {
                if (! Schema::hasColumn('produccion', 'consumo_confirmado_at'))  $t->timestamp('consumo_confirmado_at')->nullable();
                if (! Schema::hasColumn('produccion', 'consumo_confirmado_por')) $t->unsignedBigInteger('consumo_confirmado_por')->nullable();
                if (! Schema::hasColumn('produccion', 'costo_ficha_id'))         $t->unsignedBigInteger('costo_ficha_id')->nullable();
                if (! Schema::hasColumn('produccion', 'costo_estimado'))         $t->decimal('costo_estimado', 14, 2)->nullable();
                if (! Schema::hasColumn('produccion', 'costo_materiales_real'))  $t->decimal('costo_materiales_real', 14, 2)->nullable();
                if (! Schema::hasColumn('produccion', 'costo_mano_obra'))        $t->decimal('costo_mano_obra', 14, 2)->nullable();
                if (! Schema::hasColumn('produccion', 'costo_indirectos'))       $t->decimal('costo_indirectos', 14, 2)->nullable();
                if (! Schema::hasColumn('produccion', 'costo_real'))             $t->decimal('costo_real', 14, 2)->nullable();
            });
        }

        if (Schema::hasTable('ordenes') && ! Schema::hasColumn('ordenes', 'fecha_taller_sugerida')) {
            Schema::table('ordenes', fn (Blueprint $t) => $t->date('fecha_taller_sugerida')->nullable());
        }

        if (Schema::hasTable('configuracion') && ! DB::table('configuracion')->where('clave', 'produccion_alerta_costo_pct')->exists()) {
            DB::table('configuracion')->insert(['clave' => 'produccion_alerta_costo_pct', 'valor' => '10']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('produccion_consumos');
    }
};
