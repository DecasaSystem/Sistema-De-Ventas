<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Código de una app además de la contraseña (auditoría de seguridad, S7;
 * usuario, 2026-12-26). Solo agrega: nadie lo tiene activado al subir y nadie
 * queda por fuera (ver App\Services\SegundoPaso). Sin llave foránea en la tabla
 * nueva: se limpia sola y no debe frenar que se borre un trabajador.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('usuarios') && ! Schema::hasColumn('usuarios', 'dos_pasos_desde')) {
            Schema::table('usuarios', function (Blueprint $t) {
                $t->text('dos_pasos_secreto')->nullable();          // cifrado con APP_KEY
                $t->text('dos_pasos_codigos')->nullable();          // los de respaldo, solo su huella
                $t->unsignedBigInteger('dos_pasos_ultimo')->nullable(); // un código no sirve dos veces
                $t->timestamp('dos_pasos_plazo')->nullable();       // hasta cuándo lo puede dejar para después
                $t->timestamp('dos_pasos_desde')->nullable();       // con fecha = activado
            });
        }

        if (! Schema::hasTable('aparatos_confiables')) {
            Schema::create('aparatos_confiables', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('usuario_id')->index();
                $t->char('huella', 64)->unique();
                $t->string('nombre', 150)->nullable();
                $t->timestamp('vence_at')->nullable()->index();
                $t->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('aparatos_confiables');
        if (Schema::hasColumn('usuarios', 'dos_pasos_desde')) {
            Schema::table('usuarios', fn (Blueprint $t) => $t->dropColumn(
                ['dos_pasos_secreto', 'dos_pasos_codigos', 'dos_pasos_ultimo', 'dos_pasos_plazo', 'dos_pasos_desde']));
        }
    }
};
