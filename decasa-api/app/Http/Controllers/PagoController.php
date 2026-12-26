<?php

namespace App\Http\Controllers;

use App\Models\Orden;
use App\Models\Pago;
use App\Models\Usuario;
use App\Services\DescuentoCondicionadoService;
use App\Services\NotificacionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PagoController extends Controller
{
    /**
     * GET /api/ordenes/{id}/pagos
     */
    public function index(Request $request, int $id)
    {
        $usuario = $request->user();
        $orden   = Orden::findOrFail($id);

        if (! $orden->laPuedeVer($usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $pagos = $orden->pagos()->orderBy('created_at')->get();
        // Con los pagos ya en la mano, el total y el saldo se suman de aquí
        // (ver Orden::totalPagado) en vez de volver dos veces a la base.
        $orden->setRelation('pagos', $pagos);

        return response()->json([
            'orden_id'       => $orden->id,
            'valor_total'    => $orden->valor_total,
            'total_pagado'   => $orden->totalPagado(),
            'saldo_pendiente'=> $orden->saldoPendiente(),
            'pagos'          => $pagos,
        ]);
    }

    /**
     * POST /api/ordenes/{id}/pagos
     *
     * Registra un abono o saldo final. Si con este pago se cubre
     * el total y todos los items fueron entregados, cierra la orden.
     */
    public function store(Request $request, int $id)
    {
        $usuario = $request->user();
        $orden   = Orden::with('items')->findOrFail($id);

        // Quien comparte la venta tambien la cobra: si el cliente llega a la
        // tienda con la que se compartió, ahí tienen que poder recibirle.
        if (! $orden->laPuedeCobrar($usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        // 'entregado' se acepta para poder cobrar el saldo residual de una venta
        // directa (el cliente se llevó el producto pagando solo una parte). El guard
        // de sobrepago más abajo impide registrar pagos si ya no hay saldo.
        // Se revisa con la orden bloqueada, junto con el saldo.
        $estadosQueAceptanPago = ['pendiente_anticipo', 'en_produccion', 'listo_entrega', 'en_camino', 'entregado'];

        $data = $request->validate([
            'monto'           => 'required|numeric|min:1',
            'metodo'          => 'required|in:efectivo,transferencia,tarjeta,addi,otro',
            'referencia'      => 'nullable|string|max:100',
            'notas'           => 'nullable|string|max:500',
            // Una o varias fotos del comprobante: `comprobante_url` (una) o
            // `comprobante_fotos` (lista). La primera de la lista es la de siempre.
            'comprobante_url'    => 'required_without:comprobante_fotos|nullable|string|max:500',
            'comprobante_fotos'  => 'nullable|array|max:10',
            'comprobante_fotos.*'=> 'string|max:500',
            // Tienda donde se recibe el dinero: puede no ser la de la orden y es
            // la que determina a qué caja entra el efectivo.
            'tienda_id'       => 'nullable|exists:tiendas,id',
            // A qué cuenta entró (si hay varias que reciben ese medio). Una que no
            // lo recibe se ignora: la pone la conciliación (2026-12-22).
            'cuenta_bancaria_id' => 'nullable|integer',
            // El vendedor confirma que ya le avisó al cliente que sube el total
            'aceptar_perdida_descuento' => 'nullable|boolean',
            // Una por formulario: el mismo envío no se guarda dos veces.
            'clave_envio'     => 'nullable|string|max:64',
        ]);

        $cajas = $orden->cajasDondeCobra($usuario);
        if (! empty($data['tienda_id']) && $cajas !== null && ! in_array((int) $data['tienda_id'], $cajas, true)) {
            $mensaje = 'El pago solo puede entrar a la caja de la tienda de la orden o a la de donde trabajas.';

            return response()->json(['message' => $mensaje, 'errors' => ['tienda_id' => [$mensaje]]], 422);
        }

        $fotosComprobante = array_values(array_filter($data['comprobante_fotos'] ?? []));
        if (! $fotosComprobante && ! empty($data['comprobante_url'])) {
            $fotosComprobante = [$data['comprobante_url']];
        }

        // Con la orden bloqueada: dos personas cobrando a la vez leían el mismo
        // saldo y entre las dos se pasaban del total. La segunda espera aquí y
        // revisa con el pago de la primera ya contado.
        [$orden, $pago, $pierdeDescuento, $repetido] = DB::transaction(function () use ($id, $request, $data, $usuario, $estadosQueAceptanPago, $fotosComprobante) {
            $orden = Orden::with('items')->lockForUpdate()->findOrFail($id);

            if ($ya = Pago::conClave($orden->id, $data['clave_envio'] ?? null)) {
                // Se cayó la señal después de guardar y lo mandó otra vez. Si en
                // el camino cambió la cifra, no es el mismo pago: que lo mire.
                if (abs((float) $ya->monto - (float) $data['monto']) >= 0.01 || $ya->metodo !== $data['metodo']) {
                    abort(response()->json([
                        'message' => 'Ya quedó registrado un pago de $' . number_format((float) $ya->monto, 0, ',', '.')
                            . " en {$ya->metodo} con este formulario. Cierra y revisa los pagos de la orden antes de registrar otro.",
                    ], 422));
                }

                return [$orden, $ya, false, true];
            }

            if (! in_array($orden->estado, $estadosQueAceptanPago)) {
                abort(response()->json(['message' => 'No se pueden registrar pagos en una orden con estado "' . $orden->estado . '".'], 422));
            }
            if ($orden->estado === 'entregado' && $orden->saldoPendiente() <= 0.01) {
                abort(response()->json(['message' => 'Esta orden ya está pagada por completo.'], 422));
            }

            // ── Descuento condicionado al medio de pago ──────────────────────
            // Si el cliente saca la tarjeta, el descuento por pagar en efectivo o
            // transferencia se pierde completo y el total sube. Hay que avisar
            // ANTES de cobrar, y validar el monto contra el saldo ya sin
            // descuento: si no, se rechazaría un pago que con el total nuevo sí
            // es válido.
            $pierdeDescuento = $orden->tieneDescuentoCondicionadoVivo()
                && Orden::metodoPierdeDescuento($data['metodo']);
            $this->avisarSiPierdeDescuento($request, $orden, $pierdeDescuento, $data['metodo']);

            $saldoPendiente = $this->exigirQueQuepa($orden, (float) $data['monto'], $pierdeDescuento);

            // Después de saber que el pago sí cabe: antes, uno rechazado por el
            // monto ya le había quitado el descuento al cliente.
            if ($pierdeDescuento) {
                DescuentoCondicionadoService::quitar($orden, $usuario, $data['metodo']);
                $orden->refresh();
            }

            $pago = $orden->pagos()->create([
                'vendedor_id'    => $usuario->id,
                'tienda_id'      => $data['tienda_id'] ?? $orden->tienda_id,
                'tipo'           => abs($data['monto'] - $saldoPendiente) < 0.01 ? 'saldo_final' : 'abono',
                'monto'          => $data['monto'],
                'metodo'         => $data['metodo'],
                'referencia'     => $data['referencia'] ?? null,
                'notas'          => $data['notas'] ?? null,
                'comprobante_url' => $fotosComprobante[0] ?? null,
                'comprobante_fotos' => $fotosComprobante ?: null,
                'cuenta_bancaria_id' => \App\Models\CuentaBancaria::valida($data['cuenta_bancaria_id'] ?? null, $data['metodo']),
                ...Pago::claveParaGuardar($data['clave_envio'] ?? null),
            ]);

            return [$orden, $pago, $pierdeDescuento, false];
        });

        // El mismo envío otra vez: ya se avisó y ya se ajustó la bonificación.
        if ($repetido) {
            return response()->json([
                'pago'            => $pago,
                'total_pagado'    => $orden->totalPagado(),
                'saldo_pendiente' => $orden->saldoPendiente(),
                'estado_orden'    => $orden->estado,
                'descuento_revertido' => false,
            ]);
        }
        $tipoPago = $pago->tipo;

        // La comisión se calcula sobre lo que de verdad le entra a la empresa,
        // y eso solo se sabe al cobrar: si este pago fue con datáfono, la base
        // baja 5,5%. Sin esto la comisión se quedaría con la foto del día de
        // la venta, cuando todavía no se sabía cómo iba a pagar el cliente.
        // El pago ya quedó: si esto falla va al log, no a la pantalla (con un
        // error, la persona lo registra otra vez y queda doble).
        try {
            ComisionController::sincronizarValorOrden($orden->fresh());
        } catch (\Throwable $e) {
            report($e);
        }

        // Pagar no es entregar. Antes, si el saldo llegaba a cero con la orden
        // lista, se marcaba entregada sola: sin bajar el stock, sin cerrar la
        // producción y sin acta. La entrega la registra quien entrega.

        // Notificar a todos los facturadores activos (cubren todas las tiendas)
        $facturadores = Usuario::where('facturacion', true)
            ->where('activo', true)
            ->where('id', '!=', $usuario->id)
            ->get();

        if ($facturadores->isNotEmpty()) {
            $orden->loadMissing('cliente');
            $montoFormateado  = '$ ' . number_format($pago->monto, 0, ',', '.');
            $clienteNombre    = $orden->cliente?->nombre ?? 'cliente';
            $tipoPagoLabel    = $tipoPago === 'saldo_final' ? 'saldo final' : 'abono';

            foreach ($facturadores as $facturador) {
                NotificacionService::crear(
                    tipo:      'abono_registrado',
                    titulo:    "Pago registrado — Orden {$orden->referencia}",
                    mensaje:   "{$usuario->nombre} registró un {$tipoPagoLabel} de {$montoFormateado} en la orden de {$clienteNombre}.",
                    datos:     ['orden_id' => $orden->id],
                    usuarioId: $facturador->id,
                );
            }
        }

        return response()->json([
            'pago'           => $pago,
            'total_pagado'   => $orden->totalPagado(),
            'saldo_pendiente'=> $orden->saldoPendiente(),
            'estado_orden'   => $orden->fresh()->estado,
            'descuento_revertido' => $pierdeDescuento,
        ], 201);
    }

    /** Corta con 409 y las cifras si el medio hace perder el descuento y nadie lo ha confirmado. */
    private function avisarSiPierdeDescuento(Request $request, Orden $orden, bool $pierde, string $metodo): void
    {
        if (! $pierde || $request->boolean('aceptar_perdida_descuento')) return;

        $valorNuevo = $orden->valorSinDescuentoCondicionado();

        abort(response()->json([
            'message' => 'Esta orden tiene un descuento por pago en efectivo o transferencia. Al pagar con '
                . $metodo . ' el descuento se pierde y el total sube.',
            'descuento_en_riesgo' => [
                'descuento'        => (float) $orden->descuento_condicionado,
                'pct'              => (float) $orden->descuento_condicionado_pct,
                'valor_actual'     => (float) $orden->valor_total,
                'valor_sin_descuento' => $valorNuevo,
                'saldo_actual'     => round($orden->saldoPendiente(), 2),
                'saldo_sin_descuento' => round($valorNuevo - $orden->totalPagado(), 2),
            ],
        ], 409));
    }

    /** Corta con 422 si el monto pasa de lo que se debe. Devuelve ese saldo. */
    private function exigirQueQuepa(Orden $orden, float $monto, bool $pierdeDescuento): float
    {
        $saldo = $pierdeDescuento
            ? $orden->valorSinDescuentoCondicionado() - $orden->totalPagado()
            : $orden->saldoPendiente();

        if ($monto > $saldo + 0.01) {
            abort(response()->json([
                'message' => "El monto ({$monto}) supera el saldo pendiente (" . round($saldo, 2) . ").",
                'errors'  => ['monto' => ['No puede superar el saldo pendiente.']],
            ], 422));
        }

        return $saldo;
    }

    /**
     * POST /api/ordenes/{id}/verificar-pago
     * Consulta previa: dice si cobrar con ese método hace perder el descuento
     * y con qué cifras queda la orden. No modifica nada.
     */
    public function verificarPago(Request $request, int $id)
    {
        $usuario = $request->user();
        $orden   = Orden::findOrFail($id);

        if (! $orden->laPuedeCobrar($usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $data = $request->validate([
            'metodo' => 'required|in:efectivo,transferencia,tarjeta,addi,otro',
        ]);

        $pierde = $orden->tieneDescuentoCondicionadoVivo()
            && Orden::metodoPierdeDescuento($data['metodo']);

        $valorNuevo = $orden->valorSinDescuentoCondicionado();

        return response()->json([
            'pierde_descuento'    => $pierde,
            'descuento'           => (float) $orden->descuento_condicionado,
            'pct'                 => (float) $orden->descuento_condicionado_pct,
            'valor_actual'        => (float) $orden->valor_total,
            'valor_sin_descuento' => $valorNuevo,
            'saldo_actual'        => round($orden->saldoPendiente(), 2),
            'saldo_sin_descuento' => round($valorNuevo - $orden->totalPagado(), 2),
        ]);
    }

    /**
     * POST /api/ordenes/{id}/anticipo
     *
     * Registra el anticipo de una orden que quedó sin él.
     *
     * Pasa más de lo que parece: la orden se crea con "$0 — sin anticipo"
     * porque el cliente paga al rato, o se convierte de una cotización, y
     * cuando llega la plata no había por dónde meterla como anticipo. Desde
     * editar solo se podía corregir un anticipo que ya existiera, y el "% de
     * anticipo sugerido" es un porcentaje, no plata: la gente terminaba
     * escribiendo ahí el monto.
     *
     * Es la misma fila que escribe crear la orden (tipo 'anticipo', sin
     * comprobante obligatorio), con lo que mueve un pago: comisión, aviso a
     * facturación y el descuento condicionado si se paga con tarjeta.
     */
    public function registrarAnticipo(Request $request, int $id)
    {
        $usuario = $request->user();
        $orden   = Orden::with('items')->findOrFail($id);

        if (! $orden->laPuedeCobrar($usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        // Solo mientras la orden está en espera o en producción: después, lo
        // que entra ya es un abono ("Registrar pago").
        // (se revisa abajo, con la orden bloqueada).
        $data = $request->validate([
            'monto'      => 'required|numeric|min:1',
            'metodo'     => 'required|in:efectivo,transferencia,tarjeta,addi,otro',
            'referencia' => 'nullable|string|max:100',
            'aceptar_perdida_descuento' => 'nullable|boolean',
        ]);

        [$orden, $pago, $pierdeDescuento] = DB::transaction(function () use ($id, $request, $usuario, $data) {
            // Bloqueada: con dos toques seguidos, los dos veían la orden sin
            // anticipo y quedaban dos.
            $orden = Orden::with('items')->lockForUpdate()->findOrFail($id);

            if (! in_array($orden->estado, ['pendiente_anticipo', 'en_produccion'], true)) {
                abort(response()->json([
                    'message' => 'En una orden "' . $orden->estado . '" el anticipo ya no se registra por aquí: usa "Registrar pago".',
                ], 422));
            }
            if ($orden->pagos()->where('tipo', 'anticipo')->exists()) {
                abort(response()->json(['message' => 'Esta orden ya tiene anticipo. Corrígelo desde el mismo formulario.'], 422));
            }

            // Con tarjeta se pierde el descuento por efectivo/transferencia: se
            // avisa antes, igual que al registrar cualquier pago.
            $pierdeDescuento = $orden->tieneDescuentoCondicionadoVivo()
                && Orden::metodoPierdeDescuento($data['metodo']);
            $this->avisarSiPierdeDescuento($request, $orden, $pierdeDescuento, $data['metodo']);
            $this->exigirQueQuepa($orden, (float) $data['monto'], $pierdeDescuento);

            if ($pierdeDescuento) {
                DescuentoCondicionadoService::quitar($orden, $usuario, $data['metodo']);
                $orden->refresh();
            }

            $pago = $orden->pagos()->create([
                'vendedor_id' => $usuario->id,
                'tienda_id'   => $orden->tienda_id,
                'tipo'        => 'anticipo',
                'monto'       => $data['monto'],
                'metodo'      => $data['metodo'],
                'referencia'  => $data['referencia'] ?? null,
            ]);

            \App\Models\OrdenEdicion::create([
                'orden_id'   => $orden->id,
                'usuario_id' => $usuario->id,
                'cambios'    => [[
                    'campo'   => "pago_{$pago->id}_monto",
                    'label'   => 'Anticipo registrado',
                    'antes'   => null,
                    'despues' => (float) $pago->monto,
                ]],
            ]);

            return [$orden, $pago, $pierdeDescuento];
        });

        ComisionController::sincronizarValorOrden($orden->fresh());

        \App\Services\AvisoFacturacion::cambioDeDinero(
            $orden->fresh(),
            $usuario,
            [['campo' => "pago_{$pago->id}_monto", 'label' => 'Anticipo registrado', 'antes' => null, 'despues' => (float) $pago->monto]],
            'anticipo registrado desde editar',
        );

        return response()->json([
            'pago'                => $pago,
            'total_pagado'        => $orden->totalPagado(),
            'saldo_pendiente'     => $orden->saldoPendiente(),
            'descuento_revertido' => $pierdeDescuento,
        ], 201);
    }

    /**
     * PATCH /api/pagos/{id}
     * Corrige un pago ya registrado (monto/método/referencia), p. ej. cuando
     * el anticipo se digitó mal. Queda auditado en orden_ediciones.
     */
    public function update(Request $request, int $id)
    {
        $usuario = $request->user();
        $pago    = Pago::with('orden')->findOrFail($id);
        $orden   = $pago->orden;

        if (! $orden->laPuedeCobrar($usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        // Un reembolso (de una garantía o de una devolución) es un pago
        // negativo atado a lo que dejó de venderse: corregirlo como un abono
        // lo descuadraría. Se habla con un supervisor.
        if ($pago->tipo === 'traslado_saldo') {
            return response()->json([
                'message' => 'Este pago es un saldo a favor que se pasó entre dos órdenes: no se edita desde aquí (descuadraría la otra orden).',
            ], 422);
        }
        if ($pago->tipo === 'reembolso') {
            return response()->json([
                'message' => 'Este es un reembolso (garantía o devolución): no se edita desde aquí. Pídeselo a un supervisor.',
            ], 422);
        }

        // Corregir el MEDIO de pago se permite siempre: si un pago quedó marcado
        // como efectivo cuando en realidad fue transferencia, hay que poder
        // arreglarlo aunque la orden ya se haya entregado. Bloquearlo obligaba a
        // sacar la plata de la caja con un egreso inventado, y ahí es donde se
        // descuadra por unos pesos.
        //
        // El MONTO sí sigue restringido (ver problemaConElMonto).
        $data = $request->validate([
            'monto'      => 'required|numeric|min:0.01',
            'metodo'     => 'nullable|in:efectivo,transferencia,tarjeta,addi,otro',
            'referencia' => 'nullable|string|max:100',
            // Quien corrige confirma que ya sabe que el total sube
            'aceptar_perdida_descuento' => 'nullable|boolean',
        ]);

        // Pasados los días de la garantía el vendedor no corrige ni la
        // referencia: todo cambio de un pago va como solicitud.
        if (\App\Services\CambiosDePlata::edicionVencida($usuario, $orden)) {
            return response()->json([
                'message'         => \App\Services\CambiosDePlata::mensajeVencida($orden),
                'edicion_vencida' => true,
            ], 403);
        }

        // El monto y el medio de un abono tampoco los cambia un vendedor solo:
        // lo pide y un supervisor lo aprueba (ver App\Services\CambiosDePlata).
        // La referencia sí la corrige directo.
        if (\App\Services\CambiosDePlata::requiereAprobacion($usuario, $orden)) {
            $dePlata = \App\Services\CambiosDePlata::dePago($pago, $data);
            if ($dePlata) {
                return response()->json([
                    'message'             => 'Corregir el monto o el medio de un pago lo aprueba un supervisor: envíalo como solicitud, con el motivo y un soporte.',
                    'requiere_aprobacion' => true,
                    'cambios'             => $dePlata,
                ], 403);
            }
        }

        if ($problema = self::problemaConElMonto($pago, (float) $data['monto'], $data['metodo'] ?? null)) {
            return response()->json($problema, 422);
        }

        // Corregir un pago a tarjeta (o Addi, u otro) hace perder el descuento
        // por efectivo/transferencia, igual que si se hubiera registrado así:
        // antes, corregir el medio lo dejaba vivo y el cliente se quedaba con
        // una rebaja que no le correspondía. Se avisa antes, como al cobrar.
        $pierdeDescuento = $pago->pierdeDescuentoSiPasaA($data['metodo'] ?? null);
        if ($pierdeDescuento && ! $request->boolean('aceptar_perdida_descuento')) {
            return response()->json([
                'message' => 'Esta orden tiene un descuento por pago en efectivo o transferencia. Si este pago fue con '
                    . $data['metodo'] . ', el descuento se pierde y el total sube.',
                'descuento_en_riesgo' => [
                    'descuento'           => (float) $orden->descuento_condicionado,
                    'valor_actual'        => (float) $orden->valor_total,
                    'valor_sin_descuento' => $orden->valorSinDescuentoCondicionado(),
                ],
            ], 409);
        }

        // Y al revés: si el pago con tarjeta en realidad fue en efectivo o
        // transferencia (se equivocó el cliente o el vendedor), el descuento
        // vuelve, siempre que no quede otro pago con tarjeta (dueño, 2026-10-13).
        $recuperaDescuento = $pago->recuperaDescuentoSiPasaA($data['metodo'] ?? null, (float) $data['monto']);

        $tipoLabel = $pago->tipo === 'anticipo' ? 'Anticipo' : ucfirst($pago->tipo);
        $cambios   = [];

        if ((float) $data['monto'] !== (float) $pago->monto) {
            $cambios[] = ['campo' => "pago_{$pago->id}_monto", 'label' => "{$tipoLabel} — monto", 'antes' => (float) $pago->monto, 'despues' => (float) $data['monto']];
        }
        if (array_key_exists('metodo', $data) && $data['metodo'] !== $pago->metodo) {
            $cambios[] = ['campo' => "pago_{$pago->id}_metodo", 'label' => "{$tipoLabel} — método", 'antes' => $pago->metodo, 'despues' => $data['metodo']];
        }
        if (array_key_exists('referencia', $data) && $data['referencia'] !== $pago->referencia) {
            $cambios[] = ['campo' => "pago_{$pago->id}_referencia", 'label' => "{$tipoLabel} — referencia", 'antes' => $pago->referencia, 'despues' => $data['referencia']];
        }

        if (! empty($cambios)) {
            DB::transaction(function () use ($pago, $data, &$orden, $usuario, $cambios, $pierdeDescuento, $recuperaDescuento) {
                // Bloqueada y otra vez el tope: mientras tanto pudo entrar otro
                // pago, y entre los dos se pasarían del total.
                $orden = Orden::lockForUpdate()->findOrFail($orden->id);
                $pago->setRelation('orden', $orden);
                if ($problema = self::problemaConElMonto($pago, (float) $data['monto'], $data['metodo'] ?? null)) {
                    abort(response()->json($problema, 422));
                }

                // Sube el total, recalcula la comisión y deja su propia
                // entrada en el historial ("Descuento … retirado").
                if ($pierdeDescuento) {
                    \App\Services\DescuentoCondicionadoService::quitar($orden, $usuario, $data['metodo']);
                }

                $pago->update([
                    'monto'      => $data['monto'],
                    'metodo'     => $data['metodo'] ?? $pago->metodo,
                    'referencia' => array_key_exists('referencia', $data) ? $data['referencia'] : $pago->referencia,
                ]);

                \App\Models\OrdenEdicion::create([
                    'orden_id'   => $orden->id,
                    'usuario_id' => $usuario->id,
                    'cambios'    => $cambios,
                ]);

                // Después del pago: con el pago ya corregido, baja el total y
                // deja su propia entrada ("Descuento … devuelto").
                if ($recuperaDescuento) {
                    \App\Services\DescuentoCondicionadoService::devolver($orden, $usuario, $data['metodo']);
                }
            });

            // Corregir el medio de pago mueve la comisión: si el pago pasa a
            // tarjeta hay que descontarle el 5,5% del datáfono, y si sale de
            // tarjeta hay que devolvérselo. Sin esto, arreglar un método mal
            // marcado dejaba la comisión calculada sobre la cifra equivocada.
            ComisionController::sincronizarValorOrden($orden->fresh());

            // Facturación tiene que enterarse ya: corregir un anticipo o el medio
            // de pago le cambia lo que tiene que cuadrar y lo que va a la caja.
            \App\Services\AvisoFacturacion::cambioDeDinero(
                $orden->fresh(),
                $usuario,
                $cambios,
                'corrección de un pago ya registrado',
            );
        }

        return response()->json([
            'pago'                => $pago->fresh(),
            'total_pagado'        => $orden->totalPagado(),
            'saldo_pendiente'     => $orden->saldoPendiente(),
            'descuento_revertido' => $pierdeDescuento,
            'descuento_devuelto'  => $recuperaDescuento,
        ]);
    }

    /**
     * Estados en los que se puede corregir el MONTO de un pago (el medio, siempre).
     * Lista para entregar y en camino entran (dueño, 2026-10-13): el saldo que se
     * cobra al entregar también se digita mal, y la orden todavía no se cerró.
     */
    public const ESTADOS_CORRIGE_MONTO = ['borrador', 'pendiente_anticipo', 'en_produccion', 'listo_entrega', 'en_camino'];

    /**
     * Por qué este pago no puede quedar con ese monto, o null si puede. Es la
     * misma regla para el supervisor que corrige directo y para la solicitud
     * de un vendedor: así el vendedor se entera al pedirla, y no el supervisor
     * al aprobarla.
     *
     *  - Cambiarlo en una orden ya entregada le dejaría un saldo pendiente a
     *    algo que ya se cerró.
     *  - Con los demás pagos no puede pasarse del total de la orden. Si con el
     *    medio nuevo se pierde el descuento, el total es el de sin descuento.
     *
     * @return array{message: string, errors: array}|null
     */
    public static function problemaConElMonto(Pago $pago, float $monto, ?string $metodo = null): ?array
    {
        if (abs($monto - (float) $pago->monto) < 0.009) return null;

        $orden = $pago->orden;
        if (! in_array($orden->estado, self::ESTADOS_CORRIGE_MONTO, true)) {
            return [
                'message' => 'En una orden "' . $orden->estado . '" solo se puede corregir el medio de pago, no el monto.',
                'errors'  => ['monto' => ['El monto no se puede cambiar en este estado.']],
            ];
        }

        $total = $pago->pierdeDescuentoSiPasaA($metodo)
            ? $orden->valorSinDescuentoCondicionado()
            : (float) $orden->valor_total;

        $otrosPagos = (float) $orden->pagos()->where('id', '!=', $pago->id)->sum('monto');
        if ($otrosPagos + $monto > $total + 0.01) {
            return [
                'message' => "El monto ({$monto}) sumado a los demás pagos supera el total de la orden (" . round($total, 2) . ").",
                'errors'  => ['monto' => ['No puede superar el valor total de la orden.']],
            ];
        }

        return null;
    }

    /**
     * POST /api/pagos/{id}/tomar-facturacion
     * Reclama atómicamente la facturación de un pago (el primero en clickear gana).
     */
    public function tomarFacturacion(Request $request, int $id)
    {
        $usuario = $request->user();

        if (! $usuario->facturacion) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        // Actualización atómica: solo si nadie lo tomó todavía
        $updated = DB::table('pagos')
            ->where('id', $id)
            ->whereNull('facturacion_tomada_por')
            ->update(['facturacion_tomada_por' => $usuario->id]);

        $pago = Pago::with('facturacionTomadaPor:id,nombre')->findOrFail($id);

        return response()->json([
            'tomado' => (bool) $updated,
            'pago'   => $pago,
        ]);
    }

    /**
     * POST /api/pagos/{id}/marcar-facturada
     * Marca el pago como facturado (solo quien lo tomó puede hacerlo).
     */
    public function marcarFacturada(Request $request, int $id)
    {
        $usuario = $request->user();

        if (! $usuario->facturacion) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $pago = Pago::findOrFail($id);

        if ((int) $pago->facturacion_tomada_por !== (int) $usuario->id) {
            return response()->json(['message' => 'Solo quien tomó la facturación puede marcarla como hecha.'], 403);
        }

        $pago->facturacion_hecha_at = now();
        $pago->save();

        return response()->json([
            'pago' => $pago->fresh()->load('facturacionTomadaPor:id,nombre'),
        ]);
    }
}
