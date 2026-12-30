<?php

namespace App\Services;

use App\Http\Controllers\ComisionController;
use App\Models\Orden;
use App\Models\OrdenMensaje;
use App\Models\Pago;
use App\Models\Usuario;

/**
 * Pasar la plata que un cliente tiene a favor en una orden a otra orden, como
 * abono. La única puerta: la usan "Abonar a otra orden" (SaldoAFavorController)
 * y Nueva orden cuando el saldo hace parte del anticipo (OrdenController::store).
 *
 * Son dos pagos `tipo = traslado_saldo` sin medio de pago, uno negativo donde
 * estaba la plata y uno positivo donde entra. Así:
 *  - no entran a ninguna caja (la caja solo cuenta efectivo);
 *  - no hacen perder el descuento por efectivo ni pagan franquicia;
 *  - lo cobrado de la empresa ese día no cambia (uno resta, otro suma);
 *  - la orden que recibe cuenta el abono para su 50 % como cualquier pago.
 *
 * Quién (usuario, 2026-12-30): el vendedor, el del mismo cliente; el de otra
 * persona ("si la esposa compró, podría abonar ese dinero a esa orden") lo
 * hace un supervisor. Antes todo era solo de supervisor y del mismo cliente.
 */
class TrasladoDeSaldo
{
    /** ¿Esta persona puede usar esa plata en una orden de ese cliente? */
    public static function puede(Usuario $u, Orden $origen, ?int $clienteDestino): bool
    {
        return $u->puede('saldo_a_favor.aplicar')
            || ($origen->cliente_id && (int) $origen->cliente_id === (int) $clienteDestino);
    }

