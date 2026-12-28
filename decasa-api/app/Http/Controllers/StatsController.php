<?php

namespace App\Http\Controllers;

use App\Models\Orden;
use App\Services\RangoFechas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class StatsController extends Controller
{
    // ─── Helper: parsear período ──────────────────────────────────────────────

    /**
     * La app guarda los timestamps en UTC, pero el negocio vive en Colombia
     * (UTC−5). Sin esto, todo lo vendido después de las 7 de la noche caía en
     * el día siguiente, el reporte de "Hoy" se vaciaba a esa hora, y una venta
     * del 31 a las 8 p.m. se contaba en el mes entrante.
     *
     * Se recibe el día tal como lo entiende la gente y se devuelve el rango en
     * UTC, que es como está la base.
     */
    public const TZ_NEGOCIO = 'America/Bogota';

    /**
     * Lo que suma cada tienda para su meta, resuelto UNA vez por petición.
     *
     * Es un cálculo pesado (siete consultas sobre comisiones y metas) y la
     * misma pantalla lo pedía dos veces —las tarjetas de tienda y la meta del
     * vendedor—. Aquí solo se lee; Comisiones lo sigue calculando fresco cada
     * vez, que es lo que necesita al escribir (ver cargarTotales).
     */
    /**
     * ['tienda_mes' => ['cuenta' => con el 50% pagado, 'vendido' => todo]]
     *
     * Se guarda en la petición y no en el controlador: Laravel guarda el
     * controlador dentro de la ruta y lo reusa en las peticiones siguientes
     * del mismo proceso, así que un caché aquí mostraría la meta de antes de
     * que el cliente pagara.
     */
    private function avanceDeMetas(): array
    {
        $attrs = request()->attributes;
        if (! $attrs->has('avance_de_metas')) {
            $attrs->set('avance_de_metas', ComisionController::avanceDeMetas());
        }

        return $attrs->get('avance_de_metas');
    }

    /**
     * La meta del mes de una tienda, igual en todas las pantallas: el avance
     * es lo que tiene el 50% pagado (lo mismo que mide el pool en Comisiones),
     * y aparte lo vendido que todavía no cuenta. Antes era todo lo vendido y
     * Reportes podía decir "¡Meta alcanzada!" a una tienda sin pool.
     */
    private function metaDelMes(?int $tiendaId, string $mes, ?float $meta): array
    {
        $avance  = $tiendaId ? ($this->avanceDeMetas()[$tiendaId . '_' . $mes] ?? null) : null;
        $cuenta  = (float) ($avance['cuenta'] ?? 0);
        $vendido = (float) ($avance['vendido'] ?? 0);
        $pct     = ($meta && $meta > 0) ? min(100, round($cuenta / $meta * 100, 1)) : null;

        return [
            'mes'          => $mes,
            'meta'         => $meta,
            // Lo que cuenta para la meta: ventas con el 50% pagado.
            'total_tienda' => $cuenta,
            // Vendido que todavía no cuenta (el cliente no ha pagado la mitad).
            'sin_mitad'    => round(max(0, $vendido - $cuenta)),
            'pct'          => $pct,
            'cumplida'     => $meta !== null && $meta > 0 && $cuenta >= $meta,
        ];
    }

    private function rangoUtc(string $desde, string $hasta): array
    {
        return [
            Carbon::parse($desde, self::TZ_NEGOCIO)->startOfDay()->setTimezone('UTC')->toDateTimeString(),
            Carbon::parse($hasta, self::TZ_NEGOCIO)->endOfDay()->setTimezone('UTC')->toDateTimeString(),
        ];
    }

    private function parseFechas(Request $r): array
    {
        // Qué significa cada botón del filtro vive en RangoFechas, y no acá,
        // porque Reportes leía lo mismo por su cuenta y se separaron: sus
        // apartados ignoraban el filtro y devolvían siempre lo de los últimos
        // 30 días.
        [$desde, $hasta] = RangoFechas::de($r);

        // Período anterior para la comparativa. Si el rango son meses
        // completos (octubre, o jul–sep), se compara contra los mismos meses
        // completos de antes: con "los mismos días hacia atrás" octubre (31
        // días) se medía contra 31 ago–30 sep, el 31 de agosto traía $29,6 M
        // y salía "↓ 5,5 %" cuando octubre vendió 3 % más que septiembre
        // (visto 2026-11-03). Cualquier otro rango sigue con la misma duración.
        $d = Carbon::parse($desde);
        $h = Carbon::parse($hasta);
        if ($d->day === 1 && $h->isSameDay($h->copy()->endOfMonth())) {
            $meses          = ($h->year - $d->year) * 12 + $h->month - $d->month + 1;
            $desdeAnterior  = $d->copy()->subMonthsNoOverflow($meses)->toDateString();
            $hastaAnterior  = $d->copy()->subDay()->toDateString();
        } else {
            $duracion       = $d->diffInDays($h) + 1;
            $desdeAnterior  = $d->copy()->subDays($duracion)->toDateString();
            $hastaAnterior  = $d->copy()->subDay()->toDateString();
        }

        return compact('desde', 'hasta', 'desdeAnterior', 'hastaAnterior');
    }

    // ─── Helper: KPIs agregados ───────────────────────────────────────────────

    private function kpis(string $desde, string $hasta, ?string $tiendaId, ?int $vendedorId): array
    {
        $rango = $this->rangoUtc($desde, $hasta);

        // Cobranza del período: TODO el dinero que entró en el rango, sin
        // importar de qué mes sea la orden. Un abono de septiembre sobre una
        // restauración de julio entra aquí. Es flujo de caja, no "cuánto de lo
        // que vendimos este mes ya está cobrado".
        //
        // Una orden cancelada SÍ cuenta aquí (Orden::ESTADOS_FUERA_DE_LO_COBRADO):
        // su anticipo el día que entró y la devolución el día que salió. Lo de
        // una persona sigue sin ella: no es una venta suya.
        $cobranzaQ = DB::table('pagos as p')
            ->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->whereBetween('p.created_at', $rango)
            ->whereNotIn('o.estado', $vendedorId ? Orden::ESTADOS_FUERA_DE_REPORTES : Orden::ESTADOS_FUERA_DE_LO_COBRADO);
        // El ingreso se le acredita a la tienda que recibió el dinero, que puede
        // no ser la de la orden. Los pagos viejos sin tienda caen a la de su orden.
        if ($tiendaId)   $cobranzaQ->whereRaw('COALESCE(p.tienda_id, o.tienda_id) = ?', [$tiendaId]);
        if ($vendedorId) $cobranzaQ->where('o.vendedor_id', $vendedorId);
        $cobranzaPeriodo = (float) $cobranzaQ->sum('p.monto');

        // Cobrado DE LO VENDIDO EN EL PERÍODO: abonos de órdenes creadas dentro
        // del rango. Este es el que va pegado a "Total vendido", para que el
        // recuadro cuadre: vendido = cobrado + por cobrar. Antes aquí iba la
        // cobranza de arriba y salía "más cobrado que vendido" cuando el mes
        // recibía plata de órdenes viejas.
        $cobradoVendidoQ = DB::table('pagos as p')
            ->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->whereBetween('o.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES);
        if ($tiendaId)   $cobradoVendidoQ->where('o.tienda_id',   $tiendaId);
        if ($vendedorId) $cobradoVendidoQ->where('o.vendedor_id', $vendedorId);
        $ingresos = (float) $cobradoVendidoQ->sum('p.monto');

        // Conteos de órdenes creadas en el período (sin cotizaciones ni borradores:
        // todavía no son ventas). Las canceladas se cuentan aparte y NO entran
        // en el total: con ellas adentro el ticket promedio se dividía entre
        // órdenes que ya no existen.
        $ordenesQ = DB::table('ordenes')
            ->whereBetween('created_at', $rango)
            ->whereNotIn('estado', Orden::ESTADOS_NO_COMERCIALES);
        if ($tiendaId)   $ordenesQ->where('tienda_id',   $tiendaId);
        if ($vendedorId) $ordenesQ->where('vendedor_id', $vendedorId);
        $ord = $ordenesQ->selectRaw('
            SUM(estado <> "cancelado")                                         AS total,
            SUM(estado = "entregado")                                          AS entregadas,
            SUM(estado = "cancelado")                                          AS canceladas,
            SUM(estado NOT IN ("entregado","cancelado"))                       AS pendientes
        ')->first();

        $entregadas = (int) ($ord->entregadas ?? 0);
        $ordenesTotales = (int) ($ord->total ?? 0);

        // Lo vendido en el período: el valor de las órdenes hechas dentro de él.
        //
        // Antes se calculaba como "ingresos + cartera", pero la cartera no
        // llevaba filtro de fecha: era toda la deuda histórica. Al mes de 4 días
        // eso daba $56.543.534 cuando lo vendido eran $18.340.000 — tres veces
        // más, porque venía arrastrando lo que se debía de meses anteriores.
        //
        // Sin las canceladas: una orden cancelada conserva su valor_total y se
        // estaba sumando como vendida.
        $vendidoQ = DB::table('ordenes as o')
            ->whereBetween('created_at', $rango)
            ->whereNotIn('estado', Orden::ESTADOS_FUERA_DE_REPORTES);
        if ($tiendaId)   $vendidoQ->where('tienda_id',   $tiendaId);
        if ($vendedorId) $vendidoQ->where('vendedor_id', $vendedorId);
        // Sin el flete: se cobra pero no es venta (usuario, 2026-12-04).
        $totalVendido = (float) (clone $vendidoQ)->sum(DB::raw(Orden::sqlValorSinEnvio('')));

        // De qué es esa plata: venta, restauración o la serie con descuento.
        // Se pregunta sobre lo MISMO que ya se sumó, así que los tres cajones
        // dan justo el total de arriba.
        $porTipo = (clone $vendidoQ)
            ->selectRaw(Orden::selectMontosPorTipo(Orden::sqlValorSinEnvio('o')))
            ->selectRaw('
                SUM(CASE WHEN (' . Orden::sqlTipo() . ") = 'venta'        THEN 1 ELSE 0 END) AS ordenes_venta,
                SUM(CASE WHEN (" . Orden::sqlTipo() . ") = 'restauracion' THEN 1 ELSE 0 END) AS ordenes_restauracion,
                SUM(CASE WHEN (" . Orden::sqlTipo() . ") = 'fv2'          THEN 1 ELSE 0 END) AS ordenes_fv2
            ")
            ->first();

        // Cartera pendiente del período: lo que falta por cobrar de las órdenes
        // vendidas DENTRO del rango. Se acota por `o.created_at` igual que
        // `total_vendido` para que el recuadro de Resumen cuadre entre sí
        // (vendido, cobrado y saldo del mismo período). El saldo vivo total a
        // hoy —sin filtro de fecha— sigue estando en GET /api/stats/cartera,
        // que es la pestaña "Cartera".
        //
        // Incluye las entregadas que todavía deben: el mueble ya salió pero la
        // plata sigue debiéndose, y dejarlas fuera escondía deuda real.
        $carteraQ = DB::table('v_saldo_ordenes as v')
            ->join('ordenes as o', 'o.id', '=', 'v.orden_id')
            ->whereBetween('o.created_at', $rango)
            ->where('v.saldo_pendiente', '>', 0)
            ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES));
        if ($tiendaId)   $carteraQ->where('o.tienda_id',   $tiendaId);
        if ($vendedorId) $carteraQ->where('o.vendedor_id', $vendedorId);
        $cartera = (float) $carteraQ->sum('v.saldo_pendiente');

        return [
            'ingresos_totales'   => $ingresos,
            'cobranza_periodo'   => $cobranzaPeriodo,
            'total_vendido'      => $totalVendido,
            'ordenes_totales'    => $ordenesTotales,
            'ordenes_entregadas' => $entregadas,
            'ordenes_pendientes' => (int) ($ord->pendientes ?? 0),
            'ordenes_canceladas' => (int) ($ord->canceladas ?? 0),
            // Cuánto vale una venta en promedio. Antes era ingresos/entregadas,
            // que daba $0 mientras no hubiera entregas en el período aunque se
            // hubiera vendido de sobra.
            'ticket_promedio'    => $ordenesTotales > 0 ? round($totalVendido / $ordenesTotales) : 0,
            'cartera_pendiente'  => $cartera,
            // De qué tipo de orden viene lo vendido. Los tres suman
            // `total_vendido`, así que el desglose siempre cuadra con el
            // número grande de arriba.
            'por_tipo' => [
                'venta' => [
                    'monto'   => (float) ($porTipo->monto_venta ?? 0),
                    'ordenes' => (int)   ($porTipo->ordenes_venta ?? 0),
                ],
                'restauracion' => [
                    'monto'   => (float) ($porTipo->monto_restauracion ?? 0),
                    'ordenes' => (int)   ($porTipo->ordenes_restauracion ?? 0),
                ],
                'fv2' => [
                    'monto'   => (float) ($porTipo->monto_fv2 ?? 0),
                    'ordenes' => (int)   ($porTipo->ordenes_fv2 ?? 0),
                ],
            ],
        ];
    }

    // ─── GET /api/stats/panel ─────────────────────────────────────────────────

    public function panel(Request $request)
    {
        $user       = $request->user();
        $f          = $this->parseFechas($request);
        $tiendaId   = $request->query('tienda_id');
        $vendedorId = ! $user->veReportes() ? $user->id : null;

        $actual   = $this->kpis($f['desde'],         $f['hasta'],         $tiendaId, $vendedorId);
        $anterior = $this->kpis($f['desdeAnterior'], $f['hastaAnterior'], $tiendaId, $vendedorId);

        // El "% vs período anterior" va debajo de "Total vendido", así que se
        // compara lo vendido —no lo cobrado—, que es lo que el número de arriba
        // dice.
        $varPct = $anterior['total_vendido'] > 0
            ? round(($actual['total_vendido'] - $anterior['total_vendido'])
                    / $anterior['total_vendido'] * 100, 1)
            : null;

        return response()->json([
            'periodo'    => ['desde' => $f['desde'], 'hasta' => $f['hasta']],
            ...$actual,
            'comparativa' => [
                'vendido_anterior'  => $anterior['total_vendido'],
                'cobranza_anterior' => $anterior['cobranza_periodo'],
                'variacion_pct'     => $varPct,
            ],
        ]);
    }

    // ─── GET /api/stats/tendencia ─────────────────────────────────────────────

    public function tendencia(Request $request)
    {
        $user       = $request->user();
        $f          = $this->parseFechas($request);
        $tiendaId   = $request->query('tienda_id');
        $agrupado   = $request->query('agrupado', 'dia');
        // Escoger a quién se mira es solo del supervisor (detalle de un
        // vendedor). Antes se leía `vendedor_id` de cualquiera: un vendedor
        // cambiaba el número en la petición y veía la tendencia de otro.
        // Sin Reportes, lo suyo, sea del rol que sea: antes el taller o un
        // conductor recibían las cifras de toda la empresa (2026-12-18).
        $vendedorId = $user->veReportes() ? $request->query('vendedor_id') : $user->id;

        $desde = $f['desde'];
        $hasta = $f['hasta'];
        $rango = $this->rangoUtc($desde, $hasta);

        // Formato MySQL y Carbon según agrupación
        $fmtMysql  = $agrupado === 'mes' ? '%Y-%m' : '%Y-%m-%d';
        $fmtCarbon = $agrupado === 'mes' ? 'Y-m'   : 'Y-m-d';

        // Al agrupar hay que pasar la marca de tiempo a hora de Colombia, o una
        // venta de las 8 de la noche aparece en la barra del día siguiente.
        // Colombia no tiene horario de verano, así que el -5 fijo es exacto.
        $aHoraLocal = "CONVERT_TZ(%s, '+00:00', '-05:00')";

        // Dinero cobrado por período (con las canceladas: ver kpis()).
        $cobradoQ = DB::table('pagos as p')
            ->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->whereBetween('p.created_at', $rango)
            ->whereNotIn('o.estado', $vendedorId ? Orden::ESTADOS_FUERA_DE_REPORTES : Orden::ESTADOS_FUERA_DE_LO_COBRADO)
            ->selectRaw("DATE_FORMAT(" . sprintf($aHoraLocal, 'p.created_at') . ", '{$fmtMysql}') AS periodo, SUM(p.monto) AS total")
            ->groupBy('periodo')->orderBy('periodo');
        if ($tiendaId)   $cobradoQ->where('o.tienda_id',   $tiendaId);
        if ($vendedorId) $cobradoQ->where('o.vendedor_id', $vendedorId);

        // Valor de órdenes creadas por período
        $ordenesQ = DB::table('ordenes')
            ->whereBetween('created_at', $rango)
            ->whereNotIn('estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->selectRaw("DATE_FORMAT(" . sprintf($aHoraLocal, 'created_at') . ", '{$fmtMysql}') AS periodo, SUM(" . Orden::sqlValorSinEnvio('') . ") AS total")
            ->groupBy('periodo')->orderBy('periodo');
        if ($tiendaId)   $ordenesQ->where('tienda_id',   $tiendaId);
        if ($vendedorId) $ordenesQ->where('vendedor_id', $vendedorId);

        $cobrado     = $cobradoQ->get()->keyBy('periodo');
        $ordenesValor = $ordenesQ->get()->keyBy('periodo');

        // Generar rango completo de etiquetas (sin huecos)
        $labels = $serCobrado = $serOrdenes = [];
        $cursor = Carbon::parse($desde);
        $fin    = Carbon::parse($hasta);

        while ($cursor->lte($fin)) {
            $key        = $cursor->format($fmtCarbon);
            $labels[]   = $key;
            $serCobrado[]  = (float) ($cobrado->get($key)?->total ?? 0);
            $serOrdenes[]  = (float) ($ordenesValor->get($key)?->total ?? 0);
            $agrupado === 'mes' ? $cursor->addMonth() : $cursor->addDay();
        }

        return response()->json([
            'labels'        => $labels,
            'cobrado'       => $serCobrado,
            'ordenes_valor' => $serOrdenes,
        ]);
    }

    // ─── GET /api/stats/categorias ───────────────────────────────────────────

    public function categorias(Request $request)
    {
        $user       = $request->user();
        $f          = $this->parseFechas($request);
        $tiendaId   = $request->query('tienda_id');
        $vendedorId = ! $user->veReportes() ? $user->id : null;

        $q = $this->itemsVendidos($request, $f, $tiendaId, $vendedorId)
            ->selectRaw("
                " . self::CATEGORIA_SQL . "                AS categoria,
                SUM(oi.cantidad)                           AS cantidad,
                SUM(oi.cantidad * oi.precio_unitario)      AS valor_total,
                COUNT(DISTINCT COALESCE(CAST(p.id AS CHAR), LOWER(TRIM(oi.nombre_custom)))) AS num_productos
            ")
            ->groupBy(DB::raw(self::CATEGORIA_SQL))
            ->orderByDesc('valor_total');

        return response()->json($q->get());
    }

    // ─── GET /api/stats/productos/tipos ──────────────────────────────────────

    /**
     * Cuánto se vendió de cada clase: catálogo, personalizado, diseño nuevo,
     * mueble único y restauración. Son los filtros de Reportes → Productos.
     * Respeta categoría y búsqueda, pero no el filtro de clase (es el que se
     * está eligiendo).
     */
    public function productosTipos(Request $request)
    {
        $user       = $request->user();
        $f          = $this->parseFechas($request);
        $vendedorId = ! $user->veReportes() ? $user->id : null;

        $q = $this->itemsVendidos($request, $f, $request->query('tienda_id'), $vendedorId, conClase: false)
            ->selectRaw('
                ' . \App\Models\OrdenItem::CLASE_REPORTE_SQL . ' AS clase,
                SUM(oi.cantidad)                      AS cantidad,
                SUM(oi.cantidad * oi.precio_unitario) AS valor_total
            ')
            ->groupBy(DB::raw(\App\Models\OrdenItem::CLASE_REPORTE_SQL));

        return response()->json($q->get());
    }

    /** Categoría del ítem: la del catálogo, o la que se escribió a mano. */
    private const CATEGORIA_SQL = "COALESCE(NULLIF(TRIM(p.categoria), ''), NULLIF(TRIM(oi.categoria_custom), ''), 'Sin categoría')";

    /** Nombre del ítem: el del catálogo, o el que se escribió a mano. */
    private const NOMBRE_SQL = "COALESCE(p.nombre, NULLIF(TRIM(oi.nombre_custom), ''), 'Sin nombre')";

    /**
     * Lo vendido en el período, con los filtros de Reportes → Productos.
     *
     * Con LEFT JOIN a productos: lo que no es de catálogo —diseños nuevos,
     * muebles únicos, restauraciones— no tiene producto_id, y con el JOIN de
     * antes se quedaba fuera de todas las cifras de productos.
     */
    private function itemsVendidos(Request $request, array $f, $tiendaId, $vendedorId, bool $conClase = true)
    {
        $q = \App\Models\OrdenItem::vivos(DB::table('orden_items as oi'))
            ->join('ordenes as o', 'o.id', '=', 'oi.orden_id')
            ->leftJoin('productos as p', 'p.id', '=', 'oi.producto_id')
            ->whereBetween('o.created_at', $this->rangoUtc($f['desde'], $f['hasta']))
            ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES));

        if ($tiendaId)   $q->where('o.tienda_id',   $tiendaId);
        if ($vendedorId) $q->where('o.vendedor_id', $vendedorId);

        if ($categoria = $request->query('categoria')) {
            $q->whereRaw(self::CATEGORIA_SQL . ' = ?', [$categoria]);
        }
        if ($busqueda = trim((string) $request->query('q', ''))) {
            $q->whereRaw('LOWER(' . self::NOMBRE_SQL . ') LIKE ?', ['%' . mb_strtolower($busqueda) . '%']);
        }

        // clase=especiales: todo lo que no es de catálogo.
        $clase = $request->query('clase');
        if ($conClase && $clase === 'especiales') {
            $q->whereRaw(\App\Models\OrdenItem::CLASE_REPORTE_SQL . " <> 'catalogo'");
        } elseif ($conClase && in_array($clase, \App\Models\OrdenItem::CLASES_REPORTE, true)) {
            $q->whereRaw(\App\Models\OrdenItem::CLASE_REPORTE_SQL . ' = ?', [$clase]);
        }

        return $q;
    }

    // ─── GET /api/stats/productos ─────────────────────────────────────────────

    public function productos(Request $request)
    {
        $user       = $request->user();
        $f          = $this->parseFechas($request);
        $tiendaId   = $request->query('tienda_id');
        $tipo       = $request->query('tipo', 'valor');
        $busqueda   = trim($request->query('q', ''));
        $limit      = $busqueda ? 50 : min((int) $request->query('limit', 10), 50);
        $vendedorId = ! $user->veReportes() ? $user->id : null;

        // Una fila por producto del catálogo y por clase —el sofá vendido tal
        // cual y el mismo sofá personalizado salen aparte, cada uno con su
        // etiqueta—. Lo que no es de catálogo se junta por el nombre que se
        // le escribió.
        $clase = \App\Models\OrdenItem::CLASE_REPORTE_SQL;
        $claveCustom = "CASE WHEN p.id IS NULL THEN LOWER(TRIM(oi.nombre_custom)) END";

        $q = $this->itemsVendidos($request, $f, $tiendaId, $vendedorId)
            ->selectRaw("
                p.id                                      AS producto_id,
                MIN(" . self::NOMBRE_SQL . ")             AS nombre,
                MIN(" . self::CATEGORIA_SQL . ")          AS categoria,
                MAX(p.foto_url)                           AS foto_url,
                {$clase}                                  AS clase,
                SUM(oi.cantidad)                          AS cantidad,
                SUM(oi.cantidad * oi.precio_unitario)     AS valor_total
            ")
            ->groupBy('p.id', DB::raw($claveCustom), DB::raw($clase))
            ->orderByDesc($tipo === 'cantidad' ? 'cantidad' : 'valor_total')
            ->limit($limit);

        return response()->json($q->get());
    }

    // ─── GET /api/stats/cartera ───────────────────────────────────────────────

    public function cartera(Request $request)
    {
        // La regla (qué entra y quién ve cuál) vive en Cartera: el Excel de
        // Reportes → exportar usa la misma, para que nunca saquen cosas distintas.
        $tiendaId = $request->query('tienda_id');

        return response()->json(
            \App\Services\Cartera::de($request->user(), $tiendaId ? (int) $tiendaId : null)
        );
    }

    // ─── GET /api/stats/tiendas  (solo supervisor) ────────────────────────────

    /**
     * Ids de quienes venden por su cuenta: independientes y el ebanista.
     *
     * Sus ventas no son de ninguna tienda —cada uno lleva su caja— así que se
     * descuentan de los números de las tiendas y se listan en su propia fila.
     */
    private function idsPorSuCuenta(): array
    {
        // En el controlador y no en un `static`: un static vive todo el
        // proceso, y en las pruebas se quedaba con la lista de la primera.
        return $this->idsPorSuCuenta ??= DB::table('usuarios')
            ->where('independiente', true)
            ->pluck('id')->all();
    }

    private ?array $idsPorSuCuenta = null;

    public function tiendas(Request $request)
    {
        $f     = $this->parseFechas($request);
        $desde = $f['desde']; $hasta = $f['hasta'];
        $rango = $this->rangoUtc($desde, $hasta);

        // La sede de los independientes no es una tienda: sus ventas van en la
        // fila de cada vendedor, no en una sede.
        //
        // Una tienda cerrada sigue saliendo en los meses en que operó: si
        // desapareciera del reporte, la suma de las tiendas dejaría de dar el
        // total de esos meses y nadie entendería el hueco.
        $conMovimiento = DB::table('ordenes')->whereBetween('created_at', $rango)
            ->distinct()->pluck('tienda_id')->filter()->all();

        $tiendas = DB::table('tiendas')
            ->where('es_independientes', false)
            ->where(fn ($q) => $q->where('activa', true)
                                 ->orWhereIn('id', $conMovimiento ?: [0]))
            ->get();

        // De la que más vendió a la que menos, y con los independientes
        // mezclados en el mismo orden. Antes salían en el orden de la tabla y
        // los independientes siempre al final, así que había que ir leyendo
        // cifra por cifra para saber quién iba ganando — que es lo único que
        // se le pregunta a esta pantalla.
        return response()->json(
            $this->filasTiendas($tiendas, $rango, $desde, $hasta)
                ->concat($this->filasPorSuCuenta($rango, $desde, $hasta))
                ->sortByDesc('total_vendido')
                ->values()
        );
    }

    // ─── GET /api/stats/mis-tiendas ──────────────────────────────────────────

    /**
     * Las tarjetas de tienda de Reportes, pero solo de las tiendas de quien
     * pregunta: donde está hoy (cubriendo, trasladado o en el equipo), la de
     * su ficha y aquellas por donde entraron sus ventas del período. Un
     * vendedor no entra a Reportes, y en "Mis estadísticas" solo veía sus
     * propios números sin saber cómo iba su tienda. Sin Reportes, el vendedor
     * ve solo las tiendas a las que pertenece.
     *
     * Cada tarjeta trae además `mi_parte`: cuánto de lo vendido por esa
     * tienda en el rango es de esta persona.
     */
    public function misTiendas(Request $request)
    {
        $user  = $request->user();
        $f     = $this->parseFechas($request);
        $desde = $f['desde']; $hasta = $f['hasta'];
        $rango = $this->rangoUtc($desde, $hasta);

        // Quien vende por su cuenta no tiene tienda: su tarjeta es la suya.
        if ($user->independiente) {
            return response()->json(
                $this->filasPorSuCuenta($rango, $desde, $hasta, [$user->id])->values()
            );
        }

        // El vendedor ve lo de SU tienda completo, igual que en Reportes: total
        // vendido, de qué es, cuánto falta por cobrar (usuario, 2026-12-28:
        // "lo importante son las ventas totales"; el 23 se le había quitado).
        // Sin Reportes, solo las tiendas a las que pertenece: una venta suelta
        // que entró por otra sede no le abre las cifras de esa.
        $conReportes = $user->puede('reportes.ver');
        if (! $conReportes && ! in_array($user->rol, ['vendedor', 'supervisor'], true)) {
            return response()->json([]);
        }

        $mesActual = Carbon::now(self::TZ_NEGOCIO)->format('Y-m');
        $tiendaHoy = $this->tiendaParaMetaDe($user->id, $user->tienda_default_id, $mesActual)['id'];

        $conVentas = $conReportes ? DB::table('ordenes')
            ->whereBetween('created_at', $rango)
            ->whereNotIn('estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->where('vendedor_id', $user->id)
            ->distinct()->pluck('tienda_id')->filter()->all() : [];

        $ids = array_values(array_unique(array_filter(array_merge(
            [$tiendaHoy, $user->tienda_default_id], $conVentas
        ))));

        if (! $ids) return response()->json([]);

        $tiendas = DB::table('tiendas')
            ->whereIn('id', $ids)
            ->where('es_independientes', false)
            ->get();

        $miParte = $this->miParteEnTiendas($user->id, $ids, $rango);

        // La tienda donde está hoy va primera: es la que le importa. Las
        // demás, de la que más vendió a la que menos.
        $filas = $this->filasTiendas($tiendas, $rango, $desde, $hasta)
            ->map(function ($fila) use ($miParte, $tiendaHoy) {
                $parte = $miParte[$fila['tienda_id']] ?? ['vendido' => 0.0, 'ordenes' => 0];
                $fila['mi_parte'] = [
                    'vendido' => $parte['vendido'],
                    'ordenes' => $parte['ordenes'],
                    'pct'     => $fila['total_vendido'] > 0
                        ? round($parte['vendido'] / $fila['total_vendido'] * 100, 1)
                        : null,
                ];
                $fila['es_mi_tienda_hoy'] = (int) $fila['tienda_id'] === $tiendaHoy;
                return $fila;
            })
            ->sortByDesc('total_vendido')
            ->sortByDesc('es_mi_tienda_hoy')
            ->values();

        return response()->json($filas);
    }

    /**
     * Cuánto de lo vendido por cada tienda en el rango es de este vendedor.
     *
     * Mismo criterio que ordenesPorTienda(): la compartida vale la mitad, y
     * esa mitad se le acredita a la tienda de la orden si es el vendedor
     * principal, o a la tienda de su ficha si es el covendedor.
     *
     * @return array<int, array{vendido: float, ordenes: int}>
     */
    private function miParteEnTiendas(int $vendedorId, array $tiendaIds, array $rango): array
    {
        $valor = 'CASE WHEN o.es_compartida = 1 THEN ' . Orden::sqlValorSinEnvio('o') . ' / 2 ELSE ' . Orden::sqlValorSinEnvio('o') . ' END';

        $ppal = DB::table('ordenes as o')
            ->whereBetween('o.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->where('o.vendedor_id', $vendedorId)
            ->whereIn('o.tienda_id', $tiendaIds)
            ->selectRaw("o.tienda_id AS quien, COUNT(*) AS total, SUM($valor) AS vendido")
            ->groupBy('o.tienda_id')->get();

        $co = DB::table('ordenes as o')->join('usuarios as u', 'u.id', '=', 'o.covendedor_id')
            ->where('o.es_compartida', true)
            ->whereBetween('o.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->where('o.covendedor_id', $vendedorId)
            ->whereIn('u.tienda_default_id', $tiendaIds)
            ->selectRaw("u.tienda_default_id AS quien, COUNT(*) AS total, SUM($valor) AS vendido")
            ->groupBy('u.tienda_default_id')->get();

        $out = [];
        foreach ([$ppal, $co] as $conjunto) {
            foreach ($conjunto as $f) {
                $id = (int) $f->quien;
                $out[$id]['ordenes'] = ($out[$id]['ordenes'] ?? 0) + (int) $f->total;
                $out[$id]['vendido'] = ($out[$id]['vendido'] ?? 0) + (float) $f->vendido;
            }
        }

        return $out;
    }

    /**
     * Una fila por tienda con todo lo que muestra su tarjeta: vendido,
     * cobrado, cartera, órdenes, meta del mes y quién va primero.
     *
     * Lo usan la pestaña Tiendas de Reportes (todas) y "Mis estadísticas"
     * (solo las del vendedor), para que las dos digan lo mismo de una tienda.
     */
    /**
     * El mes de la meta que corresponde a un período: el del último día
     * consultado, sin pasarse de hoy.
     *
     * Antes era siempre el mes en curso. Mirando septiembre el 1 de octubre,
     * cada tienda salía con "Meta 2026-10 · 0%": la meta de un mes que apenas
     * empezaba, al lado de las ventas de otro, como si nadie la hubiera
     * cumplido.
     */
    private function mesDeMeta(string $hasta): string
    {
        $hoy = Carbon::now(self::TZ_NEGOCIO);
        $fin = Carbon::parse($hasta, self::TZ_NEGOCIO);
        return ($fin->greaterThan($hoy) ? $hoy : $fin)->format('Y-m');
    }

    private function filasTiendas(\Illuminate\Support\Collection $tiendas, array $rango, string $desde, string $hasta): \Illuminate\Support\Collection
    {
        if ($tiendas->isEmpty()) return collect();

        // El mes del período consultado, no el de hoy (ver mesDeMeta)
        $mesActual = $this->mesDeMeta($hasta);
        $metasVigentes = \App\Models\MetaTienda::vigentesEn($mesActual);
        // Se resuelve una vez para todas las tiendas, no una consulta por cada una.
        $porSuCuenta = $this->idsPorSuCuenta();

        // Todo lo de todas las tiendas, de una vez. Antes se pedía ocho veces
        // por cada tienda —cincuenta y seis consultas, casi veinte segundos de
        // espera— y ahora son cinco para todas.
        $cobros   = $this->cobrosPorTienda($rango, $porSuCuenta);
        $cobradoP = $this->cobradoPeriodoPorTienda($rango, $porSuCuenta);
        $carteras = $this->carteraPorTienda($this->rangoUtc($desde, $hasta), $porSuCuenta);
        $ordenes  = $this->ordenesPorTienda($rango, $porSuCuenta);
        $tops     = $this->mejorVendedorPorTienda($rango, $porSuCuenta);
        $restCompartidas = $this->restauracionesCompartidasPorTienda($rango, $porSuCuenta);

        $resultado = $tiendas->map(function ($t) use ($mesActual, $metasVigentes, $cobros, $cobradoP, $carteras, $ordenes, $tops, $restCompartidas) {
            // Todo esto viene ya resuelto de una sola pasada, agrupado por
            // tienda: antes eran ocho consultas por cada una.
            //
            // "Cobrado" es lo abonado a las órdenes DEL PERÍODO, para que cuadre
            // con "Total vendido" y "Cartera". La caja real —todo lo que entró
            // en el rango, sea de la orden que sea— va aparte en cobranza_periodo.
            $ingresos = (float) ($cobradoP[$t->id]['total'] ?? 0);

            $cobranzaPeriodo = (float) ($cobros['ppal'][$t->id]['total'] ?? 0)
                             + (float) ($cobros['co'][$t->id]['total'] ?? 0);

            $porTipo = [
                'venta'        => (float) ($cobradoP[$t->id]['venta'] ?? 0),
                'restauracion' => (float) ($cobradoP[$t->id]['restauracion'] ?? 0),
                'fv2'          => (float) ($cobradoP[$t->id]['fv2'] ?? 0),
            ];

            $cartera = (float) ($carteras[$t->id] ?? 0);

            $totalOrd    = (int)   ($ordenes[$t->id]['total'] ?? 0);
            $entregadas  = (int)   ($ordenes[$t->id]['entregadas'] ?? 0);
            $totalVendido = (float) ($ordenes[$t->id]['vendido'] ?? 0);

            $top = $tops[$t->id] ?? null;

            // La meta se arrastra: rige la ultima cargada hasta este mes.
            $metaReg        = $metasVigentes[$t->id] ?? null;
            $metaVal        = $metaReg ? (float) $metaReg->meta : null;

            return [
                'tienda_id'          => $t->id,
                'usuario_id'         => null,
                'nombre'             => $t->nombre,
                'ciudad'             => $t->ciudad,
                // La fábrica vende, pero no es una sede al público: se marca
                // para no compararla de tú a tú con las tiendas.
                'es_fabrica'         => (bool) $t->es_fabrica,
                'es_independiente'   => false,
                'ingresos'           => $ingresos,
                'cobranza_periodo'   => $cobranzaPeriodo,
                // De qué tipo de orden viene lo cobrado. Los tres suman `ingresos`.
                'ingresos_por_tipo'  => $porTipo,
                'cartera_pendiente'  => $cartera,
                'total_vendido'      => $totalVendido,
                // De qué tipo de orden es lo vendido. Los tres suman `total_vendido`.
                'vendido_por_tipo'   => [
                    'venta'        => (float) ($ordenes[$t->id]['venta'] ?? 0),
                    'restauracion' => (float) ($ordenes[$t->id]['restauracion'] ?? 0),
                    'fv2'          => (float) ($ordenes[$t->id]['fv2'] ?? 0),
                ],
                'ordenes_totales'    => $totalOrd,
                'ordenes_entregadas' => $entregadas,
                'ticket_promedio'    => $totalOrd > 0 ? round($totalVendido / $totalOrd) : 0,
                // Solo informativo, fuera del total: ver restauracionesCompartidasPorTienda().
                'restauraciones_compartidas' => $restCompartidas[$t->id] ?? null,
                'vendedor_destacado' => $top,
                // Lo mismo que ve la pantalla de comisiones, no una suma aparte.
                'meta_mes' => $this->metaDelMes((int) $t->id, $mesActual, $metaVal),
            ];
        });

        return $resultado;
    }

    /**
     * Una fila por cada vendedor que va por su cuenta, con la misma forma que
     * la de una tienda para poder ordenarlos y compararlos en la misma tabla.
     *
     * @param int[]|null $soloIds  Solo estos independientes (null = todos los activos).
     */
    private function filasPorSuCuenta(array $rango, string $desde, string $hasta, ?array $soloIds = null): \Illuminate\Support\Collection
    {
        $rangoCreacion = $this->rangoUtc($desde, $hasta);

        $gente = DB::table('usuarios')
            ->where('activo', true)->where('independiente', true)
            ->when($soloIds !== null, fn ($q) => $q->whereIn('id', $soloIds))
            ->orderBy('nombre')->get();

        if ($gente->isEmpty()) return collect();

        // Los tres datos de todos ellos, de una vez. Antes eran tres consultas
        // por cada independiente dentro del bucle.
        $ids = $gente->pluck('id')->all();

        // Caja del período: todo lo que le entró en el rango (de cualquier mes).
        $cobros = DB::table('pagos as p')->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->whereIn('o.vendedor_id', $ids)
            ->whereBetween('p.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->selectRaw('o.vendedor_id AS quien, SUM(p.monto) as total')
            ->groupBy('o.vendedor_id')->get()->keyBy('quien');

        // Cobrado de las órdenes del período: es el que va pegado a "Total vendido".
        $cobradoP = DB::table('pagos as p')->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->whereIn('o.vendedor_id', $ids)
            ->whereBetween('o.created_at', $rangoCreacion)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->selectRaw('o.vendedor_id AS quien, SUM(p.monto) as total, ' . Orden::selectMontosPorTipo('p.monto'))
            ->groupBy('o.vendedor_id')->get()->keyBy('quien');

        $carteras = DB::table('v_saldo_ordenes as vs')->join('ordenes as o', 'o.id', '=', 'vs.orden_id')
            ->whereIn('o.vendedor_id', $ids)
            ->whereBetween('o.created_at', $rangoCreacion)
            ->where('vs.saldo_pendiente', '>', 0)
            ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES))
            ->selectRaw('o.vendedor_id AS quien, SUM(vs.saldo_pendiente) AS total')
            ->groupBy('o.vendedor_id')->get()->keyBy('quien');

        $ordenes = DB::table('ordenes')
            ->whereIn('vendedor_id', $ids)
            ->whereBetween('created_at', $rango)
            ->whereNotIn('estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->selectRaw("vendedor_id AS quien, COUNT(*) AS total, SUM(estado='entregado') AS entregadas, SUM(" . Orden::sqlValorSinEnvio('') . ") AS vendido, "
                        . Orden::selectMontosPorTipo(Orden::sqlValorSinEnvio(''), 'ordenes'))
            ->groupBy('vendedor_id')->get()->keyBy('quien');

        return $gente
            ->map(function ($u) use ($cobros, $cobradoP, $carteras, $ordenes) {
                $cobrado = $cobradoP[$u->id] ?? null;
                $ord     = $ordenes[$u->id] ?? null;

                $ingresos     = (float) ($cobrado->total ?? 0);
                $cobranzaPer  = (float) ($cobros[$u->id]->total ?? 0);
                $cartera      = (float) ($carteras[$u->id]->total ?? 0);
                $entregadas   = (int) ($ord->entregadas ?? 0);
                $totalOrd     = (int) ($ord->total ?? 0);
                $totalVendido = (float) ($ord->vendido ?? 0);

                return [
                    'tienda_id'          => null,
                    'usuario_id'         => $u->id,
                    'nombre'             => $u->nombre,
                    'ciudad'             => null,
                    'es_fabrica'         => false,
                    // Vende por su cuenta: su plata no entra a ninguna tienda.
                    'es_independiente'   => true,
                    'ingresos'           => $ingresos,
                    'cobranza_periodo'   => $cobranzaPer,
                    'ingresos_por_tipo'  => [
                        'venta'        => (float) ($cobrado->monto_venta ?? 0),
                        'restauracion' => (float) ($cobrado->monto_restauracion ?? 0),
                        'fv2'          => (float) ($cobrado->monto_fv2 ?? 0),
                    ],
                    'cartera_pendiente'  => $cartera,
                    'total_vendido'      => $totalVendido,
                    'vendido_por_tipo'   => [
                        'venta'        => (float) ($ord->monto_venta ?? 0),
                        'restauracion' => (float) ($ord->monto_restauracion ?? 0),
                        'fv2'          => (float) ($ord->monto_fv2 ?? 0),
                    ],
                    'ordenes_totales'    => $totalOrd,
                    'ordenes_entregadas' => $entregadas,
                    'ticket_promedio'    => $totalOrd > 0 ? round($totalVendido / $totalOrd) : 0,
                    'vendedor_destacado' => null,
                    'meta_mes' => ['mes' => null, 'meta' => null, 'total_tienda' => 0, 'sin_mitad' => 0, 'pct' => null, 'cumplida' => false],
                ];
            });
    }

    /**
     * Lo cobrado por cada tienda, con su reparto por tipo.
     *
     * Dos grupos, que se suman después: lo que entró por sus propias órdenes
     * —acreditado a la tienda que RECIBIÓ la plata, que puede no ser la de la
     * orden— y la mitad de las compartidas donde el covendedor es de esa
     * tienda.
     *
     * Con las canceladas: es la plata de la tienda, y su devolución resta el
     * día que sale (Orden::ESTADOS_FUERA_DE_LO_COBRADO).
     *
     * @return array{ppal: array<int,array>, co: array<int,array>}
     */
    private function cobrosPorTienda(array $rango, array $porSuCuenta): array
    {
        $monto = 'CASE WHEN o.es_compartida = 1 THEN p.monto / 2 ELSE p.monto END';

        $ppal = DB::table('pagos as p')->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->whereBetween('p.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_LO_COBRADO)
            // Lo que vende quien va por su cuenta no es de esta tienda
            ->when($porSuCuenta, fn ($q) => $q->whereNotIn('o.vendedor_id', $porSuCuenta))
            ->selectRaw("COALESCE(p.tienda_id, o.tienda_id) AS quien, SUM($monto) as total, "
                        . Orden::selectMontosPorTipo($monto))
            ->groupByRaw('COALESCE(p.tienda_id, o.tienda_id)')->get();

        $co = DB::table('pagos as p')->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->join('usuarios as u', 'u.id', '=', 'o.covendedor_id')
            ->where('o.es_compartida', true)
            ->whereBetween('p.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_LO_COBRADO)
            ->when($porSuCuenta, fn ($q) => $q->whereNotIn('o.vendedor_id', $porSuCuenta))
            ->selectRaw('u.tienda_default_id AS quien, SUM(p.monto / 2) as total, '
                        . Orden::selectMontosPorTipo('p.monto / 2'))
            ->groupBy('u.tienda_default_id')->get();

        $mapear = fn ($filas) => collect($filas)->keyBy('quien')->map(fn ($f) => [
            'total'        => (float) $f->total,
            'venta'        => (float) $f->monto_venta,
            'restauracion' => (float) $f->monto_restauracion,
            'fv2'          => (float) $f->monto_fv2,
        ])->all();

        return ['ppal' => $mapear($ppal), 'co' => $mapear($co)];
    }

    /**
     * El saldo vivo de cada tienda, propio y como co-tienda.
     *
     * Mismo criterio que la pestaña Cartera y el Resumen: fuera las canceladas
     * (una orden cancelada no es deuda) y solo saldo positivo (una sobrepagada
     * no resta). Antes esta consulta no lo hacía y la cartera de Tiendas no
     * coincidía con la de la pestaña Cartera.
     *
     * @return array<int,float>
     */
    private function carteraPorTienda(array $rangoCreacion, array $porSuCuenta): array
    {
        $saldo   = 'CASE WHEN o.es_compartida = 1 THEN vs.saldo_pendiente / 2 ELSE vs.saldo_pendiente END';
        $estados = array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES);

        $ppal = DB::table('v_saldo_ordenes as vs')->join('ordenes as o', 'o.id', '=', 'vs.orden_id')
            ->whereBetween('o.created_at', $rangoCreacion)
            ->where('vs.saldo_pendiente', '>', 0)
            ->whereNotIn('o.estado', $estados)
            ->when($porSuCuenta, fn ($q) => $q->whereNotIn('o.vendedor_id', $porSuCuenta))
            ->selectRaw("o.tienda_id AS quien, SUM($saldo) AS total")
            ->groupBy('o.tienda_id')->get();

        $co = DB::table('v_saldo_ordenes as vs')->join('ordenes as o', 'o.id', '=', 'vs.orden_id')
            ->join('usuarios as u', 'u.id', '=', 'o.covendedor_id')
            ->where('o.es_compartida', true)
            ->whereBetween('o.created_at', $rangoCreacion)
            ->where('vs.saldo_pendiente', '>', 0)
            ->whereNotIn('o.estado', $estados)
            ->when($porSuCuenta, fn ($q) => $q->whereNotIn('o.vendedor_id', $porSuCuenta))
            ->selectRaw('u.tienda_default_id AS quien, SUM(vs.saldo_pendiente / 2) AS total')
            ->groupBy('u.tienda_default_id')->get();

        $out = [];
        foreach ([$ppal, $co] as $conjunto) {
            foreach ($conjunto as $f) {
                $out[(int) $f->quien] = ($out[(int) $f->quien] ?? 0) + (float) $f->total;
            }
        }

        return $out;
    }

    /**
     * Cuántas órdenes y cuánto vendió cada tienda en el rango. `vendido` es el
     * valor de las órdenes creadas dentro del rango (la compartida cuenta la
     * mitad para cada tienda), no "cobrado + cartera" como antes: esa suma
     * mezclaba caja de otros meses con saldo del período y no era "lo que
     * vendió la tienda".
     *
     * @return array<int,array>
     */
    /**
     * Las restauraciones que un independiente compartió con cada tienda.
     *
     * Solo para mostrar: no van en el total de la tienda. Las sube el
     * independiente (Henry se encarga de todas) y ya suman en su tarjeta;
     * contarlas también aquí las pondría dos veces en lo vendido. Pero la
     * tienda quiere saber cuántas son y cuánto valen, porque su equipo sí
     * cobra su parte de ellas.
     *
     * @return array<int, array{ordenes: int, valor: float, cobrado: float}>
     */
    private function restauracionesCompartidasPorTienda(array $rango, array $porSuCuenta): array
    {
        if (! $porSuCuenta) return [];

        $filas = DB::table('ordenes as o')
            ->whereBetween('o.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->whereIn('o.vendedor_id', $porSuCuenta)
            ->whereNotNull('o.tienda_abonada_id')
            ->whereRaw(Orden::sqlTipo('o') . " = 'restauracion'")
            ->selectRaw('o.tienda_abonada_id AS tienda, COUNT(*) AS ordenes, SUM(o.valor_total) AS valor')
            ->selectRaw('SUM((SELECT COALESCE(SUM(p.monto), 0) FROM pagos p WHERE p.orden_id = o.id)) AS cobrado')
            ->groupBy('o.tienda_abonada_id')
            ->get();

        $out = [];
        foreach ($filas as $f) {
            $out[(int) $f->tienda] = [
                'ordenes' => (int) $f->ordenes,
                'valor'   => (float) $f->valor,
                'cobrado' => (float) $f->cobrado,
            ];
        }

        return $out;
    }

    private function ordenesPorTienda(array $rango, array $porSuCuenta): array
    {
        $valor = 'CASE WHEN o.es_compartida = 1 THEN ' . Orden::sqlValorSinEnvio('o') . ' / 2 ELSE ' . Orden::sqlValorSinEnvio('o') . ' END';
        // Y de qué tipo es lo vendido: la tarjeta lo muestra al lado del
        // total, porque el reparto de lo COBRADO (que ya se mostraba) no
        // explica un total que todavía tiene cartera por cobrar.
        $cols  = "COUNT(*) AS total, SUM(o.estado='entregado') AS entregadas, SUM($valor) AS vendido, "
               . Orden::selectMontosPorTipo($valor);

        $ppal = DB::table('ordenes as o')->whereBetween('o.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->when($porSuCuenta, fn ($q) => $q->whereNotIn('o.vendedor_id', $porSuCuenta))
            ->selectRaw("o.tienda_id AS quien, $cols")
            ->groupBy('o.tienda_id')->get();

        $co = DB::table('ordenes as o')->join('usuarios as u', 'u.id', '=', 'o.covendedor_id')
            ->where('o.es_compartida', true)
            ->whereBetween('o.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->when($porSuCuenta, fn ($q) => $q->whereNotIn('o.vendedor_id', $porSuCuenta))
            ->selectRaw("u.tienda_default_id AS quien, $cols")
            ->groupBy('u.tienda_default_id')->get();

        $out = [];
        foreach ([$ppal, $co] as $conjunto) {
            foreach ($conjunto as $f) {
                $id = (int) $f->quien;
                $out[$id]['total']      = ($out[$id]['total']      ?? 0) + (int) $f->total;
                $out[$id]['entregadas'] = ($out[$id]['entregadas'] ?? 0) + (int) $f->entregadas;
                $out[$id]['vendido']    = ($out[$id]['vendido']    ?? 0) + (float) $f->vendido;
                foreach (['venta', 'restauracion', 'fv2'] as $tipo) {
                    $out[$id][$tipo] = ($out[$id][$tipo] ?? 0) + (float) $f->{"monto_$tipo"};
                }
            }
        }

        return $out;
    }

    /**
     * Lo cobrado DE LAS ÓRDENES CREADAS EN EL RANGO, por tienda (la de la
     * orden, no la que recibió la plata) y con su reparto por tipo. Es el que
     * va pegado a "Total vendido" para que el recuadro cuadre. La caja real del
     * período —todo lo que entró, sea de la orden que sea— va aparte, en
     * cobrosPorTienda().
     *
     * @return array<int,array{total:float,venta:float,restauracion:float,fv2:float}>
     */
    private function cobradoPeriodoPorTienda(array $rango, array $porSuCuenta): array
    {
        $monto = 'CASE WHEN o.es_compartida = 1 THEN p.monto / 2 ELSE p.monto END';

        $ppal = DB::table('pagos as p')->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->whereBetween('o.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->when($porSuCuenta, fn ($q) => $q->whereNotIn('o.vendedor_id', $porSuCuenta))
            ->selectRaw("o.tienda_id AS quien, SUM($monto) as total, " . Orden::selectMontosPorTipo($monto))
            ->groupBy('o.tienda_id')->get();

        $co = DB::table('pagos as p')->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->join('usuarios as u', 'u.id', '=', 'o.covendedor_id')
            ->where('o.es_compartida', true)
            ->whereBetween('o.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->when($porSuCuenta, fn ($q) => $q->whereNotIn('o.vendedor_id', $porSuCuenta))
            ->selectRaw('u.tienda_default_id AS quien, SUM(p.monto / 2) as total, ' . Orden::selectMontosPorTipo('p.monto / 2'))
            ->groupBy('u.tienda_default_id')->get();

        $out = [];
        foreach ([$ppal, $co] as $conjunto) {
            foreach ($conjunto as $f) {
                $id = (int) $f->quien;
                $out[$id]['total']        = ($out[$id]['total']        ?? 0) + (float) $f->total;
                $out[$id]['venta']        = ($out[$id]['venta']        ?? 0) + (float) $f->monto_venta;
                $out[$id]['restauracion'] = ($out[$id]['restauracion'] ?? 0) + (float) $f->monto_restauracion;
                $out[$id]['fv2']          = ($out[$id]['fv2']          ?? 0) + (float) $f->monto_fv2;
            }
        }

        return $out;
    }

    /**
     * Quién cobró más en cada tienda. Se traen todos de una vez y se queda el
     * primero de cada una, en vez de preguntar tienda por tienda.
     *
     * @return array<int, array{id:int, nombre:string, ingresos:float}>
     */
    private function mejorVendedorPorTienda(array $rango, array $porSuCuenta): array
    {
        $filas = DB::table('pagos as p')
            ->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->join('usuarios as u', 'u.id', '=', 'o.vendedor_id')
            ->whereBetween('p.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->when($porSuCuenta, fn ($q) => $q->whereNotIn('o.vendedor_id', $porSuCuenta))
            ->selectRaw('COALESCE(p.tienda_id, o.tienda_id) AS tienda, u.id, u.nombre,
                         SUM(CASE WHEN o.es_compartida = 1 THEN p.monto / 2 ELSE p.monto END) AS ingresos')
            ->groupByRaw('COALESCE(p.tienda_id, o.tienda_id), u.id, u.nombre')
            ->orderByDesc('ingresos')
            ->get();

        $out = [];
        foreach ($filas as $f) {
            // Vienen ordenadas de mayor a menor: el primero de cada tienda gana.
            $out[(int) $f->tienda] ??= [
                'id' => (int) $f->id, 'nombre' => $f->nombre, 'ingresos' => (float) $f->ingresos,
            ];
        }

        return $out;
    }

    /**
     * Lo cobrado por cada vendedor en el rango, con su reparto por tipo.
     *
     * Dos consultas: lo de sus propias órdenes y la mitad que le toca de las
     * compartidas donde figura como covendedor. Se suman por persona.
     *
     * @return array<int, array{total:float, venta:float, restauracion:float, fv2:float}>
     */
    private function cobrosPorVendedor(array $rango): array
    {
        $suyas = 'CASE WHEN o.es_compartida = 1 THEN p.monto / 2 ELSE p.monto END';

        $filas = DB::table('pagos as p')->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->whereBetween('p.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->whereNotNull('o.vendedor_id')
            ->selectRaw("o.vendedor_id AS quien, SUM($suyas) as total, " . Orden::selectMontosPorTipo($suyas))
            ->groupBy('o.vendedor_id')->get();

        $comoCo = DB::table('pagos as p')->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->whereBetween('p.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->where('o.es_compartida', true)->whereNotNull('o.covendedor_id')
            ->selectRaw('o.covendedor_id AS quien, SUM(p.monto / 2) as total, ' . Orden::selectMontosPorTipo('p.monto / 2'))
            ->groupBy('o.covendedor_id')->get();

        $out = [];
        foreach ([$filas, $comoCo] as $conjunto) {
            foreach ($conjunto as $f) {
                $id = (int) $f->quien;
                $out[$id]['total']        = ($out[$id]['total']        ?? 0) + (float) $f->total;
                $out[$id]['venta']        = ($out[$id]['venta']        ?? 0) + (float) $f->monto_venta;
                $out[$id]['restauracion'] = ($out[$id]['restauracion'] ?? 0) + (float) $f->monto_restauracion;
                $out[$id]['fv2']          = ($out[$id]['fv2']          ?? 0) + (float) $f->monto_fv2;
            }
        }

        return $out;
    }

    /**
     * Cuántas órdenes y cuánto vendió cada uno en el rango.
     *
     * @return array<int, array{total:int, entregadas:int, canceladas:int, vendido:float}>
     */
    private function ordenesPorVendedor(array $rango): array
    {
        // Las canceladas entran a la consulta solo para contarlas: el total de
        // órdenes y lo vendido son sin ellas (Orden::ESTADOS_FUERA_DE_REPORTES).
        $valor = "CASE WHEN estado = 'cancelado' THEN 0 WHEN es_compartida = 1 THEN " . Orden::sqlValorSinEnvio('') . " / 2 ELSE " . Orden::sqlValorSinEnvio('') . " END";
        $cols  = "SUM(estado <> 'cancelado') AS total, SUM(estado='entregado') AS entregadas,
                  SUM(estado='cancelado') AS canceladas, SUM($valor) AS vendido";

        $suyas = DB::table('ordenes')->whereBetween('created_at', $rango)
            ->whereNotIn('estado', Orden::ESTADOS_NO_COMERCIALES)
            ->whereNotNull('vendedor_id')
            ->selectRaw("vendedor_id AS quien, $cols")
            ->groupBy('vendedor_id')->get();

        $comoCo = DB::table('ordenes')->whereBetween('created_at', $rango)
            ->whereNotIn('estado', Orden::ESTADOS_NO_COMERCIALES)
            ->where('es_compartida', true)->whereNotNull('covendedor_id')
            ->selectRaw("covendedor_id AS quien, $cols")
            ->groupBy('covendedor_id')->get();

        $out = [];
        foreach ([$suyas, $comoCo] as $conjunto) {
            foreach ($conjunto as $f) {
                $id = (int) $f->quien;
                $out[$id]['total']      = ($out[$id]['total']      ?? 0) + (int) $f->total;
                $out[$id]['entregadas'] = ($out[$id]['entregadas'] ?? 0) + (int) $f->entregadas;
                $out[$id]['canceladas'] = ($out[$id]['canceladas'] ?? 0) + (int) $f->canceladas;
                $out[$id]['vendido']    = ($out[$id]['vendido']    ?? 0) + (float) $f->vendido;
            }
        }

        return $out;
    }

    /**
     * El saldo vivo de cada vendedor. Sin filtro de fecha a propósito: es un
     * saldo, no un movimiento del período.
     *
     * @return array<int, float>
     */
    private function carteraPorVendedor(): array
    {
        $saldo   = 'CASE WHEN o.es_compartida = 1 THEN vs.saldo_pendiente / 2 ELSE vs.saldo_pendiente END';
        $estados = array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES);

        $suyas = DB::table('v_saldo_ordenes as vs')->join('ordenes as o', 'o.id', '=', 'vs.orden_id')
            ->where('vs.saldo_pendiente', '>', 0)->whereNotIn('o.estado', $estados)
            ->whereNotNull('o.vendedor_id')
            ->selectRaw("o.vendedor_id AS quien, SUM($saldo) AS total")
            ->groupBy('o.vendedor_id')->get();

        $comoCo = DB::table('v_saldo_ordenes as vs')->join('ordenes as o', 'o.id', '=', 'vs.orden_id')
            ->where('vs.saldo_pendiente', '>', 0)->whereNotIn('o.estado', $estados)
            ->where('o.es_compartida', true)->whereNotNull('o.covendedor_id')
            ->selectRaw('o.covendedor_id AS quien, SUM(vs.saldo_pendiente / 2) AS total')
            ->groupBy('o.covendedor_id')->get();

        $out = [];
        foreach ([$suyas, $comoCo] as $conjunto) {
            foreach ($conjunto as $f) {
                $out[(int) $f->quien] = ($out[(int) $f->quien] ?? 0) + (float) $f->total;
            }
        }

        return $out;
    }

    // ─── GET /api/stats/vendedores  (solo supervisor) ─────────────────────────

    public function vendedores(Request $request)
    {
        $f        = $this->parseFechas($request);
        $tiendaId = $request->query('tienda_id');
        $rango    = $this->rangoUtc($f['desde'], $f['hasta']);

        $vendedores = DB::table('usuarios as u')
            ->leftJoin('tiendas as t', 't.id', '=', 'u.tienda_default_id')
            ->whereIn('u.rol', ['vendedor', 'supervisor'])->where('u.activo', true)
            ->when($tiendaId, fn($q) => $q->where('u.tienda_default_id', $tiendaId))
            ->selectRaw('u.id, u.nombre, u.rol, t.nombre AS tienda, t.id AS tienda_id')
            ->get();

        // Todo de una vez, agrupado por persona, en vez de cuatro consultas por
        // cada vendedor. Con 18 vendedores eran 73 consultas y veinte segundos
        // de espera; así son cinco.
        //
        // Cada cifra se pide dos veces —una por lo que vendió él y otra por lo
        // que le toca como covendedor— porque "suyo o compartido conmigo" no se
        // puede agrupar por una sola columna. Se suman en PHP.
        $porVendedor = $this->cobrosPorVendedor($rango);
        $porOrdenes  = $this->ordenesPorVendedor($rango);
        $porCartera  = $this->carteraPorVendedor();

        $resultado = $vendedores->map(function ($v) use ($porVendedor, $porOrdenes, $porCartera) {
            $cobro = $porVendedor[$v->id] ?? null;
            $ord   = $porOrdenes[$v->id]  ?? null;

            $ingresos       = (float) ($cobro['total'] ?? 0);
            $entregadas     = (int)   ($ord['entregadas'] ?? 0);
            $ordenesTotales = (int)   ($ord['total'] ?? 0);
            $totalVendido   = (float) ($ord['vendido'] ?? 0);
            $cartera        = (float) ($porCartera[$v->id] ?? 0);

            return [
                'id'                 => $v->id,
                'nombre'             => $v->nombre,
                'rol'                => $v->rol,
                'tienda'             => $v->tienda,
                'tienda_id'          => $v->tienda_id,
                'ingresos'           => $ingresos,
                // De qué tipo de orden viene lo que cobró. Suman `ingresos`.
                'ingresos_por_tipo'  => [
                    'venta'        => (float) ($cobro['venta'] ?? 0),
                    'restauracion' => (float) ($cobro['restauracion'] ?? 0),
                    'fv2'          => (float) ($cobro['fv2'] ?? 0),
                ],
                'total_vendido'      => $totalVendido,
                'ordenes_totales'    => $ordenesTotales,
                'ordenes_entregadas' => $entregadas,
                // $ord es un arreglo: con `$ord->canceladas` salía siempre 0.
                'ordenes_canceladas' => (int) ($ord['canceladas'] ?? 0),
                'ticket_promedio'    => $ordenesTotales > 0 ? round($totalVendido / $ordenesTotales) : 0,
                'cartera_pendiente'  => $cartera,
            ];
        // Por lo vendido, no por lo cobrado: es la columna que la tabla pone
        // en grande y la que decide el número del ranking. Ordenar por una
        // cifra y numerar por otra hacía que el "#1" no fuera el de arriba en
        // la columna que se está mirando.
        })->sortByDesc('total_vendido')->values();

        return response()->json($resultado);
    }

    // ─── GET /api/stats/vendedores/me ────────────────────────────────────────

    public function statsMe(Request $request)
    {
        $f    = $this->parseFechas($request);
        $user = $request->user();
        $data = $this->perfilVendedor($user->id, $f);

        // Lo pendiente de la persona (antes en el Inicio, usuario 2026-12-23):
        // sus cotizaciones por vencer, sus atrasadas, lo suyo de esta semana.
        $data['pendientes'] = (new \App\Services\TableroDireccion($user))->pendientesDe($user);

        // Cuánto lleva SU tienda para la meta, en pesos (usuario, 2026-12-28:
        // "no se les muestra cuánto lleva la tienda a la que perteneces").
        // Del 23 al 28 de diciembre salía solo el %. Lo demás de la tienda va
        // en misTiendas. El independiente no pertenece a ninguna: sin meta.
        if ($user->independiente) unset($data['meta_mes']);

        return response()->json($data);
    }

    // ─── GET /api/stats/vendedor/{id} ────────────────────────────────────────

    public function statsVendedor(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->rol === 'vendedor' && $user->id !== $id) abort(403);

        $f      = $this->parseFechas($request);
        $perfil = $this->perfilVendedor($id, $f);

        // Lo de su tienda en el período, igual que la tarjeta de Reportes:
        // cuánto vendió en total, cuánto es venta y cuánto restauración. La
        // meta sola ("cuenta para la meta") no decía lo que vendió la tienda.
        $tiendaId = $perfil['meta_mes']['tienda_id'] ?? null;
        $perfil['tienda_periodo'] = $tiendaId
            ? $this->filasTiendas(
                DB::table('tiendas')->where('id', $tiendaId)->get(),
                $this->rangoUtc($f['desde'], $f['hasta']), $f['desde'], $f['hasta'],
              )->first()
            : null;

        // Si supervisor, añadir comparativa vs promedio del equipo
        if ($user->rol === 'supervisor') {
            $rango       = $this->rangoUtc($f['desde'], $f['hasta']);
            $totalEquipo = (float) DB::table('pagos as p')
                ->join('ordenes as o', 'o.id', '=', 'p.orden_id')
                ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
                ->whereBetween('p.created_at', $rango)->sum('p.monto');
            $nVendedores = DB::table('usuarios')->whereIn('rol', ['vendedor', 'supervisor'])->where('activo', true)->count();

            $perfil['comparativa_equipo'] = [
                'promedio_ingresos' => $nVendedores > 0 ? round($totalEquipo / $nVendedores) : 0,
                'total_equipo'      => $totalEquipo,
                'num_vendedores'    => $nVendedores,
                // Se compara flujo de caja contra flujo de caja: lo que entró
                // por esta persona vs. lo que entró en toda la empresa.
                'pct_del_total'     => $totalEquipo > 0
                    ? round($perfil['cobranza_periodo'] / $totalEquipo * 100, 1)
                    : 0,
            ];
        }

        return response()->json($perfil);
    }

    // ─── GET /api/stats/conductores  (solo supervisor) ───────────────────────

    public function conductores(Request $request)
    {
        $f     = $this->parseFechas($request);
        $rango = $this->rangoUtc($f['desde'], $f['hasta']);

        $conductores = DB::table('usuarios')
            ->where('rol', 'conductor')->where('activo', true)
            ->select('id', 'nombre')
            ->get();

        // Las entregas y lo pendiente de todos, en dos consultas y no en dos por
        // conductor (2026-12-23).
        $ids = $conductores->pluck('id');
        $entregasDe = DB::table('despacho_items as di')
            ->join('despachos as d', 'd.id', '=', 'di.despacho_id')
            ->whereIn('d.conductor_id', $ids)
            ->where('di.estado', 'entregado')
            ->whereBetween('di.entregado_at', $rango)
            ->groupBy('d.conductor_id')
            ->selectRaw('d.conductor_id, COUNT(*) AS n')->pluck('n', 'conductor_id');
        $pendientesDe = DB::table('despacho_items as di')
            ->join('despachos as d', 'd.id', '=', 'di.despacho_id')
            ->whereIn('d.conductor_id', $ids)
            ->whereIn('d.estado', ['asignado', 'en_ruta'])
            ->where('di.estado', 'pendiente')
            ->groupBy('d.conductor_id')
            ->selectRaw('d.conductor_id, COUNT(*) AS n')->pluck('n', 'conductor_id');

        $resultado = $conductores->map(function ($c) use ($rango, $entregasDe, $pendientesDe) {
            $entregas = (int) ($entregasDe[$c->id] ?? 0);

            // Un abono cuenta UNA vez aunque la orden lleve varios renglones de
            // despacho: con el join, una orden partida en dos entregas sumaba
            // su pago dos veces.
            $cobrado = (float) DB::table('pagos as p')
                ->whereBetween('p.created_at', $rango)
                ->whereExists(fn ($q) => $q->from('despacho_items as di')
                    ->join('despachos as d', 'd.id', '=', 'di.despacho_id')
                    ->whereColumn('di.orden_id', 'p.orden_id')
                    ->where('d.conductor_id', $c->id))
                ->sum('p.monto');

            $pendientes = (int) ($pendientesDe[$c->id] ?? 0);

            return [

                'id'         => $c->id,
                'nombre'     => $c->nombre,
                'entregas'   => $entregas,
                'cobrado'    => $cobrado,
                'pendientes' => $pendientes,
            ];
        })->sortByDesc('entregas')->values();

        return response()->json($resultado);
    }

    // ─── GET /api/stats/conductor ────────────────────────────────────────────

    public function statsConductor(Request $request)
    {
        $f         = $this->parseFechas($request);
        $conductor = $request->user();
        $rango     = $this->rangoUtc($f['desde'], $f['hasta']);

        $entregas = DB::table('despacho_items as di')
            ->join('despachos as d', 'd.id', '=', 'di.despacho_id')
            ->where('d.conductor_id', $conductor->id)
            ->where('di.estado', 'entregado')
            ->whereBetween('di.entregado_at', $rango)
            ->count();

        // Un abono cuenta UNA vez aunque la orden lleve varios renglones de
        // despacho (ver conductores()).
        $cobrado = (float) DB::table('pagos as p')
            ->whereBetween('p.created_at', $rango)
            ->whereExists(fn ($q) => $q->from('despacho_items as di')
                ->join('despachos as d', 'd.id', '=', 'di.despacho_id')
                ->whereColumn('di.orden_id', 'p.orden_id')
                ->where('d.conductor_id', $conductor->id))
            ->sum('p.monto');

        $pendientes = DB::table('despacho_items as di')
            ->join('despachos as d', 'd.id', '=', 'di.despacho_id')
            ->where('d.conductor_id', $conductor->id)
            ->whereIn('d.estado', ['asignado', 'en_ruta'])
            ->where('di.estado', 'pendiente')
            ->count();

        $tendenciaRaw = DB::table('despacho_items as di')
            ->join('despachos as d', 'd.id', '=', 'di.despacho_id')
            ->where('d.conductor_id', $conductor->id)
            ->where('di.estado', 'entregado')
            ->whereBetween('di.entregado_at', $rango)
            // El día se saca en hora de Colombia: las etiquetas del gráfico se
            // arman con ese calendario, y agrupando en UTC una entrega de la
            // tarde caía en la clave del día siguiente y no calzaba con ninguna.
            ->selectRaw("DATE(CONVERT_TZ(di.entregado_at, '+00:00', '-05:00')) AS dia, COUNT(*) AS total")
            ->groupBy('dia')->orderBy('dia')
            ->get()->keyBy('dia');

        $labels = $serie = [];
        $cursor = Carbon::parse($f['desde']);
        $fin    = Carbon::parse($f['hasta']);
        while ($cursor->lte($fin)) {
            $key      = $cursor->toDateString();
            $labels[] = $key;
            $serie[]  = (int) ($tendenciaRaw->get($key)?->total ?? 0);
            $cursor->addDay();
        }

        $recientes = DB::table('despacho_items as di')
            ->join('despachos as d', 'd.id', '=', 'di.despacho_id')
            ->join('ordenes as o',   'o.id', '=', 'di.orden_id')
            ->join('clientes as c',  'c.id', '=', 'o.cliente_id')
            ->where('d.conductor_id', $conductor->id)
            ->where('di.estado', 'entregado')
            ->selectRaw('di.id, o.id AS orden_id, c.nombre AS cliente, c.direccion, o.valor_total, di.entregado_at')
            ->orderByDesc('di.entregado_at')
            ->limit(15)
            ->get();

        return response()->json([
            'conductor'  => ['nombre' => $conductor->nombre],
            'periodo'    => ['desde' => $f['desde'], 'hasta' => $f['hasta']],
            'entregas'   => $entregas,
            'cobrado'    => $cobrado,
            'pendientes' => $pendientes,
            'tendencia'  => ['labels' => $labels, 'serie' => $serie],
            'recientes'  => $recientes,
        ]);
    }

    // ─── Perfil genérico (por columna + valor) ──────────────────────────────

    private function perfilPor(string $columna, int $valor, string $desde, string $hasta): array
    {
        $rango      = $this->rangoUtc($desde, $hasta);
        $esVendedor = $columna === 'vendedor_id';

        // Closure reutilizable: filtra órdenes del vendedor (principal + co-vendedor)
        $whereVendedor = function ($q) use ($valor) {
            $q->where('vendedor_id', $valor)
              ->orWhere(function ($q2) use ($valor) {
                  $q2->where('covendedor_id', $valor)->where('es_compartida', true);
              });
        };
        $whereVendedorO = function ($q) use ($valor) {
            $q->where('o.vendedor_id', $valor)
              ->orWhere(function ($q2) use ($valor) {
                  $q2->where('o.covendedor_id', $valor)->where('o.es_compartida', true);
              });
        };

        // El monto: para vendedor, las co-ventas cuentan a mitad; para tienda,
        // completo. Se filtra siempre por las órdenes de este vendedor/tienda.
        $montoExpr  = $esVendedor
            ? 'SUM(CASE WHEN o.es_compartida = 1 THEN p.monto / 2 ELSE p.monto END) as total'
            : 'SUM(p.monto) as total';
        $filtroVend = fn ($q) => $esVendedor
            ? $q->where($whereVendedorO)
            : $q->where("o.$columna", $valor);
        // Lo abonado a órdenes canceladas no cuenta (ESTADOS_FUERA_DE_REPORTES).
        $pagosBase  = fn () => $filtroVend(
            DB::table('pagos as p')->join('ordenes as o', 'o.id', '=', 'p.orden_id')
                ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
        );

        // Cobranza del período: TODO lo que entró en el rango, sin importar de
        // qué mes es la orden. Es flujo de caja.
        $cobranzaPeriodo = (float) $pagosBase()
            ->whereBetween('p.created_at', $rango)
            ->selectRaw($montoExpr)->value('total') ?? 0;

        // Cobrado DE LO VENDIDO EN EL PERÍODO: abonos de órdenes creadas dentro
        // del rango. Este es el que va pegado a "Total vendido" para que el
        // recuadro cuadre. Antes aquí iba la cobranza de arriba y salía "más
        // cobrado que vendido" cuando el mes recibía plata de órdenes viejas.
        $ingresos = (float) $pagosBase()
            ->whereBetween('o.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->selectRaw($montoExpr)->value('total') ?? 0;

        // Conteo de órdenes
        $ordBase = $esVendedor
            ? DB::table('ordenes')->where($whereVendedor)
            : DB::table('ordenes')->where($columna, $valor);

        // Las canceladas se cuentan aparte; el total es sin ellas.
        $ord = $ordBase->whereBetween('created_at', $rango)
            ->whereNotIn('estado', Orden::ESTADOS_NO_COMERCIALES)
            ->selectRaw('
                SUM(estado <> "cancelado")                      AS total,
                SUM(estado = "entregado")                       AS entregadas,
                SUM(estado NOT IN ("entregado","cancelado"))    AS pendientes,
                SUM(estado = "cancelado")                       AS canceladas
            ')->first();

        $entregadas     = (int) ($ord->entregadas ?? 0);
        $ordenesCreadas = (int) ($ord->total ?? 0);

        // Lo vendido en el período: el valor de las órdenes hechas dentro de él.
        // Antes se devolvía "ingresos + cartera" con la cartera sin filtro de
        // fecha, así que a cada persona se le sumaba toda la deuda que venía
        // arrastrando de meses anteriores y sus ventas salían infladas.
        $valorExpr = $esVendedor
            ? 'CASE WHEN o.es_compartida = 1 THEN ' . Orden::sqlValorSinEnvio('o') . ' / 2 ELSE ' . Orden::sqlValorSinEnvio('o') . ' END'
            : 'o.valor_total';

        $vendidoQ = DB::table('ordenes as o')
            ->whereBetween('o.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES);
        if ($esVendedor) $vendidoQ->where($whereVendedorO);
        else             $vendidoQ->where("o.$columna", $valor);

        $totalVendido = (float) (clone $vendidoQ)->selectRaw("SUM($valorExpr) as total")->value('total') ?? 0;

        // De qué es esa plata: venta, restauración o la serie con descuento.
        // Se pregunta sobre lo MISMO que ya se sumó, así que los tres cajones
        // dan justo el total de arriba (igual que en el Resumen de Reportes).
        $porTipo = (clone $vendidoQ)
            ->selectRaw(Orden::selectMontosPorTipo($valorExpr))
            ->selectRaw('
                SUM(CASE WHEN (' . Orden::sqlTipo() . ") = 'venta'        THEN 1 ELSE 0 END) AS ordenes_venta,
                SUM(CASE WHEN (" . Orden::sqlTipo() . ") = 'restauracion' THEN 1 ELSE 0 END) AS ordenes_restauracion,
                SUM(CASE WHEN (" . Orden::sqlTipo() . ") = 'fv2'          THEN 1 ELSE 0 END) AS ordenes_fv2
            ")
            ->first();

        // Por cobrar DE LO VENDIDO EN EL PERÍODO: el saldo de las órdenes
        // creadas en el rango. Es la otra mitad de "Total vendido" —vendido =
        // cobrado + por cobrar— y no la cartera viva de abajo, que es de
        // siempre. Sin esto el recuadro del vendedor no cuadraba como el del
        // Resumen.
        $saldoExpr = $esVendedor
            ? 'CASE WHEN o.es_compartida = 1 THEN v.saldo_pendiente / 2 ELSE v.saldo_pendiente END'
            : 'v.saldo_pendiente';
        $carteraPeriodoQ = DB::table('v_saldo_ordenes as v')
            ->join('ordenes as o', 'o.id', '=', 'v.orden_id')
            ->whereBetween('o.created_at', $rango)
            ->where('v.saldo_pendiente', '>', 0)
            ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES));
        if ($esVendedor) $carteraPeriodoQ->where($whereVendedorO);
        else             $carteraPeriodoQ->where("o.$columna", $valor);
        $carteraPeriodo = (float) $carteraPeriodoQ->selectRaw("SUM($saldoExpr) as total")->value('total') ?? 0;

        // Cartera: saldo vivo de hoy, a propósito sin filtro de fecha. Incluye
        // las entregadas que todavía deben — el mueble salió pero la plata se
        // sigue debiendo, y dejarlas fuera escondía deuda real.
        if ($esVendedor) {
            $cartera = (float) DB::table('v_saldo_ordenes as v')
                ->join('ordenes as o', 'o.id', '=', 'v.orden_id')
                ->where($whereVendedorO)
                ->where('v.saldo_pendiente', '>', 0)
                ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES))
                ->selectRaw('SUM(CASE WHEN o.es_compartida = 1 THEN v.saldo_pendiente / 2 ELSE v.saldo_pendiente END) as total')
                ->value('total') ?? 0;
        } else {
            $cartera = (float) DB::table('v_saldo_ordenes as v')
                ->join('ordenes as o', 'o.id', '=', 'v.orden_id')
                ->where("o.$columna", $valor)
                ->where('v.saldo_pendiente', '>', 0)
                ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES))
                ->sum('v.saldo_pendiente');
        }

        // Top productos
        $topBase = \App\Models\OrdenItem::vivos(DB::table('orden_items as oi'))
            ->join('ordenes as o',   'o.id',  '=', 'oi.orden_id')
            ->join('productos as p', 'p.id',  '=', 'oi.producto_id')
            ->whereBetween('o.created_at', $rango)
            ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES));

        if ($esVendedor) $topBase->where($whereVendedorO);
        else             $topBase->where("o.$columna", $valor);

        $topProductos = $topBase
            ->selectRaw('p.id, p.nombre, p.categoria, SUM(oi.cantidad) AS cantidad, SUM(oi.cantidad * oi.precio_unitario) AS valor_total')
            ->groupBy('p.id', 'p.nombre', 'p.categoria')
            ->orderByDesc('valor_total')->limit(5)->get();

        // Órdenes del período: las mismas que cuenta "N órdenes en el período"
        // y suman "Total vendido". Antes esto traía las últimas 5 sin filtro de
        // fecha, así que salían órdenes de otros meses y no cuadraba con el
        // número de arriba.
        $recientesBase = DB::table('ordenes as o')
            ->join('clientes as c', 'c.id', '=', 'o.cliente_id')
            ->leftJoin('v_saldo_ordenes as v', 'v.orden_id', '=', 'o.id')
            ->whereBetween('o.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES);

        if ($esVendedor) $recientesBase->where($whereVendedorO);
        else             $recientesBase->where("o.$columna", $valor);

        $ordenesRecientes = $recientesBase
            // serie/serie_numero: las FV2 no tienen numero_orden y sin esto se
            // mostrarían con el id interno de la tabla.
            ->selectRaw('o.id, o.numero_orden, o.serie, o.serie_numero, c.nombre AS cliente, o.estado, o.valor_total, COALESCE(v.saldo_pendiente, o.valor_total) AS saldo_pendiente, o.created_at, o.es_compartida')
            ->orderByDesc('o.created_at')->limit(50)->get();

        // Canales
        $canalesBase = DB::table('ordenes')
            ->whereBetween('created_at', $rango)
            ->whereNotIn('estado', Orden::ESTADOS_FUERA_DE_REPORTES);
        if ($esVendedor) $canalesBase->where($whereVendedor);
        else             $canalesBase->where($columna, $valor);

        $canales = $canalesBase->selectRaw('canal, COUNT(*) AS total')->groupBy('canal')->get();

        return [
            'dinero_vendido'     => $ingresos,          // lo cobrado DE las órdenes del período
            'cobranza_periodo'   => $cobranzaPeriodo,   // todo lo que entró en el rango (flujo de caja)
            'total_vendido'      => $totalVendido,
            'ordenes_creadas'    => $ordenesCreadas,
            'ordenes_entregadas' => $entregadas,
            'ordenes_pendientes' => (int) ($ord->pendientes ?? 0),
            'ordenes_canceladas' => (int) ($ord->canceladas ?? 0),
            // Cuánto vale una venta suya en promedio. Antes era
            // cobrado/entregadas, que marcaba $0 mientras no hubiera entregas.
            'ticket_promedio'    => $ordenesCreadas > 0 ? round($totalVendido / $ordenesCreadas) : 0,
            'cartera_pendiente'  => $cartera,
            // Saldo de lo vendido en el rango: con `dinero_vendido` suma
            // `total_vendido`. La deuda viva de siempre es `cartera_pendiente`.
            'cartera_periodo'    => $carteraPeriodo,
            // De qué tipo de orden viene lo vendido. Los tres suman
            // `total_vendido`.
            'por_tipo' => [
                'venta' => [
                    'monto'   => (float) ($porTipo->monto_venta ?? 0),
                    'ordenes' => (int)   ($porTipo->ordenes_venta ?? 0),
                ],
                'restauracion' => [
                    'monto'   => (float) ($porTipo->monto_restauracion ?? 0),
                    'ordenes' => (int)   ($porTipo->ordenes_restauracion ?? 0),
                ],
                'fv2' => [
                    'monto'   => (float) ($porTipo->monto_fv2 ?? 0),
                    'ordenes' => (int)   ($porTipo->ordenes_fv2 ?? 0),
                ],
            ],
            'top_productos'      => $topProductos,
            'ordenes_recientes'  => $ordenesRecientes,
            'canales'            => $canales,
        ];
    }

    // ─── Perfil individual por vendedor ─────────────────────────────────────

    /**
     * @param array{desde:string, hasta:string, desdeAnterior:string, hastaAnterior:string} $f  Lo que da parseFechas().
     */
    private function perfilVendedor(int $vendedorId, array $f): array
    {
        $desde = $f['desde']; $hasta = $f['hasta'];

        $vendedor = DB::table('usuarios as u')
            ->leftJoin('tiendas as t', 't.id', '=', 'u.tienda_default_id')
            ->where('u.id', $vendedorId)
            ->selectRaw('u.id, u.nombre, u.email, u.rol, t.nombre AS tienda, t.id AS tienda_id')
            ->first();

        $data = $this->perfilPor('vendedor_id', $vendedorId, $desde, $hasta);
        $data['vendedor'] = $vendedor;
        $data['periodo']  = ['desde' => $desde, 'hasta' => $hasta];

        // "% vs período anterior", como en el Resumen: se compara lo vendido
        // —lo que dice el número grande— contra el rango anterior de la misma
        // duración. Solo hace falta ese total, no el perfil entero de antes.
        $vendidoAnterior = $this->vendidoDeVendedor($vendedorId, $f['desdeAnterior'], $f['hastaAnterior']);
        $data['comparativa'] = [
            'vendido_anterior' => $vendidoAnterior,
            'variacion_pct'    => $vendidoAnterior > 0
                ? round(($data['total_vendido'] - $vendidoAnterior) / $vendidoAnterior * 100, 1)
                : null,
        ];

        // Meta mensual de la tienda del vendedor, del mes del período que se
        // está mirando (ver mesDeMeta)
        $mesActual  = $this->mesDeMeta($hasta);
        // La meta se arrastra: no hace falta volver a cargarla cada mes.
        $vigentes   = \App\Models\MetaTienda::vigentesEn($mesActual);

        // La tienda contra la que se mide NO es la de su ficha: es la del
        // equipo que cobra el pool (ver tiendaParaMetaDe). Antes se miraba
        // tienda_default_id, y a quien estaba cubriendo en otra sede, o vendía
        // desde otra tienda, le salía la meta y el "faltan" de una tienda que
        // no era la suya —distintos a los del reporte por tienda, que sí van
        // por donde entró la venta.
        $tiendaMeta = $this->tiendaParaMetaDe($vendedorId, $vendedor->tienda_id, $mesActual);
        $tiendaId   = $tiendaMeta['id'];
        $metaReg    = $tiendaId ? ($vigentes[$tiendaId] ?? null) : null;

        $meta = $metaReg ? (float) $metaReg->meta : null;

        // Lo mismo que ve la pantalla de comisiones, no una suma aparte.
        $data['meta_mes'] = [
            'tienda_id'    => $tiendaId,
            'tienda'       => $tiendaMeta['nombre'],
            'por_que'      => $tiendaMeta['por_que'],
        ] + $this->metaDelMes($tiendaId, $mesActual, $meta);

        return $data;
    }

    /**
     * Lo vendido por una persona en un rango: el valor de sus órdenes creadas
     * ahí, con la mitad de las compartidas (como principal o como covendedor).
     * Es el mismo "Total vendido" de perfilPor(), en una sola consulta.
     */
    private function vendidoDeVendedor(int $vendedorId, string $desde, string $hasta): float
    {
        return (float) DB::table('ordenes as o')
            ->whereBetween('o.created_at', $this->rangoUtc($desde, $hasta))
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->where(function ($q) use ($vendedorId) {
                $q->where('o.vendedor_id', $vendedorId)
                  ->orWhere(fn ($q2) => $q2->where('o.covendedor_id', $vendedorId)->where('o.es_compartida', true));
            })
            ->selectRaw('SUM(CASE WHEN o.es_compartida = 1 THEN ' . Orden::sqlValorSinEnvio('o') . ' / 2 ELSE ' . Orden::sqlValorSinEnvio('o') . ' END) AS total')
            ->value('total') ?? 0;
    }

    /**
     * Contra qué tienda se mide la meta de un vendedor este mes.
     *
     * La ficha del usuario (tienda_default_id) dice dónde suele estar, pero
     * la meta y el pool se pagan por la tienda donde de verdad está: si fue a
     * cubrir a otra sede, o se trasladó, ahí es donde le toca. Y si no está
     * en ningún equipo, manda donde entraron sus ventas del mes —que es lo
     * que el reporte por tienda le suma a esa tienda—. Solo al final se cae
     * a la ficha.
     *
     * @return array{id: ?int, nombre: ?string, por_que: string}
     */
    private function tiendaParaMetaDe(int $vendedorId, ?int $tiendaDefault, string $mes): array
    {
        $hoy = Carbon::now(self::TZ_NEGOCIO)->toDateString();

        // 1. Hoy está cubriendo en otra sede o se trasladó: ahí es donde está.
        $movimiento = DB::table('tienda_reemplazos')
            ->where('usuario_id', $vendedorId)
            // Un apoyo no cambia contra qué meta se mide: no entra a ningún reparto.
            ->where('tipo', '!=', \App\Models\TiendaReemplazo::APOYO)
            ->whereDate('desde', '<=', $hoy)
            ->where(fn ($q) => $q->whereNull('hasta')->orWhereDate('hasta', '>=', $hoy))
            ->orderByDesc('desde')
            ->first();
        if ($movimiento) {
            return $this->tiendaConNombre((int) $movimiento->tienda_id,
                $movimiento->tipo === \App\Models\TiendaReemplazo::TRASLADO ? 'trasladado a esta tienda' : 'cubriendo en esta tienda');
        }

        // 2. Es del equipo fijo de una tienda este mes.
        foreach (\App\Models\TiendaAsesor::vigentesEn($mes) as $tid => $gente) {
            if ($gente->contains(fn ($a) => (int) $a->vendedor_id === $vendedorId)) {
                return $this->tiendaConNombre((int) $tid, 'equipo de la tienda');
            }
        }

        // 3. Donde entraron sus ventas del mes (la misma fuente que la meta).
        $conMasVentas = DB::table('comisiones as c')
            ->join('ordenes as o', 'o.id', '=', 'c.orden_id')
            ->where('c.vendedor_id', $vendedorId)
            ->where('c.mes_venta', $mes)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->selectRaw('c.tienda_id, SUM(c.valor_orden) AS total')
            ->groupBy('c.tienda_id')
            ->orderByDesc('total')
            ->value('tienda_id');
        if ($conMasVentas) {
            return $this->tiendaConNombre((int) $conMasVentas, 'donde entraron sus ventas del mes');
        }

        // 4. Lo que dice su ficha.
        return $tiendaDefault
            ? $this->tiendaConNombre($tiendaDefault, 'tienda de su ficha')
            : ['id' => null, 'nombre' => null, 'por_que' => 'sin tienda'];
    }

    private function tiendaConNombre(int $tiendaId, string $porQue): array
    {
        return [
            'id'      => $tiendaId,
            'nombre'  => DB::table('tiendas')->where('id', $tiendaId)->value('nombre'),
            'por_que' => $porQue,
        ];
    }
}
