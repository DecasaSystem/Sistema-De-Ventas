<?php

namespace App\Http\Controllers;

use App\Models\CajaBitacora;
use App\Models\CajaCierre;
use App\Models\CajaMovimiento;
use App\Models\Pago;
use App\Models\Tienda;
use App\Models\Usuario;
use App\Services\NotificacionService;
use App\Services\RangoFechas;
use App\Support\Esquema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CajaController extends Controller
{
    private function tiendaId(Request $request): ?int
    {
        $user = auth()->user();

        if ($user->rol === 'supervisor' && $request->filled('tienda_id')) {
            return (int) $request->input('tienda_id');
        }

        // La tienda donde trabaja hoy: quien cubre a otra tienda ve y anota en
        // la caja de allá (Usuario::tiendaDeTrabajo, usuario 2026-12-22).
        return $user->tiendaDeTrabajo();
    }

    /**
     * ¿Este usuario lleva caja propia en vez de la de una tienda?
     *
     * Son los que venden por su cuenta: los vendedores independientes y el
     * ebanista desde la fábrica. Su efectivo es suyo y responden por él.
     */
    private function llevaCajaPropia(): bool
    {
        $u = auth()->user();
        return (bool) ($u?->independiente);
    }

    /**
     * Filtro reutilizable: usuarios que llevan caja propia.
     *
     * Con `$colFecha` (la fecha del pago o del movimiento) solo cuenta si ya
     * era independiente entonces. Decisión del usuario (2026-12-22): lo que
     * cobró antes de volverse independiente se queda en la caja de la tienda
     * donde entró. Antes se miraba quién es independiente HOY, y marcar a
     * Margarita, Juan Peláez y Nicolás (13 nov) sacó de sus tiendas todo su
     * efectivo viejo. `independiente_desde` null = desde siempre (los de antes).
     */
    private static function esDeCajaPropia($q, ?string $colFecha = null)
    {
        $q->where('independiente', true);
        if ($colFecha && self::hayDesde()) {
            $q->where(fn ($w) => $w->whereNull('usuarios.independiente_desde')
                ->orWhereColumn('usuarios.independiente_desde', '<=', $colFecha));
        }
        return $q;
    }

    private static function hayDesde(): bool
    {
        return Esquema::columna('usuarios', 'independiente_desde');
    }

    /**
     * Lo de la caja propia de alguien empieza el día en que se volvió
     * independiente: lo de antes sigue en la caja de su tienda.
     */
    public static function desdeQueEsPropia($q, int $usuarioId, string $colFecha = 'created_at')
    {
        if (! self::hayDesde()) return $q;
        $desde = Usuario::where('id', $usuarioId)->where('independiente', true)->value('independiente_desde');
        return $desde ? $q->where($colFecha, '>=', $desde) : $q;
    }

    /** ¿Ya existe la anulación de movimientos manuales? (pruebas con esquemas a mano) */
    private static function hayAnulacion(): bool
    {
        return Esquema::columna('caja_movimientos', 'anulado_at');
    }

    /** Solo los movimientos manuales que suman: un anulado ya no cuenta. */
    private static function vigentes($q)
    {
        return self::hayAnulacion() ? $q->whereNull('anulado_at') : $q;
    }

    /**
     * Pagos en efectivo que entraron a la caja de una tienda.
     *
     * Manda la tienda donde se recibió el dinero, no la de la orden: el cliente
     * puede abonar en otra sede. Los pagos anteriores a que existiera ese campo
     * caen a la tienda de su orden, que es lo que se asumía entonces.
     *
     * Lo cobrado al entregar no cuenta (ver Pago::scopeEntraACaja).
     *
     * Incluye las devoluciones de plata en efectivo (pagos negativos `tipo =
     * reembolso`): restan. Ver filaDePago para cómo se muestran.
     *
     * Va en un solo sitio a propósito: el saldo, la lista de movimientos y el
     * resumen por tienda deben filtrar igual o el total no cuadra con el detalle.
     * El asistente (AgentService) también lo usa.
     */
    public static function efectivoDeTienda(int $tiendaId)
    {
        return Pago::entraACaja()
            ->where(fn($q) => $q->where('tienda_id', $tiendaId)
                ->orWhere(fn($q2) => $q2->whereNull('tienda_id')
                    ->whereHas('orden', fn($q3) => $q3->where('tienda_id', $tiendaId))))
            // Quien lleva caja propia responde por su dinero y lo ve ahí.
            // Contarlo también en la caja de una tienda mostraría la misma
            // plata en dos lugares.
            ->whereDoesntHave('vendedor', fn($q) => self::esDeCajaPropia($q, 'pagos.created_at'));
    }

    /**
     * Movimientos manuales de la caja de una tienda que suman (sin los anulados).
     *
     * Deja por fuera a quien lleva caja propia: su sede está guardada en el
     * movimiento porque la columna no admite nulos, pero su plata es suya y ya
     * se cuenta en su caja. Sin este filtro el mismo egreso salía dos veces —
     * de la caja de Henry y de la de Bodega Fábrica, por ejemplo.
     *
     * Es el mismo criterio que usa efectivoDeTienda() con los pagos.
     */
    public static function movimientosDeTienda(int $tiendaId)
    {
        return self::vigentes(self::movimientosDeTiendaConAnulados($tiendaId));
    }

    /** Lo mismo, con los anulados: la lista los muestra tachados. */
    private static function movimientosDeTiendaConAnulados(int $tiendaId)
    {
        return CajaMovimiento::where('tienda_id', $tiendaId)
            ->whereDoesntHave('usuario', fn($q) => self::esDeCajaPropia($q, 'caja_movimientos.created_at'));
    }

    /**
     * Cómo se ve un pago en la lista de la caja.
     *
     * Una devolución de plata (pago negativo `tipo = reembolso`, de Devoluciones,
     * Garantías o "Devolver plata") salía como "Venta efectivo #4300" en verde
     * con "+$-200.000": la caja bajaba y nadie sabía por qué (usuario,
     * 2026-11-23). Ahora es "Devolución" con su motivo.
     */
    public static function filaDePago(Pago $p): array
    {
        $ref = $p->orden?->referencia ?? ('#' . $p->orden_id);
        $esDevolucion = (float) $p->monto < 0 || $p->tipo === 'reembolso';

        return [
            'id'              => 'pago_' . $p->id,
            'tipo'            => $esDevolucion ? 'devolucion' : 'ingreso_venta',
            'monto'           => abs((float) $p->monto),
            'concepto'        => $esDevolucion ? 'Devolución de plata ' . $ref : 'Venta efectivo ' . $ref,
            'descripcion'     => $p->notas,
            'comprobante_url' => null,
            'usuario'         => $p->vendedor?->nombre,
            'fecha'           => $p->created_at,
            'metodo'          => $p->metodo,
            'tipo_pago'       => $p->tipo,
            'orden_id'        => $p->orden_id,
        ];
    }

    private static function filaDeMovimiento(CajaMovimiento $m): array
    {
        return [
            'id'              => 'mov_' . $m->id,
            'tipo'            => $m->tipo,
            'monto'           => (float) $m->monto,
            'concepto'        => $m->concepto,
            'descripcion'     => $m->descripcion,
            'comprobante_url' => $m->comprobante_url,
            'usuario'         => $m->usuario?->nombre,
            'fecha'           => $m->created_at,
            'metodo'          => null,
            'tipo_pago'       => null,
            'anulado'         => (bool) ($m->anulado_at ?? false),
            'anulado_at'      => $m->anulado_at ?? null,
            'anulado_por'     => $m->anulado_at ? $m->anuladoPor?->nombre : null,
            'motivo_anulacion' => $m->motivo_anulacion ?? null,
        ];
    }

    /**
     * Un cambio de un pago viejo (corrección o borrado). No suma: el saldo ya
     * lo trae; está para que se sepa por qué subió o bajó.
     */
    private static function filaDeBitacora(CajaBitacora $b): array
    {
        return [
            'id'              => 'bit_' . $b->id,
            'tipo'            => 'correccion',
            'monto'           => (float) $b->efecto,
            'concepto'        => $b->concepto,
            'descripcion'     => $b->descripcion,
            'comprobante_url' => null,
            'usuario'         => $b->usuario?->nombre,
            'fecha'           => $b->created_at,
            'metodo'          => null,
            'tipo_pago'       => null,
            'motivo'          => $b->motivo,
            'orden_id'        => $b->orden_id,
            'no_suma'         => true,
        ];
    }

    private static function bitacora(?int $tiendaId, ?int $usuarioId, int $limite, ?array $rango = null)
    {
        if (! Esquema::tabla('caja_bitacora')) return collect();

        return CajaBitacora::with('usuario:id,nombre')
            ->when($rango, fn($q) => $q->whereBetween('created_at', $rango))
            ->when($usuarioId, fn($q) => $q->where('caja_usuario_id', $usuarioId))
            ->when(! $usuarioId, fn($q) => $q->where('tienda_id', $tiendaId)->whereNull('caja_usuario_id'))
            ->latest()->limit($limite)->get()
            ->map(fn($b) => self::filaDeBitacora($b));
    }

    private static function conAnulador($q)
    {
        return self::hayAnulacion() ? $q->with('anuladoPor:id,nombre') : $q;
    }

    private const SQL_ENTRADAS_Y_SALIDAS = 'COALESCE(SUM(CASE WHEN pagos.monto > 0 THEN pagos.monto ELSE 0 END), 0) AS entradas,'
        . ' COALESCE(SUM(CASE WHEN pagos.monto < 0 THEN pagos.monto ELSE 0 END), 0) AS salidas';

    /**
     * partirVentas(efectivoDeTienda()) de todas las tiendas en una consulta: el
     * pago es de la tienda donde se recibió y, los viejos sin ese dato, de la de
     * su orden. Mismo filtro que efectivoDeTienda(): si cambia uno, cambia el otro.
     *
     * @return \Illuminate\Support\Collection<int, object> [tienda_id => {entradas, salidas}]
     */
    private static function ventasPorTienda()
    {
        return Pago::entraACaja()
            ->leftJoin('ordenes as orden_del_pago', 'orden_del_pago.id', '=', 'pagos.orden_id')
            ->whereDoesntHave('vendedor', fn($q) => self::esDeCajaPropia($q, 'pagos.created_at'))
            ->toBase()
            ->groupByRaw('COALESCE(pagos.tienda_id, orden_del_pago.tienda_id)')
            ->selectRaw('COALESCE(pagos.tienda_id, orden_del_pago.tienda_id) AS caja_de, ' . self::SQL_ENTRADAS_Y_SALIDAS)
            ->get()->keyBy('caja_de');
    }

    /** Entradas por ventas (positivas) y devoluciones (lo que salió) por separado. */
    private static function partirVentas($pagos): array
    {
        $f = (clone $pagos)->toBase()->selectRaw(self::SQL_ENTRADAS_Y_SALIDAS)->first();
        return [(float) $f->entradas, abs((float) $f->salidas)];
    }

    /** El efectivo de la caja propia de alguien (desde que es independiente). */
    private static function pagosDeCajaPropia(int $userId)
    {
        return self::desdeQueEsPropia(Pago::entraACaja()->where('vendedor_id', $userId), $userId, 'pagos.created_at');
    }

    /** Sus ingresos y egresos manuales que suman (desde que es independiente). */
    private static function manualesDeCajaPropia(int $userId, bool $conAnulados = false)
    {
        $q = self::desdeQueEsPropia(CajaMovimiento::where('usuario_id', $userId), $userId, 'caja_movimientos.created_at');
        return $conAnulados ? $q : self::vigentes($q);
    }

    private function balancePorUsuario(int $userId): array
    {
        [$ingresoVentas, $devoluciones] = self::partirVentas(self::pagosDeCajaPropia($userId));
        $ingresoManual = self::manualesDeCajaPropia($userId)->where('tipo', 'ingreso_manual')->sum('monto');
        $egresos       = self::manualesDeCajaPropia($userId)->where('tipo', 'egreso')->sum('monto');

        return [
            'tienda_id'      => null,
            'balance'        => (float) ($ingresoVentas - $devoluciones + $ingresoManual - $egresos),
            'ingreso_ventas' => (float) $ingresoVentas,
            'devoluciones'   => (float) $devoluciones,
            'ingreso_manual' => (float) $ingresoManual,
            'egresos'        => (float) $egresos,
        ];
    }

    public function balance(Request $request)
    {
        $user = auth()->user();

        if ($this->llevaCajaPropia()) {
            return response()->json($this->balancePorUsuario($user->id));
        }

        if ($user->rol === 'supervisor' && $request->filled('ebanista_id')) {
            return response()->json($this->balancePorUsuario((int) $request->input('ebanista_id')));
        }

        $tiendaId = $this->tiendaId($request);

        if (! $tiendaId) {
            return response()->json([
                'tienda_id'      => null,
                'balance'        => 0,
                'ingreso_ventas' => 0,
                'devoluciones'   => 0,
                'ingreso_manual' => 0,
                'egresos'        => 0,
            ]);
        }

        [$ingresoVentas, $devoluciones] = self::partirVentas(self::efectivoDeTienda($tiendaId));

        $ingresoManual = self::movimientosDeTienda($tiendaId)
            ->where('tipo', 'ingreso_manual')
            ->sum('monto');

        $egresos = self::movimientosDeTienda($tiendaId)
            ->where('tipo', 'egreso')
            ->sum('monto');

        return response()->json([
            'tienda_id'      => $tiendaId,
            'balance'        => (float) ($ingresoVentas - $devoluciones + $ingresoManual - $egresos),
            'ingreso_ventas' => (float) $ingresoVentas,
            'devoluciones'   => (float) $devoluciones,
            'ingreso_manual' => (float) $ingresoManual,
            'egresos'        => (float) $egresos,
        ]);
    }

    private const RELACIONES_PAGO = [
        'vendedor:id,nombre',
        // Para mostrar "#4261" o "FV2-1" en vez del id interno de la tabla
        'orden:id,numero_orden,serie,serie_numero,cotizacion_numero,estado',
    ];

    private function movimientosPorUsuario(int $userId, int $limite, ?array $rango = null): \Illuminate\Support\Collection
    {
        $pagos = self::pagosDeCajaPropia($userId)->with(self::RELACIONES_PAGO)
            ->when($rango, fn($q) => $q->whereBetween('created_at', $rango))
            ->latest()->limit($limite)->get()
            ->map(fn($p) => self::filaDePago($p));

        $manuales = self::conAnulador(self::manualesDeCajaPropia($userId, true)->with('usuario:id,nombre'))
            ->when($rango, fn($q) => $q->whereBetween('created_at', $rango))
            ->latest()->limit($limite)->get()
            ->map(fn($m) => self::filaDeMovimiento($m));

        return collect($pagos)->merge($manuales)->merge(self::bitacora(null, $userId, $limite, $rango))
            ->sortByDesc('fecha')->values();
    }

    public function movimientos(Request $request)
    {
        $user   = auth()->user();
        $limite = min((int) $request->input('limite', 60), 200);

        // Filtro de fechas (usuario, 2026-12-22: "la lista trae solo los últimos
        // 60"). Con días escogidos trae todo lo de esos días, hasta 1.000 de cada
        // cosa; los días son de Colombia (RangoFechas::utc).
        $request->validate([
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d|after_or_equal:desde',
        ]);
        $rango = null;
        if ($request->filled('desde') || $request->filled('hasta')) {
            $desde  = $request->input('desde') ?: $request->input('hasta');
            $hasta  = $request->input('hasta') ?: RangoFechas::hoyTexto();
            $rango  = RangoFechas::utc($desde, $hasta);
            $limite = 1000;
        }

        if ($this->llevaCajaPropia()) {
            return response()->json($this->movimientosPorUsuario($user->id, $limite, $rango));
        }

        if ($user->rol === 'supervisor' && $request->filled('ebanista_id')) {
            return response()->json($this->movimientosPorUsuario((int) $request->input('ebanista_id'), $limite, $rango));
        }

        $tiendaId = $this->tiendaId($request);

        if (! $tiendaId) {
            return response()->json([]);
        }

        $pagos = self::efectivoDeTienda($tiendaId)
            ->with(self::RELACIONES_PAGO)
            ->when($rango, fn($q) => $q->whereBetween('pagos.created_at', $rango))
            ->latest()
            ->limit($limite)
            ->get()
            ->map(fn($p) => self::filaDePago($p));

        // Mismo filtro que el saldo (más los anulados, que se ven tachados y no suman).
        $manuales = self::conAnulador(self::movimientosDeTiendaConAnulados($tiendaId)->with('usuario:id,nombre'))
            ->when($rango, fn($q) => $q->whereBetween('caja_movimientos.created_at', $rango))
            ->latest()
            ->limit($limite)
            ->get()
            ->map(fn($m) => self::filaDeMovimiento($m));

        $todos = collect($pagos)
            ->merge($manuales)
            ->merge(self::bitacora($tiendaId, null, $limite, $rango))
            ->sortByDesc('fecha')
            ->values();

        return response()->json($todos);
    }

    public function registrarMovimiento(Request $request)
    {
        $request->validate([
            'tipo'            => 'required|in:ingreso_manual,egreso',
            'monto'           => 'required|numeric|min:0.01',
            'concepto'        => 'required|string|max:255',
            'descripcion'     => 'nullable|string|max:1000',
            'comprobante_url' => 'nullable|string|max:2048',
            'tienda_id'       => 'nullable|integer|exists:tiendas,id',
        ]);

        // La columna tienda_id no admite nulos, así que a quien lleva caja
        // propia se le sigue guardando su sede. Lo que evita el doble conteo es
        // que las consultas de la caja de tienda excluyen a esas personas
        // (ver movimientosDeTienda), igual que ya se hacía con los pagos.
        $tiendaId = $this->llevaCajaPropia()
            ? (auth()->user()->tienda_default_id ?? null)
            : $this->tiendaId($request);

        if (! $this->llevaCajaPropia() && ! $tiendaId) {
            return response()->json(['message' => 'Usuario sin tienda asignada.'], 422);
        }

        $movimiento = CajaMovimiento::create([
            'tienda_id'       => $tiendaId,
            'usuario_id'      => auth()->id(),
            'tipo'            => $request->tipo,
            'monto'           => $request->monto,
            'concepto'        => $request->concepto,
            'descripcion'     => $request->descripcion,
            'comprobante_url' => $request->comprobante_url,
        ]);

        return response()->json(
            $movimiento->load('usuario:id,nombre'),
            201
        );
    }

    /**
     * DELETE /caja/movimiento/{id} — anula un ingreso o egreso manual.
     *
     * Antes se borraba de verdad: la caja cambiaba y no quedaba ni que había
     * existido. Ahora deja de sumar y se sigue viendo tachado, con quién lo
     * anuló, cuándo y por qué.
     */
    public function eliminarMovimiento(Request $request, int $id)
    {
        $data = $request->validate([
            'motivo' => 'nullable|string|max:500',
        ]);

        $mov = CajaMovimiento::findOrFail($id);

        if (! self::hayAnulacion()) {
            $mov->delete();
            return response()->noContent();
        }

        if ($mov->anulado_at) {
            return response()->json(['message' => 'Ese movimiento ya estaba anulado.'], 422);
        }
        // El efectivo recibido de entregas baja lo que esa persona trae: anularlo
        // aquí la dejaría debiendo una plata que ya entregó.
        if (Esquema::tabla('efectivo_entregas_recibido')
            && DB::table('efectivo_entregas_recibido')->where('caja_movimiento_id', $mov->id)->exists()) {
            return response()->json(['message' => 'Es efectivo recibido de entregas: no se anula. Si se anotó mal, registra un egreso con el motivo.'], 422);
        }

        $mov->forceFill([
            'anulado_at'       => now(),
            'anulado_por_id'   => auth()->id(),
            'motivo_anulacion' => isset($data['motivo']) ? trim($data['motivo']) ?: null : null,
        ])->save();

        return response()->noContent();
    }

    public function resumenTiendas()
    {
        // La sede de los independientes no es una caja: su plata está en la
        // caja personal de cada uno, que se lista aparte más abajo.
        $tiendas = Tienda::where('activa', true)->where('es_independientes', false)->get();

        // Los movimientos manuales de todas las tiendas en UNA consulta (antes
        // eran dos por tienda), con el mismo filtro que movimientosDeTienda().
        $manuales = self::vigentes(CajaMovimiento::whereIn('tienda_id', $tiendas->pluck('id')))
            ->whereDoesntHave('usuario', fn($q) => self::esDeCajaPropia($q, 'caja_movimientos.created_at'))
            ->whereIn('tipo', ['ingreso_manual', 'egreso'])
            ->groupBy('tienda_id', 'tipo')
            ->selectRaw('tienda_id, tipo, SUM(monto) AS total')
            ->get()
            ->mapWithKeys(fn ($f) => [$f->tienda_id . '|' . $f->tipo => $f->total]);

        $ventas = self::ventasPorTienda();
        $resumen = $tiendas->map(function ($tienda) use ($manuales, $ventas) {
            $ingresoVentas = (float) ($ventas[$tienda->id]->entradas ?? 0);
            $devoluciones  = abs((float) ($ventas[$tienda->id]->salidas ?? 0));


            $ingresoManual = $manuales[$tienda->id . '|ingreso_manual'] ?? 0;
            $egresos       = $manuales[$tienda->id . '|egreso'] ?? 0;

            return [
                'tienda_id'      => $tienda->id,
                'usuario_id'     => null,
                'tienda_nombre'  => $tienda->nombre,
                // La fábrica no es una sede de venta al público: se marca para
                // poder distinguirla al comparar tiendas.
                'es_fabrica'     => (bool) $tienda->es_fabrica,
                'es_independiente' => false,
                'balance'        => (float) ($ingresoVentas - $devoluciones + $ingresoManual - $egresos),
                'ingreso_ventas' => (float) $ingresoVentas,
                'devoluciones'   => (float) $devoluciones,
                'ingreso_manual' => (float) $ingresoManual,
                'egresos'        => (float) $egresos,
            ];
        });

        // Una fila por cada quien lleva caja propia: su plata no está en
        // ninguna tienda, pero tiene que poder compararse igual que las demás.
        $propias = \App\Models\Usuario::where('activo', true)
            ->where(fn($q) => self::esDeCajaPropia($q))
            ->orderBy('nombre')
            ->get()
            ->map(function ($u) {
                $b = $this->balancePorUsuario($u->id);
                return [
                    'tienda_id'      => null,
                    'usuario_id'     => $u->id,
                    'tienda_nombre'  => $u->nombre,
                    'es_fabrica'     => false,
                    'es_independiente' => true,
                    'balance'        => $b['balance'],
                    'ingreso_ventas' => $b['ingreso_ventas'],
                    'devoluciones'   => $b['devoluciones'],
                    'ingreso_manual' => $b['ingreso_manual'],
                    'egresos'        => $b['egresos'],
                ];
            });

        return response()->json($resumen->concat($propias)->values());
    }
    // ── Cierre diario con arqueo (usuario, 2026-12-22) ──────────────────────
    //
    // "Se abre con una base, al cerrar se cuenta el efectivo y queda la
    // diferencia; un día cerrado no se mueve." El saldo de la caja se sigue
    // sumando con los pagos de cada momento (corregir uno viejo lo mueve), así
    // que cada sesión guarda una foto del saldo del sistema al abrir y al
    // cerrar. Lo esperado al cerrar es:
    //
    //     base + (saldo del sistema ahora − saldo del sistema al abrir)
    //
    // Todo lo que cambió mientras la caja estuvo abierta —una venta, un egreso,
    // la corrección de un pago de octubre— cuenta en esta sesión, y lo ya
    // cerrado queda con sus cifras guardadas. Abrir o no abrir no frena ninguna
    // venta: es para contar la plata, no para dejar cobrar.

    /**
     * El saldo de una caja según el sistema: el efectivo de los pagos más los
     * ingresos menos los egresos manuales, desde siempre. Es la misma cuenta
     * que `balance`; la usan las sesiones de caja.
     */
    public static function saldoSistema(?int $tiendaId, ?int $usuarioId): float
    {
        if ($usuarioId) {
            $pagos   = (float) self::pagosDeCajaPropia($usuarioId)->sum('monto');
            $manual  = fn () => self::manualesDeCajaPropia($usuarioId);
        } elseif ($tiendaId) {
            $pagos   = (float) self::efectivoDeTienda($tiendaId)->sum('monto');
            $manual  = fn () => self::movimientosDeTienda($tiendaId);
        } else {
            return 0.0;
        }

        return round($pagos
            + (float) $manual()->where('tipo', 'ingreso_manual')->sum('monto')
            - (float) $manual()->where('tipo', 'egreso')->sum('monto'), 2);
    }

    /** De qué caja se habla: [tienda_id, usuario_id de caja propia]. */
    private function cajaPedida(Request $request): array
    {
        $user = auth()->user();
        if ($this->llevaCajaPropia()) return [null, (int) $user->id];
        if ($user->rol === 'supervisor' && $request->filled('ebanista_id')) {
            return [null, (int) $request->input('ebanista_id')];
        }
        return [$this->tiendaId($request), null];
    }

    private static function hayCierres(): bool
    {
        return Esquema::tabla('caja_cierres');
    }

    private static function filaDeCierre(CajaCierre $c, ?float $saldoAhora = null): array
    {
        $abierta = $c->cerrada_at === null;
        $movido  = $abierta && $saldoAhora !== null
            ? round($saldoAhora - (float) $c->saldo_sistema_apertura, 2)
            : ($c->saldo_sistema_cierre !== null ? round((float) $c->saldo_sistema_cierre - (float) $c->saldo_sistema_apertura, 2) : null);

        return [
            'id'                => $c->id,
            'fecha'             => $c->fecha?->toDateString(),
            'abierta'           => $abierta,
            'base'              => (float) $c->base,
            'contado_anterior'  => $c->contado_anterior !== null ? (float) $c->contado_anterior : null,
            'movido'            => $movido,
            'esperado'          => $abierta
                ? ($movido !== null ? round((float) $c->base + $movido, 2) : null)
                : (float) $c->esperado,
            'contado'           => $c->contado !== null ? (float) $c->contado : null,
            'diferencia'        => $c->diferencia !== null ? (float) $c->diferencia : null,
            'abierta_por'       => $c->abiertaPor?->nombre,
            'abierta_at'        => $c->abierta_at,
            'cerrada_por'       => $c->cerradaPor?->nombre,
            'cerrada_at'        => $c->cerrada_at,
            'notas_apertura'    => $c->notas_apertura,
            'notas_cierre'      => $c->notas_cierre,
            // Abierta desde un día anterior: se le olvidó cerrar.
            'de_otro_dia'       => $abierta && $c->fecha && $c->fecha->toDateString() < RangoFechas::hoyTexto(),
        ];
    }

    /**
     * GET /caja/sesion — la sesión abierta (con lo que se espera encontrar
     * ahora), el último cierre y la base que se sugiere para abrir.
     */
    public function sesion(Request $request)
    {
        if (! self::hayCierres()) return response()->json(['disponible' => false]);

        [$tiendaId, $usuarioId] = $this->cajaPedida($request);
        if (! $tiendaId && ! $usuarioId) return response()->json(['disponible' => false]);

        $saldo   = self::saldoSistema($tiendaId, $usuarioId);
        $relac   = ['abiertaPor:id,nombre', 'cerradaPor:id,nombre'];
        $abierta = CajaCierre::with($relac)->deLaCaja($tiendaId, $usuarioId)->whereNull('cerrada_at')->latest('id')->first();
        $ultimo  = CajaCierre::with($relac)->deLaCaja($tiendaId, $usuarioId)->whereNotNull('cerrada_at')->latest('cerrada_at')->first();

        // Lo que debería haber en el cajón al abrir: lo contado la última vez
        // más lo que se movió desde ese cierre (una venta a las 7 p. m.).
        $sugerida = $ultimo
            ? round((float) $ultimo->contado + ($saldo - (float) $ultimo->saldo_sistema_cierre), 2)
            : null;

        return response()->json([
            'disponible'     => true,
            'tienda_id'      => $tiendaId,
            'usuario_id'     => $usuarioId,
            'abierta'        => $abierta ? self::filaDeCierre($abierta, $saldo) : null,
            'ultimo_cierre'  => $ultimo ? self::filaDeCierre($ultimo) : null,
            'base_sugerida'  => $sugerida,
        ]);
    }

    /** POST /caja/abrir — abre la caja con la base que hay en el cajón. */
    public function abrir(Request $request)
    {
        if (! self::hayCierres()) return response()->json(['message' => 'El cierre de caja todavía no está activo.'], 422);

        $data = $request->validate([
            'base'   => 'required|numeric|min:0',
            'notas'  => 'nullable|string|max:1000',
        ], ['base.required' => 'Escribe con cuánto efectivo arranca la caja.']);

        [$tiendaId, $usuarioId] = $this->cajaPedida($request);
        if (! $tiendaId && ! $usuarioId) return response()->json(['message' => 'Usuario sin tienda asignada.'], 422);

        $sesion = DB::transaction(function () use ($tiendaId, $usuarioId, $data) {
            $yaAbierta = CajaCierre::deLaCaja($tiendaId, $usuarioId)->whereNull('cerrada_at')->lockForUpdate()->first();
            if ($yaAbierta) {
                abort(response()->json(['message' => 'La caja ya está abierta (desde el ' . $yaAbierta->fecha?->format('d/m') . ').'], 422));
            }
            $ultimo = CajaCierre::deLaCaja($tiendaId, $usuarioId)->whereNotNull('cerrada_at')->latest('cerrada_at')->first();

            // Si la base no es lo que debería haber en el cajón (lo contado la
            // última vez más lo que se movió desde entonces), la plata se movió
            // por fuera del sistema: se pide decir por qué.
            if ($ultimo) {
                $sugerida = round((float) $ultimo->contado + (self::saldoSistema($tiendaId, $usuarioId) - (float) $ultimo->saldo_sistema_cierre), 2);
                if (abs((float) $data['base'] - $sugerida) >= 1 && empty(trim((string) ($data['notas'] ?? '')))) {
                    abort(response()->json([
                        'message' => 'Según el último cierre deberían ser $' . number_format($sugerida, 0, ',', '.') . ': escribe por qué la base es distinta.',
                        'errors'  => ['notas' => ['Explica la diferencia.']],
                    ], 422));
                }
            }

            return CajaCierre::create([
                'tienda_id'              => $usuarioId ? null : $tiendaId,
                'caja_usuario_id'        => $usuarioId,
                'fecha'                  => RangoFechas::hoyTexto(),
                'base'                   => round((float) $data['base'], 2),
                'contado_anterior'       => $ultimo?->contado,
                'saldo_sistema_apertura' => self::saldoSistema($tiendaId, $usuarioId),
                'abierta_por_id'         => auth()->id(),
                'abierta_at'             => now(),
                'notas_apertura'         => isset($data['notas']) ? (trim($data['notas']) ?: null) : null,
            ]);
        });

        return response()->json(self::filaDeCierre($sesion->load('abiertaPor:id,nombre'), self::saldoSistema($tiendaId, $usuarioId)), 201);
    }

    /**
     * POST /caja/cerrar — se cuenta el efectivo y queda la diferencia.
     * Con diferencia se pide la explicación y se avisa a los supervisores.
     */
    public function cerrar(Request $request)
    {
        if (! self::hayCierres()) return response()->json(['message' => 'El cierre de caja todavía no está activo.'], 422);

        $data = $request->validate([
            'contado' => 'required|numeric|min:0',
            'notas'   => 'nullable|string|max:1000',
        ], ['contado.required' => 'Escribe cuánto efectivo hay en la caja.']);

        [$tiendaId, $usuarioId] = $this->cajaPedida($request);

        $sesion = DB::transaction(function () use ($tiendaId, $usuarioId, $data) {
            $sesion = CajaCierre::deLaCaja($tiendaId, $usuarioId)->whereNull('cerrada_at')->lockForUpdate()->latest('id')->first();
            if (! $sesion) abort(response()->json(['message' => 'La caja no está abierta.'], 422));

            $saldo      = self::saldoSistema($tiendaId, $usuarioId);
            $esperado   = round((float) $sesion->base + ($saldo - (float) $sesion->saldo_sistema_apertura), 2);
            $contado    = round((float) $data['contado'], 2);
            $diferencia = round($contado - $esperado, 2);
            $notas      = isset($data['notas']) ? (trim($data['notas']) ?: null) : null;

            if (abs($diferencia) >= 1 && ! $notas) {
                abort(response()->json([
                    'message'  => 'Hay una diferencia de $' . number_format($diferencia, 0, ',', '.') . ': escribe qué pasó.',
                    'esperado' => $esperado,
                    'errors'   => ['notas' => ['Explica la diferencia.']],
                ], 422));
            }

            $sesion->update([
                'saldo_sistema_cierre' => $saldo,
                'esperado'             => $esperado,
                'contado'              => $contado,
                'diferencia'           => $diferencia,
                'cerrada_por_id'       => auth()->id(),
                'cerrada_at'           => now(),
                'notas_cierre'         => $notas,
            ]);
            return $sesion;
        });

        if (abs((float) $sesion->diferencia) >= 1) {
            $caja = $usuarioId
                ? ('la caja de ' . (\App\Models\Usuario::find($usuarioId)?->nombre ?? 'un independiente'))
                : ('la caja de ' . (Tienda::find($tiendaId)?->nombre ?? 'una tienda'));
            $dif  = (float) $sesion->diferencia;
            NotificacionService::crear(
                'caja_descuadre',
                ($dif < 0 ? 'Faltante' : 'Sobrante') . ' en ' . $caja,
                auth()->user()->nombre . ' cerró ' . $caja . ' con $' . number_format(abs($dif), 0, ',', '.')
                    . ($dif < 0 ? ' de menos' : ' de más') . ' (se esperaban $' . number_format((float) $sesion->esperado, 0, ',', '.')
                    . ' y se contaron $' . number_format((float) $sesion->contado, 0, ',', '.') . '). ' . $sesion->notas_cierre,
                ['caja_cierre_id' => $sesion->id, 'tienda_id' => $tiendaId],
            );
        }

        return response()->json(self::filaDeCierre($sesion->load(['abiertaPor:id,nombre', 'cerradaPor:id,nombre'])));
    }

    /** GET /caja/cierres — las sesiones de esta caja, la más nueva primero. */
    public function cierres(Request $request)
    {
        if (! self::hayCierres()) return response()->json([]);
        [$tiendaId, $usuarioId] = $this->cajaPedida($request);

        return response()->json(
            CajaCierre::with(['abiertaPor:id,nombre', 'cerradaPor:id,nombre'])
                ->deLaCaja($tiendaId, $usuarioId)
                ->latest('id')->limit(min((int) $request->input('limite', 60), 200))->get()
                ->map(fn ($c) => self::filaDeCierre($c, $c->cerrada_at ? null : self::saldoSistema($tiendaId, $usuarioId)))
                ->values()
        );
    }
    // ── Efectivo de entregas / caja del conductor (usuario, 2026-12-22) ─────
    //
    // APAGADO de fábrica (Gestión → Ajustes): el efectivo que cobra el
    // conductor no entra a ninguna caja, "la pueden dar por ahí para la
    // gasolina u otras cosas". Prendido, lo que cada quien cobró al entregar
    // (desde el día en que se prendió) queda a su cargo hasta que lo entrega
    // en una tienda: quien lo recibe lo anota en su caja y le baja el saldo.

    private static function hayEfectivoDeEntregas(): bool
    {
        return \App\Support\AjustesSistema::cajaConductor() && Esquema::tabla('efectivo_entregas_recibido');
    }

    /** Lo cobrado en efectivo al entregar desde que se prendió, por persona. */
    private static function cobradoEnEntregas(?int $usuarioId = null)
    {
        $desde = \App\Support\AjustesSistema::cajaConductorDesde() ?? RangoFechas::hoyTexto();
        $inicio = \Illuminate\Support\Carbon::parse($desde, RangoFechas::TZ_NEGOCIO)->startOfDay()->utc();

        return Pago::query()
            ->where('metodo', 'efectivo')
            ->whereNotNull('despacho_item_id')
            ->whereNotNull('vendedor_id')
            ->where('created_at', '>=', $inicio)
            ->when($usuarioId, fn ($q) => $q->where('vendedor_id', $usuarioId));
    }

    /** Lo que cada persona tiene por entregar: [usuario_id => saldo]. */
    public static function saldosDeEntregas(?int $usuarioId = null): array
    {
        $cobrado = self::cobradoEnEntregas($usuarioId)
            ->groupBy('vendedor_id')->selectRaw('vendedor_id, SUM(monto) AS total')
            ->pluck('total', 'vendedor_id');
        $entregado = DB::table('efectivo_entregas_recibido')
            ->when($usuarioId, fn ($q) => $q->where('usuario_id', $usuarioId))
            ->groupBy('usuario_id')->selectRaw('usuario_id, SUM(monto) AS total')
            ->pluck('total', 'usuario_id');

        $saldos = [];
        foreach ($cobrado as $uid => $total) {
            $saldos[(int) $uid] = round((float) $total - (float) ($entregado[$uid] ?? 0), 2);
        }
        foreach ($entregado as $uid => $total) {
            if (! isset($saldos[(int) $uid])) $saldos[(int) $uid] = round(-(float) $total, 2);
        }
        return $saldos;
    }

    /** GET /caja/efectivo-de-entregas — quién trae efectivo de entregas. */
    public function efectivoDeEntregas()
    {
        if (! self::hayEfectivoDeEntregas()) return response()->json(['activo' => false, 'personas' => []]);

        $saldos  = array_filter(self::saldosDeEntregas(), fn ($s) => $s >= 1);
        $nombres = \App\Models\Usuario::whereIn('id', array_keys($saldos))->pluck('nombre', 'id');

        return response()->json([
            'activo'   => true,
            'personas' => collect($saldos)->map(fn ($s, $uid) => [
                'usuario_id' => (int) $uid,
                'nombre'     => $nombres[$uid] ?? 'Usuario',
                'saldo'      => $s,
            ])->sortByDesc('saldo')->values(),
        ]);
    }

    /** POST /caja/recibir-efectivo — la tienda recibe el efectivo de entregas de alguien. */
    public function recibirEfectivoDeEntregas(Request $request)
    {
        if (! self::hayEfectivoDeEntregas()) {
            return response()->json(['message' => 'La caja del conductor está apagada (Gestión → Ajustes).'], 422);
        }
        $data = $request->validate([
            'usuario_id' => 'required|integer|exists:usuarios,id',
            'monto'      => 'required|numeric|min:1',
            'notas'      => 'nullable|string|max:1000',
        ]);
        if ($this->llevaCajaPropia()) {
            return response()->json(['message' => 'El efectivo de entregas se recibe en la caja de una tienda.'], 422);
        }
        $tiendaId = $this->tiendaId($request);
        if (! $tiendaId) return response()->json(['message' => 'Usuario sin tienda asignada.'], 422);

        $quien = \App\Models\Usuario::findOrFail($data['usuario_id']);

        $fila = DB::transaction(function () use ($data, $quien, $tiendaId) {
            // Se bloquea a la persona: dos tiendas que reciben al tiempo no
            // pueden pasarse de lo que trae.
            \App\Models\Usuario::whereKey($quien->id)->lockForUpdate()->first();
            $saldo = self::saldosDeEntregas($quien->id)[$quien->id] ?? 0;
            $monto = round((float) $data['monto'], 2);
            if ($monto > $saldo + 0.01) {
                abort(response()->json([
                    'message' => "{$quien->nombre} solo tiene $" . number_format(max(0, $saldo), 0, ',', '.') . ' de entregas por entregar.',
                ], 422));
            }

            $notas = isset($data['notas']) ? (trim($data['notas']) ?: null) : null;
            $mov = CajaMovimiento::create([
                'tienda_id'   => $tiendaId,
                'usuario_id'  => auth()->id(),
                'tipo'        => 'ingreso_manual',
                'monto'       => $monto,
                'concepto'    => "Efectivo de entregas de {$quien->nombre}",
                'descripcion' => $notas,
            ]);
            $id = DB::table('efectivo_entregas_recibido')->insertGetId([
                'usuario_id'         => $quien->id,
                'tienda_id'          => $tiendaId,
                'recibido_por_id'    => auth()->id(),
                'monto'              => $monto,
                'notas'              => $notas,
                'caja_movimiento_id' => $mov->id,
                'created_at'         => now(),
                'updated_at'         => now(),
            ]);
            return ['id' => $id, 'monto' => $monto, 'saldo' => round($saldo - $monto, 2)];
        });

        return response()->json([
            'message' => "Listo: entraron $" . number_format($fila['monto'], 0, ',', '.') . " a la caja. A {$quien->nombre} le quedan $"
                . number_format(max(0, $fila['saldo']), 0, ',', '.') . ' por entregar.',
            'saldo'   => $fila['saldo'],
        ], 201);
    }

    /** GET /mi-efectivo-de-entregas — lo que trae quien cobró al entregar. */
    public function miEfectivoDeEntregas()
    {
        if (! self::hayEfectivoDeEntregas()) return response()->json(['activo' => false]);
        $uid = (int) auth()->id();

        return response()->json([
            'activo'    => true,
            'saldo'     => self::saldosDeEntregas($uid)[$uid] ?? 0,
            'cobros'    => self::cobradoEnEntregas($uid)->with('orden:id,numero_orden,serie,serie_numero,cotizacion_numero,estado')
                ->latest()->limit(20)->get()
                ->map(fn ($p) => ['orden' => $p->orden?->referencia, 'monto' => (float) $p->monto, 'fecha' => $p->created_at])->values(),
            'entregado' => DB::table('efectivo_entregas_recibido as e')
                ->leftJoin('tiendas as t', 't.id', '=', 'e.tienda_id')
                ->leftJoin('usuarios as u', 'u.id', '=', 'e.recibido_por_id')
                ->where('e.usuario_id', $uid)->orderByDesc('e.id')->limit(10)
                ->get(['e.monto', 'e.created_at as fecha', 't.nombre as tienda', 'u.nombre as recibio']),
        ]);
    }
}
