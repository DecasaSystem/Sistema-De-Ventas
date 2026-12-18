<?php

namespace App\Http\Controllers;

use App\Exports\ReporteExport;
use App\Models\Orden;
use App\Services\RangoFechas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class ReporteController extends Controller
{
    // ─── Endpoints JSON ───────────────────────────────────────────────────────

    /** GET /api/reportes/ventas?desde=&hasta=&tienda_id= */
    public function ventas(Request $request)
    {
        return response()->json($this->buildVentas($request));
    }

    /** GET /api/reportes/vendedores?desde=&hasta= */
    public function vendedores(Request $request)
    {
        return response()->json($this->buildVendedores($request));
    }

    /** GET /api/reportes/productos-top?tienda_id=&limit=10 */
    public function productosTop(Request $request)
    {
        return response()->json($this->buildProductosTop($request));
    }

    /** GET /api/reportes/pendientes */
    public function pendientes(Request $request)
    {
        return response()->json($this->buildPendientes($request));
    }

    /** GET /api/reportes/retrasos */
    public function retrasos(Request $request)
    {
        return response()->json($this->buildRetrasos($request));
    }

    /** GET /api/reportes/interesados?tienda_id=&desde=&hasta= */
    public function interesados(Request $request)
    {
        $tiendaId = $request->query('tienda_id');
        // Mismo caso que Canales: leer `desde`/`hasta` a pelo dejaba esta
        // pestaña sin filtrar, porque la pantalla manda `periodo` salvo cuando
        // se escribe un rango a mano. Se veían los interesados de siempre con
        // el botón de "Hoy" marcado.
        [$desde, $hasta] = $this->rango($request);

        // ── Leads activos (solo tipo=interesado) ──────────────────────────────
        $baseLeads = DB::table('clientes')->where('tipo', 'interesado');
        if ($tiendaId) $baseLeads->where('tienda_id', $tiendaId);

        $total  = (clone $baseLeads)->count();
        $nuevos = (clone $baseLeads)
            ->whereBetween('created_at', RangoFechas::utc($desde, $hasta))
            ->count();

        // Nuevos por día en período (para gráfica)
        $porDia = (clone $baseLeads)
            ->whereBetween('created_at', RangoFechas::utc($desde, $hasta))
            ->selectRaw('DATE(created_at) as fecha, COUNT(*) as total')
            ->groupByRaw('DATE(created_at)')
            ->orderBy('fecha')
            ->get();

        // ── Análisis de demanda: todos los que tienen categorias_interes ──────
        // Incluye interesados actuales + los que ya se convirtieron a oficial
        // para no perder el historial de qué preguntaban.
        $baseDemanda = DB::table('clientes')
            ->whereNotNull('categorias_interes')
            ->whereRaw("JSON_LENGTH(categorias_interes) > 0");
        if ($tiendaId) $baseDemanda->where('tienda_id', $tiendaId);

        // Categorías de interés: expandir JSON y contar
        $registros = (clone $baseDemanda)->pluck('categorias_interes');
        $categoriaConteo = [];
        foreach ($registros as $json) {
            foreach (json_decode($json ?? '[]', true) ?? [] as $cat) {
                $cat = trim($cat);
                if ($cat) $categoriaConteo[$cat] = ($categoriaConteo[$cat] ?? 0) + 1;
            }
        }
        arsort($categoriaConteo);
        $topCategorias = collect($categoriaConteo)
            ->map(fn($v, $k) => ['categoria' => $k, 'total' => $v])
            ->values();

        // Por tienda: clientes con categorias_interes registradas
        $porTienda = DB::table('clientes as c')
            ->join('tiendas as t', 't.id', '=', 'c.tienda_id')
            ->whereNotNull('c.categorias_interes')
            ->whereRaw("JSON_LENGTH(c.categorias_interes) > 0")
            ->when($tiendaId, fn($q) => $q->where('c.tienda_id', $tiendaId))
            ->selectRaw('t.id as tienda_id, t.nombre as tienda, COUNT(*) as total')
            ->groupBy('t.id', 't.nombre')
            ->orderByDesc('total')
            ->get()
            ->map(function ($tienda) {
                $cats = DB::table('clientes')
                    ->whereNotNull('categorias_interes')
                    ->whereRaw("JSON_LENGTH(categorias_interes) > 0")
                    ->where('tienda_id', $tienda->tienda_id)
                    ->pluck('categorias_interes');
                $conteo = [];
                foreach ($cats as $json) {
                    foreach (json_decode($json ?? '[]', true) ?? [] as $cat) {
                        $cat = trim($cat);
                        if ($cat) $conteo[$cat] = ($conteo[$cat] ?? 0) + 1;
                    }
                }
                arsort($conteo);
                $tienda->top_categorias = collect($conteo)
                    ->map(fn($v, $k) => ['categoria' => $k, 'total' => $v])
                    ->values()
                    ->take(5);
                return $tienda;
            });

        // Por canal de captación (solo leads activos)
        $porCanal = (clone $baseLeads)
            ->selectRaw("COALESCE(canal_pref, 'sin_definir') as canal, COUNT(*) as total")
            ->groupBy('canal')
            ->orderByDesc('total')
            ->get();

        return response()->json([
            'total'           => $total,
            'nuevos_periodo'  => $nuevos,
            'periodo'         => ['desde' => $desde, 'hasta' => $hasta],
            'top_categorias'  => $topCategorias,
            'por_tienda'      => $porTienda,
            'por_canal'       => $porCanal,
            'por_dia'         => $porDia,
        ]);
    }

    // ─── Export Excel ─────────────────────────────────────────────────────────

    /** GET /api/reportes/exportar?tipo=ventas&desde=&hasta= */
    public function exportar(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'tipo' => 'required|in:ventas,vendedores,productos-top,pendientes,retrasos',
        ]);

        // La comparación entre vendedores es de supervisores, como en la
        // pantalla: por aquí cualquiera bajaba lo vendido por todos.
        if ($data['tipo'] === 'vendedores' && $user->rol !== 'supervisor') {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        // Quien no es supervisor solo exporta sus propios datos
        $vendedorId = $user->rol !== 'supervisor' ? $user->id : null;

        [$rows, $headings, $filename, $title, $totals, $meta] = match ($data['tipo']) {
            'ventas'        => $this->rowsVentas($request, $vendedorId),
            'vendedores'    => $this->rowsVendedores($request),
            'productos-top' => $this->rowsProductosTop($request, $vendedorId),
            // Quién ve cuál lo decide Cartera (el vendedor, su tienda).
            'pendientes'    => $this->rowsPendientes($request),
            'retrasos'      => $this->rowsRetrasos($request),
        };

        return Excel::download(
            new ReporteExport(collect($rows), $headings, $title ?? '', $totals ?? [], $meta ?? ''),
            $filename
        );
    }

    /** GET /api/reportes/canales?desde=&hasta=&tienda_id= */
    public function canalVentas(Request $request)
    {
        [$desde, $hasta] = $this->rango($request);
        $tiendaId = $request->query('tienda_id');

        $filas = DB::table('ordenes as o')
            ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES))
            ->whereBetween('o.created_at', RangoFechas::utc($desde, $hasta))
            ->when($tiendaId, fn($q) => $q->where('o.tienda_id', $tiendaId))
            ->selectRaw('
                COALESCE(o.canal, "otro")  AS canal,
                COUNT(*)                   AS total_ordenes,
                SUM(' . Orden::sqlValorSinEnvio('o') . ') AS valor_bruto
            ')
            ->groupBy('o.canal')
            ->orderByDesc('total_ordenes')
            ->get();

        $totalOrdenes = $filas->sum('total_ordenes');
        $totalValor   = $filas->sum('valor_bruto');

        $data = $filas->map(fn($f) => [
            'canal'          => $f->canal,
            'total_ordenes'  => (int) $f->total_ordenes,
            'valor_bruto'    => (float) $f->valor_bruto,
            'pct_ordenes'    => $totalOrdenes > 0 ? round($f->total_ordenes / $totalOrdenes * 100, 1) : 0,
            'pct_valor'      => $totalValor   > 0 ? round($f->valor_bruto   / $totalValor   * 100, 1) : 0,
        ]);

        return response()->json([
            'desde'         => $desde,
            'hasta'         => $hasta,
            'total_ordenes' => $totalOrdenes,
            'total_valor'   => $totalValor,
            'por_canal'     => $data,
        ]);
    }

    /** GET /api/reportes/resumen-mensual */
    public function resumenMensual()
    {
        $hoy   = RangoFechas::hoy();
        $desde = $hoy->copy()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $hasta = $hoy->copy()->subMonthNoOverflow()->endOfMonth()->toDateString();

        $general = \App\Models\OrdenItem::vivos(DB::table('orden_items as oi'))
            ->leftJoin('productos as p', 'p.id', '=', 'oi.producto_id')
            ->join('ordenes as o',   'o.id', '=', 'oi.orden_id')
            ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES))
            ->whereBetween('o.created_at', RangoFechas::utc($desde, $hasta))
            ->selectRaw('
                p.id               AS producto_id,
                COALESCE(p.nombre, oi.nombre_custom, "Producto personalizado") AS nombre,
                COALESCE(p.categoria, oi.categoria_custom, "personalizado")    AS categoria,
                SUM(oi.cantidad)                       AS total_unidades,
                SUM(oi.cantidad * oi.precio_unitario)  AS total_valor
            ')
            ->groupBy('p.id', DB::raw('COALESCE(p.nombre, oi.nombre_custom, "Producto personalizado")'), DB::raw('COALESCE(p.categoria, oi.categoria_custom, "personalizado")'))
            ->orderByDesc('total_unidades')
            ->limit(20)
            ->get();

        $rawPorTienda = \App\Models\OrdenItem::vivos(DB::table('orden_items as oi'))
            ->leftJoin('productos as p', 'p.id', '=', 'oi.producto_id')
            ->join('ordenes as o',   'o.id', '=', 'oi.orden_id')
            ->join('tiendas as t',   't.id', '=', 'o.tienda_id')
            ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES))
            ->whereBetween('o.created_at', RangoFechas::utc($desde, $hasta))
            ->selectRaw('
                o.tienda_id,
                t.nombre           AS tienda_nombre,
                p.id               AS producto_id,
                COALESCE(p.nombre, oi.nombre_custom, "Producto personalizado") AS nombre,
                COALESCE(p.categoria, oi.categoria_custom, "personalizado")    AS categoria,
                SUM(oi.cantidad)                       AS total_unidades,
                SUM(oi.cantidad * oi.precio_unitario)  AS total_valor
            ')
            ->groupBy('o.tienda_id', 't.nombre', 'p.id', DB::raw('COALESCE(p.nombre, oi.nombre_custom, "Producto personalizado")'), DB::raw('COALESCE(p.categoria, oi.categoria_custom, "personalizado")'))
            ->orderByDesc('total_unidades')
            ->get();

        $porTienda = $rawPorTienda
            ->groupBy('tienda_id')
            ->map(function ($items) {
                $first = $items->first();
                return [
                    'tienda_id'     => $first->tienda_id,
                    'tienda_nombre' => $first->tienda_nombre,
                    'top'           => $items->values()->take(10),
                ];
            })
            ->values();

        $meses   = ['Enero','Febrero','Marzo','Abril','Mayo','Junio',
                    'Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];
        $mesAnterior = $hoy->copy()->subMonthNoOverflow();
        $mesLabel    = $meses[(int) $mesAnterior->format('n') - 1] . ' ' . $mesAnterior->format('Y');

        return response()->json([
            'mes'        => $mesLabel,
            'desde'      => $desde,
            'hasta'      => $hasta,
            'general'    => $general,
            'por_tienda' => $porTienda,
        ]);
    }

    /** GET /api/reportes/resumen-mensual/exportar */
    public function exportarResumenMensual()
    {
        $hoy   = RangoFechas::hoy();
        $desde = $hoy->copy()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $hasta = $hoy->copy()->subMonthNoOverflow()->endOfMonth()->toDateString();

        $general = \App\Models\OrdenItem::vivos(DB::table('orden_items as oi'))
            ->leftJoin('productos as p', 'p.id', '=', 'oi.producto_id')
            ->join('ordenes as o',   'o.id', '=', 'oi.orden_id')
            ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES))
            ->whereBetween('o.created_at', RangoFechas::utc($desde, $hasta))
            ->selectRaw('"TOP GENERAL" AS seccion,
                COALESCE(p.nombre, oi.nombre_custom, "Producto personalizado") AS nombre,
                COALESCE(p.categoria, oi.categoria_custom, "personalizado")    AS categoria,
                SUM(oi.cantidad) AS total_unidades,
                SUM(oi.cantidad * oi.precio_unitario) AS total_valor')
            ->groupBy('p.id', DB::raw('COALESCE(p.nombre, oi.nombre_custom, "Producto personalizado")'), DB::raw('COALESCE(p.categoria, oi.categoria_custom, "personalizado")'))
            ->orderByDesc('total_unidades')
            ->limit(20)
            ->get();

        $porTiendaRaw = \App\Models\OrdenItem::vivos(DB::table('orden_items as oi'))
            ->leftJoin('productos as p', 'p.id', '=', 'oi.producto_id')
            ->join('ordenes as o',   'o.id', '=', 'oi.orden_id')
            ->join('tiendas as t',   't.id', '=', 'o.tienda_id')
            ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES))
            ->whereBetween('o.created_at', RangoFechas::utc($desde, $hasta))
            ->selectRaw('t.nombre AS seccion, t.id AS tienda_id,
                COALESCE(p.nombre, oi.nombre_custom, "Producto personalizado") AS nombre,
                COALESCE(p.categoria, oi.categoria_custom, "personalizado")    AS categoria,
                SUM(oi.cantidad) AS total_unidades,
                SUM(oi.cantidad * oi.precio_unitario) AS total_valor')
            ->groupBy('o.tienda_id', 't.id', 't.nombre', 'p.id', DB::raw('COALESCE(p.nombre, oi.nombre_custom, "Producto personalizado")'), DB::raw('COALESCE(p.categoria, oi.categoria_custom, "personalizado")'))
            ->orderBy('t.nombre')
            ->orderByDesc('total_unidades')
            ->get();

        $porTiendaTop10 = $porTiendaRaw->groupBy('tienda_id')
            ->flatMap(fn($items) => $items->take(10));

        $rows = $general->concat($porTiendaTop10)->map(fn($r) => [
            $r->seccion,
            $r->nombre,
            $r->categoria ?? '',
            $r->total_unidades,
            number_format($r->total_valor, 2, '.', ''),
        ]);

        $meses    = ['Enero','Febrero','Marzo','Abril','Mayo','Junio',
                     'Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];
        $mesAnterior = $hoy->copy()->subMonthNoOverflow();
        $mesLabel    = $meses[(int) $mesAnterior->format('n') - 1] . ' ' . $mesAnterior->format('Y');

        return Excel::download(
            new ReporteExport(
                $rows,
                ['Sección / Tienda', 'Producto', 'Categoría', 'Unidades Vendidas', 'Valor Total (COP)'],
                "Resumen Mensual {$mesLabel}",
                [],
                $this->metaStr($desde, $hasta),
            ),
            "resumen_mensual_{$desde}.xlsx"
        );
    }

    // ─── Data builders (JSON) ─────────────────────────────────────────────────

    /** Cómo se parte la plata por tipo de orden. La regla vive en el modelo. */
    private static function selectPorTipo(string $monto): string
    {
        return Orden::selectMontosPorTipo($monto);
    }

    private function buildVentas(Request $r): array
    {
        [$desde, $hasta] = $this->rango($r);
        $tiendaId = $r->query('tienda_id');

        // La plata cuenta con las canceladas (Orden::ESTADOS_FUERA_DE_LO_COBRADO):
        // el anticipo el día que entró y la devolución el día que salió. Lo
        // de las ÓRDENES (cuántas, valor, ticket) sigue sin ellas: no son venta.
        $base = DB::table('pagos as p')
            ->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->whereBetween('p.created_at', RangoFechas::utc($desde, $hasta))
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_LO_COBRADO)
            ->when($tiendaId, fn($q) => $q->where('o.tienda_id', $tiendaId));
        $baseVentas = (clone $base)->where('o.estado', '!=', 'cancelado');

        $resumen = (clone $base)
            ->selectRaw('
                COUNT(DISTINCT CASE WHEN o.estado <> \'cancelado\' THEN o.id END) AS total_ordenes,
                SUM(p.monto)          AS total_cobrado,
            ' . self::selectPorTipo('p.monto'))
            ->first();

        // El valor de las órdenes se cuenta una vez cada una. Salía del mismo
        // join con pagos, así que una orden con tres abonos sumaba su valor
        // tres veces: el "valor bruto" y el ticket promedio salían inflados.
        $valores = DB::table('ordenes as o')
            ->whereIn('o.id', (clone $baseVentas)->select('o.id')->distinct())
            ->selectRaw('SUM(' . Orden::sqlValorSinEnvio('o') . ') AS valor_bruto, AVG(' . Orden::sqlValorSinEnvio('o') . ') AS ticket_promedio')
            ->first();

        $resumen->valor_bruto     = $valores->valor_bruto ?? 0;
        $resumen->ticket_promedio = $valores->ticket_promedio ?? 0;

        // Cuántas órdenes de cada tipo, para poder leer el desglose junto a la
        // plata ("tres restauraciones por $2.000.000").
        //
        // En una sola fila y sin GROUP BY: agrupar por el CASE —o por su
        // alias— lo rechaza MySQL con only_full_group_by, que no lo reconoce
        // como dependencia funcional y pide meter `serie` en el GROUP BY. El
        // DISTINCT sigue haciendo falta porque el join con pagos repite la
        // orden una vez por abono.
        $tipo = Orden::sqlTipo();
        $ordenesPorTipo = (clone $baseVentas)->selectRaw("
            COUNT(DISTINCT CASE WHEN ($tipo) = 'venta'        THEN o.id END) AS venta,
            COUNT(DISTINCT CASE WHEN ($tipo) = 'restauracion' THEN o.id END) AS restauracion,
            COUNT(DISTINCT CASE WHEN ($tipo) = 'fv2'          THEN o.id END) AS fv2
        ")->first();

        $resumen->ordenes_venta        = (int) ($ordenesPorTipo->venta ?? 0);
        $resumen->ordenes_restauracion = (int) ($ordenesPorTipo->restauracion ?? 0);
        $resumen->ordenes_fv2          = (int) ($ordenesPorTipo->fv2 ?? 0);

        $porDia = (clone $base)
            ->orderBy('p.created_at')
            ->get(['p.created_at', 'p.monto'])
            // El día de Colombia, no el de la base (UTC).
            ->groupBy(fn ($p) => \Illuminate\Support\Carbon::parse($p->created_at, 'UTC')->setTimezone(RangoFechas::TZ_NEGOCIO)->toDateString())
            ->map(fn ($ps, $fecha) => ['fecha' => $fecha, 'monto' => round((float) $ps->sum('monto'), 2)])
            ->values();

        $porTienda = (clone $base)
            ->join('tiendas as t', 't.id', '=', 'o.tienda_id')
            ->selectRaw('t.nombre AS tienda, SUM(p.monto) AS monto, ' . self::selectPorTipo('p.monto'))
            ->groupBy('t.id', 't.nombre')
            ->orderByDesc('monto')
            ->get();

        return compact('resumen', 'porDia', 'porTienda') + ['desde' => $desde, 'hasta' => $hasta];
    }

    private function buildVendedores(Request $r): array
    {
        [$desde, $hasta] = $this->rango($r);

        $rango = RangoFechas::utc($desde, $hasta);

        return DB::table('usuarios as u')
            // Las canceladas se quedan fuera del join: ni cuentan como orden
            // ni lo abonado a ellas como cobrado.
            ->leftJoin('ordenes as o', fn($j) => $j
                ->on('o.vendedor_id', '=', 'u.id')
                ->whereBetween('o.created_at', $rango)
                ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            )
            ->leftJoin('pagos as p', 'p.orden_id', '=', 'o.id')
            ->whereIn('u.rol', ['vendedor', 'supervisor'])
            ->where('u.activo', true)
            ->selectRaw('
                u.id            AS vendedor_id,
                u.nombre        AS vendedor,
                u.rol           AS rol,
                COUNT(DISTINCT o.id)  AS total_ordenes,
                COALESCE(SUM(p.monto), 0)  AS total_cobrado,
            ' . self::selectPorTipo('p.monto'))
            // El ticket promedio, aparte: en esta consulta cada orden aparece
            // una vez por cada pago, así que un AVG sobre ella daba el
            // promedio pesado por cuántos abonos hizo cada cliente.
            ->selectSub(
                DB::table('ordenes as o2')
                    ->whereColumn('o2.vendedor_id', 'u.id')
                    ->whereBetween('o2.created_at', $rango)
                    ->whereNotIn('o2.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
                    ->selectRaw('COALESCE(AVG(' . Orden::sqlValorSinEnvio('o2') . '), 0)'),
                'ticket_promedio'
            )
            ->groupBy('u.id', 'u.nombre', 'u.rol')
            ->orderByDesc('total_cobrado')
            ->get()
            ->toArray();
    }

    private function buildProductosTop(Request $r): array
    {
        [$desde, $hasta] = $this->rango($r);
        $tiendaId = $r->query('tienda_id');
        $limit    = min((int) ($r->query('limit', 10)), 50);

        return \App\Models\OrdenItem::vivos(DB::table('orden_items as oi'))
            ->leftJoin('productos as p', 'p.id', '=', 'oi.producto_id')
            ->join('ordenes as o', 'o.id', '=', 'oi.orden_id')
            ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES))
            ->whereBetween('o.created_at', RangoFechas::utc($desde, $hasta))
            ->when($tiendaId, fn($q) => $q->where('o.tienda_id', $tiendaId))
            ->selectRaw('
                p.id               AS producto_id,
                COALESCE(p.nombre, oi.nombre_custom, "Producto personalizado") AS nombre,
                COALESCE(p.categoria, oi.categoria_custom, "personalizado")    AS categoria,
                SUM(oi.cantidad)                         AS total_unidades,
                SUM(oi.cantidad * oi.precio_unitario)    AS total_valor
            ')
            ->groupBy('p.id', DB::raw('COALESCE(p.nombre, oi.nombre_custom, "Producto personalizado")'), DB::raw('COALESCE(p.categoria, oi.categoria_custom, "personalizado")'))
            ->orderByDesc('total_unidades')
            ->limit($limit)
            ->get()
            ->toArray();
    }

    private function buildPendientes(Request $r): array
    {
        $tiendaId = $r->query('tienda_id');

        return DB::table('ordenes as o')
            ->join('clientes as c',  'c.id',  '=', 'o.cliente_id')
            ->join('usuarios as u',  'u.id',  '=', 'o.vendedor_id')
            ->join('tiendas as t',   't.id',  '=', 'o.tienda_id')
            ->leftJoin('pagos as p', 'p.orden_id', '=', 'o.id')
            ->whereNotIn('o.estado', array_merge(['entregado', 'cancelado'], Orden::ESTADOS_NO_COMERCIALES))
            ->when($tiendaId, fn($q) => $q->where('o.tienda_id', $tiendaId))
            ->selectRaw('
                o.id            AS orden_id,
                o.estado,
                o.valor_total,
                o.created_at,
                c.nombre        AS cliente,
                c.telefono,
                u.nombre        AS vendedor,
                t.nombre        AS tienda,
                COALESCE(SUM(p.monto), 0)                       AS total_pagado,
                o.valor_total - COALESCE(SUM(p.monto), 0)       AS saldo_pendiente
            ')
            ->groupBy('o.id', 'o.estado', 'o.valor_total', 'o.created_at',
                      'c.nombre', 'c.telefono', 'u.nombre', 't.nombre')
            ->orderByDesc('o.created_at')
            ->get()
            ->toArray();
    }

    /**
     * Las órdenes atrasadas hoy (no dependen del período).
     *
     * Además de cuánto llevan de atraso, cada fila dice de qué tipo es (venta,
     * restauración o FV2, con Orden::sqlTipo), cuánto vale, por qué cuenta
     * como atrasada y en qué van sus piezas en el taller: con eso Reportes →
     * Producción pinta sus gráficas. Con `tienda_id` (no vendedor) y
     * `tipo_orden` se filtra igual la pantalla y el Excel.
     */
    private function buildRetrasos(Request $request): array
    {
        $user = $request->user();
        $vendedorId = $user->rol !== 'supervisor' ? $user->id : null;
        $tiendaId   = $vendedorId ? null : $request->query('tienda_id');
        $tipoOrden  = $request->query('tipo_orden');
        $sqlTipo    = Orden::sqlTipo('o');

        // Solo cuenta lo que al cliente todavía le falta (Orden::estaAtrasada):
        // en una entrega parcial, la base y las sillas que ya salieron no dejan
        // atrasada la orden por el sofá que quedó para enero (#1328, 2026-12-07).
        // Antes se tomaba la fecha más vieja de TODOS los productos y piezas.
        // "Hoy" en Bogotá: CURDATE() de la base es UTC y desde las 7 p. m. ya
        // era mañana.
        $hoy       = DB::getPdo()->quote(\App\Services\RangoFechas::hoyTexto());
        $falta     = 'oi.devuelto_en IS NULL AND oi.cantidad > COALESCE(oi.cantidad_entregada, 0)';
        $fechaItem = "MIN(CASE WHEN {$falta} THEN oi.fecha_entrega_prom END)";
        $fechaPza  = "MIN(CASE WHEN {$falta} AND pr.estado NOT IN ('entregado', 'cancelado') THEN pr.fecha_compromiso END)";
        $retrasada = "MAX(CASE WHEN {$falta} AND pr.estado = 'retrasado' THEN 1 ELSE 0 END)";

        $filas = DB::table('ordenes as o')
            ->join('clientes as c',         'c.id',            '=', 'o.cliente_id')
            ->join('usuarios as u',         'u.id',            '=', 'o.vendedor_id')
            ->join('tiendas as t',          't.id',            '=', 'o.tienda_id')
            ->leftJoin('orden_items as oi', 'oi.orden_id',     '=', 'o.id')
            ->leftJoin('produccion as pr',  'pr.orden_item_id','=', 'oi.id')
            ->whereNotIn('o.estado', array_merge(['entregado', 'cancelado'], Orden::ESTADOS_NO_COMERCIALES))
            ->when($vendedorId, fn($q) => $q->where('o.vendedor_id', $vendedorId))
            ->when($tiendaId, fn($q) => $q->where('o.tienda_id', $tiendaId))
            ->when(in_array($tipoOrden, ['venta', 'restauracion', 'fv2'], true),
                fn($q) => $q->whereRaw("({$sqlTipo}) = ?", [$tipoOrden]))
            ->groupBy('o.id', 'o.numero_orden', 'o.serie', 'o.serie_numero', 'o.numero_anulado', 'o.cotizacion_numero',
                      'o.valor_total', 'c.nombre', 'c.telefono', 'u.nombre', 't.nombre', 'o.estado', 'o.created_at')
            ->havingRaw("
                ({$fechaPza} IS NOT NULL AND {$fechaPza} < {$hoy})
                OR {$retrasada} = 1
                OR ({$fechaItem} IS NOT NULL AND {$fechaItem} < {$hoy})
                OR (COALESCE({$fechaPza}, {$fechaItem}) IS NULL
                    AND o.created_at < DATE_SUB({$hoy}, INTERVAL 30 DAY))
            ")
            ->selectRaw('
                o.id                  AS orden_id,
                o.numero_orden,
                o.serie,
                o.serie_numero,
                c.nombre              AS cliente,
                c.telefono,
                u.nombre              AS vendedor,
                t.nombre              AS tienda,
                o.estado,
                o.created_at,
                COALESCE(' . $fechaPza . ', ' . $fechaItem . ') AS fecha_compromiso,
                CASE
                    WHEN COALESCE(' . $fechaPza . ', ' . $fechaItem . ') IS NOT NULL
                    THEN DATEDIFF(' . $hoy . ', COALESCE(' . $fechaPza . ', ' . $fechaItem . '))
                    ELSE DATEDIFF(' . $hoy . ', DATE_ADD(DATE(o.created_at), INTERVAL 30 DAY))
                END                   AS dias_retraso,
                COUNT(DISTINCT oi.id) AS items_count,
                o.numero_anulado,
                o.cotizacion_numero,
                o.valor_total,
                (' . $sqlTipo . ') AS tipo,
                ' . $retrasada . ' AS marcada_retrasada,
                COUNT(DISTINCT CASE WHEN pr.estado = "pendiente" THEN pr.id END) AS piezas_sin_empezar,
                COUNT(DISTINCT CASE WHEN pr.estado IN ("en_proceso", "retrasado") THEN pr.id END) AS piezas_en_proceso,
                COUNT(DISTINCT CASE WHEN pr.estado IN ("listo", "pendiente_despachador", "entregado") THEN pr.id END) AS piezas_listas
            ')
            ->orderByDesc('dias_retraso')
            ->get();

        // El número que tiene en papel (#2567, R-1098, FV2-45), como en la cartera.
        foreach ($filas as $f) {
            $f->referencia = (new Orden)->forceFill([
                'estado'            => $f->estado,
                'numero_orden'      => $f->numero_orden,
                'serie'             => $f->serie,
                'serie_numero'      => $f->serie_numero,
                'numero_anulado'    => $f->numero_anulado,
                'cotizacion_numero' => $f->cotizacion_numero,
            ])->referencia;
            $f->tipo              = $f->tipo ?: 'venta';
            $f->valor_total       = (float) $f->valor_total;
            $f->dias_retraso      = (int) $f->dias_retraso;
            $f->items_count       = (int) $f->items_count;
            $f->marcada_retrasada = (bool) $f->marcada_retrasada;
            foreach (['piezas_sin_empezar', 'piezas_en_proceso', 'piezas_listas'] as $k) {
                $f->{$k} = (int) $f->{$k};
            }
        }

        return $filas->toArray();
    }

    // ─── Row builders (Excel flat arrays) ────────────────────────────────────

    private function rowsVentas(Request $r, ?int $vendedorId = null): array
    {
        [$desde, $hasta] = $this->rango($r);
        $tiendaId = $r->query('tienda_id');

        $rows = DB::table('pagos as p')
            ->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->leftJoin('clientes as c', 'c.id', '=', 'o.cliente_id')
            // La tienda que recibió la plata, como en el Resumen.
            ->leftJoin('tiendas as t', fn ($j) => $j->whereRaw('t.id = COALESCE(p.tienda_id, o.tienda_id)'))
            // La venta es de quien la vendió, no de quien registró el abono (los
            // $180.000 de la #4368, de Martha, salían a nombre de Juan David).
            ->leftJoin('usuarios as u', 'u.id', '=', 'o.vendedor_id')
            ->leftJoin('usuarios as reg', 'reg.id', '=', 'p.vendedor_id')
            ->whereBetween('p.created_at', RangoFechas::utc($desde, $hasta))
            // Igual que buildVentas: el Excel tiene que cuadrar con la
            // pantalla. Lo de una persona, sin canceladas (no es venta suya).
            ->whereNotIn('o.estado', $vendedorId ? Orden::ESTADOS_FUERA_DE_REPORTES : Orden::ESTADOS_FUERA_DE_LO_COBRADO)
            ->when($tiendaId, fn($q) => $q->whereRaw('COALESCE(p.tienda_id, o.tienda_id) = ?', [$tiendaId]))
            ->when($vendedorId, fn($q) => $q->where('o.vendedor_id', $vendedorId))
            ->select(
                'p.created_at as fecha',
                'o.id as orden_id',
                'c.nombre as cliente',
                't.nombre as tienda',
                'u.nombre as vendedor',
                'reg.nombre as registro',
                'o.numero_orden', 'o.serie', 'o.serie_numero',
                'o.estado',
                'o.valor_total',
                'p.tipo',
                'p.metodo',
                'p.monto',
                'p.referencia'
            )
            ->orderBy('p.created_at')
            ->get()
            ->map(fn($r) => [
                \Illuminate\Support\Carbon::parse($r->fecha, 'UTC')->setTimezone(RangoFechas::TZ_NEGOCIO)->format('Y-m-d H:i'),
                // El número que la gente conoce, no el id interno.
                $r->serie && $r->serie_numero ? "{$r->serie}-{$r->serie_numero}" : ($r->numero_orden ?? "id {$r->orden_id}"),
                $r->cliente ?? '', $r->tienda ?? '', $r->vendedor ?? '', $this->estadoLabel($r->estado),
                number_format($r->valor_total, 0, '.', ','),
                $r->tipo, $r->metodo,
                number_format($r->monto, 0, '.', ','),
                $r->referencia ?? '', $r->registro ?? '',
            ]);

        $totalMonto = $rows->sum(fn($r) => (float) str_replace(',', '', $r[9]));

        $totals = [
            '', '', '', '', 'TOTALES', '',
            '', '', '',
            number_format($totalMonto, 0, '.', ','),
            '', '',
        ];

        $headings = [
            'Fecha', 'Orden', 'Cliente', 'Tienda', 'Vendedor',
            'Estado', 'Valor Orden', 'Tipo Pago', 'Método', 'Monto (COP)', 'Referencia', 'Registró el pago'
        ];

        return [
            $rows,
            $headings,
            "ventas_{$desde}_{$hasta}.xlsx",
            "Ventas {$desde} al {$hasta}",
            $totals,
            $this->metaStr($desde, $hasta, $r->query('tienda_id')),
        ];
    }

    private function estadoLabel(string $estado): string
    {
        return match ($estado) {
            'pendiente_anticipo' => 'Pte. Anticipo',
            'en_produccion'      => 'En Producción',
            'listo_entrega'      => 'Listo Entrega',
            'entregado'          => 'Entregado',
            'cancelado'          => 'Cancelado',
            default              => $estado,
        };
    }

    private function rowsVendedores(Request $r): array
    {
        [$desde, $hasta] = $this->rango($r);

        // Lo mismo que la pestaña Vendedores de la pantalla. Tenía su propia
        // cuenta: lo cobrado DE LO VENDIDO en el mes, así que un abono de una
        // venta vieja (la diferencia de un cambio) no salía, y la compartida se
        // contaba entera a uno solo.
        $rows = collect(app(StatsController::class)->vendedores($r)->getData(true))->map(fn($v) => [
            $v['nombre'], $v['ordenes_totales'],
            number_format($v['total_vendido'], 2, '.', ''),
            number_format($v['ingresos'], 2, '.', ''),
            number_format($v['ticket_promedio'], 2, '.', ''),
        ]);

        return [
            $rows,
            ['Vendedor', 'Total Órdenes', 'Total Vendido (COP)', 'Cobrado en el período (COP)', 'Ticket Promedio (COP)'],
            "vendedores_{$desde}_{$hasta}.xlsx",
            "Vendedores {$desde} al {$hasta}",
            [],
            $this->metaStr($desde, $hasta),
        ];
    }

    private function rowsProductosTop(Request $r, ?int $vendedorId = null): array
    {
        [$desde, $hasta] = $this->rango($r);
        $tiendaId = $r->query('tienda_id');
        $clase    = \App\Models\OrdenItem::CLASE_REPORTE_SQL;
        $etiquetas = [
            'catalogo'        => 'Catálogo',
            'personalizado'   => 'Personalizado',
            'diseno_especial' => 'Diseño nuevo',
            'producto_unico'  => 'Mueble único',
            'restauracion'    => 'Restauración',
        ];
        $filtroClase = $r->query('clase');

        $rows = \App\Models\OrdenItem::vivos(DB::table('orden_items as oi'))
            ->leftJoin('productos as p', 'p.id', '=', 'oi.producto_id')
            ->join('ordenes as o',   'o.id', '=', 'oi.orden_id')
            ->join('tiendas as t',   't.id', '=', 'o.tienda_id')
            ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES))
            ->whereBetween('o.created_at', RangoFechas::utc($desde, $hasta))
            ->when($tiendaId, fn($q) => $q->where('o.tienda_id', $tiendaId))
            ->when($vendedorId, fn($q) => $q->where('o.vendedor_id', $vendedorId))
            ->when($filtroClase === 'especiales', fn($q) => $q->whereRaw("{$clase} <> 'catalogo'"))
            ->when(isset($etiquetas[$filtroClase]), fn($q) => $q->whereRaw("{$clase} = ?", [$filtroClase]))
            ->selectRaw("
                COALESCE(p.nombre, oi.nombre_custom, 'Producto personalizado') AS nombre,
                t.nombre            AS tienda,
                COALESCE(p.categoria, oi.categoria_custom, 'personalizado')    AS categoria,
                {$clase}            AS clase,
                SUM(oi.cantidad)                        AS total_unidades,
                SUM(oi.cantidad * oi.precio_unitario)   AS total_valor
            ")
            ->groupBy('p.id', DB::raw("COALESCE(p.nombre, oi.nombre_custom, 'Producto personalizado')"), DB::raw("COALESCE(p.categoria, oi.categoria_custom, 'personalizado')"), DB::raw($clase), 't.id', 't.nombre')
            ->orderByDesc('total_unidades')
            ->limit(200)
            ->get()
            ->map(fn($p) => [
                $p->nombre, $etiquetas[$p->clase] ?? $p->clase, $p->tienda, $p->categoria, $p->total_unidades,
                number_format($p->total_valor, 2, '.', ''),
            ]);

        return [
            $rows,
            ['Producto', 'Tipo', 'Tienda', 'Categoría', 'Unidades Vendidas', 'Valor Total (COP)'],
            "productos_top_{$desde}_{$hasta}.xlsx",
            "Top Productos {$desde} al {$hasta}",
            [],
            $this->metaStr($desde, $hasta, $tiendaId),
        ];
    }

    /**
     * La cartera en Excel: exactamente lo que muestra la pantalla (ver
     * App\Services\Cartera). Antes tenía su propia consulta, que dejaba fuera
     * las entregadas que deben y metía órdenes ya pagadas del todo.
     */
    private function rowsPendientes(Request $r): array
    {
        $tiendaId = $r->query('tienda_id');
        // `tipo_orden` y no `tipo`: `tipo` ya dice qué Excel es (pendientes).
        $tipoOrden = $r->query('tipo_orden');
        $filas     = \App\Services\Cartera::de($r->user(), $tiendaId ? (int) $tiendaId : null, $tipoOrden ?: null);
        $nombreTipo = ['venta' => 'Venta', 'restauracion' => 'Restauración', 'fv2' => 'FV2'];

        $rows = $filas->map(fn ($o) => [
            $o['referencia'], $nombreTipo[$o['tipo']] ?? 'Venta', $o['cliente'], $o['telefono'], $o['vendedor'], $o['tienda'],
            $this->estadoLabel($o['estado']), $o['valor_total'], $o['total_pagado'], $o['saldo_pendiente'],
            $o['dias_sin_pagar'],
            $o['created_at'] ? \Illuminate\Support\Carbon::parse($o['created_at'])->format('Y-m-d') : '',
        ]);

        // Al vendedor se le dice de dónde es la lista: la de su tienda, no la
        // de todas, aunque no haya elegido ninguna.
        $usuario = $r->user();
        $meta = $usuario->rol !== 'supervisor'
            ? ($usuario->rol !== 'vendedor' || $usuario->independiente || ! $usuario->tienda_default_id
                ? 'Mis ventas'
                : 'Tienda: ' . (DB::table('tiendas')->where('id', $usuario->tienda_default_id)->value('nombre') ?? ''))
            : $this->metaStr(null, null, $tiendaId);
        if (isset($nombreTipo[$tipoOrden])) {
            $meta = trim($meta . ' · Solo ' . ['venta' => 'ventas', 'restauracion' => 'restauraciones', 'fv2' => 'FV2'][$tipoOrden], ' ·');
        }

        return [
            $rows,
            ['Orden', 'Tipo', 'Cliente', 'Teléfono', 'Vendedor', 'Tienda', 'Estado',
             'Valor Total', 'Total Pagado', 'Saldo Pendiente', 'Días', 'Fecha'],
            'cartera_por_cobrar_' . \App\Services\RangoFechas::hoyTexto() . '.xlsx',
            'Cartera por cobrar',
            ['', '', '', '', '', '', 'TOTAL', $filas->sum('valor_total'), $filas->sum('total_pagado'), $filas->sum('saldo_pendiente'), '', ''],
            $meta,
        ];
    }

    private function rowsRetrasos(Request $request): array
    {
        // Lo mismo que la pantalla, con su filtro de tienda y de tipo.
        $nombreTipo = ['venta' => 'Venta', 'restauracion' => 'Restauración', 'fv2' => 'FV2'];
        $filas = collect($this->buildRetrasos($request));
        $rows = $filas->map(fn($r) => [
            $r->referencia, $nombreTipo[$r->tipo] ?? 'Venta', $r->cliente, $r->telefono, $r->vendedor, $r->tienda,
            $this->estadoLabel($r->estado), $r->items_count,
            $r->piezas_sin_empezar, $r->piezas_en_proceso, $r->piezas_listas,
            $r->valor_total, $r->fecha_compromiso ?? 'Sin fecha',
            $r->dias_retraso, $r->created_at ? \Illuminate\Support\Carbon::parse($r->created_at)->format('Y-m-d') : '',
        ]);

        $tipoOrden = $request->query('tipo_orden');
        $meta = $this->metaStr(null, null, $request->user()->rol !== 'supervisor' ? null : $request->query('tienda_id'));
        if (isset($nombreTipo[$tipoOrden])) {
            $meta = trim($meta . ' · Solo ' . ['venta' => 'ventas', 'restauracion' => 'restauraciones', 'fv2' => 'FV2'][$tipoOrden], ' ·');
        }

        return [
            $rows,
            ['Orden', 'Tipo', 'Cliente', 'Teléfono', 'Vendedor', 'Tienda',
             'Estado', 'Items', 'Piezas sin empezar', 'Piezas en proceso', 'Piezas listas',
             'Valor', 'Fecha Compromiso', 'Días Retraso', 'Fecha Creación'],
            'ordenes_atrasadas_' . \App\Services\RangoFechas::hoyTexto() . '.xlsx',
            'Órdenes Atrasadas',
            ['', '', '', '', '', '', '', '', '', '', 'TOTAL', $filas->sum('valor_total'), '', '', ''],
            $meta,
        ];
    }

    // ─── Helpers ──────────────────────────────────────────────────────────────

    /**
     * El filtro de tiempo de la pantalla.
     *
     * Antes solo miraba `desde`/`hasta`, y la pantalla manda `periodo` salvo
     * cuando se escribe un rango a mano: todo lo que sale de acá —Canales, y
     * las exportaciones— se quedaba en los últimos 30 días tocara uno el botón
     * que tocara. Ahora es el mismo lector que usa Stats, para que no se
     * vuelvan a separar.
     */
    private function rango(Request $r): array
    {
        return RangoFechas::de($r);
    }

    private function metaStr(?string $desde, ?string $hasta, mixed $tiendaId = null): string
    {
        $parts = [];

        if ($desde && $hasta) {
            $parts[] = 'Período: ' . date('d/m/Y', strtotime($desde)) . ' – ' . date('d/m/Y', strtotime($hasta));
        } else {
            $parts[] = 'Estado actual';
        }

        if ($tiendaId) {
            $nombre  = DB::table('tiendas')->where('id', $tiendaId)->value('nombre') ?? "Tienda #{$tiendaId}";
            $parts[] = "Tienda: {$nombre}";
        } else {
            $parts[] = 'Tienda: Todas';
        }

        $parts[] = 'Exportado: ' . now()->format('d/m/Y H:i');

        return implode('    •    ', $parts);
    }
}
