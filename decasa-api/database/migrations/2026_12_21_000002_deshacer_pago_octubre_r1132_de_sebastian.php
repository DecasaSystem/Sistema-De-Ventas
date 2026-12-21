<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deshace el pago de "octubre" que se le hizo a Sebastián el 21 de diciembre
 * por la R-1132 (pedido del usuario, 2026-12-21).
 *
 * Octubre de El Edén ya se había pagado el 3 de diciembre. La R-1132 (Flabio
 * con El Edén) se terminó de pagar el 12 de diciembre y Listas la sacó como
 * "octubre atrasado"; como se paga del más viejo al más nuevo, obligó a
 * pagarle a Sebastián ese "octubre" ($82.000) antes que noviembre. Desde este
 * cambio, un mes pagado no se reabre: lo de la R-1132 va dentro de su pago de
 * noviembre. El renglón vuelve a quedar listo para pagarse ahí.
 *
 * Solo si lo encuentra tal cual quedó ese día (pagado el 21 de diciembre, por
 * $82.000, sin anticipos descontados). Si ya lo deshicieron en la app o se
 * cambió, no hace nada. El renglón de $0 que se pagó con él no se toca.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('comisiones') || ! Schema::hasTable('ordenes')) return;

        $ordenId = DB::table('ordenes')->where('serie', 'R')->where('serie_numero', 1132)->value('id');
        $vendedorId = DB::table('usuarios')->where('nombre', 'Sebastian')->value('id');
        if (! $ordenId || ! $vendedorId) return;

        $fila = DB::table('comisiones')
            ->where('orden_id', $ordenId)->where('vendedor_id', $vendedorId)
            ->where('origen', 'abono_almacen')->where('mes_venta', '2026-10')
            ->where('estado', 'pagada')->where('monto_comision', 82000)
            ->whereBetween('fecha_pago', ['2026-12-21 00:00:00', '2026-12-21 23:59:59'])
            ->first();
        if (! $fila) return;

        if (Schema::hasTable('comision_anticipos')
            && DB::table('comision_anticipos')->where('comision_id', $fila->id)->exists()) {
            return; // se le descontó algo: mejor deshacerlo en la app, que lo devuelve
        }

        DB::transaction(function () use ($fila) {
            DB::table('comisiones')->where('id', $fila->id)->update([
                'estado'            => 'lista',
                'fecha_pago'        => null,
                'pagada_por'        => null,
                'forma_pago_pagada' => null,
                'updated_at'        => now(),
            ] + (Schema::hasColumn('comisiones', 'reglas_usadas') ? ['reglas_usadas' => null] : []));

            if (Schema::hasTable('comisiones_bitacora')) {
                DB::table('comisiones_bitacora')->insert([
                    'usuario_id' => null,
                    'accion'     => 'deshacer_pago',
                    'tienda_id'  => $fila->tienda_id,
                    'mes'        => $fila->mes_venta,
                    'detalle'    => json_encode([
                        'comision_id' => $fila->id, 'vendedor_id' => (int) $fila->vendedor_id, 'orden_id' => $fila->orden_id,
                        'monto' => (float) $fila->monto_comision, 'forma_pago' => $fila->forma_pago_pagada,
                        'fecha_pago' => $fila->fecha_pago,
                        'motivo' => 'R-1132: octubre ya estaba pagado; va en el pago de noviembre (migración, pedido del usuario 2026-12-21)',
                    ], JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        // No se vuelve a marcar pagado: se paga desde Listas con noviembre.
    }
};
