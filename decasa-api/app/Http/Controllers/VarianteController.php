<?php

namespace App\Http\Controllers;

use App\Events\InventarioActualizado;
use App\Models\Inventario;
use App\Models\InventarioMovimiento;
use App\Models\InventarioVariante;
use App\Models\ProductoVariante;
use App\Support\QuienMueveStock;
use App\Support\StockMedida;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VarianteController extends Controller
{
    /**
     * GET /api/productos/{id}/variantes?tienda_id=X
     *
     * Lista variantes de un producto. Si se pasa tienda_id incluye el stock.
     */
    public function index(Request $request, int $productoId)
    {
        return response()->json($this->deProductos(
            [$productoId], $request->query('tienda_id'),
            (bool) $request->query('skip_combos'), $request->boolean('para_venta'),
        )[$productoId]);
    }

    /**
     * GET /api/inventario/detalle-tarjetas?ids[]=&con_variantes[]=&tienda_id=
     *
     * Las medidas de varios productos y las telas o tallas de los que las
     * tienen, para una página de tarjetas de Inventario o de la Reserva. Antes
     * cada tarjeta pedía lo suyo: hasta 40 peticiones por página, de a 4, cada
     * una con sus viajes a la base (2026-12-23). Trae lo mismo que
     * /productos/{id}/variantes y /productos/{id}/variante-configs.
     */
    public function detalleTarjetas(Request $request)
    {
        $data = $request->validate([
            'ids'             => 'required|array|max:60',
            'ids.*'           => 'integer',
            'con_variantes'   => 'nullable|array|max:60',
            'con_variantes.*' => 'integer',
            'tienda_id'       => 'nullable|integer',
        ]);
        $ids      = array_values(array_unique(array_map('intval', $data['ids'])));
        $conTelas = array_values(array_intersect($ids, array_map('intval', $data['con_variantes'] ?? [])));
        $tiendaId = $data['tienda_id'] ?? null;

        return response()->json([
            // Objetos también vacíos: el celular los lee por id de producto.
            'variantes' => (object) ($conTelas ? $this->deProductos($conTelas, $tiendaId) : []),
            'configs'   => (object) app(ProductoVarianteConfigController::class)->deProductos($ids, $tiendaId),
        ]);
    }

    /**
     * Las variantes de cada producto con su stock: [producto_id => filas]. Lo de
     * todos se trae de una vez y después se arma producto por producto.
     *
     * @param int[] $ids
     * @return array<int, \Illuminate\Support\Collection>
     */
    private function deProductos(array $ids, $tiendaId, bool $saltarCombos = false, bool $paraVenta = false): array
    {
        $todas = ProductoVariante::whereIn('producto_id', $ids)
            ->where('activo', true)
            ->orderBy('marca')
            ->orderBy('marca_tela')
            ->orderBy('nombre_color')
            ->get();
        $varianteIds = $todas->pluck('id');
        $d = [];

        if ($tiendaId) {
            $d['stocks'] = InventarioVariante::where('tienda_id', $tiendaId)
                ->whereIn('variante_id', $varianteIds)
                ->get()
                ->keyBy('variante_id');

            if (! $saltarCombos) {
                // Configs de variante personalizadas (estructura a nivel de producto)
                $d['configs'] = DB::table('producto_variante_configs as pvc')
                    ->join('tipo_variante_opciones as tvo', 'pvc.opcion_id', '=', 'tvo.id')
                    ->join('tipos_variante as tv', 'pvc.tipo_variante_id', '=', 'tv.id')
                    ->whereIn('pvc.producto_id', $ids)
                    ->select(['pvc.producto_id', 'pvc.id as config_id', 'tvo.nombre as opcion_nombre', 'tv.nombre as tipo_nombre', 'pvc.precio_adicional'])
                    ->get()
                    ->groupBy('producto_id');

                [$conConfigs, $sinConfigs] = $todas->partition(fn ($v) => $d['configs']->has($v->producto_id));

                $d['combos'] = $conConfigs->isEmpty() ? collect() : DB::table('inventario_variante_combinaciones')
                    ->where('tienda_id', $tiendaId)
                    ->whereIn('variante_id', $conConfigs->pluck('id'))
                    ->get()
                    ->groupBy('variante_id');

                // Producto sin configs personalizadas: buscar filas de combo existentes
                $d['combosSueltos'] = $sinConfigs->isEmpty() ? collect() : DB::table('inventario_variante_combinaciones as ivcom')
                    ->join('producto_variante_configs as pvc', 'ivcom.config_id', '=', 'pvc.id')
                    ->join('tipo_variante_opciones as tvo', 'pvc.opcion_id', '=', 'tvo.id')
                    ->join('tipos_variante as tv', 'pvc.tipo_variante_id', '=', 'tv.id')
                    ->where('ivcom.tienda_id', $tiendaId)
                    ->whereIn('ivcom.variante_id', $sinConfigs->pluck('id'))
                    ->where('ivcom.cantidad_disponible', '>', 0)
                    ->select([
                        'ivcom.id as combo_id',
                        'ivcom.variante_id',
                        'ivcom.config_id',
                        'ivcom.cantidad_disponible',
                        'ivcom.cantidad_reservada',
                        'tvo.nombre as opcion_nombre',
                        'tv.nombre as tipo_nombre',
                    ])
                    ->get()
                    ->groupBy('variante_id');
            }
        } else {
            // Todas las tiendas: el total de cada talla o tela, y dónde está.
            // Antes llegaban sin stock y en la vista global todas salían en 0.
            // Solo tiendas abiertas, como el total del producto en Inventario.
            $d['filas'] = InventarioVariante::whereIn('variante_id', $varianteIds)
                ->whereIn('tienda_id', DB::table('tiendas')->where('activa', true)->select('id'))
                ->get(['variante_id', 'tienda_id', 'cantidad_disponible', 'cantidad_reservada'])
                ->groupBy('variante_id');
            $d['nombres'] = DB::table('tiendas')->pluck('nombre', 'id');
        }

        $porProducto = $todas->groupBy('producto_id');

        return collect($ids)->mapWithKeys(fn ($id) => [
            $id => $this->armar($porProducto->get($id) ?? $todas->take(0), (int) $id, $tiendaId, $saltarCombos, $paraVenta, $d),
        ])->all();
    }

    /** Las filas de UN producto con lo que ya trajo deProductos(). */
    private function armar($variantes, int $productoId, $tiendaId, bool $saltarCombos, bool $paraVenta, array $d)
    {
        if ($tiendaId) {
            $stocks = $d['stocks'];

            // Si no se pide saltar combos, expandir entradas combinadas (tapizado × config)
            if (! $saltarCombos) {
                $customConfigs = $d['configs']->get($productoId) ?? collect();

                if ($customConfigs->isNotEmpty()) {
                    // El producto tiene variantes personalizadas: siempre mostrar entradas
                    // tapizado × opción, usando el stock real de inventario_variante_combinaciones
                    $existingCombos = $d['combos'];

                    // Para vender (Nueva orden): la medida se mira aparte de la
                    // tela. Con `para_venta` cada combinación no ofrece más de
                    // lo que queda libre de su medida, y cada medida trae una
                    // fila "tela por definir": se sabe que es la 1.40 aunque no
                    // de qué tela. Inventario no lo pide y ve lo de siempre.
                    $libreMedida = $paraVenta
                        ? $customConfigs->mapWithKeys(fn ($c) => [
                            $c->config_id => StockMedida::libre((int) $c->config_id, (int) $tiendaId),
                        ])
                        : collect();

                    $result = collect();
                    foreach ($variantes as $v) {
                        $combosDeVariante = $existingCombos->get($v->id) ?? collect();
                        foreach ($customConfigs as $config) {
                            $combo = $combosDeVariante->firstWhere('config_id', $config->config_id);
                            $entry = $v->toArray();
                            $entry['_combo_id']        = $combo?->id ?? null;
                            $entry['_config_id']       = $config->config_id;
                            $entry['_config_label']    = $config->opcion_nombre;
                            $entry['_tipo_nombre']     = $config->tipo_nombre;
                            $entry['stock_disponible'] = $combo?->cantidad_disponible ?? 0;
                            $entry['stock_reservado']  = $combo?->cantidad_reservada  ?? 0;
                            $entry['stock_libre']      = max(0, ($combo?->cantidad_disponible ?? 0) - ($combo?->cantidad_reservada ?? 0));
                            if ($paraVenta && $libreMedida[$config->config_id] !== null) {
                                $entry['stock_libre'] = min($entry['stock_libre'], $libreMedida[$config->config_id]);
                            }
                            $result->push($entry);
                        }

                        // Lo que hay de esta tela sin pertenecer a ninguna opción.
                        // Que el producto tenga medidas no significa que toda su
                        // tela sea de alguna: un sofá puede entrar con la tela del
                        // producto de siempre, como se creó al principio. Sin esta
                        // fila ese stock existía en la base pero no se veía por
                        // ningún lado, y no había forma de sacarlo ni venderlo.
                        $inv       = $stocks->get($v->id);
                        $enCombos  = (int) $combosDeVariante->sum('cantidad_disponible');
                        $resCombos = (int) $combosDeVariante->sum('cantidad_reservada');
                        $sueltas   = (int) ($inv?->cantidad_disponible ?? 0) - $enCombos;

                        if ($sueltas > 0) {
                            $reservado = max(0, (int) ($inv?->cantidad_reservada ?? 0) - $resCombos);
                            $entry = $v->toArray();
                            $entry['_combo_id']        = null;
                            $entry['_config_id']       = null;
                            $entry['_config_label']    = null;
                            $entry['_tipo_nombre']     = null;
                            $entry['stock_disponible'] = $sueltas;
                            $entry['stock_reservado']  = $reservado;
                            $entry['stock_libre']      = max(0, $sueltas - $reservado);
                            $result->push($entry);
                        }
                    }

                    // La medida sin tela: van primero, es lo que más se busca
                    // ("la cama de 1.40") cuando la tela no se sabe todavía.
                    if ($paraVenta) {
                        $sinTela = collect();
                        foreach ($customConfigs as $config) {
                            $libre = $libreMedida[$config->config_id];
                            if (! $libre) continue;   // null (no se lleva por medida) o 0
                            $sinTela->push([
                                'id'                => null,
                                'producto_id'       => $productoId,
                                'marca'             => null,
                                'marca_tela'        => null,
                                'nombre_color'      => null,
                                'medida'            => null,
                                // El precio completo de esa medida (en 0 = el del producto).
                                'precio_variante'   => (float) $config->precio_adicional > 0 ? (float) $config->precio_adicional : null,
                                '_combo_id'         => null,
                                '_config_id'        => $config->config_id,
                                '_config_label'     => $config->opcion_nombre,
                                '_tipo_nombre'      => $config->tipo_nombre,
                                '_tela_por_definir' => true,
                                'stock_libre'       => $libre,
                            ]);
                        }
                        $result = $sinTela->concat($result);
                    }

                    return $result->values();
                }

                // Solo las de este producto: lo cargado es de toda la página.
                $combinaciones = $d['combosSueltos']->only($variantes->pluck('id')->all());

                if ($combinaciones->isNotEmpty()) {
                    $result = collect();
                    foreach ($variantes as $v) {
                        $varCombos = $combinaciones->get($v->id);
                        if ($varCombos && $varCombos->count() > 0) {
                            foreach ($varCombos as $combo) {
                                $entry = $v->toArray();
                                $entry['_combo_id']     = $combo->combo_id;
                                $entry['_config_id']    = $combo->config_id;
                                $entry['_config_label'] = $combo->opcion_nombre;
                                $entry['_tipo_nombre']  = $combo->tipo_nombre;
                                $entry['stock_disponible'] = $combo->cantidad_disponible;
                                $entry['stock_reservado']  = $combo->cantidad_reservada;
                                $entry['stock_libre']      = max(0, $combo->cantidad_disponible - $combo->cantidad_reservada);
                                $result->push($entry);
                            }
                        } else {
                            $inv = $stocks->get($v->id);
                            $v->stock_disponible = $inv?->cantidad_disponible ?? 0;
                            $v->stock_reservado  = $inv?->cantidad_reservada  ?? 0;
                            $v->stock_libre      = ($inv?->cantidad_disponible ?? 0) - ($inv?->cantidad_reservada ?? 0);
                            $result->push($v->toArray());
                        }
                    }
                    return $result->values();
                }
            }

            $variantes = $variantes->map(function ($v) use ($stocks) {
                $inv = $stocks->get($v->id);
                $v->stock_disponible = $inv?->cantidad_disponible ?? 0;
                $v->stock_reservado  = $inv?->cantidad_reservada  ?? 0;
                $v->stock_libre      = ($inv?->cantidad_disponible ?? 0) - ($inv?->cantidad_reservada ?? 0);
                return $v;
            });
        } else {
            [$filas, $nombres] = [$d['filas'], $d['nombres']];

            $variantes = $variantes->map(function ($v) use ($filas, $nombres) {
                $suyas = $filas->get($v->id) ?? collect();
                $disp  = (int) $suyas->sum('cantidad_disponible');
                $res   = (int) $suyas->sum('cantidad_reservada');
                $v->stock_disponible = $disp;
                $v->stock_reservado  = $res;
                $v->stock_libre      = max(0, $disp - $res);
                $v->por_tienda       = $suyas->where('cantidad_disponible', '>', 0)->map(fn ($f) => [
                    'tienda_id'     => (int) $f->tienda_id,
                    'tienda_nombre' => $nombres[$f->tienda_id] ?? '—',
                    'cantidad'      => (int) $f->cantidad_disponible,
                ])->sortByDesc('cantidad')->values();
                return $v;
            });
        }

        return $variantes->values();
    }

    /**
     * POST /api/inventario/variantes/salida
     *
     * Quita stock de una variante tapizado. Valida que el resultado no sea
     * menor al total de combos asignados para esa variante en esa tienda.
     */
    public function salida(Request $request)
    {
        $data = $request->validate([
            'variante_id' => 'required|exists:producto_variantes,id',
            'tienda_id'   => 'required|exists:tiendas,id',
            'cantidad'    => 'required|integer|min:1',
            'motivo'      => 'nullable|string|max:200',
        ]);

        $variante = ProductoVariante::findOrFail($data['variante_id']);

        QuienMueveStock::exigir($request->user(), (int) $data['tienda_id']);

        $inv = InventarioVariante::where('variante_id', $data['variante_id'])
            ->where('tienda_id', $data['tienda_id'])
            ->first();

        if (!$inv || $inv->cantidad_disponible === 0) {
            abort(422, 'Esta variante no tiene stock en la tienda seleccionada.');
        }

        // Cuánto ya está asignado a combos para esta variante en esta tienda
        $enCombos = DB::table('inventario_variante_combinaciones')
            ->where('variante_id', $data['variante_id'])
            ->where('tienda_id', $data['tienda_id'])
            ->sum('cantidad_disponible');

        $nuevaCantidad = $inv->cantidad_disponible - $data['cantidad'];
        if ($nuevaCantidad < $enCombos) {
            $puedeQuitar = $inv->cantidad_disponible - (int) $enCombos;
            abort(422, "Hay {$enCombos} unidad(es) asignadas a combinaciones (tela×variante). Solo puedes quitar hasta {$puedeQuitar}.");
        }

        $inv->decrement('cantidad_disponible', $data['cantidad']);

        event(new InventarioActualizado((int) $data['tienda_id'], (int) $variante->producto_id, 'salida'));

        InventarioMovimiento::create([
            'producto_id' => $variante->producto_id,
            'tienda_id'   => $data['tienda_id'],
            'variante_id' => $data['variante_id'],
            'tipo'        => 'salida',
            'cantidad'    => $data['cantidad'],
            'motivo'      => $data['motivo'] ?? 'Ajuste variante',
            'usuario_id'  => $request->user()->id,
        ]);

        return response()->json($inv->fresh(), 201);
    }

    /**
     * GET /api/variantes/telas
     *
     * Lista todas las combinaciones de tela/material guardadas en el catálogo.
     * Se usa en el formulario de producto personalizado para elegir una tela existente.
     */
    public function telas()
    {
        $telas = DB::table('producto_variantes')
            ->where('activo', true)
            ->select('marca', 'marca_tela', 'nombre_color')
            ->distinct()
            ->orderBy('marca_tela')
            ->orderBy('nombre_color')
            ->get();

        return response()->json($telas);
    }

    /**
     * POST /api/productos/{id}/variantes
     *
     * Crea una variante y genera su registro de inventario en cada tienda
     * donde el producto ya existe.
     */
    public function store(Request $request, int $productoId)
    {
        $data = $request->validate([
            'marca'           => 'nullable|string|max:100',
            'marca_tela'      => 'required_without:medida|nullable|string|max:100',
            'nombre_color'    => 'required_without:medida|nullable|string|max:100',
            'medida'          => 'nullable|string|max:50',
            'precio_variante' => 'nullable|numeric|min:0',
            'foto_url'        => 'nullable|string|max:500',
        ]);

        $user = $request->user();
        // Quien maneja la Reserva crea variantes para la fábrica, que no es su tienda.
        if ($user->rol === 'vendedor' && ! $user->tienePermiso('acceso_reserva')) {
            $existeEnTienda = Inventario::where('producto_id', $productoId)
                ->where('tienda_id', $user->tiendaDeTrabajo())
                ->exists();
            if (!$existeEnTienda) {
                return response()->json(['message' => 'El producto no existe en tu tienda.'], 403);
            }
        }

        $variante = DB::transaction(function () use ($productoId, $data) {
            // Para variantes de tapizado (tela+color sin medida), evitar duplicados
            if (!empty($data['marca_tela']) && !empty($data['nombre_color']) && empty($data['medida'])) {
                $v = ProductoVariante::firstOrCreate(
                    ['producto_id' => $productoId, 'marca_tela' => $data['marca_tela'], 'nombre_color' => $data['nombre_color']],
                    [
                        'marca'           => $data['marca'] ?? null,
                        'medida'          => null,
                        'precio_variante' => $data['precio_variante'] ?? null,
                        'foto_url'        => $data['foto_url'] ?? null,
                        'activo'          => true,
                    ]
                );
                if (!$v->activo) $v->update(['activo' => true]);
            } else {
                $v = ProductoVariante::create([
                    'producto_id'     => $productoId,
                    'marca'           => $data['marca'] ?? null,
                    'marca_tela'      => $data['marca_tela'] ?? null,
                    'nombre_color'    => $data['nombre_color'] ?? null,
                    'medida'          => $data['medida'] ?? null,
                    'precio_variante' => $data['precio_variante'] ?? null,
                    'foto_url'        => $data['foto_url'] ?? null,
                    'activo'          => true,
                ]);
            }

            // Auto-crear inventario_variantes en cada tienda donde existe el producto
            $tiendaIds = Inventario::where('producto_id', $productoId)->pluck('tienda_id');
            foreach ($tiendaIds as $tiendaId) {
                InventarioVariante::firstOrCreate(
                    ['variante_id' => $v->id, 'tienda_id' => $tiendaId],
                    ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
                );
            }

            // Si la variante es tapizado (tiene marca_tela + nombre_color), asegurar
            // que exista en catalogo_telas para que aparezca en el módulo de telas.
            if (!empty($data['marca']) && !empty($data['marca_tela']) && !empty($data['nombre_color'])) {
                \App\Models\CatalogoTela::asegurar($data['marca'], $data['marca_tela'], $data['nombre_color']);
            }

            return $v;
        });

        return response()->json($variante->load('inventarios'), 201);
    }

    /**
     * GET /api/productos/{productoId}/variantes/{varianteId}/uso
     *
     * Resume dónde se usa una variante (stock por tienda, combos y órdenes) para
     * advertir antes de desactivarla.
     */
    public function uso(int $productoId, int $varianteId)
    {
        $variante = ProductoVariante::where('producto_id', $productoId)->findOrFail($varianteId);

        $stock = InventarioVariante::where('inventario_variantes.variante_id', $varianteId)
            ->join('tiendas', 'tiendas.id', '=', 'inventario_variantes.tienda_id')
            ->where('inventario_variantes.cantidad_disponible', '>', 0)
            ->orderBy('tiendas.nombre')
            ->get(['tiendas.nombre as tienda', 'inventario_variantes.cantidad_disponible as cantidad']);

        $stockTotal = (int) InventarioVariante::where('variante_id', $varianteId)->sum('cantidad_disponible');

        $combos = (int) DB::table('inventario_variante_combinaciones')
            ->where('variante_id', $varianteId)
            ->where('cantidad_disponible', '>', 0)
            ->count();

        $ordenesCount = (int) DB::table('orden_items')->where('variante_id', $varianteId)->distinct('orden_id')->count('orden_id');

        $ordenes = DB::table('orden_items')
            ->join('ordenes', 'ordenes.id', '=', 'orden_items.orden_id')
            ->where('orden_items.variante_id', $varianteId)
            ->orderByDesc('ordenes.id')
            ->limit(30)
            ->get(['ordenes.id', 'ordenes.numero_orden', 'ordenes.serie', 'ordenes.serie_numero', 'ordenes.estado']);

        // Con qué se puede reemplazar: las otras variantes activas del mismo producto.
        $otras = ProductoVariante::where('producto_id', $productoId)
            ->where('activo', true)->where('id', '!=', $variante->id)
            ->orderBy('medida')->orderBy('marca')->orderBy('marca_tela')->orderBy('nombre_color')
            ->get(['id', 'marca', 'marca_tela', 'nombre_color', 'medida', 'foto_url']);

        // Cuántas tiene cada una, para que la lista de reemplazo lo muestre
        // (escoger a ciegas entre "Gris" y "Gris oscuro" no ayuda).
        $stockDeOtras = InventarioVariante::whereIn('variante_id', $otras->pluck('id'))
            ->groupBy('variante_id')
            ->selectRaw('variante_id, SUM(cantidad_disponible) as total')
            ->pluck('total', 'variante_id');
        $otras->each(fn ($o) => $o->setAttribute('stock', (int) ($stockDeOtras[$o->id] ?? 0)));

        return response()->json([
            'variante'      => $variante,
            'otras'         => $otras,
            'stock_total'   => $stockTotal,
            'stock'         => $stock,
            'combos'        => $combos,
            'ordenes_count' => $ordenesCount,
            'ordenes'       => $ordenes,
        ]);
    }

    /**
     * DELETE /api/productos/{productoId}/variantes/{varianteId}
     *
     * Desactiva la variante (soft-delete): la oculta del inventario y del selector
     * de órdenes, pero la conserva para no romper el historial de órdenes que la
     * usan. Se puede recrear con el mismo tela+color para reactivarla.
     *
     * Body: { reemplazar_con_id?: int|null } — otra variante activa del mismo
     * producto (usuario, 2026-12-07: "que me pregunte si lo voy a reemplazar por
     * otro que ya existe", como los materiales de Costos). Con reemplazo:
     *   - El stock se junta: lo disponible y lo apartado de cada tienda (y de
     *     cada combinación tela × medida) pasa a la otra.
     *   - Lo que sigue vivo pasa a la otra: productos de órdenes sin entregar ni
     *     cancelar (lo apartado es de ellos, así la entrega baja la buena),
     *     surtidos, traslados, producción y promociones.
     *   - Lo ya entregado, las órdenes cerradas y los movimientos de inventario
     *     se quedan con la vieja: es historial (y la orden guarda el texto).
     */
    public function destroy(Request $request, int $productoId, int $varianteId)
    {
        $variante = ProductoVariante::where('producto_id', $productoId)->findOrFail($varianteId);

        $data = $request->validate([
            'reemplazar_con_id' => ['nullable', 'integer', 'not_in:' . $variante->id,
                \Illuminate\Validation\Rule::exists('producto_variantes', 'id')
                    ->where('producto_id', $productoId)->where('activo', true)],
        ], [
            'reemplazar_con_id.not_in' => 'Escoge una variante distinta a la que se elimina.',
            'reemplazar_con_id.exists' => 'La variante para reemplazar tiene que ser del mismo producto y estar en uso.',
        ]);

        // Reemplazar mueve stock de todas las tiendas: solo un supervisor.
        if (! empty($data['reemplazar_con_id']) && $request->user()->rol !== 'supervisor') {
            abort(403, 'Solo un supervisor reemplaza una variante.');
        }

        $tiendas = DB::transaction(function () use ($variante, $data) {
            $tiendas = [];
            if (! empty($data['reemplazar_con_id'])) {
                $tiendas = $this->pasarA($variante, (int) $data['reemplazar_con_id']);
            }
            $variante->update(['activo' => false]);
            return $tiendas;
        });

        foreach ($tiendas as $tiendaId) {
            event(new InventarioActualizado((int) $tiendaId, (int) $productoId, 'ajuste'));
        }

        return response()->json(['ok' => true]);
    }

    /** Junta el stock de la variante en la otra y le pasa lo que sigue vivo. Devuelve las tiendas tocadas. */
    private function pasarA(ProductoVariante $vieja, int $nuevaId): array
    {
        $tiendas = [];

        // Stock por tienda
        $filas = InventarioVariante::where('variante_id', $vieja->id)->lockForUpdate()->get();
        foreach ($filas as $fila) {
            if (! $fila->cantidad_disponible && ! $fila->cantidad_reservada) continue;
            $destino = InventarioVariante::where('variante_id', $nuevaId)->where('tienda_id', $fila->tienda_id)->lockForUpdate()->first()
                ?? InventarioVariante::create(['variante_id' => $nuevaId, 'tienda_id' => $fila->tienda_id,
                    'cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]);
            $destino->increment('cantidad_disponible', (int) $fila->cantidad_disponible);
            $destino->increment('cantidad_reservada', (int) $fila->cantidad_reservada);
            $fila->update(['cantidad_disponible' => 0, 'cantidad_reservada' => 0]);
            $tiendas[] = (int) $fila->tienda_id;
        }

        // Combinaciones tela × medida
        if (\App\Support\Esquema::tabla('inventario_variante_combinaciones')) {
            $combos = DB::table('inventario_variante_combinaciones')->where('variante_id', $vieja->id)->lockForUpdate()->get();
            foreach ($combos as $c) {
                if (! $c->cantidad_disponible && ! $c->cantidad_reservada) continue;
                $donde = ['variante_id' => $nuevaId, 'config_id' => $c->config_id, 'tienda_id' => $c->tienda_id];
                $existe = DB::table('inventario_variante_combinaciones')->where($donde)->lockForUpdate()->first();
                // Por el modelo (no DB::table) para que el paso quede en el kardex.
                if ($existe) {
                    \App\Models\InventarioVarianteCombinacion::where('id', $existe->id)->update([
                        'cantidad_disponible' => $existe->cantidad_disponible + $c->cantidad_disponible,
                        'cantidad_reservada'  => $existe->cantidad_reservada + $c->cantidad_reservada,
                    ]);
                } else {
                    \App\Models\InventarioVarianteCombinacion::create($donde + [
                        'cantidad_disponible' => $c->cantidad_disponible,
                        'cantidad_reservada'  => $c->cantidad_reservada,
                    ]);
                }
                \App\Models\InventarioVarianteCombinacion::where('id', $c->id)
                    ->update(['cantidad_disponible' => 0, 'cantidad_reservada' => 0]);
                $tiendas[] = (int) $c->tienda_id;
            }
        }

        // Productos de órdenes que siguen abiertas (lo apartado es de ellos).
        DB::table('orden_items')->where('variante_id', $vieja->id)
            ->whereIn('orden_id', DB::table('ordenes')->whereNotIn('estado', ['entregado', 'cancelado'])->select('id'))
            ->update(['variante_id' => $nuevaId]);

        // Lo demás que apunta a la variante y no es historial de una venta.
        foreach (['surtido_items', 'traslado_items', 'produccion', 'promociones', 'promocion_productos'] as $tabla) {
            if (\App\Support\Esquema::columna($tabla, 'variante_id')) {
                DB::table($tabla)->where('variante_id', $vieja->id)->update(['variante_id' => $nuevaId]);
            }
        }

        return array_values(array_unique($tiendas));
    }

    /**
     * POST /api/inventario/variantes/entrada
     *
     * Agrega stock a una variante en una tienda específica.
     */
    public function entrada(Request $request)
    {
        $data = $request->validate([
            'variante_id' => 'required|exists:producto_variantes,id',
            'tienda_id'   => 'required|exists:tiendas,id',
            'cantidad'    => 'required|integer|min:1',
            'motivo'      => 'nullable|string|max:200',
        ]);

        $variante = ProductoVariante::findOrFail($data['variante_id']);

        // Verificar que solo supervisor puede agregar stock en tienda ajena
        QuienMueveStock::exigir($request->user(), (int) $data['tienda_id']);

        // Validar que las variantes no superen el stock base del producto en esta tienda
        $baseInv = Inventario::where('producto_id', $variante->producto_id)
            ->where('tienda_id', $data['tienda_id'])
            ->first();

        $baseDisponible = $baseInv?->cantidad_disponible ?? 0;
        if ($baseDisponible === 0) {
            abort(422, 'Agrega primero stock base a este producto en esta tienda antes de asignar variantes.');
        }

        $totalAsignado = InventarioVariante::where('tienda_id', $data['tienda_id'])
            ->whereHas('variante', fn ($q) => $q->where('producto_id', $variante->producto_id)->where('activo', true))
            ->sum('cantidad_disponible');

        $sinAsignar = $baseDisponible - $totalAsignado;
        if ($data['cantidad'] > $sinAsignar) {
            abort(422, "Solo hay {$sinAsignar} unidad(es) sin asignar en esta tienda (stock base: {$baseDisponible}, ya asignadas a variantes: {$totalAsignado}).");
        }

        $inv = InventarioVariante::firstOrCreate(
            ['variante_id' => $data['variante_id'], 'tienda_id' => $data['tienda_id']],
            ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
        );

        $inv->increment('cantidad_disponible', $data['cantidad']);

        event(new InventarioActualizado((int) $data['tienda_id'], (int) $variante->producto_id, 'entrada'));

        InventarioMovimiento::create([
            'producto_id'  => $variante->producto_id,
            'tienda_id'    => $data['tienda_id'],
            'variante_id'  => $data['variante_id'],
            'tipo'         => 'entrada',
            'cantidad'     => $data['cantidad'],
            'motivo'       => $data['motivo'] ?? "Entrada variante: " . implode(' · ', array_filter([$variante->medida, $variante->marca, $variante->marca_tela, $variante->nombre_color])),
            'usuario_id'   => $request->user()->id,
        ]);

        return response()->json($inv->fresh(), 201);
    }
}