    /**
     * Mueve la plata. Va dentro de una transacción de quien llama; las dos
     * órdenes quedan bloqueadas para que dos personas no usen el mismo saldo.
     *
     * Los errores van con abort(422, texto) y no con una respuesta armada:
     * OrdenDelAnexo (la orden que se crea sola al firmar) lee ese texto para
     * decirle al vendedor qué pasó.
     *
     * @return Pago[] el que sale y el que entra
     */
    public static function mover(int $origenId, int $destinoId, float $monto, Usuario $quien, string $motivo = ''): array
    {
        abort_if($origenId === $destinoId, 422, 'Escoge otra orden.');

        // Siempre en el mismo orden (el id menor primero): dos traspasos
        // cruzados al tiempo no se quedan esperándose.
        $ordenes = Orden::whereIn('id', [$origenId, $destinoId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $origen  = $ordenes->get($origenId) ?? abort(422, 'Ya no existe la orden que tenía el saldo a favor.');
        $destino = $ordenes->get($destinoId) ?? abort(422, 'No se encontró la orden que recibe la plata.');

        abort_unless(self::puede($quien, $origen, $destino->cliente_id), 403,
            'Ese saldo es de otra persona: lo pasa un supervisor.');
        abort_if(in_array($origen->estado, Orden::ESTADOS_NO_COMERCIALES, true), 422,
            'Ese saldo no es de una venta.');
        abort_if($destino->estado === 'cancelado' || in_array($destino->estado, Orden::ESTADOS_NO_COMERCIALES, true), 422,
            'La orden que recibe tiene que ser una venta que siga viva.');

        $monto = round($monto, 2);
        $favor = $origen->saldoAFavor();
        abort_if($favor <= 0.5, 422, "La orden {$origen->referencia} ya no tiene plata a favor del cliente.");
        abort_if($monto > $favor + 0.01, 422,
            "La orden {$origen->referencia} solo tiene a favor " . self::pesos($favor) . '.');

        $debe = $destino->saldoPendiente();
        abort_if($monto > $debe + 0.01, 422, "La orden {$destino->referencia} solo debe " . self::pesos(max(0, $debe))
            . ': pasarle más dejaría la plata a favor allá.');

        $pagos = [];
        foreach ([[$origen, -$monto], [$destino, $monto]] as [$orden, $valor]) {
            $pagos[] = Pago::create([
                'orden_id'    => $orden->id,
                'vendedor_id' => $quien->id,
                'tienda_id'   => $orden->tienda_id,
                'tipo'        => 'traslado_saldo',
                'monto'       => $valor,
                'metodo'      => null,
                ...self::texto($valor, $origen, $destino, $quien, $motivo),
            ]);
        }

        return $pagos;
    }

    /**
     * Lo que sigue después de moverla, con la transacción ya cerrada: dejarlo
     * dicho en las dos órdenes, poner al día la bonificación (la que recibe
     * puede llegar ahora a la mitad) y avisar a los vendedores. Nada de esto
     * puede tumbar el traspaso, que ya quedó.
     *
     * Al crear una orden el número se le pone después de guardar los pagos: por
     * eso aquí se vuelven a escribir las referencias, ya con el número de verdad.
     *
     * @param Pago[] $pagos lo que devolvió mover()
     */
    public static function contar(array $pagos, Usuario $quien, string $motivo = ''): void
    {
        try {
            [$sale, $entra] = $pagos;
            $origen  = Orden::with('cliente:id,nombre')->findOrFail($sale->orden_id);
            $destino = Orden::with('cliente:id,nombre')->findOrFail($entra->orden_id);
            foreach ($pagos as $p) {
                $p->fill(self::texto((float) $p->monto, $origen, $destino, $quien, $motivo));
                if ($p->isDirty()) $p->save();
            }

            $pesos   = self::pesos((float) $entra->monto);
            $porque  = $motivo !== '' ? " Motivo: {$motivo}" : '';
            $deOtro  = (int) $origen->cliente_id !== (int) $destino->cliente_id;
            $deQuien = $deOtro ? ($origen->cliente?->nombre ?? 'otro cliente') : 'el cliente';
            OrdenMensaje::delSistema([
                'orden_id' => $origen->id, 'usuario_id' => $quien->id,
                'mensaje'  => "↪️ Se pasaron {$pesos} de lo que el cliente tenía a favor a la orden {$destino->referencia}"
                            . ($deOtro ? ' de ' . ($destino->cliente?->nombre ?? 'otro cliente') : '') . ".{$porque}",
            ]);
            OrdenMensaje::delSistema([
                'orden_id' => $destino->id, 'usuario_id' => $quien->id,
                'mensaje'  => "↩️ Entraron {$pesos} que {$deQuien} tenía a favor en la orden {$origen->referencia}.{$porque}",
            ]);
        } catch (\Throwable $e) {
            report($e);
            return;
        }

        foreach ([$origen, $destino] as $o) {
            try {
                ComisionController::sincronizarValorOrden($o->fresh());
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $avisados = [(int) $quien->id];
        foreach ([$origen->vendedor_id, $destino->vendedor_id] as $vid) {
            if (! $vid || in_array((int) $vid, $avisados, true)) continue;
            $avisados[] = (int) $vid;
            try {
                NotificacionService::crear(
                    'orden_editada',
                    'Saldo a favor pasado a otra orden',
                    ($origen->cliente?->nombre ?? 'El cliente') . ": {$quien->nombre} pasó {$pesos}"
                        . " de la orden {$origen->referencia} a la {$destino->referencia}"
                        . ($deOtro ? ' de ' . ($destino->cliente?->nombre ?? 'otro cliente') : '') . '.',
                    ['orden_id' => $destino->id],
                    $vid,
                );
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Se va a borrar una orden que había recibido saldo de otra: la plata
     * vuelve a donde estaba. Si solo se borraran los pagos de esta, la otra
     * seguiría con el "se pasaron $…" y el cliente perdería su saldo a favor.
     *
     * @return int[] las órdenes a las que volvió plata
     */
    public static function devolverLoRecibido(Orden $orden, Usuario $quien, string $referencia): array
    {
        $volvio = [];
        $recibidos = Pago::where('orden_id', $orden->id)->where('tipo', 'traslado_saldo')->where('monto', '>', 0)->get();
        foreach ($recibidos as $entro) {
            $salio = self::pareja($entro);
            if (! $salio) continue;
            $salio->delete();
            $volvio[] = (int) $salio->orden_id;
            OrdenMensaje::delSistema([
                'orden_id' => $salio->orden_id, 'usuario_id' => $quien->id,
                'mensaje'  => '↩️ Volvieron ' . self::pesos((float) $entro->monto)
                            . " a favor del cliente: se eliminó la orden {$referencia}, que los había recibido.",
            ]);
        }

        return array_values(array_unique($volvio));
    }

    /**
     * El otro pago del mismo traspaso. Los dos se escriben con la misma nota
     * (dice de qué orden a cuál y quién) y el monto al revés; si hubo dos
     * traspasos iguales, el que quedó más cerca.
     */
    private static function pareja(Pago $pago): ?Pago
    {
        return Pago::where('tipo', 'traslado_saldo')
            ->where('orden_id', '!=', $pago->orden_id)
            ->where('notas', $pago->notas)
            ->where('monto', -(float) $pago->monto)
            ->orderByRaw('ABS(id - ?)', [$pago->id])
            ->first();
    }

    private static function texto(float $valor, Orden $origen, Orden $destino, Usuario $quien, string $motivo): array
    {
        return [
            'referencia' => $valor < 0 ? "A {$destino->referencia}" : "Desde {$origen->referencia}",
            'notas'      => "Saldo a favor pasado de {$origen->referencia} a {$destino->referencia}"
                          . ($motivo !== '' ? ": {$motivo}" : '') . " — lo registró {$quien->nombre}",
        ];
    }

    private static function pesos(float $n): string
    {
        return '$' . number_format($n, 0, ',', '.');
    }
}
