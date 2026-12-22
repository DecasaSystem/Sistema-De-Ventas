<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El ciclo de compras (auditoría ERP, Fase 2, paso 2; usuario 2026-12-22):
 * solicitud → orden de compra → recepción → factura del proveedor → cuenta por pagar.
 *
 * - La lista de Compras de siempre (`compras`) es la SOLICITUD. Se escogen varias y se pasan a
 *   una orden de compra (`compras.orden_compra_id`); lo pequeño de contado se sigue marcando
 *   comprado directo, como antes.
 * - `ordenes_compra` + `orden_compra_items`: al proveedor, con material del catálogo de Costos (o
 *   texto), cantidad, precio pactado y fecha de entrega. Si pasa del tope de Ajustes
 *   (`compras_tope_aprobacion`, $2.000.000) la aprueba un supervisor.
 * - `recepciones_compra` + sus renglones: lo que llegó, total o parcial. Entra a las existencias
 *   por `MovimientoMaterial` (la única puerta). La OC queda abierta hasta recibir todo o cerrarla.
 * - La factura del proveedor ES la cuenta por pagar de Finanzas (`cuentas_por_pagar.orden_compra_id`),
 *   no otra tabla: así Finanzas la cuenta una sola vez. Sus renglones (`factura_proveedor_items`)
 *   sirven para cuadrar contra la OC y lo recibido, y son el historial de precio por material.
 *
 * Solo crea tablas y agrega columnas: nada de lo que ya existe cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ordenes_compra')) {
            Schema::create('ordenes_compra', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('numero')->unique();               // OC-1, OC-2…
                $t->foreignId('proveedor_id')->nullable()->constrained('proveedores')->nullOnDelete();
                $t->string('proveedor_nombre', 120)->nullable();
                // por_aprobar | aprobada | parcial | recibida | cerrada | anulada
                $t->string('estado', 16)->default('aprobada');
                $t->date('fecha_entrega')->nullable();
                $t->unsignedSmallInteger('dias_credito')->nullable();   // 0 = de contado
                $t->decimal('total', 15, 2)->default(0);
                $t->text('notas')->nullable();
                $t->foreignId('creada_por')->nullable()->constrained('usuarios')->nullOnDelete();
                $t->foreignId('aprobada_por')->nullable()->constrained('usuarios')->nullOnDelete();
                $t->timestamp('aprobada_at')->nullable();
                $t->timestamp('enviada_at')->nullable();
                $t->foreignId('cerrada_por')->nullable()->constrained('usuarios')->nullOnDelete();
                $t->timestamp('cerrada_at')->nullable();
                $t->string('motivo_cierre', 200)->nullable();
                $t->timestamps();
                $t->index(['estado', 'fecha_entrega']);
            });
        }

        if (! Schema::hasTable('orden_compra_items')) {
            Schema::create('orden_compra_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('orden_compra_id')->constrained('ordenes_compra')->cascadeOnDelete();
                $t->foreignId('material_id')->nullable()->constrained('materiales')->nullOnDelete();
                $t->unsignedBigInteger('compra_id')->nullable();          // la solicitud de donde salió
                $t->string('descripcion', 150);
                $t->string('unidad', 30)->nullable();
                $t->decimal('cantidad', 14, 4);
                $t->decimal('precio', 14, 2)->default(0);                 // pactado, por unidad
                $t->decimal('cantidad_recibida', 14, 4)->default(0);
                $t->decimal('cantidad_facturada', 14, 4)->default(0);
                $t->decimal('precio_facturado', 14, 2)->nullable();       // el de la última factura
                $t->timestamps();
                $t->index('material_id');
            });
        }

        if (! Schema::hasTable('recepciones_compra')) {
            Schema::create('recepciones_compra', function (Blueprint $t) {
                $t->id();
                $t->foreignId('orden_compra_id')->constrained('ordenes_compra')->cascadeOnDelete();
                $t->date('fecha');
                $t->foreignId('cuenta_por_pagar_id')->nullable()->constrained('cuentas_por_pagar')->nullOnDelete();
                $t->json('fotos')->nullable();
                $t->text('notas')->nullable();
                $t->foreignId('recibida_por')->nullable()->constrained('usuarios')->nullOnDelete();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('recepcion_compra_items')) {
            Schema::create('recepcion_compra_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('recepcion_compra_id')->constrained('recepciones_compra')->cascadeOnDelete();
                $t->foreignId('orden_compra_item_id')->constrained('orden_compra_items')->cascadeOnDelete();
                $t->decimal('cantidad', 14, 4);
                $t->decimal('costo_unitario', 14, 2)->nullable();   // al que entró a las existencias
                $t->unsignedBigInteger('material_movimiento_id')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('factura_proveedor_items')) {
            Schema::create('factura_proveedor_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('cuenta_por_pagar_id')->constrained('cuentas_por_pagar')->cascadeOnDelete();
                $t->foreignId('orden_compra_item_id')->nullable()->constrained('orden_compra_items')->nullOnDelete();
                $t->foreignId('material_id')->nullable()->constrained('materiales')->nullOnDelete();
                $t->decimal('cantidad', 14, 4);
                $t->decimal('precio', 14, 2);
                $t->timestamps();
                $t->index(['material_id', 'created_at']);
            });
        }

        if (Schema::hasTable('cuentas_por_pagar') && ! Schema::hasColumn('cuentas_por_pagar', 'orden_compra_id')) {
            Schema::table('cuentas_por_pagar', function (Blueprint $t) {
                $t->unsignedBigInteger('orden_compra_id')->nullable()->after('proveedor_nombre');
                $t->index('orden_compra_id');
            });
        }

        if (Schema::hasTable('compras') && ! Schema::hasColumn('compras', 'orden_compra_id')) {
            Schema::table('compras', function (Blueprint $t) {
                $t->unsignedBigInteger('orden_compra_id')->nullable();
                $t->index('orden_compra_id');
            });
        }

        if (Schema::hasTable('proveedores') && ! Schema::hasColumn('proveedores', 'dias_credito')) {
            Schema::table('proveedores', function (Blueprint $t) {
                $t->unsignedSmallInteger('dias_credito')->nullable();
            });
        }

        if (Schema::hasTable('material_movimientos')) {
            Schema::table('material_movimientos', function (Blueprint $t) {
                if (! Schema::hasColumn('material_movimientos', 'recepcion_compra_id')) $t->unsignedBigInteger('recepcion_compra_id')->nullable();
                if (! Schema::hasColumn('material_movimientos', 'cuenta_por_pagar_id')) $t->unsignedBigInteger('cuenta_por_pagar_id')->nullable();
            });
        }

        if (Schema::hasTable('configuracion') && ! DB::table('configuracion')->where('clave', 'compras_tope_aprobacion')->exists()) {
            DB::table('configuracion')->insert(['clave' => 'compras_tope_aprobacion', 'valor' => '2000000']);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('configuracion')) DB::table('configuracion')->where('clave', 'compras_tope_aprobacion')->delete();
        foreach ([['material_movimientos', 'recepcion_compra_id'], ['material_movimientos', 'cuenta_por_pagar_id'],
                  ['proveedores', 'dias_credito'], ['compras', 'orden_compra_id'], ['cuentas_por_pagar', 'orden_compra_id']] as [$tabla, $col]) {
            if (Schema::hasTable($tabla) && Schema::hasColumn($tabla, $col)) {
                Schema::table($tabla, fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
        Schema::dropIfExists('factura_proveedor_items');
        Schema::dropIfExists('recepcion_compra_items');
        Schema::dropIfExists('recepciones_compra');
        Schema::dropIfExists('orden_compra_items');
        Schema::dropIfExists('ordenes_compra');
    }
};
