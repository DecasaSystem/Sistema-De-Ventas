<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mejoras del módulo de Costos (usuario, 2026-12-04: "aplica esas 13 mejoras"). Solo agrega:
 *
 * - `fichas_tecnicas`: desperdicio propio (% sobre los materiales; null = el general de
 *   Tarifas), lo que suman el desperdicio y los costos indirectos, y `archivada_at` (borrar
 *   una receta ya no la elimina: se archiva y se puede devolver).
 * - `materiales.archivado_at`: igual, archivar en vez de borrar.
 * - `ficha_costo_historial`: cada vez que cambia el costo de una receta (precio de un
 *   material, tarifa, edición, desperdicio), con el antes, el después y el porqué.
 * - `tarifa_hora_historial`: cada cambio del valor por hora de un oficio y cuántas recetas movió.
 * - `orden_items`: el costo de fabricación congelado el día de la venta (y de qué receta salió),
 *   para que el margen de lo vendido no cambie cuando mañana suba un material.
 * - `compras`: el material del catálogo que se compró y cuántas unidades, para pasar el
 *   precio de la factura a Materiales.
 * - `consulta_costo_desglose.material_id` y `consulta_costo_items.ficha_tecnica_id`: el
 *   desglose del ebanista puede usar el catálogo y volverse receta.
 *
 * Con todo en cero (desperdicio e indirectos de fábrica en 0 %) no cambia ninguna cifra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fichas_tecnicas', function (Blueprint $t) {
            if (! Schema::hasColumn('fichas_tecnicas', 'pct_desperdicio')) {
                $t->decimal('pct_desperdicio', 5, 2)->nullable()->after('costo_mano_obra');
            }
            if (! Schema::hasColumn('fichas_tecnicas', 'costo_desperdicio')) {
                $t->decimal('costo_desperdicio', 12, 2)->default(0)->after('costo_mano_obra');
            }
            if (! Schema::hasColumn('fichas_tecnicas', 'costo_indirectos')) {
                $t->decimal('costo_indirectos', 12, 2)->default(0)->after('costo_mano_obra');
            }
            if (! Schema::hasColumn('fichas_tecnicas', 'archivada_at')) {
                $t->timestamp('archivada_at')->nullable();
            }
        });

        if (! Schema::hasColumn('materiales', 'archivado_at')) {
            Schema::table('materiales', fn (Blueprint $t) => $t->timestamp('archivado_at')->nullable());
        }

        if (! Schema::hasTable('ficha_costo_historial')) {
            Schema::create('ficha_costo_historial', function (Blueprint $t) {
                $t->id();
                $t->foreignId('ficha_tecnica_id')->constrained('fichas_tecnicas')->cascadeOnDelete();
                $t->decimal('costo_total_anterior', 14, 2)->default(0);
                $t->decimal('costo_materiales', 14, 2)->default(0);
                $t->decimal('costo_mano_obra', 14, 2)->default(0);
                $t->decimal('costo_total', 14, 2)->default(0);
                $t->string('motivo', 255)->nullable();
                $t->foreignId('usuario_id')->nullable()->constrained('usuarios')->nullOnDelete();
                $t->timestamp('created_at')->nullable();

                $t->index(['ficha_tecnica_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('tarifa_hora_historial')) {
            Schema::create('tarifa_hora_historial', function (Blueprint $t) {
                $t->id();
                $t->string('cargo', 100);
                $t->decimal('tarifa_anterior', 12, 2)->default(0);
                $t->decimal('tarifa_nueva', 12, 2)->default(0);
                $t->unsignedInteger('fichas_afectadas')->default(0);
                $t->decimal('impacto_total', 14, 2)->default(0);
                $t->foreignId('usuario_id')->nullable()->constrained('usuarios')->nullOnDelete();
                $t->timestamp('created_at')->nullable();

                $t->index(['cargo', 'created_at']);
            });
        }

        Schema::table('orden_items', function (Blueprint $t) {
            if (! Schema::hasColumn('orden_items', 'costo_unitario')) {
                $t->decimal('costo_unitario', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('orden_items', 'costo_materiales_unitario')) {
                $t->decimal('costo_materiales_unitario', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('orden_items', 'costo_ficha_id')) {
                $t->unsignedBigInteger('costo_ficha_id')->nullable();
            }
            if (! Schema::hasColumn('orden_items', 'costo_congelado_at')) {
                $t->timestamp('costo_congelado_at')->nullable();
            }
        });

        if (Schema::hasTable('compras')) {
            Schema::table('compras', function (Blueprint $t) {
                if (! Schema::hasColumn('compras', 'material_id')) {
                    $t->foreignId('material_id')->nullable()->constrained('materiales')->nullOnDelete();
                }
                if (! Schema::hasColumn('compras', 'cantidad_material')) {
                    $t->decimal('cantidad_material', 12, 4)->nullable();
                }
                if (! Schema::hasColumn('compras', 'precio_material_actualizado')) {
                    $t->boolean('precio_material_actualizado')->default(false);
                }
            });
        }

        if (Schema::hasTable('consulta_costo_desglose') && ! Schema::hasColumn('consulta_costo_desglose', 'material_id')) {
            Schema::table('consulta_costo_desglose', fn (Blueprint $t) => $t->unsignedBigInteger('material_id')->nullable());
        }
        if (Schema::hasTable('consulta_costo_items') && ! Schema::hasColumn('consulta_costo_items', 'ficha_tecnica_id')) {
            Schema::table('consulta_costo_items', fn (Blueprint $t) => $t->unsignedBigInteger('ficha_tecnica_id')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('consulta_costo_items', 'ficha_tecnica_id')) {
            Schema::table('consulta_costo_items', fn (Blueprint $t) => $t->dropColumn('ficha_tecnica_id'));
        }
        if (Schema::hasColumn('consulta_costo_desglose', 'material_id')) {
            Schema::table('consulta_costo_desglose', fn (Blueprint $t) => $t->dropColumn('material_id'));
        }
        if (Schema::hasColumn('compras', 'material_id')) {
            Schema::table('compras', function (Blueprint $t) {
                $t->dropForeign(['material_id']);
                $t->dropColumn(['material_id', 'cantidad_material', 'precio_material_actualizado']);
            });
        }
        Schema::table('orden_items', fn (Blueprint $t) => $t->dropColumn([
            'costo_unitario', 'costo_materiales_unitario', 'costo_ficha_id', 'costo_congelado_at',
        ]));
        Schema::dropIfExists('tarifa_hora_historial');
        Schema::dropIfExists('ficha_costo_historial');
        Schema::table('materiales', fn (Blueprint $t) => $t->dropColumn('archivado_at'));
        Schema::table('fichas_tecnicas', fn (Blueprint $t) => $t->dropColumn([
            'pct_desperdicio', 'costo_desperdicio', 'costo_indirectos', 'archivada_at',
        ]));
    }
};
