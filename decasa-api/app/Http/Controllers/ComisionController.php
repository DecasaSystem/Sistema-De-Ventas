<?php

namespace App\Http\Controllers;

use App\Models\Comision;
use App\Models\MetaTienda;
use App\Models\Orden;
use App\Models\Tienda;
use App\Models\TiendaAsesor;
use App\Models\TiendaReemplazo;
use App\Models\Usuario;
use App\Services\AnticiposComision;
use App\Services\ComisionIndependientes;
use App\Services\ComprobanteBonificacion;
use App\Services\NotificacionService;
use App\Support\ReglasComision;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ComisionController extends Controller
{
    // Las tres cifras de abajo son solo el valor por defecto de su regla: el
    // cálculo no las lee directo, las pide a ReglasComision con el mes, la
    // tienda y la persona de cada comisión (docs/PROYECTO.md §6.10).

    /** Lo que se paga cuando no hay pool de por medio. */
    public const PORCENTAJE_DIRECTO = 0.05;

    /** El IVA se descuenta antes de sacar el % de una venta, no de una restauración. */
    public const IVA = 1.19;

    /**
     * Lo que se queda la franquicia de cada peso cobrado con datáfono.
     *
     * Baja la base de la comisión, no el valor de la orden: el cliente sigue
     * debiendo lo mismo, es la empresa la que recibe menos.
     */
    public const COSTO_TARJETA = 0.055;

    /**
     * Estados en los que una orden no es una venta y no debe comisionar:
     * los que nunca lo fueron, más la que se canceló después.
     */
    public const ESTADOS_SIN_VENTA = ['cancelado', ...Orden::ESTADOS_NO_COMERCIALES];

    // GET /api/comisiones
    public function index(Request $request)
    {
        $usuario    = $request->user();
        $vendedorId = $request->query('vendedor_id');
        $mes        = $request->query('mes');
        if ($mes !== null && ! preg_match('/^\d{4}-\d{2}$/', (string) $mes)) return response()->json(['message' => 'Mes inválido (YYYY-MM).'], 422);
        $estado     = $request->query('estado');

        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $query = Comision::with(['orden.pagos', self::conCliente(), 'vendedor:id,nombre', 'tienda:id,nombre', 'pagadaPor:id,nombre'])
            ->orderBy('fecha_disponible', 'asc');

        if ($vendedorId) $query->where('vendedor_id', $vendedorId);
        if ($mes)        $query->where('mes_venta', $mes);
        if ($estado)     $query->where('estado', $estado);

        $comisiones = $query->get();

        [$metas, $totalesTienda, $totalesVendedor] = $this->cargarTotales();
        $poolsTrimestrales = $this->cargarPoolsTrimestrales($metas, $totalesTienda);
        $hoy = self::hoy();

        $result = $this->conCuentaDeIndependientes(
            $comisiones->map(fn($c) => $this->enriquecer($c, $metas, $totalesTienda, $totalesVendedor, $poolsTrimestrales, $hoy))
        );

        // Sin la orden completa (con todos sus pagos y su cliente): la pantalla
        // y los Excel usan lo que enriquecer() ya sacó de ella (referencia,
        // cliente, lo pagado, la tarjeta). Era el 85 % de la respuesta: 2 MB
        // por mes, que en el celular se demoraban en bajar (2026-11-19).
        return response()->json($result->map(function ($f) {
            unset($f['orden']);
            return $f;
        })->values());
    }

    // GET /api/comisiones/vendedores
    public function vendedores(Request $request)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        // Del mes que se está viendo, no de todos. El selector decía "6
        // comisiones" mientras la pantalla, filtrada a un mes, mostraba 2.
        $mes = $request->query('mes');
        if ($mes !== null && ! preg_match('/^\d{4}-\d{2}$/', (string) $mes)) return response()->json(['message' => 'Mes inválido (YYYY-MM).'], 422);

        // Y con el estado calculado, no el guardado. El guardado solo se pone
        // al día cuando alguien pulsa Recalcular, así que al llegar el 20 el
        // selector decía "0 listas" con plata lista para pagar en la lista de
        // al lado. Quien paga se guía por ese contador.
        $comisiones = Comision::with(['orden.pagos', self::conCliente(), 'vendedor:id,nombre', 'tienda:id,nombre'])
            ->when($mes, fn ($q) => $q->where('mes_venta', $mes))
            ->get();

        if ($comisiones->isEmpty()) {
            return response()->json([]);
        }

        [$metas, $totalesTienda, $totalesVendedor] = $this->cargarTotales();
        $pools = $this->cargarPoolsTrimestrales($metas, $totalesTienda);
        $hoy   = self::hoy();

        $vendedores = $this->conCuentaDeIndependientes($comisiones
            ->map(fn ($c) => $this->enriquecer($c, $metas, $totalesTienda, $totalesVendedor, $pools, $hoy)))
            ->groupBy('vendedor_id')
            ->map(fn ($items) => [
                'id'        => (int) $items->first()['vendedor_id'],
                'nombre'    => $items->first()['vendedor_nombre'],
                'tienda'    => $items->first()['tienda_nombre'],
                'pendiente' => $items->where('estado_calculado', 'pendiente')->count(),
                'lista'     => $items->where('estado_calculado', 'lista')->count(),
                'pagada'    => $items->where('estado_calculado', 'pagada')->count(),
            ])
            ->sortBy('nombre')
            ->values();

        return response()->json($vendedores);
    }

    // POST /api/comisiones/{id}/pagar
    public function marcarPagada(Request $request, int $id)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $comision = Comision::with('vendedor:id,independiente')->findOrFail($id);

        if ($comision->estado === 'pagada') {
            return response()->json(['error' => 'Ya está pagada.'], 409);
        }

        // Un independiente no se paga renglón por renglón: lo suyo sale de sus
        // ventas más el bolsón de restauraciones, que no cuelga de ninguna
        // orden. Pagando suelto quedaba registrado otro monto.
        if ($comision->vendedor?->independiente) {
            return response()->json(['error' => 'A un independiente se le paga el mes completo desde su tarjeta, no orden por orden.'], 422);
        }

        if ($frenado = $this->frenarSiHayMesesAnteriores((int) $comision->vendedor_id, $comision->mes_venta)) {
            return $frenado;
        }

        // Poner al día los renglones del mes ANTES de pagar. La limpieza de
        // los que sobran —el de "no vendió" de alguien que después sí vendió—
        // solo corría al abrir el resumen, así que pagando desde otra pantalla
        // se podía pagar un renglón duplicado.
        $this->asegurarPartesDePool($comision->mes_venta);

        return $this->conCandado($comision->mes_venta, function () use ($id, $usuario) {
            // Dentro del candado se vuelve a leer: otro pudo pagarla o
            // borrarla mientras se esperaba.
            $comision = Comision::with('orden.pagos', 'tienda')->lockForUpdate()->find($id);

            if (! $comision) {
                return response()->json(['error' => 'Ese renglón ya no corresponde: vuelve a mirar el mes.'], 409);
            }
            if ($comision->estado === 'pagada') {
                return response()->json(['error' => 'Ya está pagada.'], 409);
            }

            // Calcular estado real en el momento del pago (no depender del campo guardado en BD)
            [$metas, $totalesTienda, $totalesVendedor] = $this->cargarTotales(self::mesesDelCalculo($comision->mes_venta));
            $poolsTrimestrales = $this->cargarPoolsTrimestrales($metas, $totalesTienda);
            $enriquecida = $this->enriquecer($comision, $metas, $totalesTienda, $totalesVendedor, $poolsTrimestrales, self::hoy());

            if ($enriquecida['estado_calculado'] !== 'lista') {
                return response()->json(['error' => 'La bonificación no está lista para pagar aún.'], 422);
            }

            $this->registrarPago($comision, $enriquecida, $usuario);

            // Liquidado el trimestre, se queda quieto.
            $this->cerrarTrimestre($comision, $poolsTrimestrales);

            self::anotar('pago', (int) $comision->tienda_id, $comision->mes_venta, [
                'comision_id' => $comision->id, 'vendedor_id' => (int) $comision->vendedor_id,
                'orden_id' => $comision->orden_id, 'monto' => (float) $enriquecida['monto_comision'],
                'forma_pago' => $enriquecida['forma_pago'],
            ]);

            $descontado = AnticiposComision::descontadoDe([$comision->id]);

            return response()->json(array_merge($comision->fresh('pagadaPor:id,nombre')->toArray(), [
                'anticipos_descontados' => round($descontado),
                'neto'                  => round((float) $enriquecida['monto_comision'] - $descontado),
            ]));
        });
    }

    /**
     * POST /api/comisiones/{id}/deshacer-pago
     *
     * Un pago marcado por error vuelve a quedar sin pagar. Antes no había
     * forma: lo marcado se quedaba marcado. Queda en la bitácora quién lo
     * deshizo y por cuánto era.
     *
     * Lo que vuelve: el renglón queda pendiente y su monto se calcula otra vez
     * con la regla de hoy. Un renglón del bolsón de un independiente, o uno de
     * una orden que ya no es venta, se borra: no hay nada que volver a pagar
     * por él.
     */
    public function deshacerPago(Request $request, int $id)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $data = $request->validate(['motivo' => 'nullable|string|max:200']);

        $comision = Comision::findOrFail($id);

        return $this->conCandado($comision->mes_venta, function () use ($id, $data) {
            $c = Comision::with('orden')->lockForUpdate()->find($id);
            if (! $c || $c->estado !== 'pagada') {
                return response()->json(['error' => 'Esa bonificación no está pagada.'], 409);
            }

            $antes = ['comision_id' => $c->id, 'vendedor_id' => (int) $c->vendedor_id, 'orden_id' => $c->orden_id,
                      'monto' => (float) $c->monto_comision, 'forma_pago' => $c->forma_pago_pagada,
                      'fecha_pago' => $c->fecha_pago?->toDateTimeString(), 'motivo' => $data['motivo'] ?? null];

            // Lo que se le descontó de anticipos con este pago vuelve a deberse.
            $antes['anticipos_devueltos'] = AnticiposComision::revertir($c);

            $sinVenta = $c->orden_id && (! $c->orden || in_array($c->orden->estado, self::ESTADOS_SIN_VENTA, true));
            $otraParteAbierta = $c->origen === self::ORIGEN_PARTE_POOL && Comision::where('origen', self::ORIGEN_PARTE_POOL)
                ->where('vendedor_id', $c->vendedor_id)->where('tienda_id', $c->tienda_id)
                ->where('mes_venta', $c->mes_venta)->where('estado', '!=', 'pagada')->exists();

            if ($c->origen === ComisionIndependientes::ORIGEN_BOLSON || $sinVenta || $otraParteAbierta) {
                $c->delete();
            } else {
                $c->update([
                    'estado'            => 'pendiente',
                    'monto_comision'    => null,
                    'fecha_pago'        => null,
                    'pagada_por'        => null,
                    'forma_pago_pagada' => null,
                    'clave_unica'       => $c->origen === self::ORIGEN_PARTE_POOL
                        ? self::claveParte((int) $c->vendedor_id, (int) $c->tienda_id, $c->mes_venta) : null,
                ] + (\App\Support\Esquema::columna('comisiones', 'reglas_usadas') ? ['reglas_usadas' => null] : []));
            }

            self::anotar('deshacer_pago', (int) $c->tienda_id, $c->mes_venta, $antes);

            $aviso = self::esTiendaTrimestral((int) $c->tienda_id, $c->mes_venta)
                ? 'Ojo: el trimestre de esta tienda quedó cerrado con el primer pago y no se reabre solo.'
                : null;

            return response()->json(['message' => 'Pago deshecho.', 'aviso' => $aviso]);
        });
    }

    /** Deja la comisión pagada, con el monto y el camino por el que se pagó. */
    private function registrarPago(Comision $c, array $enriquecida, Usuario $usuario): void
    {
        $c->update([
            'estado'            => 'pagada',
            'monto_comision'    => $enriquecida['monto_comision'],
            'fecha_pago'        => now(),
            'pagada_por'        => $usuario->id,
            // Por dónde se pagó, congelado: el libro del pool lo necesita
            // aunque después la orden se cancele o cambie de tipo.
            'forma_pago_pagada' => $enriquecida['forma_pago'] ?? null,
            // Pagado, deja de ocupar el lugar del renglón abierto: si el pool
            // crece después, se abre otro por la diferencia.
            'clave_unica'       => null,
        ] + self::fotoDeReglas($c));

        // Lo que se llevó de anticipo se le descuenta de lo que se le paga.
        AnticiposComision::descontar($c, (float) $enriquecida['monto_comision'], self::corteDeAnticipos($c), $usuario->id);
    }

    /**
     * Las reglas con que se pagó, para guardarlas con el pago: si después
     * cambian, se sigue sabiendo con qué se calculó lo que ya salió. Vacío si
     * la base todavía no tiene la columna (pruebas con esquema a mano).
     */
    public static function fotoDeReglas(Comision $c): array
    {
        if (! \App\Support\Esquema::columna('comisiones', 'reglas_usadas')) return [];

        return ['reglas_usadas' => ReglasComision::foto(
            (string) $c->mes_venta, (int) $c->tienda_id ?: null, (int) $c->vendedor_id ?: null
        )];
    }

    /**
     * Hasta qué mes de anticipos le corresponde a una comisión: su propio mes,
     * o el cierre del trimestre en una tienda trimestral (la comisión de
     * Jul–Sep descuenta los anticipos de los tres meses).
     */
    private static function corteDeAnticipos(Comision $c): string
    {
        return self::esTiendaTrimestral((int) $c->tienda_id, $c->mes_venta)
            ? self::mesesDeTrimestre(self::trimestreDeMes($c->mes_venta))[2]
            : $c->mes_venta;
    }

    /**
     * Corre lo que mueve plata del mes de a uno a la vez, y entero o nada.
     *
     * Sin esto dos supervisores (o un doble clic) podían pagar al mismo tiempo,
     * y si algo fallaba a mitad de "pagar todo" la persona quedaba con unas
     * filas pagadas y otras no.
     */
    private function conCandado(string $mes, callable $fn)
    {
        try {
            return \Illuminate\Support\Facades\Cache::lock('comisiones:' . $mes, 60)
                ->block(20, fn () => DB::transaction($fn));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            return response()->json(['error' => 'Alguien más está moviendo las bonificaciones de ' . $mes
                . ' en este momento. Intenta de nuevo en unos segundos.'], 409);
        }
    }

    /**
     * A las filas de un independiente les pone su cifra de verdad.
     *
     * enriquecer() los trata como "vendedor sin meta" y les saca el 5% sobre
     * la mitad de una venta compartida con un almacén; ellos cobran sobre la
     * venta entera, y sus restauraciones van en el bolsón, no en la orden. La
     * cuenta buena es la del servicio, así que aquí manda esa.
     */
    private function conCuentaDeIndependientes($filas)
    {
        $indep = Usuario::where('independiente', true)->pluck('id')->map(fn ($v) => (int) $v)->flip();
        if ($indep->isEmpty()) return $filas;

        $cuentas = [];

        return $filas->map(function ($f) use ($indep, &$cuentas) {
            if (! isset($indep[(int) $f['vendedor_id']]) || ! $f['orden_id'] || $f['estado_calculado'] === 'pagada') {
                return $f;
            }

            $cuentas[$f['mes_venta']] ??= collect(ComisionIndependientes::delMes($f['mes_venta'])['ordenes'])
                ->keyBy(fn ($o) => $o['vendedor_id'] . '_' . $o['id']);
            $o = $cuentas[$f['mes_venta']][$f['vendedor_id'] . '_' . $f['orden_id']] ?? null;
            if (! $o) return $f;

            $f['monto_comision']   = $o['es_restauracion'] ? 0 : (float) $o['paga'];
            $f['forma_pago']       = $o['es_restauracion'] ? 'bolson_restauraciones' : 'independiente_5';
            $f['estado_calculado'] = $o['lista'] ? 'lista' : 'pendiente';

            return $f;
        });
    }

    /**
     * Los meses de ventas que hacen falta para calcular un mes: el suyo y los
     * de su trimestre (las tiendas trimestrales miran los tres). Con eso los
     * totales no recorren todo el historial en cada consulta.
     */
    private static function mesesDelCalculo(string $mes): array
    {
        return self::mesesDeTrimestre(self::trimestreDeMes($mes));
    }

    /** El mes pedido en la URL, o el de hoy. Null si viene mal escrito. */
    private static function mesPedido(Request $request): ?string
    {
        $mes = (string) $request->query('mes', Carbon::now(StatsController::TZ_NEGOCIO)->format('Y-m'));

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes) ? $mes : null;
    }

    /** La clave del único renglón "no vendió" sin pagar de alguien en una tienda y mes. */
    private static function claveParte(int $vendedorId, int $tiendaId, string $mes): string
    {
        return "parte_pool:{$vendedorId}:{$tiendaId}:{$mes}";
    }

    // GET /api/comisiones/metas
    public function getMetas(Request $request)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $mes     = self::mesPedido($request);
        if ($mes === null) return response()->json(['message' => 'Mes inválido (YYYY-MM).'], 422);
        $tiendas = Tienda::where('activa', true)->get();
        // La meta se arrastra: si nadie la cargo este mes, rige la ultima puesta.
        $metas   = MetaTienda::vigentesEn($mes);

        try {
            // El equipo también se arrastra, igual que la meta: se registra una
            // vez y sigue rigiendo. Pidiéndolo por el mes exacto, en cuanto
            // pasaba el mes en que se armó la pantalla mostraba todas las
            // tiendas sin gente —y el reparto no se puede explicar sin saber
            // entre quiénes va.
            $asesoresAsignados = collect(TiendaAsesor::vigentesEn($mes));
        } catch (\Exception $e) {
            $asesoresAsignados = collect([]);
        }

        // Con ?avance=1 (Excel "Cómo va el mes") cada tienda trae lo vendido y
        // lo que ya cuenta para la meta, de la misma cuenta que Reportes y
        // Estadísticas. Solo cuando se pide: carga todos los totales y la
        // pantalla de Metas no lo necesita.
        $avance = $request->boolean('avance') ? self::avanceDeMetas() : null;

        return response()->json($tiendas->map(function ($t) use ($metas, $asesoresAsignados, $mes, $avance) {
            $asesores = isset($asesoresAsignados[$t->id])
                ? $asesoresAsignados[$t->id]->map(fn($a) => [
                    'id'          => $a->id,
                    'vendedor_id' => $a->vendedor_id,
                    'nombre'      => $a->vendedor?->nombre ?? '—',
                ])->values()
                : collect([]);

            // Divisor = count of assigned asesores if any; otherwise DB value (default 1)
            $divisor = $asesores->isNotEmpty()
                ? $asesores->count()
                : (isset($metas[$t->id]) ? (int) $metas[$t->id]->divisor_asesores : 1);

            return [
                'tienda_id'        => $t->id,
                'nombre'           => $t->nombre,
                'mes'              => $mes,
                'meta'             => isset($metas[$t->id]) ? (float) $metas[$t->id]->meta : null,
                'divisor_asesores' => $divisor,
                'asesores'         => $asesores,
                // Si aquí la comisión es del equipo o de cada quien.
                'comisiones_compartidas' => (bool) $t->comisiones_compartidas,
                // Cada cuánto se liquida el pool: guardado en la tienda.
                'periodicidad'           => self::esTiendaTrimestral((int) $t->id, $mes) ? self::TRIMESTRAL : self::MENSUAL,
                // Si en este mes manda la regla con fecha (Comisiones → Reglas) y
                // no lo que dice la tienda: la pantalla lo avisa, porque cambiar
                // "Se liquida" ahí no movería nada.
                'periodicidad_por_regla' => ReglasComision::hayFilas('periodicidad')
                    && in_array(ReglasComision::valor('periodicidad', $mes, (int) $t->id), [self::MENSUAL, self::TRIMESTRAL], true),
            ] + ($avance === null ? [] : [
                'vendido' => round($avance[$t->id . '_' . $mes]['vendido'] ?? 0),
                'cuenta'  => round($avance[$t->id . '_' . $mes]['cuenta'] ?? 0),
            ]);
        }));
    }

    // GET /api/comisiones/resumen?mes=YYYY-MM
    public function resumen(Request $request)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $mes = self::mesPedido($request);
        if ($mes === null) return response()->json(['message' => 'Mes inválido (YYYY-MM).'], 422);

        return response()->json($this->resumenDelMes($mes));
    }

    /**
     * Las tarjetas del mes: una por persona y tienda, con lo que lleva, lo que
     * está listo y lo que debe de anticipos. Es lo que muestra la pantalla y
     * lo que usa el aviso del día de pago, para que digan lo mismo.
     *
     * Con $conDetalle cada orden trae además lo que el Excel de Listas
     * necesita para explicarla (lo pagado, la tarjeta, la franquicia) y cada
     * tarjeta la cuenta de su pool. No cambia ninguna cifra: son los mismos
     * renglones enriquecidos, solo que se mandan más campos.
     */
    public function resumenDelMes(string $mes, bool $conDetalle = false): \Illuminate\Support\Collection
    {
        // Los totales van primero a propósito: dejan listos los cachés del
        // cálculo (restauraciones, reemplazos, equipos) y todo lo que sigue los
        // reutiliza. Al revés se preguntaba dos veces por lo mismo, y son las
        // consultas más caras de la pantalla.
        //
        // No se pierde nada por adelantarlos: los renglones que abre el paso
        // siguiente valen $0 y no tienen orden, así que no entran en ninguna
        // de estas sumas.
        [$metas, $totalesTienda, $totalesVendedor] = $this->cargarTotales(self::mesesDelCalculo($mes));

        // Le abre su renglón a quien no vendió: en una tienda con meta el pool
        // se parte entre todos los integrantes, venda cada uno o no.
        $this->asegurarPartesDePool($mes);

        $comisiones = Comision::with(['orden.pagos', self::conCliente(), 'vendedor:id,nombre', 'tienda:id,nombre'])
            ->where('mes_venta', $mes)
            ->get();

        if ($comisiones->isEmpty()) {
            return collect();
        }

        $poolsTrimestrales = $this->cargarPoolsTrimestrales($metas, $totalesTienda);
        $hoy = self::hoy();

        $enriquecidas = $comisiones->map(fn($c) => $this->enriquecer($c, $metas, $totalesTienda, $totalesVendedor, $poolsTrimestrales, $hoy));

        // Por vendedor Y TIENDA, no solo por vendedor. Quien pasa parte del mes
        // cubriendo en otra tienda tiene comisiones en las dos, y agrupándolas
        // juntas salía una sola tarjeta con la tienda de la primera orden, el
        // pool de una mezclado con el de la otra y una "parte del asesor" que
        // no era la de ninguna. Cada tienda es un reparto distinto.
        // Lo de antes se mide como en Listas: su día de pago ya pasó antes del
        // último día de pago (si no, noviembre saldría "de antes" el 21 de diciembre).
        $ultimoPago = self::ultimoDiaDePago($hoy)->toDateString();
        $grouped = $enriquecidas->groupBy(fn ($i) => $i['vendedor_id'] . '_' . $i['tienda_id'])->map(function ($items) use ($conDetalle, $ultimoPago) {
            $first = $items->first();
            return ($conDetalle ? ['cuenta' => self::cuentaDeLaTarjeta($items)] : []) + [
                'vendedor_id'     => (int) $first['vendedor_id'],
                'vendedor_nombre' => $first['vendedor_nombre'],
                'tienda_id'       => (int) $first['tienda_id'],
                'tienda_nombre'   => $first['tienda_nombre'],
                // Sin contar el renglón de quien no vendió: no es una orden,
                // y decir "1 orden" de alguien que no vendió nada confunde.
                'total_ordenes'   => $items->where('forma_pago', '!=', self::ORIGEN_PARTE_POOL)->count(),
                'total_ventas'    => $items->sum(fn($i) => (float) $i['valor_orden']),
                'comision_total'  => $items->sum(fn($i) => (float) $i['monto_comision']),
                'comision_asesor' => (float) $first['comision_asesor'],
                // De dónde sale cada peso, para poder rehacer la cuenta a mano
                // sin abrir orden por orden.
                'desglose'        => $this->desglosarComision($items),
                // Como va el trimestre: en Pereira y Circunvalar el pool mira
                // los 3 meses, y a mitad de camino los que faltan cuentan como
                // cero vendido contra meta entera.
                'periodicidad'     => $first['periodicidad'] ?? 'mensual',
                'avance_trimestre' => $first['avance_trimestre'] ?? null,
                'pendientes'      => $items->where('estado_calculado', 'pendiente')->count(),
                'listas'          => $items->where('estado_calculado', 'lista')->count(),
                'pagadas'         => $items->where('estado_calculado', 'pagada')->count(),
                'ordenes'         => $items->map(fn($i) => [
                    'id'             => $i['id'],
                    'orden_id'       => $i['orden_id'],
                    'orden_numero'   => $i['orden_numero'],
                    'orden_referencia' => $i['orden_referencia'] ?? null,
                    'es_descuento_especial' => $i['es_descuento_especial'] ?? false,
                    'sin_descontar_iva' => $i['sin_descontar_iva'] ?? false,
                    // Como se pago esta orden: por el pool de la meta, el 5%
                    // de una restauracion, o el 5% de una tienda sin meta.
                    'forma_pago'     => $i['forma_pago'] ?? 'pool',
                    // No es de ventas (conductor, taller): cobra su 5 % y no sumó a la meta.
                    'ayuda_en_ventas'=> $i['ayuda_en_ventas'] ?? false,
                    'es_restauracion'=> $i['es_restauracion'] ?? false,
                    'valor_orden'    => (float) $i['valor_orden'],
                    'monto_comision' => (float) $i['monto_comision'],
                    'estado'         => $i['estado_calculado'],
                    'fecha_venta'    => $i['fecha_venta'],
                    'cliente_nombre' => $i['cliente_nombre'] ?? null,
                    'canal'          => $i['canal'] ?? null,
                    // Para que el Resumen diga lo mismo que Listas (usuario,
                    // 2026-12-18): si ya pasó su día de pago y viene de antes,
                    // por qué todavía no se paga y por qué la base es menor.
                    'atrasada'       => ($i['estado_calculado'] ?? null) === 'lista'
                        && isset($i['fecha_disponible'])
                        && substr((string) $i['fecha_disponible'], 0, 10) < $ultimoPago,
                    'fecha_disponible' => isset($i['fecha_disponible']) ? substr((string) $i['fecha_disponible'], 0, 10) : null,
                    'pct_pagado'     => $i['pct_pagado'] ?? 0,
                    'req_50_pct'     => (bool) ($i['req_50_pct'] ?? false),
                    'req_mes_vencido'=> (bool) ($i['req_mes_vencido'] ?? false),
                    'meta_cumplida'  => (bool) ($i['meta_cumplida'] ?? false),
                    'es_compartida'  => (bool) ($i['orden']['es_compartida'] ?? false),
                    'costo_datafono' => (float) ($i['costo_datafono'] ?? 0),
                    'pagado_tarjeta' => (float) ($i['pagado_tarjeta'] ?? 0),
                    'abono_de_almacen' => (bool) ($i['abono_de_almacen'] ?? false),
                    'valor_orden_entera' => (float) ($i['valor_orden_entera'] ?? 0),
                    'pagado_orden'   => (float) ($i['pagado_orden'] ?? 0),
                ] + ($conDetalle ? self::ordenParaElExcel($i) : []))->values(),
            ];
        })->keyBy(fn ($f) => $f['vendedor_id'] . '_' . $f['tienda_id']);

        // Lo de toda la tienda junta, para no tener que sumar a mano las
        // tarjetas de sus integrantes. Sin las ventas propias de los
        // independientes: esas no son de la tienda (lo que le abonan sí).
        $independientes = Usuario::where('independiente', true)->pluck('id')->all();
        $porTienda = $enriquecidas
            ->reject(fn ($i) => in_array((int) $i['vendedor_id'], $independientes, true))
            ->groupBy('tienda_id')
            ->map(fn ($items) => $this->resumirTienda($items, $metas, $totalesTienda, $poolsTrimestrales));
        $grouped = $grouped->map(function ($fila) use ($porTienda) {
            $fila['resumen_tienda'] = $porTienda[$fila['tienda_id']] ?? null;
            return $fila;
        });

        // Los independientes no van por este camino: no tienen meta ni pool, y
        // sobre todo REPARTEN entre ellos, así que su cifra no sale de sus
        // propias órdenes. Enriquecer los trataba como "vendedor sin meta" y la
        // misma pantalla mostraba dos números distintos para la misma persona:
        // aquí lo suyo, y en el bloque de independientes lo que de verdad cobra.
        $indep = \App\Services\ComisionIndependientes::delMes($mes);
        foreach ($indep['independientes'] as $i) {
            // Un independiente no pertenece a una tienda con pool, así que
            // tiene una sola fila; se busca por vendedor porque la clave ahora
            // lleva la tienda pegada.
            $clave = $grouped->keys()->first(fn ($k) => (int) explode('_', $k)[0] === (int) $i['vendedor_id']);

            // Sin órdenes propias ese mes no tiene fila, pero puede tener bolsón:
            // las restauraciones de los almacenes también le suman. Se le abre.
            if ($clave === null) {
                if ((float) $i['comision'] <= 0) continue;
                $clave = $i['vendedor_id'] . '_0';
                $grouped[$clave] = [
                    'vendedor_id' => (int) $i['vendedor_id'], 'vendedor_nombre' => $i['nombre'],
                    'tienda_id' => 0, 'tienda_nombre' => Tienda::sedeIndependientes()?->nombre,
                    'comision_asesor' => 0.0, 'periodicidad' => 'mensual', 'avance_trimestre' => null,
                    'pagadas' => 0,
                ];
            }

            $fila  = $grouped[$clave];
            $suyas = collect($indep['ordenes'])->where('vendedor_id', $i['vendedor_id']);

            // Las órdenes salen del servicio, no de comisiones: ahí una venta
            // compartida con un almacén está partida por la mitad, y a ellos el
            // 5% se les paga sobre el valor entero. Lo de la mitad es para la
            // meta del almacén, no para lo que cobran.
            $fila['es_independiente'] = true;
            $fila['comision_total']   = (float) $i['comision'];
            // Lo que ya se le puede pagar, bolsón incluido: sus propias
            // órdenes no lo explican, así que no se puede sumar desde ellas.
            // Y menos lo que ya se le pagó: el botón paga esto.
            $fila['comision_lista']   = (float) $i['comision_por_pagar'];
            $fila['comision_lista_total'] = (float) $i['comision_lista'];
            $fila['comision_pagada']  = (float) $i['comision_pagada'];
            $fila['total_ventas']     = (float) $i['vendio'];
            $fila['total_ordenes']    = $suyas->count();
            // El desglose por órdenes no cuadra para ellos: el bolsón de
            // restauraciones se reparte entre los independientes, así que lo
            // que cobran no sale de sus propias filas. Se arma con la cuenta del
            // servicio (sus ventas + su parte del bolsón), que sí suma el total,
            // para que su tarjeta tenga las mismas gráficas (usuario, 2026-11-20).
            $fila['desglose'] = self::desgloseDeIndependiente($i, $suyas, $indep, $mes);
            $fila['ordenes'] = $suyas->map(fn ($o) => [
                'id'               => $o['id'],
                'orden_id'         => $o['id'],
                'orden_numero'     => null,
                'orden_referencia' => $o['referencia'],
                'es_descuento_especial' => str_starts_with((string) $o['referencia'], 'FV2'),
                'sin_descontar_iva' => $o['sin_descontar_iva'] ?? false,
                'forma_pago'       => $o['es_restauracion'] ? 'restauracion_5' : 'sin_meta_5',
                'es_restauracion'  => $o['es_restauracion'],
                'valor_orden'      => $o['valor'],
                'monto_comision'   => $o['paga'],
                'estado'           => $o['pagada'] ? 'pagada' : ($o['lista'] ? 'lista' : 'pendiente'),
                'fecha_venta'      => $o['fecha'],
            ] + ($conDetalle ? [
                // Lo mismo que trae una orden de tienda para el Excel, con los
                // datos que ya calculó el servicio (no se vuelve a preguntar).
                'cliente_nombre'    => $o['cliente'] ?? null,
                'valor_total_orden' => round((float) ($o['valor_orden_entera'] ?? $o['valor'])),
                'pagado'            => round((float) $o['pagado']),
                'pct_pagado'        => (float) ($o['valor_orden_entera'] ?? 0) > 0
                    ? round((float) $o['pagado'] / (float) $o['valor_orden_entera'] * 100) : 0,
                'req_50_pct'        => (bool) $o['pago_completo'],
                'pagado_tarjeta'    => round((float) ($o['con_tarjeta'] ?? 0)),
                'costo_datafono'    => round((float) ($o['con_tarjeta'] ?? 0) * ReglasComision::numero('franquicia_pct', $mes)),
                'es_compartida'     => (bool) ($o['es_compartida'] ?? false),
                'almacen'           => $o['almacen'] ?? null,
                'tipo_orden'        => $o['es_restauracion'] ? 'restauracion'
                    : (str_starts_with((string) $o['referencia'], 'FV2') ? 'fv2' : 'venta'),
            ] : []))->values();

            if ($conDetalle) {
                // Lo que el bolsón le suma: no cuelga de ninguna orden suya,
                // así que el Excel lo pone en su propio renglón, con las
                // restauraciones de todos que lo arman.
                $fila['independiente'] = [
                    'por_pagar_ventas'        => (float) $i['por_pagar_ventas'],
                    'por_pagar_bolson'        => (float) $i['por_pagar_bolson'],
                    'bolson_lista'            => (float) ($i['comision_restauraciones_lista'] ?? 0),
                    'bolson_restauraciones'   => collect($indep['ordenes'])->where('es_restauracion', true)->where('lista', true)
                        ->map(fn ($o) => ['referencia' => $o['referencia'], 'cliente' => $o['cliente'] ?? null,
                                          'vendedor' => $o['vendedor'], 'valor' => (float) $o['valor'], 'fecha' => $o['fecha']])
                        ->merge(collect(ReglasComision::si('bolson_incluye_almacenes', $mes) ? ($indep['restauraciones_almacenes'] ?? []) : [])
                            ->where('lista', true)
                            ->map(fn ($o) => ['referencia' => $o['referencia'], 'cliente' => $o['cliente'] ?? null,
                                              'vendedor' => $o['vendedor'] . ' (' . ($o['almacen'] ?? 'almacén') . ')',
                                              'valor' => (float) $o['valor'], 'fecha' => $o['fecha']]))
                        ->values()->all(),
                ];
            }

            // El desglose real: sus ventas son solo suyas, las restauraciones
            // se reparten con el otro independiente. Las dos suman el total,
            // así que las órdenes de la ficha nunca cuadran solas con la
            // restauración — esa parte no es "de esta orden", es del bolsón.
            $fila['de_sus_ventas']         = round($i['comision_ventas_propias']);
            $fila['de_restauraciones_compartidas'] = round($i['comision_restauraciones']);
            $fila['pendientes'] = $suyas->where('lista', false)->count();
            $fila['pagadas']    = $suyas->where('pagada', true)->count();
            // Listas = lo que todavía se puede pagar. Si solo queda el bolsón
            // cuenta como una, para que el botón de pagar siga apareciendo.
            $fila['listas']     = $suyas->where('lista', true)->where('pagada', false)->count()
                ?: ((float) $i['por_pagar_bolson'] > 0 ? 1 : 0);
            $grouped[$clave]    = $fila;

            // Una sola tarjeta por independiente: el renglón del bolsón ya
            // pagado vive en la sede de independientes y abría otra.
            foreach ($grouped->keys() as $k) {
                if ($k !== $clave && (int) explode('_', $k)[0] === (int) $i['vendedor_id']) {
                    $grouped->forget($k);
                }
            }
        }

        $grouped = $this->conLoQueFaltaPorEntrar($grouped, $enriquecidas, $metas, $mes);
        if ($conDetalle) $grouped = $this->conLasOrdenesDeLaTienda($grouped, $enriquecidas, $comisiones, $metas, $mes);

        // Anticipos: lo que debe hasta este mes (o hasta el cierre del
        // trimestre) y cuánto se le descontaría de lo que ya está listo.
        if (AnticiposComision::hayTablas()) {
            AnticiposComision::asegurarHasta(max($mes, self::hoy()->format('Y-m')));
            $corteDe = fn ($fila) => self::esTiendaTrimestral((int) $fila['tienda_id'], $mes)
                ? self::mesesDeTrimestre(self::trimestreDeMes($mes))[2] : $mes;
            // Lo que debe cada uno, en dos consultas para todos (no dos por fila).
            $deudas = AnticiposComision::debeHastaDeVarios(
                $grouped->map(fn ($fila) => [(int) $fila['vendedor_id'], $corteDe($fila)])->all()
            );
            $grouped = $grouped->map(function ($fila, $k) use ($deudas) {
                $debe  = $deudas[$k];
                if ($debe <= 0) return $fila;

                $lista = (float) ($fila['es_independiente'] ?? false
                    ? ($fila['comision_lista'] ?? 0)
                    : collect($fila['ordenes'] ?? [])->where('estado', 'lista')->sum('monto_comision'));
                $fila['anticipos'] = [
                    'debe'           => $debe,
                    'se_descuenta'   => min($debe, round($lista)),
                    'neto_a_entregar'=> max(0, round($lista) - $debe),
                    'queda_debiendo' => max(0, $debe - round($lista)),
                ];

                return $fila;
            });
        }

        $grouped = $grouped->sortByDesc('comision_total')->values();

        return $grouped;
    }

    /**
     * Lo que todavía no cuenta en el pool y va a sumar cuando cuente.
     *
     * Cada tarjeta mostraba solo las ventas de esa persona, así que la de un
     * compañero sin la mitad pagada no salía en ninguna parte para el resto
     * del equipo, aunque les sube la bonificación a todos (la #4440 de Gladys,
     * que Sebastián no veía: "¿cómo voy a sumar a mano si no me aparece lo
     * que en un futuro va a contar?", 2026-12-26). Solo informa: no cambia
     * ninguna cifra de lo que hay.
     *
     * A cada tarjeta de un equipo que reparte le agrega:
     *   · `le_suma` en sus propias órdenes que esperan la mitad;
     *   · `ordenes_equipo`, las de los compañeros (y las que alguien compartió
     *     con la tienda);
     *   · `falta_por_entrar`, cuánto le sube si entran todas. Se calcula junto
     *     y no sumando las de arriba: sin haber llegado a la meta, una sola no
     *     alcanza y varias sí.
     * En una tienda trimestral van sin cifra: su cuenta es la del trimestre.
     */
    private function conLoQueFaltaPorEntrar($tarjetas, $enriquecidas, $metas, string $mes)
    {
        $porTienda = $enriquecidas
            ->filter(fn ($i) => $i['forma_pago'] === 'pool'
                && $i['estado_calculado'] === 'pendiente'
                && ! in_array($i['orden']['estado'] ?? null, self::ESTADOS_SIN_VENTA, true)
                && ! self::cuentaParaMeta((float) $i['pagado_orden'], (float) $i['valor_orden_entera'], (int) $i['tienda_id'], $mes))
            ->groupBy('tienda_id');

        $compartidas = null;   // Una sola consulta, y solo si hay algún equipo.

        return $tarjetas->map(function ($fila) use ($porTienda, $metas, $mes, &$compartidas) {
            if (! empty($fila['es_independiente'])) return $fila;

            $tid  = (int) $fila['tienda_id'];
            $vid  = (int) $fila['vendedor_id'];
            $meta = (float) ($metas[$tid . '_' . $mes]->meta ?? 0);
            if ($meta <= 0 || ! self::tiendaComparte($tid) || $this->cobraIndividual($vid, $mes, $tid)) return $fila;

            $trimestral = self::esTiendaTrimestral($tid, $mes);
            [$parte, $partes] = $this->parteDelPool($tid, $mes, $vid, (int) $metas[$tid . '_' . $mes]->divisor_asesores, $trimestral);
            if ($parte <= 0 || $partes <= 0) return $fila;

            $compartidas ??= $this->compartidasPorEntrar($mes);
            $delEquipo = collect($porTienda->get($tid, []))->values();
            $deFuera   = collect($compartidas->get($tid, []))->values();
            if ($delEquipo->isEmpty() && $deFuera->isEmpty()) return $fila;

            // Cuánto le sube a esta persona si esas ventas entran a la cuenta.
            $leSuma = function (float $valor, float $fv2) use ($tid, $mes, $meta, $parte, $partes, $trimestral): ?int {
                if ($trimestral) return null;

                $libro = $this->libroDelPool($tid, $mes, $meta);
                $mas   = self::poolDe($libro['ventas'] + $valor, $meta, $tid, $mes, $libro['ventas_fv2'] + $fv2)
                    - $libro['pool'];

                return (int) round(max(0, $mas) * $parte / $partes);
            };
            $fv2De = fn (array $i) => ReglasComision::fv2SinIva($i['orden']['serie'] ?? null, $mes, $tid)
                ? (float) $i['valor_orden'] : 0.0;

            $suyas = $delEquipo->where('vendedor_id', $vid)->keyBy('id');
            $fila['ordenes'] = collect($fila['ordenes'])->map(fn ($o) => $suyas->has($o['id'])
                ? $o + ['le_suma' => $leSuma((float) $o['valor_orden'], $fv2De($suyas[$o['id']]))]
                : $o)->values();

            $fila['ordenes_equipo'] = $delEquipo->where('vendedor_id', '!=', $vid)
                ->map(fn ($i) => [
                    'orden_id'        => $i['orden_id'],
                    'referencia'      => $i['orden_referencia'],
                    'cliente'         => $i['cliente_nombre'],
                    'vendedor_nombre' => $i['vendedor_nombre'],
                    'compartida'      => false,
                    'suma_a_ventas'   => (float) $i['valor_orden'],
                    'valor_total'     => (float) $i['valor_orden_entera'],
                    'pagado'          => (float) $i['pagado_orden'],
                    'le_suma'         => $leSuma((float) $i['valor_orden'], $fv2De($i)),
                ])
                ->concat($deFuera->map(fn ($o) => $o + ['le_suma' => $leSuma($o['suma_a_ventas'], 0.0)]))
                ->values()->all();

            $ventas = $delEquipo->sum(fn ($i) => (float) $i['valor_orden']) + $deFuera->sum('suma_a_ventas');
            $junto  = $leSuma($ventas, $delEquipo->sum($fv2De));
            $fila['falta_por_entrar'] = [
                'ventas'     => round($ventas),
                'le_suma'    => $junto,
                // Lo que seguiría faltando para la meta aun con todas adentro.
                'falta_meta' => $trimestral ? null
                    : (int) round(max(0, $meta - $this->libroDelPool($tid, $mes, $meta)['ventas'] - $ventas)),
            ];

            return $fila;
        });
    }

    /**
     * Las órdenes de TODA la tienda que arman la bonificación de cada persona,
     * con lo que cada una le da a ella: sumadas dan exactamente su parte.
     *
     * Listas mostraba a cada uno solo sus ventas, con su parte de la tienda
     * entera repartida entre ellas. En una tienda de dos que ganan lo mismo, el
     * que vendió menos veía pocas órdenes con montos enormes y al sumarlas no
     * daba nada reconocible (usuario, 2026-12-30: "tiene que mostrar las de la
     * tienda en cada una de las personas… si yo lo sumo me tiene que dar").
     *
     * No cambia lo que se paga ni en qué renglón se paga (libroDelPool): solo
     * agrega a la tarjeta `cuenta_tienda`:
     *   · `ordenes`: cada venta que cuenta, la venda quien la venda. `valor` es
     *     lo que suma a la meta (juntas dan `ventas`) y `aporte` lo que le da a
     *     esta persona, a prorrata del valor (juntas dan `parte`);
     *   · `parte` − `ya_pagado` − `espera` = `por_pagar`, lo que se paga hoy.
     * En una trimestral son las del mes, y `parte` su pedazo de ese mes.
     *
     * A las órdenes que van aparte (restauraciones, lo compartido) les agrega
     * `vendio`, para decir de quién son.
     */
    private function conLasOrdenesDeLaTienda($tarjetas, $enriquecidas, $comisiones, $metas, string $mes)
    {
        $filas   = $enriquecidas->keyBy('id');
        $modelos = $comisiones->keyBy('id');

        $nombres = $enriquecidas->pluck('vendedor_nombre', 'vendedor_id')->all();
        $faltan  = $enriquecidas->flatMap(fn ($i) => [$i['orden']['vendedor_id'] ?? null, $i['orden']['covendedor_id'] ?? null])
            ->filter()->unique()->reject(fn ($id) => isset($nombres[$id]))->values()->all();
        if ($faltan) $nombres += Usuario::whereIn('id', $faltan)->pluck('nombre', 'id')->all();

        $porTienda = [];      // las de cada tienda, iguales para todo su equipo
        $quedoLista = [];     // [comisión => día en que quedó lista]
        $compartidas = null;  // una sola consulta, y solo si hay algún equipo

        return $tarjetas->map(function ($fila) use ($filas, $modelos, $nombres, $metas, $mes, &$porTienda, &$quedoLista, &$compartidas) {
            if (! empty($fila['es_independiente'])) return $fila;

            $fila['ordenes'] = collect($fila['ordenes'])->map(function ($o) use ($filas, $nombres) {
                $orden = $filas[$o['id']]['orden'] ?? [];

                return $o + ['vendio' => array_values(array_filter(array_map(
                    fn ($id) => $id ? ['id' => (int) $id, 'nombre' => $nombres[$id] ?? null] : null,
                    [$orden['vendedor_id'] ?? null, $orden['covendedor_id'] ?? null],
                )))];
            })->values();

            $cuenta = $fila['cuenta'] ?? null;
            if (empty($cuenta['por_pool']) || (float) $cuenta['comision_asesor'] <= 0) return $fila;

            $tid   = (int) $fila['tienda_id'];
            $vid   = (int) $fila['vendedor_id'];
            $libro = $this->libroDelPool($tid, $mes, (float) ($metas[$tid . '_' . $mes]->meta ?? 0));

            $porTienda[$tid] ??= (function () use ($libro, $filas, $mes, $tid, &$compartidas) {
                $propias = collect($libro['cuentan'])->filter(fn ($c) => isset($filas[$c['id']]))
                    // Compartida entre dos de la tienda: son dos filas, una sola orden.
                    ->groupBy('orden_id')->map(function ($partes) use ($filas) {
                        $i = $filas[$partes[0]['id']];

                        return [
                            'comision_id'    => $partes[0]['id'],
                            'orden_id'       => $partes[0]['orden_id'],
                            'referencia'     => $i['orden_referencia'],
                            'cliente'        => $i['cliente_nombre'],
                            'fecha'          => substr((string) $i['fecha_venta'], 0, 10),
                            'vendedores'     => $partes->mapWithKeys(fn ($p) => [$p['vendedor_id'] => $filas[$p['id']]['vendedor_nombre']])->all(),
                            'con_la_tienda'  => false,
                            'valor'          => $partes->sum('valor'),
                            'valor_entera'   => (float) $i['valor_orden_entera'],
                            'costo_datafono' => (float) $i['costo_datafono'],
                            'pagado_tarjeta' => (float) $i['pagado_tarjeta'],
                        ];
                    });
                $compartidas ??= $this->compartidasPorEntrar($mes, true);
                $deFuera = collect($compartidas->get($tid, []))->map(fn ($o) => [
                    'comision_id'    => null,
                    'orden_id'       => $o['orden_id'],
                    'referencia'     => $o['referencia'],
                    'cliente'        => $o['cliente'],
                    'fecha'          => $o['fecha'],
                    'vendedores'     => [0 => $o['vendedor_nombre']],
                    'con_la_tienda'  => true,
                    'valor'          => $o['suma_a_ventas'],
                    'valor_entera'   => $o['valor_total'],
                    'costo_datafono' => 0.0,
                    'pagado_tarjeta' => 0.0,
                ]);

                return $propias->values()->concat($deFuera)->sortBy(fn ($o) => [$o['fecha'], $o['orden_id']])->values()->all();
            })();

            // Lo que entró después de pagarle, para reconocerlo entre las demás.
            $ultimoPago = collect($fila['ordenes'])->whereIn('forma_pago', ['pool', self::ORIGEN_PARTE_POOL])
                ->where('estado', 'pagada')->map(fn ($o) => $modelos[$o['id']]->fecha_pago ?? null)->filter()
                ->map(fn ($f) => Carbon::parse($f)->setTimezone(StatsController::TZ_NEGOCIO)->toDateString())->max();
            $despues = function (?int $id) use ($ultimoPago, $modelos, &$quedoLista) {
                if (! $ultimoPago || ! $id) return false;

                return ($quedoLista[$id] ??= self::diaEnQueQuedoLista($modelos[$id])) > $ultimoPago;
            };

            $parte   = round((float) $cuenta['comision_asesor']);
            $aportes = self::repartirSinPerder($parte, array_column($porTienda[$tid], 'valor'));

            $fila['cuenta_tienda'] = self::conLoQueSePagaDeLaTienda([
                'mes'          => $mes,
                'periodicidad' => $fila['periodicidad'],
                'ventas'       => round((float) $libro['ventas']),
                'meta'         => (float) $cuenta['meta_tienda'],
                'pool'         => (float) $cuenta['comision_pool'],
                'parte_dias'   => $cuenta['parte_dias'],
                'partes_dias'  => $cuenta['partes_dias'],
                'parte'        => $parte,
                'ya_pagado'    => round((float) ($libro['personas'][$vid]['pagado'] ?? 0)),
                'ordenes'      => array_map(fn ($o, $aporte) => [
                    'es_suya'       => isset($o['vendedores'][$vid]),
                    'de'            => array_values(array_diff_key($o['vendedores'], [$vid => true])),
                    'aporte'        => $aporte,
                    'entro_despues' => $despues($o['comision_id']),
                ] + collect($o)->except(['comision_id', 'vendedores'])->all(), $porTienda[$tid], $aportes),
            ], collect($fila['ordenes'])->where('estado', 'lista'));

            return $fila;
        });
    }

    /**
     * Cuánto de la parte de la tienda se paga con estos renglones listos y
     * cuánto queda para otro pago (`espera`): así la cuenta siempre cierra.
     */
    private static function conLoQueSePagaDeLaTienda(array $cuenta, \Illuminate\Support\Collection $listas): array
    {
        $porPagar = round((float) $listas->whereIn('forma_pago', ['pool', self::ORIGEN_PARTE_POOL])->sum('monto_comision'));

        return array_merge($cuenta, [
            'por_pagar' => $porPagar,
            'espera'    => $cuenta['parte'] - $cuenta['ya_pagado'] - $porPagar,
        ]);
    }

    /** Lo compartido con cada tienda que todavía no le suma (o que ya le suma), con su orden y su cliente. */
    private function compartidasPorEntrar(string $mes, bool $yaCuentan = false): \Illuminate\Support\Collection
    {
        $filas = \App\Services\ComisionIndependientes::abonadoPorEntrar($mes, $yaCuentan);
        if ($filas->isEmpty()) return collect();

        // conCliente() viene escrita desde la comisión ("orden.cliente:…").
        $ordenes = Orden::with(['pagos', \Illuminate\Support\Str::after(self::conCliente(), 'orden.'), 'vendedor:id,nombre'])
            ->whereIn('id', $filas->pluck('id'))->get()->keyBy('id');

        return $filas->groupBy('tienda_abonada_id')->map(fn ($deLaTienda) => $deLaTienda->map(function ($f) use ($ordenes) {
            $o = $ordenes[$f->id];

            return [
                'orden_id'        => (int) $o->id,
                'referencia'      => $o->referencia,
                'cliente'         => $o->cliente?->nombre,
                'fecha'           => $o->created_at?->copy()->setTimezone(StatsController::TZ_NEGOCIO)->toDateString(),
                'vendedor_nombre' => $o->vendedor?->nombre,
                'compartida'      => true,
                'suma_a_ventas'   => (float) $f->parte,
                'valor_total'     => (float) $o->valor_total,
                'pagado'          => (float) $o->pagos->sum('monto'),
            ];
        })->values());
    }

    /**
     * Lo que gana una persona en un mes, explicado.
     *
     * Para el asistente de la página: cuando alguien pregunta "¿cuánto llevo?"
     * o "¿por qué me dio tan poco?", esto le da la cifra real y el porqué.
     * Usa el mismo enriquecer() que la pantalla, así que nunca puede contestar
     * un número distinto al que ve el usuario.
     */
    public function resumenParaAgente(int $vendedorId, string $mes): array
    {
        $comisiones = Comision::with(['orden.pagos', self::conCliente(), 'vendedor:id,nombre', 'tienda:id,nombre'])
            ->where('vendedor_id', $vendedorId)->where('mes_venta', $mes)->get();

        $vendedor = Usuario::find($vendedorId);

        // Su parte del 5% que dejó un independiente: ya son filas propias,
        // asi que vienen dentro de $comisiones como una mas.

        if ($comisiones->isEmpty()) {
            return [
                'tipo' => 'vendedor', 'mes' => $mes,
                'vendedor'   => $vendedor?->nombre,
                'sin_ventas' => true,
                'comision'   => 0,
                'nota' => "No tiene ninguna venta registrada en {$mes}.",
            ];
        }

        [$metas, $totalesTienda, $totalesVendedor] = $this->cargarTotales();
        $pools = $this->cargarPoolsTrimestrales($metas, $totalesTienda);
        $hoy   = self::hoy();

        $filas = $comisiones->map(fn ($c) => $this->enriquecer(
            $c, $metas, $totalesTienda, $totalesVendedor, $pools, $hoy
        ));

        $primera = $filas->first();

        // Con las reglas de ese mes y de su tienda: si alguien cambió el
        // porcentaje, el asistente no puede seguir diciendo 5% (Fase 3).
        $tiendaRegla = isset($primera['tienda_id']) ? (int) $primera['tienda_id'] : null;
        $pctRest = self::pctTexto(ReglasComision::numero('pct_restauracion', $mes, $tiendaRegla, $vendedorId));
        $restIva = ReglasComision::si('iva_en_restauracion', $mes, $tiendaRegla) ? 'sin IVA' : 'sin quitarle el IVA';
        $explica = [
            'restauracion_5' => "restauración: {$pctRest} del valor ({$restIva}), aparte de la bonificación de la tienda y sin depender de la meta",
            'restauracion_equipo' => ReglasComision::valor('reparto_restauracion', $mes, $tiendaRegla) === 'autor_primero'
                ? "restauración de la tienda: de ese {$pctRest}, quien la hizo se lleva su parte y el resto se parte entre los demás que estaban ese día"
                : "restauración de la tienda: ese {$pctRest} se parte entre quienes estaban ese día",
            'sin_meta_5'     => 'no reparte la bonificación de la tienda: valor ' . self::cuentaDeVenta('pct_individual', $mes, $tiendaRegla, $vendedorId) . ', sin dividir con nadie',
            'reemplazo_ventas' => 'la vendió cubriendo a alguien en esa tienda: valor ' . self::cuentaDeVenta('pct_reemplazo', $mes, $tiendaRegla, $vendedorId)
                . '; no suma a la meta ni a la bonificación de la tienda',
            'pool'           => ReglasComision::valor('reparto_pool', $mes, $tiendaRegla) === 'iguales'
                ? 'por la bonificación de la tienda, en partes iguales entre el equipo'
                : 'por la bonificación de la tienda, según los días que estuvo cada quien',
            'abono_almacen'  => 'su parte del ' . self::pctTexto(ReglasComision::numero('almacen_pct', $mes, $tiendaRegla))
                . ' de una venta que alguien compartió con su tienda',
        ];

        return [
            'tipo'      => 'vendedor',
            'mes'       => $mes,
            'vendedor'  => $vendedor?->nombre,
            'tienda'    => $primera['tienda_nombre'] ?? null,
            'periodicidad' => $primera['periodicidad'] ?? 'mensual',
            'comision_total'  => $filas->sum('monto_comision'),
            'de_sus_ventas'   => $filas->reject(fn ($f) => $f['abono_de_almacen'])->sum('monto_comision'),
            'del_5_por_ciento_de_almacen' => $filas->where('abono_de_almacen', true)->sum('monto_comision'),
            'ya_puede_cobrar' => $filas->where('estado_calculado', 'lista')->sum('monto_comision'),
            'ya_pagada'       => $filas->where('estado_calculado', 'pagada')->sum('monto_comision'),
            'todavia_no'      => $filas->where('estado_calculado', 'pendiente')->sum('monto_comision'),
            'vendio'          => $filas->sum('valor_orden'),
            // Lo que se ha llevado de anticipo y todavía no se le descuenta:
            // al pagarle la comisión se le resta (si no alcanza, lo sigue debiendo).
            'anticipos_que_debe' => AnticiposComision::debeHasta($vendedorId,
                self::esTiendaTrimestral((int) ($primera['tienda_id'] ?? 0), $mes)
                    ? self::mesesDeTrimestre(self::trimestreDeMes($mes))[2] : $mes),
            'meta_de_su_tienda'   => $primera['meta_tienda'] ?? 0,
            // Lo que le cuenta a la meta (con el 50% pagado), no todo lo vendido.
            'lleva_la_tienda'     => $primera['total_tienda_mes'] ?? 0,
            'asesores_que_reparten' => count($this->pesosDe($mes, (int) $primera['tienda_id'])) ?: ($primera['divisor_asesores'] ?? 1),
            // Su fracción del pool: días suyos sobre días de todo el equipo.
            'su_parte_del_pool'   => ($primera['partes_dias'] ?? 0) > 0
                ? round($primera['parte_dias'] / $primera['partes_dias'] * 100, 1) . '%'
                : null,
            'ordenes' => $filas->map(fn ($f) => [
                'orden'          => $f['orden_referencia'] ?? ('#' . $f['orden_numero']),
                'valor'          => $f['valor_orden'],
                'es_restauracion' => $f['es_restauracion'],
                'comision'       => $f['monto_comision'],
                'como_se_paga'   => $explica[$f['forma_pago']] ?? $f['forma_pago'],
                'estado'         => $f['estado_calculado'],
                'se_paga_el'     => $f['fecha_disponible'],
                'cliente_ya_pago_la_mitad' => $f['req_50_pct'],
                'pct_pagado_por_el_cliente' => $f['pct_pagado'],
            ])->values()->all(),
            'para_cobrar_hacen_falta_dos_cosas' =>
                'que llegue la fecha de pago (' . self::cuandoSePagaTexto($mes, $tiendaRegla)
                . '; en las tiendas trimestrales, contando desde el cierre del trimestre) y que el cliente haya pagado '
                . 'al menos el ' . self::pctTexto(ReglasComision::numero('req_pagado_pct', $mes, $tiendaRegla)) . ' de la orden.',
        ];
    }

    /** Una fracción como la dicen las pantallas: 0,05 → "5%", 0,055 → "5,5%". */
    public static function pctTexto(float $fraccion): string
    {
        return rtrim(rtrim(number_format($fraccion * 100, 2, ',', ''), '0'), ',') . '%';
    }

    /**
     * La cuenta de una venta en palabras, con las reglas de ese mes: "÷ 1,19 ×
     * 5%", o "× 5%" si en esa tienda a la venta no se le quita el IVA. Las
     * notas del asistente la tenían escrita a mano (Fase 3).
     */
    private static function cuentaDeVenta(string $clavePct, string $mes, ?int $tiendaId, ?int $usuarioId = null): string
    {
        $pct = self::pctTexto(ReglasComision::numero($clavePct, $mes, $tiendaId, $usuarioId));
        if (! ReglasComision::si('iva_en_venta', $mes, $tiendaId)) return "× {$pct}";

        $divisor = rtrim(rtrim(number_format(ReglasComision::numero('iva_divisor', $mes), 4, ',', ''), '0'), ',');

        return "÷ {$divisor} × {$pct}";
    }

    /**
     * La cuenta del pool MENSUAL en palabras: "÷ 1,19 × 5%" de siempre, o por
     * tramos, y con el bono si la tienda lo tiene (pieza 8).
     */
    public static function cuentaDelPoolTexto(string $mes, ?int $tiendaId): string
    {
        $texto = ReglasComision::valor('formula_pool', $mes, $tiendaId) === 'tramos'
            ? 'por tramos (' . ReglasComision::valorTexto('tramos_pool', ReglasComision::valor('tramos_pool', $mes, $tiendaId))
                . '; cada tramo paga su porcentaje solo sobre lo que cae en él'
                . (ReglasComision::si('iva_en_venta', $mes, $tiendaId) ? ', sin IVA' : '') . ')'
            : self::cuentaDeVenta('pct_pool', $mes, $tiendaId);
        $bono = (float) ReglasComision::valor('bono_meta', $mes, $tiendaId);

        return $bono > 0 ? $texto . ' + un bono de ' . ReglasComision::valorTexto('bono_meta', $bono) . ' para el equipo' : $texto;
    }

    /** "el 20 del mes siguiente", con el día y la espera que rigen ese mes. */
    private static function cuandoSePagaTexto(string $mes, ?int $tiendaId): string
    {
        $dia   = (int) ReglasComision::numero('dia_pago', $mes, $tiendaId);
        $espera = (int) ReglasComision::numero('meses_espera', $mes, $tiendaId);

        return match ($espera) {
            0       => "el {$dia} del mismo mes",
            1       => "el {$dia} del mes siguiente",
            default => "el {$dia}, {$espera} meses después",
        };
    }

    /** Cómo va la meta de una tienda, para el asistente de la página. */
    public function avanceMetaParaAgente(int $tiendaId, string $mes): array
    {
        [$metas, $totalesTienda, ] = $this->cargarTotales();

        $clave  = $tiendaId . '_' . $mes;
        $meta   = isset($metas[$clave]) ? (float) $metas[$clave]->meta : 0.0;
        $ventas = isset($totalesTienda[$clave]) ? (float) $totalesTienda[$clave]->total : 0.0;
        $tienda = Tienda::find($tiendaId);

        if ($meta <= 0) {
            return [
                'tienda' => $tienda?->nombre, 'mes' => $mes,
                'tiene_meta' => false,
                'vendio' => $ventas,
                'nota' => 'Esta tienda no tiene meta, así que no hay bonificación de la tienda: cada quien cobra lo suyo '
                        . self::cuentaDeVenta('pct_individual', $mes, $tiendaId) . '.',
            ];
        }

        // Entre quiénes de verdad: el equipo con sus reemplazos, por días, no
        // el divisor guardado en la meta, que se queda viejo.
        $pesos   = $this->pesosDe($mes, $tiendaId);
        $nombres = Usuario::whereIn('id', array_keys($pesos))->pluck('nombre', 'id');

        if (self::esTiendaTrimestral($tiendaId, $mes)) {
            // La misma cuenta que la pantalla: el trimestre entero, con lo que
            // tiene la mitad pagada y el déficit que arrastra.
            $pools  = $this->cargarPoolsTrimestrales($metas, $totalesTienda);
            $cuenta = $this->cuentaDelTrimestre($tiendaId, $mes, $metas, $totalesTienda, $pools);

            return [
                'tienda' => $tienda?->nombre, 'mes' => $mes, 'tiene_meta' => true,
                'periodicidad' => self::TRIMESTRAL,
                'trimestre'    => $cuenta,
                'pool_del_trimestre' => $cuenta['pool_pagado'],
                'le_falta_vender'    => $cuenta['falta_para_cobrar'],
                'nota' => (function () use ($mes, $tiendaId) {
                    // El trimestre se calcula con las reglas de su último mes.
                    $mesRegla = self::mesesDeTrimestre(self::trimestreDeMes($mes))[2];
                    $pagado   = self::pctTexto(ReglasComision::numero('meta_req_pagado_pct', $mesRegla, $tiendaId));

                    return "Esta tienda liquida por trimestre: se suman (lo que tiene el {$pagado} pagado − la meta) "
                        . 'de los tres meses'
                        . (ReglasComision::si('arrastra_deuda_trimestre', $mesRegla, $tiendaId)
                            ? ', se descuenta lo que arrastra del trimestre anterior, ' : ', ')
                        . self::cuentaDeVenta('pct_pool', $mesRegla, $tiendaId) . ', '
                        . (ReglasComision::valor('reparto_pool', $mesRegla, $tiendaId) === 'iguales'
                            ? 'y se reparte en partes iguales entre el equipo.'
                            : 'y se reparte por los días que estuvo cada quien en el trimestre.');
                })(),
            ];
        }

        // Mensual: el libro del pool, la misma cuenta con la que se paga. Solo
        // cuenta lo que tiene la mitad pagada por el cliente.
        $libro  = $this->libroDelPool($tiendaId, $mes, $meta);
        $cuenta = (float) $libro['ventas'];
        $pool   = (float) $libro['pool'];
        $suma   = array_sum($pesos);

        return [
            'tienda' => $tienda?->nombre,
            'mes'    => $mes,
            'tiene_meta'   => true,
            'periodicidad' => self::MENSUAL,
            'meta'   => $meta,
            'vendio' => $ventas,
            // Lo que de verdad cuenta para la meta: con la mitad pagada.
            'cuenta_para_la_meta' => round($cuenta),
            'vendido_sin_la_mitad_pagada' => round(max(0, $ventas - $cuenta)),
            'ya_alcanzo_la_meta' => $cuenta >= $meta,
            'le_falta_vender'    => round(max(0, $meta - $cuenta)),
            'pool_del_mes'       => round($pool),
            // Por tramos: cuánto le falta para el siguiente (null si no aplica).
            'siguiente_tramo'    => (function () use ($cuenta, $meta, $tiendaId, $mes) {
                $s = self::desglosePool($cuenta, $meta, $tiendaId, $mes)['siguiente'];

                return $s ? ['porcentaje' => self::pctTexto($s['pct']), 'le_falta_vender' => round($s['falta'])] : null;
            })(),
            'asesores_que_reparten' => count($pesos) ?: (isset($metas[$clave]) ? max(1, (int) $metas[$clave]->divisor_asesores) : 1),
            'reparto' => collect($pesos)->map(fn ($peso, $vid) => [
                'nombre' => $nombres[$vid] ?? '—',
                'dias'   => (int) round($this->diasDe($mes, $tiendaId)[$vid] ?? 0),
                'parte'  => $suma > 0 ? round($pool * $peso / $suma) : 0,
            ])->values()->all(),
            'nota' => 'La bonificación de la tienda es (lo que tiene el '
                    . self::pctTexto(ReglasComision::numero('meta_req_pagado_pct', $mes, $tiendaId)) . ' pagado − la meta) '
                    . self::cuentaDelPoolTexto($mes, $tiendaId) . ', repartido entre el equipo '
                    . (ReglasComision::valor('reparto_pool', $mes, $tiendaId) === 'iguales'
                        ? 'en partes iguales.' : 'según los días que estuvo cada quien.')
                    . (ReglasComision::si('restauracion_suma_meta', $mes, $tiendaId)
                        ? ' En esta tienda las restauraciones cuentan como ventas: suman a la meta y entran a la bonificación de la tienda.'
                        : ' Las restauraciones no entran aquí.'),
        ];
    }

    // GET /api/comisiones/asesores-asignados?mes=YYYY-MM
    public function getAsesoresAsignados(Request $request)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $mes = self::mesPedido($request);
        if ($mes === null) return response()->json(['message' => 'Mes inválido (YYYY-MM).'], 422);

        try {
            // Los nombres de todas las tiendas de una vez: `$a->tienda` iba a la
            // base por cada asesor (tres veces la misma tienda, una por persona).
            $nombresTienda = \App\Models\Tienda::pluck('nombre', 'id');

            // Se arrastra la última lista puesta: el equipo casi nunca cambia y
            // nadie lo vuelve a registrar cada mes. Antes se filtraba por el
            // mes exacto y en agosto salían todas las tiendas sin gente.
            $asignados = collect(TiendaAsesor::vigentesEn($mes))
                ->flatten(1)
                ->map(fn ($a) => [
                    'id'              => $a->id,
                    'tienda_id'       => $a->tienda_id,
                    'tienda_nombre'   => $nombresTienda[$a->tienda_id] ?? null,
                    'vendedor_id'     => $a->vendedor_id,
                    'vendedor_nombre' => $a->vendedor?->nombre,
                    // Viene de un mes anterior. Al tocar el equipo se copia a
                    // este mes primero, para no reescribir uno ya pagado.
                    'heredado_de'     => $a->mes === $mes ? null : $a->mes,
                ])
                ->values();
        } catch (\Exception $e) {
            $asignados = collect([]);
        }

        return response()->json($asignados);
    }

    // POST /api/comisiones/asesores-asignados
    /**
     * PATCH /api/comisiones/tiendas/{id}/compartidas
     *
     * Prende o apaga el reparto de una tienda. No toca lo ya pagado: cambia
     * cómo se calcula de aquí en adelante y lo que todavía está pendiente.
     */
    public function setComisionesCompartidas(Request $request, int $tiendaId)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $data = $request->validate(['comparte' => 'required|boolean']);

        $tienda = Tienda::findOrFail($tiendaId);
        $antes  = (bool) $tienda->comisiones_compartidas;
        $tienda->update(['comisiones_compartidas' => $data['comparte']]);

        self::olvidarQuienComparte();
        self::anotar('compartidas', $tienda->id, null, ['antes' => $antes, 'despues' => (bool) $data['comparte']]);

        return response()->json([
            'tienda_id'              => $tienda->id,
            'nombre'                 => $tienda->nombre,
            'comisiones_compartidas' => (bool) $tienda->comisiones_compartidas,
        ]);
    }

    /**
     * PATCH /api/comisiones/tiendas/{id}/periodicidad
     *
     * Si la tienda liquida el pool cada mes o cada trimestre. Queda guardado en
     * la tienda; antes salía del nombre escrito en el código.
     *
     * No se deja cambiar si la tienda ya tiene comisiones pagadas en el
     * periodo en curso: cambiaría las reglas de algo que ya se liquidó.
     */
    public function setPeriodicidad(Request $request, int $tiendaId)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $data   = $request->validate(['periodicidad' => 'required|in:' . self::MENSUAL . ',' . self::TRIMESTRAL]);
        $tienda = Tienda::findOrFail($tiendaId);
        $antes  = $tienda->comision_periodicidad ?? self::MENSUAL;

        if ($antes === $data['periodicidad']) {
            return response()->json(['tienda_id' => $tienda->id, 'periodicidad' => $antes]);
        }

        $trimestre = self::trimestreDeMes(self::hoy()->format('Y-m'));
        $pagadas = Comision::where('tienda_id', $tienda->id)
            ->whereIn('mes_venta', self::mesesDeTrimestre($trimestre))
            ->where('estado', 'pagada')->exists();
        if ($pagadas) {
            return response()->json(['message' => 'Esta tienda ya tiene bonificaciones pagadas en este trimestre: '
                . 'cambiarle la periodicidad cambiaría cómo se calculó lo que ya salió. Hazlo al empezar el próximo trimestre.'], 422);
        }

        $tienda->update(['comision_periodicidad' => $data['periodicidad']]);
        self::olvidarPeriodicidades();

        // La fecha en que se puede cobrar depende de esto: se pone al día en
        // lo que está sin pagar.
        Comision::where('tienda_id', $tienda->id)->where('estado', '!=', 'pagada')->get()
            ->each(fn ($c) => $c->update([
                'fecha_disponible' => self::calcularFechaDisponible(Carbon::parse($c->fecha_venta), (int) $tienda->id),
            ]));

        self::anotar('periodicidad', $tienda->id, null, ['antes' => $antes, 'despues' => $data['periodicidad']]);

        return response()->json(['tienda_id' => $tienda->id, 'periodicidad' => $data['periodicidad']]);
    }

    /**
     * GET /api/comisiones/anticipos
     *
     * Quién tiene anticipo de comisión, de cuánto, lo que debe hoy y sus
     * últimos movimientos (lo que se llevó cada mes y lo que se le descontó).
     */
    public function anticipos(Request $request)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }
        if (! AnticiposComision::hayTablas()) {
            return response()->json([]);
        }

        $hoy = self::hoy()->format('Y-m');
        AnticiposComision::asegurarHasta($hoy);

        $vigentes = AnticiposComision::vigentesEn($hoy);
        // También quien tiene la configuración puesta para más adelante.
        $ids = DB::table('comision_anticipos_config')->distinct()->pluck('vendedor_id')
            ->merge(DB::table('comision_anticipos')->distinct()->pluck('vendedor_id'))
            ->map(fn ($v) => (int) $v)->unique()->values();

        $usuarios = Usuario::whereIn('id', $ids)->with('tiendaDefault:id,nombre')->get()->keyBy('id');

        // Lo de todos los vendedores en cuatro consultas, no cuatro por
        // vendedor (eran ~50 con una docena de personas). Mismo orden y mismo
        // tope de 24 movimientos que antes, aplicados en memoria.
        $proximos = DB::table('comision_anticipos_config')->whereIn('vendedor_id', $ids)
            ->where('desde_mes', '>', $hoy)->orderBy('desde_mes')->orderBy('id')->get()
            ->groupBy(fn ($f) => (int) $f->vendedor_id)->map->first();
        $movimientos = DB::table('comision_anticipos as a')
            ->leftJoin('comisiones as c', 'c.id', '=', 'a.comision_id')
            ->whereIn('a.vendedor_id', $ids)->orderByDesc('a.mes')->orderByDesc('a.id')
            ->get(['a.vendedor_id', 'a.id', 'a.tipo', 'a.mes', 'a.monto', 'a.editado_a_mano', 'a.nota', 'a.created_at', 'a.clave', 'c.fecha_pago'])
            ->groupBy(fn ($f) => (int) $f->vendedor_id);
        $deudas = AnticiposComision::debeHastaDeVarios(
            $ids->mapWithKeys(fn ($vid) => [$vid => [$vid, $hoy]])->all()
        );

        return response()->json($ids->map(function ($vid) use ($vigentes, $usuarios, $proximos, $movimientos, $deudas) {
            $cfg  = $vigentes[$vid] ?? null;
            $prox = $proximos[$vid] ?? null;
            $mov  = collect($movimientos[$vid] ?? [])->take(24)
                ->map(function ($m) {
                    // Un abono no se corrige como el anticipo del mes: se quita.
                    $m->es_abono = AnticiposComision::esAbono($m->clave);
                    // Lo cobrado de más por una venta cancelada: no se corrige como el anticipo del mes.
                    $m->es_cobro_de_mas = \App\Services\BonificacionCobradaDeMas::esCobroDeMas($m->clave);
                    unset($m->vendedor_id, $m->clave);
                    return $m;
                })->values();

            return [
                'vendedor_id' => $vid,
                'nombre'      => $usuarios[$vid]->nombre ?? "#$vid",
                'tienda'      => $usuarios[$vid]?->tiendaDefault?->nombre,
                'activo'      => (bool) ($cfg->activo ?? false),
                'monto'       => (float) ($cfg->monto ?? 0),
                'desde_mes'   => $cfg->desde_mes ?? null,
                'proximo'     => $prox ? ['desde_mes' => $prox->desde_mes, 'monto' => (float) $prox->monto, 'activo' => (bool) $prox->activo] : null,
                // Todo lo que se ha llevado hasta hoy menos lo ya descontado.
                'debe'        => $deudas[$vid],
                'movimientos' => $mov,
            ];
        })->sortBy('nombre')->values());
    }

    /**
     * POST /api/comisiones/anticipos
     *
     * Activa, cambia el monto o apaga el anticipo de un vendedor desde un mes
     * en adelante (el actual si no se dice). No se puede poner para un mes
     * que ya pasó: lo pasado se corrige mes por mes.
     */
    public function setAnticipo(Request $request)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }
        if (! AnticiposComision::hayTablas()) {
            return response()->json(['message' => 'Falta correr la migración de anticipos.'], 503);
        }

        $hoy  = self::hoy()->format('Y-m');
        $data = $request->validate([
            'vendedor_id' => 'required|integer|exists:usuarios,id',
            'monto'       => 'required|numeric|min:0|max:100000000',
            'activo'      => 'required|boolean',
            'desde_mes'   => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]);
        $desde = $data['desde_mes'] ?? $hoy;
        if ($desde < $hoy) {
            return response()->json(['message' => 'No se puede cambiar desde un mes que ya pasó. '
                . 'Para corregir lo que se llevó en un mes anterior, edita ese mes.'], 422);
        }

        $antes = AnticiposComision::vigentesEn($desde)[(int) $data['vendedor_id']] ?? null;

        DB::table('comision_anticipos_config')->updateOrInsert(
            ['vendedor_id' => $data['vendedor_id'], 'desde_mes' => $desde],
            ['monto' => round((float) $data['monto']), 'activo' => $data['activo'],
             'creado_por' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]
        );
        AnticiposComision::asegurarHasta(max($desde, $hoy));

        self::anotar('anticipo_config', null, $desde, [
            'vendedor_id' => (int) $data['vendedor_id'],
            'antes'   => $antes ? ['monto' => (float) $antes->monto, 'activo' => (bool) $antes->activo] : null,
            'despues' => ['monto' => round((float) $data['monto']), 'activo' => (bool) $data['activo']],
        ]);

        return response()->json(['ok' => true, 'desde_mes' => $desde]);
    }

    /**
     * PUT /api/comisiones/anticipos/mes
     *
     * Lo que se llevó en un mes concreto, si no fue lo de siempre (tomó menos,
     * más, o ese mes no tomó: 0). También sirve para anotar un anticipo suelto
     * a quien no lo tiene fijo. Lo corregido a mano no lo vuelve a pisar la
     * configuración.
     */
    public function setAnticipoDelMes(Request $request)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }
        if (! AnticiposComision::hayTablas()) {
            return response()->json(['message' => 'Falta correr la migración de anticipos.'], 503);
        }

        $data = $request->validate([
            'vendedor_id' => 'required|integer|exists:usuarios,id',
            'mes'         => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'monto'       => 'required|numeric|min:0|max:100000000',
            'nota'        => 'nullable|string|max:200',
        ]);
        if ($data['mes'] > self::hoy()->format('Y-m')) {
            return response()->json(['message' => 'Ese mes todavía no ha llegado.'], 422);
        }

        $clave = AnticiposComision::claveDe((int) $data['vendedor_id'], $data['mes']);
        $antes = DB::table('comision_anticipos')->where('clave', $clave)->value('monto');

        DB::table('comision_anticipos')->updateOrInsert(
            ['clave' => $clave],
            ['vendedor_id' => $data['vendedor_id'], 'tipo' => AnticiposComision::ANTICIPO, 'mes' => $data['mes'],
             'monto' => round((float) $data['monto']), 'editado_a_mano' => true, 'nota' => $data['nota'] ?? null,
             'creado_por' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]
        );

        self::anotar('anticipo_mes', null, $data['mes'], [
            'vendedor_id' => (int) $data['vendedor_id'],
            'antes' => $antes !== null ? (float) $antes : null, 'despues' => round((float) $data['monto']),
            'motivo' => $data['nota'] ?? null,
        ]);

        return response()->json([
            'ok'   => true,
            'debe' => AnticiposComision::debeHasta((int) $data['vendedor_id'], self::hoy()->format('Y-m')),
        ]);
    }

    /**
     * POST /api/comisiones/abonos
     *
     * Le dieron a alguien una parte de una comisión que ya está lista, sin
     * pagarle todo (dueño, 2026-10-19: el pago de agosto ya había pasado y a
     * los vendedores les dieron un abono, no todo). Se anota el día que se da
     * y Listas sigue mostrando lo que falta; al pagar se descuenta como un
     * anticipo de ese mes (ver AnticiposComision::PREFIJO_ABONO).
     *
     * No cambia cuánto gana nadie: la comisión del mes se calcula igual, el
     * pool se reparte igual y la comisión queda registrada completa. Solo
     * cambia lo que se entrega el día del pago.
     *
     * Tope: lo que falta por entregarle de ese mes. Un abono de más quedaría
     * como deuda para los meses siguientes, y eso es un anticipo, no un abono.
     */
    public function registrarAbono(Request $request)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }
        if (! AnticiposComision::hayTablas()) {
            return response()->json(['message' => 'Falta correr la migración de anticipos.'], 503);
        }

        $data = $request->validate([
            'vendedor_id' => 'required|integer|exists:usuarios,id',
            'mes'         => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'monto'       => 'required|numeric|min:1|max:100000000',
            'nota'        => 'nullable|string|max:200',
        ]);
        $monto = round((float) $data['monto']);

        // Lo que le falta por entregar de ese mes, con la misma cuenta de Listas
        // (ya resta anticipos y abonos anteriores).
        $persona = collect($this->loQueHayPorPagar()['personas'])
            ->firstWhere('vendedor_id', (int) $data['vendedor_id']);
        $falta = round((float) collect($persona['bloques'] ?? [])
            ->where('mes', $data['mes'])->sum('entregar'));

        if ($falta <= 0) {
            return response()->json(['message' => 'No tiene bonificación lista sin pagar de ' . self::nombreDelMes($data['mes'])
                . '. El abono es para una bonificación que ya está en Listas.'], 422);
        }
        if ($monto > $falta) {
            return response()->json(['message' => 'El abono es más de lo que falta por entregarle de '
                . self::nombreDelMes($data['mes']) . ' ($' . number_format($falta, 0, ',', '.') . ').'], 422);
        }

        $id = DB::table('comision_anticipos')->insertGetId([
            'vendedor_id' => $data['vendedor_id'], 'tipo' => AnticiposComision::ANTICIPO, 'mes' => $data['mes'],
            'monto' => $monto, 'clave' => AnticiposComision::claveDeAbono((int) $data['vendedor_id'], $data['mes']),
            'editado_a_mano' => true, 'nota' => $data['nota'] ?? null,
            'creado_por' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        self::anotar('abono', null, $data['mes'], [
            'vendedor_id' => (int) $data['vendedor_id'], 'monto' => $monto,
            'faltaba' => $falta, 'queda' => $falta - $monto, 'motivo' => $data['nota'] ?? null,
        ]);

        return response()->json(['ok' => true, 'id' => $id, 'monto' => $monto, 'queda' => $falta - $monto]);
    }

    /**
     * DELETE /api/comisiones/abonos/{id}
     *
     * Un abono anotado por error. Solo mientras no se haya descontado: si ya
     * se pagó la comisión de ese mes, quitarlo dejaría el descuento sin su
     * abono (se deshace primero el pago).
     */
    public function quitarAbono(Request $request, int $id)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $fila = AnticiposComision::hayTablas() ? DB::table('comision_anticipos')->where('id', $id)->first() : null;
        if (! $fila || $fila->tipo !== AnticiposComision::ANTICIPO || ! AnticiposComision::esAbono($fila->clave)) {
            return response()->json(['message' => 'Ese abono no existe.'], 404);
        }

        // Hasta el mes del abono: los anticipos de meses siguientes que todavía
        // debe no cuentan (si no, parecía que el abono seguía sin descontarse).
        $debe = AnticiposComision::debeHasta((int) $fila->vendedor_id, $fila->mes);
        if ($debe < round((float) $fila->monto)) {
            return response()->json(['message' => 'Ese abono ya se descontó al pagar la bonificación. '
                . 'Para quitarlo, primero deshaz ese pago.'], 422);
        }

        DB::table('comision_anticipos')->where('id', $id)->delete();

        self::anotar('abono_quitado', null, $fila->mes, [
            'vendedor_id' => (int) $fila->vendedor_id, 'monto' => (float) $fila->monto, 'nota' => $fila->nota,
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * PATCH /api/comisiones/ordenes/{id}/fuera-del-pool
     *
     * Marca (o desmarca) una orden para que no sume a la meta ni al pool de su
     * tienda y no pague comisión a nadie. Dueño, 2026-10-23: en Decasa Norte
     * las ventas de Jessica Rincón ya se le pagaron aparte y las FV2 de
     * Margarita no son del equipo, pero armaban el pool de agosto y septiembre.
     *
     * Es por orden y con motivo, no una regla de tienda: lo demás se calcula
     * igual. La orden sigue siendo venta (reportes, caja, inventario).
     *
     * Con una comisión de la orden ya pagada no se puede: esa plata ya salió
     * (se deshace el pago primero). Después del cambio se pide un recálculo,
     * porque el pool es de toda la tienda y cambia a todos los del mes.
     */
    public function fueraDelPool(Request $request, int $id)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }
        if (! \App\Support\Esquema::columna('ordenes', 'fuera_del_pool')) {
            return response()->json(['message' => 'Falta correr la migración de órdenes fuera de la bonificación de la tienda.'], 503);
        }

        $data = $request->validate([
            'fuera'  => 'required|boolean',
            'motivo' => 'required_if:fuera,true|nullable|string|max:200',
        ]);

        $orden = Orden::findOrFail($id);
        if ((bool) $orden->fuera_del_pool === (bool) $data['fuera']) {
            return response()->json(['ok' => true, 'fuera_del_pool' => (bool) $orden->fuera_del_pool]);
        }

        if (Comision::where('orden_id', $orden->id)->where('estado', 'pagada')->exists()) {
            return response()->json(['message' => 'Una bonificación de esta orden ya se pagó. Para cambiar esto, primero deshaz ese pago.'], 422);
        }

        $mes = Carbon::parse($orden->created_at)->setTimezone(StatsController::TZ_NEGOCIO)->format('Y-m');
        DB::table('ordenes')->where('id', $orden->id)->update($data['fuera']
            ? ['fuera_del_pool' => true, 'fuera_del_pool_motivo' => trim($data['motivo']),
               'fuera_del_pool_por' => $usuario->id, 'fuera_del_pool_at' => now()]
            : ['fuera_del_pool' => false, 'fuera_del_pool_motivo' => null,
               'fuera_del_pool_por' => null, 'fuera_del_pool_at' => null]);

        self::anotar($data['fuera'] ? 'fuera_del_pool' : 'vuelve_al_pool', self::tiendaParaComision($orden), $mes, [
            'orden_id' => $orden->id, 'orden' => $orden->referencia, 'valor' => (float) $orden->valor_total,
            'motivo'   => $data['fuera'] ? trim($data['motivo']) : null,
            'antes'    => $data['fuera'] ? null : $orden->fuera_del_pool_motivo,
        ]);

        // El pool de toda la tienda cambia: que se pongan al día todos.
        if (! in_array(self::estadoDelRecalculo()['estado'], ['pedido', 'corriendo'], true)) {
            \Illuminate\Support\Facades\Cache::put(self::CLAVE_RECALCULO,
                ['estado' => 'pedido', 'pedido_at' => now()->toIso8601String(), 'por' => $usuario->nombre], now()->addDay());
        }

        return response()->json(['ok' => true, 'fuera_del_pool' => (bool) $data['fuera']]);
    }

    /**
     * Deja escrito quién cambió qué en comisiones.
     *
     * Metas, equipos, reemplazos, el reparto de una tienda y los pagos mueven
     * plata de otros: tiene que quedar quién lo hizo y cuándo. Nunca tumba la
     * acción que anota: si la bitácora falla, se deja en el log y se sigue.
     */
    public static function anotar(string $accion, ?int $tiendaId, ?string $mes, array $detalle = []): void
    {
        try {
            self::$hayBitacora ??= \App\Support\Esquema::tabla('comisiones_bitacora');
            if (! self::$hayBitacora) return;

            DB::table('comisiones_bitacora')->insert([
                'usuario_id' => auth()->id(),
                'accion'     => $accion,
                'tienda_id'  => $tiendaId,
                'mes'        => $mes,
                'detalle'    => json_encode($detalle, JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('[DECASA] No se pudo anotar en la bitácora de bonificaciones', ['accion' => $accion, 'error' => $e->getMessage()]);
        }
    }

    private static ?bool $hayBitacora = null;

    /** GET /api/comisiones/bitacora?mes=YYYY-MM — los últimos cambios. */
    public function bitacora(Request $request)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }
        if (! \App\Support\Esquema::tabla('comisiones_bitacora')) {
            return response()->json([]);
        }

        $mes = $request->query('mes');
        if ($mes !== null && ! preg_match('/^\d{4}-\d{2}$/', (string) $mes)) {
            return response()->json(['message' => 'Mes inválido.'], 422);
        }

        return response()->json(DB::table('comisiones_bitacora as b')
            ->leftJoin('usuarios as u', 'u.id', '=', 'b.usuario_id')
            ->leftJoin('tiendas as t', 't.id', '=', 'b.tienda_id')
            ->when($mes, fn ($q) => $q->where(fn ($w) => $w->where('b.mes', $mes)->orWhereNull('b.mes')))
            ->orderByDesc('b.id')->limit(200)
            ->get(['b.id', 'b.accion', 'b.mes', 'b.detalle', 'b.created_at', 'u.nombre as usuario', 't.nombre as tienda'])
            ->map(function ($r) {
                $r->detalle = json_decode((string) $r->detalle, true);
                return $r;
            }));
    }

    public function addAsesor(Request $request)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $data = $request->validate([
            'tienda_id'   => 'required|integer|exists:tiendas,id',
            'mes'         => 'required|string|regex:/^\d{4}-\d{2}$/',
            'vendedor_id' => 'required|integer|exists:usuarios,id',
        ]);

        // Si el equipo de este mes venía arrastrado de uno anterior, se copia
        // primero: agregar a alguien no puede terminar cambiando la lista de un
        // mes que ya se pagó.
        TiendaAsesor::materializar($data['tienda_id'], $data['mes']);

        $asesor = TiendaAsesor::firstOrCreate([
            'tienda_id'   => $data['tienda_id'],
            'mes'         => $data['mes'],
            'vendedor_id' => $data['vendedor_id'],
        ]);

        $count = $this->sincronizarDivisor($data['tienda_id'], $data['mes']);

        // Quien entra al equipo entra también a las restauraciones y abonos
        // ya repartidos ese mes.
        $this->rehacerRepartos((int) $data['tienda_id'], [$data['mes']]);

        self::anotar('equipo_entra', (int) $data['tienda_id'], $data['mes'], ['vendedor_id' => (int) $data['vendedor_id']]);

        $asesor->load('vendedor:id,nombre');

        return response()->json([
            'id'              => $asesor->id,
            'tienda_id'       => $asesor->tienda_id,
            'vendedor_id'     => $asesor->vendedor_id,
            'vendedor_nombre' => $asesor->vendedor?->nombre,
            'divisor'         => $count,
        ], 201);
    }

    // DELETE /api/comisiones/asesores-asignados/{id}
    public function removeAsesor(Request $request, int $id)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $asesor   = TiendaAsesor::findOrFail($id);
        $tiendaId = $asesor->tienda_id;
        // El mes que se está viendo en pantalla, que puede no ser el de la
        // fila: si la lista viene arrastrada de un mes anterior, la fila que
        // se toca es la vieja. Quitarla ahí cambiaría un mes ya pagado.
        $mes = (string) $request->query('mes', $asesor->mes);
        if (! preg_match('/^\d{4}-\d{2}$/', $mes)) {
            return response()->json(['message' => 'Mes inválido.'], 422);
        }

        if ($mes !== $asesor->mes) {
            TiendaAsesor::materializar($tiendaId, $mes);
            TiendaAsesor::where('tienda_id', $tiendaId)
                ->where('mes', $mes)
                ->where('vendedor_id', $asesor->vendedor_id)
                ->delete();
        } else {
            $asesor->delete();
        }

        $divisor = $this->sincronizarDivisor($tiendaId, $mes);

        // Quien sale del equipo sale de los repartos del mes; su parte se
        // reparte entre los que quedan.
        $this->rehacerRepartos($tiendaId, [$mes]);

        self::anotar('equipo_sale', (int) $tiendaId, $mes, ['vendedor_id' => (int) $asesor->vendedor_id]);

        return response()->json(['divisor' => $divisor]);
    }

    /**
     * GET /api/comisiones/reemplazos?mes=YYYY-MM
     *
     * Quién estuvo cubriendo en otra tienda ese mes, y cuánto pesa cada quien
     * en el reparto. Se devuelven los días para poder explicar la cuenta sin
     * rehacerla a mano.
     */
    public function getReemplazos(Request $request)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $mes    = self::mesPedido($request);
        if ($mes === null) return response()->json(['message' => 'Mes inválido (YYYY-MM).'], 422);
        $inicio = Carbon::parse($mes . '-01')->startOfMonth();
        $fin    = $inicio->copy()->endOfMonth();

        $reemplazos = TiendaReemplazo::with([
                'tienda:id,nombre', 'usuario:id,nombre', 'reemplazaA:id,nombre',
            ])->queCuentan()
            ->whereDate('desde', '<=', $fin->toDateString())
            ->where(fn ($q) => $q->whereNull('hasta')->orWhereDate('hasta', '>=', $inicio->toDateString()))
            ->orderByDesc('desde')
            ->get()
            ->map(fn ($r) => [
                'id'              => $r->id,
                'tienda_id'       => $r->tienda_id,
                'tienda_nombre'   => $r->tienda?->nombre,
                'tipo'            => $r->tipo,
                'usuario_id'      => $r->usuario_id,
                'usuario_nombre'  => $r->usuario?->nombre,
                'reemplaza_a_id'  => $r->reemplaza_a_id,
                'reemplaza_a'     => $r->reemplazaA?->nombre,
                'desde'           => $r->desde?->toDateString(),
                'hasta'           => $r->hasta?->toDateString(),
                'nota'            => $r->nota,
            ]);

        // Cómo queda el reparto de cada tienda con esos días puestos.
        TiendaReemplazo::olvidarCache();
        $equipos = TiendaAsesor::vigentesEn($mes);
        $nombres = Usuario::whereIn('id', TiendaReemplazo::query()->pluck('usuario_id')
                ->merge(collect($equipos)->flatten(1)->pluck('vendedor_id')))
            ->pluck('nombre', 'id');

        $reparto = [];
        foreach (MetaTienda::vigentesEn($mes) as $tiendaId => $meta) {
            $base  = collect($equipos[$tiendaId] ?? [])->pluck('vendedor_id')->all();
            $pesos = TiendaReemplazo::pesosDelMes((int) $tiendaId, $mes, $base);
            // El porcentaje de cada uno con el reparto que tiene la tienda: por
            // días, o partes iguales (regla reparto_pool).
            $iguales = ReglasComision::valor('reparto_pool', $mes, (int) $tiendaId) === 'iguales';
            $total = ($iguales ? count($pesos) : array_sum($pesos)) ?: 1;

            $reparto[] = [
                'tienda_id' => (int) $tiendaId,
                'dias_mes'  => $inicio->copy()->endOfMonth()->day,
                'partes'    => collect($pesos)->map(fn ($dias, $uid) => [
                    'usuario_id' => (int) $uid,
                    'nombre'     => $nombres[$uid] ?? "#$uid",
                    'dias'       => (int) $dias,
                    'porcentaje' => round(($iguales ? 1 : $dias) / $total * 100, 1),
                ])->values(),
            ];
        }

        return response()->json(['reemplazos' => $reemplazos, 'reparto' => $reparto]);
    }

    /** POST /api/comisiones/reemplazos */
    public function addReemplazo(Request $request)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $data = $request->validate([
            'tienda_id'      => 'required|integer|exists:tiendas,id',
            'tipo'           => 'required|in:' . TiendaReemplazo::REEMPLAZO . ',' . TiendaReemplazo::TRASLADO,
            'usuario_id'     => 'required|integer|exists:usuarios,id',
            'reemplaza_a_id' => 'nullable|integer|exists:usuarios,id|different:usuario_id',
            'desde'          => 'required|date',
            'hasta'          => 'nullable|date|after_or_equal:desde',
            'nota'           => 'nullable|string|max:200',
        ]);

        $resultado = self::registrarMovimiento($data);
        if (is_string($resultado)) {
            return response()->json(['message' => $resultado], 422);
        }

        return response()->json($resultado->load('tienda:id,nombre', 'usuario:id,nombre', 'reemplazaA:id,nombre'), 201);
    }

    /**
     * Registra un reemplazo o un traslado y rehace los repartos de esos meses.
     *
     * Es lo que hace el botón de Reemplazos, separado para que una migración
     * pueda registrar uno que se quedó sin anotar a tiempo con las mismas
     * comprobaciones. Devuelve el movimiento, o el motivo por el que no se
     * puede registrar.
     */
    public static function registrarMovimiento(array $data): TiendaReemplazo|string
    {
        if ($data['tipo'] === TiendaReemplazo::REEMPLAZO) {
            // A quién se cubre tiene que ser del equipo de esa tienda. Es lo
            // que mantiene la cuenta como debe ser: el pool se sigue partiendo
            // entre los mismos, y el reemplazo se lleva la parte del que no
            // estuvo. Si se pudiera cubrir a alguien de fuera, se estaría
            // sumando una parte más y a todo el equipo le bajaría la comisión.
            $mes    = Carbon::parse($data['desde'])->format('Y-m');
            $equipo = collect(TiendaAsesor::vigentesEn($mes)[$data['tienda_id']] ?? [])
                ->pluck('vendedor_id')->map(fn ($v) => (int) $v);

            if (! $equipo->contains((int) ($data['reemplaza_a_id'] ?? 0))) {
                return 'A quien se reemplaza tiene que ser del equipo de esa tienda. '
                     . 'Si la persona se cambió de tienda, regístralo como traslado; '
                     . 'y si solo va a ayudar sin cubrir a nadie, no hace falta '
                     . 'registrar nada: sus ventas empujan la meta igual y cobra su 5%.';
            }
        } else {
            // Un traslado no cubre a nadie: entra como una parte más del
            // equipo desde el día que llegó. Un apoyo tampoco, y además no
            // entra a ningún reparto (solo cambia la tienda con la que trabaja).
            $data['reemplaza_a_id'] = null;
        }

        if ($choque = self::movimientoQueChoca($data)) {
            return $choque;
        }

        $reemplazo = TiendaReemplazo::create($data);
        TiendaReemplazo::olvidarCache();

        self::anotar('movimiento_nuevo', (int) $data['tienda_id'], substr((string) $data['desde'], 0, 7), [
            'id' => $reemplazo->id, 'tipo' => $data['tipo'], 'usuario_id' => (int) $data['usuario_id'],
            'reemplaza_a_id' => $data['reemplaza_a_id'] ?? null,
            'desde' => $data['desde'], 'hasta' => $data['hasta'] ?? null,
        ]);

        if ($data['tipo'] !== TiendaReemplazo::APOYO) {
            app(self::class)->rehacerRepartos((int) $data['tienda_id'], self::mesesEntre($data['desde'], $data['hasta'] ?? null));
        }

        return $reemplazo;
    }

    /** Marca de los traslados que escribe el cambio de sede, para reconocerlos. */
    public const NOTA_CAMBIO_DE_SEDE = 'Cambio de sede en el perfil';

    /**
     * A quien le cambian la sede en su perfil se le hace el traslado solo.
     *
     * Antes había que hacerlo a mano en dos sitios: registrar el traslado en
     * Reemplazos (por los días de este mes) y, al mes siguiente, sacarlo del
     * equipo de una tienda y meterlo en el de la otra. Es justo lo que se
     * hizo con Genesis al cerrar Circunvalar, y es fácil que se olvide una
     * de las dos partes: la persona sigue pesando días en una tienda donde
     * ya no está.
     *
     * Solo aplica a quien estaba en el EQUIPO de la tienda que deja: la sede
     * del perfil no mete a nadie en un reparto (un supervisor con sede en
     * Norte no cobra parte de Norte), así que a quien no estaba en ningún
     * equipo cambiarle la sede no le mueve nada de comisiones.
     *
     * Lo que se escribe, igual que a mano:
     *   - un traslado a la tienda nueva de hoy a fin de mes: en la de origen
     *     deja de contar esos días y en la nueva entra como uno más;
     *   - desde el mes siguiente, fuera del equipo de origen y dentro del
     *     de destino (las listas de este mes no se tocan: ya llevan sus días).
     *
     * Los casos que se contemplan aparte:
     *   - Está cubriendo a alguien (tiene un REEMPLAZO este mes): la sede se
     *     le cambió por lo temporal, no porque se vaya. No se toca nada; el
     *     reemplazo ya dice dónde está y hasta cuándo.
     *   - Ya tiene un traslado hecho a mano: no se le pone otro; los equipos
     *     del mes siguiente sí se corrigen.
     *   - Cambio por error y vuelta atrás el mismo mes: se deshace el que
     *     escribió el cambio anterior. Y si el mismo mes lo mandan a una
     *     tercera tienda, el traslado anterior se cierra ayer y empieza el
     *     nuevo hoy.
     *   - Sale de ventas (taller, despachador, independiente) o se le quita
     *     la tienda: sale del equipo desde el mes siguiente y no entra a
     *     ninguno.
     *   - La tienda que deja ya cerró: sigue valiendo como equipo de origen
     *     la última lista que tuvo, para que de todos modos entre al nuevo.
     *
     * @return array{traslado: bool, desde: ?int, hasta: ?int}|null  null si no había nada que mover
     */
    public static function trasladarPorCambioDeSede(Usuario $usuario, ?int $de, ?int $a): ?array
    {
        if (! $de || $de === $a) return null;
        if (! self::estabaEnElEquipo($de, (int) $usuario->id)) return null;

        $hoy = self::hoy();
        $mes = $hoy->format('Y-m');

        $movimientos = TiendaReemplazo::query()
            ->where('usuario_id', $usuario->id)
            ->whereDate('desde', '<=', $hoy->copy()->endOfMonth()->toDateString())
            ->where(fn ($q) => $q->whereNull('hasta')->orWhereDate('hasta', '>=', $hoy->toDateString()))
            ->get();

        // Está cubriendo a alguien: es temporal, y la sede se cambió por eso.
        if ($movimientos->contains(fn ($r) => $r->tipo === TiendaReemplazo::REEMPLAZO)) {
            return null;
        }

        // A dónde va. Sin tienda, o a la sede de independientes, no entra a
        // ningún equipo: solo sale del que tenía.
        $entra = $a && ! (bool) Tienda::where('id', $a)->value('es_independientes');

        // Si en la tienda a la que va ya figura en el equipo, está volviendo
        // a la suya —un cambio por error que se corrige— y no hace falta
        // traslado: ahí pesa el mes entero por la lista.
        $vuelveASuEquipo = $entra && self::estabaEnElEquipo($a, (int) $usuario->id);

        // Lo que escribió un cambio de sede anterior este mismo mes.
        $automatico = $movimientos->first(fn ($r) =>
            $r->tipo === TiendaReemplazo::TRASLADO && $r->nota === self::NOTA_CAMBIO_DE_SEDE
        );
        if ($automatico) {
            if ($vuelveASuEquipo || $automatico->desde->toDateString() === $hoy->toDateString()) {
                // Fue un error (vuelve a donde estaba) o lo cambiaron dos
                // veces el mismo día: ese traslado no pasó.
                $automatico->delete();
            } else {
                // A una tercera tienda: el anterior termina ayer.
                $automatico->update(['hasta' => $hoy->copy()->subDay()->toDateString()]);
            }
            TiendaReemplazo::olvidarCache();
        }

        $conTraslado = false;
        if ($entra && ! $vuelveASuEquipo) {
            $datos = [
                'tienda_id'      => $a,
                'tipo'           => TiendaReemplazo::TRASLADO,
                'usuario_id'     => $usuario->id,
                'reemplaza_a_id' => null,
                'desde'          => $hoy->toDateString(),
                'hasta'          => $hoy->copy()->endOfMonth()->toDateString(),
                'nota'           => self::NOTA_CAMBIO_DE_SEDE,
            ];
            // Ya tenía un traslado hecho a mano en estas fechas: no se le
            // pone otro encima; las listas del mes siguiente sí se corrigen.
            $conTraslado = self::movimientoQueChoca($datos) === null;
            if ($conTraslado) {
                TiendaReemplazo::create($datos);
                TiendaReemplazo::olvidarCache();
            }
        }

        $siguiente = $hoy->copy()->addMonthNoOverflow()->startOfMonth()->format('Y-m');

        TiendaAsesor::materializar($de, $siguiente);
        TiendaAsesor::where('tienda_id', $de)->where('mes', $siguiente)
            ->where('vendedor_id', $usuario->id)->delete();

        if ($entra) {
            TiendaAsesor::materializar($a, $siguiente);
            TiendaAsesor::firstOrCreate(['tienda_id' => $a, 'mes' => $siguiente, 'vendedor_id' => $usuario->id]);
        }
        TiendaAsesor::olvidarCache();

        $yo = new static;
        $yo->sincronizarDivisor($de, $siguiente);
        // Las restauraciones y abonos de este mes ya repartidos siguen a la
        // persona: en la tienda que deja sale de los de hoy en adelante, en
        // la nueva entra.
        $yo->rehacerRepartos($de, [$mes]);
        if ($entra) {
            $yo->sincronizarDivisor($a, $siguiente);
            $yo->rehacerRepartos($a, [$mes]);
        }

        return ['traslado' => $conTraslado, 'desde' => $de, 'hasta' => $entra ? $a : null];
    }

    /**
     * ¿Figura en la última lista de equipo que tuvo esa tienda?
     *
     * Se mira la lista cruda y no `vigentesEn`, que a una tienda cerrada ya
     * no le arrastra equipo: si a alguien le cambian la sede después de que
     * su tienda cerró —lo normal, el cierre va primero—, igual tiene que
     * entrar al equipo de la nueva.
     */
    private static function estabaEnElEquipo(int $tiendaId, int $usuarioId): bool
    {
        $ultimoMes = TiendaAsesor::where('tienda_id', $tiendaId)
            ->where('mes', '<=', self::hoy()->copy()->addMonthNoOverflow()->format('Y-m'))
            ->max('mes');
        if (! $ultimoMes) return false;

        return TiendaAsesor::where('tienda_id', $tiendaId)
            ->where('mes', $ultimoMes)
            ->where('vendedor_id', $usuarioId)
            ->exists();
    }


    /**
     * Una persona no puede estar en dos sitios a la vez, ni ser cubierta por
     * dos personas al tiempo. Devuelve el porqué, o null si no choca.
     *
     * Sin esto se podía registrar dos veces el mismo reemplazo y la cuenta
     * se descuadraba: a quien cubren se le restaban los días dos veces.
     */
    private static function movimientoQueChoca(array $data, ?int $ignorarId = null): ?string
    {
        $desde = $data['desde'];
        $hasta = $data['hasta'] ?? null;

        $solapa = fn () => TiendaReemplazo::query()
            ->when($ignorarId, fn ($q) => $q->where('id', '!=', $ignorarId))
            ->whereDate('desde', '<=', $hasta ?? '9999-12-31')
            ->where(fn ($q) => $q->whereNull('hasta')->orWhereDate('hasta', '>=', $desde));

        $mismo = $solapa()->where('usuario_id', $data['usuario_id'])->with('tienda:id,nombre')->first();
        if ($mismo) {
            return 'Esa persona ya tiene un movimiento en esas fechas ('
                . ($mismo->tienda?->nombre ?? 'otra tienda') . ', desde el '
                . $mismo->desde->format('d/m') . '). Cámbiale las fechas a ese o quítalo primero.';
        }

        if (! empty($data['reemplaza_a_id'])) {
            $cubierto = $solapa()->where('tienda_id', $data['tienda_id'])
                ->where('reemplaza_a_id', $data['reemplaza_a_id'])->with('usuario:id,nombre')->first();
            if ($cubierto) {
                return 'A esa persona ya la está cubriendo '
                    . ($cubierto->usuario?->nombre ?? 'alguien') . ' en esas fechas.';
            }
        }

        return null;
    }

    /**
     * Los meses 'YYYY-MM' que toca un movimiento. Sin fecha de regreso, hasta
     * el mes de hoy: lo que viene no tiene comisiones todavía.
     *
     * @return array<string>
     */
    private static function mesesEntre(string $desde, ?string $hasta): array
    {
        $m   = Carbon::parse($desde)->startOfMonth();
        $fin = Carbon::parse($hasta ?? self::hoy()->toDateString())->startOfMonth();
        // Un movimiento futuro tampoco tiene nada que rehacer todavía.
        $fin = $fin->min(self::hoy()->startOfMonth());

        $meses = [];
        while ($m->lte($fin)) {
            $meses[] = $m->format('Y-m');
            $m->addMonth();
        }

        return $meses;
    }

    /**
     * Rehace los repartos ya escritos de una tienda en esos meses.
     *
     * El pool se calcula al vuelo y reacciona solo. Pero el 5% de una
     * restauración de equipo y lo que deja un independiente se reparten en
     * FILAS —una por persona— que se escriben cuando entra la orden. Si
     * después se registra un reemplazo, o se cambia la fecha de vuelta, o
     * entra o sale alguien del equipo, esas filas se quedaban como estaban
     * hasta que a alguien se le ocurriera pulsar Recalcular: Paola seguía
     * apareciendo con su parte del abono de septiembre estando de
     * vacaciones desde el 1.
     *
     * Lo ya pagado no se toca (eso lo garantiza cada sincronizador).
     *
     * @return int  órdenes revisadas
     */
    private function rehacerRepartos(int $tiendaId, array $meses): int
    {
        if (! $meses) return 0;

        // Todo lo cacheado sale de lo que acaba de cambiar.
        $this->idsRestauracion = null;
        TiendaReemplazo::olvidarCache();
        TiendaAsesor::olvidarCache();

        $ordenIds = Comision::whereIn('mes_venta', $meses)
            ->where('tienda_id', $tiendaId)
            ->whereNotNull('orden_id')
            ->where('estado', '!=', 'pagada')
            ->distinct()->pluck('orden_id');

        $ordenes = Orden::with('pagos')->whereIn('id', $ordenIds)->get();
        foreach ($ordenes as $orden) {
            self::sincronizarValorOrden($orden);
        }

        // Y los renglones de quien no vendió: quien salió del reparto pierde
        // el suyo, quien entró lo gana.
        foreach ($meses as $mes) {
            $this->asegurarPartesDePool($mes);
        }

        return $ordenes->count();
    }

    /** Hoy, en el calendario de Colombia, como fecha sin hora. */
    public static function hoy(): Carbon
    {
        return Carbon::parse(Carbon::now(StatsController::TZ_NEGOCIO)->toDateString());
    }

    /**
     * PUT /api/comisiones/reemplazos/{id}
     *
     * Cambiar las fechas (o la nota) de un reemplazo ya registrado. Existe
     * porque la fecha de vuelta casi nunca es la que se anotó al principio:
     * alguien llega antes de lo previsto, o el regreso se corre. Antes la
     * única forma de corregirlo era borrar el reemplazo y crear uno nuevo,
     * lo que de paso le cambiaba el id y perdía el historial.
     */
    public function editReemplazo(Request $request, int $id)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $reemplazo = TiendaReemplazo::findOrFail($id);

        $data = $request->validate([
            'desde' => 'sometimes|date',
            'hasta' => 'nullable|date',
            'nota'  => 'nullable|string|max:200',
        ]);

        $resultado = self::editarMovimiento($reemplazo, $data);
        if (is_string($resultado)) {
            return response()->json(['message' => $resultado], 422);
        }

        return response()->json($resultado->load('tienda:id,nombre', 'usuario:id,nombre', 'reemplazaA:id,nombre'));
    }

    /**
     * Cambia las fechas (o la nota) de un movimiento y rehace los repartos de
     * los meses que tocaba antes y los que toca ahora. Lo usan el lápiz de
     * Bonificaciones → Reemplazos y la ficha del trabajador (Trabajadores →
     * "Va a reemplazar a alguien", UsuarioReemplazoController). Devuelve el
     * movimiento, o el motivo por el que no se puede.
     */
    public static function editarMovimiento(TiendaReemplazo $reemplazo, array $data): TiendaReemplazo|string
    {
        $desde = $data['desde'] ?? $reemplazo->desde->toDateString();
        $hasta = array_key_exists('hasta', $data) ? $data['hasta'] : $reemplazo->hasta?->toDateString();
        if ($hasta && Carbon::parse($hasta)->lt(Carbon::parse($desde))) {
            return 'La fecha de regreso no puede ser antes de que empezó.';
        }

        $choque = self::movimientoQueChoca([
            'tienda_id'      => $reemplazo->tienda_id,
            'usuario_id'     => $reemplazo->usuario_id,
            'reemplaza_a_id' => $reemplazo->reemplaza_a_id,
            'desde'          => $desde,
            'hasta'          => $hasta,
        ], $reemplazo->id);
        if ($choque) {
            return $choque;
        }

        // Los meses que tocaba ANTES y los que toca ahora: si vuelve el 15 en
        // vez del 30, lo repartido del 15 al 30 se tiene que rehacer.
        $meses = array_unique(array_merge(
            self::mesesEntre($reemplazo->desde->toDateString(), $reemplazo->hasta?->toDateString()),
            self::mesesEntre($desde, $hasta),
        ));

        $antes = ['desde' => $reemplazo->desde?->toDateString(), 'hasta' => $reemplazo->hasta?->toDateString()];

        $reemplazo->update($data);
        TiendaReemplazo::olvidarCache();

        self::anotar('movimiento_editado', (int) $reemplazo->tienda_id, substr($desde, 0, 7), [
            'id' => $reemplazo->id, 'antes' => $antes, 'despues' => ['desde' => $desde, 'hasta' => $hasta],
        ]);

        if ($reemplazo->tipo !== TiendaReemplazo::APOYO) {
            app(self::class)->rehacerRepartos((int) $reemplazo->tienda_id, $meses);
        }

        return $reemplazo->fresh();
    }

    /** DELETE /api/comisiones/reemplazos/{id} */
    public function removeReemplazo(Request $request, int $id)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        self::quitarMovimiento(TiendaReemplazo::findOrFail($id));

        return response()->json(['message' => 'Reemplazo eliminado.']);
    }

    /** Borra un movimiento y rehace los repartos que tocaba. Ver editarMovimiento. */
    public static function quitarMovimiento(TiendaReemplazo $reemplazo): void
    {
        $meses     = self::mesesEntre($reemplazo->desde->toDateString(), $reemplazo->hasta?->toDateString());

        $reemplazo->delete();
        TiendaReemplazo::olvidarCache();

        self::anotar('movimiento_quitado', (int) $reemplazo->tienda_id, $reemplazo->desde?->format('Y-m'), [
            'id' => $reemplazo->id, 'tipo' => $reemplazo->tipo, 'usuario_id' => (int) $reemplazo->usuario_id,
            'reemplaza_a_id' => $reemplazo->reemplaza_a_id,
            'desde' => $reemplazo->desde?->toDateString(), 'hasta' => $reemplazo->hasta?->toDateString(),
        ]);

        if ($reemplazo->tipo !== TiendaReemplazo::APOYO) {
            app(self::class)->rehacerRepartos((int) $reemplazo->tienda_id, $meses);
        }
    }

    /**
     * El divisor es cuánta gente hay en el equipo ese mes.
     *
     * Se guarda en la meta del mes, y si esa meta todavía no existe se crea
     * copiando la que rige por arrastre: sin fila propia el divisor se quedaba
     * en el del mes anterior y cambiar el equipo no movía el reparto.
     */
    /**
     * Le abre su renglón a quien no vendió nada en el mes.
     *
     * El pool de una tienda con meta se reparte entre todos los integrantes,
     * venda cada uno o no —en Norte siempre se parte en 3—. Quien no vendió no
     * tenía ninguna fila, así que su parte se calculaba pero no se la llevaba
     * nadie: no había dónde escribirla ni dónde marcarla como pagada.
     *
     * Se llama al abrir la pantalla y es idempotente: si ya tiene renglón —sea
     * por ventas suyas o por una parte creada antes— no hace nada.
     *
     * Solo para tiendas con meta: donde no hay pool, cada uno cobra el 5% de lo
     * suyo y sin ventas no hay nada que cobrar.
     */
    /**
     * De dónde sale cada peso de lo que se le va a pagar a alguien.
     *
     * La pantalla mostraba un solo número y para comprobarlo había que abrir
     * las órdenes una por una y sumar de cabeza. Acá quedan separadas las
     * cuatro formas en que se cobra —el pool, la restauración, lo que dejó un
     * independiente y el 5% suelto— más lo que entró por datáfono, que es lo
     * que explica por qué la base no es igual al valor de las ventas.
     *
     * @param  \Illuminate\Support\Collection  $items  Comisiones ya enriquecidas.
     */
    /**
     * Lo de una orden que el Excel de Listas necesita para explicarla, sacado
     * del renglón ya enriquecido (las mismas cifras que se pagan): cuánto vale
     * la orden entera, cuánto pagó el cliente y con qué, y lo que la franquicia
     * de la tarjeta le restó a la base.
     */
    /**
     * El cliente de la orden con su cédula, si la base la tiene: la plantilla
     * de los jefes la trae en cada renglón (Excel, 2026-11-25).
     */
    private static function conCliente(): string
    {
        return \App\Support\Esquema::columna('clientes', 'cedula') ? 'orden.cliente:id,nombre,cedula' : 'orden.cliente:id,nombre';
    }

    private static function ordenParaElExcel(array $i): array
    {
        $orden = $i['orden'] ?? [];
        $pagos = collect($orden['pagos'] ?? []);

        return [
            'cliente_cedula'    => $i['cliente_cedula'] ?? null,
            'valor_total_orden' => round((float) ($orden['valor_total'] ?? 0)),
            'pagado'            => round((float) $pagos->sum('monto')),
            'pct_pagado'        => $i['pct_pagado'] ?? 0,
            'req_50_pct'        => (bool) ($i['req_50_pct'] ?? false),
            'pagado_tarjeta'    => (float) ($i['pagado_tarjeta'] ?? 0),
            'costo_datafono'    => (float) ($i['costo_datafono'] ?? 0),
            // "efectivo: $2.000.000 · tarjeta: $1.000.000", para ver por qué se restó o no.
            'medios_de_pago'    => $pagos->groupBy(fn ($p) => $p['metodo'] ?? 'sin_metodo')
                ->map(fn ($p) => round((float) $p->sum('monto')))->all(),
            'es_compartida'     => (bool) ($orden['es_compartida'] ?? false),
            'origen'            => $i['origen'] ?? null,
            'tipo_orden'        => $i['tipo_orden'] ?? null,
            'fecha_disponible'  => isset($i['fecha_disponible']) ? substr((string) $i['fecha_disponible'], 0, 10) : null,
        ];
    }

    /**
     * La cuenta del pool de una tarjeta (persona y tienda en un mes), para el
     * Excel de Listas: el pool de la tienda, su parte por días y lo que ya se
     * le pagó de ese pool. Sale de una fila del pool, donde ya están con la
     * regla del 50 % y el libro de la tienda.
     */
    private static function cuentaDeLaTarjeta($items): array
    {
        $delPool  = fn ($i) => in_array($i['forma_pago'] ?? null, ['pool', self::ORIGEN_PARTE_POOL], true);
        $filaPool = $items->first($delPool);
        $pagadas  = $items->where('estado_calculado', 'pagada');

        return [
            'por_pool'         => $filaPool !== null,
            'meta_tienda'      => $filaPool ? round((float) $filaPool['meta_tienda']) : null,
            'total_tienda_mes' => $filaPool ? round((float) $filaPool['total_tienda_mes']) : null,
            // De eso, FV2 que entran al pool sin quitarles el IVA.
            'ventas_fv2'       => $filaPool ? round((float) ($filaPool['ventas_fv2_tienda_mes'] ?? 0)) : 0,
            'meta_cumplida'    => $filaPool ? (bool) $filaPool['meta_cumplida'] : null,
            'comision_pool'    => $filaPool ? (float) $filaPool['comision_pool'] : null,
            'comision_asesor'  => $filaPool ? (float) $filaPool['comision_asesor'] : null,
            'parte_dias'       => $filaPool ? (int) $filaPool['parte_dias'] : null,
            'partes_dias'      => $filaPool ? (int) $filaPool['partes_dias'] : null,
            'trimestre'        => $filaPool['trimestre'] ?? null,
            'ya_pagado_pool'   => round((float) $pagadas->filter($delPool)->sum(fn ($i) => (float) $i['monto_comision'])),
            'ya_pagado'        => round((float) $pagadas->sum(fn ($i) => (float) $i['monto_comision'])),
        ];
    }

    /**
     * El desglose de la tarjeta de un independiente, con la misma forma que
     * desglosarComision() para que la pantalla lo pinte igual. Sale de la
     * cuenta de ComisionIndependientes::delMes, no de sus renglones:
     *
     *  - "individual": sus ventas, solo suyas (comision_ventas_propias).
     *  - "bolson": su parte del bolsón de restauraciones de todos, sobre el
     *    bolsón entero (comision_restauraciones). Las dos suman su total.
     *  - por tipo y cómo se cobró: sus propias órdenes.
     *
     * @param array $i      su fila de delMes()['independientes']
     * @param \Illuminate\Support\Collection $suyas  sus órdenes de delMes()['ordenes']
     */
    private static function desgloseDeIndependiente(array $i, $suyas, array $indep, string $mes): array
    {
        $ventas  = $suyas->where('es_restauracion', false);
        $tarjeta = round((float) $suyas->sum(fn ($o) => (float) ($o['con_tarjeta'] ?? 0)));
        $restBolson = collect($indep['ordenes'])->where('es_restauracion', true)->count()
            + (ReglasComision::si('bolson_incluye_almacenes', $mes) ? count($indep['restauraciones_almacenes'] ?? []) : 0);
        $esFv2 = fn ($o) => str_starts_with((string) $o['referencia'], Orden::SERIE_FV2);

        $cero = ['ordenes' => 0, 'base' => 0, 'comision' => 0];

        return [
            'pool' => $cero, 'parte_equipo' => $cero, 'restauraciones' => $cero, 'de_independiente' => $cero,
            'individual' => [
                'ordenes'  => $ventas->count(),
                'base'     => round((float) $ventas->sum('valor')),
                'comision' => round((float) $i['comision_ventas_propias']),
                'etiqueta' => 'Sus ventas (solo suyas)',
            ],
            'bolson' => [
                'ordenes'  => $restBolson,
                'base'     => round((float) ($indep['bolson_restauraciones'] ?? 0)),
                'comision' => round((float) $i['comision_restauraciones']),
                'etiqueta' => 'Bolsón de restauraciones (de todos)',
            ],

            'pagado_tarjeta' => $tarjeta,
            'costo_datafono' => round($tarjeta * ReglasComision::numero('franquicia_pct', $mes)),
            'sin_tarjeta'    => max(0, round((float) $i['vendio']) - $tarjeta),

            'por_tipo' => [
                'venta' => [
                    'monto'    => round((float) $ventas->reject($esFv2)->sum('valor')),
                    'ordenes'  => $ventas->reject($esFv2)->count(),
                    'comision' => round((float) $ventas->reject($esFv2)->sum('paga')),
                ],
                'restauracion' => [
                    'monto'    => round((float) $suyas->where('es_restauracion', true)->sum('valor')),
                    'ordenes'  => $suyas->where('es_restauracion', true)->count(),
                    'comision' => round((float) $suyas->where('es_restauracion', true)->sum('paga')),
                ],
                'fv2' => [
                    'monto'    => round((float) $ventas->filter($esFv2)->sum('valor')),
                    'ordenes'  => $ventas->filter($esFv2)->count(),
                    'comision' => round((float) $ventas->filter($esFv2)->sum('paga')),
                ],
            ],
        ];
    }

    private function desglosarComision($items): array
    {
        $porForma = fn (string $forma) => $items->where('forma_pago', $forma);
        $suma     = fn ($col, string $campo) => round($col->sum(fn ($i) => (float) ($i[$campo] ?? 0)));

        $pool        = $porForma('pool');
        $partePool   = $porForma(self::ORIGEN_PARTE_POOL);
        $restaura    = $items->where('es_restauracion', true)->where('forma_pago', '!=', self::ORIGEN_ABONO);
        $abonos      = $porForma(self::ORIGEN_ABONO);
        // Lo que cobra quien reemplaza por lo que vendió también es suyo, sin
        // pool: va con lo individual.
        $sinMeta     = $items->whereIn('forma_pago', ['sin_meta_5', 'reemplazo_ventas']);

        $tarjeta = $suma($items, 'pagado_tarjeta');

        return [
            // Lo que se le paga, partido por el camino que lo genera.
            'pool'            => ['ordenes' => $pool->count(),      'base' => $suma($pool, 'valor_orden'),     'comision' => $suma($pool, 'monto_comision')],
            'parte_equipo'    => ['ordenes' => $partePool->count(), 'base' => 0,                               'comision' => $suma($partePool, 'monto_comision')],
            'restauraciones'  => ['ordenes' => $restaura->count(),  'base' => $suma($restaura, 'valor_orden'), 'comision' => $suma($restaura, 'monto_comision')],
            'de_independiente'=> ['ordenes' => $abonos->count(),    'base' => $suma($abonos, 'valor_orden'),   'comision' => $suma($abonos, 'monto_comision')],
            'individual'      => ['ordenes' => $sinMeta->count(),   'base' => $suma($sinMeta, 'valor_orden'),  'comision' => $suma($sinMeta, 'monto_comision')],

            // Cómo se cobró: lo que pasó por datáfono no comisiona completo,
            // y esto es lo que explica la diferencia contra el valor vendido.
            'pagado_tarjeta'  => $tarjeta,
            'costo_datafono'  => $suma($items, 'costo_datafono'),
            'sin_tarjeta'     => max(0, $suma($items, 'valor_orden') - $tarjeta),

            // Lo vendido partido por tipo de orden —normales, restauraciones
            // y FV2—, venga de donde venga: suyas, del pool o compartidas
            // con un independiente. Suma lo mismo que "vendidos" en la
            // tarjeta; la parte del pool sin orden no entra.
            'por_tipo'        => collect(['venta', 'restauracion', 'fv2'])->mapWithKeys(function ($tipo) use ($items, $suma) {
                $delTipo = $items->where('tipo_orden', $tipo);
                return [$tipo => [
                    'monto'    => $suma($delTipo, 'valor_orden'),
                    'ordenes'  => $delTipo->count(),
                    'comision' => $suma($delTipo, 'monto_comision'),
                ]];
            })->all(),
        ];
    }

    /**
     * Las cuentas de una tienda en el mes, de todos sus integrantes juntos.
     *
     * Cada tarjeta muestra lo de una persona, y para saber cuánto vendió la
     * tienda o cuánto se llevó el datáfono había que sumar tarjetas a mano.
     * Las filas de comisión ya vienen partidas sin repetir —una venta
     * compartida o una restauración repartida guardan en cada fila solo su
     * pedazo—, así que sumando `valor_orden` sale la tienda. Lo único que se
     * repite por fila es lo cobrado con tarjeta, que es de la orden entera:
     * eso se cuenta una vez por orden y en la parte que es de la tienda.
     *
     * @param  \Illuminate\Support\Collection  $items  Comisiones ya enriquecidas de una tienda.
     */
    /**
     * La cuenta entera de un trimestre de Pereira o Circunvalar, mes a mes.
     *
     * Esas tiendas tienen más piezas que las mensuales —tres metas, el
     * déficit que arrastran del trimestre anterior, el trimestre que se
     * congela al pagarse— y con solo el pool final no había cómo comprobar
     * que la cuenta estuviera bien. Aquí va cada pieza.
     */
    private function cuentaDelTrimestre(int $tiendaId, string $mesVenta, $metas, $totalesTienda, array $poolsTrimestrales): array
    {
        $trimestre = self::trimestreDeMes($mesVenta);
        $mesActual = Carbon::now(StatsController::TZ_NEGOCIO)->format('Y-m');
        $cuentan   = $this->totalesQueCuentan();

        $meses = [];
        foreach (self::mesesDeTrimestre($trimestre) as $mes) {
            $key     = $tiendaId . '_' . $mes;
            $meta    = isset($metas[$key]) ? (float) $metas[$key]->meta : 0.0;
            $cuenta  = (float) ($cuentan[$key] ?? 0);
            $vendido = isset($totalesTienda[$key]) ? (float) $totalesTienda[$key]->total : 0.0;
            $meses[] = [
                'mes'        => $mes,
                'meta'       => round($meta),
                'cuenta'     => round($cuenta),
                // Vendido pero sin la mitad pagada: todavía no suma.
                'sin_mitad'  => round(max(0, $vendido - $cuenta)),
                'diferencia' => round($cuenta - $meta),
                'futuro'     => $mes > $mesActual,
            ];
        }

        $info       = $poolsTrimestrales[$tiendaId . '_' . $trimestre] ?? null;
        $pasados    = collect($meses)->where('futuro', false);
        $acumulado  = $pasados->sum('diferencia');
        $metaFutura = collect($meses)->where('futuro', true)->sum('meta');
        // La deuda se guarda en pesos de comisión; en ventas es 1,19 ÷ 5% veces eso.
        $deudaVentas = self::poolAVentas((float) ($info['deficit_inicial'] ?? 0), $tiendaId, self::mesDeReglasDelTrimestre($trimestre));

        // El saldo que se va arrastrando, mes a mes, en ventas: arranca con la
        // deuda que trae del trimestre anterior; cada mes suma lo que vendió
        // (con la mitad pagada) y resta su meta. Si queda en negativo es deuda
        // que pasa al mes siguiente, y lo que sobre en un mes la paga. Al
        // cerrar el tercer mes, si el saldo es positivo eso es lo que comisiona;
        // si no, no hay comisión y la deuda sigue al trimestre que viene.
        $saldo = -$deudaVentas;
        foreach ($meses as $i => $m) {
            if ($m['futuro']) {
                $meses[$i]['saldo'] = null;
                $meses[$i]['deuda'] = null;
                continue;
            }
            $saldo += $m['diferencia'];
            $meses[$i]['saldo'] = round($saldo);
            // Lo que va debiendo al terminar ese mes.
            $meses[$i]['deuda'] = round(max(0, -$saldo));
        }

        return [
            'trimestre'       => $trimestre,
            'meses'           => $meses,
            // Suma de (lo que cuenta − meta) de los tres meses; los que no
            // han llegado cuentan como cero vendido contra su meta entera.
            'diferencial'     => round(collect($meses)->sum('diferencia')),
            'acumulado'       => round($acumulado),
            'deuda_en_ventas' => round($deudaVentas),
            // Lo que falta vender, en lo que queda del trimestre, para que el
            // pool salga en positivo: las metas que faltan, lo que va debajo y
            // la deuda arrastrada.
            'falta_para_cobrar' => round(max(0, $metaFutura - $acumulado + $deudaVentas)),
            'pool_bruto'      => round((float) ($info['pool_bruto'] ?? 0)),
            // Lo que el trimestre anterior quedó debiendo y se descuenta aquí.
            'deficit_inicial' => round((float) ($info['deficit_inicial'] ?? 0)),
            'pool_pagado'     => round((float) ($info['pool_pagado'] ?? 0)),
            // Lo que este trimestre le deja debiendo al siguiente.
            'deficit_final'   => round((float) ($info['deficit_final'] ?? 0)),
            // Liquidado (llegó el 20 o ya se pagó algo): quedó quieto.
            'cerrado'         => (bool) ($info['cerrado'] ?? false),
            'meses_restantes' => collect($meses)->where('futuro', true)->count(),
            // Saldo a hoy de lo que ya pasó (deuda incluida) y lo que deja de
            // deuda en ventas. Mientras falten meses, "deja" es "dejaría si
            // terminara hoy con lo que falta en cero".
            'saldo_actual'    => round($saldo),
            'deuda_en_ventas_final' => round(self::poolAVentas((float) ($info['deficit_final'] ?? 0), $tiendaId, self::mesDeReglasDelTrimestre($trimestre))),
            'en_curso'        => collect($meses)->where('futuro', true)->isNotEmpty(),
            'se_liquida_el'   => self::fechaLiquidacion($trimestre, $tiendaId)->toDateString(),
        ];
    }

    private function resumirTienda($items, $metas = null, $totalesTienda = null, array $poolsTrimestrales = []): array
    {
        $conOrden = $items->whereNotNull('orden_id');

        $tarjeta = 0.0;
        $datafono = 0.0;
        foreach ($conOrden->groupBy('orden_id') as $filas) {
            $primera = $filas->first();
            $costo   = (float) ($primera['costo_datafono'] ?? 0);
            if ($costo <= 0) continue;
            $neto       = (float) ($primera['orden']['valor_total'] ?? 0) - (float) ($primera['orden']['costo_envio'] ?? 0) - $costo;
            $deLaTienda = $filas->sum(fn ($i) => (float) $i['valor_orden']);
            $fraccion   = $neto > 0 ? min(1, $deLaTienda / $neto) : 0;
            $tarjeta   += (float) ($primera['pagado_tarjeta'] ?? 0) * $fraccion;
            $datafono  += $costo * $fraccion;
        }

        $real = (float) $conOrden->sum(fn ($i) => (float) $i['valor_orden']);

        $porTipo = collect(['venta', 'restauracion', 'fv2'])->mapWithKeys(function ($tipo) use ($conOrden) {
            $delTipo = $conOrden->where('tipo_orden', $tipo);
            return [$tipo => [
                'monto'   => round($delTipo->sum(fn ($i) => (float) $i['valor_orden'])),
                'ordenes' => $delTipo->pluck('orden_id')->unique()->count(),
            ]];
        })->all();

        // La meta y el pool salen de una fila del pool: ahí están ya con la
        // regla del 50% (en las mensuales, por el libro de la tienda).
        $filaPool = $items->first(fn ($i) => in_array($i['forma_pago'] ?? null, ['pool', self::ORIGEN_PARTE_POOL], true));
        $pool = null;
        if ($filaPool) {
            $ventasPool = $conOrden->where('forma_pago', 'pool');
            $pool = [
                'periodicidad'   => $filaPool['periodicidad'] ?? 'mensual',
                'meta'           => round((float) $filaPool['meta_tienda']),
                // Lo que ya cuenta para la meta: ventas con la mitad pagada,
                // descontado el datáfono, más lo que abonan los independientes.
                'ventas_cuentan' => round((float) $filaPool['total_tienda_mes']),
                // Ventas de la tienda que todavía no llegan a la mitad pagada.
                'sin_mitad'      => round($ventasPool->where('req_50_pct', false)->sum(fn ($i) => (float) $i['valor_orden'])),
                'ordenes_sin_mitad' => $ventasPool->where('req_50_pct', false)->pluck('orden_id')->unique()->count(),
                'meta_cumplida'  => (bool) $filaPool['meta_cumplida'],
                'pool'           => round((float) $filaPool['comision_pool']),
                'integrantes'    => $items->filter(fn ($i) => in_array($i['forma_pago'] ?? null, ['pool', self::ORIGEN_PARTE_POOL], true))
                                          ->pluck('vendedor_id')->unique()->count(),
            ];

            // El reparto de verdad, persona por persona. "÷ 3 integrantes"
            // mentía cuando alguien cubrió unos días: el pool se parte por los
            // días que estuvo cada quien (TiendaReemplazo::pesosDelMes), la
            // misma cuenta que usa el pago.
            if ($pool['periodicidad'] !== 'trimestral') {
                $tiendaPool = (int) $filaPool['tienda_id'];
                $mesPool    = (string) $filaPool['mes_venta'];
                // Los días se muestran siempre; la parte sale del peso, que en
                // "partes iguales" (regla reparto_pool) no son los días.
                $pesos      = $this->pesosDe($mesPool, $tiendaPool);
                $dias       = $this->diasDe($mesPool, $tiendaPool);
                $suma       = array_sum($pesos);
                $nombres    = Usuario::whereIn('id', array_keys($pesos))->pluck('nombre', 'id');

                $pool['reparto'] = collect($pesos)->map(fn ($peso, $vid) => [
                    'vendedor_id' => (int) $vid,
                    'nombre'      => $nombres[$vid] ?? '—',
                    'dias'        => round((float) ($dias[$vid] ?? 0), 1),
                    'parte'       => $suma > 0 ? round($pool['pool'] * $peso / $suma) : 0,
                ])->sortByDesc('dias')->values()->all();
                $pool['dias_total'] = round((float) array_sum($dias), 1);
                $pool['reparto_modo'] = ReglasComision::valor('reparto_pool', $mesPool, $tiendaPool);

                // Por tramos o con bono (pieza 8): la cuenta renglón por
                // renglón y cuánto falta para el siguiente tramo. Con el pool
                // de siempre no se manda: la pantalla pinta "÷ 1,19 × 5 %".
                $cuenta = self::desglosePool((float) $filaPool['total_tienda_mes'], (float) $filaPool['meta_tienda'], $tiendaPool, $mesPool,
                    (float) ($filaPool['ventas_fv2_tienda_mes'] ?? 0));
                $conBono = in_array('bono', array_column($cuenta['lineas'], 'tipo'), true);
                $conFv2  = in_array('fv2', array_column($cuenta['lineas'], 'tipo'), true);
                if ($cuenta['formula'] !== 'excedente' || $conBono || $conFv2 || (float) ReglasComision::valor('bono_meta', $mesPool, $tiendaPool) > 0) {
                    $pool['cuenta'] = [
                        'formula'   => $cuenta['formula'],
                        'lineas'    => array_map(fn ($l) => array_merge($l, ['base' => round($l['base']), 'monto' => round($l['monto'])]), $cuenta['lineas']),
                        'siguiente' => $cuenta['siguiente'] ? ['falta' => round($cuenta['siguiente']['falta'])] + $cuenta['siguiente'] : null,
                        'bono'      => (float) ReglasComision::valor('bono_meta', $mesPool, $tiendaPool),
                    ];
                }

                // Quién cubrió a quién y cuándo, para ubicar las ventas de esos días.
                $inicio = Carbon::parse($mesPool . '-01')->startOfMonth()->toDateString();
                $fin    = Carbon::parse($mesPool . '-01')->endOfMonth()->toDateString();
                $pool['reemplazos'] = TiendaReemplazo::with('usuario:id,nombre', 'reemplazaA:id,nombre')->queCuentan()
                    ->where('tienda_id', $tiendaPool)
                    ->where('desde', '<=', $fin)
                    ->where(fn ($q) => $q->whereNull('hasta')->orWhere('hasta', '>=', $inicio))
                    ->orderBy('desde')
                    ->get()
                    ->map(fn ($r) => [
                        'quien'      => $r->usuario?->nombre,
                        'reemplaza'  => $r->reemplazaA?->nombre,
                        'tipo'       => $r->tipo,
                        'desde'      => $r->desde?->toDateString(),
                        'hasta'      => $r->hasta?->toDateString(),
                    ])->values()->all();
            }

            if ($pool['periodicidad'] === 'trimestral' && $metas !== null) {
                $pool['trimestre'] = $this->cuentaDelTrimestre(
                    (int) $filaPool['tienda_id'], (string) $filaPool['mes_venta'], $metas, $totalesTienda, $poolsTrimestrales
                );
            }
        }

        // Orden por orden, para poder cuadrar contra el módulo de Órdenes: el
        // número por tipo no dice cuáles son, y una que entra por un camino
        // raro (la abonó un independiente, se vendió por canal digital desde
        // otra tienda) solo se encuentra viéndola.
        $tiendaId = $items->first()['tienda_id'] ?? null;
        $detalle  = $conOrden->groupBy('orden_id')->map(function ($filas) use ($tiendaId) {
            $primera = $filas->first();
            $orden   = $primera['orden'] ?? [];
            $valor   = (float) ($orden['valor_total'] ?? 0);
            $pagado  = collect($orden['pagos'] ?? [])->sum(fn ($p) => (float) $p['monto']);
            $formas  = $filas->pluck('forma_pago')->unique()->values();

            $porQue = match (true) {
                $formas->contains(self::ORIGEN_ABONO)               => 'de_independiente',
                $formas->contains(self::ORIGEN_RESTAURACION_EQUIPO),
                $formas->contains(self::ORIGEN_RESTAURACION_COMPARTIDA),
                $formas->contains('restauracion_5')                 => 'restauracion',
                (int) ($orden['tienda_id'] ?? 0) !== (int) $tiendaId => 'otra_tienda',
                default                                              => 'venta_tienda',
            };

            return [
                'orden_id'    => (int) $primera['orden_id'],
                'referencia'  => $primera['orden_referencia'] ?? null,
                'cliente'     => $primera['cliente_nombre'] ?? null,
                'vendedores'  => $filas->pluck('vendedor_nombre')->filter()->unique()->values()->all(),
                'tipo'        => $primera['tipo_orden'] ?? 'venta',
                'valor_real'  => round($filas->sum(fn ($i) => (float) $i['valor_orden'])),
                'valor_orden' => round($valor),
                'pct_pagado'  => $valor > 0 ? (int) round($pagado / $valor * 100) : 0,
                // Con la mitad pagada, sea venta o restauración (dueño, 2026-10-23).
                'cuenta'      => $valor > 0 && $pagado >= $valor * ReglasComision::numero('req_pagado_pct', (string) ($primera['mes_venta'] ?? ''), (int) $tiendaId),
                'por_que'     => $porQue,
                'canal'       => $primera['canal'] ?? null,
                'fecha'       => $primera['fecha_venta'] ?? null,
            ];
        })->sortBy('fecha')->values()->all();

        return [
            'detalle'   => $detalle,
            'vendido'   => round($real + $datafono),
            'tarjeta'   => round($tarjeta),
            'datafono'  => round($datafono),
            'valor_real'=> round($real),
            'ordenes'   => $conOrden->pluck('orden_id')->unique()->count(),
            'por_tipo'  => $porTipo,
            'pool'      => $pool,
            'comision'  => round($items->sum(fn ($i) => (float) $i['monto_comision'])),
            'comision_lista' => round($items->where('estado_calculado', 'lista')->sum(fn ($i) => (float) $i['monto_comision'])),
        ];
    }

    private function asegurarPartesDePool(string $mes): void
    {
        try {
            // Con candado: dos pantallas abiertas a la vez abrían dos veces el
            // mismo renglón, y los dos se pagaban. La clave única lo frena
            // también en la base; el candado evita que se llegue a intentar.
            $candado = \Illuminate\Support\Facades\Cache::lock('comisiones:' . $mes, 60);
            if ($candado->get(fn () => $this->crearPartesDePool($mes) ?? true)) return;

            // Lo tenía otro: mientras se espera pudo abrirlas, así que lo que
            // esta petición ya había leído no sirve (Db\RecuerdaLecturas). Si
            // el candado estaba libre se reusa: Pagos pendientes pasa por aquí
            // una vez por cada uno de sus 13 meses.
            $candado->block(20, function () use ($mes) {
                $db = DB::connection();
                if (method_exists($db, 'olvidarLecturas')) $db->olvidarLecturas();
                $this->crearPartesDePool($mes);
            });
        } catch (\Throwable $e) {
            // Abrir renglones no puede tumbar la pantalla: si algo falla —la
            // columna todavía sin migrar, por ejemplo— se sigue mostrando lo
            // que sí hay, que es lo que la gente viene a mirar.
            \Log::warning('[DECASA] No se pudieron crear las partes de pool de ' . $mes, ['error' => $e->getMessage()]);
        }
    }

    private function crearPartesDePool(string $mes): void
    {
        $conMeta = MetaTienda::vigentesEn($mes);
        if (! $conMeta) return;

        $this->conLibro = [];
        $this->libros   = [];
        $equipos = TiendaAsesor::vigentesEn($mes);

        // Las comisiones del mes, una sola vez: de aquí sale quién ya tiene
        // renglón, quién vendió de verdad y cuáles sobran. Antes se preguntaba
        // por la misma tabla y el mismo mes cuatro veces seguidas.
        $delMes = Comision::where('mes_venta', $mes)
            ->get(['id', 'vendedor_id', 'tienda_id', 'origen', 'orden_id', 'estado']);

        // Quién ya tiene por dónde cobrar su parte del pool. No vale cualquier
        // fila: una restauración y lo que deja un independiente se pagan por
        // fuera del pool, así que quien solo tiene eso sigue necesitando su
        // renglón. Contarlas dejaba a Marta sin su parte del pool el mes en que
        // Paola hiciera una restauración —el reparto le abre fila a Marta— y ya
        // pasaba igual con los abonos.
        //
        // Es el mismo criterio con el que se limpian los renglones que sobran;
        // si los dos lados no miran lo mismo, uno abre lo que el otro borra.
        $restauraciones = $this->idsDeRestauracion();
        $conRenglon = $delMes
            ->filter(fn ($c) => $c->origen === self::ORIGEN_PARTE_POOL
                || ($c->orden_id !== null
                    && ! in_array($c->origen, self::ORIGENES_REPARTIDOS, true)
                    && (! isset($restauraciones[(int) $c->orden_id])
                        || self::restauracionComoVenta((int) $c->tienda_id, $mes))))
            ->map(fn ($c) => $c->vendedor_id . '_' . $c->tienda_id)
            ->flip();

        $finDeMes = Carbon::parse($mes . '-01')->endOfMonth();

        // Quién reparte en cada tienda: el equipo, más quien llegó a cubrir,
        // menos quien no estuvo. Se mira por días para no abrirle renglón a
        // quien pasó el mes entero de vacaciones —no le toca— ni dejar sin él
        // a quien vino a reemplazar y no alcanzó a vender nada.
        //
        // Se recorren TODAS las tiendas con meta que se revisan aquí, tengan
        // equipo o no: una que se quedó sin equipo tiene que poder limpiar
        // los renglones que le quedaron de cuando lo tenía.
        $reparten = [];   // [tienda_id][vendedor_id] => true

        // Una tienda cerrada no abre renglones nuevos ni pierde los que ya
        // tenía: su equipo ya no está ahí y lo que se calculó cuando operaba
        // se queda como está. Por eso no entra en $reparten: la limpieza solo
        // toca las tiendas que sí se revisaron.
        $abiertas = DB::table('tiendas')->where('activa', true)
            ->pluck('id')->map(fn ($v) => (int) $v)->flip();

        foreach (array_keys($conMeta) as $tiendaId) {
            $tiendaId = (int) $tiendaId;
            if (! $abiertas->has($tiendaId)) continue;
            // Donde no se comparte no hay parte que abrirle a nadie: quien no
            // vendió no cobra, porque no hay pool del que sacarlo. Y si lo
            // había, sobra.
            $reparten[$tiendaId] = [];
            if (! self::tiendaComparte($tiendaId)) continue;
            // Meta en cero es no tener meta: sin pool no hay parte.
            if ((float) $conMeta[$tiendaId]->meta <= 0) continue;

            $equipoBase = collect($equipos[$tiendaId] ?? [])->pluck('vendedor_id')->all();
            $pesos      = TiendaReemplazo::pesosDelMes($tiendaId, $mes, $equipoBase);

            // El pool va por libro (mensual y trimestral): le hace falta el
            // renglón a quien no tiene ninguna venta sin pagar que ya cuente
            // —no vendió, o ya se le pagó todo y el pool creció después—, y le
            // sobra a quien sí la tiene, porque su parte va en esas ventas.
            $conLibro = true;
            if ($conLibro) {
                $this->conLibro[$tiendaId] = true;
                $libro = $this->libroDelPool($tiendaId, $mes, (float) $conMeta[$tiendaId]->meta);
            }

            foreach (array_keys($pesos) as $vendedorId) {
                $reparten[$tiendaId][$vendedorId] = true;

                if ($conLibro) {
                    $yo = $libro['personas'][(int) $vendedorId] ?? ['portadores' => [], 'parte_id' => null];
                    if (! empty($yo['portadores'])) {
                        if ($yo['parte_id']) Comision::where('id', $yo['parte_id'])->where('estado', '!=', 'pagada')->delete();
                        continue;
                    }
                    if ($yo['parte_id']) continue;
                } elseif ($conRenglon->has($vendedorId . '_' . $tiendaId)) {
                    continue;
                }

                $clave = self::claveParte((int) $vendedorId, $tiendaId, $mes);
                $nueva = fn () => Comision::create([
                    'orden_id'         => null,
                    'vendedor_id'      => $vendedorId,
                    'tienda_id'        => $tiendaId,
                    'origen'           => self::ORIGEN_PARTE_POOL,
                    'clave_unica'      => $clave,
                    'mes_venta'        => $mes,
                    'valor_orden'      => 0,
                    'fecha_venta'      => $finDeMes->toDateString(),
                    'fecha_disponible' => self::calcularFechaDisponible($finDeMes, $tiendaId),
                    'estado'           => 'pendiente',
                ]);

                try {
                    $nueva();
                } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                    // La clave la tiene otro renglón. Si está sin pagar, ya lo
                    // abrió alguien al mismo tiempo y con uno basta. Si está
                    // pagado (se marcó por fuera del pago normal y no soltó la
                    // clave), se la suelta: lo pagado no ocupa el lugar.
                    $soltadas = Comision::where('clave_unica', $clave)->where('estado', 'pagada')
                        ->update(['clave_unica' => null]);
                    if ($soltadas) {
                        try { $nueva(); } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {}
                    }
                }
            }
        }

        $this->limpiarPartesQueSobran($delMes, $reparten);

        // Se abrieron o quitaron renglones: el libro de estas tiendas cambió.
        $this->libros = [];
    }

    /** [tienda_id] => true: tiendas cuyo pool se revisó por libro en crearPartesDePool(). */
    private array $conLibro = [];

    /**
     * Quitar los renglones de "no vendió" que ya no corresponden.
     *
     * El renglón se abre en cuanto alguien mira la pantalla, cuando todavía no
     * hay ventas del mes. Si esa persona vende después, nadie lo quitaba: se
     * quedaba ahí y cobraba su parte del pool DOS veces —la de sus órdenes y
     * la de no haber vendido—. Le pasó a Marta en agosto: $561.064 de más.
     *
     * Un abono de un independiente no cuenta como haber vendido: esa plata no
     * pasa por el pool, así que quien solo tiene eso sigue siendo alguien que
     * no vendió y su renglón se queda.
     *
     * Lo ya pagado no se toca: corregir el pasado es una decisión de quien
     * paga, no algo que deba hacer una pantalla al abrirse.
     *
     * @param \Illuminate\Support\Collection $delMes    comisiones del mes, ya cargadas
     * @param array<int,array<int,bool>>     $reparten  [tienda][vendedor] => true
     */
    private function limpiarPartesQueSobran($delMes, array $reparten): void
    {
        $sobrantes = $delMes
            ->where('origen', self::ORIGEN_PARTE_POOL)
            ->where('estado', '!=', 'pagada');

        if ($sobrantes->isEmpty()) return;

        // Repetidos sin pagar de la misma persona y tienda: sobra todo menos el
        // primero. No debería haber (lo frenan el candado y la clave única),
        // pero si quedó alguno de antes, se paga una vez, no dos.
        $repetidos = $sobrantes->sortBy('id')
            ->groupBy(fn ($c) => $c->vendedor_id . '_' . $c->tienda_id)
            ->flatMap(fn ($g) => $g->slice(1));
        foreach ($repetidos as $fila) {
            $fila->delete();
        }
        $sobrantes = $sobrantes->reject(fn ($c) => $repetidos->contains('id', $c->id));

        // Quién tiene ventas que SÍ pasan por el pool. Sale de las mismas
        // filas que ya se trajeron, sin volver a preguntar.
        $restauraciones = $this->idsDeRestauracion();
        $conVentas = $delMes
            ->filter(fn ($c) => $c->orden_id !== null
                && ! in_array($c->origen, self::ORIGENES_REPARTIDOS, true))
            ->reject(fn ($c) => isset($restauraciones[(int) $c->orden_id])
                && ! self::restauracionComoVenta((int) $c->tienda_id, (string) $c->mes_venta))
            ->map(fn ($c) => $c->vendedor_id . '_' . $c->tienda_id)
            ->flip();

        foreach ($sobrantes as $fila) {
            // De una tienda que no se revisó —cerrada— no se quita nada.
            if (! array_key_exists((int) $fila->tienda_id, $reparten)) continue;

            // Con libro, "vendió" no basta para quitarlo: quien ya cobró sus
            // ventas y a quien el pool le creció después lo necesita. Eso ya lo
            // decidió crearPartesDePool() mirando el libro.
            $vendio   = ! isset($this->conLibro[(int) $fila->tienda_id])
                && $conVentas->has($fila->vendedor_id . '_' . $fila->tienda_id);
            $reparteYa = isset($reparten[$fila->tienda_id][$fila->vendedor_id]);

            if ($vendio || ! $reparteYa) {
                $fila->delete();
            }
        }
    }

    private function sincronizarDivisor(int $tiendaId, string $mes): int
    {
        $divisor = max(1, TiendaAsesor::where('tienda_id', $tiendaId)->where('mes', $mes)->count());

        $meta = MetaTienda::where('tienda_id', $tiendaId)->where('mes', $mes)->first();

        if ($meta) {
            $meta->update(['divisor_asesores' => $divisor]);
        } elseif ($vigente = (MetaTienda::vigentesEn($mes)[$tiendaId] ?? null)) {
            MetaTienda::create([
                'tienda_id'        => $tiendaId,
                'mes'              => $mes,
                'meta'             => $vigente->meta,
                'divisor_asesores' => $divisor,
            ]);
        }

        return $divisor;
    }

    // POST /api/comisiones/metas
    public function setMeta(Request $request)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $data = $request->validate([
            'tienda_id'        => 'required|integer|exists:tiendas,id',
            'mes'              => 'required|string|regex:/^\d{4}-\d{2}$/',
            'meta'             => 'required|numeric|min:0',
            'divisor_asesores' => 'sometimes|integer|min:1|max:20',
            // Confirmación explícita para tocar la meta de un mes con pagos.
            'forzar'           => 'sometimes|boolean',
        ]);

        $antes = MetaTienda::vigentesEn($data['mes'])[$data['tienda_id']] ?? null;
        $metaAntes = $antes ? (float) $antes->meta : null;

        // Cambiar la meta de un mes que ya tiene comisiones pagadas cambia el
        // pool sobre el que se pagó: lo que falta se recalcula y lo pagado no.
        // Puede ser justo lo que se quiere (una meta mal escrita), pero no
        // puede pasar sin que quien lo hace lo sepa.
        if ($metaAntes !== null && abs($metaAntes - (float) $data['meta']) >= 0.01 && empty($data['forzar'])) {
            $pagadas = Comision::where('tienda_id', $data['tienda_id'])->where('mes_venta', $data['mes'])
                ->where('estado', 'pagada')->count();
            if ($pagadas) {
                return response()->json([
                    'message'   => "Este mes ya tiene {$pagadas} bonificación(es) pagada(s) en esta tienda. Si cambias la meta, "
                                 . 'lo pendiente se recalcula con la nueva y lo ya pagado se queda como está.',
                    'requiere_confirmacion' => true,
                ], 409);
            }
        }

        $existente = MetaTienda::where('tienda_id', $data['tienda_id'])->where('mes', $data['mes'])->first();

        $meta = MetaTienda::updateOrCreate(
            ['tienda_id' => $data['tienda_id'], 'mes' => $data['mes']],
            [
                'meta'             => $data['meta'],
                // Si no lo mandan, se queda el que tenía: antes volvía a 1.
                'divisor_asesores' => $data['divisor_asesores']
                    ?? $existente?->divisor_asesores ?? $antes?->divisor_asesores ?? 1,
            ]
        );

        self::anotar('meta', (int) $data['tienda_id'], $data['mes'], [
            'antes' => $metaAntes, 'despues' => (float) $data['meta'], 'forzado' => ! empty($data['forzar']),
        ]);

        return response()->json($meta);
    }

    // POST /api/comisiones/pagar-listas
    public function pagarListas(Request $request)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $data = $request->validate([
            'vendedor_id' => 'required|integer|exists:usuarios,id',
            'mes'         => 'required|string|regex:/^\d{4}-\d{2}$/',
            // Quien trabajó en dos tiendas el mismo mes tiene una tarjeta por
            // cada una: se paga la que se pulsó, no las dos.
            'tienda_id'   => 'nullable|integer|exists:tiendas,id',
        ]);

        if ($frenado = $this->frenarSiHayMesesAnteriores((int) $data['vendedor_id'], $data['mes'])) {
            return $frenado;
        }

        $tiendaId = isset($data['tienda_id']) ? (int) $data['tienda_id'] : null;

        // Lo de meses ya pagados que va con este pago se paga antes, igual que
        // en pagar-meses, y se suma a lo que se devuelve.
        $antes = ['pagadas' => 0, 'monto' => 0.0, 'anticipos_descontados' => 0.0, 'neto' => 0.0];
        foreach ($this->loDeAntesQueVaCon((int) $data['vendedor_id'], [['mes' => $data['mes'], 'tienda_id' => $tiendaId]]) as $m) {
            $r = $this->pagarMesDe((int) $data['vendedor_id'], $m['mes'], $m['tienda_id'], $usuario, $m['esperan']);
            if ($r->getStatusCode() >= 400) return $r;
            foreach ($antes as $k => $v) $antes[$k] = $v + (float) ($r->getData(true)[$k] ?? 0);
        }

        $resp = $this->pagarMesDe((int) $data['vendedor_id'], $data['mes'], $tiendaId, $usuario);
        if ($antes['pagadas'] === 0 || $resp->getStatusCode() >= 400) {
            return $resp;
        }
        $datos = $resp->getData(true);
        foreach ($antes as $k => $v) {
            if (isset($datos[$k])) $datos[$k] = $datos[$k] + $v;
        }

        return response()->json($datos);
    }

    /**
     * Le paga a una persona todo lo listo de UN mes (y una tienda, si se dice).
     * Es lo que hace "Pagar todo" de un mes, y lo que repite pagar-meses mes
     * por mes, del más viejo al más nuevo.
     */
    private function pagarMesDe(int $vendedorId, string $mes, ?int $tiendaId, Usuario $usuario, array $omitir = [])
    {
        $data = ['vendedor_id' => $vendedorId, 'mes' => $mes, 'tienda_id' => $tiendaId, 'omitir' => $omitir];

        // Un independiente cobra con otra cuenta (sus ventas + el bolsón):
        // pagándolo por aquí quedaba registrado otro monto del que se veía.
        if (Usuario::where('id', $vendedorId)->value('independiente')) {
            return $this->conCandado($mes, fn () => $this->pagarIndependiente($vendedorId, $mes, $usuario));
        }

        // Igual que al pagar una suelta: primero se limpian los renglones que
        // ya no corresponden, y después se paga lo que quede.
        $this->asegurarPartesDePool($mes);

        return $this->conCandado($mes, function () use ($data, $usuario) {
            [$metas, $totalesTienda, $totalesVendedor] = $this->cargarTotales(self::mesesDelCalculo($data['mes']));
            $poolsTrimestrales = $this->cargarPoolsTrimestrales($metas, $totalesTienda);
            $hoy     = self::hoy();
            $pagadas = 0;
            $total   = 0.0;
            $idsPagados = [];

            Comision::with('orden.pagos', 'tienda')
                ->where('vendedor_id', $data['vendedor_id'])
                ->where('mes_venta', $data['mes'])
                ->when($data['tienda_id'] ?? null, fn ($q, $t) => $q->where('tienda_id', $t))
                ->where('estado', '!=', 'pagada')
                // Lo de un mes ya pagado que quedó listo después del día de
                // pago espera al pago siguiente.
                ->when($data['omitir'], fn ($q, $ids) => $q->where(fn ($w) => $w->whereNull('orden_id')->orWhereNotIn('orden_id', $ids)))
                ->lockForUpdate()
                ->get()
                ->each(function ($c) use ($metas, $totalesTienda, $totalesVendedor, $poolsTrimestrales, $hoy, $usuario, &$pagadas, &$total, &$idsPagados) {
                    $e = $this->enriquecer($c, $metas, $totalesTienda, $totalesVendedor, $poolsTrimestrales, $hoy);
                    if ($e['estado_calculado'] === 'lista') {
                        $this->registrarPago($c, $e, $usuario);
                        $this->cerrarTrimestre($c, $poolsTrimestrales);
                        $pagadas++;
                        $total += (float) $e['monto_comision'];
                        $idsPagados[] = $c->id;
                    }
                });

            $descontado = AnticiposComision::descontadoDe($idsPagados);

            if ($pagadas) {
                self::anotar('pago_mes', isset($data['tienda_id']) ? (int) $data['tienda_id'] : null, $data['mes'], [
                    'vendedor_id' => (int) $data['vendedor_id'], 'renglones' => $pagadas, 'monto' => round($total),
                    'anticipos_descontados' => round($descontado),
                ]);
            }

            return response()->json(self::respuestaDePago($pagadas, $total, $descontado));
        });
    }

    /**
     * Le paga a un independiente lo que tiene listo del mes, con su cuenta.
     *
     * Sus ventas listas se marcan pagadas con lo que de verdad cobra por cada
     * una (el 5% sobre la venta entera, aunque la haya compartido con un
     * almacén). Sus restauraciones no se pagan por la orden: van en el bolsón.
     * Del bolsón se registra un renglón con lo que falte pagarle de lo listo.
     *
     * Así lo que queda guardado es lo que se veía al pulsar Pagar.
     */
    private function pagarIndependiente(int $vendedorId, string $mes, Usuario $usuario)
    {
        $cuenta = ComisionIndependientes::delMes($mes);
        $suyo   = collect($cuenta['independientes'])->firstWhere('vendedor_id', $vendedorId);
        if (! $suyo) {
            return response()->json(['pagadas' => 0, 'monto' => 0]);
        }

        $pagadas    = 0;
        $total      = 0.0;
        $descontado = 0.0;

        foreach (collect($cuenta['ordenes'])->where('vendedor_id', $vendedorId)
                     ->where('lista', true)->where('pagada', false) as $o) {
            // Ya se le pagó y la orden subió (2026-11-19): lo pagado se queda y
            // la diferencia va en su propio renglón, ya pagado.
            if ((float) ($o['diferencia'] ?? 0) > 0) {
                $base = Comision::where('orden_id', $o['id'])->where('vendedor_id', $vendedorId)
                    ->where('estado', 'pagada')->orderBy('id')->lockForUpdate()->first();
                $orden = Orden::find($o['id']);
                if (! $base || ! $orden) continue;
                $yaValor = (float) Comision::where('orden_id', $o['id'])->where('vendedor_id', $vendedorId)
                    ->where('estado', 'pagada')->sum('valor_orden');
                $datos = [
                    'orden_id'          => $o['id'],
                    'vendedor_id'       => $vendedorId,
                    'tienda_id'         => $base->tienda_id,
                    'origen'            => $base->origen,
                    'mes_venta'         => $base->mes_venta,
                    'valor_orden'       => max(0, round(self::valorComisionable($orden, $vendedorId) - $yaValor, 2)),
                    'fecha_venta'       => $base->fecha_venta,
                    'fecha_disponible'  => $base->fecha_disponible,
                    'estado'            => 'pagada',
                    'monto_comision'    => (float) $o['diferencia'],
                    'fecha_pago'        => now(),
                    'pagada_por'        => $usuario->id,
                    'forma_pago_pagada' => 'independiente_5',
                ];
                $fila = Comision::create($datos + self::fotoDeReglas(new Comision($datos))
                    + self::complementoDe((int) $datos['orden_id'], (int) $datos['vendedor_id']));
                $pagadas++;
                $total += (float) $o['diferencia'];
                $descontado += AnticiposComision::descontar($fila, (float) $o['diferencia'], $mes, $usuario->id);
                continue;
            }

            $fila = Comision::where('orden_id', $o['id'])->where('vendedor_id', $vendedorId)
                ->lockForUpdate()->first();
            if (! $fila) {
                // Sin renglón no hay dónde dejarlo pagado: se le abre.
                if ($orden = Orden::find($o['id'])) self::crearParaOrden($orden);
                $fila = Comision::where('orden_id', $o['id'])->where('vendedor_id', $vendedorId)->first();
            }
            if (! $fila || $fila->estado === 'pagada') continue;

            $monto = $o['es_restauracion'] ? 0.0 : (float) $o['paga'];
            $fila->update([
                'estado'            => 'pagada',
                'monto_comision'    => $monto,
                'fecha_pago'        => now(),
                'pagada_por'        => $usuario->id,
                'forma_pago_pagada' => $o['es_restauracion'] ? 'bolson_restauraciones' : 'independiente_5',
                'clave_unica'       => null,
            ] + self::fotoDeReglas($fila));
            $pagadas++;
            $total += $monto;
            $descontado += AnticiposComision::descontar($fila, $monto, $mes, $usuario->id);
        }

        $bolson = (float) $suyo['por_pagar_bolson'];
        if ($bolson > 0) {
            $finDeMes = Carbon::parse($mes . '-01')->endOfMonth();
            $tienda   = Tienda::sedeIndependientes()?->id
                ?? Comision::where('vendedor_id', $vendedorId)->value('tienda_id');
            if ($tienda) {
                $datosBolson = [
                    'orden_id'          => null,
                    'vendedor_id'       => $vendedorId,
                    'tienda_id'         => $tienda,
                    'origen'            => ComisionIndependientes::ORIGEN_BOLSON,
                    'mes_venta'         => $mes,
                    'valor_orden'       => 0,
                    'fecha_venta'       => $finDeMes->toDateString(),
                    'fecha_disponible'  => $cuenta['se_cobra_el'],
                    'estado'            => 'pagada',
                    'forma_pago_pagada' => 'bolson_restauraciones',
                    'monto_comision'    => $bolson,
                    'fecha_pago'        => now(),
                    'pagada_por'        => $usuario->id,
                ];
                $filaBolson = Comision::create($datosBolson + self::fotoDeReglas(new Comision($datosBolson)));
                $pagadas++;
                $total += $bolson;
                $descontado += AnticiposComision::descontar($filaBolson, $bolson, $mes, $usuario->id);
            }
        }

        if ($pagadas) {
            self::anotar('pago_mes', null, $mes, [
                'vendedor_id' => $vendedorId, 'independiente' => true,
                'renglones' => $pagadas, 'monto' => round($total), 'bolson' => $bolson,
                'anticipos_descontados' => round($descontado),
            ]);
        }

        return response()->json(self::respuestaDePago($pagadas, $total, $descontado));
    }

    /** Lo pagado, lo que se descontó de anticipos y lo que de verdad se le entrega. */
    private static function respuestaDePago(int $pagadas, float $total, float $descontado): array
    {
        return [
            'pagadas'               => $pagadas,
            'monto'                 => round($total),
            'anticipos_descontados' => round($descontado),
            'neto'                  => round($total - $descontado),
        ];
    }

    // ── Meses que se juntan ───────────────────────────────────────────────────
    //
    // Si el 20 de octubre no se pagó septiembre, el 20 de noviembre ya toca
    // octubre y septiembre sigue ahí. Antes la pestaña Listas abría solo en el
    // mes que toca y lo de septiembre no se veía si nadie cambiaba el mes a
    // mano; el aviso del 20 tampoco lo decía. Y pagar octubre primero le
    // descontaba los dos anticipos a octubre (el corte de octubre incluye el
    // de septiembre), así que lo que se le entregaba ese día cambiaba según
    // el orden en que se pulsara. Ahora:
    //   - Listas trae todo lo que hay por pagar, un bloque por mes, con la
    //     fecha en que se debía pagar cada uno;
    //   - se paga siempre del mes más viejo al más nuevo, y queda un recibo
    //     por mes;
    //   - pagar un mes con otro más viejo sin pagar se frena.
    // Las reglas de cuánto se paga no cambian: cada mes se calcula y se paga
    // exactamente como antes, solo que en orden.

    /** El último día de pago que ya llegó: el 20 de este mes o el del anterior. */
    private static function ultimoDiaDePago(Carbon $hoy): Carbon
    {
        $diaPago = (int) ReglasComision::valor('dia_pago', $hoy->format('Y-m'));
        $dia     = self::diaDelMes($hoy->copy()->startOfMonth(), $diaPago);

        return $hoy->day >= $dia->day ? $dia : self::diaDelMes($hoy->copy()->startOfMonth()->subMonthNoOverflow(), $diaPago);
    }

    /** Lo listo de una tarjeta del resumen: lo mismo que suma la pantalla. */
    private static function loListoDe(array $t): float
    {
        return (float) (! empty($t['es_independiente'])
            ? ($t['comision_lista'] ?? 0)
            : collect($t['ordenes'] ?? [])->where('estado', 'lista')->sum('monto_comision'));
    }

    /** Lo ya pagado de una tarjeta del resumen (a un independiente, lo registrado). */
    private static function loPagadoDe(array $t): float
    {
        return (float) (! empty($t['es_independiente'])
            ? ($t['comision_pagada'] ?? 0)
            : collect($t['ordenes'] ?? [])->where('estado', 'pagada')->sum('monto_comision'));
    }

    /**
     * Lo de una tarjeta que todavía no se puede pagar. A un independiente: lo
     * que no está listo (su bolsón no cuelga de sus órdenes, igual que lo listo).
     */
    private static function loPendienteDe(array $t): float
    {
        return (float) (! empty($t['es_independiente'])
            ? max(0.0, (float) ($t['comision_total'] ?? 0) - (float) ($t['comision_lista_total'] ?? 0))
            : collect($t['ordenes'] ?? [])->where('estado', 'pendiente')->sum('monto_comision'));
    }

    /**
     * Los meses donde puede haber algo listo sin pagar, hasta el que toca.
     *
     * Se buscan por el estado guardado (la tarea de las 6:30 lo pone al día
     * cada mañana) para no calcular el resumen de todo el historial, y se
     * agrega siempre el mes que toca y, si cierra trimestre, sus otros dos
     * meses: lo de hoy puede no estar guardado todavía.
     */
    private static function mesesConAlgoListo(string $hasta, ?int $vendedorId = null): array
    {
        $meses = Comision::where('estado', 'lista')->where('mes_venta', '<=', $hasta)
            ->when($vendedorId, fn ($q) => $q->where('vendedor_id', $vendedorId))
            ->distinct()->pluck('mes_venta')->all();
        $meses[] = $hasta;
        if ((int) substr($hasta, 5, 2) % 3 === 0) {
            $meses = array_merge($meses, self::mesesDeTrimestre(self::trimestreDeMes($hasta)));
        }
        $meses = array_values(array_unique(array_filter($meses, fn ($m) => $m <= $hasta)));
        sort($meses);

        return $meses;
    }

    /**
     * El mes que toca pagar hoy: el del último día de pago menos la espera.
     */
    private static function mesQueTocaHoy(): string
    {
        $diaDePago = self::ultimoDiaDePago(self::hoy());

        return $diaDePago->copy()->subMonthsNoOverflow((int) ReglasComision::valor('meses_espera', $diaDePago->format('Y-m')))->format('Y-m');
    }

    /**
     * Si a la persona ya se le pagó ese mes (en esa tienda, si se dice).
     *
     * Un mes pagado no se vuelve a abrir (usuario, 2026-12-21, R-1132 de El
     * Edén): lo de ese mes que cumple después va en el pago que le toca,
     * marcado como "de octubre", no como un octubre atrasado. Antes Listas lo
     * sacaba como bloque de octubre y, como se paga del más viejo al más nuevo,
     * obligaba a pagar "octubre" otra vez antes que noviembre.
     */
    private static function mesYaPagado(int $vendedorId, string $mes, ?int $tiendaId): bool
    {
        return Comision::where('vendedor_id', $vendedorId)->where('mes_venta', $mes)
            ->when($tiendaId, fn ($q, $t) => $q->where('tienda_id', $t))
            ->where('estado', 'pagada')->exists();
    }

    /**
     * El día en que quedó lista una bonificación de un mes ya pagado: el día en
     * que el cliente completó lo que se pide pagado (la mitad), o su día de
     * cobro si fue después. Sin orden (la diferencia de un pool), su día de cobro.
     */
    private static function diaEnQueQuedoLista(Comision $c): string
    {
        $disponible = $c->fecha_disponible ? Carbon::parse($c->fecha_disponible)->toDateString() : $c->mes_venta . '-01';
        $orden = $c->orden;
        if (! $orden || (float) $orden->valor_total <= 0) {
            return $disponible;
        }

        $pide  = (float) ReglasComision::valor('req_pagado_pct', $c->mes_venta, (int) $c->tienda_id) * (float) $orden->valor_total;
        $suma  = 0.0;
        $cumplio = null;
        foreach ($orden->pagos->sortBy(fn ($p) => [$p->created_at, $p->id]) as $p) {
            $suma += (float) $p->monto;
            if ($suma + 0.5 >= $pide) {
                $cumplio ??= Carbon::parse($p->created_at)->setTimezone(StatsController::TZ_NEGOCIO)->toDateString();
            } else {
                $cumplio = null; // una devolución la bajó: cuenta cuando vuelve a cumplir
            }
        }

        return max($disponible, $cumplio ?? $disponible);
    }

    /**
     * Los meses ya pagados de una persona cuyo pendiente entra en el pago de
     * $mesQueToca, por tienda: [['mes' => '2026-10', 'tienda_id' => 2], …].
     *
     * Entra lo que quedó listo hasta el día de pago de hoy: la R-1132 se
     * terminó de pagar el 12 de diciembre y va con noviembre (pago del 20 de
     * diciembre). Lo que quede listo después del 20 espera al pago siguiente,
     * aunque noviembre se pague tarde (usuario, 2026-12-21).
     *
     * Se decide orden por orden: cada mes trae en `esperan` las órdenes que
     * quedaron listas después y no se pagan todavía. Con $diferidos se
     * devuelven aparte los meses en que todo espera.
     */
    private static function mesesPagadosQueEntranEnElPago(int $vendedorId, string $mesQueToca, ?array &$diferidos = null): array
    {
        $diaDePago = self::ultimoDiaDePago(self::hoy())->toDateString();
        $entran = [];
        $diferidos = [];

        $filas = Comision::with('orden.pagos')->where('vendedor_id', $vendedorId)
            ->where('mes_venta', '<', $mesQueToca)->where('estado', 'lista')->get();

        foreach ($filas->groupBy(fn ($c) => $c->mes_venta . '_' . (int) $c->tienda_id) as $grupo) {
            $c = $grupo->first();
            if (! self::mesYaPagado($vendedorId, $c->mes_venta, (int) $c->tienda_id)) continue;
            $clave = ['mes' => $c->mes_venta, 'tienda_id' => (int) $c->tienda_id];
            $esperan = $grupo->filter(fn ($f) => $f->orden_id && self::diaEnQueQuedoLista($f) > $diaDePago);
            if ($esperan->count() === $grupo->count()) {
                $diferidos[] = $clave;
            } else {
                $entran[] = $clave + ['esperan' => $esperan->pluck('orden_id')->map(fn ($id) => (int) $id)->unique()->values()->all()];
            }
        }

        usort($entran, fn ($a, $b) => [$a['mes'], $a['tienda_id']] <=> [$b['mes'], $b['tienda_id']]);

        return $entran;
    }

    /**
     * Pasa los bloques de meses ya pagados al bloque del mes que toca de la
     * misma persona y tienda (si no tiene, se le abre uno de ese mes). Cada
     * orden lleva `de_mes`, y el bloque `de_antes` con lo que trae de cada mes.
     * Los que esperan al pago siguiente se quitan.
     */
    private function juntarMesesPagados(\Illuminate\Support\Collection $bloques, string $mesQueToca, Carbon $diaDePago): \Illuminate\Support\Collection
    {
        $viejos = $bloques->filter(fn ($b) => $b['mes'] < $mesQueToca);
        if ($viejos->isEmpty()) return $bloques;

        $quedan = $bloques->filter(fn ($b) => $b['mes'] >= $mesQueToca)->values();
        $porPersona = [];
        foreach ($viejos->pluck('vendedor_id')->unique() as $vid) {
            $diferidos = [];
            $entran = self::mesesPagadosQueEntranEnElPago((int) $vid, $mesQueToca, $diferidos);
            $porPersona[$vid] = [
                'entran'    => collect($entran)->mapWithKeys(fn ($m) => [$m['mes'] . '_' . $m['tienda_id'] => $m['esperan']])->all(),
                'diferidos' => collect($diferidos)->map(fn ($m) => $m['mes'] . '_' . $m['tienda_id'])->all(),
            ];
        }

        $seCobra = fn (int $tiendaId) => self::calcularFechaDisponible(Carbon::parse($mesQueToca . '-01'), $tiendaId);

        foreach ($viejos->sortBy('mes') as $b) {
            $clave = $b['mes'] . '_' . $b['tienda_id'];
            $suyo  = $porPersona[$b['vendedor_id']];
            if (in_array($clave, $suyo['diferidos'], true)) continue;          // espera al pago siguiente
            if (! array_key_exists($clave, $suyo['entran'])) {                // mes nunca pagado: atrasado, como siempre
                $quedan->push($b);
                continue;
            }

            // Las órdenes que quedaron listas después del día de pago esperan
            // al siguiente: se sacan del bloque con lo suyo.
            $esperan = $suyo['entran'][$clave];
            if ($esperan) {
                $fuera = collect($b['ordenes_listas'] ?? [])->filter(fn ($o) => in_array((int) ($o['orden_id'] ?? 0), $esperan, true));
                $b['lista'] = round($b['lista'] - $fuera->sum(fn ($o) => (float) ($o['monto_comision'] ?? 0)));
                $b['ordenes_listas'] = collect($b['ordenes_listas'])->reject(fn ($o) => in_array((int) ($o['orden_id'] ?? 0), $esperan, true))->values()->all();
                if ($b['lista'] <= 0) continue;
                $b['cuentas_tienda'] = array_values(array_filter(
                    array_map(fn ($c) => self::conLoQueSePagaDeLaTienda($c, collect($b['ordenes_listas'])), $b['cuentas_tienda'] ?? []),
                    fn ($c) => $c['por_pagar'] > 0,
                ));
            }

            $i = $quedan->search(fn ($q) => $q['mes'] === $mesQueToca
                && $q['vendedor_id'] === $b['vendedor_id'] && $q['tienda_id'] === $b['tienda_id']);
            $destino = $i === false ? array_merge($b, [
                'mes' => $mesQueToca, 'se_cobra_el' => $seCobra((int) $b['tienda_id']),
                'atrasada' => $seCobra((int) $b['tienda_id']) < $diaDePago->toDateString(),
                'lista' => 0.0, 'pendientes' => 0, 'ordenes_listas' => [], 'de_antes' => [], 'cuentas_tienda' => [],
            ]) : $quedan[$i];

            $destino['lista'] += $b['lista'];
            $destino['debe'] = max((float) $destino['debe'], (float) $b['debe']);
            $destino['ordenes_listas'] = array_merge($destino['ordenes_listas'] ?? [],
                array_map(fn ($o) => $o + ['de_mes' => $b['mes']], $b['ordenes_listas'] ?? []));
            $destino['cuentas_tienda'] = array_merge($destino['cuentas_tienda'] ?? [], $b['cuentas_tienda'] ?? []);
            $destino['de_antes'] = array_merge($destino['de_antes'] ?? [], [[
                'mes' => $b['mes'], 'lista' => $b['lista'], 'se_cobra_el' => $b['se_cobra_el'],
                'ordenes' => count($b['ordenes_listas'] ?? []),
            ]]);

            if ($i === false) {
                $quedan->push($destino);
            } else {
                $quedan[$i] = $destino;
            }
        }

        return $quedan->values();
    }

    // GET /api/comisiones/por-pagar[?mes=YYYY-MM]
    public function porPagar(Request $request)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $mes = $request->query('mes');
        if ($mes !== null && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $mes)) {
            return response()->json(['message' => 'Mes inválido (YYYY-MM).'], 422);
        }

        // ?detalle=1: lo mismo, con lo que necesita el Excel para explicarlo.
        $datos = $this->loQueHayPorPagar($mes, $request->boolean('detalle'));

        // Listas deja lista la cuenta para el comprobante: abrirlo la repetía
        // entera y se demoraba lo mismo que la pantalla (usuario, 2026-12-24).
        if (! $mes && $request->boolean('detalle')) {
            $datos['foto'] = ComprobanteBonificacion::guardarFoto($request->user()->id, $datos['personas']);
        }

        return response()->json($datos);
    }

    /**
     * Todo lo que hay por pagar, por persona y con un bloque por mes.
     *
     * Cada bloque es una tarjeta del resumen de ese mes (la misma cuenta que
     * la pantalla y el pago), con la fecha en que se debía pagar y si ya está
     * atrasada (su 20 ya pasó y no es el de hoy). Los anticipos se reparten
     * en el orden en que se van a pagar, del mes más viejo al más nuevo: el
     * resumen de cada mes, mirado solo, decía lo que debe a ese corte y dos
     * meses juntos descontaban dos veces el anticipo del más viejo.
     *
     * Con $soloMes se mira un mes, como hacía la pantalla antes.
     *
     * Con $conDetalle (el Excel de Listas) cada bloque trae la cuenta de su
     * pool, lo que debía de anticipos a su corte y las órdenes con lo pagado y
     * la tarjeta, y aparte va la cuenta de cada tienda en cada mes. Las cifras
     * son las mismas: sale del mismo resumen.
     */
    public function loQueHayPorPagar(?string $soloMes = null, bool $conDetalle = false, ?\Closure $resumen = null): array
    {
        // $resumen: quien ya va a calcular esos meses (el Excel de pagos
        // pendientes) pasa los que tiene para no calcular dos veces el mismo mes.
        $resumen  ??= fn (string $m) => $this->resumenDelMes($m, $conDetalle);
        $hoy        = self::hoy();
        $diaDePago  = self::ultimoDiaDePago($hoy);
        $mesQueToca = $diaDePago->copy()->subMonthsNoOverflow((int) ReglasComision::valor('meses_espera', $diaDePago->format('Y-m')))->format('Y-m');
        $meses      = $soloMes ? [$soloMes] : self::mesesConAlgoListo($mesQueToca);

        $bloques = collect();
        $tiendas = [];
        // Las tiendas del mes que toca (y de su trimestre) en las que no hay
        // nada que pagar. Listas solo mostraba a quien cobra, y a quien no le
        // salía nada nadie le decía por qué (dueño, 2026-11-04: "aunque no
        // comisione nada hay que decirle al vendedor por qué").
        $todasLasTiendas = [];
        $vendioSinPago = [];
        $trimestreQueToca = self::trimestreDeMes($mesQueToca);
        foreach ($meses as $mes) {
            foreach ($resumen($mes) as $t) {
                $lista = round(self::loListoDe($t));
                $claveTienda = $mes . '_' . (int) $t['tienda_id'];
                // Solo el mes que toca, o el trimestre que toca en una trimestral:
                // con la copia de producción salían Norte y El Edén de julio, que
                // ya se pagaron el 26 de agosto, como "sin comisión".
                $trimestralT = ($t['resumen_tienda']['pool']['periodicidad'] ?? 'mensual') === self::TRIMESTRAL;
                if ($conDetalle && empty($t['es_independiente']) && ! empty($t['resumen_tienda']['pool'])
                    && ($mes === $mesQueToca || ($trimestralT && self::trimestreDeMes($mes) === $trimestreQueToca))) {
                    $todasLasTiendas[$claveTienda] ??= ['mes' => $mes, 'tienda_id' => (int) $t['tienda_id'], 'tienda_nombre' => $t['tienda_nombre']]
                        + collect($t['resumen_tienda'])->except('detalle')->all();
                    // Lo que vendió cada uno ahí sin cobrar nada: Génesis vendió
                    // en Circunvalar en julio y agosto antes de pasarse a
                    // Unicentro, y su tarjeta no lo decía.
                    if ($lista <= 0 && (float) $t['total_ventas'] > 0) {
                        $vendioSinPago[] = ['vendedor_id' => (int) $t['vendedor_id'], 'vendedor_nombre' => $t['vendedor_nombre'], 'clave' => $claveTienda, 'mes' => $mes,
                            'tienda_id' => (int) $t['tienda_id'], 'tienda_nombre' => $t['tienda_nombre'],
                            'ordenes' => (int) $t['total_ordenes'], 'ventas' => round((float) $t['total_ventas'])];
                    }
                }
                if ($lista <= 0) continue;

                $seCobra = self::calcularFechaDisponible(Carbon::parse($mes . '-01'), (int) $t['tienda_id']);

                // La cuenta de la tienda, una vez por tienda y mes (todas las
                // tarjetas de la tienda traen la misma). Sin la lista de todas
                // sus órdenes: el Excel explica lo que se paga, no el mes entero.
                if ($conDetalle && empty($t['es_independiente']) && ! empty($t['resumen_tienda']) && ! isset($tiendas[$claveTienda])) {
                    $tiendas[$claveTienda] = ['mes' => $mes, 'tienda_id' => (int) $t['tienda_id'], 'tienda_nombre' => $t['tienda_nombre']]
                        + collect($t['resumen_tienda'])->except('detalle')->all();
                }

                $bloques->push(($conDetalle ? [
                    'cuenta'        => $t['cuenta'] ?? null,
                    'independiente' => $t['independiente'] ?? null,
                    'comision_mes'  => (float) ($t['comision_total'] ?? 0),
                    // Lo de ese mes que ya se pagó y lo que todavía espera: el
                    // Excel de pagos pendientes dice "le toca, ya se le pagó, falta".
                    'pagado_mes'    => round(self::loPagadoDe($t)),
                    'pendiente_mes' => round(self::loPendienteDe($t)),
                    // Una por mes: lo que viene de un mes ya pagado trae la suya.
                    'cuentas_tienda' => ($t['cuenta_tienda']['por_pagar'] ?? 0) > 0 ? [$t['cuenta_tienda']] : [],
                ] + self::porQueDelBloque($t, $mes) : []) + [
                    'mes'              => $mes,
                    'vendedor_id'      => (int) $t['vendedor_id'],
                    'vendedor_nombre'  => $t['vendedor_nombre'],
                    'tienda_id'        => (int) $t['tienda_id'],
                    'tienda_nombre'    => $t['tienda_nombre'],
                    'periodicidad'     => $t['periodicidad'] ?? 'mensual',
                    'es_independiente' => ! empty($t['es_independiente']),
                    'de_restauraciones_compartidas' => $t['de_restauraciones_compartidas'] ?? 0,
                    'se_cobra_el'      => $seCobra,
                    'atrasada'         => $seCobra < $diaDePago->toDateString(),
                    'lista'            => $lista,
                    'debe'             => (float) ($t['anticipos']['debe'] ?? 0),
                    'pendientes'       => (int) ($t['pendientes'] ?? 0),
                    'ordenes_listas'   => collect($t['ordenes'] ?? [])->where('estado', 'lista')->values()->all(),
                ]);
            }
        }

        // Un mes ya pagado no se vuelve a abrir: lo suyo que quedó listo
        // después va dentro del bloque del mes que toca, marcado con su mes
        // (usuario, 2026-12-21). Lo que quedó listo después del día de pago
        // espera al siguiente. Mirando un solo mes, se ve como siempre.
        if (! $soloMes) {
            $bloques = $this->juntarMesesPagados($bloques, $mesQueToca, $diaDePago);
        }

        // Los abonos que ya se le dieron de cada mes: van dentro de lo que se
        // descuenta, pero se dicen aparte para que se vea de dónde salen.
        $abonos  = AnticiposComision::abonosPorMes($bloques->pluck('vendedor_id')->unique()->values()->all());
        $bloques = $bloques->map(fn ($b) => $b + ['abonos' => (float) ($abonos[$b['vendedor_id']][$b['mes']] ?? 0)]);

        // Con detalle, los traslados y reemplazos de la persona en esa tienda
        // que tocan el mes (o el trimestre): explican sus días. "5 días de 127"
        // no se entiende sin "llegó el 27 de agosto, cuando cerró Circunvalar".
        if ($conDetalle && $bloques->isNotEmpty()) {
            $ids = $bloques->pluck('vendedor_id')->unique()->values()->all();
            $movs = TiendaReemplazo::with(['usuario:id,nombre', 'reemplazaA:id,nombre'])->queCuentan()
                ->where(fn ($q) => $q->whereIn('usuario_id', $ids)->orWhereIn('reemplaza_a_id', $ids))
                ->get();
            $bloques = $bloques->map(fn ($b) => $b + [
                'movimientos' => self::movimientosEn($movs, (int) $b['tienda_id'], (int) $b['vendedor_id'], $b['mes']),
            ]);
        }

        // Los anticipos y abonos que cada uno debe a su último corte, de todos
        // en dos consultas (antes eran dos por persona, y dos veces: la nota de
        // lo cobrado de más y el detalle del Excel).
        $pendientes = AnticiposComision::pendientesDeVarios($bloques->groupBy('vendedor_id')
            ->map(fn ($bs, $vid) => [(int) $vid, (string) $bs->max('mes')])->all());

        $personas = $bloques->groupBy('vendedor_id')->map(function ($suyos, $vendedorId) use ($conDetalle, $pendientes) {
            $nombre = $suyos->first()['vendedor_nombre'];
            $suyos  = $suyos->sortBy(fn ($b) => $b['mes'] . '_' . str_pad((string) $b['tienda_id'], 6, '0', STR_PAD_LEFT))->values();

            // Lo que debe a cada corte, menos lo que ya se le habrá descontado
            // en los bloques anteriores. Es lo que va a pasar al pagar en orden.
            $descontado    = 0.0;
            $quedaDebiendo = 0.0;
            $suyos = $suyos->map(function ($b) use (&$descontado, &$quedaDebiendo, $conDetalle) {
                $debe = max(0.0, $b['debe'] - $descontado);
                $se   = min($debe, $b['lista']);
                $descontado   += $se;
                $quedaDebiendo = $debe - $se;
                // El Excel dice de dónde sale el descuento: lo que debía a ese
                // corte, ya sin lo descontado en los meses anteriores.
                $alCorte = $conDetalle ? ['debe_al_corte' => $debe] : [];
                unset($b['debe'], $b['vendedor_id'], $b['vendedor_nombre']);

                return $b + $alCorte + ['se_descuenta' => $se, 'entregar' => $b['lista'] - $se];
            });

            return [
                'vendedor_id'      => (int) $vendedorId,
                'vendedor_nombre'  => $nombre,
                'es_independiente' => $suyos->contains('es_independiente', true),
                'bloques'          => $suyos->all(),
                'lista'            => $suyos->sum('lista'),
                'se_descuenta'     => $descontado,
                'entregar'         => $suyos->sum('entregar'),
                'sigue_debiendo'   => $quedaDebiendo,
                'atrasada'         => $suyos->contains('atrasada', true),
                // Lo cobrado de más por ventas canceladas o que bajaron de
                // valor, con su porqué (usuario, 2026-11-19: "que lo diga en
                // una nota"). Solo si hay algo que descontar: casi nadie.
                'cobros_de_mas'    => ($descontado + $quedaDebiendo) > 0
                    ? array_values(array_filter($pendientes[$vendedorId] ?? [],
                        fn ($a) => ! empty($a['es_cobro_de_mas'])))
                    : [],
            ];
        })
            // Lo atrasado arriba: es lo que no puede volver a quedarse.
            ->sort(fn ($a, $b) => [$a['atrasada'] ? 0 : 1, -$a['lista']] <=> [$b['atrasada'] ? 0 : 1, -$b['lista']])
            ->values();

        // Por mes atrasado: cuánto y desde cuándo se debía.
        $atrasados = $bloques->where('atrasada', true)->groupBy('mes')
            ->map(fn ($bs, $mes) => [
                'mes'         => $mes,
                'se_cobra_el' => $bs->min('se_cobra_el'),
                'personas'    => $bs->pluck('vendedor_id')->unique()->count(),
                'lista'       => $bs->sum('lista'),
            ])->sortKeys()->values();

        $sinPago = $conDetalle ? self::tiendasSinPago($todasLasTiendas, $bloques) : [];
        if ($conDetalle) {
            $personas = $personas->map(fn ($p) => $p + [
                'en_tiendas_sin_pago' => self::vendioEnTiendasSinPago($vendioSinPago, $sinPago, (int) $p['vendedor_id']),
                // Cuáles anticipos y abonos se le descuentan, para el comprobante.
                'anticipos_detalle'   => $pendientes[$p['vendedor_id']] ?? [],
            ]);
            // Y en cada tienda sin pago, todos los que vendieron ahí: también los que
            // no cobran en ninguna tienda y por eso no tienen tarjeta en Listas.
            $sinPago = array_map(fn ($sp) => $sp + ['vendieron' => collect($vendioSinPago)
                ->filter(fn ($v) => $v['tienda_id'] === $sp['tienda_id'] && ($v['mes'] === $sp['mes']
                    || (($sp['pool']['periodicidad'] ?? '') === self::TRIMESTRAL && self::trimestreDeMes($v['mes']) === self::trimestreDeMes($sp['mes']))))
                ->groupBy('vendedor_id')
                ->map(fn ($vs) => ['vendedor_id' => $vs->first()['vendedor_id'], 'nombre' => $vs->first()['vendedor_nombre'],
                                  'meses' => $vs->pluck('mes')->unique()->sort()->values()->all(),
                                  'ordenes' => $vs->sum('ordenes'), 'ventas' => $vs->sum('ventas')])
                ->sortByDesc('ventas')->values()->all()], $sinPago);
        }

        return [
            'dia_de_pago'  => $diaDePago->toDateString(),
            'mes_que_toca' => $mesQueToca,
            'solo_mes'     => $soloMes,
            'personas'     => $personas->all(),
            'atrasados'    => $atrasados->all(),
            'lista'        => $personas->sum('lista'),
            'se_descuenta' => $personas->sum('se_descuenta'),
            'entregar'     => $personas->sum('entregar'),
        ] + ($conDetalle ? [
            'tiendas'          => array_values($tiendas),
            'tiendas_sin_pago' => $sinPago,
        ] : []);
    }

    /**
     * GET /api/comisiones/comprobante?vendedor_id=[&meses=2026-09,2026-10][&fecha=YYYY-MM-DD][&ordenes=1][&pdf=1]
     *
     * El comprobante de pago para imprimir y firmar (ver ComprobanteBonificacion).
     * Con `fecha`, lo que ya se le pagó ese día; sin ella, lo que se le va a
     * pagar de los meses escogidos. Solo mira: no marca nada como pagado.
     *
     * Devuelve el HTML para la vista previa (y para imprimir), o el PDF.
     *
     * Lo que se va a pagar sale de la cuenta entera de Listas, que es lenta:
     * con la `foto` que dejó Listas al cargar no se calcula otra vez, y el papel
     * dice las mismas cifras que se vieron. Si ya no sirve, se calcula de nuevo.
     */
    public function comprobante(Request $request)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $data = $request->validate([
            'vendedor_id' => 'required|integer|exists:usuarios,id',
            'meses'       => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])(,\d{4}-(0[1-9]|1[0-2]))*$/'],
            'fecha'       => 'nullable|date_format:Y-m-d',
            'foto'        => 'nullable|string|alpha_num|size:32',
        ]);
        $vendedorId = (int) $data['vendedor_id'];
        $meses      = ! empty($data['meses']) ? explode(',', $data['meses']) : [];
        $extra      = [];

        if (! empty($data['fecha'])) {
            $datos = ComprobanteBonificacion::pagado($vendedorId, $data['fecha'], $meses);
            if (! $datos) return response()->json(['error' => 'Ese día no se le pagó nada a esta persona.'], 404);
        } else {
            $foto    = $data['foto'] ?? null;
            $persona = $foto ? ComprobanteBonificacion::deLaFoto($usuario->id, $foto, $vendedorId) : null;
            if (! $persona) {
                $personas = $this->loQueHayPorPagar(null, true)['personas'];
                $persona  = collect($personas)->firstWhere('vendedor_id', $vendedorId);
                if (! $persona) return response()->json(['error' => 'Esta persona no tiene nada listo para pagar.'], 404);
                $foto = ComprobanteBonificacion::guardarFoto($usuario->id, $personas);
            }
            $datos = ComprobanteBonificacion::porPagar($persona, $meses);
            if (! $datos) return response()->json(['error' => 'No tiene nada listo para pagar de esos meses.'], 404);

            // Lo que la pantalla necesita para escoger meses y pagarlos.
            $extra = ['foto' => $foto, 'persona' => collect($persona)->only(['vendedor_id', 'vendedor_nombre', 'lista', 'se_descuenta', 'entregar', 'sigue_debiendo'])->all()
                + ['bloques' => array_map(fn ($b) => collect($b)->only(['mes', 'tienda_id', 'tienda_nombre', 'se_cobra_el',
                    'atrasada', 'lista', 'se_descuenta', 'entregar', 'abonos', 'de_antes'])->all(), $persona['bloques'])]];
        }

        $vista = ['d' => $datos, 'conOrdenes' => $request->boolean('ordenes')];
        if ($request->boolean('pdf')) {
            return \App\Support\TextoPdf::vista('pdf.comprobante_bonificacion', $vista + ['enPdf' => true])->setPaper('letter')
                ->download('comprobante_bonificacion_' . \Illuminate\Support\Str::slug((string) $datos['recibe']['nombre'], '_') . '.pdf');
        }

        return response()->json([
            'html'  => view('pdf.comprobante_bonificacion', $vista)->render(),
            'neto'  => $datos['neto'],
            'meses' => array_values(array_unique(array_column($datos['renglones'], 'mes'))),
        ] + $extra);
    }

    /**
     * GET /api/comisiones/pagos-pendientes
     *
     * El Excel "Pagos pendientes" (usuario, 2026-11-23): un estado de cuenta por
     * persona con lo que toca pagar, lo que ya se le dio y lo que falta, también
     * con meses atrasados o abonos a medias ("¿y si lo tengo con meses atrasados,
     * o con algunos abonos y falta?"), más lo que todavía no se puede pagar.
     *
     * No calcula plata aparte:
     *   - por_pagar: lo mismo que Listas (loQueHayPorPagar con detalle), así lo
     *     que dice que se entrega es lo que se paga.
     *   - todavia_no: de cada mes con algo pendiente (los últimos 12 hasta hoy),
     *     las tarjetas del mismo resumen del mes con lo que espera y sus órdenes.
     * Cada mes se calcula una sola vez aunque salga en las dos partes.
     */
    public function pagosPendientes(Request $request)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        return response()->json($this->datosPagosPendientes());
    }

    /**
     * GET /api/comisiones/pagos-pendientes/quienes
     *
     * Para el "De quién" del Excel de pagos pendientes: las tiendas, los
     * independientes y las personas con algo sin pagar en los últimos 12 meses.
     * Una sola consulta, sin calcular plata: la lista salía de la cuenta entera
     * (12 meses de resumen) y en producción se quedaba "Cargando…" (usuario,
     * 2026-11-25). Es una lista para escoger; si alguien sale aquí y al final
     * no tiene nada listo, el Excel lo dice.
     */
    public function quienesTienenPendientes(Request $request)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $desde = self::hoy()->copy()->subMonthsNoOverflow(13)->format('Y-m');
        $filas = DB::table('comisiones as c')
            ->join('usuarios as u', 'u.id', '=', 'c.vendedor_id')
            ->leftJoin('tiendas as t', 't.id', '=', 'c.tienda_id')
            ->whereIn('c.estado', ['pendiente', 'lista'])
            ->where('c.mes_venta', '>=', $desde)
            ->select('c.vendedor_id', 'u.nombre as vendedor', 'u.independiente', 'c.tienda_id', 't.nombre as tienda')
            ->distinct()
            ->get();

        $lista = fn ($c) => $c->unique('id')->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        return response()->json([
            'tiendas'        => $lista($filas->reject(fn ($f) => $f->independiente || ! $f->tienda_id)
                ->map(fn ($f) => ['id' => (int) $f->tienda_id, 'nombre' => $f->tienda])),
            'independientes' => $lista($filas->filter(fn ($f) => $f->independiente)
                ->map(fn ($f) => ['id' => (int) $f->vendedor_id, 'nombre' => $f->vendedor])),
            'personas'       => $lista($filas->map(fn ($f) => ['id' => (int) $f->vendedor_id, 'nombre' => $f->vendedor])),
        ]);
    }

    /** Lo de pagosPendientes(), aparte para poder probarlo sin la petición. */
    public function datosPagosPendientes(): array
    {
        $calculados = [];
        $resumen = function (string $m) use (&$calculados) {
            return $calculados[$m] ??= $this->resumenDelMes($m, true);
        };

        $porPagar = $this->loQueHayPorPagar(null, true, $resumen);

        $hoy    = self::hoy();
        $mesHoy = $hoy->format('Y-m');
        $desde  = Carbon::parse($porPagar['mes_que_toca'] . '-01')->subMonthsNoOverflow(11)->format('Y-m');

        // Los meses con algo pendiente guardado (la tarea de las 6:30 lo pone
        // al día) y siempre los que todavía no llegan a su día de pago.
        $meses = Comision::where('estado', 'pendiente')->whereBetween('mes_venta', [$desde, $mesHoy])
            ->distinct()->pluck('mes_venta')->all();
        for ($m = Carbon::parse($porPagar['mes_que_toca'] . '-01')->addMonthNoOverflow(); $m->format('Y-m') <= $mesHoy; $m->addMonthNoOverflow()) {
            $meses[] = $m->format('Y-m');
        }
        $meses = array_values(array_unique($meses));
        sort($meses);

        $todaviaNo = [];
        foreach ($meses as $mes) {
            foreach ($resumen($mes) as $t) {
                $pendiente = round(self::loPendienteDe($t));
                if ($pendiente <= 0) continue;

                $seCobra = self::calcularFechaDisponible(Carbon::parse($mes . '-01'), (int) $t['tienda_id']);
                $todaviaNo[] = [
                    'mes'              => $mes,
                    'vendedor_id'      => (int) $t['vendedor_id'],
                    'vendedor_nombre'  => $t['vendedor_nombre'],
                    'tienda_id'        => (int) $t['tienda_id'],
                    'tienda_nombre'    => $t['tienda_nombre'],
                    'es_independiente' => ! empty($t['es_independiente']),
                    'periodicidad'     => $t['periodicidad'] ?? 'mensual',
                    'se_cobra_el'      => $seCobra,
                    'llego_el_dia'     => $hoy->toDateString() >= $seCobra,
                    'mes_en_curso'     => $mes >= $mesHoy,
                    'comision_mes'     => round((float) ($t['comision_total'] ?? 0)),
                    'pagado'           => round(self::loPagadoDe($t)),
                    'lista'            => round(self::loListoDe($t)),
                    'pendiente'        => $pendiente,
                    'cuenta'           => $t['cuenta'] ?? null,
                    'trimestre'        => $t['resumen_tienda']['pool']['trimestre'] ?? null,
                    'ordenes'          => collect($t['ordenes'] ?? [])->where('estado', 'pendiente')
                        ->reject(fn ($o) => ($o['forma_pago'] ?? null) === 'fuera_del_pool')
                        ->map(fn ($o) => collect($o)->only([
                            'orden_id', 'orden_referencia', 'orden_numero', 'cliente_nombre', 'cliente_cedula', 'forma_pago', 'es_restauracion',
                            'estado', 'valor_orden', 'valor_total_orden', 'pagado', 'req_50_pct', 'monto_comision',
                            'fecha_venta', 'fecha_disponible',
                        ])->all())->values()->all(),
                ];
            }
        }

        return [
            'hoy'        => $hoy->toDateString(),
            'desde'      => $desde,
            'por_pagar'  => $porPagar,
            'todavia_no' => $todaviaNo,
        ];
    }

    /**
     * Los traslados y reemplazos de una persona en una tienda que tocan un mes.
     * Los del mes, también en trimestral: el traslado del 27 de agosto no
     * explica los días de septiembre.
     */
    private static function movimientosEn(\Illuminate\Support\Collection $movs, int $tiendaId, int $vendedorId, string $mes): array
    {
        $inicio = $mes . '-01';
        $fin    = Carbon::parse($inicio)->endOfMonth()->toDateString();

        return $movs->filter(fn ($r) => (int) $r->tienda_id === $tiendaId
                && ((int) $r->usuario_id === $vendedorId || (int) $r->reemplaza_a_id === $vendedorId)
                && $r->desde?->toDateString() <= $fin && ($r->hasta === null || $r->hasta->toDateString() >= $inicio))
            ->sortBy('desde')->map(fn ($r) => [
                'tipo'      => $r->tipo,
                'quien'     => $r->usuario?->nombre,
                'reemplaza' => $r->reemplazaA?->nombre,
                'es_quien_cubre' => (int) $r->usuario_id === $vendedorId,
                'desde'     => $r->desde?->toDateString(),
                'hasta'     => $r->hasta?->toDateString(),
                'nota'      => $r->nota,
            ])->values()->all();
    }

    /**
     * GET /api/comisiones/libro-tienda?mes=YYYY-MM[&tienda_id=N]
     *
     * El Excel de una tienda en un mes, para mandárselo a los vendedores
     * (dueño, 2026-11-05: "un Excel de agosto de El Edén y se lo envío a
     * Sebastián y Gladys"): qué se le paga a cada uno, si ya está listo, si ya
     * se pagó, y por qué (días, reemplazos, órdenes sin la mitad, tarjeta, la
     * cuenta del pool). No calcula nada aparte: las cifras son las del resumen
     * del mes (la misma cuenta de Listas y del pago) y, para lo que se
     * descuenta de anticipos, los bloques de Listas.
     *
     * Sin tienda_id devuelve las tiendas con comisiones ese mes (para escoger).
     */
    public function libroTienda(Request $request)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }
        $mes = self::mesPedido($request);
        if ($mes === null) return response()->json(['message' => 'Mes inválido (YYYY-MM).'], 422);

        if (! $request->filled('tienda_id') && ! $request->filled('independiente_id') && ! $request->filled('persona_id')) {
            // Las que tienen comisiones de alguien que no es independiente: lo
            // de los independientes va en su propio bloque, no es una tienda
            // (en producción su sede no tiene la marca es_independientes).
            $ids = Comision::where('mes_venta', $mes)->whereNotNull('tienda_id')
                ->whereIn('vendedor_id', Usuario::where(fn ($q) => $q->where('independiente', false)->orWhereNull('independiente'))->select('id'))
                ->distinct()->pluck('tienda_id')->all();

            $tiendas = Tienda::whereIn('id', $ids)->orderBy('nombre')->get(['id', 'nombre'])
                ->map(fn ($t) => ['id' => $t->id, 'nombre' => $t->nombre, 'tipo' => 'tienda']);
            // Y cada independiente con algo ese mes, aparte: no son de ninguna
            // tienda (dueño, 2026-11-05: "también los independientes, a cada uno").
            $indep = collect(\App\Services\ComisionIndependientes::delMes($mes)['independientes'])
                ->filter(fn ($i) => (float) $i['comision'] > 0 || (float) $i['vendio'] > 0)
                ->sortBy('nombre')
                ->map(fn ($i) => ['id' => (int) $i['vendedor_id'], 'nombre' => $i['nombre'], 'tipo' => 'independiente']);

            return response()->json($tiendas->concat($indep)->values());
        }

        if ($request->filled('independiente_id')) {
            return $this->libroIndependiente($mes, (int) $request->query('independiente_id'));
        }

        if ($request->filled('persona_id')) {
            return $this->libroPersona($mes, (int) $request->query('persona_id'));
        }

        $tienda = Tienda::find((int) $request->query('tienda_id'));
        if (! $tienda) return response()->json(['message' => 'Tienda no encontrada.'], 404);

        return response()->json($this->datosLibroTienda($mes, $tienda));
    }

    /**
     * Lo de una tienda en un mes para su Excel: la cuenta de la tienda y cada
     * persona con lo suyo y el porqué. $porPagar da lo de Listas (para los
     * anticipos); el libro de una persona lo pasa para no calcularlo una vez
     * por cada tienda donde estuvo.
     */
    private function datosLibroTienda(string $mes, Tienda $tienda, ?\Closure $porPagar = null): array
    {
        $tiendaId = (int) $tienda->id;
        $tarjetas = $this->resumenDelMes($mes, true)
            ->filter(fn ($t) => (int) $t['tienda_id'] === $tiendaId && empty($t['es_independiente']))
            ->values();

        $hoy        = self::hoy();
        $diaDePago  = self::ultimoDiaDePago($hoy);
        $mesQueToca = $diaDePago->copy()->subMonthsNoOverflow((int) ReglasComision::valor('meses_espera', $diaDePago->format('Y-m')))->format('Y-m');
        $seCobra    = self::calcularFechaDisponible(Carbon::parse($mes . '-01'), $tiendaId);

        // Lo que se descuenta al pagar sale de Listas, que reparte los
        // anticipos del mes más viejo al más nuevo: mirado solo, este mes
        // descontaría también lo de un mes anterior que no se ha pagado.
        $bloquesListas = collect();
        if ($mes <= $mesQueToca && $tarjetas->contains(fn ($t) => round(self::loListoDe($t)) > 0)) {
            foreach (($porPagar ? $porPagar() : $this->loQueHayPorPagar(null, true))['personas'] as $p) {
                foreach ($p['bloques'] as $b) {
                    if ($b['mes'] === $mes && (int) $b['tienda_id'] === $tiendaId) {
                        $bloquesListas[(int) $p['vendedor_id']] = $b + ['sigue_debiendo' => $p['sigue_debiendo'], 'meses_en_listas' => count($p['bloques'])];
                    }
                }
            }
        }

        $ids  = $tarjetas->pluck('vendedor_id')->map(fn ($v) => (int) $v)->all();
        $movs = TiendaReemplazo::with(['usuario:id,nombre', 'reemplazaA:id,nombre'])->queCuentan()
            ->where('tienda_id', $tiendaId)
            ->where(fn ($q) => $q->whereIn('usuario_id', $ids)->orWhereIn('reemplaza_a_id', $ids))
            ->get();
        $dias  = $this->diasDe($mes, $tiendaId);
        $abonos = AnticiposComision::abonosPorMes($ids);

        $resumenTienda = $tarjetas->first()['resumen_tienda'] ?? null;

        // Los anticipos de quienes cobran algo en Listas, de todos en dos consultas.
        $pendientes = AnticiposComision::pendientesDeVarios(collect($ids)
            ->filter(fn ($vid) => isset($bloquesListas[$vid]))->mapWithKeys(fn ($vid) => [$vid => [$vid, $mes]])->all());

        $personas = $tarjetas->map(function ($t) use ($mes, $tiendaId, $movs, $dias, $bloquesListas, $abonos, $pendientes) {
            $vid     = (int) $t['vendedor_id'];
            $ordenes = collect($t['ordenes'] ?? []);
            $sumaEstado = fn (string $e) => round((float) $ordenes->where('estado', $e)->sum('monto_comision'));
            $listas  = $bloquesListas[$vid] ?? null;

            return [
                'vendedor_id'     => $vid,
                'vendedor_nombre' => $t['vendedor_nombre'],
                'dias'            => isset($dias[$vid]) ? round((float) $dias[$vid], 1) : null,
                'comision_mes'    => round((float) $t['comision_total']),
                'pagado'          => $sumaEstado('pagada'),
                'lista'           => round(self::loListoDe($t)),
                'pendiente'       => $sumaEstado('pendiente'),
                'total_ordenes'   => (int) $t['total_ordenes'],
                'total_ventas'    => round((float) $t['total_ventas']),
                'periodicidad'    => $t['periodicidad'] ?? 'mensual',
                'cuenta'          => $t['cuenta'] ?? null,
                'desglose'        => $t['desglose'] ?? null,
                'ordenes'         => $ordenes->values()->all(),
                'movimientos'     => self::movimientosEn($movs, $tiendaId, $vid, $mes),
                'abonos_del_mes'  => (float) ($abonos[$vid][$mes] ?? 0),
                // Con algo listo: lo que se le descuenta al pagarlo (de Listas).
                'pago'            => $listas ? [
                    'se_descuenta'   => (float) $listas['se_descuenta'],
                    'entregar'       => (float) $listas['entregar'],
                    'debe_al_corte'  => (float) ($listas['debe_al_corte'] ?? 0),
                    'atrasada'       => (bool) $listas['atrasada'],
                    'sigue_debiendo' => (float) $listas['sigue_debiendo'],
                    'otros_meses'    => (int) $listas['meses_en_listas'] - 1,
                ] : null,
                'anticipos_detalle' => $listas ? ($pendientes[$vid] ?? []) : [],
            ] + self::porQueDelBloque($t, $mes);
        })
            // Primero los del equipo (más días), después quien vino a cubrir.
            ->sortBy(fn ($p) => [-(float) ($p['dias'] ?? -1), $p['vendedor_nombre']])
            ->values();

        return [
            'mes'           => $mes,
            'tienda_id'     => $tiendaId,
            'tienda_nombre' => $tienda->nombre,
            'cerrada_en'    => Tienda::fechaDeCierre($tiendaId),
            'periodicidad'  => $resumenTienda['pool']['periodicidad'] ?? ($tarjetas->first()['periodicidad'] ?? 'mensual'),
            'se_cobra_el'   => $seCobra,
            'llego_el_dia'  => $hoy->toDateString() >= $seCobra,
            'hoy'           => $hoy->toDateString(),
            'mes_en_curso'  => $mes >= $hoy->format('Y-m'),
            'dias_del_mes'  => Carbon::parse($mes . '-01')->daysInMonth,
            'tienda'        => $resumenTienda,
            'personas'      => $personas->all(),
            'comision_mes'  => $personas->sum('comision_mes'),
            'pagado'        => $personas->sum('pagado'),
            'lista'         => $personas->sum('lista'),
            'pendiente'     => $personas->sum('pendiente'),
        ];
    }

    /**
     * El libro de una persona en un mes (?persona_id=N): lo suyo en cada tienda
     * donde estuvo, junto, para mandárselo solo a ella (dueño, 2026-11-05: quien
     * cubrió media mes en otra tienda recibía dos archivos). Cada tienda sale
     * con la misma cuenta que su propio Excel; en el de la tienda la persona
     * sigue saliendo igual. Un independiente va a su propio libro.
     */
    private function libroPersona(string $mes, int $vendedorId)
    {
        $usuario = Usuario::find($vendedorId);
        if (! $usuario) return response()->json(['message' => 'Persona no encontrada.'], 404);
        if ($usuario->independiente) return $this->libroIndependiente($mes, $vendedorId);

        $tiendaIds = $this->resumenDelMes($mes, true)
            ->filter(fn ($t) => (int) $t['vendedor_id'] === $vendedorId && empty($t['es_independiente']))
            ->pluck('tienda_id')->unique()->values()->all();

        $cache = null;
        $porPagar = function () use (&$cache) { return $cache ??= $this->loQueHayPorPagar(null, true); };

        $tiendas = Tienda::whereIn('id', $tiendaIds)->orderBy('nombre')->get()
            ->map(function ($t) use ($mes, $vendedorId, $porPagar) {
                $d = $this->datosLibroTienda($mes, $t, $porPagar);
                $d['personas'] = array_values(array_filter($d['personas'], fn ($p) => (int) $p['vendedor_id'] === $vendedorId));

                return $d;
            })
            ->filter(fn ($d) => count($d['personas']) > 0)
            ->values();

        $suyo = $tiendas->map(fn ($d) => $d['personas'][0]);

        return response()->json([
            'mes'             => $mes,
            'es_persona'      => true,
            'vendedor_id'     => $vendedorId,
            'vendedor_nombre' => $usuario->nombre,
            'tiendas'         => $tiendas->all(),
            'comision_mes'    => $suyo->sum('comision_mes'),
            'pagado'          => $suyo->sum('pagado'),
            'lista'           => $suyo->sum('lista'),
            'pendiente'       => $suyo->sum('pendiente'),
            'se_descuenta'    => $suyo->sum(fn ($p) => (float) ($p['pago']['se_descuenta'] ?? 0)),
            'entregar'        => $suyo->sum(fn ($p) => (float) ($p['pago']['entregar'] ?? 0)),
        ]);
    }

    /**
     * El libro de un independiente en un mes (GET /comisiones/libro-tienda
     * ?independiente_id=N): no es de ninguna tienda, así que va solo. Lo suyo
     * son sus ventas (su % de cada una) y su parte del bolsón de restauraciones
     * de todos. Las cifras son las del resumen del mes (la tarjeta que pinta la
     * pantalla) y las de ComisionIndependientes::delMes; lo que se descuenta,
     * de Listas, como en las tiendas.
     */
    private function libroIndependiente(string $mes, int $vendedorId)
    {
        $usuario = Usuario::find($vendedorId);
        if (! $usuario || ! $usuario->independiente) {
            return response()->json(['message' => 'Independiente no encontrado.'], 404);
        }

        $delMes = \App\Services\ComisionIndependientes::delMes($mes);
        $suyo   = collect($delMes['independientes'])->firstWhere('vendedor_id', $vendedorId);
        $tarjeta = $this->resumenDelMes($mes, true)
            ->first(fn ($t) => (int) $t['vendedor_id'] === $vendedorId && ! empty($t['es_independiente']));

        $hoy        = self::hoy();
        $diaDePago  = self::ultimoDiaDePago($hoy);
        $mesQueToca = $diaDePago->copy()->subMonthsNoOverflow((int) ReglasComision::valor('meses_espera', $diaDePago->format('Y-m')))->format('Y-m');
        $seCobra    = (string) $delMes['se_cobra_el'];

        $pago = null;
        if ($tarjeta && $mes <= $mesQueToca && round((float) ($tarjeta['comision_lista'] ?? 0)) > 0) {
            foreach ($this->loQueHayPorPagar(null, true)['personas'] as $p) {
                if ((int) $p['vendedor_id'] !== $vendedorId) continue;
                foreach ($p['bloques'] as $b) {
                    if ($b['mes'] !== $mes || empty($b['es_independiente'])) continue;
                    $pago = [
                        'se_descuenta'   => (float) $b['se_descuenta'],
                        'entregar'       => (float) $b['entregar'],
                        'debe_al_corte'  => (float) ($b['debe_al_corte'] ?? 0),
                        'atrasada'       => (bool) $b['atrasada'],
                        'sigue_debiendo' => (float) $p['sigue_debiendo'],
                        'otros_meses'    => count($p['bloques']) - 1,
                    ];
                }
            }
        }

        // El bolsón entero del mes, con lo de quién es cada restauración y si
        // ya entra (la mitad pagada y el día de pago): el independiente cobra
        // su parte de todo, no de lo suyo.
        $pctCobrar = ReglasComision::numero('req_pagado_pct', $mes);
        $bolson = collect($delMes['ordenes'])->where('es_restauracion', true)
            ->map(fn ($o) => ['referencia' => $o['referencia'], 'cliente' => $o['cliente'] ?? null, 'vendedor' => $o['vendedor'],
                              'de_almacen' => null, 'valor' => (float) $o['valor'], 'valor_orden' => (float) ($o['valor_orden_entera'] ?? $o['valor']),
                              'pagado' => (float) $o['pagado'], 'lista' => (bool) $o['lista'], 'fecha' => $o['fecha']])
            ->merge(collect(ReglasComision::si('bolson_incluye_almacenes', $mes) ? ($delMes['restauraciones_almacenes'] ?? []) : [])
                ->map(fn ($o) => ['referencia' => $o['referencia'], 'cliente' => $o['cliente'] ?? null, 'vendedor' => $o['vendedor'],
                                  'de_almacen' => $o['almacen'] ?? null, 'valor' => (float) $o['valor'], 'valor_orden' => (float) $o['valor'],
                                  'pagado' => (float) $o['pagado'], 'lista' => (bool) $o['lista'], 'fecha' => $o['fecha']]))
            ->sortBy('fecha')->values();

        $comision = (float) ($suyo['comision'] ?? 0);
        $pagado   = (float) ($suyo['comision_pagada'] ?? 0);
        $porPagar = (float) ($suyo['comision_por_pagar'] ?? 0);

        return response()->json([
            'mes'             => $mes,
            'es_independiente'=> true,
            'vendedor_id'     => $vendedorId,
            'vendedor_nombre' => $usuario->nombre,
            'se_cobra_el'     => $seCobra,
            'llego_el_dia'    => $hoy->toDateString() >= $seCobra,
            'hoy'             => $hoy->toDateString(),
            'mes_en_curso'    => $mes >= $hoy->format('Y-m'),
            'requiere_pct'    => $pctCobrar,
            'comision_mes'    => round($comision),
            'pagado'          => round($pagado),
            'lista'           => round($porPagar),
            'pendiente'       => round(max(0, $comision - $pagado - $porPagar)),
            'de_sus_ventas'   => round((float) ($suyo['comision_ventas_propias'] ?? 0)),
            'del_bolson'      => round((float) ($suyo['comision_restauraciones'] ?? 0)),
            'del_bolson_listo'=> round((float) ($suyo['comision_restauraciones_lista'] ?? 0)),
            'por_pagar_ventas'=> (float) ($suyo['por_pagar_ventas'] ?? 0),
            'por_pagar_bolson'=> (float) ($suyo['por_pagar_bolson'] ?? 0),
            'vendio'          => round((float) ($suyo['vendio'] ?? 0)),
            'bolson'          => [
                'total'          => round($bolson->sum('valor')),
                'listo'          => round($bolson->where('lista', true)->sum('valor')),
                'restauraciones' => $bolson->all(),
                'independientes' => collect($delMes['independientes'])->pluck('nombre')->values()->all(),
            ],
            'almacenes'       => collect($delMes['almacenes'] ?? [])->values()->all(),
            'ordenes'         => collect($tarjeta['ordenes'] ?? [])->values()->all(),
            'pago'            => $pago,
            'anticipos_detalle' => $pago ? AnticiposComision::pendientesDeDescontar($vendedorId, $mes) : [],
            'abonos_del_mes'  => (float) (AnticiposComision::abonosPorMes([$vendedorId])[$vendedorId][$mes] ?? 0),
        ]);
    }

    /**
     * Lo que Listas necesita para decir el porqué de cada mes de una persona y
     * no solo la cifra (dueño, 2026-11-04: "que no tenga que estarte pidiendo
     * que metas cosas"): las órdenes que todavía no entran y cuánto les falta,
     * las que un supervisor sacó del pool y por qué, y por qué cobra
     * individual si cobra individual.
     */
    private static function porQueDelBloque(array $t, string $mes): array
    {
        $ordenes = collect($t['ordenes'] ?? []);
        $ref = fn ($o) => $o['orden_referencia'] ?? (! empty($o['orden_numero']) ? '#' . $o['orden_numero'] : null);

        // Por qué individual: la tienda no reparte, no tiene meta, o la
        // persona no es del equipo de esa tienda (cobra como cualquiera de fuera).
        $motivo = null;
        if (empty($t['es_independiente']) && $ordenes->contains('forma_pago', 'sin_meta_5')) {
            $tid = (int) $t['tienda_id'];
            $motivo = ! self::tiendaComparte($tid) ? 'no_reparte'
                : ((float) (MetaTienda::vigentesEn($mes)[$tid]->meta ?? 0) <= 0 ? 'sin_meta' : 'fuera_del_equipo');
            // No es de ventas (un conductor que ayudó): no tiene tienda, y eso
            // es lo que de verdad explica que cobre individual.
            if ($ordenes->where('forma_pago', 'sin_meta_5')->every(fn ($o) => ! empty($o['ayuda_en_ventas']))) {
                $motivo = 'ayuda_en_ventas';
            }
        }

        $fuera = $ordenes->where('forma_pago', 'fuera_del_pool')->pluck('orden_id')->filter()->unique()->values();
        $motivos = $fuera->isEmpty() ? collect()
            : Orden::whereIn('id', $fuera)->get(['id', 'fuera_del_pool_motivo'])->pluck('fuera_del_pool_motivo', 'id');

        return [
            'motivo_individual'  => $motivo,
            'ordenes_pendientes' => $ordenes->where('estado', 'pendiente')
                ->whereNotIn('forma_pago', [self::ORIGEN_PARTE_POOL, 'fuera_del_pool'])
                ->map(fn ($o) => [
                    'orden_id'    => $o['orden_id'] ?? null,
                    'referencia'  => $ref($o),
                    'cliente'     => $o['cliente_nombre'] ?? null,
                    'valor_total' => (float) ($o['valor_total_orden'] ?? $o['valor_orden'] ?? 0),
                    'pagado'      => (float) ($o['pagado'] ?? 0),
                    'cumple_pago' => (bool) ($o['req_50_pct'] ?? false),
                    'es_restauracion' => (bool) ($o['es_restauracion'] ?? false),
                    'le_suma'     => $o['le_suma'] ?? null,
                ])->values()->all(),
            // Lo del equipo que aún no cuenta (ver conLoQueFaltaPorEntrar).
            'ordenes_equipo'   => $t['ordenes_equipo'] ?? [],
            'falta_por_entrar' => $t['falta_por_entrar'] ?? null,
            'ordenes_fuera_del_pool' => $ordenes->where('forma_pago', 'fuera_del_pool')
                ->map(fn ($o) => ['referencia' => $ref($o), 'valor' => (float) $o['valor_orden'],
                                  'motivo' => $motivos[$o['orden_id'] ?? 0] ?? null])
                ->values()->all(),
        ];
    }

    /**
     * Lo que una persona vendió en las tiendas sin comisión de este pago, una
     * fila por tienda (y trimestre) con sus meses, órdenes y ventas: para que
     * su tarjeta diga "también vendió en Circunvalar y ahí no hubo pool".
     */
    private static function vendioEnTiendasSinPago(array $vendio, array $sinPago, int $vendedorId): array
    {
        $out = [];
        foreach ($vendio as $v) {
            if ($v['vendedor_id'] !== $vendedorId) continue;
            // Su tienda sin pago: la del mismo mes o, si es trimestral, la de su trimestre.
            $t = collect($sinPago)->first(fn ($s) => $s['tienda_id'] === $v['tienda_id'] && ($s['mes'] === $v['mes']
                || (($s['pool']['periodicidad'] ?? '') === 'trimestral' && self::trimestreDeMes($s['mes']) === self::trimestreDeMes($v['mes']))));
            if (! $t) continue;
            $k = $t['tienda_id'] . '_' . $t['mes'];
            $out[$k] ??= ['tienda_id' => $t['tienda_id'], 'tienda_nombre' => $v['tienda_nombre'], 'mes_de_la_cuenta' => $t['mes'], 'meses' => [], 'ordenes' => 0, 'ventas' => 0];
            $out[$k]['meses'][] = $v['mes'];
            $out[$k]['ordenes'] += $v['ordenes'];
            $out[$k]['ventas']  += $v['ventas'];
        }
        foreach ($out as &$o) { $o['meses'] = array_values(array_unique($o['meses'])); sort($o['meses']); }

        return array_values($out);
    }

    /**
     * Las tiendas con pool en las que nadie cobra nada en este pago, una vez
     * cada una (la trimestral, con el último mes de su trimestre: su cuenta
     * trae los tres). Si en el trimestre de una trimestral alguien cobra algo,
     * ya sale en su tarjeta y no se repite aquí.
     */
    private static function tiendasSinPago(array $todas, \Illuminate\Support\Collection $bloques): array
    {
        $out = [];
        foreach ($todas as $t) {
            $trimestral = ($t['pool']['periodicidad'] ?? 'mensual') === 'trimestral';
            $cobra = $bloques->contains(fn ($b) => (int) $b['tienda_id'] === $t['tienda_id']
                && ($b['mes'] === $t['mes'] || ($trimestral && self::trimestreDeMes($b['mes']) === self::trimestreDeMes($t['mes']))));
            if ($cobra) continue;
            // Con pool no es "sin comisión": ya se pagó (o se paga por otro lado).
            if ((float) ($trimestral ? ($t['pool']['trimestre']['pool_pagado'] ?? 0) : ($t['pool']['pool'] ?? 0)) > 0) continue;
            $clave = $t['tienda_id'] . '_' . ($trimestral ? self::trimestreDeMes($t['mes']) : $t['mes']);
            if (! isset($out[$clave]) || $out[$clave]['mes'] < $t['mes']) {
                // "Su tienda cerró" también es un porqué (Circunvalar, 27 ago 2026).
                $out[$clave] = $t + ['cerrada_en' => Tienda::fechaDeCierre($t['tienda_id'])];
            }
        }
        usort($out, fn ($a, $b) => strcmp($a['tienda_nombre'], $b['tienda_nombre']) ?: strcmp($a['mes'], $b['mes']));

        return $out;
    }

    /**
     * POST /api/comisiones/pagar-meses
     *
     * Paga varios meses de una persona de una vez, siempre del más viejo al
     * más nuevo (aunque lleguen en otro orden), cada uno con su candado y su
     * cuenta, igual que si se pagaran uno por uno. Devuelve un recibo por
     * mes. Si uno falla se para ahí: lo anterior queda pagado y se dice.
     */
    public function pagarMeses(Request $request)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $data = $request->validate([
            'vendedor_id'         => 'required|integer|exists:usuarios,id',
            'bloques'             => 'required|array|min:1|max:36',
            'bloques.*.mes'       => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'bloques.*.tienda_id' => 'nullable|integer',
        ]);
        $vendedorId = (int) $data['vendedor_id'];

        $bloques = collect($data['bloques'])
            ->map(fn ($b) => ['mes' => $b['mes'], 'tienda_id' => ! empty($b['tienda_id']) ? (int) $b['tienda_id'] : null]);

        // El bloque del mes que toca trae lo de meses ya pagados (Listas lo
        // muestra adentro, "de octubre"): se paga con él, antes, del más viejo
        // al más nuevo. No se paga lo que quedó listo después del día de pago.
        $bloques = $bloques->concat($this->loDeAntesQueVaCon($vendedorId, $bloques->all()));
        $esperan = $bloques->mapWithKeys(fn ($b) => [$b['mes'] . '_' . ($b['tienda_id'] ?? 0) => $b['esperan'] ?? []]);

        $bloques = $bloques
            ->unique(fn ($b) => $b['mes'] . '_' . ($b['tienda_id'] ?? 0))
            ->sortBy(fn ($b) => $b['mes'] . '_' . str_pad((string) ($b['tienda_id'] ?? 0), 6, '0', STR_PAD_LEFT))
            ->values();

        // Que no quede atrás un mes más viejo que no se mandó.
        if ($frenado = $this->frenarSiHayMesesAnteriores($vendedorId, $bloques->first()['mes'], $bloques->pluck('mes')->all())) {
            return $frenado;
        }

        $tiendas = Tienda::whereIn('id', $bloques->pluck('tienda_id')->filter()->all())->pluck('nombre', 'id');
        $recibos = [];

        foreach ($bloques as $b) {
            $resp  = $this->pagarMesDe($vendedorId, $b['mes'], $b['tienda_id'], $usuario, $esperan[$b['mes'] . '_' . ($b['tienda_id'] ?? 0)] ?? []);
            $datos = $resp->getData(true);

            if ($resp->getStatusCode() >= 400) {
                return response()->json([
                    'error'   => 'Se pagó hasta antes de ' . self::nombreDelMes($b['mes']) . ': ' . ($datos['error'] ?? 'no se pudo pagar.'),
                    'recibos' => $recibos,
                ], $resp->getStatusCode());
            }

            $recibos[] = [
                'mes'           => $b['mes'],
                'tienda_id'     => $b['tienda_id'],
                'tienda_nombre' => $b['tienda_id'] ? ($tiendas[$b['tienda_id']] ?? null) : null,
                'se_cobra_el'   => self::calcularFechaDisponible(Carbon::parse($b['mes'] . '-01'), (int) $b['tienda_id']),
            ] + $datos;
        }

        $recibos = collect($recibos);

        return response()->json([
            'vendedor_id'           => $vendedorId,
            'vendedor_nombre'       => Usuario::where('id', $vendedorId)->value('nombre'),
            'fecha_pago'            => Carbon::now(StatsController::TZ_NEGOCIO)->toDateTimeString(),
            'recibos'               => $recibos->all(),
            'pagadas'               => $recibos->sum('pagadas'),
            'monto'                 => $recibos->sum('monto'),
            'anticipos_descontados' => $recibos->sum('anticipos_descontados'),
            'neto'                  => $recibos->sum('neto'),
        ]);
    }

    /**
     * Los meses ya pagados que entran con el pago del mes que toca, si entre
     * los bloques que se van a pagar está el mes que toca de esa tienda.
     */
    private function loDeAntesQueVaCon(int $vendedorId, array $bloques): array
    {
        $mesQueToca = self::mesQueTocaHoy();
        $tiendas = collect($bloques)->where('mes', $mesQueToca);
        if ($tiendas->isEmpty()) return [];

        return collect(self::mesesPagadosQueEntranEnElPago($vendedorId, $mesQueToca))
            ->filter(fn ($m) => $tiendas->contains(fn ($t) => $t['tienda_id'] === null || (int) $t['tienda_id'] === $m['tienda_id']))
            ->values()->all();
    }

    /** "septiembre de 2026". */
    private static function nombreDelMes(string $mes): string
    {
        return Carbon::parse($mes . '-01')->locale('es')->isoFormat('MMMM [de] YYYY');
    }

    /**
     * Los meses anteriores a $mes en que la persona tiene algo listo sin
     * pagar, con la cuenta de hoy (lo guardado solo sirve para no recorrer
     * todo el historial).
     */
    private function mesesListosAntesDe(int $vendedorId, string $mes, array $excepto = []): array
    {
        // Un mes que ya se le pagó (en esa tienda) no frena: lo suyo que quedó
        // listo después va con el pago que toca, no como mes atrasado.
        $candidatos = Comision::where('vendedor_id', $vendedorId)->where('estado', 'lista')
            ->where('mes_venta', '<', $mes)->get(['mes_venta', 'tienda_id'])
            ->unique(fn ($c) => $c->mes_venta . '_' . (int) $c->tienda_id)
            ->reject(fn ($c) => self::mesYaPagado($vendedorId, $c->mes_venta, (int) $c->tienda_id))
            ->pluck('mes_venta')->unique()
            ->diff($excepto)->sort()->values();

        return $candidatos->filter(fn ($m) => $this->resumenDelMes($m)
            ->contains(fn ($t) => (int) $t['vendedor_id'] === $vendedorId && round(self::loListoDe($t)) > 0)
        )->values()->all();
    }

    /**
     * Frena un pago si la persona tiene un mes más viejo listo y sin pagar.
     *
     * Los anticipos se descuentan "hasta el mes que se paga": pagando octubre
     * antes que septiembre, a octubre se le descontaban los dos anticipos y a
     * septiembre ninguno, y lo que se le entregaba ese día no era lo mismo.
     * Del más viejo al más nuevo, siempre.
     */
    private function frenarSiHayMesesAnteriores(int $vendedorId, string $mes, array $excepto = [])
    {
        $antes = $this->mesesListosAntesDe($vendedorId, $mes, $excepto);
        if (! $antes) return null;

        $nombres = implode(', ', array_map(fn ($m) => self::nombreDelMes($m), $antes));

        return response()->json([
            'error' => "Tiene bonificaciones de {$nombres} sin pagar. Se pagan del mes más viejo al más nuevo: "
                . 'págalas juntas desde Bonificaciones → Listas.',
            'meses_anteriores' => $antes,
        ], 409);
    }

    // POST /api/comisiones/recalcular
    public function recalcular(Request $request)
    {
        $usuario = $request->user();
        if (! $usuario->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        // Ya pedido o corriendo: no se pide otra vez (dos a la vez se pisan).
        $estado = self::estadoDelRecalculo();
        if (in_array($estado['estado'], ['pedido', 'corriendo'], true)) {
            return response()->json($estado, 202);
        }

        $estado = ['estado' => 'pedido', 'pedido_at' => now()->toIso8601String(), 'por' => $usuario->nombre];
        \Illuminate\Support\Facades\Cache::put(self::CLAVE_RECALCULO, $estado, now()->addDay());
        self::anotar('recalcular', null, null, ['pedido' => true]);

        return response()->json($estado, 202);
    }

    /**
     * Recalcular ya no corre dentro de la petición.
     *
     * Pone al día TODAS las comisiones sin pagar, orden por orden, y cada
     * consulta a la base cuesta ~200 ms (está lejos del servidor): con ~300
     * renglones abiertos son minutos, y el proxy corta la petición con un 502
     * (2026-10-19, al corregir el pago con tarjeta de una venta de agosto). La
     * tarea de las 6:30 hace lo mismo sin ese límite y nunca falló.
     *
     * Ahora el botón deja el pedido anotado y la tarea `comisiones:recalcular-pedido`,
     * que el programador revisa cada minuto, lo corre por fuera (ponerAlDia(),
     * lo mismo de siempre). La pantalla pregunta aquí hasta que termine.
     */
    public const CLAVE_RECALCULO = 'comisiones:recalculo';

    /** Cuánto puede quedarse "pedido" o "corriendo" antes de darlo por perdido. */
    private const RECALCULO_VENCE_MIN = 30;

    /** @return array{estado: string} 'nada' | 'pedido' | 'corriendo' | 'listo' | 'fallo', y sus fechas */
    public static function estadoDelRecalculo(): array
    {
        $estado = \Illuminate\Support\Facades\Cache::get(self::CLAVE_RECALCULO) ?? ['estado' => 'nada'];

        // Si el servidor se reinició a mitad, no puede quedarse "corriendo"
        // para siempre: el botón no volvería a funcionar.
        if (in_array($estado['estado'], ['pedido', 'corriendo'], true)) {
            $desde = $estado['corriendo_at'] ?? $estado['pedido_at'] ?? null;
            if (! $desde || Carbon::parse($desde)->lt(now()->subMinutes(self::RECALCULO_VENCE_MIN))) {
                return ['estado' => 'nada'];
            }
        }

        return $estado;
    }

    // GET /api/comisiones/recalcular/estado
    public function estadoRecalcular(Request $request)
    {
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        return response()->json(self::estadoDelRecalculo());
    }

    /**
     * Corre el recálculo pedido con el botón, si hay uno. Lo llama la tarea
     * programada; devuelve null si no había nada pedido.
     */
    public function correrRecalculoPedido(): ?array
    {
        $estado = \Illuminate\Support\Facades\Cache::get(self::CLAVE_RECALCULO) ?? ['estado' => 'nada'];

        // Uno que se quedó "corriendo" más de lo que puede tardar se cortó a
        // mitad (Render se reinició al subir la migración de Unicentro,
        // 2026-11-04): antes se daba por perdido y nadie lo volvía a correr
        // hasta las 6:30 o hasta que alguien tocara Recalcular. Se corre otra vez.
        $colgado = $estado['estado'] === 'corriendo'
            && Carbon::parse($estado['corriendo_at'] ?? $estado['pedido_at'] ?? '2000-01-01')->lt(now()->subMinutes(self::RECALCULO_VENCE_MIN));
        if ($estado['estado'] !== 'pedido' && ! $colgado) return null;

        $cache = \Illuminate\Support\Facades\Cache::store();
        $estado = array_merge($estado, ['estado' => 'corriendo', 'corriendo_at' => now()->toIso8601String()]
            + ($colgado ? ['reintento' => ($estado['reintento'] ?? 0) + 1] : []));
        $cache->put(self::CLAVE_RECALCULO, $estado, now()->addDay());

        // En qué va, para que la pantalla diga "120 de 380" y no solo "calculando".
        $avance = function (int $hechas, int $total) use ($cache, $estado) {
            $cache->put(self::CLAVE_RECALCULO, array_merge($estado, ['avance' => ['hechas' => $hechas, 'total' => $total]]), now()->addDay());
        };

        try {
            $resultado = $this->ponerAlDia($avance);
        } catch (\Throwable $e) {
            $cache->put(self::CLAVE_RECALCULO, array_merge($estado, [
                'estado' => 'fallo', 'terminado_at' => now()->toIso8601String(),
            ]), now()->addDay());
            throw $e;
        }

        $cache->put(self::CLAVE_RECALCULO, array_merge($estado, [
            'estado' => 'listo', 'terminado_at' => now()->toIso8601String(), 'resultado' => $resultado,
        ]), now()->addDay());

        return $resultado;
    }

    /**
     * Deja todo lo pendiente al día: valores, renglones del equipo, estados y
     * avisos de "lista". Es lo que hace el botón Recalcular, y corre solo cada
     * mañana (`comisiones:poner-al-dia`): sin eso, el 20 nadie se enteraba de
     * que había comisiones listas hasta que alguien pulsara el botón.
     *
     * @return array{actualizadas: int, notificadas: int, revaluadas: int}
     */
    public function ponerAlDia(?callable $avance = null): array
    {
        // El anticipo del mes que empieza queda anotado solo, a quien lo tenga.
        AnticiposComision::asegurarHasta(self::hoy()->format('Y-m'));

        // Primero poner al día el valor de las órdenes que cambiaron de precio
        // después de creadas; si no, se recalcula sobre cifras viejas. Va antes
        // de cargarTotales() porque esos totales salen de valor_orden.
        // Los pagos se traen de una: el valor comisionable descuenta el datáfono
        // y eso obliga a mirar con qué pagaron. Pidiéndolos orden por orden eran
        // noventa y tantas consultas —veintitrés segundos— para lo mismo. Y por
        // tandas: traerlas todas juntas a memoria crece con el historial.
        $revaluadas = 0;
        Comision::where('estado', '!=', 'pagada')->whereNotNull('orden_id')
            ->distinct()->orderBy('orden_id')->pluck('orden_id')
            ->chunk(200)
            ->each(function ($ids) use (&$revaluadas) {
                Orden::with('pagos')->whereIn('id', $ids->all())->get()
                    ->each(function ($orden) use (&$revaluadas) {
                        $revaluadas += self::sincronizarValorOrden($orden);
                    });
            });

        // Y poner al día los renglones de equipo de cada mes abierto: abrir el
        // que falte y quitar el que sobre. Recalcular es LA acción para dejar
        // el mes cuadrado, así que no puede depender de que alguien haya
        // pasado antes por la pantalla del resumen.
        Comision::where('estado', '!=', 'pagada')
            ->distinct()->pluck('mes_venta')
            ->each(fn ($m) => $this->asegurarPartesDePool($m));

        [$metas, $totalesTienda, $totalesVendedor] = $this->cargarTotales();
        // La unica que guarda: es la accion que existe para poner al dia.
        $poolsTrimestrales = $this->cargarPoolsTrimestrales($metas, $totalesTienda, true);
        $hoy          = self::hoy();
        $actualizadas = 0;
        $hechas       = 0;
        $total        = $avance ? Comision::where('estado', '!=', 'pagada')->count() : 0;

        // Ya no se avisa orden por orden: aquí no se paga por orden sino el
        // total de cada persona, y el aviso por cada comisión que quedaba
        // "lista" era ruido. Se avisa una vez, el día de pago (abajo).
        Comision::with('orden.pagos', 'tienda', 'vendedor:id,nombre')->where('estado', '!=', 'pagada')
            ->chunkById(100, function ($chunk) use ($metas, $totalesTienda, $totalesVendedor, $poolsTrimestrales, $hoy, &$actualizadas, &$hechas, $total, $avance) {
                if ($avance) $avance($hechas, $total);
                $hechas += $chunk->count();
                foreach ($chunk as $c) {
                    $enriquecida = $this->enriquecer($c, $metas, $totalesTienda, $totalesVendedor, $poolsTrimestrales, $hoy);
                    $nuevoEstado = $enriquecida['estado_calculado'];

                    $cambios = ['monto_comision' => $enriquecida['monto_comision']];

                    if ($nuevoEstado !== $c->estado) {
                        $cambios['estado'] = $nuevoEstado;
                        $actualizadas++;
                    }

                    $c->update($cambios);
                }
            });

        $aviso = $this->avisarDiaDePago($hoy);

        return [
            'actualizadas' => $actualizadas,
            'notificadas'  => $aviso['avisados'] ?? 0,
            'revaluadas'   => $revaluadas,
        ];
    }

    /**
     * El aviso del día de pago: UNO, el 20, con el total a pagar.
     *
     * Las comisiones se pagan por persona y por mes, no por orden, así que lo
     * útil es saber que hoy toca pagar y cuánto en total: cuántas personas,
     * cuánto es la comisión, cuánto se descuenta de anticipos y cuánto hay
     * que entregar. Se le manda a cada supervisor con acceso a comisiones,
     * una sola vez por mes (si la tarea no corrió el 20, sale al día
     * siguiente en que corra).
     *
     * El 20 se paga el mes anterior. Si ese mes cierra un trimestre, también
     * entra lo de las tiendas trimestrales de los otros dos meses: la
     * comisión de Jul–Sep de Pereira se paga entera el 20 de octubre.
     *
     * @return array{mes: string, personas: int, total: float, anticipos: float, entregar: float, avisados: int}|null
     */
    public function avisarDiaDePago(?Carbon $hoy = null): ?array
    {
        $hoy ??= self::hoy();
        $diaPago = min((int) ReglasComision::valor('dia_pago', $hoy->format('Y-m')), $hoy->daysInMonth);
        if ($hoy->day < $diaPago) return null;

        $mes    = $hoy->copy()->startOfMonth()
            ->subMonthsNoOverflow((int) ReglasComision::valor('meses_espera', $hoy->format('Y-m')))->format('Y-m');
        $nombre = Carbon::parse($mes . '-01')->locale('es')->isoFormat('MMMM [de] YYYY');
        // Con la fecha y no "Hoy": el aviso del 20 de octubre le saltó a alguien
        // en el celular el 26 y parecía que el día de pago era ese día.
        $diaDePago = $hoy->copy()->day($diaPago)->locale('es')->isoFormat('D [de] MMMM');
        $titulo    = "Día de pago ({$diaDePago}): bonificaciones de {$nombre}";

        // Los títulos viejos también cuentan como "ya avisado": el de septiembre
        // de 2026 salió con "Hoy se pagan…" y hasta el 2026-11-05 decían
        // "comisiones" (ahora "bonificaciones"); no hay que repetir el aviso.
        $titulos = [$titulo, "Día de pago ({$diaDePago}): comisiones de {$nombre}",
                    "Hoy se pagan las comisiones de {$nombre}"];

        // A quien paga: los supervisores y a quien se le dio pagarlas.
        $supervisores = Usuario::where('activo', true)
            ->where(fn ($q) => $q->where('rol', 'supervisor')
                ->when(\App\Support\Esquema::columna('usuarios', 'paga_comisiones'), fn ($q2) => $q2->orWhere('paga_comisiones', true)))
            ->where('acceso_comisiones', true)->get()
            ->reject(fn ($s) => \App\Models\Notificacion::where('usuario_id', $s->id)
                ->where('tipo', 'comisiones')->whereIn('titulo', $titulos)->exists());
        if ($supervisores->isEmpty()) return null;

        // Las mismas tarjetas que muestra la pantalla de Listas.
        $tarjetas = $this->resumenDelMes($mes);
        if ((int) substr($mes, 5, 2) % 3 === 0) {
            foreach (array_slice(self::mesesDeTrimestre(self::trimestreDeMes($mes)), 0, 2) as $m) {
                $tarjetas = $tarjetas->merge($this->resumenDelMes($m)
                    ->filter(fn ($t) => self::esTiendaTrimestral((int) $t['tienda_id'], $m)));
            }
        }

        $porPersona = $tarjetas->groupBy('vendedor_id')
            ->map(fn ($ts) => ['lista' => $ts->sum(fn ($t) => self::loListoDe($t)), 'debe' => (float) ($ts->first()['anticipos']['debe'] ?? 0)])
            ->filter(fn ($p) => $p['lista'] > 0);

        // Lo de meses anteriores que no se pagó a su tiempo: sin decirlo, el
        // aviso hablaba solo del mes que toca y lo viejo se quedaba olvidado.
        // Los dos primeros meses del trimestre de las tiendas trimestrales ya
        // van arriba: tocan hoy, no están atrasados.
        $delTrimestre = (int) substr($mes, 5, 2) % 3 === 0
            ? array_slice(self::mesesDeTrimestre(self::trimestreDeMes($mes)), 0, 2) : [];
        $atrasados = collect(self::mesesConAlgoListo($mes))
            ->reject(fn ($m) => $m === $mes)
            ->mapWithKeys(fn ($m) => [$m => round($this->resumenDelMes($m)
                ->reject(fn ($t) => in_array($m, $delTrimestre, true) && self::esTiendaTrimestral((int) $t['tienda_id'], $m))
                ->sum(fn ($t) => self::loListoDe($t)))])
            ->filter(fn ($v) => $v > 0);

        if ($porPersona->isEmpty() && $atrasados->isEmpty()) return null;

        $total     = round($porPersona->sum('lista'));
        $anticipos = round($porPersona->sum(fn ($p) => min($p['debe'], $p['lista'])));
        $entregar  = $total - $anticipos;
        $cop       = fn ($v) => '$' . number_format($v, 0, ',', '.');

        $mensaje = ($porPersona->isEmpty() ? 'No hay nada listo de este mes'
                : "{$porPersona->count()} persona" . ($porPersona->count() === 1 ? '' : 's')
                . " por {$cop($total)} en bonificaciones"
                . ($anticipos > 0 ? "; menos {$cop($anticipos)} de anticipos, a entregar {$cop($entregar)}" : ''))
            . ($atrasados->isNotEmpty()
                ? '. Además quedan sin pagar ' . $atrasados->map(fn ($v, $m) => $cop($v) . ' de ' . self::nombreDelMes($m))->implode(', ')
                : '')
            . '. Ábrelo en Bonificaciones → Listas.';

        foreach ($supervisores as $sup) {
            NotificacionService::crear('comisiones', $titulo, $mensaje, ['mes' => $mes], $sup->id);
        }

        return [
            'mes' => $mes, 'personas' => $porPersona->count(), 'total' => $total,
            'anticipos' => $anticipos, 'entregar' => $entregar, 'avisados' => $supervisores->count(),
        ];
    }

    /**
     * Pone al día el valor sobre el que se comisiona cuando la orden cambió de
     * precio después de creada.
     *
     * `comisiones.valor_orden` es una foto del momento en que se creó la orden.
     * Si luego se corrige un precio, se aplica un descuento o se agrega un ítem,
     * la foto queda vieja y la comisión se calcula sobre una cifra que ya no
     * existe. Pasó con la #4276: nació en $0 por un descuento mal escrito, y
     * aunque el total se corrigió a $1.750.000, la comisión seguía en cero.
     *
     * No se tocan las ya pagadas: eso ya se liquidó y se cerró.
     *
     * @return int cuántas comisiones quedaron actualizadas
     */
    public static function sincronizarValorOrden(Orden $orden): int
    {
        // Antes de leer las propias: el renglón aparte del compañero de una
        // restauración compartida lleva su propia base (la restauración entera).
        self::sincronizarRestauracionCompartida($orden);
        // Lo del compañero ya quedó cuadrado ahí (lo pagado + lo que falta):
        // si pasara también por aquí, se le abriría otra diferencia encima.
        $companero = $orden->es_compartida ? self::companeroDeRestauracion($orden) : null;

        // Los repartos llevan su propia base (el pedazo de cada uno), asi que
        // no pueden recibir el valor de la orden entera. Se pregunta también
        // por el nulo: una comision vieja puede no tener origen, y un `!=` en
        // SQL deja fuera los nulos —se quedarian sin actualizar—.
        $propias = Comision::where('orden_id', $orden->id)
            ->where(fn ($q) => $q->whereNull('origen')
                                 ->orWhereNotIn('origen', self::ORIGENES_REPARTIDOS))
            ->when($companero !== null, fn ($q) => $q->where('vendedor_id', '!=', $companero))
            ->get()
            // Por persona: en una compartida quien vendió y el covendedor
            // pueden tener partes distintas (regla compartida_parte_vendedor).
            ->map(fn ($c) => [$c, self::valorComisionable($orden, (int) $c->vendedor_id)]);

        // Con la bonificación ya pagada, la venta cuenta lo que vale hoy
        // (usuario, 2026-11-19: "es plata que ya no está" / "si sube, que se
        // pague la diferencia también"). Antes el renglón pagado se quedaba con
        // el valor de cuando se pagó: la meta y el pool seguían contando lo
        // quitado, y lo agregado no se pagaba nunca.
        //
        //  - Baja: el renglón pagado baja (el monto pagado no se toca: es lo
        //    que se pagó) y lo cobrado de más se descuenta del próximo pago
        //    (BonificacionCobradaDeMas, que necesita la foto de ANTES).
        //  - Sube: el pagado se queda y se abre un renglón aparte con la
        //    diferencia ("diferencia"), que se paga como cualquier venta. Así
        //    la meta suma lo pagado + la diferencia = lo que vale, sin contar
        //    dos veces, y en el pool a los compañeros se les abre su parte del
        //    pool que creció (crearPartesDePool).
        $porPersona = $propias->groupBy(fn ($p) => (int) $p[0]->vendedor_id);
        $baja = $porPersona->contains(fn ($filas) => $filas->contains(fn ($p) => $p[0]->estado === 'pagada')
            && $filas->first()[1] < $filas->sum(fn ($p) => (float) $p[0]->valor_orden) - 0.01);
        if ($baja) {
            \App\Services\BonificacionCobradaDeMas::alBajarElValor($orden);
        }

        $cambiadas = self::sincronizarTienda($orden);
        self::sincronizarAbonoAlmacen($orden);
        self::sincronizarRestauracionEquipo($orden);

        $poner = function (Comision $c, float $valor) use (&$cambiadas) {
            if (abs((float) $c->valor_orden - $valor) < 0.01) return;
            Comision::where('id', $c->id)->update(['valor_orden' => $valor]);
            $cambiadas++;
        };

        foreach ($porPersona as $vendedorId => $filas) {
            $valor    = (float) $filas->first()[1];
            $pagadas  = $filas->filter(fn ($p) => $p[0]->estado === 'pagada')->map(fn ($p) => $p[0]);
            $abiertas = $filas->reject(fn ($p) => $p[0]->estado === 'pagada')->map(fn ($p) => $p[0])->values();

            if ($pagadas->isEmpty()) {
                foreach ($abiertas as $c) $poner($c, $valor);
                continue;
            }

            $yaPagado = (float) $pagadas->sum(fn ($c) => (float) $c->valor_orden);
            if ($valor < $yaPagado - 0.01) {
                // Bajó por debajo de lo pagado: se recorta de lo más nuevo a lo
                // más viejo, y la diferencia que estuviera sin pagar queda en 0.
                $sobra = $yaPagado - $valor;
                foreach ($pagadas->sortByDesc('id') as $c) {
                    $quita = min($sobra, (float) $c->valor_orden);
                    $poner($c, (float) $c->valor_orden - $quita);
                    $sobra -= $quita;
                    if ($sobra <= 0.01) break;
                }
                foreach ($abiertas as $c) $poner($c, 0.0);
                continue;
            }

            $falta = round($valor - $yaPagado, 2);
            if ($abiertas->isNotEmpty()) {
                foreach ($abiertas as $i => $c) $poner($c, $i === 0 ? $falta : 0.0);
            } elseif ($falta >= 1 && ! Usuario::where('id', $vendedorId)->value('independiente')) {
                // A un independiente se le paga por su servicio sobre la
                // orden entera (ComisionIndependientes), no por renglones.
                $base = $pagadas->sortBy('id')->first();
                Comision::create([
                    'orden_id'         => $orden->id,
                    'vendedor_id'      => $vendedorId,
                    'tienda_id'        => $base->tienda_id,
                    'origen'           => $base->origen,
                    'mes_venta'        => $base->mes_venta,
                    'valor_orden'      => $falta,
                    'fecha_venta'      => $base->fecha_venta,
                    'fecha_disponible' => $base->fecha_disponible,
                    'estado'           => 'pendiente',
                ] + self::complementoDe((int) $orden->id, (int) $vendedorId));
                $cambiadas++;
            }
        }

        return $cambiadas;
    }

    /**
     * El número del renglón que sigue para esa persona en esa orden: 0 el de
     * siempre, 1, 2… las diferencias. La tabla no deja dos con el mismo.
     */
    private static function complementoDe(int $ordenId, int $vendedorId): array
    {
        if (! \App\Support\Esquema::columna('comisiones', 'complemento')) return [];

        $ultimo = Comision::where('orden_id', $ordenId)->where('vendedor_id', $vendedorId)->max('complemento');

        return ['complemento' => $ultimo === null ? 0 : (int) $ultimo + 1];
    }

    /**
     * A qué tienda se le cuenta la venta: para su meta y para su pool.
     *
     * Una venta por WhatsApp, Instagram o la página no es del mostrador donde
     * se registró, es de la persona que la cerró: cuenta para SU tienda. Se
     * nota en los reemplazos. Génesis, de Unicentro, cubre en Norte: lo que
     * venda en el mostrador de Norte es de Norte, pero lo que cierre por
     * WhatsApp esos días le empuja la meta a Unicentro, como siempre. Y
     * Manuela, de Tienda Virtual, cubriendo allá cobra lo digital por fuera
     * de la meta, con las reglas de su tienda. Antes todo se le cargaba a
     * Norte, porque la orden lleva la tienda donde se hizo.
     *
     * La orden no se toca: sigue siendo de Norte para el inventario y el
     * consecutivo. Solo cambia a quién se le cuenta.
     *
     * Quien no tiene tienda —un independiente— sigue con la de la orden. Las
     * órdenes viejas sin canal se tratan como físicas.
     *
     * "Su tienda" es la que tenía CUANDO VENDIÓ (`tienda_vendedor_id`), no la
     * de hoy: si no, al pasar a alguien de tienda sus ventas digitales viejas
     * se iban con él la próxima vez que se tocaran. Solo las órdenes sin ese
     * dato caen a la tienda de hoy.
     */
    public static function tiendaParaComision(Orden $orden): int
    {
        if (! $orden->canal || $orden->canal === 'fisica') {
            return (int) $orden->tienda_id;
        }

        $propia = $orden->tienda_vendedor_id
            ?: Usuario::where('id', $orden->vendedor_id)->value('tienda_default_id');

        return (int) ($propia ?: $orden->tienda_id);
    }

    /**
     * Mueve la comisión del vendedor a la tienda que le corresponde si la
     * orden cambió de canal —o si nació antes de que lo digital contara para
     * la tienda de la persona—. Recalcular pasa por aquí, así que con eso se
     * ponen al día las que ya existían.
     *
     * Solo la fila de la venta del vendedor: la del covendedor ya va con la
     * tienda de él, y los repartos (abono, restauración) son de la tienda
     * donde se hizo. Lo pagado no se mueve, salvo que se pida (la migración
     * que estrenó la regla lo hizo con todo el historial: el monto pagado ya
     * está congelado, solo cambia a qué tienda se le cuenta).
     */
    public static function sincronizarTienda(Orden $orden, bool $inclusoPagadas = false): int
    {
        if (! $orden->vendedor_id || ! $orden->tienda_id) return 0;

        $tienda = self::tiendaParaComision($orden);

        $movidas = 0;
        foreach (Comision::where('orden_id', $orden->id)
                     ->where('vendedor_id', $orden->vendedor_id)
                     ->where(fn ($q) => $q->whereNull('origen')->orWhere('origen', 'venta'))
                     ->when(! $inclusoPagadas, fn ($q) => $q->where('estado', '!=', 'pagada'))
                     ->get() as $c) {
            if ((int) $c->tienda_id === $tienda) continue;
            $c->update([
                'tienda_id'        => $tienda,
                'fecha_disponible' => self::calcularFechaDisponible(Carbon::parse($c->fecha_venta), $tienda),
            ]);
            $movidas++;
        }

        return $movidas;
    }

    // Llamar desde OrdenController al confirmar una orden
    public static function crearParaOrden(Orden $orden): void
    {
        if (! $orden->vendedor_id || ! $orden->tienda_id) return;

        // Una cotización o un borrador todavía no son venta: no generan comisión.
        if (in_array($orden->estado, Orden::ESTADOS_NO_COMERCIALES, true)) return;

        // En hora de Colombia, no en el reloj UTC del servidor: una venta del 31
        // después de las 7 p.m. se registraría en el mes siguiente y la comisión
        // caería en el período equivocado.
        $fechaVenta    = Carbon::parse($orden->created_at)->setTimezone(StatsController::TZ_NEGOCIO);
        $mes           = $fechaVenta->format('Y-m');
        $fechaVentaStr = $fechaVenta->toDateString();

        $esCompartida  = (bool) $orden->es_compartida;
        $covendedorId  = $orden->covendedor_id;

        $valorPrincipal = self::valorComisionable($orden);
        $tiendaVenta    = self::tiendaParaComision($orden);

        // Registro del vendedor principal
        Comision::firstOrCreate(
            ['orden_id' => $orden->id, 'vendedor_id' => $orden->vendedor_id],
            [
                'tienda_id'        => $tiendaVenta,
                'mes_venta'        => $mes,
                'valor_orden'      => $valorPrincipal,
                'fecha_venta'      => $fechaVentaStr,
                'fecha_disponible' => self::calcularFechaDisponible($fechaVenta, $tiendaVenta),
                'estado'           => 'pendiente',
            ]
        );

        self::sincronizarAbonoAlmacen($orden);
        // Va después de crear la del vendedor: el reparto la convierte en su
        // parte en vez de abrirle otra.
        self::sincronizarRestauracionEquipo($orden);

        // Restauración de un independiente compartida con otra persona: el
        // compañero lleva su propio renglón sobre la restauración entera.
        if (self::companeroDeRestauracion($orden) !== null) {
            self::sincronizarRestauracionCompartida($orden);
            return;
        }

        // Registro del co-vendedor si la venta es compartida
        if ($esCompartida && $covendedorId) self::crearFilaDelCovendedor($orden);
    }

    /**
     * El renglón de siempre del covendedor de una venta compartida (si tiene
     * tienda, o si es alguien que ayuda en ventas).
     *
     * Quien ayuda en ventas (un conductor, alguien del taller: ver
     * esAyudanteDeVentas) no tiene tienda, y antes no se le abría renglón: su
     * mitad no la cobraba nadie. Ahora su renglón va con la tienda a la que
     * cuenta la venta —solo para que salga en Listas junto a ella—, cobra su
     * 5 % directo y no le suma a esa meta (enriquecer y sinAyudantes).
     */
    private static function crearFilaDelCovendedor(Orden $orden): void
    {
        $covendedorId = $orden->covendedor_id;
        if (! $orden->es_compartida || ! $covendedorId) return;

        $covendedor = Usuario::find($covendedorId);
        if (! $covendedor) return;

        $fechaVenta = Carbon::parse($orden->created_at)->setTimezone(StatsController::TZ_NEGOCIO);
        $tienda = self::esAyudanteDeVentas((int) $covendedorId, $fechaVenta->toDateString())
            ? self::tiendaParaComision($orden)
            : (int) $covendedor->tienda_default_id;
        if (! $tienda) return;

        Comision::firstOrCreate(
            ['orden_id' => $orden->id, 'vendedor_id' => $covendedorId],
            [
                'tienda_id'        => $tienda,
                'mes_venta'        => $fechaVenta->format('Y-m'),
                'valor_orden'      => self::valorComisionable($orden, (int) $covendedorId),
                'fecha_venta'      => $fechaVenta->toDateString(),
                'fecha_disponible' => self::calcularFechaDisponible($fechaVenta, $tienda),
                'estado'           => 'pendiente',
            ]
        );
    }

    /**
     * Desde este día (hora de Bogotá) quien ayuda en ventas cobra como alguien
     * sin tienda (usuario, 2026-11-25: "solo órdenes nuevas"). Lo vendido
     * antes sigue con la cuenta de antes.
     */
    public const CORTE_AYUDANTES = '2026-11-26';

    /**
     * ¿Esta persona ayuda en ventas sin ser de ventas, en una venta de ese día?
     *
     * Es quien no es vendedor, ni supervisor, ni independiente: un conductor o
     * alguien del taller con quien se compartió la venta, o que la hizo solo
     * (con "Apto para ventas" en su ficha). Decisión del usuario (2026-11-25):
     * no tiene tienda, así que cobra su 5 % directo (÷ 1,19, con la mitad
     * pagada y el día de pago, como un vendedor sin meta) y lo suyo NO suma a
     * la meta ni al pool de ninguna tienda: si sumara, esa mitad se pagaría
     * dos veces (en el pool del equipo y a él).
     *
     * Se mira el rol de hoy, no la marca de la ficha: apagar "Apto para
     * compartir ventas" no cambia lo que ya se vendió con él.
     */
    public static function esAyudanteDeVentas(int $usuarioId, ?string $fechaVenta): bool
    {
        if (! $usuarioId || ! $fechaVenta || substr($fechaVenta, 0, 10) < self::CORTE_AYUDANTES) return false;

        self::$ayudantes ??= Usuario::query()
            ->whereNotIn('rol', Usuario::ROLES_DE_VENTA)
            ->where(fn ($q) => $q->where('independiente', false)->orWhereNull('independiente'))
            ->pluck('id')->map(fn ($v) => (int) $v)->flip()->all();

        return isset(self::$ayudantes[$usuarioId]);
    }

    /** [usuario_id => true] de quien ayuda en ventas. Ver esAyudanteDeVentas(). */
    private static ?array $ayudantes = null;

    public static function olvidarAyudantes(): void
    {
        self::$ayudantes = null;
    }

    /**
     * Saca de una suma de la meta lo que es de quien ayuda en ventas (ver
     * esAyudanteDeVentas). La consulta tiene que traer `ordenes as o` y
     * `usuarios as u` (el de la comisión). El corte se mira con la fecha de la
     * orden en UTC: es el mismo día de Bogotá que `comisiones.fecha_venta`.
     */
    private static function sinAyudantes($q): void
    {
        $corteUtc = Carbon::parse(self::CORTE_AYUDANTES, StatsController::TZ_NEGOCIO)->utc()->format('Y-m-d H:i:s');

        // Sin rol no se cuenta como ayudante (esAyudanteDeVentas tampoco lo hace).
        $q->where(fn ($w) => $w->whereIn('u.rol', Usuario::ROLES_DE_VENTA)
            ->orWhereNull('u.rol')
            ->orWhere('u.independiente', true)
            ->orWhereNull('o.created_at')
            ->orWhere('o.created_at', '<', $corteUtc));
    }

    /** Marca de las comisiones que salen del 5% que deja un independiente. */
    public const ORIGEN_ABONO = 'abono_almacen';

    /**
     * Desde este día (hora de Bogotá) una venta de independiente compartida
     * con un almacén es 50/50: el almacén ya no cobra el 5% de la venta
     * entera encima de su mitad en la meta. Ver sincronizarAbonoAlmacen.
     */
    public const CORTE_ALMACEN_50_50 = '2026-11-12';

    /**
     * Qué parte de una venta compartida con una tienda se le paga APARTE a su
     * gente (filas `abono_almacen`), fuera del pool:
     *  - 1: la venta entera. Independiente que vendió antes del corte (la
     *    regla con la que se vendió), o restauración de un independiente
     *    (siempre: caso aparte del dueño, no va 50/50).
     *  - 0: nada aparte. Venta (no restauración) y la tienda tiene meta: su
     *    mitad ya le suma a las ventas de la tienda y la paga el pool.
     *  - la mitad (almacen_fraccion_meta): restauración de alguien de tienda,
     *    o tienda sin meta.
     */
    public static function fraccionAparteDelAlmacen(int $tiendaId, string $fechaVenta, bool $esRestauracion, bool $vendioIndependiente): float
    {
        if ($vendioIndependiente && $fechaVenta < self::CORTE_ALMACEN_50_50) return 1.0;
        // Restauración de un independiente compartida: caso aparte que no va
        // 50/50 (dueño, 2026-11-12, "eso se queda así"). El independiente la
        // mete entera al bolsón y el almacén cobra su 5% de la restauración
        // entera, partido entre su gente.
        if ($vendioIndependiente && $esRestauracion) return 1.0;

        $mes     = substr($fechaVenta, 0, 7);
        // Las pruebas montan esquemas a mano, a veces sin metas: sin tabla, sin meta.
        $conMeta = \App\Support\Esquema::tabla('metas_tienda')
            && (float) (MetaTienda::vigentesEn($mes)[$tiendaId]->meta ?? 0) > 0;
        if ($conMeta && ! $esRestauracion) return 0.0;

        return ReglasComision::numero('almacen_fraccion_meta', $mes, $tiendaId);
    }

    /**
     * La parte del pool de alguien que no vendió nada ese mes.
     *
     * En una tienda con meta la comisión es de la TIENDA, no de la venta: el
     * pool se parte entre los integrantes y a cada uno le toca lo mismo. Esta
     * fila no cuelga de ninguna orden porque no hay ninguna — es justamente el
     * caso que antes se quedaba sin pagar.
     */
    public const ORIGEN_PARTE_POOL = 'parte_pool';

    /**
     * El pedazo de una restauración que le toca a cada uno de la tienda.
     *
     * Una restauración se paga al 5% del valor, sin IVA de por medio y sin
     * depender de la meta. Lo que se corrigió es de quién es ese 5%: se estaba
     * pagando entero a quien la hizo, y en una tienda es del equipo, igual que
     * el pool y que lo que deja un independiente. Si hay dos les toca 2,5% a
     * cada uno; si hay tres, el 5% partido en tres.
     *
     * Quien trabaja por su cuenta no reparte con nadie: sigue cobrando el 5%
     * completo.
     */
    public const ORIGEN_RESTAURACION_EQUIPO = 'restauracion_equipo';

    /**
     * El porcentaje propio de quien compartió una restauración con un
     * independiente (regla restauracion_compartida_persona = cinco_cada_uno).
     * Usuario, 2026-11-24: restauración de $2.000.000 de Henry compartida con
     * un vendedor sin tienda → 5% Henry, 5% Flabio (el bolsón, entero) y 5%
     * para ese vendedor, solo suyo: no se reparte con su tienda ni le suma a
     * la meta. `valor_orden` es la restauración entera (sin el datáfono).
     */
    public const ORIGEN_RESTAURACION_COMPARTIDA = 'rest_compartida';

    /** Órdenes que tienen ese renglón (id => true), por petición. Ver CachesDePeticion. */
    private static ?array $conRestCompartida = null;

    public static function olvidarRestauracionesCompartidas(): void
    {
        self::$conRestCompartida = null;
    }

    /**
     * Si esta orden es una restauración de un independiente compartida con
     * otra persona y la regla dice que va entera: no se parte por la mitad ni
     * para el bolsón ni para el compañero.
     */
    public static function restauracionCompartidaVaEntera(Orden $orden): bool
    {
        if (! $orden->es_compartida || ! $orden->covendedor_id || ! $orden->vendedor_id) return false;
        if ((int) $orden->covendedor_id === (int) $orden->vendedor_id) return false;
        // Lo barato primero: la regla, y después la base.
        if (ReglasComision::valor('restauracion_compartida_persona', self::mesDeOrden($orden)) !== 'cinco_cada_uno') return false;
        if (! Usuario::where('id', $orden->vendedor_id)->value('independiente')) return false;

        return self::esRestauracionCompleta($orden);
    }

    /**
     * El compañero que cobra su porcentaje aparte en una restauración
     * compartida (ver restauracionCompartidaVaEntera), o null. Si el compañero
     * ya cobra del bolsón (Henry la comparte con Flabio), la restauración
     * entera ya le paga por ahí: no se le abre otro renglón, para no pagarle
     * dos veces la misma restauración.
     */
    public static function companeroDeRestauracion(Orden $orden): ?int
    {
        if (! self::restauracionCompartidaVaEntera($orden)) return null;

        $companero = Usuario::find($orden->covendedor_id);
        if (! $companero) return null;
        if ($companero->independiente
            && ReglasComision::si('entra_al_bolson', self::mesDeOrden($orden), null, (int) $companero->id)) return null;

        return (int) $companero->id;
    }

    /**
     * Le arma (o le quita) al compañero su renglón propio de la restauración
     * compartida. Lo pagado no se toca. Si ya no aplica (cambió la regla, el
     * compañero o la orden), su renglón vuelve a ser el del covendedor de
     * siempre.
     */
    public static function sincronizarRestauracionCompartida(Orden $orden): void
    {
        // Corre en cada sincronización de cada orden (el recálculo pasa por
        // cientos): una orden que no es compartida ni tiene este renglón no
        // le cuesta ni una consulta.
        self::$conRestCompartida ??= Comision::where('origen', self::ORIGEN_RESTAURACION_COMPARTIDA)
            ->distinct()->pluck('orden_id')->map(fn ($id) => (int) $id)->flip()->all();
        $tiene = isset(self::$conRestCompartida[(int) $orden->id]);
        if (! $orden->es_compartida && ! $tiene) return;

        $companero = in_array($orden->estado, self::ESTADOS_SIN_VENTA, true) ? null : self::companeroDeRestauracion($orden);
        if ($companero === null && ! $tiene) return;
        self::$conRestCompartida[(int) $orden->id] = true;

        $aparte = Comision::where('orden_id', $orden->id)
            ->where('origen', self::ORIGEN_RESTAURACION_COMPARTIDA)->get();
        $quitadas = 0;
        foreach ($aparte as $c) {
            if ($c->estado === 'pagada' || (int) $c->vendedor_id === $companero) continue;
            $c->delete();
            $quitadas++;
        }

        if ($companero === null) {
            // El covendedor vuelve a su renglón de siempre (si le toca uno).
            if ($quitadas > 0) self::crearFilaDelCovendedor($orden);
            return;
        }

        $suyas   = Comision::where('orden_id', $orden->id)->where('vendedor_id', $companero)->orderBy('id')->get();
        $pagadas = $suyas->where('estado', 'pagada');
        $abiertas = $suyas->where('estado', '!=', 'pagada')->values();

        // Lo pagado se queda como se pagó. Si ya se le pagó algo (con esta
        // regla o con la de antes, la mitad), lo que falta para la
        // restauración entera va en un renglón de este mismo tipo: solo suyo
        // y sin meta, no como una venta de su tienda. Pasa al llevar la regla
        // a meses ya pagados (usuario, 2026-11-25: "todo se tiene que
        // recalcular agosto, septiembre y octubre").
        // Sin el flete: no es venta (usuario, 2026-12-04).
        $entera = round($orden->valorSinEnvio() - self::costoDatafono($orden));
        $falta  = round($entera - (float) $pagadas->sum(fn ($c) => (float) $c->valor_orden));

        if ($falta < 1) {
            $abiertas->each->delete();
            return;
        }

        $fechaVenta = Carbon::parse($orden->created_at)->setTimezone(StatsController::TZ_NEGOCIO);
        // Un vendedor o un supervisor sin tienda queda con la de la orden.
        $tienda = (int) (Usuario::where('id', $companero)->value('tienda_default_id') ?: $orden->tienda_id);
        if (! $tienda) return;

        $datos = [
            'origen'           => self::ORIGEN_RESTAURACION_COMPARTIDA,
            'tienda_id'        => $tienda,
            'mes_venta'        => $fechaVenta->format('Y-m'),
            'valor_orden'      => $falta,
            'fecha_venta'      => $fechaVenta->toDateString(),
            'fecha_disponible' => self::calcularFechaDisponible($fechaVenta, $tienda),
        ];

        $primera = $abiertas->first();
        if ($primera) {
            $primera->update($datos);
            // Un renglón abierto por persona: lo demás de ella en esta orden sobra.
            $abiertas->slice(1)->each->delete();
        } else {
            Comision::create($datos + ['orden_id' => $orden->id, 'vendedor_id' => $companero, 'estado' => 'pendiente']
                + self::complementoDe((int) $orden->id, (int) $companero));
        }
    }

    /**
     * Todas las formas de pago que puede llevar un renglón (`forma_pago` en
     * enriquecer). Listas y su Excel explican cada una en palabras
     * (decasa-app/src/utils/explicarListas.js, FORMAS_EXPLICADAS); una forma
     * nueva sin su explicación hace fallar ExplicarListasCubreTodoTest, para
     * que nadie tenga que volver a preguntar "¿y esto por qué?".
     */
    public const FORMAS_DE_PAGO = [
        'pool', self::ORIGEN_PARTE_POOL, 'sin_meta_5', 'reemplazo_ventas', 'restauracion_5',
        self::ORIGEN_RESTAURACION_EQUIPO, self::ORIGEN_ABONO, 'fuera_del_pool', 'bolson_restauraciones',
        self::ORIGEN_RESTAURACION_COMPARTIDA,
    ];

    /** Los orígenes en los que `valor_orden` es un pedazo, no la orden entera. */
    public const ORIGENES_REPARTIDOS = [self::ORIGEN_ABONO, self::ORIGEN_RESTAURACION_EQUIPO, self::ORIGEN_RESTAURACION_COMPARTIDA];

    /**
     * Le arma (o le pone al día) su fila a cada persona del almacén con el que
     * un independiente compartió la venta.
     *
     * Ese 5% es de la gente de la tienda, no de la tienda. Se divide en partes
     * iguales entre quienes trabajan ahí, y a cada uno se le guarda su pedazo
     * como `valor_orden` para que la cuenta de siempre (5% a la restauración,
     * ÷1,19 antes del 5% a la venta) le dé justo lo suyo.
     *
     * Se vuelve a llamar cuando la orden cambia: si entra o sale gente de la
     * tienda, el reparto se rehace. No toca las ya pagadas — esa plata ya salió.
     */
    public static function sincronizarAbonoAlmacen(Orden $orden): void
    {
        $existentes = Comision::where('orden_id', $orden->id)
            ->where('origen', self::ORIGEN_ABONO)->get();

        $sigueCompartida = $orden->tienda_abonada_id
            && ! in_array($orden->estado, self::ESTADOS_SIN_VENTA, true);

        if (! $sigueCompartida) {
            $existentes->where('estado', '!=', 'pagada')->each->delete();
            return;
        }

        $fechaVenta = Carbon::parse($orden->created_at)->setTimezone(StatsController::TZ_NEGOCIO);

        // Sobre cuánto cobra la gente del almacén. Antes del 50/50: el 5% de la
        // venta entera que deja el independiente, ADEMÁS de su mitad en la meta.
        $base = $orden->valorSinEnvio() - self::costoDatafono($orden);

        // 50/50 entre las dos partes (dueño, 2026-11-12: "que no se pague dos
        // veces y sea 2,5 para cada uno"). Juan vende $4 M con El Edén: $2 M
        // le suman a la meta y a las ventas de El Edén (abonadoParaMeta), con
        // las que su pool se calcula como siempre; Juan cobra su 5% sobre sus
        // $2 M (valorComisionable). Una VENTA en una tienda con meta, entonces,
        // no lleva filas aparte: la paga el pool. Una restauración no suma a
        // la meta y una tienda sin meta no tiene pool: ahí su mitad se paga
        // como una restauración o una venta sin meta, repartida entre su gente.
        //
        // Aplica a todo lo de un vendedor de tienda o supervisor (antes no
        // podían compartir) y a lo de un independiente vendido desde el corte:
        // lo de antes sigue con la regla con la que se vendió.
        $fraccion = self::fraccionAparteDelAlmacen(
            (int) $orden->tienda_abonada_id,
            $fechaVenta->toDateString(),
            self::esRestauracionCompleta($orden),
            (bool) Usuario::whereKey($orden->vendedor_id)->value('independiente'),
        );

        if ($fraccion <= 0) {
            $existentes->where('estado', '!=', 'pagada')->each->delete();
            return;
        }

        $base = round($base * $fraccion);

        // Entre quiénes: el EQUIPO de la tienda, el mismo que reparte el pool
        // y las restauraciones. Se repartía entre todos los usuarios con esa
        // tienda como fija, que es otra lista: un supervisor con sede en Norte
        // que no es del equipo entraba al reparto y se llevaba una parte que
        // no era suya. Tres repartos, una sola definición de "equipo".
        //
        // Sin equipo registrado —una tienda que no comparte, sin meta— se cae
        // a la gente de planta, que es como se hacía siempre ahí.
        $equipo = self::equipoBase((int) $orden->tienda_abonada_id, $fechaVenta->format('Y-m'));

        if (! $equipo) {
            $equipo = Usuario::where('tienda_default_id', $orden->tienda_abonada_id)
                ->where('activo', true)
                ->whereIn('rol', ['vendedor', 'supervisor'])
                ->pluck('id')->map(fn ($v) => (int) $v)->all();
        }

        // Igual que la restauración de equipo: quien ese día estaba cubriendo
        // o siendo cubierto no se reparte por planta, sino por quién de
        // verdad estaba ahí. Sin esto, alguien de vacaciones o cubierto por
        // un reemplazo se seguía llevando su parte del abono del almacén
        // aunque el pool del mes ya lo hubiera dejado en cero.
        $gente = collect(TiendaReemplazo::equipoElDia(
            (int) $orden->tienda_abonada_id, $fechaVenta->toDateString(), $equipo
        ));

        if ($gente->isEmpty()) return;

        // Su pedazo del valor de la orden, ya sin lo que se llevó el datáfono.
        // El 5% se lo saca enriquecer() con la misma regla que a todo lo demás,
        // así que basta con darle la base.
        $porCabeza = round($base / $gente->count());

        // Al que ya no está en la tienda se le quita, salvo que ya se le pagara.
        $existentes->whereNotIn('vendedor_id', $gente->all())
            ->where('estado', '!=', 'pagada')->each->delete();

        foreach ($gente as $vendedorId) {
            $fila = $existentes->firstWhere('vendedor_id', $vendedorId);

            if ($fila?->estado === 'pagada') continue;

            Comision::updateOrCreate(
                ['orden_id' => $orden->id, 'vendedor_id' => $vendedorId],
                [
                    'origen'           => self::ORIGEN_ABONO,
                    'tienda_id'        => $orden->tienda_abonada_id,
                    'mes_venta'        => $fechaVenta->format('Y-m'),
                    'valor_orden'      => $porCabeza,
                    'fecha_venta'      => $fechaVenta->toDateString(),
                    'fecha_disponible' => self::calcularFechaDisponible($fechaVenta, $orden->tienda_abonada_id),
                    'estado'           => $fila->estado ?? 'pendiente',
                ]
            );
        }
    }

    /**
     * Le arma (o le pone al día) su fila a cada uno del equipo cuando la
     * restauración la hizo alguien de una tienda.
     *
     * Mismo mecanismo que el reparto del almacén: a cada uno se le guarda su
     * pedazo como `valor_orden` y la cuenta de siempre —5% a la restauración,
     * sin quitarle IVA— le saca lo suyo. Dos personas, 2,5% cada una.
     *
     * La fila de quien la hizo no se duplica: se convierte en su parte del
     * reparto. Si la orden deja de ser restauración, o el equipo se queda en
     * uno, el camino de vuelta le devuelve el 5% entero.
     */
    public static function sincronizarRestauracionEquipo(Orden $orden): void
    {
        $existentes = Comision::where('orden_id', $orden->id)
            ->where('origen', self::ORIGEN_RESTAURACION_EQUIPO)->get();

        // Lo que ya se pagó no se vuelve a repartir: alguien cobró el 5%
        // entero y quitárselo ahora sería cobrarle plata que ya recibió.
        $yaPagada = Comision::where('orden_id', $orden->id)
            ->where('vendedor_id', $orden->vendedor_id)
            ->where('estado', 'pagada')->exists();

        if ($yaPagada) return;

        $equipo = self::equipoQueReparteRestauracion($orden);

        if (! $equipo) {
            // Ya no aplica —cambió de tipo, se canceló o el equipo se quedó en
            // uno—: lo repartido vuelve a ser de quien la hizo.
            $valor = self::valorComisionable($orden);
            foreach ($existentes->where('estado', '!=', 'pagada') as $c) {
                if ((int) $c->vendedor_id === (int) $orden->vendedor_id) {
                    $c->update(['origen' => 'venta', 'valor_orden' => $valor]);
                } else {
                    $c->delete();
                }
            }

            return;
        }

        $fechaVenta = Carbon::parse($orden->created_at)->setTimezone(StatsController::TZ_NEGOCIO);
        $porCabeza  = round(self::valorComisionable($orden) / count($equipo));

        // Partes iguales (lo de siempre) o "quien la hizo primero" (regla
        // reparto_restauracion, Fase 4): el autor se lleva su parte y el resto
        // se reparte igual entre los demás.
        $mesVenta = $fechaVenta->format('Y-m');
        $baseDe   = fn (int $vendedorId) => $porCabeza;
        if (ReglasComision::valor('reparto_restauracion', $mesVenta, (int) $orden->tienda_id) === 'autor_primero') {
            $valor      = self::valorComisionable($orden);
            $parteAutor = ReglasComision::numero('parte_autor_restauracion', $mesVenta, (int) $orden->tienda_id);
            $otros      = count($equipo) - 1;
            $baseDe     = fn (int $vendedorId) => $vendedorId === (int) $orden->vendedor_id
                ? round($valor * $parteAutor)
                : round($valor * (1 - $parteAutor) / $otros);
        }

        // Al que ya no está en la tienda se le quita, salvo que ya se le pagara.
        $existentes->whereNotIn('vendedor_id', $equipo)
            ->where('estado', '!=', 'pagada')->each->delete();

        foreach ($equipo as $vendedorId) {
            $fila = Comision::where('orden_id', $orden->id)
                ->where('vendedor_id', $vendedorId)->first();

            if ($fila?->estado === 'pagada') continue;

            Comision::updateOrCreate(
                ['orden_id' => $orden->id, 'vendedor_id' => $vendedorId],
                [
                    'origen'           => self::ORIGEN_RESTAURACION_EQUIPO,
                    'tienda_id'        => $orden->tienda_id,
                    'mes_venta'        => $fechaVenta->format('Y-m'),
                    'valor_orden'      => $baseDe((int) $vendedorId),
                    'fecha_venta'      => $fechaVenta->toDateString(),
                    'fecha_disponible' => self::calcularFechaDisponible($fechaVenta, $orden->tienda_id),
                    'estado'           => $fila->estado ?? 'pendiente',
                ]
            );
        }
    }

    /**
     * Entre quiénes se parte el 5% de esta restauración. Vacío = no se parte.
     *
     * Solo reparte quien es de la tienda ese día. Un supervisor que escogió
     * esta tienda al crear la orden, o alguien de fuera, no entra en el
     * reparto del equipo: cobra su 5%, la misma regla que en el pool. Y un
     * independiente no tiene equipo detrás, así que tampoco.
     *
     * @return array<int>
     */
    private static function equipoQueReparteRestauracion(Orden $orden): array
    {
        if (! $orden->tienda_id || ! $orden->vendedor_id) return [];
        if (in_array($orden->estado, self::ESTADOS_SIN_VENTA, true)) return [];
        if (! self::esRestauracionCompleta($orden)) return [];

        $fechaVenta = Carbon::parse($orden->created_at)->setTimezone(StatsController::TZ_NEGOCIO);
        $mes        = $fechaVenta->format('Y-m');

        // Lo dice la tienda. Donde no se comparte, la restauración es entera
        // de quien la hizo, tenga la tienda meta o no.
        if (! self::tiendaComparte((int) $orden->tienda_id)) return [];
        if (! ReglasComision::si('restauracion_se_reparte', $mes, (int) $orden->tienda_id)) return [];
        // Donde cuentan como ventas, van por el pool: no se reparten aparte.
        if (self::restauracionComoVenta((int) $orden->tienda_id, $mes)) return [];

        $equipo = TiendaReemplazo::equipoElDia(
            (int) $orden->tienda_id, $fechaVenta->toDateString(),
            self::equipoBase((int) $orden->tienda_id, $mes)
        );

        if (! in_array((int) $orden->vendedor_id, $equipo, true)) return [];

        // Solo él en la tienda: no hay con quién partir.
        return count($equipo) >= 2 ? $equipo : [];
    }

    /**
     * El equipo fijo de una tienda ese mes: los ids registrados en "Equipo
     * comisiones", arrastrados del último mes en que alguien los puso.
     *
     * Es la ÚNICA lista que define quién reparte —pool, restauraciones y lo
     * que deja un independiente salen de aquí—. Encima se aplican los
     * reemplazos del día o del mes, según lo que se esté repartiendo.
     *
     * @return array<int>
     */
    public static function equipoBase(int $tiendaId, string $mes): array
    {
        return collect(TiendaAsesor::vigentesEn($mes)[$tiendaId] ?? [])
            ->pluck('vendedor_id')->map(fn ($v) => (int) $v)->values()->all();
    }

    /**
     * Si la orden entera es restauración.
     *
     * Es la misma regla que usa el resto del módulo —todos los ítems tienen
     * que serlo—, pero preguntada por una sola orden: esto corre al guardar un
     * pago o al editar, donde no hay por qué traerse la tabla completa.
     */
    private static function esRestauracionCompleta(Orden $orden): bool
    {
        $fila = DB::table('orden_items')->where('orden_id', $orden->id)
            ->selectRaw('COUNT(*) as n, SUM(es_restauracion) as r')->first();

        return $fila && (int) $fila->n > 0 && (int) $fila->n === (int) $fila->r;
    }

    /**
     * Sobre cuánto comisiona el vendedor de esta orden.
     *
     * Se parte por la mitad cuando la venta se comparte, sea con otro vendedor
     * (`es_compartida`) o con el almacén que pasó el contacto
     * (`tienda_abonada_id`): la mitad es suya y la otra mitad del que ayudó.
     *
     * Vive en un solo lugar porque estaba en dos y se separaron: al crear la
     * comisión se partía por las dos razones, pero al sincronizarla solo por
     * `es_compartida`, así que la primera pasada de recalcular le devolvía el
     * valor entero a las compartidas con un almacén y les duplicaba la base.
     */
    public static function valorComisionable(Orden $orden, ?int $vendedorId = null): float
    {
        $mes  = self::mesDeOrden($orden);
        // El flete se cobra pero no es venta: no suma a la meta, al pool ni
        // al 5 % (usuario, 2026-12-04; ver Orden::costoEnvio).
        $base = $orden->valorSinEnvio() - self::costoDatafono($orden);

        // Con otro vendedor: a quien vendió le toca su parte (la mitad, hoy)
        // y al covendedor el resto. Se multiplica por la parte en vez de
        // dividir por 2: da exactamente lo mismo y deja cambiar la parte.
        if ($orden->es_compartida) {
            // Restauración de un independiente compartida con otra persona,
            // con la regla "entera": nadie se queda con la mitad.
            if (self::restauracionCompartidaVaEntera($orden)) return round($base);

            // La parte puede ser de la tienda a la que cuenta la venta o de
            // quien la registró (Fase 4). La tienda se averigua solo si hay
            // una regla por tienda: para una venta digital cuesta una consulta.
            $tienda = ReglasComision::hayFilas('compartida_parte_vendedor', 'tienda') ? self::tiendaParaComision($orden) : null;
            $parte  = ReglasComision::numero('compartida_parte_vendedor', $mes, $tienda, (int) $orden->vendedor_id ?: null);
            $esCovendedor = $vendedorId !== null && $orden->covendedor_id
                && $vendedorId === (int) $orden->covendedor_id && $vendedorId !== (int) $orden->vendedor_id;

            return round($base * ($esCovendedor ? 1 - $parte : $parte));
        }

        // Con el almacén que pasó el contacto: lo que no le suma al almacén
        // es de quien vendió.
        if ($orden->tienda_abonada_id) {
            return round($base * (1 - ReglasComision::numero('almacen_fraccion_meta', $mes, (int) $orden->tienda_abonada_id)));
        }

        return $base;
    }

    /** El mes 'YYYY-MM' de la venta, en hora de Colombia: el que manda en sus reglas. */
    public static function mesDeOrden(Orden $orden): string
    {
        return Carbon::parse($orden->created_at)->setTimezone(StatsController::TZ_NEGOCIO)->format('Y-m');
    }

    /**
     * Lo pagado con los medios que cobran franquicia, según la regla de
     * comisiones (la de descuentos y Finanzas es Orden::METODOS_CON_FRANQUICIA).
     */
    public static function pagadoConFranquicia(Orden $orden, string $mes): float
    {
        $metodos = (array) ReglasComision::valor('franquicia_metodos', $mes);

        // Con los pagos ya cargados no se vuelve a preguntar (igual que
        // Orden::pagadoConTarjeta): esto corre por cada orden del mes.
        if ($orden->relationLoaded('pagos')) {
            return (float) $orden->pagos->whereIn('metodo', $metodos)->sum('monto');
        }

        return (float) $orden->pagos()->whereIn('metodo', $metodos)->sum('monto');
    }

    /**
     * Lo que se queda la franquicia de la tarjeta, y sobre lo que nadie comisiona.
     *
     * De cada peso cobrado por datáfono a la empresa le entra el 94,5%: el resto
     * se lo lleva la franquicia. Comisionar sobre el total sería pagarle al
     * vendedor un 5% de plata que nunca llegó a la caja.
     *
     * Se calcula sobre lo REALMENTE pagado con tarjeta, no sobre la orden
     * entera: en un pago mixto —parte efectivo, parte datáfono— solo ese pedazo
     * tiene el costo. Y si el cliente aún no ha pagado nada con tarjeta, no se
     * descuenta nada; el día que lo haga, el cobro vuelve a sincronizar la base.
     */
    public static function costoDatafono(Orden $orden): float
    {
        $mes = self::mesDeOrden($orden);

        return round(self::pagadoConFranquicia($orden, $mes) * ReglasComision::numero('franquicia_pct', $mes));
    }

    /**
     * Ventas → pesos de pool: (ventas ÷ 1,19) × 5 %, con las reglas de esa
     * tienda y mes. Es la cuenta de siempre, `x / IVA * PORCENTAJE`, en el
     * mismo orden para que dé la misma cifra al último decimal.
     */
    private static function ventasAPool(float $ventas, int $tiendaId, string $mes): float
    {
        return ReglasComision::sinIva($ventas, false, $mes, $tiendaId) * ReglasComision::numero('pct_pool', $mes, $tiendaId);
    }

    /**
     * El pool de una tienda MENSUAL en un mes, con las reglas de ese mes.
     *
     * Sin meta cumplida, $0 (una de las tres condiciones que no cambian).
     * Con la fórmula de siempre es exactamente ventasAPool(ventas − meta);
     * por tramos, cada tramo paga su % sobre lo que cae en él; y el bono, si
     * hay, va encima (pieza 8, dueño 2026-10-27). Las trimestrales no pasan
     * por aquí: su deuda se guarda en pesos de pool y sigue la cuenta de
     * siempre (cargarPoolsTrimestrales).
     */
    public static function poolDe(float $ventas, float $meta, int $tiendaId, string $mes, float $ventasFv2 = 0.0): float
    {
        // (float): sin meta cumplida tiene que dar 0.0 como antes, no el 0 entero de array_sum.
        return (float) array_sum(array_column(self::desglosePool($ventas, $meta, $tiendaId, $mes, $ventasFv2)['lineas'], 'monto'));
    }

    /**
     * La cuenta del pool mensual renglón por renglón, para pagarlo (poolDe) y
     * para explicarlo en pantalla: un renglón por tramo que tocó (o uno solo
     * con la fórmula de siempre) y el bono. `siguiente` dice cuánto falta para
     * el próximo tramo, o null.
     *
     * @return array{formula: string, lineas: list<array{tipo: string, desde: float, hasta: ?float, base: float, pct: float, monto: float}>, siguiente: ?array{desde: float, pct: float, falta: float}}
     */
    public static function desglosePool(float $ventas, float $meta, int $tiendaId, string $mes, float $ventasFv2 = 0.0): array
    {
        $formula = ReglasComision::valor('formula_pool', $mes, $tiendaId);
        $out = ['formula' => $formula, 'lineas' => [], 'siguiente' => null];
        $cumplida = $meta > 0 && $ventas >= $meta;

        if ($formula !== 'tramos') {
            if ($cumplida) {
                $out['lineas'][] = [
                    'tipo' => 'excedente', 'desde' => 1.0, 'hasta' => null, 'base' => $ventas - $meta,
                    'pct' => ReglasComision::numero('pct_pool', $mes, $tiendaId),
                    'monto' => self::ventasAPool($ventas - $meta, $tiendaId, $mes),
                ];
            }
        } else {
            $tramos = (array) ReglasComision::valor('tramos_pool', $mes, $tiendaId);
            foreach ($tramos as $i => $t) {
                $desde = $meta * (float) $t['desde'];
                $hasta = isset($tramos[$i + 1]) ? $meta * (float) $tramos[$i + 1]['desde'] : null;
                if ($cumplida && $ventas > $desde) {
                    $base = ($hasta === null ? $ventas : min($ventas, $hasta)) - $desde;
                    $out['lineas'][] = [
                        'tipo' => 'tramo', 'desde' => (float) $t['desde'],
                        'hasta' => isset($tramos[$i + 1]) ? (float) $tramos[$i + 1]['desde'] : null,
                        'base' => $base, 'pct' => (float) $t['pct'],
                        'monto' => ReglasComision::sinIva($base, false, $mes, $tiendaId) * (float) $t['pct'],
                    ];
                } elseif ($meta > 0 && $ventas < $desde && $out['siguiente'] === null && $desde > $meta) {
                    // El primer tramo que todavía no alcanza (el de la meta lo
                    // dice ya "le falta para la meta").
                    $out['siguiente'] = ['desde' => (float) $t['desde'], 'pct' => (float) $t['pct'], 'falta' => $desde - $ventas];
                }
            }
        }

        // Las FV2 (regla iva_en_fv2) no traen IVA: el excedente se las dividió
        // por 1,19 junto con lo demás, así que aquí se les devuelve lo que se
        // les quitó. Con la fórmula de siempre es exactamente
        // (ventas normales + FV2 × 1,19 − meta) ÷ 1,19 × 5 %. La meta se mide
        // igual que siempre, con lo que vale cada venta.
        if ($cumplida && $ventasFv2 > 0 && $out['lineas']) {
            $pctFv2 = (float) end($out['lineas'])['pct'];
            $out['lineas'][] = [
                'tipo' => 'fv2', 'desde' => 1.0, 'hasta' => null, 'base' => $ventasFv2, 'pct' => $pctFv2,
                'monto' => ($ventasFv2 - ReglasComision::sinIva($ventasFv2, false, $mes, $tiendaId)) * $pctFv2,
            ];
        }

        $bono = (float) ReglasComision::valor('bono_meta', $mes, $tiendaId);
        if ($cumplida && $bono > 0) {
            $out['lineas'][] = ['tipo' => 'bono', 'desde' => 1.0, 'hasta' => null, 'base' => 0.0, 'pct' => 0.0, 'monto' => $bono];
        }

        return $out;
    }

    /** Al revés: pesos de pool (una deuda de trimestre) → ventas que hay que hacer. */
    private static function poolAVentas(float $pesos, int $tiendaId, string $mes): float
    {
        $v = ReglasComision::si('iva_en_venta', $mes, $tiendaId)
            ? $pesos * ReglasComision::numero('iva_divisor', $mes, $tiendaId)
            : $pesos;

        return $v / ReglasComision::numero('pct_pool', $mes, $tiendaId);
    }

    /** ¿Una venta ya suma a la meta? Lo que el cliente pagó contra la orden entera. */
    private static function cuentaParaMeta(float $pagado, float $valorOrden, int $tiendaId, string $mes): bool
    {
        $pct = ReglasComision::numero('meta_req_pagado_pct', $mes, $tiendaId);

        return $pct <= 0 || $pagado >= $valorOrden * $pct;
    }

    /** El mes cuyas reglas mandan en un trimestre: el último (el del cierre). */
    private static function mesDeReglasDelTrimestre(string $trimestre): string
    {
        return self::mesesDeTrimestre($trimestre)[2];
    }

    /**
     * El día de pago de lo vendido en un mes (o del trimestre que cierra ese
     * mes): el `dia_pago` de `meses_espera` meses después. Hoy, el 20 del mes
     * siguiente. Un día que no existe en ese mes (31 en febrero) cae en el último.
     */
    public static function diaDePagoDe(string $mes, ?int $tiendaId = null): Carbon
    {
        $dia    = (int) ReglasComision::valor('dia_pago', $mes, $tiendaId);
        $espera = (int) ReglasComision::valor('meses_espera', $mes, $tiendaId);

        return self::diaDelMes(Carbon::parse($mes . '-01')->addMonths($espera), $dia);
    }

    /** Ese día del mes de $fecha, sin pasarse al mes siguiente. */
    private static function diaDelMes(Carbon $fecha, int $dia): Carbon
    {
        return $fecha->copy()->day(min($dia, $fecha->daysInMonth));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────

    /** Cada cuánto se liquida el pool de una tienda (`tiendas.comision_periodicidad`). */
    public const MENSUAL    = 'mensual';
    public const TRIMESTRAL = 'trimestral';

    // El arrastre de déficit entre trimestres solo cuenta desde este trimestre en adelante
    // (no se recalculan retroactivamente trimestres anteriores ya cerrados/pagados).
    private const TRIMESTRE_BASE = '2026-Q3';

    /**
     * Si la tienda liquida el pool por trimestre (hoy Unicentro Pereira y
     * Circunvalar).
     *
     * Lo dice la tienda, guardado. Antes se reconocía por el nombre escrito
     * aquí, y renombrar la tienda la volvía mensual sin que nadie se enterara.
     */
    public static function esTiendaTrimestral(?int $tiendaId, ?string $mes = null): bool
    {
        if (! $tiendaId) return false;

        // Con fecha (regla "periodicidad", 2026-11-04): manda la regla vigente
        // en ese mes; "lo que dice la tienda" cae a la columna de siempre. La
        // regla solo empieza a inicio de trimestre, así que los tres meses de un
        // trimestre dicen siempre lo mismo. Sin filas de la regla no se pregunta.
        if ($mes !== null && ReglasComision::hayFilas('periodicidad')) {
            $regla = ReglasComision::valor('periodicidad', $mes, $tiendaId);
            if ($regla === self::MENSUAL || $regla === self::TRIMESTRAL) return $regla === self::TRIMESTRAL;
        }

        if (self::$periodicidades === null) {
            // Sin la columna (una base sin migrar) nada es trimestral: mejor
            // eso que volver a adivinar por el nombre.
            self::$periodicidades = \App\Support\Esquema::columna('tiendas', 'comision_periodicidad')
                ? DB::table('tiendas')->pluck('comision_periodicidad', 'id')->map(fn ($v) => (string) $v)->all()
                : [];
        }

        return (self::$periodicidades[$tiendaId] ?? self::MENSUAL) === self::TRIMESTRAL;
    }

    /** Se vuelve a preguntar: cambió la periodicidad de alguna tienda. */
    public static function olvidarPeriodicidades(): void
    {
        self::$periodicidades = null;
    }

    /** Se vuelve a mirar qué columnas y tablas tiene la base (para los tests). */
    public static function olvidarEsquema(): void
    {
        self::$hayBitacora    = null;
        self::$hayFormaPagada = null;
    }

    /** [tienda_id => 'mensual'|'trimestral']. Ver esTiendaTrimestral(). */
    private static ?array $periodicidades = null;

    /**
     * Ids de las tiendas que son trimestrales en algún trimestre desde
     * TRIMESTRE_BASE hasta hoy (con la regla con fecha, una tienda puede serlo
     * en unos trimestres y en otros no; cargarPoolsTrimestrales salta los que no).
     */
    private static function tiendasTrimestrales(): array
    {
        self::esTiendaTrimestral(-1); // llena el mapa
        if (! ReglasComision::hayFilas('periodicidad')) {
            return array_keys(array_filter(self::$periodicidades, fn ($p) => $p === self::TRIMESTRAL));
        }

        $actual = self::trimestreDeMes(Carbon::now(StatsController::TZ_NEGOCIO)->format('Y-m'));
        $ids = [];
        foreach (array_keys(self::$periodicidades) as $tid) {
            for ($q = self::TRIMESTRE_BASE; ; $q = self::trimestreSiguiente($q)) {
                if (self::esTiendaTrimestral((int) $tid, self::mesesDeTrimestre($q)[0])) { $ids[] = (int) $tid; break; }
                if ($q === $actual) break;
            }
        }

        return $ids;
    }

    private static function trimestreDeMes(string $mesVenta): string
    {
        [$anio, $mes] = explode('-', $mesVenta);
        $q = intdiv((int) $mes - 1, 3) + 1;
        return $anio . '-Q' . $q;
    }

    /** El día en que se liquida un trimestre: el día de pago después de su cierre (hoy, el 20 del mes siguiente). */
    private static function fechaLiquidacion(string $trimestre, ?int $tiendaId = null): Carbon
    {
        return self::diaDePagoDe(self::mesDeReglasDelTrimestre($trimestre), $tiendaId)->startOfDay();
    }

    private static function trimestreSiguiente(string $trimestre): string
    {
        [$anio, $q] = explode('-Q', $trimestre);
        $anio = (int) $anio; $q = (int) $q;
        return $q === 4 ? ($anio + 1) . '-Q1' : $anio . '-Q' . ($q + 1);
    }

    private static function mesesDeTrimestre(string $trimestre): array
    {
        [$anio, $q] = explode('-Q', $trimestre);
        $anio = (int) $anio; $q = (int) $q;
        $mesInicio = ($q - 1) * 3 + 1;
        return [
            sprintf('%s-%02d', $anio, $mesInicio),
            sprintf('%s-%02d', $anio, $mesInicio + 1),
            sprintf('%s-%02d', $anio, $mesInicio + 2),
        ];
    }

    /**
     * Diferencial de ventas vs meta sumado en los 3 meses del trimestre
     * (puede ser negativo). No incluye arrastre de déficit.
     */
    /**
     * Como va un trimestre que todavia no termina.
     *
     * El pool suma (ventas - meta) de los tres meses, asi que a mitad de
     * trimestre los meses que no han pasado cuentan como cero vendido contra
     * una meta entera y el resultado sale en rojo aunque se vaya bien. Aqui se
     * separan las dos cosas: lo que va acumulado de verdad, y cuanto falta por
     * vender para que el trimestre cierre en positivo.
     */
    private function avanceTrimestre(int $tiendaId, string $trimestre, $metas, $totalesTienda, float $deficitInicial = 0.0): array
    {
        $mesActual  = Carbon::now(StatsController::TZ_NEGOCIO)->format('Y-m');
        $acumulado  = 0.0;
        $metaFutura = 0.0;
        $cumplidos  = 0;
        $restantes  = 0;

        foreach (self::mesesDeTrimestre($trimestre) as $mes) {
            $key  = $tiendaId . '_' . $mes;
            $meta = isset($metas[$key]) ? (float) $metas[$key]->meta : 0;

            if ($mes <= $mesActual) {
                // Lo mismo que el pool: solo lo que ya tiene la mitad pagada.
                $ventas = $this->totalesQueCuentan()[$key] ?? 0.0;
                $acumulado += ($ventas - $meta);
                $cumplidos++;
            } else {
                $metaFutura += $meta;
                $restantes++;
            }
        }

        // La deuda que trae del trimestre anterior, en ventas: también hay que
        // cubrirla antes de comisionar. Antes "falta vender" la olvidaba.
        $deudaVentas = self::poolAVentas($deficitInicial, $tiendaId, self::mesDeReglasDelTrimestre($trimestre));

        return [
            'acumulado'       => round($acumulado),
            'deuda_que_trae'  => round($deudaVentas),
            // Saldo a hoy: lo que va del trimestre menos la deuda que traía.
            'saldo'           => round($acumulado - $deudaVentas),
            'meses_cumplidos' => $cumplidos,
            'meses_restantes' => $restantes,
            // Lo que hay que vender en lo que queda para cerrar en positivo:
            // las metas que faltan, lo que va debajo y la deuda que traía.
            'falta_vender'    => round(max(0, $metaFutura - $acumulado + $deudaVentas)),
            'en_curso'        => $restantes > 0,
        ];
    }

    /**
     * Lo vendido por tienda y mes que YA CUENTA para la meta: ventas cuyo
     * cliente pagó al menos la mitad, sin el datáfono, más lo que abonaron los
     * independientes con la mitad pagada. Lo mismo que el libro de las
     * tiendas mensuales (libroDelPool), para el pool por trimestre: una venta
     * sin la mitad pagada no ayuda a pasar la meta ni agranda el pool.
     *
     * Se calcula una vez por cálculo; cargarTotales() lo descarta.
     */
    private function totalesQueCuentan(): array
    {
        if ($this->totalesQueCuentan !== null) return $this->totalesQueCuentan;

        $filas = DB::table('comisiones as c')
            ->join('usuarios as u', 'u.id', '=', 'c.vendedor_id')
            ->join('ordenes as o', 'o.id', '=', 'c.orden_id')
            ->where('u.independiente', false)
            // Lo de quien ayuda en ventas no es de la tienda (esAyudanteDeVentas).
            ->tap(fn ($q) => self::sinAyudantes($q))
            ->whereNotIn('c.origen', [self::ORIGEN_ABONO, self::ORIGEN_RESTAURACION_COMPARTIDA])
            ->whereNotIn('o.estado', self::ESTADOS_SIN_VENTA)
            ->tap(fn ($q) => self::sinRestauraciones($q))
            ->whereRaw(self::sqlCuentaParaMeta('o', 'c.tienda_id', 'c.mes_venta'))
            ->tap(fn ($q) => Orden::sinLasFueraDelPool($q))
            ->tap(fn ($q) => $this->sinReemplazosPorVentas($q))
            ->selectRaw('c.tienda_id, c.mes_venta, SUM(c.valor_orden) as total')
            ->groupBy('c.tienda_id', 'c.mes_venta')
            ->get();

        $out = [];
        foreach ($filas as $f) {
            $out[$f->tienda_id . '_' . $f->mes_venta] = (float) $f->total;
        }
        foreach (self::abonadoPorTienda(true) as $clave => $monto) {
            $out[$clave] = ($out[$clave] ?? 0) + (float) $monto;
        }

        return $this->totalesQueCuentan = $out;
    }

    private ?array $totalesQueCuentan = null;

    /**
     * Saca de una suma de comisiones (alias `c`) las órdenes que son todas
     * restauración: no son venta de mueble y no le suman a la meta. Salvo en
     * una tienda que las cuenta como ventas (regla `restauracion_suma_meta`,
     * Fase 4): ahí se quedan. Sin esa regla puesta, la consulta es la de siempre.
     */
    private static function sinRestauraciones($q)
    {
        $sub = fn ($s) => $s->from('orden_items')->select('orden_id')
            ->groupBy('orden_id')->havingRaw('COUNT(*) = SUM(es_restauracion)');

        $comoVenta = ReglasComision::sql('restauracion_suma_meta', 'c.tienda_id', 'c.mes_venta');
        $ayudan = self::$restauracionesQueAyudan;
        if ($comoVenta === '0' && ! $ayudan) {
            return $q->whereNotIn('c.orden_id', $sub);
        }

        return $q->where(function ($w) use ($sub, $comoVenta, $ayudan) {
            $w->whereNotIn('c.orden_id', $sub);
            if ($comoVenta !== '0') $w->orWhereRaw("{$comoVenta} = 1");
            // Los meses donde las restauraciones ayudaron a llegar a la meta.
            foreach (array_keys($ayudan) as $clave) {
                [$tid, $mes] = explode('_', $clave, 2);
                $w->orWhere(fn ($x) => $x->where('c.tienda_id', (int) $tid)->where('c.mes_venta', $mes));
            }
        });
    }

    /** ¿En esa tienda y mes las restauraciones cuentan como ventas? Ver sinRestauraciones(). */
    private static function restauracionComoVenta(int $tiendaId, string $mes): bool
    {
        return ReglasComision::si('restauracion_suma_meta', $mes, $tiendaId)
            || isset(self::$restauracionesQueAyudan[$tiendaId . '_' . $mes]);
    }

    /**
     * ['tienda_mes' => true] donde las restauraciones ayudaron a llegar a la
     * meta (regla restauracion_ayuda_meta, dueño 2026-11-04): las ventas solas
     * no llegaban y con las restauraciones sí. Ese mes cuentan como ventas
     * (entran al pool con el IVA quitado y no se pagan aparte). Si las ventas
     * llegan solas, o si ni con ellas se llega, no entra aquí: van aparte, y en
     * el segundo caso esperan la meta (enriquecer).
     *
     * Lo que cuenta es lo de siempre: con la mitad pagada, sin canceladas ni
     * fuera del pool. Solo tiendas mensuales con meta.
     */
    private function restauracionesQueAyudan(array $metas): array
    {
        self::$restauracionesQueAyudan = [];
        if (! ReglasComision::hayFilas('restauracion_ayuda_meta')) return [];

        // Las ventas solas (sin restauraciones: el conjunto todavía está vacío).
        $ventas = $this->totalesQueCuentan();
        $this->totalesQueCuentan = null;

        $sub = fn ($s) => $s->from('orden_items')->select('orden_id')
            ->groupBy('orden_id')->havingRaw('COUNT(*) = SUM(es_restauracion)');
        $restauraciones = DB::table('comisiones as c')
            ->join('usuarios as u', 'u.id', '=', 'c.vendedor_id')
            ->join('ordenes as o', 'o.id', '=', 'c.orden_id')
            ->where('u.independiente', false)
            // Lo de quien ayuda en ventas no es de la tienda (esAyudanteDeVentas).
            ->tap(fn ($q) => self::sinAyudantes($q))
            ->whereNotIn('c.origen', [self::ORIGEN_ABONO, self::ORIGEN_RESTAURACION_COMPARTIDA])
            ->whereNotIn('o.estado', self::ESTADOS_SIN_VENTA)
            ->whereIn('c.orden_id', $sub)
            ->whereRaw(self::sqlCuentaParaMeta('o', 'c.tienda_id', 'c.mes_venta'))
            ->tap(fn ($q) => Orden::sinLasFueraDelPool($q))
            ->selectRaw('c.tienda_id, c.mes_venta, SUM(c.valor_orden) as total')
            ->groupBy('c.tienda_id', 'c.mes_venta')
            ->get();

        $out = [];
        foreach ($restauraciones as $f) {
            $tid = (int) $f->tienda_id;
            $mes = (string) $f->mes_venta;
            $clave = $tid . '_' . $mes;
            if (! ReglasComision::si('restauracion_ayuda_meta', $mes, $tid)) continue;
            if (ReglasComision::si('restauracion_suma_meta', $mes, $tid)) continue; // ya cuentan siempre
            if (self::esTiendaTrimestral($tid, $mes)) continue;
            $meta = isset($metas[$clave]) ? (float) $metas[$clave]->meta : 0.0;
            if ($meta <= 0) continue;
            $v = (float) ($ventas[$clave] ?? 0);
            if ($v < $meta && $v + (float) $f->total >= $meta) $out[$clave] = true;
        }

        return $out;
    }

    /** Ver restauracionesQueAyudan(). Se rehace en cada cargarTotales(). */
    private static array $restauracionesQueAyudan = [];

    /**
     * cuentaParaMeta() dentro de una consulta que suma muchas órdenes: lo que
     * el cliente pagó contra la orden entera, con la regla de cada tienda y mes.
     *
     * @param string $orden  alias de la tabla de órdenes en la consulta
     */
    public static function sqlCuentaParaMeta(string $orden, string $tiendaSql, string $mesSql): string
    {
        $pct = ReglasComision::sql('meta_req_pagado_pct', $tiendaSql, $mesSql);

        return "({$pct} <= 0 OR (SELECT COALESCE(SUM(p.monto), 0) FROM pagos p WHERE p.orden_id = {$orden}.id) >= {$orden}.valor_total * {$pct})";
    }

    private function diferencialTrimestre(int $tiendaId, string $trimestre, $metas, $totalesTienda): float
    {
        // Contra lo que ya cuenta (con la mitad pagada), no contra todo lo
        // vendido: igual que en las tiendas mensuales.
        $cuentan = $this->totalesQueCuentan();

        $diferencial = 0.0;
        foreach (self::mesesDeTrimestre($trimestre) as $mes) {
            $key    = $tiendaId . '_' . $mes;
            $meta   = isset($metas[$key]) ? (float) $metas[$key]->meta : 0;
            $ventas = $cuentan[$key] ?? 0.0;
            $diferencial += ($ventas - $meta);
        }
        return $diferencial;
    }

    /**
     * Resuelve el pool de comisión trimestral de una tienda de Pereira, encadenando
     * el déficit no cubierto de un trimestre hacia el siguiente:
     * - poolBruto  = Σ(ventas_mes − meta_mes) de los 3 meses / 1.19 × 5%
     * - poolNeto   = poolBruto − deficit arrastrado del trimestre anterior
     * - Si poolNeto >= 0: se paga poolNeto y el déficit se limpia.
     * - Si poolNeto <  0: no se paga nada este trimestre y el faltante pasa al siguiente.
     * Devuelve un mapa "tiendaId_trimestre" => [pool_bruto, pool_pagado, deficit_inicial, deficit_final]
     * para todos los trimestres entre la línea base y el trimestre actual.
     */
    /**
     * El pool de cada trimestre de Pereira y Circunvalar, encadenando el déficit.
     *
     * Un trimestre ya liquidado no se vuelve a calcular: se lee tal como quedó
     * (`cerrado_at`). Antes se recalculaba la cadena entera en cada consulta,
     * así que corregirle el precio a una orden vieja movía el déficit de un
     * trimestre ya pagado y, de rebote, lo que se debía en el siguiente.
     *
     * Tampoco guarda nada: consultar comisiones no debe escribir. Lo persiste
     * `recalcular()`, que es la acción que sí existe para eso.
     */
    private function cargarPoolsTrimestrales($metas, $totalesTienda, bool $persistir = false): array
    {
        $tiendaIds = self::tiendasTrimestrales();
        $trimestreActual = self::trimestreDeMes(Carbon::now(StatsController::TZ_NEGOCIO)->format('Y-m'));

        $guardados = DB::table('tienda_trimestres')->get()
            ->keyBy(fn ($r) => $r->tienda_id . '_' . $r->trimestre);

        // Los trimestres de los que ya se pagó algo del pool. Mientras no se
        // haya pagado nada, un trimestre que llegó a la meta sigue sumando los
        // abonos que lleguen después del 20, igual que una tienda mensual
        // (dueño, 2026-10-24: "que cuenten los abonos hasta el día que se paga
        // el trimestre"). En Unicentro Q3, Federico Márquez completó la mitad
        // el 21 de octubre y el trimestre ya se había quedado quieto el 20.
        $pagados = [];
        foreach (DB::table('comisiones')->where('estado', 'pagada')->whereIn('tienda_id', $tiendaIds ?: [0])
                     ->get(['tienda_id', 'mes_venta', 'origen', 'forma_pago_pagada']) as $p) {
            $delPool = $p->forma_pago_pagada !== null
                ? in_array($p->forma_pago_pagada, ['pool', self::ORIGEN_PARTE_POOL], true)
                : in_array($p->origen, ['venta', self::ORIGEN_PARTE_POOL], true);
            if ($delPool) $pagados[$p->tienda_id . '_' . self::trimestreDeMes($p->mes_venta)] = true;
        }

        $pools = [];

        foreach ($tiendaIds as $tiendaId) {
            $trimestre     = self::TRIMESTRE_BASE;
            $deficitPrevio = 0.0;

            while (true) {
                $clave    = $tiendaId . '_' . $trimestre;
                $guardado = $guardados[$clave] ?? null;

                // Un trimestre en que la tienda va cada mes (regla con fecha):
                // no hay pool trimestral y la deuda no pasa por encima de él.
                if (! self::esTiendaTrimestral((int) $tiendaId, self::mesesDeTrimestre($trimestre)[0])) {
                    if ($trimestre === $trimestreActual) break;
                    $deficitPrevio = 0.0;
                    $trimestre     = self::trimestreSiguiente($trimestre);
                    continue;
                }

                // Quieto si ya se pagó algo de su pool, o si llegó el 20 sin
                // alcanzar la meta: esa deuda pasa fija al siguiente y no puede
                // moverse para siempre. Si alcanzó la meta y nadie ha cobrado,
                // se sigue calculando hasta el pago.
                $quieto = $guardado && $guardado->cerrado_at
                    && (isset($pagados[$clave]) || (float) $guardado->pool_pagado <= 0);

                if ($quieto) {
                    // Ya se liquidó: rige lo que se usó para pagar.
                    $info = [
                        'pool_bruto'      => (float) $guardado->pool_bruto,
                        'pool_pagado'     => (float) $guardado->pool_pagado,
                        'deficit_inicial' => (float) $guardado->deficit_inicial,
                        'deficit_final'   => (float) $guardado->deficit_final,
                        'cerrado'         => true,
                    ];
                } else {
                    $diferencial  = $this->diferencialTrimestre((int) $tiendaId, $trimestre, $metas, $totalesTienda);
                    $poolBruto    = self::ventasAPool($diferencial, (int) $tiendaId, self::mesDeReglasDelTrimestre($trimestre));
                    // Si la tienda no arrastra la deuda (regla, Fase 4), este
                    // trimestre arranca de cero; lo que él mismo deje de deuda
                    // lo decide la regla del trimestre siguiente.
                    $deudaQueTrae = ReglasComision::si('arrastra_deuda_trimestre', self::mesDeReglasDelTrimestre($trimestre), (int) $tiendaId)
                        ? $deficitPrevio : 0.0;
                    $poolNeto     = $poolBruto - $deudaQueTrae;
                    $info = [
                        'pool_bruto'      => $poolBruto,
                        'pool_pagado'     => max(0, $poolNeto),
                        'deficit_inicial' => $deudaQueTrae,
                        'deficit_final'   => $poolNeto < 0 ? abs($poolNeto) : 0.0,
                        'cerrado'         => false,
                    ];

                    // Llegado el día de liquidar (el 20 después del cierre),
                    // el trimestre se queda como está, haya cumplido o no: lo
                    // que deja de deuda pasa fijo al siguiente. Si se cerrara
                    // solo al pagar, un trimestre que no cumplió —al que nadie
                    // le paga nada— seguiría moviéndose para siempre, y con él
                    // la deuda que arranca el siguiente.
                    // Uno ya liquidado que sigue abierto (llegó a la meta y no
                    // se ha pagado) no se vuelve a liquidar: solo se pone al día.
                    $liquidar = $persistir && ! ($guardado && $guardado->cerrado_at)
                        && self::hoy()->gte(self::fechaLiquidacion($trimestre, (int) $tiendaId));

                    if ($persistir) {
                        DB::table('tienda_trimestres')->updateOrInsert(
                            ['tienda_id' => $tiendaId, 'trimestre' => $trimestre],
                            array_merge([
                                'deficit_inicial' => $info['deficit_inicial'],
                                'pool_bruto'      => $info['pool_bruto'],
                                'pool_pagado'     => $info['pool_pagado'],
                                'deficit_final'   => $info['deficit_final'],
                                'created_at'      => now(),
                                'updated_at'      => now(),
                            ], $liquidar ? ['cerrado_at' => now()] : [])
                        );
                        if ($liquidar) {
                            $info['cerrado'] = true;
                            self::anotar('trimestre_liquidado', (int) $tiendaId, null, [
                                'trimestre' => $trimestre,
                                'pool' => round($info['pool_pagado']),
                                'deuda_que_deja_en_ventas' => round(self::poolAVentas($info['deficit_final'], (int) $tiendaId, self::mesDeReglasDelTrimestre($trimestre))),
                            ]);
                        }
                    }
                }

                $pools[$clave] = $info;

                if ($trimestre === $trimestreActual) break;
                $deficitPrevio = $info['deficit_final'];
                $trimestre     = self::trimestreSiguiente($trimestre);
            }
        }

        return $pools;
    }

    /**
     * Deja el trimestre quieto: lo que se usó para pagar es lo que rige.
     *
     * Se llama al marcar pagada una comisión de Pereira o Circunvalar. A
     * partir de ahí, tocar una orden de esos meses ya no le mueve el déficit
     * ni a ese trimestre ni al siguiente.
     */
    private function cerrarTrimestre(Comision $c, array $pools): void
    {
        if (! self::esTiendaTrimestral((int) $c->tienda_id, $c->mes_venta)) return;

        $trimestre = self::trimestreDeMes($c->mes_venta);
        $clave     = $c->tienda_id . '_' . $trimestre;
        $info      = $pools[$clave] ?? null;

        if (! $info || ! empty($info['cerrado'])) return;

        DB::table('tienda_trimestres')->updateOrInsert(
            ['tienda_id' => $c->tienda_id, 'trimestre' => $trimestre],
            [
                'deficit_inicial' => $info['deficit_inicial'],
                'pool_bruto'      => $info['pool_bruto'],
                'pool_pagado'     => $info['pool_pagado'],
                'deficit_final'   => $info['deficit_final'],
                'cerrado_at'      => now(),
                'created_at'      => now(),
                'updated_at'      => now(),
            ]
        );
    }

    /**
     * Vuelve a sacar la fecha en que se puede cobrar lo que está sin pagar,
     * para todos, una tienda o una persona. Hace falta cuando cambia el día de
     * pago o los meses de espera (ReglaComisionController), igual que al
     * cambiar la periodicidad de una tienda. Lo pagado no se toca.
     *
     * @return int cuántas cambiaron
     */
    public static function rehacerFechasDisponibles(?int $tiendaId = null, ?int $vendedorId = null): int
    {
        $cambiadas = 0;
        Comision::where('estado', '!=', 'pagada')
            ->when($tiendaId, fn ($q) => $q->where('tienda_id', $tiendaId))
            ->when($vendedorId, fn ($q) => $q->where('vendedor_id', $vendedorId))
            ->get(['id', 'tienda_id', 'fecha_venta', 'fecha_disponible'])
            ->each(function ($c) use (&$cambiadas) {
                $nueva = self::calcularFechaDisponible(Carbon::parse($c->fecha_venta), (int) $c->tienda_id);
                if (substr((string) $c->fecha_disponible, 0, 10) === $nueva) return;
                Comision::where('id', $c->id)->update(['fecha_disponible' => $nueva]);
                $cambiadas++;
            });

        return $cambiadas;
    }

    /**
     * Deja pedido un recálculo de todo (lo corre `comisiones:recalcular-pedido`
     * por fuera de la petición). Si ya hay uno pedido o corriendo, no pide otro.
     */
    public static function pedirRecalculo(string $quien): void
    {
        if (in_array(self::estadoDelRecalculo()['estado'], ['pedido', 'corriendo'], true)) return;

        \Illuminate\Support\Facades\Cache::put(self::CLAVE_RECALCULO,
            ['estado' => 'pedido', 'pedido_at' => now()->toIso8601String(), 'por' => $quien], now()->addDay());
    }

    /**
     * Fecha en que la comisión queda disponible para pago:
     * - Tiendas mensuales: día 20 del mes siguiente a la venta.
     * - Tiendas trimestrales (Pereira): día 20 del mes siguiente al cierre
     *   del trimestre calendario (mar/jun/sep/dic) en que cae la venta.
     */
    public static function calcularFechaDisponible(Carbon $fechaVenta, int $tiendaId): string
    {
        if (self::esTiendaTrimestral($tiendaId, $fechaVenta->format('Y-m'))) {
            $mesCierre = intdiv($fechaVenta->month - 1, 3) * 3 + 3; // 3, 6, 9 o 12
            return self::diaDePagoDe(sprintf('%04d-%02d', $fechaVenta->year, $mesCierre), $tiendaId)->toDateString();
        }

        return self::diaDePagoDe($fechaVenta->format('Y-m'), $tiendaId)->toDateString();
    }

    /**
     * Carga las tres tablas de lookup necesarias para el cálculo:
     * - metas       : keyed por "tienda_id_mes"
     * - totalesTienda: total de ventas de TODA la tienda por mes (pool de comisión)
     * - totalesVendedor: total de ventas por vendedor+tienda+mes (para distribución proporcional)
     */
    /**
     * Lo que los independientes le abonaron a cada tienda, por mes.
     *
     * Se cuenta la mitad de la venta, que es lo que le toca a la tienda. La
     * otra mitad ya esta en comisiones, a nombre del vendedor.
     */
    /**
     * Lo que los independientes le abonaron a cada tienda.
     *
     * Delega en el servicio para que la meta y lo que se ve en pantalla no
     * puedan volver a desacoplarse: estaban calculados por separado y la
     * pantalla descontaba las restauraciones pero la meta no.
     */
    public static function abonadoPorTienda(bool $soloConLaMitadPagada = false): array
    {
        return \App\Services\ComisionIndependientes::abonadoParaMeta($soloConLaMitadPagada);
    }

    /** [tienda_mes] => libro del pool. Se llena en libroDelPool() y se descarta en cargarTotales(). */
    private array $libros = [];

    /** Lo abonado por independientes en órdenes con la mitad pagada, cacheado por cálculo. */
    private ?array $abonadoQueCuenta = null;

    /**
     * El pool de una tienda en un mes, a nivel de TIENDA.
     *
     * El 5% del pool es del equipo y se parte igual, así que la regla del 50%
     * se mira en la tienda, no en cada persona: una venta entra a la cuenta
     * cuando su cliente ya pagó la mitad —la venda quien la venda—, con esas
     * ventas se mira la meta y se saca el pool. Antes el pool salía de todo lo
     * vendido y la parte de cada uno se soltaba según SUS clientes: Marta,
     * Paola y NN, del mismo Norte, salían con tres cifras distintas en
     * "Listas" (y NN, que no vendió, con su parte entera).
     *
     * Y lleva la cuenta de lo que ya se pagó: la parte de cada persona se
     * paga menos lo que ya se le pagó de ese pool, así que cuando un cliente
     * pendiente paga la mitad y el pool crece, sale solo la diferencia.
     *
     * Solo tiendas mensuales: las trimestrales tienen su propio cierre.
     *
     * @return array{ventas: float, pool: float, personas: array<int, array{pagado: float, portadores: array<int, float>, parte_id: ?int}>}
     */
    private function libroDelPool(int $tiendaId, string $mes, float $meta): array
    {
        $clave = $tiendaId . '_' . $mes;
        if (isset($this->libros[$clave])) return $this->libros[$clave];

        // En una tienda que cuenta las restauraciones como ventas, no se saca
        // ninguna (regla restauracion_suma_meta, Fase 4).
        $restauraciones = self::restauracionComoVenta($tiendaId, $mes) ? [] : $this->idsDeRestauracion();
        $reemplazoVentas = $this->idsDeReemplazoPorVentas();

        $filas = DB::table('comisiones as c')
            ->join('usuarios as u', 'u.id', '=', 'c.vendedor_id')
            ->leftJoin('ordenes as o', 'o.id', '=', 'c.orden_id')
            ->where('c.tienda_id', $tiendaId)
            ->where('c.mes_venta', $mes)
            ->where('u.independiente', false)
            // Lo de quien ayuda en ventas no es de la tienda (esAyudanteDeVentas).
            ->tap(fn ($q) => self::sinAyudantes($q))
            ->select('c.id', 'c.vendedor_id', 'c.orden_id', 'c.origen', 'c.estado',
                     'c.valor_orden', 'c.monto_comision',
                     'o.estado as orden_estado', 'o.valor_total as orden_valor')
            ->addSelect(\App\Support\Esquema::columna('ordenes', 'serie') ? ['o.serie as orden_serie'] : [])
            ->addSelect($this->columnaFormaPagada())
            ->addSelect(\App\Support\Esquema::columna('ordenes', 'fuera_del_pool') ? ['o.fuera_del_pool'] : [])
            ->selectSub(
                DB::table('pagos')->selectRaw('COALESCE(SUM(monto), 0)')->whereColumn('orden_id', 'c.orden_id'),
                'pagado'
            )
            ->orderBy('c.id')
            ->get();

        $ventas    = 0.0;
        $ventasFv2 = 0.0;
        $personas  = [];
        $cuentan   = [];   // las filas que arman el pool, para mostrarlas una por una

        foreach ($filas as $f) {
            $esParte     = $f->origen === self::ORIGEN_PARTE_POOL;
            // Las mismas ventas que empujan la meta (ver cargarTotales).
            $esVentaPool = $f->orden_id !== null
                && ! $esParte
                && ! in_array($f->origen, self::ORIGENES_REPARTIDOS, true)
                && ! isset($restauraciones[(int) $f->orden_id])
                && ! in_array($f->orden_estado, self::ESTADOS_SIN_VENTA, true)
                // Marcada por un supervisor: no arma el pool (Orden::sinLasFueraDelPool).
                && empty($f->fuera_del_pool)
                // Vendida por quien cubría cobrando por sus ventas: se paga aparte.
                && ! isset($reemplazoVentas[(int) $f->id]);

            $vid = (int) $f->vendedor_id;

            // Lo que ya se le pagó del pool cuenta SIEMPRE, aunque la venta ya
            // no cuente: si la orden se canceló (o pasó a ser restauración)
            // después de pagarse, esa plata igual salió. Antes la fila se
            // descartaba primero y el libro creía que no se le había pagado
            // nada: le volvía a pagar su parte entera.
            if ($f->estado === 'pagada' && $this->fuePagoDelPool($f, $esParte, $restauraciones)) {
                $personas[$vid] ??= ['pagado' => 0.0, 'portadores' => [], 'parte_id' => null];
                $personas[$vid]['pagado'] += (float) $f->monto_comision;
            }

            if (! $esParte && ! $esVentaPool) continue;

            // Contra la orden: el cliente paga la orden, no el pedazo de cada uno.
            $cuenta = $esVentaPool && self::cuentaParaMeta((float) $f->pagado, (float) $f->orden_valor, $tiendaId, $mes);
            if ($cuenta) {
                $ventas   += (float) $f->valor_orden;
                $cuentan[] = ['id' => (int) $f->id, 'orden_id' => (int) $f->orden_id, 'vendedor_id' => $vid, 'valor' => (float) $f->valor_orden];
            }
            // La FV2 suma a la meta como cualquier venta, pero en el pool no
            // se le quita el IVA (regla iva_en_fv2): se lleva aparte.
            if ($cuenta && ReglasComision::fv2SinIva($f->orden_serie ?? null, $mes, $tiendaId)) {
                $ventasFv2 += (float) $f->valor_orden;
            }

            $personas[$vid] ??= ['pagado' => 0.0, 'portadores' => [], 'parte_id' => null];

            if ($f->estado === 'pagada') {
                // Ya sumado arriba.
            } elseif ($cuenta) {
                // Lo que falta pagarle se reparte entre sus ventas que ya
                // cuentan: son las filas por las que se le paga.
                $personas[$vid]['portadores'][(int) $f->id] = (float) $f->valor_orden;
            } elseif ($esParte) {
                $personas[$vid]['parte_id'] ??= (int) $f->id;
            }
        }

        $this->abonadoQueCuenta ??= self::abonadoPorTienda(true);
        $ventas += (float) ($this->abonadoQueCuenta[$clave] ?? 0);

        $pool = self::poolDe($ventas, $meta, $tiendaId, $mes, $ventasFv2);

        return $this->libros[$clave] = ['ventas' => $ventas, 'ventas_fv2' => $ventasFv2, 'pool' => $pool, 'personas' => $personas, 'cuentan' => $cuentan];
    }

    /**
     * Parte un monto entero en pesos según unos pesos, sin que el redondeo
     * haga sobrar o faltar: lo que queda se le da a los de mayor residuo
     * (método del resto mayor).
     *
     * @param  array<int,float> $pesos  [id => peso]
     * @return array<int,float>         [id => monto]
     */
    public static function repartirSinPerder(float $total, array $pesos): array
    {
        $suma = array_sum($pesos);
        if ($suma <= 0 || ! $pesos) return array_map(fn () => 0.0, $pesos);

        $out = [];
        $resto = [];
        foreach ($pesos as $id => $p) {
            $exacto    = $total * $p / $suma;
            $out[$id]  = floor($exacto);
            $resto[$id] = $exacto - $out[$id];
        }

        $falta = (int) round($total - array_sum($out));
        arsort($resto);
        foreach (array_keys($resto) as $id) {
            if ($falta <= 0) break;
            $out[$id]++;
            $falta--;
        }

        return $out;
    }

    /**
     * ¿Esta fila pagada fue un pago del pool?
     *
     * Desde la auditoría se guarda al pagar (`forma_pago_pagada`). Para lo
     * pagado antes se deduce: un renglón de "no vendió" o una venta propia que
     * no fuera reparto ni restauración.
     */
    private function fuePagoDelPool(object $f, bool $esParte, array $restauraciones): bool
    {
        $forma = $f->forma_pago_pagada ?? null;
        if ($forma !== null) {
            return in_array($forma, ['pool', self::ORIGEN_PARTE_POOL], true);
        }

        return $esParte || ($f->orden_id !== null
            && ! in_array($f->origen, self::ORIGENES_REPARTIDOS, true)
            && ! isset($restauraciones[(int) $f->orden_id]));
    }

    /** La columna de la forma de pago congelada, si la base ya la tiene. */
    private function columnaFormaPagada(): array
    {
        self::$hayFormaPagada ??= \App\Support\Esquema::columna('comisiones', 'forma_pago_pagada');

        return self::$hayFormaPagada ? ['c.forma_pago_pagada'] : [];
    }

    private static ?bool $hayFormaPagada = null;

    /** Se llena en cargarTotales() y se descarta al empezar el siguiente cálculo. */
    private ?array $idsRestauracion = null;

    /**
     * Órdenes cuyos ítems son todos restauración.
     *
     * Se resuelve sola. Antes se pasaba a enriquecer() como parámetro y tres
     * veces se olvidó enhebrarla: dos closures se quedaron sin el `use` (500 en
     * recalcular y en pagar-listas) y marcarPagada la calculaba sin usarla, con
     * lo que una restauración se liquidaba como si fuera venta.
     *
     * No se puede memoizar por instancia ni en un `static`: Laravel guarda el
     * controlador dentro del objeto Route, que vive todo el proceso, así que
     * una restauración creada después seguiría viendo la lista vieja. Por eso
     * la caché la invalida cargarTotales(), que es justo lo que corre al
     * empezar cada cálculo.
     */
    private function idsDeRestauracion(): array
    {
        return $this->idsRestauracion ??= DB::table('orden_items')->groupBy('orden_id')
            ->havingRaw('COUNT(*) = SUM(es_restauracion)')
            ->pluck('orden_id')->map(fn ($v) => (int) $v)->flip()->all();
    }

    /** Se llena en idsDeReemplazoPorVentas() y se descarta en cargarTotales(). */
    private ?array $idsReemplazoVentas = null;

    /**
     * Las comisiones de quien vendió en una tienda los días que la cubría, en
     * una tienda donde quien reemplaza cobra un porcentaje de lo que vendió
     * (regla `reparto_reemplazo`, dueño 2026-10-29): [comision_id => true].
     *
     * Esas ventas no suman a la meta ni al pool —ella cobra aparte, y así no
     * se paga dos veces la misma venta— y se pagan con `pct_reemplazo`. Solo
     * la venta de quien cubre (no el covendedor ni los repartos), y solo lo
     * vendido entre el desde y el hasta del reemplazo. Sin esa regla puesta en
     * ninguna parte, no se pregunta nada a la base.
     */
    private function idsDeReemplazoPorVentas(): array
    {
        if ($this->idsReemplazoVentas !== null) return $this->idsReemplazoVentas;

        $movs = TiendaReemplazo::reemplazosPorSusVentas();
        if (! $movs) return $this->idsReemplazoVentas = [];

        $hoy = self::hoy()->toDateString();
        $out = [];
        DB::table('comisiones')
            ->whereNotNull('orden_id')
            ->where(fn ($q) => $q->whereNull('origen')->orWhere('origen', 'venta'))
            ->whereIn('vendedor_id', array_unique(array_column($movs, 0)))
            ->whereIn('tienda_id', array_unique(array_column($movs, 1)))
            ->get(['id', 'vendedor_id', 'tienda_id', 'mes_venta', 'fecha_venta'])
            ->each(function ($c) use ($movs, $hoy, &$out) {
                $dia = substr((string) $c->fecha_venta, 0, 10);
                foreach ($movs as [$quien, $tienda, $desde, $hasta]) {
                    if ($quien !== (int) $c->vendedor_id || $tienda !== (int) $c->tienda_id) continue;
                    if ($dia < $desde || $dia > ($hasta ?? $hoy)) continue;
                    if (ReglasComision::valor('reparto_reemplazo', (string) $c->mes_venta, $tienda) !== 'sus_ventas') continue;
                    $out[(int) $c->id] = true;
                    break;
                }
            });

        return $this->idsReemplazoVentas = $out;
    }

    /** Saca de una suma de comisiones (alias `c`) las de reemplazo por ventas. */
    private function sinReemplazosPorVentas($q)
    {
        $ids = array_keys($this->idsDeReemplazoPorVentas());

        return $ids ? $q->whereNotIn('c.id', $ids) : $q;
    }

    /**
     * ¿Esta persona cobra por fuera del pool de una tienda?
     *
     * Lo es quien no pertenece a ninguna tienda con meta ese mes: los
     * independientes, y los de Vía Jardines y Tienda Virtual, que son casi
     * todos supervisores. Ahí no hay meta, así que no hay pool que repartir y
     * cada uno cobra sobre lo suyo. Antes esto se decidía con la tienda de la
     * orden, y un supervisor que escogiera una tienda con meta se llevaba una
     * parte de un pool ajeno.
     */
    private function cobraIndividual(int $vendedorId, string $mes, ?int $tiendaId = null): bool
    {
        // Si la tienda no comparte, ahí no hay nada que repartir y da igual
        // quién sea: cada uno cobra el 5% de lo suyo. Va de primero porque es
        // la decisión de la tienda y manda sobre todo lo demás.
        if ($tiendaId && ! self::tiendaComparte($tiendaId)) {
            return true;
        }

        // Quien fue a cubrir a esta tienda cobra de SU pool mientras estuvo
        // allá: sus ventas empujan esa meta y arman ese pool, así que dejarlo
        // fuera del reparto era cobrarle el trabajo a los demás. Sin esto, un
        // reemplazo le subía el divisor al equipo y él seguía con su 5%.
        if ($tiendaId && in_array($tiendaId, TiendaReemplazo::tiendasDe($vendedorId, $mes), true)) {
            return false;
        }

        // Y si está en el equipo de esa tienda ese mes, aunque su tienda fija
        // sea otra. Es el caso de quien figura en un equipo por acuerdo viejo.
        if ($tiendaId && isset($this->equipos[$mes][$tiendaId][$vendedorId])) {
            return false;
        }

        // Por mes, y se descarta en cargarTotales() por lo mismo que la lista de
        // restauraciones: el controlador sobrevive al request.
        if (! isset($this->individuales[$mes])) {
            $conMeta = array_keys(MetaTienda::vigentesEn($mes));
            $this->individuales[$mes] = DB::table('usuarios')
                ->where(fn ($q) => $q->whereNull('tienda_default_id')
                                     ->orWhereNotIn('tienda_default_id', $conMeta ?: [0]))
                ->pluck('id')->map(fn ($v) => (int) $v)->flip()->all();
        }

        return isset($this->individuales[$mes][$vendedorId]);
    }

    /** Quién cobra por fuera del pool, por mes. Ver cobraIndividual(). */
    private array $individuales = [];

    /**
     * ¿En esta tienda la comisión es del equipo o de cada quien?
     *
     * Lo dice la tienda, no su meta. Antes se deducía de tener meta puesta, y
     * son dos cosas distintas: la meta es una cifra de ventas y compartir es
     * un acuerdo con la gente. Tienda Virtual lo dejó claro —cuatro personas
     * registradas como equipo y sin meta— y había que adivinar qué hacer con
     * una restauración de allá.
     *
     * Se pregunta una vez y se guarda: esto se consulta por cada comisión.
     */
    public static function tiendaComparte(?int $tiendaId): bool
    {
        if (! $tiendaId) return false;

        self::$comparten ??= DB::table('tiendas')
            ->pluck('comisiones_compartidas', 'id')
            ->map(fn ($v) => (bool) $v)->all();

        return self::$comparten[$tiendaId] ?? false;
    }

    /** Se vuelve a preguntar a la base: alguien movió el interruptor. */
    public static function olvidarQuienComparte(): void
    {
        self::$comparten = null;
    }

    /** [tienda_id => comparte]. Ver tiendaComparte(). */
    private static ?array $comparten = null;

    /** [mes][tienda_id][usuario_id] => true. El equipo fijo de cada tienda. */
    private array $equipos = [];

    /** [mes][tienda_id] => [usuario_id => días]. Ver TiendaReemplazo. */
    private array $pesos = [];

    /**
     * Cuánto pesa esta persona en el reparto de la tienda, y cuánto pesa el
     * equipo entero.
     *
     * Se devuelven los dos para que la comisión salga de una proporción y no
     * de una división: con reemplazos, "cuántos son" deja de ser un número
     * redondo.
     *
     * En una tienda trimestral el pool es UNO para los tres meses, así que el
     * peso de todos se suma sobre el trimestre entero: los días de julio, de
     * agosto y de septiembre juntos. Cada mes se lleva su pedazo y los tres
     * suman el pool una sola vez. Antes se dividía por los días del mes de
     * cada orden y el pool salía pagado tres veces —una por mes—; nadie lo
     * había visto porque el primer trimestre con esta regla se paga el 20
     * de octubre.
     *
     * @return array{0: float, 1: float}  [su peso, peso de todos]
     */
    private function parteDelPool(int $tiendaId, string $mes, int $vendedorId, int $divisor, bool $trimestral = false): array
    {
        $pesos = $this->pesosDe($mes, $tiendaId);
        $meses = $trimestral ? self::mesesDeTrimestre(self::trimestreDeMes($mes)) : [$mes];

        // Sin equipo registrado no hay días que repartir: se cae al divisor de
        // la meta, que es como funcionaba antes de que existieran los equipos.
        // En un trimestre son tres meses de "una parte cada uno".
        if (empty($pesos)) {
            return [1.0, (float) max(1, $divisor) * count($meses)];
        }

        $suyo  = (float) ($pesos[$vendedorId] ?? 0);
        $todos = 0.0;
        foreach ($meses as $m) {
            $todos += (float) array_sum($this->pesosDe($m, $tiendaId));
        }

        // Vendió en esta tienda sin estar en su equipo ni figurar como
        // reemplazo: no reparte pool (cobra individual), pero tampoco puede
        // salir con una división por cero.
        return [$suyo, $todos];
    }

    /**
     * [usuario_id => peso] en el reparto del pool de una tienda ese mes, cacheado.
     *
     * Por días (lo de siempre, ver TiendaReemplazo) o, si la tienda escogió
     * "partes iguales" (regla `reparto_pool`, Fase 4), 1 para cada uno de los
     * que estuvieron. Para mostrar los días de verdad, diasDe().
     */
    private function pesosDe(string $mes, int $tiendaId): array
    {
        if (! isset($this->pesos[$mes][$tiendaId])) {
            $dias = $this->diasDe($mes, $tiendaId);
            $this->pesos[$mes][$tiendaId] = ReglasComision::valor('reparto_pool', $mes, $tiendaId) === 'iguales'
                ? array_map(fn () => 1.0, $dias)
                : $dias;
        }

        return $this->pesos[$mes][$tiendaId];
    }

    /** [usuario_id => días] que estuvo cada uno en la tienda ese mes, cacheado. */
    private function diasDe(string $mes, int $tiendaId): array
    {
        if (! isset($this->dias[$mes][$tiendaId])) {
            $equipo = array_keys($this->equipoDe($mes, $tiendaId));
            $this->dias[$mes][$tiendaId] = TiendaReemplazo::pesosDelMes($tiendaId, $mes, $equipo);
        }

        return $this->dias[$mes][$tiendaId];
    }

    /** [mes][tienda_id] => [usuario_id => días]. Ver diasDe(). */
    private array $dias = [];

    /** El equipo fijo de una tienda ese mes, cacheado. */
    private function equipoDe(string $mes, int $tiendaId): array
    {
        if (! isset($this->equipos[$mes])) {
            $this->equipos[$mes] = [];
            foreach (TiendaAsesor::vigentesEn($mes) as $tid => $gente) {
                foreach ($gente as $a) {
                    $this->equipos[$mes][(int) $tid][(int) $a->vendedor_id] = true;
                }
            }
        }

        return $this->equipos[$mes][$tiendaId] ?? [];
    }

    /**
     * Lo que lleva vendido una tienda contra su meta, por mes.
     *
     * Es la MISMA cuenta que usa la pantalla de comisiones, y existe para que
     * nadie la vuelva a escribir por su lado. Las estadísticas del vendedor la
     * hacían con un `SUM(valor_orden)` pelado y contaban cuatro cosas que no
     * van: las ventas de un independiente, las restauraciones, las órdenes
     * canceladas y el 5% que un independiente le deja al almacén. A Gladys y a
     * Sebastián les inflaba la meta en $1.300.000.
     *
     * Y a la meta solo le suma lo que tiene el 50% pagado (`cuenta`), igual
     * que el pool. Antes devolvía todo lo vendido: Reportes y Estadísticas
     * decían "¡Meta alcanzada!" a una tienda que en Comisiones no tenía pool
     * (dueño, 2026-10-13: que no diga cosas distintas según la pantalla).
     * `vendido` es todo, para mostrar aparte lo que todavía no cuenta.
     *
     * @return array<string, array{cuenta: float, vendido: float}>  ['tienda_mes' => …]
     */
    public static function avanceDeMetas(): array
    {
        $c = app(self::class);
        [, $totales, ] = $c->cargarTotales();
        $cuentan = $c->totalesQueCuentan();

        $out = [];
        foreach (array_unique(array_merge(array_keys($cuentan), collect($totales)->keys()->all())) as $clave) {
            $out[$clave] = [
                'cuenta'  => (float) ($cuentan[$clave] ?? 0),
                'vendido' => (float) (isset($totales[$clave]) ? $totales[$clave]->total : 0),
            ];
        }

        return $out;
    }

    private function cargarTotales(?array $soloMeses = null): array
    {
        // Arranca un cálculo nuevo: lo de la pasada anterior ya no sirve. El
        // controlador sobrevive al request (ver idsDeRestauracion), así que
        // esto no es opcional: sin ello, una restauración o un reemplazo
        // creados después se seguirían calculando con la lista vieja.
        //
        // Por eso mismo cargarTotales() va ANTES de tocar nada en las
        // pantallas: así los cachés se llenan una vez y todo lo que viene
        // detrás los reutiliza, en vez de volver a preguntar por toda la tabla
        // de ítems y por todos los reemplazos.
        $this->idsRestauracion = null;
        $this->individuales    = [];
        $this->equipos         = [];
        $this->pesos           = [];
        $this->dias            = [];
        $this->libros          = [];
        $this->abonadoQueCuenta = null;
        $this->totalesQueCuentan = null;
        $this->idsReemplazoVentas = null;
        self::olvidarPeriodicidades();
        self::olvidarAyudantes();
        TiendaReemplazo::olvidarCache();
        TiendaAsesor::olvidarCache();

        // Los meses que hay que resolver salen de las comisiones que existen;
        // para cada uno rige la ultima meta cargada hasta ese mes.
        $meses = DB::table('comisiones')->distinct()->pluck('mes_venta')
            ->merge(DB::table('metas_tienda')->distinct()->pluck('mes'))
            ->merge([\App\Services\RangoFechas::mesActual()])
            ->unique()->values()->all();
        // Las tiendas trimestrales miran los tres meses del trimestre, que
        // pueden no tener comisiones todavia. Sin esto, un mes sin ventas
        // contaria meta 0 y el diferencial saldria inflado.
        foreach ($meses as $m) {
            foreach (self::mesesDeTrimestre(self::trimestreDeMes($m)) as $mm) $meses[] = $mm;
        }
        $meses = array_values(array_unique($meses));
        $metas = MetaTienda::mapaVigente($meses);

        // Las tiendas y meses donde las restauraciones ayudaron a llegar a la
        // meta (regla restauracion_ayuda_meta): ahí cuentan como ventas. Va
        // antes de cualquier suma, porque todas las sumas dependen de esto.
        self::$restauracionesQueAyudan = $this->restauracionesQueAyudan($metas);

        // Las ventas de un independiente NO alimentan la meta de ninguna
        // tienda por esta via: ellos cobran por su porcentaje fijo, no del pool.
        // Lo unico que le llega a una tienda es la mitad que le abonen, que se
        // suma abajo. Sin esto, un independiente cuya orden llevara el
        // tienda_id de una tienda real le sumaba dos veces.
        $totalesTienda = DB::table('comisiones as c')
            ->join('usuarios as u', 'u.id', '=', 'c.vendedor_id')
            ->join('ordenes as o', 'o.id', '=', 'c.orden_id')
            ->where('u.independiente', false)
            // Lo de quien ayuda en ventas no es de la tienda (esAyudanteDeVentas).
            ->tap(fn ($q) => self::sinAyudantes($q))
            // El 5% que deja un independiente no es una venta de la tienda:
            // paga a su gente pero no le empuja la meta ni le arma pool.
            ->whereNotIn('c.origen', [self::ORIGEN_ABONO, self::ORIGEN_RESTAURACION_COMPARTIDA])
            // Solo cuentan las ventas vivas. Una orden cancelada dejaba su
            // comision atras y su valor seguia empujando la meta de la tienda.
            ->whereNotIn('o.estado', self::ESTADOS_SIN_VENTA)
            // Una restauracion no es una venta de mueble: no le suma a la meta.
            ->tap(fn ($q) => self::sinRestauraciones($q))
            ->when($soloMeses, fn ($q) => $q->whereIn('c.mes_venta', $soloMeses))
            ->tap(fn ($q) => Orden::sinLasFueraDelPool($q))
            // Lo que vendió quien cubría cobrando por sus ventas no es de la tienda.
            ->tap(fn ($q) => $this->sinReemplazosPorVentas($q))
            ->selectRaw('c.tienda_id, c.mes_venta, SUM(c.valor_orden) as total')
            ->groupBy('c.tienda_id', 'c.mes_venta')
            ->get()
            ->keyBy(fn($r) => $r->tienda_id . '_' . $r->mes_venta);

        // Y lo que le abonaron los independientes: la mitad de cada venta que
        // se cerro con un contacto de esa tienda. No sale de comisiones porque
        // ahi la fila es del vendedor, no de la tienda que ayudo.
        foreach (self::abonadoPorTienda() as $clave => $monto) {
            if (isset($totalesTienda[$clave])) {
                $totalesTienda[$clave]->total = (float) $totalesTienda[$clave]->total + $monto;
            } else {
                [$tid, $mes] = explode('_', $clave, 2);
                $totalesTienda[$clave] = (object) [
                    'tienda_id' => (int) $tid, 'mes_venta' => $mes, 'total' => $monto,
                ];
            }
        }

        // Sobre qué se prorratea la parte del pool de cada quien. Solo entran
        // las ventas que SE PAGAN por pool: una restauración se cobra al 5%
        // aparte, así que si contara aquí se llevaría un pedazo de la parte del
        // pool que después nadie le paga. A Paola le costaba $3.443 en agosto.
        $totalesVendedor = DB::table('comisiones as c')
            ->join('ordenes as o', 'o.id', '=', 'c.orden_id')
            ->whereNotIn('o.estado', self::ESTADOS_SIN_VENTA)
            ->whereNotIn('c.origen', [self::ORIGEN_ABONO, self::ORIGEN_RESTAURACION_COMPARTIDA])
            ->tap(fn ($q) => self::sinRestauraciones($q))
            ->when($soloMeses, fn ($q) => $q->whereIn('c.mes_venta', $soloMeses))
            ->tap(fn ($q) => Orden::sinLasFueraDelPool($q))
            ->selectRaw('c.vendedor_id, c.tienda_id, c.mes_venta, SUM(c.valor_orden) as total')
            ->groupBy('c.vendedor_id', 'c.tienda_id', 'c.mes_venta')
            ->get()
            ->keyBy(fn($r) => $r->vendedor_id . '_' . $r->tienda_id . '_' . $r->mes_venta);

        return [$metas, $totalesTienda, $totalesVendedor];
    }

    private function enriquecer(Comision $c, $metas, $totalesTienda, $totalesVendedor, $poolsTrimestrales, Carbon $hoy): array
    {
        $idsRestauracion = $this->idsDeRestauracion();

        $metaKey = $c->tienda_id . '_' . $c->mes_venta;
        $meta    = isset($metas[$metaKey]) ? (float) $metas[$metaKey]->meta    : 0;
        $divisor = isset($metas[$metaKey]) ? (int)   $metas[$metaKey]->divisor_asesores : 1;

        // Lo de toda la tienda en el mes que cuenta para la meta: con el 50%
        // pagado, igual que el libro del pool. Antes era todo lo vendido, y
        // las filas que no van por el libro (restauraciones, trimestrales,
        // abonos) mostraban otra cifra que las del pool en la misma pantalla.
        $tiendaKey   = $c->tienda_id . '_' . $c->mes_venta;
        $totalTienda = (float) ($this->totalesQueCuentan()[$tiendaKey] ?? 0);

        // Total de ventas del vendedor en esa tienda ese mes (para distribución proporcional)
        $vendedorKey   = $c->vendedor_id . '_' . $c->tienda_id . '_' . $c->mes_venta;
        $totalVendedor = isset($totalesVendedor[$vendedorKey])
            ? (float) $totalesVendedor[$vendedorKey]->total
            : (float) $c->valor_orden;

        $esTrimestral   = self::esTiendaTrimestral((int) $c->tienda_id, (string) $c->mes_venta);
        $deficitInicial = 0.0;
        $deficitFinal   = 0.0;

        if ($esTrimestral) {
            $trimestre = self::trimestreDeMes($c->mes_venta);
            $infoPool  = $poolsTrimestrales[$c->tienda_id . '_' . $trimestre] ?? null;

            if ($infoPool) {
                // Trimestre dentro de la línea base: pool con arrastre de déficit.
                $comisionPool   = $infoPool['pool_pagado'];
                // Cumplida = los tres meses cubiertos Y la deuda que traía
                // pagada. Antes miraba el pool antes de la deuda: decía
                // "cumplida" con un trimestre que la deuda se comía entero.
                $metaCumplida   = $infoPool['pool_pagado'] > 0;
                $deficitInicial = $infoPool['deficit_inicial'];
                $deficitFinal   = $infoPool['deficit_final'];
            } else {
                // Trimestre anterior a la línea base: sin arrastre, se floorea en 0.
                $diferencial  = $this->diferencialTrimestre($c->tienda_id, $trimestre, $metas, $totalesTienda);
                $comisionPool = max(0, self::ventasAPool($diferencial, (int) $c->tienda_id, self::mesDeReglasDelTrimestre($trimestre)));
                $metaCumplida = $diferencial > 0;
            }
        } else {
            // La meta se compara contra el total de la tienda (no del vendedor)
            $metaCumplida = $meta > 0 && $totalTienda >= $meta;

            // Pool de comisión de la tienda = (ventas_tienda - meta) / 1.19 × 5%,
            // o por tramos y con bono si la tienda lo tiene (poolDe).
            $comisionPool = $metaCumplida ? self::poolDe((float) $totalTienda, (float) $meta, (int) $c->tienda_id, $c->mes_venta) : 0;
        }

        // Comisión de cada asesor: su parte del pool.
        //
        // Se reparte por los DÍAS que estuvo cada quien en la tienda, no en
        // partes iguales. Mientras nadie registre un reemplazo todos pesan el
        // mes entero y sale lo mismo que antes (pool / divisor); en cuanto
        // alguien va a cubrir tres días o quince, cada uno se lleva lo que le
        // corresponde por el tiempo que de verdad estuvo.
        [$parte, $partes] = $this->parteDelPool((int) $c->tienda_id, $c->mes_venta, (int) $c->vendedor_id, $divisor, $esTrimestral);
        $comisionAsesor   = $partes > 0 ? $comisionPool * ($parte / $partes) : 0;

        // Cómo se paga depende de qué se vendió y de si su tienda tiene meta:
        //
        //   restauración        -> 5% del valor. No pasa por el pool ni depende
        //                          de la meta. En una tienda ese 5% ya viene
        //                          partido entre el equipo: cada fila trae su
        //                          pedazo como `valor_orden`.
        //   venta sin meta      -> valor / 1,19 x 5%, igual que un independiente
        //   venta con meta      -> su parte del pool, prorrateada
        //
        // "Su tienda" es la de la persona, no la de la orden. Un supervisor
        // puede escoger la tienda al crear una orden, y si escogía una con meta
        // se llevaba una parte de ese pool sin pertenecer al equipo. Quien no
        // está en una tienda con meta cobra individual, caiga donde caiga la
        // orden. Al revés no: nadie pasa a cobrar por pool por dónde vendió.
        // Una tienda puede contar sus restauraciones como ventas (regla
        // restauracion_suma_meta, Fase 4): ahí van por el pool como una más.
        $esRestauracion = isset($idsRestauracion[(int) $c->orden_id])
            && ! self::restauracionComoVenta((int) $c->tienda_id, (string) $c->mes_venta);
        // El porcentaje propio del compañero de una restauración compartida con
        // un independiente: siempre restauración (nunca pool, aunque su tienda
        // cuente las restauraciones como ventas), solo suyo y sin esperar meta.
        $esRestCompartida = $c->origen === self::ORIGEN_RESTAURACION_COMPARTIDA;
        if ($esRestCompartida) $esRestauracion = true;
        $tieneMeta      = $meta > 0
            && ! $this->cobraIndividual((int) $c->vendedor_id, $c->mes_venta, (int) $c->tienda_id);

        // Quien ayuda en ventas (un conductor con quien se compartió) no tiene
        // tienda: cobra su 5 % directo y su parte no sumó a la meta (ver
        // esAyudanteDeVentas). Nunca por el pool, aunque la tienda tenga meta.
        $esAyudante = $c->origen !== self::ORIGEN_PARTE_POOL
            && self::esAyudanteDeVentas((int) $c->vendedor_id, $c->fecha_venta ? (string) $c->fecha_venta : null);
        if ($esAyudante) $tieneMeta = false;

        // Vendió en esta tienda pero no le toca parte del reparto: no está en
        // el equipo del mes ni fue a cubrir. Cobra su 5% como cualquiera de
        // fuera —nunca cero—: un equipo mal registrado no puede dejar a nadie
        // trabajando gratis.
        if ($tieneMeta && $parte <= 0 && $c->origen !== self::ORIGEN_PARTE_POOL) {
            $tieneMeta = false;
        }

        // La vendió cubriendo a alguien, en una tienda donde quien reemplaza
        // cobra un porcentaje de lo que vendió (regla reparto_reemplazo): no va
        // por el pool —esa venta ni siquiera suma a la meta— sino con su
        // porcentaje, como una venta individual.
        $esReemplazoVentas = ! $esRestauracion && isset($this->idsDeReemplazoPorVentas()[(int) $c->id]);
        if ($esReemplazoVentas) {
            $tieneMeta = false;
        }

        // Su parte del 5% que dejó un independiente al compartir con su tienda.
        // Nunca por el pool: esa venta no es del equipo, solo pasaron el
        // contacto. Se cobra el 5% de lo que le tocó, con la misma regla de
        // siempre (a la venta se le quita el IVA, a la restauración no).
        $esAbono = $c->origen === self::ORIGEN_ABONO;
        // No vendió nada, pero es del equipo: le toca su parte igual, entera.
        // No se prorratea por ventas suyas porque no tiene ninguna — ese
        // prorrateo daría cero, que es justo lo que pasaba antes.
        $esPartePool = $c->origen === self::ORIGEN_PARTE_POOL;

        // La marca es de la orden, pero el beneficio es de quien la vendió:
        // el covendedor y el almacén que ayudó cobran con la regla de siempre.
        // Y desde la regla iva_en_fv2 (usuario, 2026-11-25), toda FV2 va
        // entera para todos: quien la vendió, quien la comparte, el almacén.
        $fv2Entera = ! $esRestauracion
            && ReglasComision::fv2SinIva($c->orden?->serie, (string) $c->mes_venta, (int) $c->tienda_id);
        $sinDescontarIva = $fv2Entera || ((bool) $c->orden?->sin_descontar_iva
            && (int) $c->vendedor_id === (int) $c->orden?->vendedor_id);

        // El pool va por el libro de la tienda (ver libroDelPool): se parte
        // igual y a cada uno se le paga su parte menos lo ya pagado. Esta fila
        // lleva un pedazo de eso si es una venta suya que ya cuenta (con la
        // mitad pagada), o su parte entera si es la "parte del equipo" de
        // quien no tiene ninguna. Las demás van en cero: no son de nadie
        // todavía.
        //
        // En una tienda mensual el pool sale del libro del mes. En una
        // trimestral el pool es el del trimestre (con la deuda ya cobrada) y
        // cada mes trae su pedazo por días; el libro solo decide sobre qué
        // filas se paga ese pedazo. Antes se prorrateaba también contra ventas
        // sin la mitad pagada: si ese cliente nunca pagaba, la parte de ese
        // mes se perdía aunque la venta ni siquiera hubiera entrado al pool.
        $usaLibro = $tieneMeta && ! $esAbono && ! $esRestauracion;
        $montoLibro = 0.0;

        if ($usaLibro) {
            $libro = $this->libroDelPool((int) $c->tienda_id, $c->mes_venta, $meta);
            if (! $esTrimestral) {
                $comisionPool = $libro['pool'];
                $totalTienda  = $libro['ventas'];
            }
            // Cumplida es que haya algo que repartir: en el trimestre, después
            // de cubrir los tres meses y la deuda que traía.
            $metaCumplida   = $comisionPool > 0;
            $comisionAsesor = $partes > 0 ? $comisionPool * ($parte / $partes) : 0;

            $yo = $libro['personas'][(int) $c->vendedor_id]
                ?? ['pagado' => 0.0, 'portadores' => [], 'parte_id' => null];
            $restante  = max(0.0, $comisionAsesor - $yo['pagado']);

            if ($c->estado === 'pagada') {
                // Lo pagado es lo que se pagó: no se recalcula.
                $montoLibro = round((float) $c->monto_comision);
            } elseif (isset($yo['portadores'][$c->id])) {
                // Repartido sin perder pesos en el redondeo: las filas suman
                // exactamente lo que le falta, no ±1 por fila.
                $montoLibro = self::repartirSinPerder(round($restante), $yo['portadores'])[$c->id] ?? 0;
            } elseif ($esPartePool && empty($yo['portadores'])
                      && (int) ($yo['parte_id'] ?? 0) === (int) $c->id) {
                // Solo el renglón que el libro reconoce: si quedara uno
                // repetido, no se paga dos veces.
                $montoLibro = round($restante);
            }
        }

        // Las reglas de esta comisión: las de su mes de venta, su tienda y su persona.
        $mesC    = (string) $c->mes_venta;
        $tiendaC = (int) $c->tienda_id;
        $quienC  = (int) $c->vendedor_id;

        if ($usaLibro) {
            $montoComision = $montoLibro;
        } elseif ($esPartePool) {
            $montoComision = round($comisionAsesor);
        } elseif ($esRestCompartida) {
            $montoComision = round(ReglasComision::sinIva((float) $c->valor_orden, true, $mesC, $tiendaC)
                * ReglasComision::numero('pct_restauracion_compartida_persona', $mesC, null, $quienC));
        } elseif ($esAbono) {
            $montoComision = round(($fv2Entera ? (float) $c->valor_orden
                    : ReglasComision::sinIva((float) $c->valor_orden, $esRestauracion, $mesC, $tiendaC))
                * ReglasComision::numero('almacen_pct', $mesC, $tiendaC));
        } elseif ($esRestauracion) {
            $montoComision = round(ReglasComision::sinIva((float) $c->valor_orden, true, $mesC, $tiendaC)
                * ReglasComision::numero('pct_restauracion', $mesC, $tiendaC, $quienC));
        } elseif ($esReemplazoVentas) {
            $montoComision = round(($sinDescontarIva ? (float) $c->valor_orden
                    : ReglasComision::sinIva((float) $c->valor_orden, false, $mesC, $tiendaC))
                * ReglasComision::numero('pct_reemplazo', $mesC, $tiendaC, $quienC));
        } elseif (! $tieneMeta) {
            // Una FV2 marcada "no se resta el IVA" se comisiona entera. Solo
            // aquí, en el 5% directo de quien la vendió: en el pool la venta
            // se funde con las del resto de la tienda y no tiene cuenta propia.
            $montoComision = round(($sinDescontarIva ? (float) $c->valor_orden
                    : ReglasComision::sinIva((float) $c->valor_orden, false, $mesC, $tiendaC))
                * ReglasComision::numero('pct_individual', $mesC, $tiendaC, $quienC));
        } else {
            // La comisión de esta orden es proporcional a su valor dentro del total del vendedor
            $montoComision = ($totalVendedor > 0 && $comisionAsesor > 0)
                ? round($comisionAsesor * ((float) $c->valor_orden / $totalVendedor))
                : 0;
        }

        // Lo pagado es lo que se pagó, venga por el camino que venga. Antes
        // solo el pool mensual lo respetaba: en lo demás (trimestral, 5%
        // directo, restauraciones) la pantalla, el Excel y el asistente
        // mostraban como "pagado" una cifra recalculada con la regla de hoy.
        if ($c->estado === 'pagada' && $c->monto_comision !== null) {
            $montoComision = round((float) $c->monto_comision);
        }

        // Orden marcada "fuera del pool" por un supervisor: no paga comisión a
        // nadie (ni a quien la vendió, ni al reparto del equipo, ni al almacén
        // que ayudó). Lo ya pagado se queda como estaba.
        $fueraDelPool = (bool) $c->orden?->fuera_del_pool;
        if ($fueraDelPool && $c->estado !== 'pagada') {
            $montoComision = 0;
        }

        // Una venta cancelada no se comisiona. Al cancelar se borran sus
        // comisiones sin pagar, pero si alguna quedó (una orden cancelada por
        // otro camino, o de antes de que todos pasaran por CancelacionDeOrden)
        // no puede salir lista para pagar: en el 5 % directo, las
        // restauraciones o la parte del almacén se pagaba igual (revisión del
        // 2026-11-17). Lo ya pagado se queda como estaba.
        $ordenSinVenta = $c->orden && $c->estado !== 'pagada'
            && in_array($c->orden->estado, self::ESTADOS_SIN_VENTA, true);
        if ($ordenSinVenta) {
            $montoComision = 0;
        }

        $pagado    = $c->orden?->pagos?->sum('monto') ?? 0;
        $valorOrdenEntera = (float) ($c->orden?->valor_total ?? $c->valor_orden);
        // Cuánto de esta orden entró por datáfono. Sale de los pagos que ya
        // vienen cargados, no de una consulta nueva: en el resumen serían
        // decenas de consultas para pintar una línea.
        $pagadoTarjeta = (float) ($c->orden?->pagos?->whereIn('metodo', (array) ReglasComision::valor('franquicia_metodos', $mesC))->sum('monto') ?? 0);
        // El 50% cobrado es un requisito de la ORDEN: hasta que el cliente no
        // ha abonado la mitad, esa venta no paga comisión. Una parte de pool no
        // tiene orden detrás —sale de lo que vendió el equipo, que ya cumplió
        // ese filtro cada una por su lado—, así que no le aplica.
        //
        // Y se mide contra la orden, no contra el renglón: en un reparto el
        // `valor_orden` es el pedazo de cada uno, así que comparar el abono
        // del cliente con un tercio del valor daba por cumplida la mitad
        // cuando apenas llevaba pagado el 17%.
        $baseReq50 = in_array($c->origen, self::ORIGENES_REPARTIDOS, true)
            ? (float) ($c->orden?->valor_total ?? $c->valor_orden)
            : (float) $c->valor_orden;
        // En el pool por libro se mide contra la orden entera, igual que en el
        // libro: es la misma venta la que entra o no a la cuenta de la tienda.
        if ($usaLibro && ! $esPartePool) {
            $baseReq50 = (float) ($c->orden?->valor_total ?? $c->valor_orden);
        }
        // La restauración también espera la mitad (dueño, 2026-10-23: "si deben
        // tener el 50 % pagado las restauraciones"). Antes se pagaba con solo
        // llegar la fecha, y en Norte la R-1099 salía lista con el 37 % pagado
        // cuando la tienda la dejaba por fuera. Sigue sin empujar la meta ni
        // entrar al pool: solo cambia cuándo se puede cobrar.
        $exigePago = ! $esRestauracion || ReglasComision::si('req_pagado_restauracion', $mesC, $tiendaC);
        $req50     = $esPartePool || ! $exigePago
            || $pagado >= ($baseReq50 * ReglasComision::numero('req_pagado_pct', $mesC, $tiendaC));
        $reqVencio = $hoy->gte(Carbon::parse($c->fecha_disponible));

        // En tiendas trimestrales el déficit ya quedó neteado en $comisionPool
        // (puede resultar en $0 sin que eso deba dejar la orden pendiente para siempre).
        $estadoCalculado = 'pendiente';
        if ($c->estado === 'pagada') {
            $estadoCalculado = 'pagada';
        } elseif ($ordenSinVenta) {
            // Cancelada: no se paga, se queda pendiente en $0.
        } elseif ($usaLibro) {
            // Por libro, la parte del equipo también espera a la meta: sin
            // pool no hay nada que soltarle a nadie.
            if ($req50 && $reqVencio && $metaCumplida) $estadoCalculado = 'lista';
        } elseif ($esRestauracion && ! $esRestCompartida && ! $esAyudante && $meta > 0 && ! $metaCumplida
            && (ReglasComision::si('restauracion_espera_meta', $mesC, $tiendaC)
                // Con "ayudan a llegar": si ni con ellas se llegó, no se paga nada.
                || (ReglasComision::si('restauracion_ayuda_meta', $mesC, $tiendaC) && ! $esTrimestral))) {
            // Regla "las restauraciones esperan la meta" (apagada por defecto,
            // 2026-11-04): en esa tienda una restauración solo se paga si la
            // tienda llegó a la meta de su mes (o de su trimestre).
        } elseif ($req50 && $reqVencio && ($esAbono || $esPartePool || $esRestauracion || ! $tieneMeta || $esTrimestral || $metaCumplida)) {
            $estadoCalculado = 'lista';
        }

        $fechaDisp     = Carbon::parse($c->fecha_disponible);
        $diasRestantes = $hoy->diffInDays($fechaDisp, false);
        $atrasada      = $estadoCalculado === 'lista' && $diasRestantes < 0;

        return array_merge($c->toArray(), [
            'monto_comision'   => $montoComision,
            'total_tienda_mes' => $totalTienda,
            // De eso, las FV2 que entran al pool sin quitarles el IVA.
            'ventas_fv2_tienda_mes' => ($usaLibro && ! $esTrimestral) ? (float) ($libro['ventas_fv2'] ?? 0) : 0.0,
            'total_vendedor_mes' => $totalVendedor,
            'meta_tienda'      => $meta,
            'divisor_asesores' => $divisor,
            // Cuánto pesa en el reparto y cuánto pesa todo el equipo (en
            // días; en trimestral, los del trimestre). Es la fracción real
            // del pool que se lleva: con reemplazos "÷ N asesores" ya no
            // describe la cuenta.
            'parte_dias'       => (int) round($parte),
            'partes_dias'      => (int) round($partes),
            'comision_pool'    => round($comisionPool),
            'comision_asesor'  => round($comisionAsesor),
            'meta_cumplida'    => $metaCumplida,
            'req_50_pct'       => $req50,
            'req_mes_vencido'  => $reqVencio,
            'periodicidad'     => $esTrimestral ? 'trimestral' : 'mensual',
            'es_restauracion'  => $esRestauracion,
            // Una forma nueva va también en self::FORMAS_DE_PAGO (y su explicación en Listas).
            'forma_pago'       => $c->origen === ComisionIndependientes::ORIGEN_BOLSON ? 'bolson_restauraciones'
                                  : ($c->estado === 'pagada' && $c->forma_pago_pagada ? $c->forma_pago_pagada
                                  : ($fueraDelPool ? 'fuera_del_pool'
                                  : ($esPartePool ? self::ORIGEN_PARTE_POOL
                                  : ($esRestCompartida ? self::ORIGEN_RESTAURACION_COMPARTIDA
                                  : ($esAbono ? self::ORIGEN_ABONO
                                  : ($esRestauracion
                                        ? ($c->origen === self::ORIGEN_RESTAURACION_EQUIPO
                                            ? self::ORIGEN_RESTAURACION_EQUIPO
                                            : 'restauracion_5')
                                  : ($esReemplazoVentas ? 'reemplazo_ventas'
                                  : (! $tieneMeta ? 'sin_meta_5' : 'pool')))))))),
            'fuera_del_pool'   => $fueraDelPool,
            // Ayuda en ventas sin ser de ventas: cobra su 5 % y no suma a la meta (Listas lo explica).
            'ayuda_en_ventas'  => $esAyudante,
            'abono_de_almacen' => $esAbono,
            'trimestre'        => $esTrimestral ? self::trimestreDeMes($c->mes_venta) : null,
            'avance_trimestre' => $esTrimestral
                ? $this->avanceTrimestre($c->tienda_id, self::trimestreDeMes($c->mes_venta), $metas, $totalesTienda, (float) ($poolsTrimestrales[$c->tienda_id . '_' . self::trimestreDeMes($c->mes_venta)]['deficit_inicial'] ?? 0))
                : null,
            'deficit_inicial'  => round($deficitInicial),
            'deficit_final'    => round($deficitFinal),
            // Contra la ORDEN entera: en una venta compartida o un reparto la fila
            // lleva solo su pedazo, y comparar con él daba 200%.
            'pct_pagado'       => $valorOrdenEntera > 0 ? round($pagado / $valorOrdenEntera * 100) : 0,
            // En pesos, para decir cuánto le falta cobrar a una orden para que
            // cuente (Excel "Cómo va el mes"): el % solo no lo dice.
            'pagado_orden'       => round((float) $pagado),
            'valor_orden_entera' => round($valorOrdenEntera),
            // Para poder rehacer la cuenta a mano: lo que entró por datáfono y
            // lo que se llevó la franquicia, que es plata que nunca llegó a la
            // caja y sobre la que nadie comisiona.
            'pagado_tarjeta'   => round($pagadoTarjeta),
            'costo_datafono'   => round($pagadoTarjeta * ReglasComision::numero('franquicia_pct', $mesC)),
            'atrasada'         => $atrasada,
            'dias_restantes'   => (int) $diasRestantes,
            'estado_calculado' => $estadoCalculado,
            'vendedor_nombre'  => $c->vendedor?->nombre,
            'tienda_nombre'    => $c->tienda?->nombre,
            'orden_numero'     => $c->orden?->numero_orden,
            // Referencia visible: "#4261" o "FV2-3" en las órdenes con descuento
            // especial, que no tienen numero_orden.
            'orden_referencia' => $c->orden?->referencia,
            'es_descuento_especial' => (bool) $c->orden?->es_descuento_especial,
            // Si de verdad se le dejó el IVA: solo pasa en el 5% directo.
            'sin_descontar_iva' => $sinDescontarIva && ! $esRestauracion && (! $esAbono || $fv2Entera)
                                   && ! $esPartePool && ! $tieneMeta,
            // Una FV2 que entra entera al pool (la cuenta está en libroDelPool).
            'fv2_entera_en_pool' => $fv2Entera && $usaLibro,
            // Solo si vino cargado: en pantalla no hace falta, en el Excel sí.
            'cliente_nombre'   => $c->orden?->relationLoaded('cliente') ? $c->orden->cliente?->nombre : null,
            'cliente_cedula'   => $c->orden?->relationLoaded('cliente') ? ($c->orden->cliente?->cedula ?? null) : null,
            'canal'            => $c->orden?->canal,
            // De qué es la orden, con la misma regla que Estadísticas
            // (Orden::sqlTipo): FV2 por su serie; restauración si toda la
            // orden lo es o va en la serie R; lo demás, venta normal.
            'tipo_orden'       => ! $c->orden_id ? null
                                  : ($c->orden?->serie === Orden::SERIE_FV2 ? 'fv2'
                                  : ($esRestauracion || $c->orden?->serie === Orden::SERIE_RESTAURACION
                                        ? 'restauracion' : 'venta')),
        ]);
    }

    /**
     * GET /api/comisiones/independientes?mes=YYYY-MM
     *
     * Los independientes no van por meta ni por pool: cobran un porcentaje
     * fijo de todo lo que venden entre ellos. Se calcula aparte por eso.
     */
    public function independientes(Request $request)
    {
        // El mismo permiso que el resto de comisiones. Tenía un portillo para
        // cualquier supervisor, y cinco de ellos veían lo que ganan Flabio y
        // Henry sin tener el acceso: es plata de un compañero.
        if (! $request->user()->acceso_comisiones) {
            return response()->json(['error' => 'Sin acceso'], 403);
        }

        $mes = self::mesPedido($request);
        if ($mes === null) return response()->json(['message' => 'Mes inválido (YYYY-MM).'], 422);

        return response()->json(\App\Services\ComisionIndependientes::delMes($mes));
    }
}
