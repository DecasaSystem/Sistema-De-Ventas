<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Surtidos (usuario, 2026-12-04):
 *  - Se pueden cancelar. Antes no había cómo: si la tienda nunca respondía, lo
 *    apartado en la fábrica quedaba apartado para siempre. Estado nuevo
 *    `cancelado` en el surtido y en cada tienda, con quién, cuándo y por qué.
 *  - Al crear un surtido desde la fábrica se aparta también la tela, la medida
 *    o la combinación (antes solo se revisaba y dos surtidos seguidos podían
 *    prometer la misma unidad). `variante_apartada` dice si ese renglón la
 *    apartó: los surtidos de antes no la apartaron y al aceptarlos no hay
 *    nada que soltar.
 *
 * Solo agrega: los estados viejos siguen valiendo y el código anterior no lee
 * las columnas nuevas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE surtidos MODIFY COLUMN estado ENUM('programado','enviado','completado','rechazado_parcial','cancelado') NOT NULL DEFAULT 'enviado'");
            DB::statement("ALTER TABLE surtido_tiendas MODIFY COLUMN estado ENUM('pendiente','aceptado','rechazado','cancelado') NOT NULL DEFAULT 'pendiente'");
        }

        Schema::table('surtidos', function (Blueprint $t) {
            if (! Schema::hasColumn('surtidos', 'cancelado_at')) {
                $t->timestamp('cancelado_at')->nullable();
            }
            if (! Schema::hasColumn('surtidos', 'cancelado_por_id')) {
                $t->unsignedBigInteger('cancelado_por_id')->nullable();
            }
            if (! Schema::hasColumn('surtidos', 'motivo_cancelacion')) {
                $t->string('motivo_cancelacion', 500)->nullable();
            }
        });

        Schema::table('surtido_items', function (Blueprint $t) {
            if (! Schema::hasColumn('surtido_items', 'variante_apartada')) {
                $t->boolean('variante_apartada')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('surtido_items', function (Blueprint $t) {
            $t->dropColumn('variante_apartada');
        });
        Schema::table('surtidos', function (Blueprint $t) {
            $t->dropColumn(['cancelado_at', 'cancelado_por_id', 'motivo_cancelacion']);
        });
    }
};
