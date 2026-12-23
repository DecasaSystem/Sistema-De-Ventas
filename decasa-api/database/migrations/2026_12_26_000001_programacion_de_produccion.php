<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Programación de producción (usuario, 2026-12-22: "en Producir, producir
 * programado: qué productos, cuántos, a quién se le asigna, para ese día o esa
 * semana, con el mismo formulario").
 *
 * Solo agrega:
 * - `programaciones_produccion`: el plan de un día o de una semana (desde / hasta,
 *   un nombre si se quiere y notas para el taller);
 * - en `produccion`: a qué programación pertenece la pieza, qué día arranca
 *   (`programada_para`) y lo que se aplica al arrancar (`plan`: los pasos y quién
 *   hace cada uno). La pieza programada se crea pendiente, con la tela apartada
 *   desde ya; el día que le toca arranca sola (`produccion:arrancar-programadas`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('programaciones_produccion')) {
            Schema::create('programaciones_produccion', function (Blueprint $t) {
                $t->id();
                $t->date('desde');
                $t->date('hasta');
                $t->string('nombre', 120)->nullable();
                $t->text('notas')->nullable();
                $t->unsignedBigInteger('creado_por')->nullable();
                $t->timestamps();
                $t->index(['desde', 'hasta']);
            });
        }

        if (Schema::hasTable('produccion')) {
            Schema::table('produccion', function (Blueprint $t) {
                if (! Schema::hasColumn('produccion', 'programacion_id')) {
                    $t->unsignedBigInteger('programacion_id')->nullable()->index();
                }
                if (! Schema::hasColumn('produccion', 'programada_para')) {
                    $t->date('programada_para')->nullable()->index();
                }
                if (! Schema::hasColumn('produccion', 'plan')) {
                    $t->json('plan')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        // Solo hacia adelante (AGENT.md regla 7): no se borra nada.
    }
};
