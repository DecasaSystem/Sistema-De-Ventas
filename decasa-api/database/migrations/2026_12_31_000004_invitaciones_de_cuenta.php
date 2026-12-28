<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Invitar a alguien a entrar con su correo de verdad (usuario, 2026-12-26).
 * Solo agrega: la persona sigue siendo la misma fila y no se le mueve nada.
 * `correo_confirmado_at` = abrió algo que llegó a ese correo, o entró con esa
 * cuenta de Google. Vacío en las cuentas de antes: muchas son correos inventados.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('usuarios') && ! Schema::hasColumn('usuarios', 'correo_confirmado_at')) {
            Schema::table('usuarios', fn (Blueprint $t) => $t->timestamp('correo_confirmado_at')->nullable());
            if (Schema::hasColumn('usuarios', 'google_id')) {
                DB::table('usuarios')->whereNotNull('google_id')->update(['correo_confirmado_at' => now()]);
            }
        }

        if (! Schema::hasTable('invitaciones_cuenta')) {
            Schema::create('invitaciones_cuenta', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('usuario_id')->index();
                $t->string('correo', 200);
                $t->char('huella', 64)->unique(); // el enlace no se guarda, solo su huella
                $t->unsignedBigInteger('invitado_por_id')->nullable();
                $t->timestamp('vence_at')->nullable();
                $t->timestamp('aceptada_at')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('invitaciones_cuenta');
        if (Schema::hasColumn('usuarios', 'correo_confirmado_at')) {
            Schema::table('usuarios', fn (Blueprint $t) => $t->dropColumn('correo_confirmado_at'));
        }
    }
};
