<?php

namespace App\Http\Controllers;

use App\Models\Orden;
use App\Models\OrdenMensaje;
use App\Models\Pago;
use App\Services\AvisoFacturacion;
use App\Services\NotificacionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * La plata que el cliente tiene pagada de más (usuario, 2026-11-17).
 *
 * Varios caminos dejan plata a favor: cancelar una orden con anticipo,
 * quitar un producto (Devoluciones, Producción), cambiar por uno más barato,
 * cancelar lo que faltaba. Hasta ahora no había dónde registrar que se le
 * devolvió: si se le pagaba por fuera, la caja no cuadraba y la orden seguía
 * diciendo "a favor" para siempre.
 *
 * Decisión del usuario: lo hace un supervisor, por máximo el saldo a favor, y
 * queda como pago negativo `tipo = reembolso` con su medio, igual que el
 * reembolso de una garantía (en efectivo baja la caja de la tienda; por
 * transferencia no). Y una lista de las órdenes con saldo a favor.
 */
class SaldoAFavorController extends Controller
{
    /** Ven la lista quien maneja la plata: supervisores, facturación y quien tiene Reportes. */
    private function puedeVer($u): bool
    {
        return $u && ($u->veReportes() || (bool) ($u->facturacion ?? false));
    }

    /**
     * GET /api/saldos-a-favor?tienda_id=
     * Las órdenes con plata del cliente por devolver, la más vieja primero.
     */
    public function index(Request $request)
    {
        if (! $this->puedeVer($request->user())) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $sql = Orden::sqlSaldoAFavor('ordenes');

        $ordenes = Orden::query()
            ->with(['cliente:id,nombre', 'tienda:id,nombre', 'vendedor:id,nombre'])
            ->whereNotIn('estado', Orden::ESTADOS_NO_COMERCIALES)
            ->whereRaw("{$sql} > 0.5")
            ->when($request->integer('tienda_id'), fn ($q, $t) => $q->where('tienda_id', $t))
            ->select('ordenes.*')
            ->selectRaw("{$sql} AS a_favor")
            ->orderBy('updated_at')
            ->limit(300)
            ->get();

        return response()->json($ordenes->map(fn (Orden $o) => [
            'id'         => $o->id,
            'referencia' => $o->referencia,
            'estado'     => $o->estado,
            'cliente'    => $o->cliente?->nombre,
            'tienda'     => $o->tienda?->nombre,
            'vendedor'   => $o->vendedor?->nombre,
            'a_favor'    => round((float) $o->a_favor),
            'desde'      => $o->updated_at?->toIso8601String(),
        ])->values());
    }

    /**
     * Las órdenes del mismo cliente que pueden recibir el saldo a favor:
     * ventas vivas (ni canceladas, ni cotizaciones, ni borradores) que todavía
     * deben algo. Pasarle más de lo que debe dejaría la plata a favor en la
     * otra orden, así que el tope de cada una es su saldo.
     */
    private static function ordenesQueReciben(Orden $origen)
    {
        if (! $origen->cliente_id) return collect();

        $pagado = "(SELECT COALESCE(SUM(p.monto), 0) FROM pagos p WHERE p.orden_id = ordenes.id)";

        return Orden::query()
            ->where('cliente_id', $origen->cliente_id)
            ->where('id', '!=', $origen->id)
            ->whereNotIn('estado', [...Orden::ESTADOS_NO_COMERCIALES, 'cancelado'])
            ->whereRaw("ordenes.valor_total - {$pagado} > 0.5")
            ->select('ordenes.*')
            ->selectRaw("ordenes.valor_total - {$pagado} AS debe")
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();
    }

