<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ¿A qué aplica una promoción? (dueño, 2026-12-10)
 *
 * "Hay 20 % en cierto sofá pero solo para los que ya están fabricados en stock, o
 * el mismo 20 para fabricados y para fabricar, o el mismo 20 solo para un sofá en
 * específico que queramos vender sí o sí." Y de última, por si acaso, solo para
 * fabricar.
 *
 * `aplica_a`:
 *   - existencia → solo lo que se vende de stock: ya fabricado y libre (no
 *     reservado) en cualquier tienda o en la fábrica. Las que ya existían quedan
 *     así, que es lo que siempre dijeron los agentes de redes;
 *   - pieza      → un mueble puntual de una tienda: de stock, saliendo de
 *     `tienda_origen_id`, y como mucho `cupo` unidades. Al venderlas deja de
 *     aplicar sola. `nota` dice qué tiene de especial ("exhibición, detalle en
 *     el brazo") para el vendedor y los agentes;
 *   - todo       → de stock y para fabricar;
 *   - fabricar   → solo lo que se manda a fabricar.
 *
 * El cupo se cuenta con las órdenes que apartan (no borradores ni
 * cotizaciones, y no las canceladas o devueltas): ver Promocion::cupoUsado.
 *
 * Solo agrega columnas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promociones', function (Blueprint $table) {
            if (! Schema::hasColumn('promociones', 'aplica_a')) {
                $table->string('aplica_a', 20)->default('existencia')->after('valor');
            }
            if (! Schema::hasColumn('promociones', 'tienda_origen_id')) {
                $table->foreignId('tienda_origen_id')->nullable()->after('aplica_a')
                    ->constrained('tiendas')->nullOnDelete();
            }
            if (! Schema::hasColumn('promociones', 'cupo')) {
                $table->unsignedInteger('cupo')->nullable()->after('tienda_origen_id');
            }
            if (! Schema::hasColumn('promociones', 'nota')) {
                $table->string('nota', 200)->nullable()->after('cupo');
            }
        });
    }

    public function down(): void
    {
        Schema::table('promociones', function (Blueprint $table) {
            if (Schema::hasColumn('promociones', 'tienda_origen_id')) {
                $table->dropConstrainedForeignId('tienda_origen_id');
            }
            foreach (['aplica_a', 'cupo', 'nota'] as $col) {
                if (Schema::hasColumn('promociones', $col)) $table->dropColumn($col);
            }
        });
    }
};
