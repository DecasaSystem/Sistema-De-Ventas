<?php

namespace App\Http\Controllers;

use App\Models\InventarioMovimiento;
use App\Models\InventarioVariante;
use App\Models\InventarioVarianteConfig;
use App\Models\InventarioVarianteCombinacion;
use App\Models\Inventario;
use App\Models\Orden;
use App\Models\ProductoVariante;
use App\Models\ProductoVarianteConfig;
use App\Models\TipoVariante;
use App\Models\TipoVarianteOpcion;
use App\Support\Esquema;
use App\Support\QuienMueveStock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProductoVarianteConfigController extends Controller
{
    /**
     * GET /api/productos/{id}/variante-configs?tienda_id=X
     * Devuelve los tipos de variante asignados a un producto con opciones, precios y stock.
     */
    public function index(Request $request, int $productoId)
    {
        return response()->json($this->deProductos([$productoId], $request->query('tienda_id'))[$productoId]);
    }

    /**
     * Las opciones de cada producto, agrupadas por tipo y con su stock:
     * [producto_id => grupos]. Lo usa también la página de tarjetas de
     * Inventario (VarianteController::detalleTarjetas), que pide 20 de una vez.
     *
     * @param int[] $ids
     */
    public function deProductos(array $ids, $tiendaId): array
    {
        $configs = ProductoVarianteConfig::whereIn('producto_id', $ids)
            ->with(['tipo', 'opcion'])
            ->get();

        $stocks = collect();
        $porTienda = collect();
        if ($tiendaId) {
            $stocks = InventarioVarianteConfig::where('tienda_id', $tiendaId)
                ->whereIn('config_id', $configs->pluck('id'))
                ->get()
                ->keyBy('config_id');
        } else {
            // Todas las tiendas: cuánto hay de cada medida en total y en cada
            // tienda. Sin esto, en la vista global las medidas salían en 0 y
            // no había forma de saber dónde estaba la de 1,40.
            // Solo tiendas abiertas, como el total del producto en Inventario.
            $filas = InventarioVarianteConfig::whereIn('config_id', $configs->pluck('id'))
                ->whereIn('tienda_id', DB::table('tiendas')->where('activa', true)->select('id'))
                ->where('cantidad_disponible', '>', 0)
                ->get(['config_id', 'tienda_id', 'cantidad_disponible']);
            $nombres   = DB::table('tiendas')->whereIn('id', $filas->pluck('tienda_id'))->pluck('nombre', 'id');
            $porTienda = $filas->groupBy('config_id')->map(fn ($g) => $g->map(fn ($f) => [
                'tienda_id'     => (int) $f->tienda_id,
                'tienda_nombre' => $nombres[$f->tienda_id] ?? '—',
                'cantidad'      => (int) $f->cantidad_disponible,
            ])->sortByDesc('cantidad')->values());
        }

        $agrupar = fn ($deUno) => $deUno
            ->groupBy('tipo_variante_id')
            ->map(function ($items, $tipoId) use ($tiendaId, $stocks, $porTienda) {
                $tipo = $items->first()->tipo;
                return [
                    'tipo_variante_id' => (int) $tipoId,
                    'tipo' => [
                        'id'            => $tipo->id,
                        'nombre'        => $tipo->nombre,
                        'afecta_precio' => $tipo->afecta_precio,
                    ],
                    'items' => $items->map(fn ($c) => [
                        'id'               => $c->id,
                        'opcion_id'        => $c->opcion_id,
                        'opcion_nombre'    => $c->opcion->nombre,
                        'precio_adicional' => (float) $c->precio_adicional,
                        // Piezas del juego de esta opción si no es el del producto (null).
                        'piezas_por_juego' => $c->piezas_por_juego ? (int) $c->piezas_por_juego : null,
                        'stock_disponible' => $tiendaId
                            ? (int) ($stocks[$c->id]?->cantidad_disponible ?? 0)
                            : (int) collect($porTienda[$c->id] ?? [])->sum('cantidad'),
                        // Solo en la vista de todas las tiendas: dónde está cada una.
                        'por_tienda'       => $tiendaId ? null : ($porTienda[$c->id] ?? []),
                    ])->values(),
                ];
            })
            ->values();

        $porProducto = $configs->groupBy('producto_id');

        return collect($ids)->mapWithKeys(fn ($id) => [$id => $agrupar($porProducto->get($id) ?? collect())])->all();
    }

    /**
     * POST /api/productos/{id}/variante-configs
     * Body: { tipo_variante_id, items:[{opcion_id, precio_adicional}] }
     * Upserta todas las configs para este producto + tipo.
     */
    public function upsert(Request $request, int $productoId)
    {
        $data = $request->validate([
            'tipo_variante_id'         => 'required|exists:tipos_variante,id',
            'items'                    => 'required|array|min:1',
            'items.*.opcion_id'        => 'required|exists:tipo_variante_opciones,id',
            'items.*.precio_adicional' => 'nullable|numeric|min:0',
        ]);

        $tipoId = (int) $data['tipo_variante_id'];

        // Si alguna opción trae su propio número de piezas por juego, el stock
        // del producto está repartido por ese tipo. Un segundo tipo lo
        // repartiría de otra manera y ya no se sabría cuántas piezas trae cada
        // unidad (ver ProductoController::ventaPorJuego).
        $otroConPiezas = ProductoVarianteConfig::where('producto_id', $productoId)
            ->where('tipo_variante_id', '!=', $tipoId)
            ->whereNotNull('piezas_por_juego')
            ->with('tipo:id,nombre')
            ->first();
        if ($otroConPiezas) {
            return response()->json([
                'message' => "Las opciones de \"{$otroConPiezas->tipo?->nombre}\" tienen su propio número de piezas por juego. "
                    . 'Con otro tipo de variante no se sabría cuántas piezas trae cada unidad: quita esas piezas primero '
                    . '(Se vende en juego) o separa el producto.',
            ], 422);
        }

        DB::transaction(function () use ($productoId, $tipoId, $data) {
            // Tiendas donde existe el producto (para auto-crear stock en 0)
            $tiendaIds = Inventario::where('producto_id', $productoId)->pluck('tienda_id');

            foreach ($data['items'] as $item) {
                $config = ProductoVarianteConfig::updateOrCreate(
                    [
                        'producto_id'      => $productoId,
                        'tipo_variante_id' => $tipoId,
                        'opcion_id'        => (int) $item['opcion_id'],
                    ],
                    [
                        'precio_adicional' => $item['precio_adicional'] ?? 0,
                    ]
                );

                // Auto-crear InventarioVarianteConfig en cada tienda (stock 0)
                // para que la opción aparezca en las cards aunque no tenga stock aún
                foreach ($tiendaIds as $tiendaId) {
                    InventarioVarianteConfig::firstOrCreate(
                        ['config_id' => $config->id, 'tienda_id' => $tiendaId],
                        ['cantidad_disponible' => 0, 'cantidad_reservada' => 0]
                    );
                }
            }
        });

        return $this->index($request, $productoId);
    }

    /**
     * GET /api/productos/{id}/variante-configs/tipo/{tipoId}/usos
     *
     * Qué tiene este producto de ese tipo antes de quitárselo desde Gestionar:
     * cada versión con su precio, stock, órdenes por entregar y recetas, y con
     * qué otro tipo se puede reemplazar. Antes la papelera preguntaba con el
     * aviso del navegador y borraba de una (usuario, 2026-12-09).
     */
    public function usosTipo(int $productoId, int $tipoId)
    {
        $producto = DB::table('productos')->where('id', $productoId)->first(['id', 'nombre', 'precio_base']);
        abort_unless($producto, 404);
        $tipo = TipoVariante::findOrFail($tipoId);

        $configs = ProductoVarianteConfig::where('producto_id', $productoId)
            ->where('tipo_variante_id', $tipoId)->with('opcion:id,nombre')->get();
        $ids = $configs->pluck('id');

        $stock    = $this->stockDeConfigs($ids);
        $abiertas = $this->ordenesPorEntregar($ids);
        $recetas  = Esquema::columna('fichas_tecnicas', 'variante_config_id')
            ? DB::table('fichas_tecnicas')->whereIn('variante_config_id', $ids)
                ->selectRaw('variante_config_id, COUNT(*) as n')->groupBy('variante_config_id')
                ->pluck('n', 'variante_config_id')
            : collect();

        // Opciones que el producto ya tiene en cada otro tipo: si la que le toca
        // ya está, esa versión no se pasa (serían dos veces la misma medida).
        $delProducto = ProductoVarianteConfig::where('producto_id', $productoId)
            ->where('tipo_variante_id', '!=', $tipoId)
            ->get(['tipo_variante_id', 'opcion_id'])->groupBy('tipo_variante_id')
            ->map(fn ($c) => $c->pluck('opcion_id')->map(fn ($x) => (int) $x)->values());

        $otros = TipoVariante::where('activo', true)->where('id', '!=', $tipoId)
            ->orderBy('nombre')
            ->with(['opciones' => fn ($q) => $q->where('activo', true)->select('id', 'tipo_variante_id', 'nombre')])
            ->get(['id', 'nombre', 'afecta_precio'])
            ->map(fn ($t) => [
                'id' => $t->id, 'nombre' => $t->nombre, 'afecta_precio' => (bool) $t->afecta_precio,
                'opciones' => $t->opciones->map(fn ($o) => ['id' => $o->id, 'nombre' => $o->nombre])->values(),
                'opciones_del_producto' => $delProducto[$t->id] ?? [],
            ]);

        return response()->json([
            'producto' => ['id' => (int) $producto->id, 'nombre' => $producto->nombre, 'precio_base' => (float) $producto->precio_base],
            'tipo'     => ['id' => $tipo->id, 'nombre' => $tipo->nombre, 'afecta_precio' => (bool) $tipo->afecta_precio],
            'versiones' => $configs->map(fn ($c) => [
                'config_id'        => (int) $c->id,
                'opcion_nombre'    => $c->opcion?->nombre,
                'precio_adicional' => (float) $c->precio_adicional,
                'stock'            => (int) ($stock[$c->id] ?? 0),
                'ordenes'          => (int) ($abiertas[$c->id] ?? 0),
                'recetas'          => (int) ($recetas[$c->id] ?? 0),
            ])->sortBy('opcion_nombre', SORT_NATURAL)->values(),
            'otros_tipos' => $otros,
        ]);
    }

    /**
     * DELETE /api/productos/{id}/variante-configs/tipo/{tipoId}
     * Body: { reemplazar_con_id?: int|null, precios?: { config_id: precio|null } }
     *
     * Quitar un tipo de UN producto desde Gestionar (usuario, 2026-12-09: "prefiero
     * un propio para reemplazar y todo eso"):
     *   - Con reemplazo (otro tipo): cada versión del producto pasa al otro tipo,
     *     a la opción que se llama igual; si el otro tipo no la tiene, se le crea
     *     (la opción vieja sigue en su tipo: la usan otros productos). Es la misma
     *     fila, así que stock, telas, lo apartado, recetas, promociones y órdenes
     *     siguen con ella. Si el producto ya tenía esa opción en el otro tipo, esa
     *     versión se queda donde estaba y la respuesta lo dice. `precios`: si el
     *     otro tipo cambia el precio, el de cada versión (null = pendiente = se
     *     vende al precio general del producto); sin `precios`, sigue el de antes.
     *   - Sin reemplazo: se borran las versiones, como siempre (con ellas su
     *     stock por medida, sus promociones y el enlace de las recetas; las
     *     órdenes guardan el texto con que se vendieron). No se deja si alguna
     *     está en una orden por entregar: lo apartado quedaría sin medida.
     */
    public function destroyTipo(Request $request, int $productoId, int $tipoId)
    {
        $data = $request->validate([
            'reemplazar_con_id' => ['nullable', 'integer', 'not_in:' . $tipoId,
                Rule::exists('tipos_variante', 'id')->where('activo', true)],
            'precios'   => 'sometimes|nullable|array',
            'precios.*' => 'nullable|numeric|min:0',
        ], [
            'reemplazar_con_id.not_in' => 'Escoge un tipo distinto al que se quita.',
            'reemplazar_con_id.exists' => 'El tipo para reemplazar tiene que estar en uso.',
        ]);

        $resultado = DB::transaction(function () use ($productoId, $tipoId, $data) {
            $configs = ProductoVarianteConfig::where('producto_id', $productoId)
                ->where('tipo_variante_id', $tipoId)->with('opcion:id,nombre')->lockForUpdate()->get();

            if (empty($data['reemplazar_con_id'])) {
                $abiertas = $this->ordenesPorEntregar($configs->pluck('id'));
                if ($abiertas->sum() > 0) {
                    abort(response()->json([
                        'message' => 'Hay órdenes por entregar con estas opciones. Reemplázalo por otro tipo para que no queden sin medida.',
                    ], 422));
                }
                ProductoVarianteConfig::whereIn('id', $configs->pluck('id'))->delete();
                return ['pasados' => 0, 'se_quedan' => []];
            }

            $destino = TipoVariante::findOrFail((int) $data['reemplazar_con_id']);
            $precios = ($destino->afecta_precio && is_array($data['precios'] ?? null))
                ? collect($data['precios'])->mapWithKeys(fn ($p, $id) => [(int) $id => $p === null ? 0.0 : (float) $p])->all()
                : null;

            $delDestino = TipoVarianteOpcion::where('tipo_variante_id', $destino->id)->get()
                ->keyBy(fn ($o) => mb_strtolower(trim($o->nombre)));
            $yaTiene = ProductoVarianteConfig::where('producto_id', $productoId)
                ->where('tipo_variante_id', $destino->id)->pluck('opcion_id')->flip();

            $pasados = 0;
            $seQuedan = [];
            foreach ($configs as $config) {
                $nombre = trim((string) $config->opcion?->nombre);
                $opcion = $delDestino[mb_strtolower($nombre)] ?? null;
                if (! $opcion) {
                    $opcion = TipoVarianteOpcion::create(['tipo_variante_id' => $destino->id, 'nombre' => $nombre, 'activo' => true]);
                    $delDestino[mb_strtolower($nombre)] = $opcion;
                } elseif (! $opcion->activo) {
                    $opcion->update(['activo' => true]);
                }

                if (isset($yaTiene[$opcion->id])) { $seQuedan[] = $nombre; continue; }

                $config->update(['tipo_variante_id' => $destino->id, 'opcion_id' => $opcion->id]
                    + ($precios === null ? [] : ['precio_adicional' => $precios[$config->id] ?? 0]));
                $yaTiene[$opcion->id] = true;
                $pasados++;
            }

            return ['pasados' => $pasados, 'se_quedan' => $seQuedan];
        });

        return response()->json(['ok' => true] + $resultado);
    }

    /** Unidades de cada versión (config) sumando todas las tiendas. */
    private function stockDeConfigs($ids)
    {
        if (collect($ids)->isEmpty() || ! Esquema::tabla('inventario_variante_configs')) return collect();

        return DB::table('inventario_variante_configs')->whereIn('config_id', $ids)
            ->selectRaw('config_id, SUM(cantidad_disponible) as n')->groupBy('config_id')
            ->pluck('n', 'config_id');
    }

    /** Órdenes vivas (que apartan) con algo de esa versión por entregar. */
    private function ordenesPorEntregar($ids)
    {
        if (collect($ids)->isEmpty() || ! Esquema::columna('orden_items', 'combo_config_id')) return collect();

        return DB::table('orden_items as oi')->join('ordenes as o', 'o.id', '=', 'oi.orden_id')
            ->whereIn('oi.combo_config_id', $ids)
            ->whereNotIn('o.estado', Orden::ESTADOS_SIN_RESERVA)
            ->whereNull('oi.devuelto_en')
            ->whereRaw('oi.cantidad > COALESCE(oi.cantidad_entregada, 0)')
            ->selectRaw('oi.combo_config_id, COUNT(DISTINCT oi.orden_id) as n')->groupBy('oi.combo_config_id')
            ->pluck('n', 'combo_config_id');
    }

    /**
     * GET /api/productos/{id}/variante-combinaciones?tienda_id=X
     * Devuelve todas las combinaciones tapizado×config con stock para un producto en una tienda.
     */
    public function indexCombinaciones(Request $request, int $productoId)
    {
        $tiendaId = $request->query('tienda_id');
        if (!$tiendaId) return response()->json([]);

        $combos = InventarioVarianteCombinacion::where('tienda_id', $tiendaId)
            ->whereHas('config', fn ($q) => $q->where('producto_id', $productoId))
            ->with(['variante', 'config.tipo', 'config.opcion'])
            ->get()
            ->map(fn ($c) => [
                'id'                  => $c->id,
                'variante_id'         => $c->variante_id,
                'config_id'           => $c->config_id,
                'cantidad_disponible' => $c->cantidad_disponible,
                'cantidad_reservada'  => $c->cantidad_reservada,
                'stock_libre'         => max(0, $c->cantidad_disponible - $c->cantidad_reservada),
                'variante' => [
                    'id'           => $c->variante->id,
                    'marca'        => $c->variante->marca,
                    'marca_tela'   => $c->variante->marca_tela,
                    'nombre_color' => $c->variante->nombre_color,
                ],
                'config' => [
                    'id'           => $c->config->id,
                    'opcion_nombre' => $c->config->opcion->nombre,
                    'tipo_nombre'   => $c->config->tipo->nombre,
                    'tipo_variante_id' => $c->config->tipo->id,
                ],
            ]);

        return response()->json($combos->values());
    }

    /**
     * POST /api/inventario/variante-combinaciones/entrada
     * Asigna stock a la combinación tapizado×config. Actualiza también inventario_variantes.
     */
    public function entradaCombinacion(Request $request)
    {
        $data = $request->validate([
            'variante_id' => 'required|exists:producto_variantes,id',
            'config_id'   => 'required|exists:producto_variante_configs,id',
            'tienda_id'   => 'required|exists:tiendas,id',
            'cantidad'    => 'required|integer|min:1',
            'motivo'      => 'nullable|string|max:200',
        ]);

        // Antes no miraba quién: cualquiera repartía stock en cualquier tienda.
        QuienMueveStock::exigir($request->user(), (int) $data['tienda_id']);

        $config   = ProductoVarianteConfig::with(['tipo', 'opcion'])->findOrFail($data['config_id']);
        $variante = ProductoVariante::findOrFail($data['variante_id']);

        if ((int) $variante->producto_id !== (int) $config->producto_id) {
            abort(422, 'La variante y la configuración deben pertenecer al mismo producto.');
        }

        // Verificar que hay stock asignado a esta opción de variante
        $customInv = InventarioVarianteConfig::where('config_id', $data['config_id'])
            ->where('tienda_id', $data['tienda_id'])
            ->first();

        $customDisponible = $customInv?->cantidad_disponible ?? 0;
        if ($customDisponible === 0) {
            abort(422, "No hay stock asignado para '{$config->opcion->nombre}'. Agrega stock primero.");
        }

        // Cuánto ya está asignado a combos para esta opción en esta tienda
        $yaAsignado = InventarioVarianteCombinacion::where('config_id', $data['config_id'])
            ->where('tienda_id', $data['tienda_id'])
            ->sum('cantidad_disponible');

        $sinAsignar = $customDisponible - $yaAsignado;
        if ($data['cantidad'] > $sinAsignar) {
            abort(422, "Solo hay {$sinAsignar} unidad(es) sin asignar a telas para '{$config->opcion->nombre}' (total: {$customDisponible}, asignadas: {$yaAsignado}).");
        }

        DB::transaction(function () use ($data, $variante, $config) {
            // Crear o actualizar la combinación
            $combo = InventarioVarianteCombinacion::firstOrCreate(
                ['variante_id' => $data['variante_id'], 'config_id' => $data['config_id'], 'tienda_id' => $data['tienda_id']],
                ['cantidad_disponible' => 0, 'cantidad_reservada' => 0]
            );
            $combo->increment('cantidad_disponible', $data['cantidad']);

            // Mantener el total en inventario_variantes para compatibilidad con surtido/órdenes
            $inv = InventarioVariante::firstOrCreate(
                ['variante_id' => $data['variante_id'], 'tienda_id' => $data['tienda_id']],
                ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
            );
            $inv->increment('cantidad_disponible', $data['cantidad']);

            InventarioMovimiento::create([
                'producto_id' => $variante->producto_id,
                'tienda_id'   => $data['tienda_id'],
                'variante_id' => $data['variante_id'],
                'tipo'        => 'entrada',
                'cantidad'    => $data['cantidad'],
                'motivo'      => $data['motivo'] ?? "Combo: {$variante->marca_tela} {$variante->nombre_color} · {$config->tipo->nombre}: {$config->opcion->nombre}",
                'usuario_id'  => request()->user()->id,
            ]);
        });

        return response()->json(['ok' => true]);
    }

    /**
     * POST /api/inventario/variante-configs/entrada
     * Agrega stock a una opción de variante personalizada en una tienda.
     */
    public function entrada(Request $request)
    {
        $data = $request->validate([
            'config_id' => 'required|exists:producto_variante_configs,id',
            'tienda_id' => 'required|exists:tiendas,id',
            'cantidad'  => 'required|integer|min:1',
            'motivo'    => 'nullable|string|max:200',
        ]);

        // Antes no miraba quién: cualquiera repartía stock en cualquier tienda.
        QuienMueveStock::exigir($request->user(), (int) $data['tienda_id']);

        $config = ProductoVarianteConfig::with(['tipo', 'opcion'])->findOrFail($data['config_id']);

        $baseInv = Inventario::where('producto_id', $config->producto_id)
            ->where('tienda_id', $data['tienda_id'])
            ->first();

        $baseDisponible = $baseInv?->cantidad_disponible ?? 0;
        if ($baseDisponible === 0) {
            abort(422, 'Agrega primero stock base al producto en esta tienda.');
        }

        // Total ya asignado a TODAS las opciones de este tipo en esta tienda
        $totalAsignado = InventarioVarianteConfig::where('tienda_id', $data['tienda_id'])
            ->whereHas('config', fn ($q) => $q
                ->where('producto_id', $config->producto_id)
                ->where('tipo_variante_id', $config->tipo_variante_id))
            ->sum('cantidad_disponible');

        $sinAsignar = $baseDisponible - $totalAsignado;

        if ($data['cantidad'] > $sinAsignar) {
            abort(422, "Solo hay {$sinAsignar} unidad(es) sin asignar (base: {$baseDisponible}, asignadas: {$totalAsignado}).");
        }

        $inv = InventarioVarianteConfig::firstOrCreate(
            ['config_id' => $data['config_id'], 'tienda_id' => $data['tienda_id']],
            ['cantidad_disponible' => 0, 'cantidad_reservada' => 0]
        );
        $inv->increment('cantidad_disponible', $data['cantidad']);

        InventarioMovimiento::create([
            'producto_id' => $config->producto_id,
            'tienda_id'   => $data['tienda_id'],
            'tipo'        => 'entrada',
            'cantidad'    => $data['cantidad'],
            'motivo'      => $data['motivo'] ?? "Entrada variante {$config->tipo->nombre}: {$config->opcion->nombre}",
            'usuario_id'  => $request->user()->id,
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * POST /api/inventario/variante-configs/salida
     * Quita stock de una opción de variante personalizada.
     * Valida que no quede por debajo del total de combos asignados para esa opción.
     */
    public function salidaConfig(Request $request)
    {
        $data = $request->validate([
            'config_id' => 'required|exists:producto_variante_configs,id',
            'tienda_id' => 'required|exists:tiendas,id',
            'cantidad'  => 'required|integer|min:1',
            'motivo'    => 'nullable|string|max:200',
        ]);

        $config = ProductoVarianteConfig::with(['tipo', 'opcion'])->findOrFail($data['config_id']);

        QuienMueveStock::exigir($request->user(), (int) $data['tienda_id']);

        $inv = InventarioVarianteConfig::where('config_id', $data['config_id'])
            ->where('tienda_id', $data['tienda_id'])
            ->first();

        if (!$inv || $inv->cantidad_disponible === 0) {
            abort(422, 'Esta opción no tiene stock en la tienda seleccionada.');
        }

        // Cuánto ya está asignado a combos para esta opción en esta tienda
        $enCombos = DB::table('inventario_variante_combinaciones')
            ->where('config_id', $data['config_id'])
            ->where('tienda_id', $data['tienda_id'])
            ->sum('cantidad_disponible');

        $nuevaCantidad = $inv->cantidad_disponible - $data['cantidad'];
        if ($nuevaCantidad < $enCombos) {
            $puedeQuitar = $inv->cantidad_disponible - (int) $enCombos;
            abort(422, "Hay {$enCombos} unidad(es) asignadas a combinaciones (tela×variante). Solo puedes quitar hasta {$puedeQuitar}.");
        }

        $inv->decrement('cantidad_disponible', $data['cantidad']);

        InventarioMovimiento::create([
            'producto_id' => $config->producto_id,
            'tienda_id'   => $data['tienda_id'],
            'tipo'        => 'salida',
            'cantidad'    => $data['cantidad'],
            'motivo'      => $data['motivo'] ?? "Ajuste variante {$config->tipo->nombre}: {$config->opcion->nombre}",
            'usuario_id'  => $request->user()->id,
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * POST /api/inventario/variante-combinaciones/salida
     * Quita stock de una combinación (tela × variante personalizada).
     * También reduce el total en inventario_variantes para mantener consistencia.
     */
    public function salidaCombinacion(Request $request)
    {
        $data = $request->validate([
            'variante_id' => 'required|exists:producto_variantes,id',
            'config_id'   => 'required|exists:producto_variante_configs,id',
            'tienda_id'   => 'required|exists:tiendas,id',
            'cantidad'    => 'required|integer|min:1',
            'motivo'      => 'nullable|string|max:200',
        ]);

        $config   = ProductoVarianteConfig::with(['tipo', 'opcion'])->findOrFail($data['config_id']);
        $variante = ProductoVariante::findOrFail($data['variante_id']);

        QuienMueveStock::exigir($request->user(), (int) $data['tienda_id']);

        $combo = InventarioVarianteCombinacion::where('variante_id', $data['variante_id'])
            ->where('config_id', $data['config_id'])
            ->where('tienda_id', $data['tienda_id'])
            ->first();

        if (!$combo || $combo->cantidad_disponible === 0) {
            abort(422, 'No hay stock en esta combinación.');
        }

        $libre = $combo->cantidad_disponible - $combo->cantidad_reservada;
        if ($data['cantidad'] > $libre) {
            abort(422, "Solo hay {$libre} unidad(es) disponibles en esta combinación.");
        }

        DB::transaction(function () use ($data, $combo, $variante, $config) {
            $combo->decrement('cantidad_disponible', $data['cantidad']);

            // Reducir también el total en inventario_variantes
            InventarioVariante::where('variante_id', $data['variante_id'])
                ->where('tienda_id', $data['tienda_id'])
                ->decrement('cantidad_disponible', $data['cantidad']);

            InventarioMovimiento::create([
                'producto_id' => $variante->producto_id,
                'tienda_id'   => $data['tienda_id'],
                'variante_id' => $data['variante_id'],
                'tipo'        => 'salida',
                'cantidad'    => $data['cantidad'],
                'motivo'      => $data['motivo'] ?? "Ajuste combo: {$variante->marca_tela} {$variante->nombre_color} · {$config->tipo->nombre}: {$config->opcion->nombre}",
                'usuario_id'  => request()->user()->id,
            ]);
        });

        return response()->json(['ok' => true]);
    }
}