    /** GET /api/ordenes/{id}/saldo-a-favor/destinos */
    public function destinos(Request $request, int $id)
    {
        if (! $request->user()->puede('saldo_a_favor.aplicar')) {
            return response()->json(['message' => 'Pasar el saldo a otra orden lo hace un supervisor.'], 403);
        }
        $origen = Orden::findOrFail($id);

        return response()->json([
            'a_favor' => round($origen->saldoAFavor()),
            'ordenes' => self::ordenesQueReciben($origen)->map(fn (Orden $o) => [
                'id'          => $o->id,
                'referencia'  => $o->referencia,
                'estado'      => $o->estado,
                'valor_total' => round((float) $o->valor_total),
                'debe'        => round((float) $o->debe),
                'fecha'       => $o->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    /**
     * POST /api/ordenes/{id}/aplicar-saldo
     *
     * Pasa el saldo a favor de esta orden a otra del mismo cliente (usuario,
     * 2026-12-22: "solo a órdenes del mismo cliente"). Antes se hacía con
     * "Devolver plata" en efectivo + un abono en la otra: la caja bajaba una
     * plata que nunca salió del cajón (#1275 → #1316, noviembre).
     *
     * Son dos pagos `tipo = traslado_saldo` enlazados por la referencia: uno
     * negativo aquí y uno positivo allá, los dos sin medio de pago. Así:
     *  - no entran a ninguna caja (la caja solo cuenta efectivo);
     *  - no hacen perder el descuento por efectivo de la otra orden ni pagan
     *    franquicia (no son tarjeta);
     *  - lo cobrado de la empresa ese día no cambia (uno resta, otro suma);
     *  - la otra orden cuenta el abono para su 50 % como cualquier pago.
     */
    public function aplicar(Request $request, int $id)
    {
        $usuario = $request->user();
        if (! $usuario->puede('saldo_a_favor.aplicar')) {
            return response()->json(['message' => 'Pasar el saldo a otra orden lo hace un supervisor.'], 403);
        }

        $data = $request->validate([
            'destino_id' => 'required|integer',
            'monto'      => 'required|numeric|min:1',
            'motivo'     => 'nullable|string|max:500',
        ], [
            'destino_id.required' => 'Escoge la orden que recibe la plata.',
        ]);
        if ((int) $data['destino_id'] === $id) {
            return response()->json(['message' => 'Escoge otra orden.'], 422);
        }

        [$origen, $destino] = DB::transaction(function () use ($id, $data, $usuario) {
            // Se bloquean en el mismo orden siempre (el id menor primero): dos
            // traspasos cruzados al tiempo no se quedan esperándose.
            $ids = [$id, (int) $data['destino_id']];
            sort($ids);
            $bloqueadas = Orden::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $origen  = $bloqueadas->get($id) ?? abort(404);
            $destino = $bloqueadas->get((int) $data['destino_id'])
                ?? abort(response()->json(['message' => 'No se encontró la orden que recibe la plata.'], 422));

            if (! $origen->cliente_id || (int) $origen->cliente_id !== (int) $destino->cliente_id) {
                abort(response()->json(['message' => 'El saldo a favor solo se pasa a otra orden del mismo cliente.'], 422));
            }
            if ($destino->estado === 'cancelado' || in_array($destino->estado, Orden::ESTADOS_NO_COMERCIALES, true)) {
                abort(response()->json(['message' => 'La orden que recibe tiene que ser una venta que siga viva.'], 422));
            }

            $monto = round((float) $data['monto'], 2);
            $favor = $origen->saldoAFavor();
            if ($favor <= 0.5) {
                abort(response()->json(['message' => 'Esta orden no tiene plata a favor del cliente.'], 422));
            }
            if ($monto > $favor + 0.01) {
                abort(response()->json([
                    'message' => 'Solo se puede pasar lo que tiene a favor: $' . number_format($favor, 0, ',', '.') . '.',
                ], 422));
            }
            $debe = $destino->saldoPendiente();
            if ($monto > $debe + 0.01) {
                abort(response()->json([
                    'message' => "La orden {$destino->referencia} solo debe $" . number_format(max(0, $debe), 0, ',', '.')
                        . ': pasarle más dejaría la plata a favor allá.',
                ], 422));
            }

            $motivo = trim((string) ($data['motivo'] ?? ''));
            $nota   = "Saldo a favor pasado de {$origen->referencia} a {$destino->referencia}"
                    . ($motivo !== '' ? ": {$motivo}" : '') . " — lo registró {$usuario->nombre}";

            foreach ([[$origen, -$monto, "A {$destino->referencia}"], [$destino, $monto, "Desde {$origen->referencia}"]] as [$orden, $valor, $ref]) {
                Pago::create([
                    'orden_id'    => $orden->id,
                    'vendedor_id' => $usuario->id,
                    'tienda_id'   => $orden->tienda_id,
                    'tipo'        => 'traslado_saldo',
                    'monto'       => $valor,
                    'metodo'      => null,
                    'referencia'  => $ref,
                    'notas'       => $nota,
                ]);
            }

            $pesos = '$' . number_format($monto, 0, ',', '.');
            OrdenMensaje::delSistema([
                'orden_id'   => $origen->id,
                'usuario_id' => $usuario->id,
                'mensaje'    => "↪️ Se pasaron {$pesos} de lo que el cliente tenía a favor a la orden {$destino->referencia}."
                              . ($motivo !== '' ? " Motivo: {$motivo}" : ''),
            ]);
            OrdenMensaje::delSistema([
                'orden_id'   => $destino->id,
                'usuario_id' => $usuario->id,
                'mensaje'    => "↩️ Entraron {$pesos} que el cliente tenía a favor en la orden {$origen->referencia}."
                              . ($motivo !== '' ? " Motivo: {$motivo}" : ''),
            ]);

            return [$origen, $destino];
        });

        // La comisión mira lo pagado: la otra orden puede llegar ahora a la
        // mitad. Como en PagoController::store, si falla va al log (el
        // traspaso ya quedó).
        foreach ([$origen, $destino] as $o) {
            try {
                ComisionController::sincronizarValorOrden($o->fresh());
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $destino->loadMissing('cliente:id,nombre');
        $avisados = [];
        foreach ([$origen->vendedor_id, $destino->vendedor_id] as $vid) {
            if (! $vid || (int) $vid === (int) $usuario->id || in_array((int) $vid, $avisados, true)) continue;
            $avisados[] = (int) $vid;
            NotificacionService::crear(
                'orden_editada',
                'Saldo a favor pasado a otra orden',
                ($destino->cliente?->nombre ?? 'El cliente') . ": {$usuario->nombre} pasó $"
                    . number_format((float) $data['monto'], 0, ',', '.')
                    . " de la orden {$origen->referencia} a la {$destino->referencia}.",
                ['orden_id' => $destino->id],
                $vid,
            );
        }

        return response()->json([
            'message'       => "Listo: la plata quedó como abono en la orden {$destino->referencia}.",
            'saldo_a_favor' => $origen->fresh()->saldoAFavor(),
            'destino'       => ['id' => $destino->id, 'referencia' => $destino->referencia, 'debe' => $destino->fresh()->saldoPendiente()],
        ]);
    }

    /** POST /api/ordenes/{id}/devolver-plata */
    public function devolver(Request $request, int $id)
    {
        $usuario = $request->user();
        if (! $usuario->puede('saldo_a_favor.devolver')) {
            return response()->json(['message' => 'Devolverle la plata al cliente lo registra un supervisor.'], 403);
        }

        $data = $request->validate([
            'monto'      => 'required|numeric|min:1',
            'metodo'     => 'required|in:efectivo,transferencia,otro',
            'referencia' => 'nullable|string|max:100',
            'motivo'     => 'required|string|min:3|max:500',
            // De qué caja salió el efectivo (sin el dato, la de la tienda de la orden).
            'caja_tienda_id' => 'nullable|integer|exists:tiendas,id',
        ], [
            'metodo.required' => 'Escoge cómo se le devolvió la plata.',
            'motivo.required' => 'Escribe por qué se le devuelve.',
        ]);

        $orden = DB::transaction(function () use ($id, $data, $usuario) {
            $orden = Orden::lockForUpdate()->findOrFail($id);
            $favor = $orden->saldoAFavor();

            if ($favor <= 0.5) {
                abort(response()->json(['message' => 'Esta orden no tiene plata a favor del cliente.'], 422));
            }
            if ((float) $data['monto'] > $favor + 0.01) {
                abort(response()->json([
                    'message' => 'Solo se le puede devolver lo que tiene a favor: $' . number_format($favor, 0, ',', '.') . '.',
                ], 422));
            }

            Pago::create([
                'orden_id'    => $orden->id,
                ...Pago::salidaDeCaja($orden, $usuario, isset($data['caja_tienda_id']) ? (int) $data['caja_tienda_id'] : null),
                'tipo'        => 'reembolso',
                'monto'       => -round((float) $data['monto'], 2),
                'metodo'      => $data['metodo'],
                'referencia'  => $data['referencia'] ?? null,
                'notas'       => "Devolución del saldo a favor: {$data['motivo']} — lo registró {$usuario->nombre}",
            ]);

            OrdenMensaje::delSistema([
                'orden_id'   => $orden->id,
                'usuario_id' => $usuario->id,
                'mensaje'    => '💸 Se le devolvieron $' . number_format((float) $data['monto'], 0, ',', '.')
                              . " al cliente ({$data['metodo']}) de lo que tenía a favor. Motivo: {$data['motivo']}",
            ]);

            return $orden;
        });

        $orden = $orden->fresh(['cliente:id,nombre']);
        AvisoFacturacion::reembolso($orden, (float) $data['monto'], $usuario, 'Saldo a favor');
        if ($orden->vendedor_id && (int) $orden->vendedor_id !== (int) $usuario->id) {
            NotificacionService::crear(
                'orden_editada',
                'Se le devolvió plata a un cliente',
                "Orden {$orden->referencia} — " . ($orden->cliente?->nombre ?? 'cliente') . ': '
                    . "{$usuario->nombre} le devolvió $" . number_format((float) $data['monto'], 0, ',', '.') . ' de lo que tenía a favor.',
                ['orden_id' => $orden->id],
                $orden->vendedor_id,
            );
        }

        return response()->json([
            'message'       => 'Listo: quedó el reembolso en los pagos de la orden'
                . ($data['metodo'] === 'efectivo' ? ' y salió de la caja de la tienda.' : '.'),
            'saldo_a_favor' => $orden->saldoAFavor(),
            'total_pagado'  => $orden->totalPagado(),
        ]);
    }
}
