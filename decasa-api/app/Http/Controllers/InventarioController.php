<?php

namespace App\Http\Controllers;

use App\Events\InventarioActualizado;
use App\Models\Inventario;
use App\Models\InventarioMovimiento;
use App\Models\InventarioVariante;
use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\SurtidoTienda;
use App\Models\Tienda;
use App\Support\OrdenExistencias;
use App\Support\QuienMueveStock;
use App\Support\ValorInventario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventarioController extends Controller
{

    /**
     * GET /api/inventario/desglose-variantes?tienda_id=1|todas
     *
     * De las unidades que hay de un producto, cuántas tienen ya asignado un
     * tapizado o una medida concreta. No es una tabla paralela al inventario:
     * es un desglose de PARTE del mismo total, así que la suma de las
     * variantes nunca debería pasarse del total del producto. Lo que sobra son
     * unidades que existen pero a las que nadie les ha dicho todavía de qué
     * tela o medida son.
     *
     * Los dos desgloses (tapizado y medida) son ejes distintos del mismo
     * stock: no se suman entre sí. Por eso cada fila trae su 'tipo' y quien
     * los presente debe cerrarlos por separado.
     *
     * SIEMPRE se agrupa por tienda, incluso con tienda_id=todas. Sumar las
     * tiendas antes de comparar tapaba los descuadres: un producto en cero en
     * una tienda con una unidad marcada ahí quedaba cubierto por las unidades
     * de las otras tiendas, y el problema desaparecía del reporte. El stock no
     * se puede mover solo de una tienda a otra, así que cada tienda cuadra o
     * no cuadra por su cuenta.
     */
    public function desgloseVariantes(Request $request)
    {
        $request->validate(['tienda_id' => 'required']);
        $tiendaId = $request->query('tienda_id');
        $todas    = $tiendaId === 'todas';

        if (! $todas) {
            $request->validate(['tienda_id' => 'exists:tiendas,id']);
            $tid = (int) $tiendaId;
        }

        // Por tapizado/color (producto_variantes)
        $porTapizado = DB::table('inventario_variantes as iv')
            ->join('producto_variantes as pv', 'pv.id', '=', 'iv.variante_id')
            ->join('productos as p', 'p.id', '=', 'pv.producto_id')
            ->join('tiendas as t', 't.id', '=', 'iv.tienda_id')
            ->where('p.activo', true)
            ->when(! $todas, fn ($q) => $q->where('iv.tienda_id', $tid))
            ->groupBy('pv.producto_id', 'p.nombre', 'p.categoria', 'p.precio_base', 'iv.tienda_id', 't.nombre',
                      'pv.id', 'pv.marca', 'pv.marca_tela', 'pv.nombre_color', 'pv.medida', 'pv.precio_variante')
            ->select(
                'pv.producto_id',
                'p.nombre as producto',
                'p.categoria',
                'p.precio_base',
                'iv.tienda_id',
                't.nombre as tienda',
                'pv.marca', 'pv.marca_tela', 'pv.nombre_color', 'pv.medida',
                'pv.precio_variante',
                DB::raw('SUM(iv.cantidad_disponible) as disponible'),
                DB::raw('SUM(iv.cantidad_reservada) as reservado'),
            )
            ->get()
            ->map(fn ($r) => [
                'producto_id' => (int) $r->producto_id,
                'producto'    => $r->producto,
                'categoria'   => $r->categoria,
                'tienda_id'   => (int) $r->tienda_id,
                'tienda'      => $r->tienda,
                'tipo'        => 'Tapizado',
                'variante'    => trim(implode(' · ', array_filter([
                    $r->marca, $r->marca_tela, $r->nombre_color, $r->medida,
                ]))) ?: 'Sin nombre',
                'disponible'  => (int) $r->disponible,
                'reservado'   => (int) $r->reservado,
                // El tapizado con precio propio reemplaza al precio_base; si no
                // tiene, el producto se vende a su precio base (misma regla que
                // usa la cotización).
                'precio_base' => (float) $r->precio_base,
                'precio'      => (float) ($r->precio_variante ?? $r->precio_base),
            ]);

        // Por medida/talla u otro tipo configurable (producto_variante_configs)
        $porConfig = DB::table('inventario_variante_configs as ivc')
            ->join('producto_variante_configs as pvc', 'pvc.id', '=', 'ivc.config_id')
            ->join('tipos_variante as tv', 'tv.id', '=', 'pvc.tipo_variante_id')
            ->join('tipo_variante_opciones as tvo', 'tvo.id', '=', 'pvc.opcion_id')
            ->join('productos as p', 'p.id', '=', 'pvc.producto_id')
            ->join('tiendas as t', 't.id', '=', 'ivc.tienda_id')
            ->where('p.activo', true)
            ->when(! $todas, fn ($q) => $q->where('ivc.tienda_id', $tid))
            ->groupBy('pvc.producto_id', 'p.nombre', 'p.categoria', 'p.precio_base', 'ivc.tienda_id', 't.nombre',
                      'tv.nombre', 'tvo.nombre', 'pvc.precio_adicional')
            ->select(
                'pvc.producto_id',
                'p.nombre as producto',
                'p.categoria',
                'p.precio_base',
                'ivc.tienda_id',
                't.nombre as tienda',
                'tv.nombre as tipo',
                'tvo.nombre as opcion',
                'pvc.precio_adicional',
                DB::raw('SUM(ivc.cantidad_disponible) as disponible'),
                DB::raw('SUM(ivc.cantidad_reservada) as reservado'),
            )
            ->get()
            ->map(fn ($r) => [
                'producto_id' => (int) $r->producto_id,
                'producto'    => $r->producto,
                'categoria'   => $r->categoria,
                'tienda_id'   => (int) $r->tienda_id,
                'tienda'      => $r->tienda,
                'tipo'        => $r->tipo,
                'variante'    => $r->opcion,
                'disponible'  => (int) $r->disponible,
                'reservado'   => (int) $r->reservado,
                // Medida/talla: el valor de la opción es el precio completo de
                // esa versión (así cobra Nueva orden desde 8be6205); en 0, el
                // del producto. Antes se sumaba y el Excel decía otra cifra.
                'precio_base' => (float) $r->precio_base,
                'precio'      => (float) ($r->precio_adicional ?? 0) > 0
                    ? (float) $r->precio_adicional
                    : (float) $r->precio_base,
            ]);

        $filas = $porTapizado->concat($porConfig)->values();

        // El total del producto EN CADA TIENDA, para poder decir cuánto queda
        // sin asignar ahí. La clave es "producto|tienda" justamente para no
        // poder compararlo nunca contra un total de varias tiendas juntas.
        $ids = $filas->pluck('producto_id')->unique()->values();

        $totales = $ids->isEmpty() ? [] : DB::table('inventario')
            ->whereIn('producto_id', $ids)
            ->when(! $todas, fn ($q) => $q->where('tienda_id', $tid))
            ->select('producto_id', 'tienda_id', 'cantidad_disponible', 'cantidad_reservada')
            ->get()
            ->mapWithKeys(fn ($r) => [
                $r->producto_id.'|'.$r->tienda_id => [
                    'disponible' => (int) $r->cantidad_disponible,
                    'reservado'  => (int) $r->cantidad_reservada,
                ],
            ])
            ->all();

        return response()->json([
            'filas'   => $filas,
            'totales' => (object) $totales,
        ]);
    }

    /**
     * GET /api/inventario/resumen-categoria?tienda_id=1|todas&categoria=sofas
     *
     * El total de una categoría, para ponerlo arriba de la lista: "127 Sofás"
     * y, en la vista de todas las tiendas, cuántos hay en cada una. La lista
     * de productos llega paginada (20 en 20), así que sumar lo cargado en
     * pantalla daría un total incompleto mientras no se haya bajado hasta el
     * final — esto se resuelve aparte, en una sola consulta contra toda la
     * categoría.
     *
     * Mismo criterio que stockPorTienda(): solo tiendas activas, y con
     * cantidad_disponible/cantidad_reservada/stock_libre nombrados igual que
     * el desglose por producto para que el front reutilice el mismo formato.
     */
    public function resumenCategoria(Request $request)
    {
        // Sin categoría = "Todas": el total de todo el inventario, con el reparto
        // por categoría (cuántos productos y cuánta plata hay en cada una).
        $request->validate([
            'tienda_id' => 'required',
            'categoria' => 'nullable|string',
        ]);

        $tiendaId  = $request->query('tienda_id');
        $categoria = $request->query('categoria');
        $categoria = is_string($categoria) && trim($categoria) !== '' ? $categoria : null;
        $todas     = $tiendaId === 'todas';

        if (! $todas) {
            $request->validate(['tienda_id' => 'exists:tiendas,id']);
            $tid = (int) $tiendaId;
        }

        $porTienda = DB::table('inventario as inv')
            ->join('productos as p', 'p.id', '=', 'inv.producto_id')
            ->join('tiendas as t', 't.id', '=', 'inv.tienda_id')
            ->where('p.activo', true)
            ->when($categoria !== null, fn ($q) => $q->where('p.categoria', $categoria))
            ->where('t.activa', true)
            ->when(! $todas, fn ($q) => $q->where('inv.tienda_id', $tid))
            ->groupBy('inv.tienda_id', 't.nombre')
            ->select(
                'inv.tienda_id',
                't.nombre as tienda_nombre',
                DB::raw('SUM(inv.cantidad_disponible) as cantidad_disponible'),
                DB::raw('SUM(inv.cantidad_reservada) as cantidad_reservada'),
            )
            ->get()
            ->map(fn ($r) => [
                'tienda_id'           => (int) $r->tienda_id,
                'tienda_nombre'       => $r->tienda_nombre,
                'cantidad_disponible' => (int) $r->cantidad_disponible,
                'cantidad_reservada'  => (int) $r->cantidad_reservada,
                'stock_libre'         => (int) $r->cantidad_disponible - (int) $r->cantidad_reservada,
            ])
            ->sortByDesc('stock_libre')
            ->values();

        // Cuántos productos hay en la categoría, tenga o no tenga inventario
        // todavía: uno recién creado sin stock cuenta para el catálogo aunque
        // no sume nada al total de unidades.
        $productos = DB::table('productos')
            ->where('activo', true)
            ->when($categoria !== null, fn ($q) => $q->where('categoria', $categoria))
            ->count();

        $respuesta = [
            'categoria'           => $categoria ?? '',
            'productos'           => $productos,
            'cantidad_disponible' => (int) $porTienda->sum('cantidad_disponible'),
            'cantidad_reservada'  => (int) $porTienda->sum('cantidad_reservada'),
            'stock_libre'         => (int) $porTienda->sum('stock_libre'),
            'por_tienda'          => $porTienda,
        ];

        // Cuánta plata hay (unidades × precio de venta, con variantes). Solo
        // para el supervisor: es una cifra del negocio, no de atender clientes.
        if ($request->user()?->rol === 'supervisor') {
            $valor = ValorInventario::resumen(
                ValorInventario::filas($todas ? null : $tid, $categoria)
            );
            $porTiendaValor = collect($valor['por_tienda'])->keyBy('tienda_id');

            $respuesta += self::cifrasDeValor($valor['total']);
            $respuesta['por_tienda'] = $porTienda->map(fn ($t) => $t + self::cifrasDeValor(
                $porTiendaValor[$t['tienda_id']] ?? []
            ))
                // Con la plata a la vista, la tienda con más para vender primero.
                ->sort(fn ($a, $b) => [$b['valor_libre'], $b['valor'], $b['stock_libre']]
                                  <=> [$a['valor_libre'], $a['valor'], $a['stock_libre']])
                ->values();

            if ($categoria === null) {
                $respuesta['por_categoria'] = $valor['por_categoria'];
            }
        } elseif ($categoria === null) {
            // Sin la plata, igual sirve saber cuántas unidades hay en cada categoría.
            $respuesta['por_categoria'] = collect(ValorInventario::resumen(
                ValorInventario::filas($todas ? null : $tid)
            )['por_categoria'])
                ->map(fn ($c) => collect($c)->only(['categoria', 'productos_con_stock', 'unidades', 'apartadas', 'libres'])->all())
                ->sortByDesc('unidades')
                ->values();
        }

        return response()->json($respuesta);
    }

    /** Las cifras de plata de un bloque de ValorInventario::resumen (en 0 si no hay). */
    private static function cifrasDeValor(array $b): array
    {
        return [
            'valor'          => round((float) ($b['valor'] ?? 0), 2),
            'valor_apartado' => round((float) ($b['valor_apartado'] ?? 0), 2),
            'valor_libre'    => round((float) ($b['valor_libre'] ?? 0), 2),
            'sin_marcar'     => (int) ($b['sin_marcar'] ?? 0),
        ];
    }

    /**
     * GET /api/inventario?tienda_id=1&search=sofa
     * GET /api/inventario?tienda_id=todas&search=sofa
     *
     * Devuelve inventario de una tienda o de todas las tiendas (agrupado).
     */
    public function index(Request $request)
    {
        $request->validate([
            'tienda_id' => 'required',
        ]);

        $tiendaId = $request->query('tienda_id');
        $search   = $request->query('search');
        $categoria = $request->query('categoria');
        $orden      = $request->query('orden');
        $existencia = $request->query('existencia');

        // Descargar el inventario completo son ~19 viajes de 20 filas. Se deja
        // pedir mas por pagina para que el Excel salga en dos. El tope evita
        // que alguien pida el catalogo entero de una.
        $pedido  = $request->query('per_page');
        $perPage = is_numeric($pedido) ? min(max((int) $pedido, 1), 200) : 20;

        // El Excel pide además lo que vale cada producto con sus variantes
        // (antes multiplicaba todo por el precio base: una cama de 1.60 valía
        // como la de 1.40). La pantalla no lo pide: son 3 consultas más.
        // La plata del inventario es solo para el supervisor (dueño, 2026-11-06).
        $conValor = $request->boolean('con_valor') && (bool) $request->user()?->puede('inventario.ver_valor');

        if ($tiendaId === 'todas') {
            return $this->inventarioTodas($search, $categoria, $perPage, $orden, $existencia, $conValor);
        }

        $request->validate([
            'tienda_id' => 'exists:tiendas,id',
        ]);

        $tid = (int) $tiendaId;

        $query = DB::table('productos')
            ->leftJoin('inventario', function ($join) use ($tid) {
                $join->on('inventario.producto_id', '=', 'productos.id')
                     ->where('inventario.tienda_id', '=', $tid);
            })
            ->where('productos.activo', true)
            ->select(
                DB::raw('COALESCE(inventario.id, 0) as id'),
                'productos.id as producto_id',
                DB::raw("{$tid} as tienda_id"),
                DB::raw('COALESCE(inventario.cantidad_disponible, 0) as cantidad_disponible'),
                DB::raw('COALESCE(inventario.cantidad_reservada, 0) as cantidad_reservada'),
                DB::raw('COALESCE(inventario.stock_minimo, 0) as stock_minimo'),
                'productos.nombre as prod_nombre',
                'productos.categoria as prod_categoria',
                'productos.precio_base as prod_precio_base',
                'productos.foto_url as prod_foto_url',
                'productos.personalizable as prod_personalizable',
                'productos.es_tapizado as prod_es_tapizado',
                'productos.tiene_tallas as prod_tiene_tallas',
                'productos.piezas_por_juego as prod_piezas_por_juego',
                'productos.precio_pieza as prod_precio_pieza',
                'productos.descripcion as prod_descripcion',
                'productos.medidas as prod_medidas',
                'productos.material as prod_material',
            );

        if ($search) {
            $term = "%{$search}%";
            $query->where(function ($q) use ($term) {
                $q->where('productos.nombre', 'like', $term)
                  ->orWhere('productos.categoria', 'like', $term);
            });
        }

        if ($categoria) {
            $query->where('productos.categoria', $categoria);
        }
        $this->ordenarYFiltrarExistencia($query, $orden, $existencia, false);

        $pagina = $query->paginate($perPage);
        $valores = $conValor
            ? $this->valoresDe(collect($pagina->items())->pluck('producto_id')->all(), $tid)
            : null;

        return response()->json($pagina->through(function ($inv) use ($valores) {
            if ($valores !== null) $inv->valor = $valores[$inv->producto_id]['valor'] ?? 0.0;
            $inv->stock_libre = $inv->cantidad_disponible - $inv->cantidad_reservada;
            $inv->bajo_stock  = $inv->cantidad_disponible <= $inv->stock_minimo;
            $inv->producto = (object) [
                'id'             => $inv->producto_id,
                'nombre'         => $inv->prod_nombre,
                'categoria'      => $inv->prod_categoria,
                'precio_base'    => (float) $inv->prod_precio_base,
                'foto_url'       => $inv->prod_foto_url,
                'personalizable' => (bool) $inv->prod_personalizable,
                'es_tapizado'    => (bool) $inv->prod_es_tapizado,
                'tiene_tallas'   => (bool) $inv->prod_tiene_tallas,
                'piezas_por_juego' => $inv->prod_piezas_por_juego ? (int) $inv->prod_piezas_por_juego : null,
                'precio_pieza'   => $inv->prod_precio_pieza !== null ? (float) $inv->prod_precio_pieza : null,
                'descripcion'    => $inv->prod_descripcion,
                'medidas'        => $inv->prod_medidas,
                'material'       => $inv->prod_material,
                'activo'         => true,
            ];
            return $inv;
        }));
    }

    /**
     * Devuelve inventario agrupado por producto de TODAS las tiendas.
     */
    private function inventarioTodas($search = null, $categoria = null, $perPage = 20, $orden = null, $existencia = null, bool $conValor = false)
    {
        // Solo las tiendas abiertas, como el desglose "En cada tienda", el total de
        // la categoría y la plata. Antes el total sumaba también las cerradas
        // (Circunvalar): salía "5 sofás, 5 disponibles" con solo "Unicentro 1"
        // debajo, y los otros 4 no se veían en ningún lado ni se podían vender.
        // Lo que quedó en una cerrada se dice aparte (`en_cerradas`).
        $query = DB::table('productos')
            ->leftJoin('inventario', function ($j) {
                $j->on('inventario.producto_id', '=', 'productos.id')
                  ->whereIn('inventario.tienda_id', DB::table('tiendas')->where('activa', true)->select('id'));
            })
            ->where('productos.activo', true)
            ->select(
                'productos.id as producto_id',
                'productos.nombre',
                'productos.categoria',
                'productos.precio_base',
                'productos.foto_url',
                'productos.personalizable',
                'productos.es_tapizado',
                'productos.tiene_tallas',
                'productos.piezas_por_juego',
                'productos.precio_pieza',
                'productos.descripcion',
                'productos.medidas',
                'productos.material',
                DB::raw('COALESCE(SUM(inventario.cantidad_disponible), 0) as cantidad_disponible'),
                DB::raw('COALESCE(SUM(inventario.cantidad_reservada), 0) as cantidad_reservada'),
                DB::raw('COUNT(DISTINCT inventario.tienda_id) as tiendas_count'),
            )
            ->groupBy(
                'productos.id',
                'productos.nombre',
                'productos.categoria',
                'productos.precio_base',
                'productos.foto_url',
                'productos.personalizable',
                'productos.es_tapizado',
                'productos.tiene_tallas',
                'productos.piezas_por_juego',
                'productos.precio_pieza',
                'productos.descripcion',
                'productos.medidas',
                'productos.material',
            );

        if ($search) {
            $term = "%{$search}%";
            $query->where(function ($q) use ($term) {
                $q->where('productos.nombre', 'like', $term)
                  ->orWhere('productos.categoria', 'like', $term);
            });
        }

        if ($categoria) {
            $query->where('productos.categoria', $categoria);
        }
        $this->ordenarYFiltrarExistencia($query, $orden, $existencia, true);

        $pagina = $query->paginate($perPage);

        // Cuánto hay en CADA tienda, no solo el total. Antes solo se decía en
        // cuántas tiendas está, que no sirve para saber de dónde traerlo.
        //
        // Se resuelve en una sola consulta para los 20 productos de la página:
        // preguntarlo producto por producto serían 20 viajes a la base.
        $idsPagina = collect($pagina->items())->pluck('producto_id')->all();
        $desglose  = $this->stockPorTienda($idsPagina);
        $cerradas  = $this->stockPorTienda($idsPagina, false);
        $valores   = $conValor ? $this->valoresDe($idsPagina, null) : null;

        return response()->json($pagina
            ->through(function ($inv) use ($desglose, $cerradas, $valores) {
                $disp = (int) $inv->cantidad_disponible;
                $res  = (int) $inv->cantidad_reservada;
                $porTienda = $desglose[$inv->producto_id] ?? [];
                $extra = ['en_cerradas' => $cerradas[$inv->producto_id] ?? []];
                if ($valores !== null) {
                    $v = $valores[$inv->producto_id] ?? ['valor' => 0.0, 'por_tienda' => []];
                    $extra['valor'] = $v['valor'];
                    $porTienda = array_map(fn ($t) => $t + ['valor' => $v['por_tienda'][$t['tienda_id']] ?? 0.0], $porTienda);
                }
                return (object) ($extra + [
                    'id'                  => $inv->producto_id,
                    'producto_id'         => $inv->producto_id,
                    'cantidad_disponible' => $disp,
                    'cantidad_reservada'  => $res,
                    'stock_libre'         => $disp - $res,
                    'stock_minimo'        => 0,
                    'bajo_stock'          => false,
                    'tiendas_count'       => (int) $inv->tiendas_count,
                    'por_tienda'          => $porTienda,
                    'producto'            => (object) [
                        'id'             => $inv->producto_id,
                        'nombre'         => $inv->nombre,
                        'categoria'      => $inv->categoria,
                        'precio_base'    => (float) $inv->precio_base,
                        'foto_url'       => $inv->foto_url,
                        'personalizable' => (bool) $inv->personalizable,
                        'es_tapizado'    => (bool) $inv->es_tapizado,
                        'tiene_tallas'   => (bool) $inv->tiene_tallas,
                        'piezas_por_juego' => $inv->piezas_por_juego ? (int) $inv->piezas_por_juego : null,
                        'precio_pieza'   => $inv->precio_pieza !== null ? (float) $inv->precio_pieza : null,
                        'descripcion'    => $inv->descripcion,
                        'medidas'        => $inv->medidas,
                        'material'       => $inv->material,
                        'activo'         => true,
                    ],
                ]);
            }));
    }

    /**
     * Lo que vale cada producto (con sus variantes), en total y por tienda:
     * [producto_id => ['valor' => …, 'por_tienda' => [tienda_id => …]]].
     */
    private function valoresDe(array $productoIds, ?int $tiendaId): array
    {
        $out = [];
        foreach (ValorInventario::filas($tiendaId, null, $productoIds) as $f) {
            $out[$f['producto_id']] ??= ['valor' => 0.0, 'por_tienda' => []];
            $out[$f['producto_id']]['valor'] += $f['valor'];
            $out[$f['producto_id']]['por_tienda'][$f['tienda_id']] = $f['valor'];
        }
        return $out;
    }

    /** Orden y filtro de existencias: vive en OrdenExistencias (la Reserva usa el mismo). */
    private function ordenarYFiltrarExistencia($query, $orden, $existencia, bool $agrupado): void
    {
        OrdenExistencias::aplicar($query, $orden, $existencia, $agrupado);
    }

    /**
     * Stock de cada producto tienda por tienda: [producto_id => [ {tienda...} ]].
     *
     * Ordenado de mayor a menor stock libre, que es el orden en que le sirve a
     * quien busca de dónde sacar el producto.
     */
    private function stockPorTienda(array $productoIds, bool $abiertas = true): array
    {
        if (empty($productoIds)) return [];

        // $abiertas = false: lo que quedó en tiendas cerradas. No cuenta en el
        // total (no se puede vender desde ahí), pero se muestra para que no se
        // pierda de vista.
        return DB::table('inventario as inv')
            ->join('tiendas as t', 't.id', '=', 'inv.tienda_id')
            ->whereIn('inv.producto_id', $productoIds)
            ->where('t.activa', $abiertas)
            // Solo donde hay algo. Casi todo producto tiene fila en las seis
            // tiendas, así que listar los ceros llenaría la tarjeta de ruido
            // justo cuando lo que se busca es de dónde traerlo.
            ->where(fn($q) => $q->where('inv.cantidad_disponible', '>', 0)
                                ->orWhere('inv.cantidad_reservada', '>', 0))
            ->select(
                'inv.producto_id',
                'inv.tienda_id',
                't.nombre as tienda_nombre',
                't.es_fabrica',
                'inv.cantidad_disponible',
                'inv.cantidad_reservada',
            )
            ->get()
            ->map(fn($r) => [
                'producto_id'         => (int) $r->producto_id,
                'tienda_id'           => (int) $r->tienda_id,
                'tienda_nombre'       => $r->tienda_nombre,
                'es_fabrica'          => (bool) $r->es_fabrica,
                'cantidad_disponible' => (int) $r->cantidad_disponible,
                'cantidad_reservada'  => (int) $r->cantidad_reservada,
                'stock_libre'         => (int) $r->cantidad_disponible - (int) $r->cantidad_reservada,
            ])
            ->groupBy('producto_id')
            ->map(fn($filas) => $filas
                ->sortByDesc('stock_libre')
                ->values()
                ->all())
            ->all();
    }

    /**
     * POST /api/inventario/entrada
     * Agrega stock a una tienda o a todas las tiendas donde existe el producto.
     */
    public function entrada(Request $request)
    {
        $data = $request->validate([
            'producto_id' => 'required|exists:productos,id',
            'tienda_id'   => 'required',
            'cantidad'    => 'required|integer|min:1',
            'motivo'      => 'nullable|string|max:200',
        ]);

        if ($data['tienda_id'] === 'todas') {
            if ($request->user()->rol !== 'supervisor') {
                abort(403, 'Solo los supervisores pueden agregar stock a todas las tiendas.');
            }
            return $this->entradaTodas($data, $request);
        }

        $request->validate([
            'tienda_id' => 'exists:tiendas,id',
        ]);

        // Meter stock pide lo mismo que sacarlo. Antes solo se revisaba al
        // sacar: un vendedor le subía unidades a cualquier tienda por la API
        // (auditoría de seguridad, 2026-12-24).
        QuienMueveStock::exigir($request->user(), (int) $data['tienda_id']);

        $inv = DB::transaction(function () use ($data, $request) {
            $inv = Inventario::firstOrCreate(
                ['producto_id' => $data['producto_id'], 'tienda_id' => $data['tienda_id']],
                ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
            );

            $inv->increment('cantidad_disponible', $data['cantidad']);

            InventarioMovimiento::create([
                'producto_id' => $data['producto_id'],
                'tienda_id'   => $data['tienda_id'],
                'tipo'        => 'entrada',
                'cantidad'    => $data['cantidad'],
                'motivo'      => $data['motivo'] ?? 'Entrada manual',
                'usuario_id'  => $request->user()->id,
            ]);

            return $inv;
        });

        event(new InventarioActualizado((int) $data['tienda_id'], (int) $data['producto_id'], 'entrada'));

        $inv->load('producto:id,nombre,categoria');
        $inv->stock_libre = $inv->cantidad_disponible - $inv->cantidad_reservada;
        $inv->bajo_stock  = $inv->cantidad_disponible <= $inv->stock_minimo;

        return response()->json($inv, 201);
    }

    /**
     * Agrega stock a TODAS las tiendas donde existe el producto.
     */
    private function entradaTodas($data, $request)
    {
        $inventario = Inventario::with('tienda:id,nombre')->where('producto_id', $data['producto_id'])->get();

        if ($inventario->isEmpty()) {
            abort(422, 'El producto no existe en ninguna tienda.');
        }

        $motivo = $data['motivo'] ?? 'Entrada manual (todas las tiendas)';
        $usuarioId = $request->user()->id;

        DB::transaction(function () use ($inventario, $data, $motivo, $usuarioId) {
            foreach ($inventario as $inv) {
                Inventario::where('id', $inv->id)
                    ->increment('cantidad_disponible', $data['cantidad']);

                $tiendaNombre = $inv->tienda ? $inv->tienda->nombre : "Tienda #{$inv->tienda_id}";

                InventarioMovimiento::create([
                    'producto_id' => $data['producto_id'],
                    'tienda_id'   => $inv->tienda_id,
                    'tipo'        => 'entrada',
                    'cantidad'    => $data['cantidad'],
                    'motivo'      => "{$motivo} — {$tiendaNombre}",
                    'usuario_id'  => $usuarioId,
                ]);
            }
        });

        $producto = \App\Models\Producto::find($data['producto_id']);

        return response()->json([
            'producto_id'       => $data['producto_id'],
            'producto'          => (object) [
                'id'          => $producto->id,
                'nombre'      => $producto->nombre,
                'categoria'   => $producto->categoria,
                'precio_base' => $producto->precio_base,
            ],
            'cantidad_disponible' => $inventario->sum('cantidad_disponible') + ($data['cantidad'] * $inventario->count()),
            'cantidad_reservada'  => $inventario->sum('cantidad_reservada'),
            'stock_libre'         => $inventario->sum(function ($i) {
                return $i->cantidad_disponible - $i->cantidad_reservada;
            }) + ($data['cantidad'] * $inventario->count()),
            'stock_minimo'        => 0,
            'bajo_stock'          => false,
            'tiendas_count'       => $inventario->count(),
            'tiendas_afectadas'   => $inventario->count(),
        ], 201);
    }

    /**
     * POST /api/inventario/salida
     * Quita stock disponible de una tienda (corrección manual).
     */
    public function salida(Request $request)
    {
        $data = $request->validate([
            'producto_id' => 'required|exists:productos,id',
            'tienda_id'   => 'required|exists:tiendas,id',
            'cantidad'    => 'required|integer|min:1',
            'motivo'      => 'nullable|string|max:200',
        ]);

        // La misma puerta de la entrada, con la misma regla de las variantes.
        QuienMueveStock::exigir($request->user(), (int) $data['tienda_id']);

        $inv = DB::transaction(function () use ($data, $request) {
            $inv = Inventario::where('producto_id', $data['producto_id'])
                ->where('tienda_id', $data['tienda_id'])
                ->lockForUpdate()
                ->first();

            if (!$inv) {
                throw new \RuntimeException('Este producto no tiene inventario en la tienda seleccionada.');
            }

            $libre = $inv->cantidad_disponible - $inv->cantidad_reservada;
            if ($data['cantidad'] > $libre) {
                throw new \RuntimeException(
                    "No se puede quitar {$data['cantidad']} unidades. Stock libre: {$libre}."
                );
            }

            // Validar que el stock base resultante no quede por debajo de lo asignado a variantes
            $asignadoConfigs = DB::table('inventario_variante_configs as ivc')
                ->join('producto_variante_configs as pvc', 'ivc.config_id', '=', 'pvc.id')
                ->where('ivc.tienda_id', $data['tienda_id'])
                ->where('pvc.producto_id', $data['producto_id'])
                ->sum('ivc.cantidad_disponible');

            $asignadoVariantes = DB::table('inventario_variantes as iv')
                ->join('producto_variantes as pv', 'iv.variante_id', '=', 'pv.id')
                ->where('iv.tienda_id', $data['tienda_id'])
                ->where('pv.producto_id', $data['producto_id'])
                ->sum('iv.cantidad_disponible');

            $maxAsignado = max((int) $asignadoConfigs, (int) $asignadoVariantes);
            $nuevoDisponible = $inv->cantidad_disponible - $data['cantidad'];

            if ($nuevoDisponible < $maxAsignado) {
                $puedeQuitar = $inv->cantidad_disponible - $maxAsignado;
                if ($puedeQuitar <= 0) {
                    throw new \RuntimeException(
                        "Las {$maxAsignado} unidad(es) de este producto ya están asignadas a una tela/opción concreta. ".
                        "Para quitar esta unidad, primero quita el stock desde la pastilla de esa tela/opción y luego vuelve a intentarlo aquí."
                    );
                }
                throw new \RuntimeException(
                    "Hay {$maxAsignado} unidad(es) asignadas a una tela/opción concreta y no se pueden quitar desde aquí. ".
                    "Solo puedes quitar hasta {$puedeQuitar} (lo que no está asignado)."
                );
            }

            $inv->decrement('cantidad_disponible', $data['cantidad']);

            InventarioMovimiento::create([
                'producto_id' => $data['producto_id'],
                'tienda_id'   => $data['tienda_id'],
                'tipo'        => 'salida',
                'cantidad'    => $data['cantidad'],
                'motivo'      => $data['motivo'] ?? 'Ajuste manual',
                'usuario_id'  => $request->user()->id,
            ]);

            return $inv->fresh();
        });

        event(new InventarioActualizado((int) $data['tienda_id'], (int) $data['producto_id'], 'salida'));

        $inv->load('producto:id,nombre,categoria');
        $inv->stock_libre = $inv->cantidad_disponible - $inv->cantidad_reservada;
        $inv->bajo_stock  = $inv->cantidad_disponible <= $inv->stock_minimo;

        return response()->json($inv, 201);
    }

    public function movimientos(Request $request, int $productoId)
    {
        $tiendaId = $request->user()->tiendaDeTrabajo();

        if ($request->user()->rol === 'supervisor' && $request->query('tienda_id')) {
            $tiendaId = (int) $request->query('tienda_id');
        }

        $movimientos = InventarioMovimiento::with('usuario:id,nombre', 'variante:id,marca,marca_tela,nombre_color')
            ->where('producto_id', $productoId)
            ->where('tienda_id', $tiendaId)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        return response()->json($this->conLaOrdenDeCadaMovimiento($movimientos));
    }

    /**
     * El motivo de casi todos los movimientos nombra la orden por su id de
     * tabla ("Orden #12"), no por el número que lleva la orden ("#4300",
     * "FV2-3"). En pantalla eso es un número que no existe en ninguna parte:
     * nadie puede buscar la orden #12.
     *
     * Aquí se traduce para mostrarlo — el texto guardado no se toca, porque
     * `calcularEntregasSinDescontar()` se apoya justo en ese formato para
     * saber qué entrega ya descontó.
     *
     * Solo se traducen los motivos que EMPIEZAN por una de estas formas: son
     * las que escriben el id interno. Los que ya nombran la orden por su
     * referencia ("Devolución para cambio — orden #4300") la traen a mitad de
     * frase y se quedan como están; tomar ese número por un id llevaría a
     * otra orden distinta.
     */
    private function conLaOrdenDeCadaMovimiento($movimientos)
    {
        $patron = '/^(?:Orden|Entrega orden|Edición orden|Cancelación orden|Entrega revertida orden|Borrador eliminado \(orden interna)\s+#(\d+)/u';

        $ids = $movimientos
            ->map(fn ($m) => preg_match($patron, (string) $m->motivo, $x) ? (int) $x[1] : null)
            ->filter()->unique()->values();

        $ordenes = $ids->isEmpty() ? collect() : \App\Models\Orden::whereIn('id', $ids)
            // Sin lista de columnas, por lo mismo que en entregasSinDescontarDe:
            // la referencia se arma con varios campos y una lista incompleta
            // —o una columna que todavía no migró— tumba la consulta entera.
            ->get()
            ->keyBy('id');

        return $movimientos->map(function ($m) use ($patron, $ordenes) {
            $orden = preg_match($patron, (string) $m->motivo, $x)
                ? $ordenes->get((int) $x[1])
                : null;

            $m->orden_id         = $orden?->id;
            $m->orden_referencia = $orden?->referencia;

            return $m;
        });
    }

    /**
     * GET /api/inventario/{productoId}/reservas?tienda_id=1
     *
     * El "Reservado" de la tarjeta es un contador (`cantidad_reservada`) que
     * no dice de quién es cada unidad. Esto reconstruye la lista completa:
     * qué orden tiene apartada cada unidad, de qué tienda, para qué cliente
     * y de qué vendedor.
     *
     * Una unidad está reservada mientras exista su `orden_item` y la orden
     * esté viva: ni cerrada (entregado/cancelado/devuelto) ni todavía sin
     * confirmar (borrador/cotización, que no apartan nada hasta que se
     * vuelven venta) — es exactamente la condición contraria a cuando el
     * código de la orden le resta a `cantidad_reservada`. Los ítems
     * personalizados o de mueble único no cuentan: nunca reservan stock de
     * catálogo.
     *
     * `tienda_id` es opcional: sin él salen las de cualquier tienda (para el
     * total de la vista "todas"); con él, solo las de esa tienda — la misma
     * cuenta con la que sale el desglose "en cada tienda" de la tarjeta.
     */
    public function reservas(Request $request, int $productoId)
    {
        // Esta pantalla se cayó con un 500 que no había forma de ver: en
        // producción el detalle del error no se muestra, y buscarlo a ciegas
        // costó varios despliegues. Ahora el error se atrapa aquí: se anota en
        // el log y, para un supervisor, viaja en la respuesta para que se lea
        // en la misma pantalla donde se rompió. La lista sale vacía, pero sale.
        try {
            return $this->reservasDe($request, $productoId);
        } catch (\Throwable $e) {
            \Log::error('[DECASA] reservas() reventó para el producto ' . $productoId
                . ': ' . get_class($e) . ' — ' . $e->getMessage(), [
                    'archivo' => $e->getFile() . ':' . $e->getLine(),
                ]);

            return response()->json([
                'ordenes'             => [],
                'reservado_actual'    => 0,
                'reservado_variantes' => 0,
                'por_tienda'          => [],
                'responde_por_tienda' => true,
                'entregas_sin_descontar' => null,
                'detalle_limitado'    => false,
                'tienda_detalle'      => null,
                // Solo para quien puede hacer algo con ello.
                'error_interno'       => $request->user()?->rol === 'supervisor'
                    ? get_class($e) . ' — ' . $e->getMessage()
                      . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'
                    : null,
            ]);
        }
    }

    private function reservasDe(Request $request, int $productoId)
    {
        $usuario = $request->user();

        $param        = $request->query('tienda_id');
        $tiendaPedida = ($param && $param !== 'todas') ? (int) $param : null;

        // El DETALLE (qué orden, de qué cliente, de qué vendedor) sigue siendo
        // de la tienda de cada quien: un vendedor no ve las órdenes de otra
        // sede. Pero el CONTADOR es el de la tienda que se preguntó, sea cual
        // sea — es el mismo número que la tarjeta de inventario ya le muestra
        // a todo el mundo.
        //
        // Devolver el contador de su propia tienda cuando preguntaba por otra
        // era el origen de "dice que hay una cama apartada y al entrar dice
        // que no hay nada": la pantalla comparaba el apartado de Norte con la
        // lista (vacía) de la tienda de quien miraba, y concluía que no había
        // nada. Ahora, cuando el detalle se recorta, se dice.
        // Quien maneja la Reserva ve el detalle de la fábrica (usuario,
        // 2026-12-22: "ver los reservados y las órdenes, como en Inventario").
        $fabricaId     = Tienda::where('es_fabrica', true)->value('id');
        $veLaFabrica   = $fabricaId && $tiendaPedida === (int) $fabricaId
            && $usuario->tienePermiso('acceso_reserva');
        $tiendaDetalle = ($usuario->rol === 'supervisor' || $veLaFabrica)
            ? $tiendaPedida
            : (int) $usuario->tiendaDeTrabajo();

        $detalleLimitado = $tiendaDetalle !== $tiendaPedida;
        $tiendaId        = $tiendaDetalle;

        $items = OrdenItem::with([
                'orden:id,numero_orden,serie,serie_numero,cotizacion_numero,estado,tienda_id,vendedor_id,covendedor_id,cliente_id',
                'orden.cliente:id,nombre',
                'orden.vendedor:id,nombre',
                'orden.covendedor:id,nombre',
                'orden.tienda:id,nombre',
                'tiendaOrigen:id,nombre',
            ])
            ->where('producto_id', $productoId)
            ->where('es_personalizado', false)
            ->where('producto_unico', false)
            // Un ítem que el supervisor devolvió para cambiarlo por otro
            // (`cambiarProducto`) reabre la orden a `pendiente_anticipo` pero
            // el ítem viejo se queda ahí marcado `devuelto_en` — ya se liberó
            // al entregarse la primera vez y no vuelve a reservar nada.
            // Contarlo aquí inventaría una reserva que no existe.
            ->whereNull('devuelto_en')
            ->whereHas('orden', fn ($q) => $q->whereNotIn('estado', Orden::ESTADOS_SIN_RESERVA))
            // Por `id`, no por `created_at`: `orden_items` no lleva timestamps
            // (ver su migración y `OrdenItem::$timestamps = false`). Ordenar
            // por una columna que no existe tumbaba la consulta entera con un
            // 500, y como la pantalla se tragaba el error en silencio, lo que
            // se veía era "No hay nada apartado" — con el contador diciendo
            // que sí había. Ese fue el "apartado fantasma" que nadie lograba
            // explicar: no había ningún fantasma, la lista nunca llegó a
            // cargarse. El id da el mismo orden: el de inserción.
            ->orderBy('id')
            ->get()
            ->filter(fn ($item) => $item->orden !== null);

        $reservas = $items
            // La tienda real es la de origen si viajó de otra sede; si no,
            // la de la orden misma — igual que al reservar (ver Orden::store).
            ->map(function ($item) {
                $tienda = $item->tiendaOrigen ?? $item->orden->tienda;
                return [
                    'orden_id'         => $item->orden->id,
                    'orden_referencia' => $item->orden->referencia,
                    'estado'           => $item->orden->estado,
                    'cantidad'         => (int) $item->cantidad,
                    'tienda_id'        => $tienda?->id,
                    'tienda_nombre'    => $tienda?->nombre,
                    'vendedor_nombre'  => $item->orden->vendedor?->nombre,
                    'covendedor_nombre' => $item->orden->covendedor?->nombre,
                    'cliente_nombre'   => $item->orden->cliente?->nombre,
                ];
            })
            ->when($tiendaId, fn ($c) => $c->where('tienda_id', $tiendaId))
            ->values();

        // Cuánto dice AHORA MISMO el contador de inventario para este
        // producto, en la tienda que se PREGUNTÓ (o en todas). El front lo usa
        // para decidir si mostrar el aviso de "descuadre" contra la realidad
        // fresca, no contra el número que tenía cacheado en la tarjeta — que
        // puede haber quedado viejo si un borrador se acaba de liberar.
        $reservadoActual = (int) Inventario::where('producto_id', $productoId)
            ->when($tiendaPedida, fn ($q) => $q->where('tienda_id', $tiendaPedida))
            ->sum('cantidad_reservada');

        // Dónde está ese apartado, tienda por tienda. Sin esto, preguntando
        // por el total no había forma de decir "no es aquí, es en Norte", y la
        // pantalla solo sabía decir que no había nada.
        $porTienda = $this->sinReventar(fn () => Inventario::where('producto_id', $productoId)
            ->where('cantidad_reservada', '>', 0)
            ->when($tiendaPedida, fn ($q) => $q->where('tienda_id', $tiendaPedida))
            ->with('tienda:id,nombre')
            ->get()
            ->map(fn ($inv) => [
                'tienda_id'     => (int) $inv->tienda_id,
                'tienda_nombre' => $inv->tienda->nombre ?? '—',
                'reservado'     => (int) $inv->cantidad_reservada,
            ])
            ->sortByDesc('reservado')
            ->values(), "el apartado por tienda del producto {$productoId}");

        // Lo apartado de una tela/medida puntual vive en su propio contador y
        // se mueve aparte. Un fantasma puede estar solo ahí: el producto en
        // cero y la variante en uno. Mirando solo `inventario` la pantalla
        // decía "no hay nada apartado" con el desglose de tapizados diciendo
        // lo contrario.
        $reservadoVariantes = (int) $this->sinReventar(fn () => InventarioVariante::whereHas(
                'variante', fn ($q) => $q->where('producto_id', $productoId)
            )
            ->when($tiendaPedida, fn ($q) => $q->where('tienda_id', $tiendaPedida))
            ->sum('cantidad_reservada'), "lo apartado por tapizado del producto {$productoId}");

        // En la fábrica no solo apartan las órdenes: un surtido pendiente
        // también retiene stock hasta que la tienda lo acepte o lo rechace (la
        // misma cuenta de descuadres()). Sin esto, en la Reserva se veía
        // "apartado sin orden" donde lo que había era un surtido en camino.
        $surtidos = ($fabricaId && ($tiendaId === null || $tiendaId === (int) $fabricaId))
            ? $this->sinReventar(fn () => $this->surtidosQueApartan($productoId, (int) $fabricaId),
                "los surtidos que apartan el producto {$productoId}")
            : [];

        return response()->json([
            'ordenes'          => $reservas,
            'surtidos'         => $surtidos ?? [],
            'reservado_actual' => $reservadoActual,
            'reservado_variantes' => $reservadoVariantes,
            'por_tienda'       => $porTienda,
            // La respuesta dice de qué tienda habla. La pantalla se apoya en
            // esto para saber si puede concluir algo del contador: sin ello
            // no distingue "no hay nada" de "no es de tu tienda".
            'responde_por_tienda' => true,
            // Las órdenes de este producto que se entregaron y nunca
            // descontaron. Es la otra cara de un apartado que nadie sostiene,
            // y la pregunta que había que salir a responder a otro panel:
            // ¿la unidad todavía está en la tienda o ya se la llevó el cliente?
            //
            // Va protegido: es un dato DE MÁS. Si algo falla aquí —una
            // columna que todavía no migró, una orden con datos raros— quien
            // abre la pantalla tiene que seguir viendo su lista de apartados,
            // que es a lo que venía. El error queda en el log, no en su cara.
            'entregas_sin_descontar' => $this->sinReventar(
                fn () => $this->entregasSinDescontarDe($productoId, $tiendaId),
                "entregas sin descontar del producto {$productoId}",
            ),
            // El detalle que va arriba no es el de la tienda que se preguntó:
            // es solo el de la de quien mira. La pantalla lo dice en vez de
            // dar a entender que no hay nada apartado.
            'detalle_limitado' => $detalleLimitado,
            'tienda_detalle'   => $tiendaDetalle,
        ]);
    }

    /**
     * Corre algo que es un añadido, no el plato principal.
     *
     * Si revienta, la pantalla que lo pidió no puede irse abajo entera: se
     * devuelve nada y el motivo queda en el log con su tag, que es donde se
     * puede leer después. Un dato de más que falla no puede costar el dato
     * principal.
     */
    /**
     * Los surtidos de la fábrica que todavía esperan respuesta y llevan este
     * producto: cada uno tiene apartado en la Reserva lo que manda, hasta que
     * la tienda lo acepte, lo rechace o se cancele (ver SurtidoController).
     */
    private function surtidosQueApartan(int $productoId, int $fabricaId): array
    {
        return SurtidoTienda::where('estado', 'pendiente')
            ->whereHas('surtido', fn ($q) => $q->where('fuente_fabrica', true))
            ->whereHas('items', fn ($q) => $q->where('producto_id', $productoId))
            ->with([
                'surtido:id,estado,programado_para,created_at',
                'tienda:id,nombre',
                'vendedorValidador:id,nombre',
                'items' => fn ($q) => $q->where('producto_id', $productoId),
            ])
            ->orderBy('id')
            ->get()
            ->map(fn ($st) => [
                'surtido_id'      => (int) $st->surtido_id,
                'surtido_tienda_id' => (int) $st->id,
                'tienda_id'       => $fabricaId,
                'destino_nombre'  => $st->tienda?->nombre,
                'recibe_nombre'   => $st->vendedorValidador?->nombre,
                'cantidad'        => (int) $st->items->sum('cantidad'),
                'programado_para' => $st->surtido?->estado === 'programado'
                    ? $st->surtido->programado_para?->toIso8601String() : null,
                'enviado_en'      => $st->surtido?->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    private function sinReventar(callable $fn, string $que)
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            \Log::warning("[DECASA] No se pudo calcular {$que}: " . $e->getMessage(), [
                'archivo' => $e->getFile() . ':' . $e->getLine(),
            ]);
            return null;
        }
    }

    /**
     * De este producto, qué órdenes ya entregadas nunca descontaron inventario.
     *
     * Es la pregunta que sigue a "hay 1 apartado y ninguna orden lo sostiene":
     * ¿la unidad sigue en la tienda o ya se la llevó el cliente? Si aparece
     * aquí, ya salió — y entonces "En tienda" también está de más, no solo el
     * apartado. Sin esto había que ir al panel de descuadres a buscarlo entre
     * todo el catálogo.
     *
     * Se detecta por ausencia, igual que `calcularEntregasSinDescontar()`: los
     * dos caminos que entregan anotan siempre un movimiento de salida con
     * motivo "Entrega orden #{id}". Si no está, esa entrega no tocó el
     * inventario.
     *
     * @param int|null $tiendaId  null = todas las tiendas
     */
    private function entregasSinDescontarDe(int $productoId, ?int $tiendaId): \Illuminate\Support\Collection
    {
        // La orden entera, sin lista de columnas: la referencia que se muestra
        // se arma con media docena de campos y basta que uno no esté en la
        // lista —o que todavía no exista en la base— para tumbar la consulta.
        // Son pocas filas; no vale la pena asumir ese riesgo por unos bytes.
        $items = OrdenItem::with('orden')
            ->where('producto_id', $productoId)
            ->where('es_personalizado', false)
            ->where('producto_unico', false)
            ->whereNull('devuelto_en')
            ->whereHas('orden', fn ($q) => $q->where('estado', 'entregado'))
            ->get()
            ->filter(fn ($item) => $item->orden !== null);

        if ($items->isEmpty()) return collect();

        $cubiertos = [];
        InventarioMovimiento::where('producto_id', $productoId)
            ->where('tipo', 'salida')
            ->where('motivo', 'like', 'Entrega orden #%')
            ->get(['tienda_id', 'motivo'])
            ->each(function ($m) use (&$cubiertos) {
                if (preg_match('/^Entrega orden #(\d+)/', $m->motivo, $x)) {
                    $cubiertos["{$x[1]}-{$m->tienda_id}"] = true;
                }
            });

        return $items
            ->map(fn ($item) => [
                'item'   => $item,
                'tienda' => (int) ($item->tienda_origen_id ?? $item->orden->tienda_id),
            ])
            ->filter(fn ($f) => ! isset($cubiertos["{$f['item']->orden_id}-{$f['tienda']}"]))
            ->when($tiendaId, fn ($c) => $c->where('tienda', $tiendaId))
            ->groupBy(fn ($f) => $f['item']->orden_id)
            ->map(fn ($g) => [
                'orden_id'   => (int) $g->first()['item']->orden_id,
                'referencia' => $g->first()['item']->orden->referencia,
                'tienda_id'  => $g->first()['tienda'],
                'cantidad'   => (int) collect($g)->sum(fn ($f) => $f['item']->cantidad),
            ])
            ->values();
    }

    /**
     * GET /api/inventario/descuadres
     *
     * Dos formas distintas de que el inventario mienta, y hay que
     * distinguirlas porque se corrigen de maneras distintas:
     *
     *  - `reservados`: `cantidad_reservada` no coincide con ninguna orden
     *    real que lo tenga apartado (se canceló, se borró, se le cambió el
     *    producto...). Ahí la unidad NUNCA salió de la tienda — se corrige
     *    soltando el número, sin tocar cuánto hay.
     *  - `entregas_sin_descontar`: la orden SÍ se entregó (su estado ya dice
     *    `entregado`), pero el paso que descuenta inventario nunca corrió —
     *    no hay un movimiento de salida que lo respalde. Ahí la unidad SÍ
     *    salió de la tienda de verdad; se corrige bajando Disponible Y
     *    Reservado juntos, como si la entrega se completara ahora.
     *
     * Confundir una con la otra es el error real: soltar solo el Reservado
     * de una entrega ya hecha deja el Disponible mintiendo para siempre —
     * la tienda queda "con" una unidad que en realidad ya se vendió.
     */
    public function descuadres(Request $request)
    {
        if ($request->user()->rol !== 'supervisor') {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        return response()->json([
            'reservados'             => $this->calcularReservadosFantasma(),
            'reservados_variante'    => $this->calcularReservadosFantasmaVariante(),
            'entregas_sin_descontar' => $this->calcularEntregasSinDescontar(),
        ]);
    }

    /**
     * Cuánto debería estar reservado por producto+tienda ("real"), y con eso
     * cada fila de `inventario` donde el contador no coincide. La usan
     * `descuadres()` para reportar y `corregirDescuadre()` para saber a qué
     * número dejar el contador — así las dos nunca se desincronizan entre sí.
     */
    private function calcularReservadosFantasma(): \Illuminate\Support\Collection
    {
        // Cuánto debería estar reservado, sumado por producto+tienda.
        $reales = OrdenItem::with(['orden:id,estado,tienda_id'])
            ->where('es_personalizado', false)
            ->where('producto_unico', false)
            ->whereNotNull('producto_id')
            // Igual que en `reservas()`: un ítem devuelto para cambiarlo por
            // otro (`cambiarProducto`) ya liberó su reserva al entregarse; que
            // la orden haya reabierto a `pendiente_anticipo` no lo revive.
            ->whereNull('devuelto_en')
            ->whereHas('orden', fn ($q) => $q->whereNotIn('estado', Orden::ESTADOS_SIN_RESERVA))
            ->get()
            ->filter(fn ($item) => $item->orden !== null)
            ->groupBy(fn ($item) => $item->producto_id . '-' . ($item->tienda_origen_id ?? $item->orden->tienda_id))
            ->map(fn ($items) => (int) $items->sum('cantidad'));

        // Lo que un surtido de fábrica aún pendiente tiene retenido — vive en
        // el inventario de la fábrica, no en ninguna orden.
        $fabricaId = Tienda::where('es_fabrica', true)->value('id');
        if ($fabricaId) {
            SurtidoTienda::where('estado', 'pendiente')
                ->whereHas('surtido', fn ($q) => $q->where('fuente_fabrica', true))
                ->with('items:surtido_tienda_id,producto_id,cantidad')
                ->get()
                ->flatMap(fn ($st) => $st->items)
                ->groupBy('producto_id')
                ->map(fn ($items) => (int) $items->sum('cantidad'))
                ->each(function ($cant, $productoId) use (&$reales, $fabricaId) {
                    $key = $productoId . '-' . $fabricaId;
                    $reales[$key] = ($reales[$key] ?? 0) + $cant;
                });
        }

        return Inventario::where('cantidad_reservada', '<>', 0)
            ->with('producto:id,nombre', 'tienda:id,nombre')
            ->get()
            ->map(function ($inv) use ($reales) {
                $real = (int) ($reales[$inv->producto_id . '-' . $inv->tienda_id] ?? 0);
                return [
                    'producto_id'     => $inv->producto_id,
                    'producto_nombre' => $inv->producto->nombre ?? '—',
                    'tienda_id'       => $inv->tienda_id,
                    'tienda_nombre'   => $inv->tienda->nombre ?? '—',
                    'contador'        => (int) $inv->cantidad_reservada,
                    'real'            => $real,
                    'diferencia'      => (int) $inv->cantidad_reservada - $real,
                ];
            })
            ->filter(fn ($r) => $r['diferencia'] !== 0)
            ->sortByDesc(fn ($r) => abs($r['diferencia']))
            ->values();
    }

    /**
     * Lo mismo que `calcularReservadosFantasma()`, pero para
     * `inventario_variantes` — la tabla que guarda cuánto hay reservado de
     * UNA tela/medida puntual, aparte del total del producto. Es un
     * contador propio que se mueve solo (increment/decrement) en los mismos
     * sitios donde se toca el del producto, así que se puede desincronizar
     * igual, y ninguna de las auditorías anteriores lo revisaba: solo
     * miraban `inventario`, nunca `inventario_variantes`.
     */
    private function calcularReservadosFantasmaVariante(): \Illuminate\Support\Collection
    {
        $reales = OrdenItem::with(['orden:id,estado,tienda_id'])
            ->where('es_personalizado', false)
            ->where('producto_unico', false)
            ->whereNotNull('variante_id')
            ->whereNull('devuelto_en')
            ->whereHas('orden', fn ($q) => $q->whereNotIn('estado', Orden::ESTADOS_SIN_RESERVA))
            ->get()
            ->filter(fn ($item) => $item->orden !== null)
            ->groupBy(fn ($item) => $item->variante_id . '-' . ($item->tienda_origen_id ?? $item->orden->tienda_id))
            ->map(fn ($items) => (int) $items->sum('cantidad'));

        return InventarioVariante::where('cantidad_reservada', '<>', 0)
            ->with('variante:id,producto_id,marca,marca_tela,nombre_color,medida', 'variante.producto:id,nombre', 'tienda:id,nombre')
            ->get()
            ->map(function ($inv) use ($reales) {
                $real     = (int) ($reales[$inv->variante_id . '-' . $inv->tienda_id] ?? 0);
                $variante = $inv->variante;
                return [
                    'variante_id'     => $inv->variante_id,
                    'producto_nombre' => $variante?->producto?->nombre ?? '—',
                    'variante_nombre' => trim(implode(' · ', array_filter([
                        $variante?->marca, $variante?->marca_tela, $variante?->nombre_color, $variante?->medida,
                    ]))) ?: 'Sin nombre',
                    'tienda_id'       => $inv->tienda_id,
                    'tienda_nombre'   => $inv->tienda->nombre ?? '—',
                    'contador'        => (int) $inv->cantidad_reservada,
                    'real'            => $real,
                    'diferencia'      => (int) $inv->cantidad_reservada - $real,
                ];
            })
            ->filter(fn ($r) => $r['diferencia'] !== 0)
            ->sortByDesc(fn ($r) => abs($r['diferencia']))
            ->values();
    }

    /**
     * Órdenes ya `entregado` cuyo ítem de stock nunca generó el movimiento de
     * salida que debía descontar inventario — la prueba de que el paso que
     * descuenta (`descontarStockPorEntrega` o `DespachoController::entregar`)
     * no corrió para ese ítem. Se detecta por ausencia, no por sospecha:
     * ambos caminos anotan siempre un `InventarioMovimiento` tipo `salida`
     * con motivo que empieza en "Entrega orden #{id}"; si no existe ese
     * movimiento para el producto+tienda exactos del ítem, la entrega nunca
     * tocó el inventario.
     */
    private function calcularEntregasSinDescontar(): \Illuminate\Support\Collection
    {
        $itemsEntregados = OrdenItem::with(['orden:id,estado,tienda_id,numero_orden,serie,serie_numero,cotizacion_numero'])
            ->where('es_personalizado', false)
            ->where('producto_unico', false)
            ->whereNotNull('producto_id')
            ->whereNull('devuelto_en')
            ->whereHas('orden', fn ($q) => $q->where('estado', 'entregado'))
            ->get()
            ->filter(fn ($item) => $item->orden !== null);

        if ($itemsEntregados->isEmpty()) {
            return collect();
        }

        // Todo movimiento de entrega ya hecho, indexado por orden+producto+
        // tienda — así each ítem se pregunta "¿el mío ya está aquí?" sin
        // volver a la base de datos por cada uno.
        $cubiertos = [];
        InventarioMovimiento::where('tipo', 'salida')
            ->where('motivo', 'like', 'Entrega orden #%')
            ->get(['producto_id', 'tienda_id', 'motivo'])
            ->each(function ($m) use (&$cubiertos) {
                if (preg_match('/^Entrega orden #(\d+)/', $m->motivo, $match)) {
                    $cubiertos["{$match[1]}-{$m->producto_id}-{$m->tienda_id}"] = true;
                }
            });

        $pendientes = $itemsEntregados
            ->filter(function ($item) use ($cubiertos) {
                $tienda = $item->tienda_origen_id ?? $item->orden->tienda_id;
                return ! isset($cubiertos["{$item->orden_id}-{$item->producto_id}-{$tienda}"]);
            })
            ->groupBy(fn ($item) => $item->producto_id . '-' . ($item->tienda_origen_id ?? $item->orden->tienda_id));

        // El inventario, el nombre del producto y el de la tienda de todas las
        // filas en tres consultas, no tres por fila (con muchas filas eran
        // miles de viajes a la base).
        $productoIds = $pendientes->map(fn ($g) => $g->first()->producto_id)->unique()->values();
        $inventarios = Inventario::whereIn('producto_id', $productoIds)->get()
            ->keyBy(fn ($i) => $i->producto_id . '-' . $i->tienda_id);
        $productos   = \App\Models\Producto::whereIn('id', $productoIds)->get()->keyBy('id');
        $tiendas     = Tienda::all()->keyBy('id');

        return $pendientes
            ->map(function ($items) use ($inventarios) {
                $primero = $items->first();
                $tienda  = $primero->tienda_origen_id ?? $primero->orden->tienda_id;
                $inv     = $inventarios[$primero->producto_id . '-' . $tienda] ?? null;

                return [
                    'producto_id'         => $primero->producto_id,
                    'tienda_id'           => $tienda,
                    'cantidad_pendiente'  => (int) $items->sum('cantidad'),
                    'disponible_actual'   => (int) ($inv->cantidad_disponible ?? 0),
                    'ordenes'             => $items->map(fn ($i) => $i->orden->referencia)->unique()->values()->all(),
                    // Una fila puede juntar varias órdenes (el mismo producto+
                    // tienda sin descontar en más de una). `corregirDescuadre`
                    // necesita el detalle por orden, no solo el total: cada
                    // una se anota con SU propio movimiento "Entrega orden
                    // #{id}" — el mismo formato que ya busca este método — así
                    // una vez corregida, la próxima auditoría la ve cubierta y
                    // no la vuelve a reportar.
                    'detalle'             => $items->groupBy('orden_id')->map(fn ($g, $ordenId) => [
                        'orden_id'   => (int) $ordenId,
                        'referencia' => $g->first()->orden->referencia,
                        'cantidad'   => (int) $g->sum('cantidad'),
                    ])->values()->all(),
                ];
            })
            ->values()
            ->map(function ($fila) use ($productos, $tiendas) {
                $prod   = $productos[$fila['producto_id']] ?? null;
                $tienda = $tiendas[$fila['tienda_id']] ?? null;
                return array_merge($fila, [
                    'producto_nombre' => $prod->nombre ?? '—',
                    'tienda_nombre'   => $tienda->nombre ?? '—',
                    'disponible_despues' => max(0, $fila['disponible_actual'] - $fila['cantidad_pendiente']),
                ]);
            })
            ->sortByDesc('cantidad_pendiente')
            ->values();
    }

    /**
     * POST /api/inventario/descuadres/corregir
     * body: { tipo: 'reservado'|'reservado_variante'|'entrega', producto_id
     *         O variante_id, tienda_id } → uno solo
     *       { todos: true }              → las tres categorías, todo lo que
     *         salga en ese momento
     *
     * `reservado` y `reservado_variante` solo tocan `cantidad_reservada`
     * (del producto o de la variante) — la unidad nunca salió de la tienda.
     * `entrega` baja Disponible Y Reservado juntos — la unidad sí salió, se
     * está completando una entrega que quedó a medias. Cada una queda
     * anotada como un movimiento más, con quién la corrigió.
     */
    public function corregirDescuadre(Request $request)
    {
        $usuario = $request->user();
        if ($usuario->rol !== 'supervisor') {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $data = $request->validate([
            'tipo'        => 'required_without:todos|in:reservado,reservado_variante,entrega',
            'producto_id' => 'required_if:tipo,reservado,entrega|integer',
            'variante_id' => 'required_if:tipo,reservado_variante|integer',
            'tienda_id'   => 'required_without:todos|integer',
            'todos'       => 'nullable|boolean',
        ]);

        $todos = $data['todos'] ?? false;

        $reservados = $this->calcularReservadosFantasma();
        $reservadosVariante = $this->calcularReservadosFantasmaVariante();
        $entregas   = $this->calcularEntregasSinDescontar();

        if (! $todos) {
            if ($data['tipo'] === 'reservado') {
                $reservados = $reservados->filter(fn ($d) =>
                    (int) $d['producto_id'] === (int) $data['producto_id'] && (int) $d['tienda_id'] === (int) $data['tienda_id']
                );
                $reservadosVariante = collect();
                $entregas = collect();
            } elseif ($data['tipo'] === 'reservado_variante') {
                $reservadosVariante = $reservadosVariante->filter(fn ($d) =>
                    (int) $d['variante_id'] === (int) $data['variante_id'] && (int) $d['tienda_id'] === (int) $data['tienda_id']
                );
                $reservados = collect();
                $entregas = collect();
            } else {
                $entregas = $entregas->filter(fn ($d) =>
                    (int) $d['producto_id'] === (int) $data['producto_id'] && (int) $d['tienda_id'] === (int) $data['tienda_id']
                );
                $reservados = collect();
                $reservadosVariante = collect();
            }

            if ($reservados->isEmpty() && $reservadosVariante->isEmpty() && $entregas->isEmpty()) {
                return response()->json(['message' => 'Ese producto ya no tiene descuadre — puede que ya se haya corregido.'], 422);
            }
        }

        $corregidos = DB::transaction(function () use ($reservados, $reservadosVariante, $entregas, $usuario) {
            foreach ($reservados as $d) {
                Inventario::where('producto_id', $d['producto_id'])
                    ->where('tienda_id', $d['tienda_id'])
                    ->update(['cantidad_reservada' => $d['real']]);

                InventarioMovimiento::create([
                    'producto_id' => $d['producto_id'],
                    'tienda_id'   => $d['tienda_id'],
                    // Casi siempre se está soltando de más de lo que hay
                    // comprometido; si por algún otro bug fuera al revés, el
                    // motivo lo deja explícito de todas formas.
                    'tipo'        => $d['diferencia'] > 0 ? 'liberacion' : 'reserva',
                    'cantidad'    => abs($d['diferencia']),
                    'motivo'      => "Corrección de descuadre: reservado pasó de {$d['contador']} a {$d['real']} ({$usuario->nombre})",
                    'usuario_id'  => $usuario->id,
                ]);
            }

            foreach ($reservadosVariante as $d) {
                InventarioVariante::where('variante_id', $d['variante_id'])
                    ->where('tienda_id', $d['tienda_id'])
                    ->update(['cantidad_reservada' => $d['real']]);

                InventarioMovimiento::create([
                    'producto_id' => \App\Models\ProductoVariante::find($d['variante_id'])?->producto_id,
                    'tienda_id'   => $d['tienda_id'],
                    'variante_id' => $d['variante_id'],
                    'tipo'        => $d['diferencia'] > 0 ? 'liberacion' : 'reserva',
                    'cantidad'    => abs($d['diferencia']),
                    'motivo'      => "Corrección de descuadre (variante {$d['variante_nombre']}): reservado pasó de {$d['contador']} a {$d['real']} ({$usuario->nombre})",
                    'usuario_id'  => $usuario->id,
                ]);
            }

            foreach ($entregas as $d) {
                // `disponible_despues` ya viene calculado (y topado en 0) desde
                // `calcularEntregasSinDescontar()` — se usa ese número fijo en
                // vez de una resta en SQL para que la misma sentencia sirva en
                // MySQL (producción) y SQLite (tests): ninguno de los dos tiene
                // una función de "máximo" compatible con el otro.
                Inventario::where('producto_id', $d['producto_id'])
                    ->where('tienda_id', $d['tienda_id'])
                    ->update([
                        'cantidad_disponible' => $d['disponible_despues'],
                        // El "real" de reservado ya excluye las órdenes entregadas
                        // (`calcularReservadosFantasma` las descarta), así que no
                        // hay que restarle nada aparte aquí — solo bajar disponible
                        // completa lo que la entrega no alcanzó a descontar.
                    ]);

                // Un movimiento POR ORDEN, no uno solo agrupado — y con el
                // mismo formato ("Entrega orden #{id}") que
                // `calcularEntregasSinDescontar()` busca para saber que una
                // orden ya quedó cubierta. Sin esto, la próxima auditoría
                // seguía viendo estas mismas órdenes como "sin descontar" —
                // "Corregir" bajaba el número pero nunca se daba por hecho.
                foreach ($d['detalle'] as $orden) {
                    InventarioMovimiento::create([
                        'producto_id' => $d['producto_id'],
                        'tienda_id'   => $d['tienda_id'],
                        'tipo'        => 'salida',
                        'cantidad'    => $orden['cantidad'],
                        'motivo'      => "Entrega orden #{$orden['orden_id']} — corrección de descuadre ({$usuario->nombre})",
                        'usuario_id'  => $usuario->id,
                    ]);
                }
            }

            return $reservados->count() + $reservadosVariante->count() + $entregas->count();
        });

        return response()->json(['corregidos' => $corregidos]);
    }
}
