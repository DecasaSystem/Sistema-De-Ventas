<?php

namespace App\Http\Controllers;

use App\Models\ConsultaCosto;
use App\Models\Orden;
use App\Models\OrdenEdicion;
use App\Models\Pago;
use App\Models\SolicitudCambio;
use App\Models\Usuario;
use App\Services\AgregarItemsALaOrden;
use App\Services\CambiarCantidad;
use App\Services\CambiosDePlata;
use App\Services\NotificacionService;
use App\Services\PapelesDeLaOrden;
use App\Services\PedirProductosNuevos;
use App\Services\RebajaDeConsulta;
use App\Support\FechaPrometida;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Los cambios de plata que un vendedor pide y un supervisor aprueba.
 *
 * El vendedor edita la orden como siempre; lo de plata (precios, cantidades,
 * productos, descuentos, abonos) no se guarda: se vuelve una solicitud con el
 * motivo y al menos una foto de soporte, y les llega a los supervisores. Al
 * aprobarla, el cambio se aplica por el mismo camino que una edición normal
 * —PATCH /ordenes/{id} y PATCH /pagos/{id}—, así que mueve inventario,
 * comisiones y avisa a facturación igual que siempre.
 *
 * Por aquí va también reemplazar o quitar la firma, el anexo o el comprobante
 * de una orden que ya salió (PapelesDeLaOrden), y agregarle productos a una
 * venta desde su detalle, sin límite de días (PedirProductosNuevos).
 */
class SolicitudCambioController extends Controller
{
    /**
     * POST /api/ordenes/{id}/solicitudes-cambio/revisar
     * Qué de todo esto es plata (y necesita aprobación). La pantalla lo usa
     * al guardar para saber si pedir el motivo y el soporte.
     */
    public function revisar(Request $request, int $id): JsonResponse
    {
        $orden = Orden::findOrFail($id);
        if (! $orden->laPuedeEditar($request->user())) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        [$cambiosOrden, $cambioPago, $pago] = $this->leerPedido($request, $orden);

        return response()->json([
            'requiere_aprobacion' => CambiosDePlata::requiereAprobacion($request->user(), $orden),
            'cambios'             => $this->resumen($orden, $cambiosOrden, $pago, $cambioPago),
            // Cuáles papeles van en la solicitud: la pantalla no los guarda directo.
            'papeles'             => array_keys(PapelesDeLaOrden::protegidos($orden, $cambiosOrden)),
        ]);
    }

    /** GET /api/ordenes/{id}/solicitudes-cambio */
    public function index(Request $request, int $id): JsonResponse
    {
        $orden = Orden::findOrFail($id);
        if (! $orden->laPuedeVer($request->user())) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        return response()->json(
            SolicitudCambio::with(['solicitante:id,nombre', 'supervisor:id,nombre', 'revisadoPor:id,nombre'])
                ->where('orden_id', $orden->id)
                ->orderByDesc('id')
                ->get()
        );
    }

