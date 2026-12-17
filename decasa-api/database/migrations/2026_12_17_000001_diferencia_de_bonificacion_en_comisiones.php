<?php

use App\Http\Controllers\ComisionController;
use App\Models\Orden;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deja abrir el renglón de la diferencia cuando una venta ya pagada sube.
 *
 * Desde el 2026-11-19 la regla es que, si la orden sube después de pagar su
 * bonificación, la diferencia va en un renglón aparte. Pero la tabla tenía una
 * llave única por (orden, vendedor) y lo rechazaba: la orden #4368 (Norte,
 * 2026-12-17) cambió un sofá por uno más caro, el cambio quedó guardado y la
 * pantalla dijo error 500. Las pruebas no lo veían: su tabla no tenía la llave.
 *
 * La llave no se quita —evita dos renglones iguales si algo corre a la vez—:
 * ahora lleva `complemento` (0 = el renglón de siempre; 1, 2… = diferencias).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('comisiones', 'complemento')) {
            Schema::table('comisiones', function (Blueprint $t) {
                $t->unsignedInteger('complemento')->default(0)->after('origen');
            });
        }

        // Primero la nueva: la llave foránea de orden_id necesita siempre un índice.
        if (! Schema::hasIndex('comisiones', 'comisiones_orden_vendedor_complemento_unique')) {
            Schema::table('comisiones', function (Blueprint $t) {
                $t->unique(['orden_id', 'vendedor_id', 'complemento'], 'comisiones_orden_vendedor_complemento_unique');
            });
        }
        if (Schema::hasIndex('comisiones', 'comisiones_orden_id_vendedor_id_unique')) {
            Schema::table('comisiones', function (Blueprint $t) {
                $t->dropUnique('comisiones_orden_id_vendedor_id_unique');
            });
        }

        // La #4368 se quedó sin su diferencia. El recálculo de la mañana no la
        // ve (solo mira órdenes con algo sin pagar), así que se pone al día aquí.
        // Si ya la tiene, no hace nada.
        $id = DB::table('ordenes')->where('id', 933)->where('numero_orden', 4368)->value('id');
        if ($id && $orden = Orden::find($id)) {
            try {
                ComisionController::sincronizarValorOrden($orden);
            } catch (\Throwable $e) {
                // No puede dejar a medias las demás migraciones.
                report($e);
            }
        }
    }

    public function down(): void
    {
        // Solo hacia adelante: con diferencias abiertas la llave vieja no cabe.
    }
};
