<?php

namespace App\Http\Controllers;

use App\Models\Inventario;
use App\Models\InventarioMovimiento;
use App\Models\InventarioVariante;
use App\Models\Producto;
use App\Models\ProductoVariante;
use App\Models\Tienda;
use App\Events\InventarioActualizado;
use App\Services\SeccionesReserva;
use App\Support\OrdenExistencias;
use App\Support\ValorInventario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReservaController extends Controller
{
    private function fabrica(): Tienda
    {
        return Tienda::where('es_fabrica', true)->firstOrFail();
    }

    /** GET /reserva/info — ID y nombre de la fábrica */
    public function info()
    {
        return response()->json($this->fabrica()->only(['id', 'nombre', 'es_fabrica']));
    }

    /** GET /reserva/inventario — inventario paginado de fábrica (supervisor) */
    public function inventario(Request $request)
    {
        $fabrica   = $this->fabrica();
        $search    = $request->query('search', '');
        $page      = (int) $request->query('page', 1);
        $categoria = $request->query('categoria', '');

        $query = DB::table('productos')
            ->leftJoin('inventario', function ($join) use ($fabrica) {
                $join->on('inventario.producto_id', '=', 'productos.id')
                     ->where('inventario.tienda_id', '=', $fabrica->id);
            })
            // Los que salieron de Prefabricados sin estar en el inventario quedan
            // apagados hasta que les pongan precio, pero sus unidades están aquí.
            ->where(fn ($w) => \App\Support\Esquema::columna('productos', 'por_completar')
                ? $w->where('productos.activo', true)->orWhere('productos.por_completar', true)
                : $w->where('productos.activo', true))
            ->select(
                DB::raw(\App\Support\Esquema::columna('productos', 'por_completar') ? 'productos.por_completar as prod_por_completar' : '0 as prod_por_completar'),
                'productos.id as producto_id',
                'productos.nombre as prod_nombre',
                'productos.categoria as prod_categoria',
                'productos.foto_url as prod_foto_url',
                'productos.precio_base as prod_precio_base',
                'productos.es_tapizado as prod_es_tapizado',
                'productos.tiene_tallas as prod_tiene_tallas',
                DB::raw('COALESCE(inventario.id, 0) as inv_id'),
                DB::raw('COALESCE(inventario.cantidad_disponible, 0) as cantidad_disponible'),
                DB::raw('COALESCE(inventario.cantidad_reservada, 0) as cantidad_reservada'),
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
        // Igual que Inventario: de más a menos stock también en "Todas" (antes
        // iba por nombre y los de 0 quedaban revueltos entre los que sí hay),
        // con el mismo menú de orden y filtro de existencias. En la fábrica no
        // se usa el mínimo de stock: "bajo_minimo" se ignora.
        $existencia = $request->query('existencia');

        // Ver solo un apartado (o lo que no tiene: "sin"). Ordenado por stock,
        // manda lo que hay ALLÍ, que es lo que se está mirando.
        $seccion = (string) $request->query('seccion', '');
        if ($seccion !== '' && SeccionesReserva::hay()) {
            $enApartados = '(SELECT COALESCE(SUM(e.cantidad), 0) FROM reserva_seccion_existencias e WHERE e.producto_id = productos.id';
            $alli = $seccion === 'sin'
                ? "(COALESCE(inventario.cantidad_disponible, 0) - {$enApartados}))"
                : $enApartados . ' AND e.seccion_id = ' . (int) $seccion . ')';
            $query->whereRaw("{$alli} > 0");
            if (in_array($request->query('orden'), [null, '', 'stock_desc'], true)) {
                $query->orderByRaw("{$alli} DESC");
            } elseif ($request->query('orden') === 'stock_asc') {
                $query->orderByRaw("{$alli} ASC");
            }
        }

        OrdenExistencias::aplicar(
            $query,
            $request->query('orden'),
            $existencia === 'bajo_minimo' ? null : $existencia,
        );

        $paginated = $query->paginate(20, ['*'], 'page', $page);

        // En qué apartados está cada uno de esta página (una sola consulta).
        $ubicado = SeccionesReserva::de(SeccionesReserva::PRODUCTO, $paginated->getCollection()->pluck('producto_id')->all());

        $paginated->getCollection()->transform(function ($row) use (&$ubicado) {
            $donde = $ubicado[$row->producto_id] ?? [];
            // Por si algo bajó el stock sin pasar por el kardex.
            if ($donde && array_sum(array_column($donde, 'cantidad')) > (int) $row->cantidad_disponible) {
                SeccionesReserva::cuadrar(SeccionesReserva::PRODUCTO, (int) $row->producto_id, (int) $row->cantidad_disponible);
                $donde = SeccionesReserva::de(SeccionesReserva::PRODUCTO, [$row->producto_id])[$row->producto_id] ?? [];
            }
            $row->secciones = $donde;
            $row->stock_libre = $row->cantidad_disponible - $row->cantidad_reservada;
            $row->bajo_stock  = $row->cantidad_disponible <= 0;
            $row->producto = (object) [
                'id'         => $row->producto_id,
                'nombre'     => $row->prod_nombre,
                'categoria'  => $row->prod_categoria,
                'foto_url'    => $row->prod_foto_url,
                'precio_base' => (float) $row->prod_precio_base,
                'es_tapizado'  => (bool) $row->prod_es_tapizado,
                'tiene_tallas' => (bool) $row->prod_tiene_tallas,
                'por_completar' => (bool) $row->prod_por_completar,
            ];
            return $row;
        });

        return response()->json($paginated);
    }

    /**
     * GET /reserva/resumen?categoria=sofas — el total de la fábrica arriba de la
     * lista: cuántos productos y unidades hay y cuánta plata es (unidades ×
     * precio de venta, con variantes: misma regla que Inventario, ver
     * ValorInventario). Sin categoría = todo, con el reparto por categoría.
     *
     * La lista llega paginada; sumar lo cargado daría un total a medias.
     * La plata solo se le manda al supervisor (dueño, 2026-11-06: "solo
     * supervisores"; tener acceso a la Reserva no basta).
     */
    public function resumen(Request $request)
    {
        $fabrica   = $this->fabrica();
        $categoria = $request->query('categoria');
        $categoria = is_string($categoria) && trim($categoria) !== '' ? $categoria : null;

        $valor = ValorInventario::resumen(ValorInventario::filas($fabrica->id, $categoria));
        $t = $valor['total'];

        $usuario  = $request->user();
        $verPlata = (bool) $usuario?->puede('inventario.ver_valor');

        $productos = DB::table('productos')
            ->where('activo', true)
            ->when($categoria !== null, fn ($q) => $q->where('categoria', $categoria))
            ->count();

        $soloUnidades = fn (array $b) => collect($b)->only([
            'categoria', 'productos_con_stock', 'unidades', 'apartadas', 'libres',
        ])->all();

        $respuesta = [
            'categoria'           => $categoria ?? '',
            'productos'           => $productos,
            'productos_con_stock' => collect($valor['por_categoria'])->sum('productos_con_stock'),
            'cantidad_disponible' => $t['unidades'],
            'cantidad_reservada'  => $t['apartadas'],
            'stock_libre'         => $t['libres'],
        ];

        if ($verPlata) {
            $respuesta += [
                'valor'          => round($t['valor'], 2),
                'valor_apartado' => round($t['valor_apartado'], 2),
                'valor_libre'    => round($t['valor_libre'], 2),
                'sin_marcar'     => $t['sin_marcar'],
            ];
        }

        if ($categoria === null) {
            $respuesta['por_categoria'] = $verPlata
                ? $valor['por_categoria']
                : collect($valor['por_categoria'])->map($soloUnidades)->sortByDesc('unidades')->values();
        }

        return response()->json($respuesta);
    }

    /** GET /reserva/stock-lote?ids[]=1&ids[]=2 — stock libre por producto (todos los roles) */
    public function stockLote(Request $request)
    {
        $fabrica = $this->fabrica();
        $ids     = array_filter(array_map('intval', (array) $request->query('ids', [])));

        if (empty($ids)) {
            return response()->json([]);
        }

        // Stock a nivel de producto (no-tapizado)
        $rows = Inventario::where('tienda_id', $fabrica->id)
            ->whereIn('producto_id', $ids)
            ->get(['producto_id', 'cantidad_disponible', 'cantidad_reservada']);

        $result = [];
        foreach ($rows as $r) {
            $result[$r->producto_id] = max(0, $r->cantidad_disponible - $r->cantidad_reservada);
        }

        // Stock a nivel de variante (tapizado) — suma libre por producto
        $varianteRows = DB::table('inventario_variantes')
            ->join('producto_variantes', 'producto_variantes.id', '=', 'inventario_variantes.variante_id')
            ->where('inventario_variantes.tienda_id', $fabrica->id)
            ->whereIn('producto_variantes.producto_id', $ids)
            ->where('producto_variantes.activo', true)
            ->groupBy('producto_variantes.producto_id')
            ->selectRaw('producto_variantes.producto_id, SUM(inventario_variantes.cantidad_disponible - inventario_variantes.cantidad_reservada) as stock_libre')
            ->get();

        // Lo marcado por variantes es parte del total, no algo aparte: el libre
        // es el mayor de los dos. Antes la suma de variantes pisaba el total y
        // un sofá con 5 unidades, 2 marcadas de una tela, salía con 2.
        foreach ($varianteRows as $v) {
            $libre = max(0, (int) $v->stock_libre);
            if ($libre > ($result[$v->producto_id] ?? 0)) {
                $result[$v->producto_id] = $libre;
            }
        }

        return response()->json($result);
    }

    /** POST /reserva/entrada — agregar stock a fábrica (supervisor) */
    public function entrada(Request $request)
    {
        $data = $request->validate([
            'producto_id' => 'required|exists:productos,id',
            'cantidad'    => 'required|integer|min:1',
            'motivo'      => 'nullable|string|max:200',
            // En qué apartado quedan (opcional).
            'seccion_id'  => 'nullable|integer|min:0',
        ]);

        $fabrica = $this->fabrica();

        $inv = DB::transaction(function () use ($data, $fabrica, $request) {
            $inv = Inventario::firstOrCreate(
                ['producto_id' => $data['producto_id'], 'tienda_id' => $fabrica->id],
                ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
            );
            $inv->increment('cantidad_disponible', $data['cantidad']);
            if (! empty($data['seccion_id'])) {
                SeccionesReserva::sumar(SeccionesReserva::PRODUCTO, (int) $data['producto_id'], (int) $data['seccion_id'], (int) $data['cantidad']);
            }

            InventarioMovimiento::create([
                'producto_id' => $data['producto_id'],
                'tienda_id'   => $fabrica->id,
                'usuario_id'  => $request->user()->id,
                'tipo'        => 'entrada',
                'cantidad'    => $data['cantidad'],
                'motivo'      => $data['motivo'] ?? 'Entrada a fábrica',
            ]);

            return $inv->fresh();
        });

        event(new InventarioActualizado($fabrica->id, (int) $data['producto_id'], 'entrada'));

        return response()->json([
            'producto_id'         => $inv->producto_id,
            'cantidad_disponible' => $inv->cantidad_disponible,
            'cantidad_reservada'  => $inv->cantidad_reservada,
            'stock_libre'         => $inv->cantidad_disponible - $inv->cantidad_reservada,
        ]);
    }

    /** POST /reserva/salida — quitar stock de fábrica (supervisor) */
    public function salida(Request $request)
    {
        $data = $request->validate([
            'producto_id' => 'required|exists:productos,id',
            'cantidad'    => 'required|integer|min:1',
            'motivo'      => 'nullable|string|max:200',
            // De dónde salen (0 = de lo que está sin apartado). Sin decirlo,
            // primero de lo sin apartado y luego del que más tenga.
            'seccion_id'  => 'nullable|integer|min:0',
        ]);

        $fabrica = $this->fabrica();

        $inv = DB::transaction(function () use ($data, $fabrica, $request) {
            $inv = Inventario::where('producto_id', $data['producto_id'])
                ->where('tienda_id', $fabrica->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lo apartado (surtidos esperando que la tienda los reciba, órdenes
            // que salen de la fábrica) no se puede quitar: antes solo se miraba
            // el total y la salida se llevaba unidades ya comprometidas; al
            // aceptar el surtido, la fábrica quedaba en negativo.
            $libre = $inv->cantidad_disponible - $inv->cantidad_reservada;
            if ($libre < $data['cantidad']) {
                abort(422, $inv->cantidad_reservada > 0
                    ? "Solo hay " . max(0, $libre) . " libre(s): {$inv->cantidad_reservada} están reservadas para surtidos u órdenes."
                    : 'No hay suficiente stock disponible en fábrica.');
            }

            // Validar que el stock base resultante no quede por debajo de lo asignado a variantes
            $asignadoConfigs = DB::table('inventario_variante_configs as ivc')
                ->join('producto_variante_configs as pvc', 'ivc.config_id', '=', 'pvc.id')
                ->where('ivc.tienda_id', $fabrica->id)
                ->where('pvc.producto_id', $data['producto_id'])
                ->sum('ivc.cantidad_disponible');

            $asignadoVariantes = DB::table('inventario_variantes as iv')
                ->join('producto_variantes as pv', 'iv.variante_id', '=', 'pv.id')
                ->where('iv.tienda_id', $fabrica->id)
                ->where('pv.producto_id', $data['producto_id'])
                ->sum('iv.cantidad_disponible');

            $maxAsignado = max((int) $asignadoConfigs, (int) $asignadoVariantes);
            $nuevoDisponible = $inv->cantidad_disponible - $data['cantidad'];

            if ($nuevoDisponible < $maxAsignado) {
                $puedeQuitar = $inv->cantidad_disponible - $maxAsignado;
                abort(422, "Hay {$maxAsignado} unidad(es) asignadas a variantes. Solo puedes quitar hasta {$puedeQuitar}.");
            }

            if (isset($data['seccion_id'])) {
                SeccionesReserva::sacar(SeccionesReserva::PRODUCTO, (int) $data['producto_id'], (int) $data['seccion_id'], (int) $data['cantidad'], (int) $inv->cantidad_disponible);
            }

            $inv->decrement('cantidad_disponible', $data['cantidad']);

            InventarioMovimiento::create([
                'producto_id' => $data['producto_id'],
                'tienda_id'   => $fabrica->id,
                'usuario_id'  => $request->user()->id,
                'tipo'        => 'salida',
                'cantidad'    => $data['cantidad'],
                'motivo'      => $data['motivo'] ?? 'Salida de fábrica',
            ]);

            return $inv->fresh();
        });

        event(new InventarioActualizado($fabrica->id, (int) $data['producto_id'], 'salida'));

        return response()->json([
            'producto_id'         => $inv->producto_id,
            'cantidad_disponible' => $inv->cantidad_disponible,
            'cantidad_reservada'  => $inv->cantidad_reservada,
            'stock_libre'         => $inv->cantidad_disponible - $inv->cantidad_reservada,
        ]);
    }

    /**
     * POST /reserva/variante-entrada
     * Agrega stock a una variante de tela en fábrica.
     * Maneja base + variante en una sola operación — no requiere stock base previo.
     */
    public function entradaVariante(Request $request)
    {
        $data = $request->validate([
            'variante_id' => 'required|exists:producto_variantes,id',
            'cantidad'    => 'required|integer|min:1',
            'motivo'      => 'nullable|string|max:200',
        ]);

        $fabrica  = $this->fabrica();
        $variante = ProductoVariante::findOrFail($data['variante_id']);

        DB::transaction(function () use ($data, $fabrica, $variante, $request) {
            // 1. Asegurar que hay suficiente stock base libre para esta variante
            $invBase = Inventario::firstOrCreate(
                ['producto_id' => $variante->producto_id, 'tienda_id' => $fabrica->id],
                ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
            );

            $totalAsignado = InventarioVariante::where('tienda_id', $fabrica->id)
                ->whereHas('variante', fn ($q) => $q->where('producto_id', $variante->producto_id)->where('activo', true))
                ->sum('cantidad_disponible');

            $sinAsignar = $invBase->cantidad_disponible - $totalAsignado;

            if ($sinAsignar < $data['cantidad']) {
                // Incrementar base automáticamente con lo que falte
                $invBase->increment('cantidad_disponible', $data['cantidad'] - $sinAsignar);
            }

            // 2. Incrementar stock de la variante
            $invVar = InventarioVariante::firstOrCreate(
                ['variante_id' => $data['variante_id'], 'tienda_id' => $fabrica->id],
                ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
            );
            $invVar->increment('cantidad_disponible', $data['cantidad']);

            // 3. Movimiento de inventario
            InventarioMovimiento::create([
                'producto_id' => $variante->producto_id,
                'tienda_id'   => $fabrica->id,
                'usuario_id'  => $request->user()->id,
                'tipo'        => 'entrada',
                'cantidad'    => $data['cantidad'],
                'motivo'      => $data['motivo'] ?? 'Entrada variante a fábrica',
            ]);
        });

        event(new InventarioActualizado($fabrica->id, $variante->producto_id, 'entrada'));

        return response()->json(['ok' => true]);
    }

    /** GET /reserva/movimientos/{productoId} — historial de fábrica para un producto */
    public function movimientos(Request $request, int $productoId)
    {
        $fabrica = $this->fabrica();

        $movimientos = InventarioMovimiento::with('usuario:id,nombre')
            ->where('producto_id', $productoId)
            ->where('tienda_id', $fabrica->id)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        return response()->json($movimientos);
    }
}