    /** POST /api/ordenes/{id}/solicitudes-cambio */
    public function store(Request $request, int $id): JsonResponse
    {
        $usuario = $request->user();
        $orden   = Orden::findOrFail($id);

        if ($request->boolean('cancelar')) {
            return $this->pedirCancelacion($request, $orden, $usuario);
        }

        if (! $orden->laPuedeEditar($usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $data = $request->validate([
            'motivo'     => 'required|string|min:5|max:1000',
            'soportes'   => 'required|array|min:1|max:6',
            'soportes.*' => 'required|string|max:500',
            // A quién se le pide: solo un supervisor activo
            'supervisor_id' => ['required', 'integer', Rule::exists('usuarios', 'id')
                ->where('rol', 'supervisor')->where('activo', true)],
        ], [
            'supervisor_id.required' => 'Elige a qué supervisor le mandas la solicitud.',
            'supervisor_id.exists'   => 'La solicitud solo se le puede mandar a un supervisor.',
            'motivo.required'   => 'Explica por qué se necesita el cambio.',
            'motivo.min'        => 'Explica un poco más por qué se necesita el cambio.',
            'soportes.required' => 'Adjunta al menos una foto de soporte.',
            'soportes.min'      => 'Adjunta al menos una foto de soporte.',
        ]);

        // Una a la vez por orden: dos solicitudes sobre los mismos precios se
        // pisarían al aprobarlas, y el supervisor no sabría cuál vale.
        if (SolicitudCambio::where('orden_id', $orden->id)->where('estado', SolicitudCambio::PENDIENTE)->exists()) {
            return response()->json([
                'message' => 'Esta orden ya tiene un cambio esperando aprobación. Espera la respuesta o retíralo para pedir otro.',
            ], 422);
        }

        [$cambiosOrden, $cambioPago, $pago] = $this->leerPedido($request, $orden);
        $resumen = $this->resumen($orden, $cambiosOrden, $pago, $cambioPago);
        if (! $resumen) {
            return response()->json(['message' => 'No hay nada que un supervisor tenga que aprobar.'], 422);
        }

        $solicitud = SolicitudCambio::create([
            'orden_id'       => $orden->id,
            'solicitante_id' => $usuario->id,
            'supervisor_id'  => (int) $data['supervisor_id'],
            'estado'         => SolicitudCambio::PENDIENTE,
            'cambios_orden'  => $cambiosOrden ?: null,
            'cambio_pago'    => $cambioPago ?: null,
            'resumen'        => $resumen,
            'motivo'         => trim($data['motivo']),
            'soportes'       => array_values($data['soportes']),
        ]);

        $ref = $orden->referencia;
        $cuantos = count($resumen);
        // Solo al supervisor que eligió el vendedor —antes les llegaba a todos y
        // ninguno sabía si le tocaba—. Urgente: es plata, y el vendedor queda
        // esperando con el cliente. Va a la campana y al celular.
        NotificacionService::crear(
            'solicitud_cambio',
            'Aprobar ' . self::queCambia($solicitud) . " en {$ref}",
            (self::esProductosNuevos($solicitud)
                ? "{$usuario->nombre} pide agregar " . mb_strimwidth(PedirProductosNuevos::lista($cambiosOrden['items_nuevos']), 0, 120, '…') . ': '
                : "{$usuario->nombre} pide {$cuantos} cambio" . ($cuantos === 1 ? '' : 's') . (self::esSoloPapeles($solicitud) ? ' en los papeles: ' : ' de dinero: '))
                . mb_strimwidth(trim($data['motivo']), 0, 120, '…'),
            ['orden_id' => $orden->id, 'solicitud_id' => $solicitud->id],
            $solicitud->supervisor_id,
            true,
        );

        return response()->json($solicitud->load('solicitante:id,nombre', 'supervisor:id,nombre'), 201);
    }

    /** Estados desde los que la orden se puede cancelar (los mismos que en OrdenController::updateEstado). */
    private const ESTADOS_CANCELABLES = ['borrador', 'pendiente_cotizacion', 'pendiente_anticipo', 'en_produccion', 'listo_entrega'];

    /**
     * El vendedor pide cancelar su orden (usuario, 2026-11-17). Cancelar le
     * quita la venta, la meta y la bonificación: es plata, así que no la
     * cancela solo; la pide con el motivo y la aprueba un supervisor, como
     * cualquier cambio de dinero. Solo quien la subió (vendedor o covendedor),
     * no los compañeros de tienda. El soporte es opcional: muchas veces el
     * cliente solo llamó a decir que ya no la quiere.
     *
     * Se guarda como `cambios_orden = ['cancelar' => true]`; al aprobarla se
     * cancela por el mismo camino que el botón del supervisor (si ya se
     * entregó algo, se cancela lo que falta).
     */
    private function pedirCancelacion(Request $request, Orden $orden, Usuario $usuario): JsonResponse
    {
        $esSuya = (int) $orden->vendedor_id === (int) $usuario->id
               || (int) $orden->covendedor_id === (int) $usuario->id;
        if ($usuario->rol === 'supervisor') {
            return response()->json(['message' => 'Como supervisor la cancelas directo desde "Cambiar estado".'], 422);
        }
        if (! $esSuya) {
            return response()->json(['message' => 'Solo quien subió la orden puede pedir que se cancele.'], 403);
        }

        $data = $request->validate([
            'motivo'     => 'required|string|min:5|max:1000',
            'soportes'   => 'nullable|array|max:6',
            'soportes.*' => 'required|string|max:500',
            'supervisor_id' => ['required', 'integer', Rule::exists('usuarios', 'id')
                ->where('rol', 'supervisor')->where('activo', true)],
        ], [
            'supervisor_id.required' => 'Elige a qué supervisor le mandas la solicitud.',
            'supervisor_id.exists'   => 'La solicitud solo se le puede mandar a un supervisor.',
            'motivo.required'   => 'Explica por qué se cancela.',
            'motivo.min'        => 'Explica un poco más por qué se cancela.',
        ]);

        if (! in_array($orden->estado, self::ESTADOS_CANCELABLES, true)) {
            return response()->json(['message' => 'Esta orden ya no se puede cancelar desde aquí.'], 422);
        }
        if ($orden->estado === 'listo_entrega' && $orden->tieneDespachoActivo()) {
            return response()->json(['message' => 'Esta orden ya está en una ruta o en una entrega en curso. Pídele a Despacho que la saque antes.'], 422);
        }
        if (SolicitudCambio::where('orden_id', $orden->id)->where('estado', SolicitudCambio::PENDIENTE)->exists()) {
            return response()->json([
                'message' => 'Esta orden ya tiene un cambio esperando aprobación. Espera la respuesta o retíralo para pedir otro.',
            ], 422);
        }

        $orden->loadMissing('items');
        $algoEntregado = $orden->items->contains(fn ($i) => (int) ($i->cantidad_entregada ?? 0) > 0);
        $resumen = [[
            'label'   => $algoEntregado ? 'Cancelar lo que falta (ya se entregó una parte)' : 'Cancelar la orden',
            'antes'   => 'Activa',
            'despues' => 'Cancelada',
        ]];

        $solicitud = SolicitudCambio::create([
            'orden_id'       => $orden->id,
            'solicitante_id' => $usuario->id,
            'supervisor_id'  => (int) $data['supervisor_id'],
            'estado'         => SolicitudCambio::PENDIENTE,
            'cambios_orden'  => ['cancelar' => true],
            'cambio_pago'    => null,
            'resumen'        => $resumen,
            'motivo'         => trim($data['motivo']),
            'soportes'       => array_values($data['soportes'] ?? []),
        ]);

        NotificacionService::crear(
            'solicitud_cambio',
            "Aprobar cancelación de {$orden->referencia}",
            "{$usuario->nombre} pide cancelar la orden: " . mb_strimwidth(trim($data['motivo']), 0, 120, '…'),
            ['orden_id' => $orden->id, 'solicitud_id' => $solicitud->id],
            $solicitud->supervisor_id,
            true,
        );

        return response()->json($solicitud->load('solicitante:id,nombre', 'supervisor:id,nombre'), 201);
    }

    private static function esCancelacion(SolicitudCambio $s): bool
    {
        return ! empty(($s->cambios_orden ?? [])['cancelar']);
    }

    /** Solo toca la firma, el anexo o el comprobante: no se le dice "de dinero". */
    private static function esSoloPapeles(SolicitudCambio $s): bool
    {
        $filas = $s->resumen ?? [];

        return $filas && collect($filas)->every(fn ($f) => ($f['tipo'] ?? null) === 'papel');
    }

    /** Solo pide agregar productos (el botón del detalle de la orden). */
    private static function esProductosNuevos(SolicitudCambio $s): bool
    {
        return PedirProductosNuevos::es($s->cambios_orden, $s->cambio_pago);
    }

    private static function queCambia(SolicitudCambio $s): string
    {
        return match (true) {
            self::esSoloPapeles($s)     => 'cambio de papeles',
            self::esProductosNuevos($s) => 'producto nuevo',
            default                     => 'cambio de dinero',
        };
    }

    /** GET /api/solicitudes-cambio/supervisores — a quién se le puede pedir. */
    public function supervisores(): JsonResponse
    {
        return response()->json(
            Usuario::where('rol', 'supervisor')->where('activo', true)
                ->orderBy('nombre')->get(['id', 'nombre'])
        );
    }

    /** POST /api/solicitudes-cambio/{id}/aprobar (supervisor) */
    public function aprobar(Request $request, int $id): JsonResponse
    {
        $supervisor = $request->user();
        $solicitud  = SolicitudCambio::with('orden', 'solicitante:id,nombre')->findOrFail($id);

        if ($solicitud->estado !== SolicitudCambio::PENDIENTE) {
            return response()->json(['message' => 'Esta solicitud ya se respondió.'], 422);
        }

        try {
            DB::transaction(function () use ($solicitud, $supervisor) {
                // Lo que registren las ediciones al aplicar el cambio se junta
                // abajo en una sola entrada del historial: sin esto aparecerían
                // a nombre del supervisor como si él lo hubiera editado solo.
                $ultimaEdicion = (int) OrdenEdicion::where('orden_id', $solicitud->orden_id)->max('id');

                // El pago primero: si el cambio de la orden baja el total por
                // debajo de lo ya abonado, el orden importa, y el del pago es el
                // que se revisa contra el total.
                if ($solicitud->cambio_pago) {
                    $p = $solicitud->cambio_pago;
                    $this->aplicar(
                        fn (Request $r) => app(PagoController::class)->update($r, (int) $p['pago_id']),
                        "/api/pagos/{$p['pago_id']}",
                        // Si pasa a tarjeta se pierde el descuento: el resumen
                        // que aprobó el supervisor ya lo decía.
                        array_intersect_key($p, array_flip(['monto', 'metodo', 'referencia'])) + ['aceptar_perdida_descuento' => true],
                        $supervisor,
                    );
                }
                if (self::esCancelacion($solicitud)) {
                    // El mismo camino que "Cambiar estado → Cancelada" del
                    // supervisor; la numeración queda con su hueco.
                    $this->aplicar(
                        fn (Request $r) => app(OrdenController::class)->updateEstado($r, (int) $solicitud->orden_id),
                        "/api/ordenes/{$solicitud->orden_id}/estado",
                        ['estado' => 'cancelado'],
                        $supervisor,
                    );
                } elseif ($ajuste = $solicitud->cambios_orden['precio_consulta'] ?? null) {
                    // El precio de una consulta de costo va por su propio camino: por
                    // Editar orden, la orden que espera la respuesta del cliente
                    // quedaría confirmada sin firma ni anticipo.
                    $this->aplicar(
                        fn (Request $r) => app(ConsultaCostoController::class)->ajustarPrecio($r, (int) $ajuste['consulta_id']),
                        "/api/consultas-costo/{$ajuste['consulta_id']}/ajustar-precio",
                        ['items' => $ajuste['items']],
                        $supervisor,
                    );
                } elseif ($solicitud->cambios_orden) {
                    $productosNuevos = self::esProductosNuevos($solicitud);
                    // Pudo entregarse o montarse a un camión mientras esperaba.
                    if ($productosNuevos && $no = PedirProductosNuevos::porQueNo($solicitud->orden)) {
                        throw new \RuntimeException($no);
                    }
                    $this->aplicar(
                        fn (Request $r) => app(OrdenController::class)->update($r, (int) $solicitud->orden_id),
                        "/api/ordenes/{$solicitud->orden_id}",
                        $solicitud->cambios_orden,
                        $supervisor,
                        $productosNuevos ? [PedirProductosNuevos::MARCA => true] : [],
                    );
                }

                // En el historial de la orden, una sola entrada: quién lo aprobó,
                // quién lo pidió y cuándo, el motivo, el soporte y lo que cambió
                // de verdad (lo que registró la edición al aplicarlo).
                $aplicadas = OrdenEdicion::where('orden_id', $solicitud->orden_id)
                    ->where('id', '>', $ultimaEdicion)->orderBy('id')->get();
                $cambiosAplicados = $aplicadas->flatMap(fn ($e) => $e->cambios ?? [])->values()->all();
                OrdenEdicion::whereIn('id', $aplicadas->pluck('id'))->delete();

                OrdenEdicion::create([
                    'orden_id'   => $solicitud->orden_id,
                    'usuario_id' => $supervisor->id,
                    'cambios'    => [$this->entradaHistorial($solicitud, 'aprobacion_dinero', $supervisor, [
                        'cambios' => $cambiosAplicados ?: $solicitud->resumen,
                    ])],
                ]);

                $solicitud->update([
                    'estado'          => SolicitudCambio::APROBADA,
                    'revisado_por_id' => $supervisor->id,
                    'revisado_at'     => now(),
                ]);
            });
        } catch (\RuntimeException $e) {
            // No se pudo aplicar (la orden cambió de estado, un producto ya no
            // tiene stock…): no queda nada a medias y la solicitud sigue
            // pendiente, para rechazarla con esa razón o reintentar.
            return response()->json(['message' => 'No se pudo aplicar: ' . $e->getMessage()], 422);
        }

        $cancelacion = self::esCancelacion($solicitud);
        NotificacionService::crear(
            'solicitud_cambio_respuesta',
            $cancelacion ? 'Cancelación aprobada' : ucfirst(self::queCambia($solicitud)) . ' aprobado',
            $cancelacion
                ? "{$supervisor->nombre} aprobó cancelar {$solicitud->orden->referencia}. Ya quedó cancelada."
                : (self::esProductosNuevos($solicitud)
                    ? "{$supervisor->nombre} aprobó lo que pediste agregar a {$solicitud->orden->referencia}. Ya está en la orden: lo que pague el cliente va en \"Registrar pago\"."
                    : "{$supervisor->nombre} aprobó tu cambio en {$solicitud->orden->referencia}. Ya quedó aplicado."),
            ['orden_id' => $solicitud->orden_id, 'solicitud_id' => $solicitud->id],
            $solicitud->solicitante_id,
        );

        return response()->json($solicitud->fresh(['solicitante:id,nombre', 'revisadoPor:id,nombre']));
    }

    /** POST /api/solicitudes-cambio/{id}/rechazar (supervisor) */
    public function rechazar(Request $request, int $id): JsonResponse
    {
        $supervisor = $request->user();
        $solicitud  = SolicitudCambio::with('orden')->findOrFail($id);

        $data = $request->validate(
            ['respuesta' => 'required|string|min:3|max:1000'],
            ['respuesta.required' => 'Dile al vendedor por qué no se aprueba.']
        );

        if ($solicitud->estado !== SolicitudCambio::PENDIENTE) {
            return response()->json(['message' => 'Esta solicitud ya se respondió.'], 422);
        }

        $solicitud->update([
            'estado'          => SolicitudCambio::RECHAZADA,
            'revisado_por_id' => $supervisor->id,
            'revisado_at'     => now(),
            'respuesta'       => trim($data['respuesta']),
        ]);

        // También queda en el historial: lo que se pidió y no se hizo, y por qué.
        OrdenEdicion::create([
            'orden_id'   => $solicitud->orden_id,
            'usuario_id' => $supervisor->id,
            'cambios'    => [$this->entradaHistorial($solicitud->load('solicitante:id,nombre'), 'rechazo_dinero', $supervisor, [
                'cambios'   => $solicitud->resumen,
                'respuesta' => $solicitud->respuesta,
            ])],
        ]);

        NotificacionService::crear(
            'solicitud_cambio_respuesta',
            self::esCancelacion($solicitud) ? 'Cancelación rechazada' : ucfirst(self::queCambia($solicitud)) . ' rechazado',
            "{$supervisor->nombre} no aprobó " . (self::esCancelacion($solicitud) ? 'cancelar' : 'tu cambio en') . " {$solicitud->orden->referencia}: " . mb_strimwidth(trim($data['respuesta']), 0, 140, '…'),
            ['orden_id' => $solicitud->orden_id, 'solicitud_id' => $solicitud->id],
            $solicitud->solicitante_id,
        );

        return response()->json($solicitud->fresh(['solicitante:id,nombre', 'revisadoPor:id,nombre']));
    }

    /** POST /api/solicitudes-cambio/{id}/cancelar — la retira quien la pidió. */
    public function cancelar(Request $request, int $id): JsonResponse
    {
        $solicitud = SolicitudCambio::findOrFail($id);

        if ((int) $solicitud->solicitante_id !== (int) $request->user()->id) {
            return response()->json(['message' => 'Solo quien la pidió puede retirarla.'], 403);
        }
        if ($solicitud->estado !== SolicitudCambio::PENDIENTE) {
            return response()->json(['message' => 'Esta solicitud ya se respondió.'], 422);
        }

        $solicitud->update(['estado' => SolicitudCambio::CANCELADA]);

        return response()->json($solicitud->fresh());
    }

    // ── Internos ─────────────────────────────────────────────────────────────

    /**
     * La entrada del historial de ediciones de una solicitud respondida. El
     * detalle de la orden la pinta aparte ("Cambio de dinero aprobado por…")
     * por su `tipo`.
     */
    private function entradaHistorial(SolicitudCambio $s, string $tipo, Usuario $supervisor, array $extra): array
    {
        $aprobada = $tipo === 'aprobacion_dinero';

        return [
            'campo'          => "solicitud_{$s->id}",
            'tipo'           => $tipo,
            'label'          => self::esCancelacion($s)
                ? ($aprobada ? 'Cancelación aprobada' : 'Cancelación rechazada')
                : ucfirst(self::queCambia($s)) . ($aprobada ? ' aprobado' : ' rechazado'),
            'revisado_por'   => $supervisor->nombre,
            'solicitado_por' => $s->solicitante?->nombre ?? 'Vendedor',
            'solicitado_at'  => $s->created_at?->toIso8601String(),
            'motivo'         => $s->motivo,
            'soportes'       => $s->soportes ?? [],
            'antes'          => null,
            'despues'        => null,
        ] + $extra;
    }

    /**
     * Lo que se pide cambiar: la parte de plata de la edición de la orden y,
     * si viene, la corrección de un abono.
     *
     * @return array{0: array, 1: array, 2: ?Pago}
     */
    private function leerPedido(Request $request, Orden $orden): array
    {
        $request->validate([
            'cambios_orden'      => 'nullable|array',
            'pago'               => 'nullable|array',
            'pago.id'            => 'required_with:pago|integer',
            'pago.monto'         => 'required_with:pago|numeric|min:0.01',
            'pago.metodo'        => 'nullable|in:efectivo,transferencia,tarjeta,addi,otro',
            'pago.referencia'    => 'nullable|string|max:100',
        ]);

        // Solo lo de plata: lo demás no necesita a nadie.
        $cambiosOrden = $request->filled('cambios_orden.precio_consulta')
            ? $this->leerRebajaDeConsulta($request, $orden)
            : CambiosDePlata::soloPlata($orden, (array) $request->input('cambios_orden', []));

        // Lo que se agrega se revisa al pedirlo, con las reglas de cuando se
        // aplique: si no, es el supervisor quien se encuentra con que no se puede.
        if (! empty($cambiosOrden['items_nuevos'])) {
            $request->validate(AgregarItemsALaOrden::reglas('cambios_orden.items_nuevos'));
            foreach ($cambiosOrden['items_nuevos'] as $n => $nuevo) {
                FechaPrometida::frenarSiYaPaso($nuevo['fecha_entrega_prom'] ?? null, [], "cambios_orden.items_nuevos.{$n}.fecha_entrega_prom");
            }
        }
        // Igual la cantidad: que no hay más en la tienda, o que ya se entregaron,
        // se le dice al vendedor, no al supervisor cuando va a aprobar.
        foreach ($cambiosOrden['items'] ?? [] as $cambio) {
            $item = $orden->items()->with('producto:id,nombre')->find((int) $cambio['id']);
            $cant = (int) ($cambio['cantidad'] ?? 0);
            if (! $item || $cant < 1 || $cant === (int) $item->cantidad) continue;
            if (! empty($cambio['producto_id']) && (int) $cambio['producto_id'] !== (int) $item->producto_id) continue;
            if ($no = CambiarCantidad::porQueNo($orden, $item, $cant)) abort(422, $no);
        }
        if (PedirProductosNuevos::es($cambiosOrden) && ! $request->filled('pago.id')) {
            if ($no = PedirProductosNuevos::porQueNo($orden)) abort(422, $no);
            AgregarItemsALaOrden::revisar($orden, $cambiosOrden['items_nuevos']);
        }

        $pago = null;
        $cambioPago = [];
        if ($request->filled('pago.id')) {
            $pago = Pago::where('orden_id', $orden->id)->findOrFail((int) $request->input('pago.id'));

            // Lo que la corrección no aceptaría al aprobarse se dice ya, al
            // pedirlo: si no, el vendedor manda motivo y soporte y es el
            // supervisor quien se encuentra con que no se puede.
            if ($pago->tipo === 'traslado_saldo') {
                throw ValidationException::withMessages([
                    'pago' => ['Este pago es un saldo a favor que se pasó desde o hacia otra orden: no se corrige como un abono.'],
                ]);
            }
            if ($pago->tipo === 'reembolso') {
                throw ValidationException::withMessages([
                    'pago' => ['Este es el reembolso de una garantía: no se corrige como un abono. Habla con un supervisor.'],
                ]);
            }
            $pago->setRelation('orden', $orden);
            if ($problema = PagoController::problemaConElMonto($pago, (float) $request->input('pago.monto'), $request->input('pago.metodo'))) {
                throw ValidationException::withMessages(['pago.monto' => [$problema['message']]]);
            }

            $cambioPago = [
                'pago_id'    => $pago->id,
                'monto'      => (float) $request->input('pago.monto'),
                'metodo'     => $request->input('pago.metodo') ?: $pago->metodo,
                'referencia' => $request->input('pago.referencia', $pago->referencia),
            ];
        }

        return [$cambiosOrden, $cambioPago, $pago];
    }

    /**
     * Bajar más del tope el precio que respondió fábrica. Solo sobre una consulta de
     * esta orden, y la pide quien la podría ajustar.
     */
    private function leerRebajaDeConsulta(Request $request, Orden $orden): array
    {
        $data = $request->validate([
            'cambios_orden.precio_consulta.consulta_id'              => 'required|integer',
            'cambios_orden.precio_consulta.items'                    => 'required|array|min:1',
            'cambios_orden.precio_consulta.items.*.consulta_item_id' => 'required|integer',
            'cambios_orden.precio_consulta.items.*.precio_ajustado'  => 'required|numeric|min:0',
        ])['cambios_orden']['precio_consulta'];

        $consulta = ConsultaCosto::with('items.ordenItem')->where('orden_id', $orden->id)->findOrFail((int) $data['consulta_id']);
        $falla = match (true) {
            (int) $consulta->solicitado_por_id !== (int) $request->user()->id => 'Solo quien preguntó el costo puede pedir que le bajen el precio.',
            $consulta->estado !== 'respondida' => 'Esta consulta todavía no tiene respuesta.',
            ! in_array($orden->estado, ['cotizacion', 'pendiente_cotizacion'], true) => 'El cliente ya aceptó este precio: pide el cambio desde Editar orden.',
            default => null,
        };
        if ($falla) throw ValidationException::withMessages(['cambios_orden' => [$falla]]);

        $precios = RebajaDeConsulta::precios($consulta, ['items' => $data['items']]);

        return $precios ? RebajaDeConsulta::pedido($consulta, $precios) : [];
    }

    private function resumen(Orden $orden, array $cambiosOrden, ?Pago $pago, array $cambioPago): array
    {
        if ($ajuste = $cambiosOrden['precio_consulta'] ?? null) {
            $consulta = ConsultaCosto::with('items.ordenItem')->findOrFail((int) $ajuste['consulta_id']);

            return RebajaDeConsulta::filas($consulta, collect($ajuste['items'])->pluck('precio_ajustado', 'consulta_item_id')->all());
        }

        $filas = $cambiosOrden ? CambiosDePlata::deOrden($orden, $cambiosOrden) : [];
        if (PedirProductosNuevos::es($cambiosOrden, $cambioPago)) {
            return PedirProductosNuevos::resumen($orden, $filas, $cambiosOrden['items_nuevos']);
        }

        return array_merge($pago ? CambiosDePlata::dePago($pago, $cambioPago) : [], $filas);
    }

    /**
     * Aplica un cambio llamando al mismo método que usaría la pantalla, como
     * el supervisor que lo aprobó. Si responde con error, se lanza para que la
     * transacción se deshaga entera.
     */
    private function aplicar(callable $accion, string $uri, array $datos, Usuario $supervisor, array $marcas = []): void
    {
        $sub = Request::create($uri, 'PATCH', $datos);
        $sub->attributes->add($marcas);
        $sub->headers->set('Accept', 'application/json');
        $sub->setUserResolver(fn () => $supervisor);

        try {
            $respuesta = $accion($sub);
        } catch (ValidationException $e) {
            throw new \RuntimeException(collect($e->errors())->flatten()->first() ?? $e->getMessage());
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            // Lo que la edición frena con abort() (sin stock, estado que no deja).
            throw new \RuntimeException($e->getMessage() ?: 'la orden no aceptó el cambio.');
        }

        if ($respuesta->getStatusCode() >= 400) {
            $cuerpo = json_decode($respuesta->getContent(), true);
            throw new \RuntimeException($cuerpo['message'] ?? 'la orden no aceptó el cambio.');
        }
    }
}
