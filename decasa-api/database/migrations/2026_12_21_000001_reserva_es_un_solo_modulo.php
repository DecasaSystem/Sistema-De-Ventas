<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La Reserva de Fábrica tenía dos módulos para la misma pantalla: "Reserva"
 * (lo que veía el supervisor) y "Fábrica" (lo que veían los demás). Usuario,
 * 2026-12-21: "se supone que los módulos tienen los mismos nombres para todos
 * los roles". Desde ahora la app usa solo la clave `reserva`.
 *
 * Aquí se junta la fila `fabrica` con la de `reserva` y se quita la de
 * `fabrica`, para que Gestión → Módulos no muestre un módulo que ya no hace nada:
 *  - si alguna de las dos estaba prendida, `reserva` queda prendida (nadie
 *    deja de ver la pantalla que ya veía);
 *  - el nombre y el icono de `reserva` se respetan si la empresa los cambió;
 *    si `reserva` no existía, la fila `fabrica` pasa a ser la de la Reserva.
 *
 * No toca permisos (`acceso_reserva` sigue igual). Una app vieja abierta que
 * todavía pide `fabrica` no encuentra la fila y la cuenta como prendida, con
 * el nombre de repuesto: al recargar ya dice Reserva.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('modulos')) return;

        $fabrica = DB::table('modulos')->where('clave', 'fabrica')->first();
        if (! $fabrica) return;

        // Si alguien llegó a colgarle cosas (solo pasa con módulos copiados),
        // no se borra nada: se deja como estaba para no perderlas.
        if (Schema::hasTable('modulo_items') && DB::table('modulo_items')->where('modulo_id', $fabrica->id)->exists()) {
            return;
        }

        $ahora   = now();
        $reserva = DB::table('modulos')->where('clave', 'reserva')->first();

        if (! $reserva) {
            DB::table('modulos')->where('id', $fabrica->id)->update([
                'clave'      => 'reserva',
                'nombre'     => $fabrica->nombre === 'Fábrica' ? 'Reserva' : $fabrica->nombre,
                'icono'      => $fabrica->icono === 'BuildingOffice2Icon' ? 'CubeIcon' : $fabrica->icono,
                'updated_at' => $ahora,
            ]);
            return;
        }

        if ($fabrica->visible && ! $reserva->visible) {
            DB::table('modulos')->where('id', $reserva->id)->update(['visible' => true, 'updated_at' => $ahora]);
        }

        DB::table('modulos')->where('id', $fabrica->id)->delete();
    }

    public function down(): void
    {
        // La fila `fabrica` ya no la usa ninguna pantalla: no se vuelve a crear.
    }
};
