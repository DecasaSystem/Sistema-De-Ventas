<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El mismo abono no se guarda dos veces (auditoría de seguridad, 2026-12-26).
 *
 * La pantalla manda una clave por cada formulario que se llena. Si la señal se
 * cae después de guardar, la persona vuelve a tocar "Registrar pago": con la
 * misma clave, el servidor contesta el pago que ya quedó. Lo mismo que hacen
 * las órdenes (2026_10_04) y el chat (2026_11_26). Solo agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('pagos', 'clave_envio')) return;

        Schema::table('pagos', fn (Blueprint $t) => $t->string('clave_envio', 64)->nullable()->unique());
    }

    public function down(): void
    {
        if (! Schema::hasColumn('pagos', 'clave_envio')) return;

        Schema::table('pagos', function (Blueprint $t) {
            $t->dropUnique(['clave_envio']);
            $t->dropColumn('clave_envio');
        });
    }
};
