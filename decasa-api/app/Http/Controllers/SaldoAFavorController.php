<?php

namespace App\Http\Controllers;

use App\Models\Orden;
use App\Models\OrdenMensaje;
use App\Models\Pago;
use App\Services\AvisoFacturacion;
use App\Services\NotificacionService;
use App\Services\TrasladoDeSaldo;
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
     * Órdenes con plata a favor que se pueden usar para pagar otra: las del
     * cliente, o las que se buscan (supervisor, de cualquier cliente).
     */
    private static function conSaldo()
    {
        $sql = Orden::sqlSaldoAFavor('ordenes');

        return Orden::query()
            ->with(['cliente:id,nombre', 'tienda:id,nombre'])
            // Esperando el precio del taller, el total todavía no es de verdad.
            ->whereNotIn('estado', [...Orden::ESTADOS_NO_COMERCIALES, 'pendiente_cotizacion'])
            ->whereRaw("{$sql} > 0.5")
            ->select('ordenes.*')
            ->selectRaw("{$sql} AS a_favor");
    }

    /**
     * GET /api/saldos-a-favor/para-usar?cliente_id=&q=
     *
     * Lo que se puede usar como anticipo en Nueva orden: el saldo del mismo
     * cliente (cualquiera que venda) y, buscando por nombre o número, el de
     * otra persona (solo supervisor).
     */
    public function paraUsar(Request $request)
    {
        $data = $request->validate([
            'cliente_id' => 'nullable|integer',
            'q'          => 'nullable|string|max:100',
        ]);
        $q       = trim((string) ($data['q'] ?? ''));
        $deOtros = $request->user()->puede('saldo_a_favor.aplicar');

        $query = self::conSaldo();
        if ($q !== '') {
            if (! $deOtros) {
                return response()->json(['message' => 'El saldo de otra persona lo usa un supervisor.'], 403);
            }
            OrdenController::buscarPorClienteONumero($query, $q);
        } elseif (! empty($data['cliente_id'])) {
            $query->where('cliente_id', $data['cliente_id']);
        } else {
            return response()->json(['ordenes' => [], 'de_otros' => $deOtros]);
        }

        return response()->json([
            'de_otros' => $deOtros,
            'ordenes'  => $query->orderByDesc('created_at')->limit(20)->get()->map(fn (Orden $o) => [
                'orden_id'   => $o->id,
                'referencia' => $o->referencia,
                'estado'     => $o->estado,
                'cliente_id' => $o->cliente_id,
                'cliente'    => $o->cliente?->nombre ?? $o->contacto_nombre,
                'tienda'     => $o->tienda?->nombre,
                'a_favor'    => (float) $o->saldoAFavor(),
            ])->values(),
        ]);
    }

    /**
     * Las órdenes que pueden recibir el saldo a favor: ventas vivas (ni
     * canceladas, ni cotizaciones, ni borradores) que todavía deben algo.
     * Pasarle más de lo que debe dejaría la plata a favor en la otra orden, así
     * que el tope de cada una es su saldo. Sin buscar, las del mismo cliente;
     * buscando, las de cualquiera (solo supervisor: la esposa, un familiar).
     */
    private static function ordenesQueReciben(Orden $origen, string $q = '')
    {
        if ($q === '' && ! $origen->cliente_id) return collect();

        $pagado = "(SELECT COALESCE(SUM(p.monto), 0) FROM pagos p WHERE p.orden_id = ordenes.id)";

        $query = Orden::query()
            ->with('cliente:id,nombre')
            ->where('id', '!=', $origen->id)
            ->whereNotIn('estado', [...Orden::ESTADOS_NO_COMERCIALES, 'cancelado'])
            ->whereRaw("ordenes.valor_total - {$pagado} > 0.5")
            ->select('ordenes.*')
            ->selectRaw("ordenes.valor_total - {$pagado} AS debe");
        $q !== ''
            ? OrdenController::buscarPorClienteONumero($query, $q)
            : $query->where('cliente_id', $origen->cliente_id);

        return $query->orderByDesc('created_at')->limit($q !== '' ? 20 : 50)->get();
    }

    /** ¿Puede pasar el saldo de esta orden? El supervisor; los demás, si la pueden cobrar. */
    private static function puedePasar($usuario, Orden $origen): bool
    {
        return $usuario->puede('saldo_a_favor.aplicar') || $usuario->puede('orden.cobrar', $origen);
    }

    /** GET /api/ordenes/{id}/saldo-a-favor/destinos?q= */
    public function destinos(Request $request, int $id)
    {
        $data   = $request->validate(['q' => 'nullable|string|max:100']);
        $origen = Orden::findOrFail($id);
        if (! self::puedePasar($request->user(), $origen)) {
            return response()->json(['message' => 'No tienes permiso para mover la plata de esta orden.'], 403);
        }
        $deOtros = $request->user()->puede('saldo_a_favor.aplicar');
        $q       = trim((string) ($data['q'] ?? ''));
        if ($q !== '' && ! $deOtros) {
            return response()->json(['message' => 'A la orden de otra persona lo pasa un supervisor.'], 403);
        }

        return response()->json([
            'a_favor'  => $origen->saldoAFavor(),
            'de_otros' => $deOtros,
            'ordenes'  => self::ordenesQueReciben($origen, $q)->map(fn (Orden $o) => [
                'id'          => $o->id,
                'referencia'  => $o->referencia,
                'estado'      => $o->estado,
                'cliente'     => $o->cliente?->nombre ?? $o->contacto_nombre,
                'mismo_cliente' => $origen->cliente_id && (int) $o->cliente_id === (int) $origen->cliente_id,
                'valor_total' => round((float) $o->valor_total),
                'debe'        => round((float) $o->debe, 2),
                'fecha'       => $o->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    /**
     * POST /api/ordenes/{id}/aplicar-saldo
     *
     * Pasa el saldo a favor de esta orden a otra, como abono (TrasladoDeSaldo).
     * Antes se hacía con "Devolver plata" en efectivo + un abono en la otra: la
     * caja bajaba una plata que nunca salió del cajón (#1275 → #1316, noviembre).
     */
    public function aplicar(Request $request, int $id)
    {
        $usuario = $request->user();
        $data = $request->validate([
            'destino_id' => 'required|integer',
            'monto'      => 'required|numeric|min:1',
            'motivo'     => 'nullable|string|max:500',
        ], [
            'destino_id.required' => 'Escoge la orden que recibe la plata.',
        ]);
        if (! self::puedePasar($usuario, Orden::findOrFail($id))) {
            return response()->json(['message' => 'No tienes permiso para mover la plata de esta orden.'], 403);
        }

        $motivo = trim((string) ($data['motivo'] ?? ''));
        $pagos  = DB::transaction(fn () => TrasladoDeSaldo::mover($id, (int) $data['destino_id'], (float) $data['monto'], $usuario, $motivo));
        TrasladoDeSaldo::contar($pagos, $usuario, $motivo);

        $destino = Orden::findOrFail($data['destino_id']);

        return response()->json([
            'message'       => "Listo: la plata quedó como abono en la orden {$destino->referencia}.",
            'saldo_a_favor' => Orden::findOrFail($id)->saldoAFavor(),
            'destino'       => ['id' => $destino->id, 'referencia' => $destino->referencia, 'debe' => $destino->saldoPendiente()],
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
