<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conciliación bancaria (usuario, 2026-12-22): "subir el extracto y cruzar".
 *
 * - `cuentas_bancarias`: las cuentas que recibe la empresa. Arranca vacía: el
 *   usuario no sabe todavía cuáles son ("un apartado donde se puedan
 *   seleccionar cuando sepa o por si cambian"). Cada una recuerda cómo vienen
 *   las columnas de su extracto (`columnas`).
 * - `pagos.cuenta_bancaria_id`: a qué cuenta entró una transferencia o un pago
 *   con tarjeta. Se pone solo si hay una sola cuenta que recibe ese medio, se
 *   escoge al pagar si hay varias y lo corrige la conciliación.
 * - `extractos_bancarios` y `extracto_lineas`: lo que se subió y cada entrada
 *   de plata, cruzada con su pago.
 *
 * Solo crea y agrega: no toca ningún pago ni ninguna cifra.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cuentas_bancarias')) {
            Schema::create('cuentas_bancarias', function (Blueprint $t) {
                $t->id();
                $t->string('nombre', 120);
                // banco | datafono | billetera | otro
                $t->string('tipo', 20)->default('banco');
                $t->string('ultimos_digitos', 8)->nullable();
                $t->boolean('recibe_transferencias')->default(true);
                $t->boolean('recibe_tarjeta')->default(false);
                $t->json('columnas')->nullable();
                $t->boolean('activa')->default(true);
                $t->text('notas')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasColumn('pagos', 'cuenta_bancaria_id')) {
            Schema::table('pagos', function (Blueprint $t) {
                $t->unsignedBigInteger('cuenta_bancaria_id')->nullable()->index();
            });
        }

        if (! Schema::hasTable('extractos_bancarios')) {
            Schema::create('extractos_bancarios', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('cuenta_bancaria_id')->index();
                $t->string('archivo', 200)->nullable();
                $t->date('desde')->nullable();
                $t->date('hasta')->nullable();
                $t->unsignedInteger('lineas')->default(0);
                $t->unsignedInteger('repetidas')->default(0);
                $t->unsignedBigInteger('subido_por_id')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('extracto_lineas')) {
            Schema::create('extracto_lineas', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('extracto_id')->index();
                $t->unsignedBigInteger('cuenta_bancaria_id')->index();
                $t->date('fecha');
                $t->string('descripcion', 300)->nullable();
                $t->string('referencia', 120)->nullable();
                $t->decimal('valor', 15, 2);
                // sin_pago | sugerida | conciliada | ignorada
                $t->string('estado', 20)->default('sin_pago')->index();
                $t->unsignedBigInteger('pago_id')->nullable()->index();
                $t->boolean('automatica')->default(false);
                $t->text('nota')->nullable();
                $t->unsignedBigInteger('conciliada_por_id')->nullable();
                $t->timestamp('conciliada_at')->nullable();
                // Para no meter dos veces la misma entrada si se sube un extracto
                // que se cruza con otro (fecha|valor|descripción|n-ésima igual).
                $t->string('huella', 64);
                $t->timestamps();
                $t->unique(['cuenta_bancaria_id', 'huella']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('extracto_lineas');
        Schema::dropIfExists('extractos_bancarios');
        if (Schema::hasColumn('pagos', 'cuenta_bancaria_id')) {
            Schema::table('pagos', fn (Blueprint $t) => $t->dropColumn('cuenta_bancaria_id'));
        }
        Schema::dropIfExists('cuentas_bancarias');
    }
};
