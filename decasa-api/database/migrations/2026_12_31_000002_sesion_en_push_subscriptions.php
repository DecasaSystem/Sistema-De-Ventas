<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * De qué sesión es cada aparato que recibe avisos (auditoría de seguridad, S7).
 *
 * Al cerrar la sesión de un celular perdido le seguían llegando los avisos: el
 * servidor no sabía cuál era. Solo agrega la columna; lo que ya hay queda en
 * null y se llena solo la próxima vez que se abra la app en ese aparato. Sin
 * llave foránea: las sesiones se borran a diario y aquí no estorba.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('push_subscriptions') || Schema::hasColumn('push_subscriptions', 'sesion_id')) return;

        Schema::table('push_subscriptions', function (Blueprint $t) {
            $t->unsignedBigInteger('sesion_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('push_subscriptions') || ! Schema::hasColumn('push_subscriptions', 'sesion_id')) return;

        Schema::table('push_subscriptions', function (Blueprint $t) {
            $t->dropIndex(['sesion_id']);
            $t->dropColumn('sesion_id');
        });
    }
};
