<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora de auditoría general (auditoría ERP 2026-12-21, Fase 1).
 *
 * Hasta hoy cada módulo llevaba su historial a su manera (el de la orden, la
 * bitácora de caja, la de permisos, la de finanzas) y lo demás no dejaba
 * rastro: un precio, un cliente o un pago cambiados no decían quién ni qué
 * tenían antes. Aquí queda cada creación, cambio y borrado de los registros
 * que importan, con los valores de antes y de después.
 *
 * Solo crea una tabla: no toca nada de lo que ya existe. La llenan los
 * modelos que usan `App\Models\Concerns\Auditable`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('auditoria')) {
            return;
        }

        Schema::create('auditoria', function (Blueprint $table) {
            $table->id();
            // Nombre corto del modelo ("Orden", "Pago") y su id.
            $table->string('modelo', 60);
            $table->unsignedBigInteger('registro_id');
            // creado | actualizado | eliminado
            $table->string('accion', 12);
            // { campo: [antes, después] } (al crear o borrar, el registro entero en un lado).
            $table->json('cambios')->nullable();
            // Sin llave foránea a propósito: la bitácora no debe frenar ni
            // perder filas si algún día se borra un usuario.
            $table->unsignedBigInteger('usuario_id')->nullable();
            $table->string('usuario_nombre', 120)->nullable();
            // web | cola | consola: de dónde vino el cambio.
            $table->string('origen', 12)->default('web');
            $table->string('ruta', 160)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['modelo', 'registro_id']);
            $table->index(['usuario_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auditoria');
    }
};
