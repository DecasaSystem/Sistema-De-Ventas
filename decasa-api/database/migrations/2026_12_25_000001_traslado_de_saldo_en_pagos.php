<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Aplicar el saldo a favor de una orden a otra del mismo cliente (usuario,
 * 2026-12-22). Antes se usaba "Devolver plata" en efectivo y la caja bajaba
 * una plata que nunca salió del cajón (caso #1275 → #1316).
 *
 * El traspaso son dos pagos `tipo = traslado_saldo` enlazados: uno negativo en
 * la orden que tenía la plata y uno positivo en la que la recibe, los dos sin
 * medio de pago (no entran a ninguna caja ni hacen perder el descuento por
 * efectivo). Solo agrega el valor al enum; la lista sale de la tabla real, como
 * en la migración de garantías.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') return;

        $col = DB::selectOne("SHOW COLUMNS FROM pagos LIKE 'tipo'");
        if ($col && preg_match_all("/'([^']*)'/", $col->Type, $m) && ! in_array('traslado_saldo', $m[1], true)) {
            $valores = implode(',', array_map(fn ($v) => "'" . $v . "'", [...$m[1], 'traslado_saldo']));
            DB::statement("ALTER TABLE pagos MODIFY COLUMN tipo ENUM({$valores}) NOT NULL");
        }
    }

    public function down(): void
    {
        // Solo hacia adelante: quitar el valor rompería los traspasos ya hechos.
    }
};
