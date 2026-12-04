<?php

namespace App\Http\Controllers;

use App\Models\FichaTecnica;
use App\Models\FichaTecnicaItem;
use App\Models\Material;
use App\Services\Costos\FichaRetriever;
use App\Services\Costos\RecetasDeProductos;
use App\Support\PreciosVigentes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FichaTecnicaController extends Controller
{
    private const PRODUCTO = 'producto:id,nombre,categoria,precio_base,foto_url';

    public function index(Request $request)
    {
        // Con el producto vinculado, para comparar costo contra precio de venta
        $query = FichaTecnica::query()->from('fichas_tecnicas as ft')
            ->leftJoin('productos as p', 'p.id', '=', 'ft.producto_id');

        if ($search = $request->query('search')) {
            $term = '%' . mb_strtolower($search) . '%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw('LOWER(ft.nombre) LIKE ?',    [$term])
                  ->orWhereRaw('LOWER(ft.categoria) LIKE ?', [$term]);
                // Vinculada, el nombre del Excel quedó en la descripción: que se siga encontrando
                if (RecetasDeProductos::hayDescripcion()) $q->orWhereRaw('LOWER(ft.descripcion) LIKE ?', [$term]);
            });
        }

        if ($categoria = $request->query('categoria')) {
            $query->where('ft.categoria', $categoria);
        }

        // Borrar una receta la archiva: no sale en ningún lado salvo en "Archivadas"
        $archivadas = $request->boolean('archivadas');
        if (self::hayArchivo()) {
            $archivadas ? $query->whereNotNull('ft.archivada_at') : $query->whereNull('ft.archivada_at');
        } elseif ($archivadas) {
            $query->whereRaw('1 = 0');
        }

        $cols = [
            'ft.id', 'ft.nombre', 'ft.categoria', 'ft.costo_materiales', 'ft.costo_mano_obra',
            'ft.costo_total', 'ft.foto_url', 'ft.producto_id', 'p.nombre as producto_nombre',
            'p.foto_url as producto_foto',
        ];
        if (FichaTecnica::hayExtras()) {
            array_push($cols, 'ft.costo_desperdicio', 'ft.costo_indirectos', 'ft.pct_desperdicio');
        }
        if (self::hayArchivo()) $cols[] = 'ft.archivada_at';

        // La receta de una versión (la cama de 1.40) se compara contra el precio de esa
        // versión, no contra el del producto: `precio_adicional` es su precio completo
        // (0 = el del producto).
        if (RecetasDeProductos::hayVersiones()) {
            $query->leftJoin('producto_variante_configs as vc', 'vc.id', '=', 'ft.variante_config_id')
                  ->leftJoin('tipo_variante_opciones as vo', 'vo.id', '=', 'vc.opcion_id');
            $cols[] = 'ft.variante_config_id';
            $cols[] = 'vo.nombre as version_nombre';
            // La receta general de un producto con medidas no es el costo de ninguna: sin
            // precio con qué compararla (cada medida se vende a su precio).
            $cols[] = DB::raw('CASE
                WHEN ft.variante_config_id IS NULL AND EXISTS (
                    SELECT 1 FROM producto_variante_configs c2
                    JOIN tipos_variante t2 ON t2.id = c2.tipo_variante_id
                    WHERE c2.producto_id = ft.producto_id AND t2.afecta_precio = 1) THEN NULL
                WHEN vc.precio_adicional > 0 THEN vc.precio_adicional
                ELSE p.precio_base END AS producto_precio');
        } else {
            $cols[] = 'p.precio_base as producto_precio';
        }

        $fichas = $query
            ->orderBy('ft.categoria')
            ->orderBy('ft.nombre')
            ->get($cols);

        // Lo que hay que revisar en cada ficha: ítems sin precio y materiales que no
        // están en el catálogo (no se actualizan cuando cambia el precio del material).
        $revisar = DB::table('ficha_tecnica_items')
            ->whereIn('ficha_tecnica_id', $fichas->pluck('id'))
            ->groupBy('ficha_tecnica_id')
            ->selectRaw('ficha_tecnica_id,
                SUM(CASE WHEN precio_unitario <= 0 OR TRIM(descripcion) = \'\' THEN 1 ELSE 0 END) AS sin_precio,
                SUM(CASE WHEN es_mano_obra = 0 AND material_id IS NULL AND TRIM(descripcion) <> \'\' THEN 1 ELSE 0 END) AS fuera_catalogo')
            ->get()
            ->keyBy('ficha_tecnica_id');

        $unidades = \App\Support\UnidadMaterial::distintasPorFicha($fichas->pluck('id')->all());

        $fichas->each(function ($f) use ($revisar, $unidades) {
            $r = $revisar->get($f->id);
            $f->sin_precio     = (int) ($r->sin_precio ?? 0);
            $f->fuera_catalogo = (int) ($r->fuera_catalogo ?? 0);
            $f->unidad_distinta = (int) ($unidades[$f->id] ?? 0);
        });

        $categorias = FichaTecnica::vigentes(FichaTecnica::query())->distinct()->orderBy('categoria')->pluck('categoria');

        return response()->json([
            'fichas'     => $fichas,
            'categorias' => $categorias,
            'total'      => $fichas->count(),
        ]);
    }

    /**
     * GET /fichas-tecnicas/productos — los productos de Inventario con su receta (o "sin
     * receta", en espera) y las fichas sueltas con sugerencia. Ver RecetasDeProductos.
     */
    public function productos(RecetasDeProductos $recetas)
    {
        return response()->json($recetas->listado());
    }

    /**
     * PUT /fichas-tecnicas/productos/{producto}/origen — el producto no se fabrica aquí:
     * `importado` o `comprado` (hecho), con una nota opcional. `origen` null le quita la marca
     * y vuelve a quedar en espera de su receta.
     */
    public function origenProducto(Request $request, int $producto, RecetasDeProductos $recetas)
    {
        $data = $request->validate([
            'origen' => ['present', 'nullable', 'string', \Illuminate\Validation\Rule::in(RecetasDeProductos::ORIGENES)],
            'nota'   => 'nullable|string|max:255',
        ]);

        abort_unless(DB::table('productos')->where('id', $producto)->exists(), 404);

        $recetas->marcarOrigen($producto, $data['origen'], $data['nota'] ?? null, $request->user()?->id);

        return response()->json(['ok' => true, 'origen' => $data['origen']]);
    }

    public function show(FichaTecnica $fichaTecnica)
    {
        return response()->json($this->conMedidas($fichaTecnica->load($this->relaciones())));
    }

    /**
     * `producto_con_medidas`: el producto tiene medidas (opciones que cambian el precio). Su
     * receta general no es el costo de ninguna medida, y la pantalla no le saca margen.
     */
    private function conMedidas(FichaTecnica $ficha): FichaTecnica
    {
        $con = $ficha->producto_id && RecetasDeProductos::hayVersiones() && DB::table('producto_variante_configs as c')
            ->join('tipos_variante as t', 't.id', '=', 'c.tipo_variante_id')
            ->where('c.producto_id', $ficha->producto_id)->where('t.afecta_precio', true)->exists();

        // Cada renglón dice si su unidad no es la del material del catálogo (no se convierte: se avisa)
        if ($ficha->relationLoaded('items')) {
            $ficha->items->each(function ($it) {
                $m = $it->relationLoaded('material') ? $it->material : null;
                $it->setAttribute('unidad_distinta', $m && ! $it->es_mano_obra
                    && \App\Support\UnidadMaterial::distintas($it->unidad, $m->unidad ?? null, $m->unidad_norm ?? null));
                $it->setAttribute('unidad_material', $m->unidad ?? null);
            });
        }

        return $ficha->setAttribute('producto_con_medidas', $con)
            // Lo general de Tarifas, para que la pantalla diga de dónde sale el desperdicio
            ->setAttribute('pct_desperdicio_general', \App\Support\AjustesCostos::pctDesperdicio())
            ->setAttribute('pct_indirectos', \App\Support\AjustesCostos::pctIndirectos());
    }

    private static function hayArchivo(): bool
    {
        return \App\Support\Esquema::columna('fichas_tecnicas', 'archivada_at');
    }

    /**
     * PATCH /fichas-tecnicas/{id}/producto — vincula (o desvincula, con null) el producto
     * del catálogo y, si se manda, la versión. Una sola receta por producto y versión.
     */
    public function vincularProducto(Request $request, FichaTecnica $fichaTecnica, RecetasDeProductos $recetas)
    {
        $data = $request->validate([
            'producto_id'        => 'present|nullable|integer|exists:productos,id',
            'variante_config_id' => 'nullable|integer',
        ]);

        $configId = $data['producto_id'] ? ($data['variante_config_id'] ?? null) : null;

        DB::transaction(function () use ($recetas, $fichaTecnica, $data, $configId) {
            $recetas->validarLugar($data['producto_id'], $configId, $fichaTecnica->id);

            // Toma el nombre y la foto del producto; el nombre que tenía queda de descripción
            $fichaTecnica->update(
                $recetas->camposAlVincular($fichaTecnica, $data['producto_id'], $configId)
                + ['producto_id' => $data['producto_id']]
                + $this->version($configId)
            );
        });

        // El nombre y la descripción son lo que indexa el cotizador
        if ($fichaTecnica->wasChanged('nombre') || $fichaTecnica->wasChanged('descripcion')) {
            $this->indexarDespues($fichaTecnica->id);
        }

        return response()->json($this->conMedidas($fichaTecnica->fresh()->load($this->relaciones(false))));
    }

    /** Producto y versión de la ficha, para mostrar (con la foto del producto si la ficha no tiene). */
    private function relaciones(bool $items = true): array
    {
        $r = $items ? ['items', self::PRODUCTO] : [self::PRODUCTO];
        // El color con que marcaron el material en Materiales sale también en la ficha
        // (usuario, 2026-11-10). Sin la columna (antes de migrar) no se pide.
        if ($items) {
            $cols = ['id', 'unidad'];
            if (\App\Support\Esquema::columna('materiales', 'color')) $cols[] = 'color';
            if (\App\Support\Esquema::columna('materiales', 'unidad_norm')) $cols[] = 'unidad_norm';
            $r[] = 'items.material:' . implode(',', $cols);
        }
        if (RecetasDeProductos::hayVersiones()) $r[] = 'varianteConfig.opcion:id,nombre';

        return $r;
    }

    /** La columna de la versión solo si existe (los esquemas de las pruebas no siempre). */
    private function version(?int $configId): array
    {
        return RecetasDeProductos::hayVersiones() ? ['variante_config_id' => $configId] : [];
    }

    public function store(Request $request, RecetasDeProductos $recetas)
    {
        $data = $request->validate([
            'nombre'                  => 'required|string|max:255',
            'categoria'               => 'required|string|max:255',
            'foto_url'                => 'nullable|string|max:500',
            // Desperdicio propio de esta receta (% de los materiales); vacío = el general de Tarifas
            'pct_desperdicio'         => 'nullable|numeric|min:0|max:100',
            // La receta de un producto de Inventario (y, si se manda, de una de sus versiones)
            'producto_id'             => 'nullable|integer|exists:productos,id',
            'variante_config_id'      => 'nullable|integer',
            'items'                   => 'required|array|min:1',
            'items.*.seccion'         => 'nullable|string',
            'items.*.descripcion'     => 'required|string',
            'items.*.cantidad'        => 'required|numeric|min:0',
            'items.*.unidad'          => 'nullable|string',
            'items.*.precio_unitario' => 'required|numeric|min:0',
            'items.*.subtotal'        => 'nullable|numeric|min:0',
            'items.*.es_mano_obra'    => 'boolean',
            'items.*.material_id'     => 'nullable|integer|exists:materiales,id',
            // La mano de obra que sale de una tarifa queda vinculada a ella, para que al
            // cambiar el incentivo/hora en Tarifas la ficha se recalcule sola.
            'items.*.tarifa_proceso_id' => 'nullable|integer|exists:tarifas_proceso,id',
            // Mano de obra sin costo fijo: el tipo (Esqueletería…) y el costo que se escribió
            'items.*.tipo_mano_obra_id' => $this->reglaTipo(),
        ]);

        $productoId = $data['producto_id'] ?? null;
        $configId   = $productoId ? ($data['variante_config_id'] ?? null) : null;

        $ficha = DB::transaction(function () use ($data, $recetas, $productoId, $configId) {
            // Dentro de la transacción: dos personas creando la receta del mismo producto
            $recetas->validarLugar($productoId, $configId);

            $ficha = FichaTecnica::create([
                // La receta de un producto se llama como el producto (y su versión)
                'nombre'      => ($productoId ? $recetas->nombrePara($productoId, $configId) : null)
                                 ?? mb_strtoupper(trim($data['nombre'])),
                'categoria'   => mb_strtoupper(trim($data['categoria'])),
                // Sin foto propia se muestra la del producto: no se copia, para que si
                // cambian la foto en Inventario la receta la siga.
                'foto_url'    => $data['foto_url'] ?? null,
                'producto_id' => $productoId,
                'ruta_excel'  => null,
            ] + $this->version($configId) + $this->desperdicio($data));

            $porNombre = $this->materialesPorNombre($data['items']);
            $vigentes  = new PreciosVigentes();

            foreach ($data['items'] as $orden => $item) {
                $esManoObra = (bool) ($item['es_mano_obra'] ?? false);
                $materialId = $esManoObra ? null : $this->materialDe($item, $porNombre);
                $tarifaId   = $esManoObra ? ($item['tarifa_proceso_id'] ?? null) : null;
                $precio     = $vigentes->de($materialId, $tarifaId) ?? $item['precio_unitario'];

                FichaTecnicaItem::create([
                    'ficha_tecnica_id'  => $ficha->id,
                    'seccion'           => $item['seccion'] ?? null,
                    'descripcion'       => trim($item['descripcion']),
                    'cantidad'          => $item['cantidad'],
                    'unidad'            => $item['unidad'] ?? null,
                    'precio_unitario'   => $precio,
                    // El subtotal lo calcula el servidor, no se confía en el que manda el cliente
                    'subtotal'          => round($item['cantidad'] * $precio, 2),
                    'es_mano_obra'      => $esManoObra,
                    'material_id'       => $materialId,
                    'tarifa_proceso_id' => $tarifaId,
                    'orden'             => $orden,
                ] + $this->tipoDe($item, $esManoObra, $tarifaId));
            }

            FichaTecnica::recalcularTotales($ficha->id, FichaTecnica::MOTIVO_CREADA);

            return $ficha;
        });

        $this->indexarDespues($ficha->id);

        return response()->json($this->conMedidas($ficha->fresh()->load($this->relaciones())), 201);
    }

    public function materialesSugeridos(Request $request)
    {
        $search = $request->query('search', '');

        // Consultar desde el catálogo maestro de materiales
        $materiales = Material::when($search, fn($q) => $q->whereRaw('LOWER(nombre) LIKE ?', ['%' . mb_strtolower($search) . '%']))
            ->when(\App\Support\Esquema::columna('materiales', 'archivado_at'), fn ($q) => $q->whereNull('archivado_at'))
            ->orderBy('nombre')
            ->limit(8)
            ->get()
            ->map(fn($m) => [
                'id'             => $m->id,
                'descripcion'    => $m->nombre,
                'unidad'         => $m->unidad,
                'precio_promedio'=> $m->precio_unitario,
                'usos'           => 1,
            ]);

        return response()->json($materiales);
    }

    public function updateItems(Request $request, FichaTecnica $fichaTecnica)
    {
        $data = $request->validate([
            'nombre'                  => 'sometimes|string|max:255',
            'descripcion'             => 'sometimes|nullable|string|max:2000',
            'categoria'               => 'sometimes|string|max:255',
            'foto_url'                => 'sometimes|nullable|string|max:500',
            'pct_desperdicio'         => 'sometimes|nullable|numeric|min:0|max:100',
            'items'                   => 'present|array',
            // Sin id = ítem nuevo; con id = se actualiza
            'items.*.id'              => 'nullable|integer',
            'items.*.cantidad'        => 'required|numeric|min:0',
            'items.*.precio_unitario' => 'required|numeric|min:0',
            'items.*.subtotal'        => 'nullable|numeric|min:0',
            // "Cambiar material" reemplaza el nombre y la unidad del ítem, no solo el precio
            'items.*.descripcion'     => 'required_without:items.*.id|string|max:255',
            'items.*.unidad'          => 'sometimes|nullable|string|max:100',
            'items.*.seccion'         => 'sometimes|nullable|string|max:255',
            'items.*.es_mano_obra'    => 'sometimes|boolean',
            'items.*.material_id'     => 'nullable|integer|exists:materiales,id',
            'items.*.tarifa_proceso_id' => 'nullable|integer|exists:tarifas_proceso,id',
            'items.*.tipo_mano_obra_id' => $this->reglaTipo(),
            'eliminar'                => 'sometimes|array',
            'eliminar.*'              => 'integer',
        ]);

        // Lo que el cotizador indexa: nombre, descripción, categoría y secciones (ver FichaRetriever::textoDeFicha)
        $huella = fn () => [
            $fichaTecnica->fresh()->only(['nombre', 'descripcion', 'categoria']),
            FichaTecnicaItem::where('ficha_tecnica_id', $fichaTecnica->id)->distinct()->orderBy('seccion')->pluck('seccion')->all(),
        ];
        $huellaAntes = $huella();

        DB::transaction(function () use ($data, $fichaTecnica) {
            $camposActualizar = [];
            // Vinculada a un producto, el nombre es el del producto (lo cambia Inventario):
            // un nombre distinto que llegue de la pantalla no se guarda.
            if (!empty($data['nombre']) && ! $fichaTecnica->producto_id) {
                $camposActualizar['nombre'] = mb_strtoupper(trim($data['nombre']));
            }
            if (array_key_exists('descripcion', $data) && RecetasDeProductos::hayDescripcion()) {
                $camposActualizar['descripcion'] = trim((string) $data['descripcion']) ?: null;
            }
            if (!empty($data['categoria'])) $camposActualizar['categoria'] = mb_strtoupper(trim($data['categoria']));
            if (array_key_exists('foto_url', $data)) $camposActualizar['foto_url'] = $data['foto_url'];
            $camposActualizar += $this->desperdicio($data);
            if (!empty($camposActualizar)) $fichaTecnica->update($camposActualizar);

            if (!empty($data['eliminar'])) {
                FichaTecnicaItem::where('ficha_tecnica_id', $fichaTecnica->id)
                    ->whereIn('id', $data['eliminar'])
                    ->delete();
            }

            $existentes     = FichaTecnicaItem::where('ficha_tecnica_id', $fichaTecnica->id)->get()->keyBy('id');
            $porNombre      = Material::idsPorNombre(array_merge(
                array_column($data['items'], 'descripcion'),
                $existentes->pluck('descripcion')->all(),
            ));
            $siguienteOrden = (int) $existentes->max('orden') + 1;
            $vigentes       = new PreciosVigentes();

            foreach ($data['items'] as $itemData) {
                $actual = ! empty($itemData['id']) ? $existentes->get($itemData['id']) : null;
                // Un id que no es de esta ficha (o que se acaba de eliminar) no se toca
                if (! empty($itemData['id']) && ! $actual) continue;

                $campos = [
                    'cantidad'        => $itemData['cantidad'],
                    'precio_unitario' => $itemData['precio_unitario'],
                    'subtotal'        => round($itemData['cantidad'] * $itemData['precio_unitario'], 2),
                ];
                if (array_key_exists('descripcion', $itemData)) $campos['descripcion'] = trim($itemData['descripcion']);
                if (array_key_exists('unidad', $itemData))      $campos['unidad']      = $itemData['unidad'];
                if (array_key_exists('seccion', $itemData))     $campos['seccion']     = $itemData['seccion'] ? trim($itemData['seccion']) : null;

                if (! $actual) {
                    $esManoObra = (bool) ($itemData['es_mano_obra'] ?? false);
                    $materialId = $esManoObra ? null : $this->materialDe($itemData, $porNombre);
                    $tarifaId   = $esManoObra ? ($itemData['tarifa_proceso_id'] ?? null) : null;
                    FichaTecnicaItem::create($this->conPrecioVigente($campos, $vigentes, $materialId, $tarifaId) + [
                        'ficha_tecnica_id'  => $fichaTecnica->id,
                        'es_mano_obra'      => $esManoObra,
                        'material_id'       => $materialId,
                        'tarifa_proceso_id' => $tarifaId,
                        'orden'             => $siguienteOrden++,
                    ] + $this->tipoDe($itemData, $esManoObra, $tarifaId));
                    continue;
                }

                // Si cambió qué material es, se vuelve a enlazar con el catálogo
                if (! $actual->es_mano_obra && (array_key_exists('material_id', $itemData) || isset($campos['descripcion']))) {
                    $campos['material_id'] = $this->materialDe($itemData + ['descripcion' => $actual->descripcion], $porNombre);
                }

                $materialId = array_key_exists('material_id', $campos) ? $campos['material_id'] : $actual->material_id;
                $actual->update($this->conPrecioVigente($campos, $vigentes, $materialId, $actual->tarifa_proceso_id));
            }

            if (! FichaTecnicaItem::where('ficha_tecnica_id', $fichaTecnica->id)->exists()) {
                throw ValidationException::withMessages(['items' => 'La ficha debe quedar con al menos un ítem.']);
            }

            FichaTecnica::recalcularTotales($fichaTecnica->id, 'Se editó la receta');
        });

        if ($huella() !== $huellaAntes) {
            $this->indexarDespues($fichaTecnica->id);
        }

        return response()->json($this->conMedidas($fichaTecnica->fresh()->load($this->relaciones())));
    }

    /**
     * DELETE /fichas-tecnicas/{id} — archiva la receta (mejora 13, usuario 2026-12-04). Antes
     * se borraba con sus ítems y su historial; ahora deja de ser la receta de su producto (el
     * producto vuelve a quedar en espera), no la ve el cotizador ni Márgenes ni Finanzas, y se
     * puede devolver desde "Archivadas". Lo vendido con ella conserva su costo congelado.
     */
    public function destroy(FichaTecnica $fichaTecnica)
    {
        if (! self::hayArchivo()) {
            $fichaTecnica->delete();
            return response()->json(['ok' => true]);
        }

        $fichaTecnica->update(['archivada_at' => now()]);
        $this->anotar($fichaTecnica->id, 'Se archivó la receta');

        return response()->json(['ok' => true, 'archivada' => true]);
    }

    /**
     * POST /fichas-tecnicas/{id}/restaurar — la receta archivada vuelve. Si mientras tanto su
     * producto (o su medida) ya tiene otra receta, vuelve sin producto, como ficha suelta.
     */
    public function restaurar(FichaTecnica $fichaTecnica, RecetasDeProductos $recetas)
    {
        abort_unless(self::hayArchivo() && $fichaTecnica->archivada_at, 422, 'Esta receta no está archivada.');

        $campos = ['archivada_at' => null];
        try {
            $recetas->validarLugar($fichaTecnica->producto_id, $fichaTecnica->variante_config_id ?? null, $fichaTecnica->id);
        } catch (ValidationException) {
            $campos['producto_id'] = null;
            $campos += $this->version(null);
        }

        $fichaTecnica->update($campos);
        // Los precios pudieron cambiar mientras estuvo archivada: vuelve con los de hoy
        $this->ponerAlDia($fichaTecnica->id, 'Se devolvió la receta del archivo');
        $this->indexarDespues($fichaTecnica->id);

        return response()->json($this->conMedidas($fichaTecnica->fresh()->load($this->relaciones()))
            ->setAttribute('sin_producto', array_key_exists('producto_id', $campos)));
    }

    /**
     * GET /fichas-tecnicas/{id}/historial — cómo ha cambiado el costo de la receta: cuándo, de
     * cuánto a cuánto, por qué (precio de un material, tarifa, edición…) y quién (mejora 3).
     */
    public function historial(FichaTecnica $fichaTecnica)
    {
        if (! \App\Support\Esquema::tabla('ficha_costo_historial')) return response()->json([]);

        return response()->json(DB::table('ficha_costo_historial as h')
            ->leftJoin('usuarios as u', 'u.id', '=', 'h.usuario_id')
            ->where('h.ficha_tecnica_id', $fichaTecnica->id)
            ->orderByDesc('h.created_at')->orderByDesc('h.id')
            ->limit(200)
            ->get(['h.id', 'h.costo_total_anterior', 'h.costo_materiales', 'h.costo_mano_obra', 'h.costo_total',
                   'h.motivo', 'h.created_at', 'u.nombre as usuario'])
            ->map(fn ($h) => [
                'id'          => $h->id,
                'antes'       => (float) $h->costo_total_anterior,
                'despues'     => (float) $h->costo_total,
                'materiales'  => (float) $h->costo_materiales,
                'mano_obra'   => (float) $h->costo_mano_obra,
                'motivo'      => $h->motivo,
                'usuario'     => $h->usuario,
                'fecha'       => \Illuminate\Support\Carbon::parse($h->created_at)->toIso8601String(),
            ]));
    }

    /** El desperdicio propio que llegó (vacío = el general). [] sin la columna. */
    private function desperdicio(array $data): array
    {
        if (! FichaTecnica::hayExtras() || ! array_key_exists('pct_desperdicio', $data)) return [];

        $v = $data['pct_desperdicio'];

        return ['pct_desperdicio' => $v === null || $v === '' ? null : round((float) $v, 2)];
    }

    /** Una línea en el historial sin cambiar el costo (archivar). */
    private function anotar(int $fichaId, string $motivo): void
    {
        if (! \App\Support\Esquema::tabla('ficha_costo_historial')) return;
        $f = DB::table('fichas_tecnicas')->where('id', $fichaId)->first(['costo_total', 'costo_materiales', 'costo_mano_obra']);
        DB::table('ficha_costo_historial')->insert([
            'ficha_tecnica_id'     => $fichaId,
            'costo_total_anterior' => $f->costo_total,
            'costo_materiales'     => $f->costo_materiales,
            'costo_mano_obra'      => $f->costo_mano_obra,
            'costo_total'          => $f->costo_total,
            'motivo'               => $motivo,
            'usuario_id'           => auth()->id(),
            'created_at'           => now(),
        ]);
    }

    /** Pone los ítems enlazados con el precio de hoy y recalcula. */
    private function ponerAlDia(int $fichaId, string $motivo): void
    {
        $vigentes = new PreciosVigentes();
        FichaTecnicaItem::where('ficha_tecnica_id', $fichaId)->get()->each(function ($it) use ($vigentes) {
            $precio = $vigentes->de($it->material_id, $it->tarifa_proceso_id);
            if ($precio === null || (float) $it->precio_unitario === $precio) return;
            $it->update(['precio_unitario' => $precio, 'subtotal' => round((float) $it->cantidad * $precio, 2)]);
        });
        FichaTecnica::recalcularTotales($fichaId, $motivo);
    }

    /**
     * POST /fichas-tecnicas/{id}/duplicar — copia la ficha con sus ítems (incluido el
     * vínculo con materiales y tarifas), para armar una variante sin empezar de cero.
     * El producto no se copia (no puede haber dos recetas del mismo lugar), salvo que se
     * diga de cuál es la copia: "receta de la 1.60 a partir de la del producto".
     * Los precios enlazados salen con el valor de hoy, como al guardar.
     *
     * **Copia ajustada a la medida** (usuario, 2026-12-04: "se usan los mismos materiales pero
     * más grande o más pequeño"): la pantalla calcula las cantidades con el % y lo que se
     * cambió a mano, y las manda en `cantidades` (id del renglón de la receta de origen ⇒
     * cantidad). Un renglón que no viene queda igual (las patas no crecen con la cama). El
     * precio nunca lo manda la pantalla: sale del catálogo, como siempre.
     *
     * **Volver a copiar** (`reemplazar`): si esa medida ya tiene receta, se le cambian los
     * renglones por los de la copia y queda la misma receta (su historial, sus ventas
     * congeladas y su enlace siguen). Se usa cuando cambió la principal.
     */
    public function duplicar(Request $request, FichaTecnica $fichaTecnica, RecetasDeProductos $recetas)
    {
        $data = $request->validate([
            'nombre'             => 'nullable|string|max:255',
            'producto_id'        => 'nullable|integer|exists:productos,id',
            'variante_config_id' => 'nullable|integer',
            'pct'                => 'nullable|numeric|min:-95|max:1000',
            'cantidades'         => 'nullable|array',
            'cantidades.*'       => 'numeric|min:0|max:99999999',
            'reemplazar'         => 'nullable|boolean',
        ]);

        $productoId = $data['producto_id'] ?? null;
        $configId   = $productoId ? ($data['variante_config_id'] ?? null) : null;
        $cantidades = collect($data['cantidades'] ?? [])->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v]);
        $pct        = isset($data['pct']) ? round((float) $data['pct'], 2) : null;
        $conCopia   = \App\Support\Esquema::columna('fichas_tecnicas', 'copia_de_id');

        // Volver a copiar: la receta que ya tiene ese lugar
        $destino = null;
        if (! empty($data['reemplazar']) && $productoId) {
            $destino = FichaTecnica::vigentes(FichaTecnica::query())
                ->where('producto_id', $productoId)
                ->when(RecetasDeProductos::hayVersiones(), fn ($q) => $configId
                    ? $q->where('variante_config_id', $configId)
                    : $q->whereNull('variante_config_id'))
                ->first();
            if ($destino && $destino->id === $fichaTecnica->id) {
                return response()->json(['message' => 'No se puede copiar una receta sobre sí misma.'], 422);
            }
        }

        $motivo = 'Se ' . ($destino ? 'volvió a copiar' : 'creó como copia') . ' de ' . $fichaTecnica->nombre
            . ($pct ? ' (' . ($pct > 0 ? '+' : '') . rtrim(rtrim(number_format($pct, 2, ',', ''), '0'), ',') . ' %)' : '');

        $copia = DB::transaction(function () use ($data, $fichaTecnica, $recetas, $productoId, $configId, $cantidades, $pct, $conCopia, $destino, $motivo) {
            $origenCopia = $conCopia ? ['copia_de_id' => $fichaTecnica->id, 'copia_pct' => $pct] : [];

            if ($destino) {
                $destino->update($origenCopia + (FichaTecnica::hayExtras() ? ['pct_desperdicio' => $fichaTecnica->pct_desperdicio] : []));
                FichaTecnicaItem::where('ficha_tecnica_id', $destino->id)->delete();
                $this->copiarRenglones($fichaTecnica, $destino->id, $cantidades);
                FichaTecnica::recalcularTotales($destino->id, $motivo);
                return $destino;
            }

            $recetas->validarLugar($productoId, $configId);

            $copia = FichaTecnica::create($origenCopia + [
                'nombre'      => ($productoId ? $recetas->nombrePara($productoId, $configId) : null)
                                 ?? mb_strtoupper(trim($data['nombre'] ?? '') ?: 'COPIA DE ' . $fichaTecnica->nombre),
                'categoria'   => $fichaTecnica->categoria,
                // Copia de un producto: se ve la foto del producto, no se copia
                'foto_url'    => $productoId ? null : $fichaTecnica->foto_url,
                'producto_id' => $productoId,
            ] + ($productoId ? $this->version($configId) : [])
              + (RecetasDeProductos::hayDescripcion() ? ['descripcion' => $fichaTecnica->descripcion] : [])
              + (FichaTecnica::hayExtras() ? ['pct_desperdicio' => $fichaTecnica->pct_desperdicio] : []));

            $this->copiarRenglones($fichaTecnica, $copia->id, $cantidades);
            FichaTecnica::recalcularTotales($copia->id, $motivo);

            return $copia;
        });

        $this->indexarDespues($copia->id);

        return response()->json($this->conMedidas($copia->fresh()->load($this->relaciones())), $destino ? 200 : 201);
    }

    /**
     * POST /fichas-tecnicas/{id}/a-inventario — **Pasar a Inventario** (usuario, 2026-12-04:
     * "si yo creo una ficha, que tenga la opción de exportarla para inventario con su precio de
     * venta, porque el precio de fabricación no es el mismo precio de venta").
     *
     * Es el camino al revés de vincular: la receta se hizo primero en Costos (una "suelta") y de
     * ella nace el producto, ya enlazado. Todo de una vez (si algo falla no queda nada a medias):
     *  - el producto, **activo** (decisión del usuario), con la categoría escrita como ya existe
     *    ("sofas" → "Sofás") o una nueva, la foto, descripción, medidas y material;
     *  - el precio de VENTA lo pone la persona (la pantalla lo calcula con un % sobre el costo o
     *    lo escribe directo). Aquí nunca se usa el costo como precio;
     *  - stock en 0 en las tiendas escogidas, como al crearlo en Inventario;
     *  - medidas opcionales: un tipo de variante que cambia el precio (uno que ya existe o uno
     *    nuevo) con sus opciones (las que falten se crean), cada una con su precio y su receta:
     *    esta ficha, otra suelta, una copia de esta ajustada con un % o ninguna ("en espera").
     *    Sin ninguna opción con "esta", esta ficha queda de receta general del producto.
     *
     * Solo productos nuevos: cambiar el precio de uno que ya existe se sigue haciendo en
     * Inventario. Quien lo hace necesita Costos y además poder editar el catálogo (crear un
     * producto cambia lo que Elena le ofrece a los clientes).
     */
    public function aInventario(Request $request, FichaTecnica $fichaTecnica, RecetasDeProductos $recetas)
    {
        $u = $request->user();
        if (! $u->tienePermiso('edita_catalogo')) {
            return response()->json(['message' => 'Para crear el producto en Inventario necesitas el permiso de editar el catálogo.'], 403);
        }

        $data = $request->validate([
            'nombre'        => 'required|string|max:150',
            'categoria'     => 'required|string|max:80',
            'precio_base'   => 'required|numeric|min:1|max:9999999999',
            'foto_url'      => 'nullable|string|max:255',
            'descripcion'   => 'nullable|string|max:2000',
            'medidas'       => 'nullable|string|max:200',
            'material'      => 'nullable|string|max:200',
            'tiendas'       => 'required|array|min:1',
            'tiendas.*'     => 'integer|exists:tiendas,id',
            'variantes'                    => 'nullable|array',
            'variantes.tipo_variante_id'   => 'nullable|integer|exists:tipos_variante,id',
            'variantes.tipo_nuevo'         => 'nullable|string|max:100',
            'variantes.opciones'           => 'required_with:variantes|array|min:1|max:30',
            'variantes.opciones.*.opcion_id' => 'nullable|integer',
            'variantes.opciones.*.nombre'  => 'nullable|string|max:100',
            'variantes.opciones.*.precio'  => 'required|numeric|min:1|max:9999999999',
            'variantes.opciones.*.receta'  => 'required|in:esta,ficha,copia,espera',
            'variantes.opciones.*.ficha_id' => 'nullable|integer',
            'variantes.opciones.*.pct'     => 'nullable|numeric|min:-95|max:1000',
            'variantes.opciones.*.cantidades'   => 'nullable|array',
            'variantes.opciones.*.cantidades.*' => 'numeric|min:0|max:99999999',
        ]);

        // Solo una suelta: la receta de un producto activo ya tiene su producto
        $esSuelta = fn (FichaTecnica $f) => ! $f->producto_id
            || ! DB::table('productos')->where('id', $f->producto_id)->where('activo', true)->exists();
        if (! $esSuelta($fichaTecnica)) {
            return response()->json(['message' => 'Esta receta ya es de un producto de Inventario.'], 422);
        }
        if (\App\Support\Esquema::columna('fichas_tecnicas', 'archivada_at') && $fichaTecnica->archivada_at) {
            return response()->json(['message' => 'La receta está archivada.'], 422);
        }

        $opciones = collect($data['variantes']['opciones'] ?? []);
        $this->revisarOpcionesAInventario($opciones, $fichaTecnica, $esSuelta, $data['variantes'] ?? null);

        $resultado = DB::transaction(function () use ($data, $fichaTecnica, $recetas, $opciones) {
            $producto = \App\Models\Producto::create([
                'nombre'      => trim($data['nombre']),
                'categoria'   => $this->categoriaComoExiste($data['categoria']),
                'precio_base' => round((float) $data['precio_base'], 2),
                'descripcion' => trim((string) ($data['descripcion'] ?? '')) ?: null,
                'foto_url'    => ($data['foto_url'] ?? null) ?: $fichaTecnica->foto_url,
                'medidas'     => trim((string) ($data['medidas'] ?? '')) ?: null,
                'material'    => trim((string) ($data['material'] ?? '')) ?: null,
                'activo'      => true,
            ]);

            $tiendas = array_values(array_unique(array_map('intval', $data['tiendas'])));
            foreach ($tiendas as $tiendaId) {
                \App\Models\Inventario::firstOrCreate(
                    ['producto_id' => $producto->id, 'tienda_id' => $tiendaId],
                    ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 1]
                );
            }

            // Dónde queda cada receta: [ficha, config] (config null = la general)
            $vincular = [];
            $copias   = [];
            if ($opciones->isNotEmpty()) {
                $tipo = $this->tipoParaMedidas($data['variantes']);
                foreach ($opciones as $op) {
                    $opcion = $this->opcionDe($tipo, $op);
                    $config = \App\Models\ProductoVarianteConfig::create([
                        'producto_id'      => $producto->id,
                        'tipo_variante_id' => $tipo->id,
                        'opcion_id'        => $opcion->id,
                        'precio_adicional' => round((float) $op['precio'], 2),
                    ]);
                    foreach ($tiendas as $tiendaId) {
                        \App\Models\InventarioVarianteConfig::firstOrCreate(
                            ['config_id' => $config->id, 'tienda_id' => $tiendaId],
                            ['cantidad_disponible' => 0, 'cantidad_reservada' => 0]
                        );
                    }

                    match ($op['receta']) {
                        'esta'  => $vincular[] = [$fichaTecnica, $config->id],
                        'ficha' => $vincular[] = [FichaTecnica::findOrFail((int) $op['ficha_id']), $config->id],
                        'copia' => $copias[]   = [$config->id, $op],
                        default => null, // en espera: la receta se hace después en Costos
                    };
                }
            }
            if (! $opciones->contains('receta', 'esta')) {
                $vincular[] = [$fichaTecnica, null];
            }

            $tocadas = [];
            foreach ($vincular as [$ficha, $configId]) {
                $ficha->update($recetas->camposAlVincular($ficha, $producto->id, $configId)
                    + ['producto_id' => $producto->id]
                    + (RecetasDeProductos::hayVersiones() ? ['variante_config_id' => $configId] : []));
                $tocadas[] = $ficha->id;
            }

            $conCopia = \App\Support\Esquema::columna('fichas_tecnicas', 'copia_de_id');
            foreach ($copias as [$configId, $op]) {
                $pct = isset($op['pct']) ? round((float) $op['pct'], 2) : null;
                $copia = FichaTecnica::create(
                    ($conCopia ? ['copia_de_id' => $fichaTecnica->id, 'copia_pct' => $pct] : []) + [
                        'nombre'      => $recetas->nombrePara($producto->id, $configId),
                        'categoria'   => $fichaTecnica->categoria,
                        'foto_url'    => null,
                        'producto_id' => $producto->id,
                    ] + $this->version($configId)
                      + (FichaTecnica::hayExtras() ? ['pct_desperdicio' => $fichaTecnica->pct_desperdicio] : [])
                );
                $cantidades = collect($op['cantidades'] ?? [])->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v]);
                $this->copiarRenglones($fichaTecnica, $copia->id, $cantidades);
                FichaTecnica::recalcularTotales($copia->id, 'Se creó como copia de ' . $fichaTecnica->nombre
                    . ($pct ? ' (' . ($pct > 0 ? '+' : '') . rtrim(rtrim(number_format($pct, 2, ',', ''), '0'), ',') . ' %)' : '')
                    . ' al pasarla a Inventario');
                $tocadas[] = $copia->id;
            }

            $this->anotar($fichaTecnica->id, 'Se pasó a Inventario como «' . $producto->nombre . '»');

            return ['producto' => $producto, 'fichas' => $tocadas];
        });

        foreach (array_unique($resultado['fichas']) as $id) $this->indexarDespues($id);

        return response()->json([
            'producto_id' => $resultado['producto']->id,
            'producto'    => $resultado['producto']->fresh(),
            'fichas'      => array_values(array_unique($resultado['fichas'])),
        ], 201);
    }

    /**
     * Revisa las medidas antes de crear nada: una sola con "esta" receta, las otras recetas son
     * sueltas distintas (y no esta), y cada opción se nombra una vez.
     */
    private function revisarOpcionesAInventario(\Illuminate\Support\Collection $opciones, FichaTecnica $ficha, \Closure $esSuelta, ?array $variantes): void
    {
        if ($opciones->isEmpty()) return;

        if (empty($variantes['tipo_variante_id']) && trim((string) ($variantes['tipo_nuevo'] ?? '')) === '') {
            throw ValidationException::withMessages(['variantes' => 'Escoge el tipo de las medidas (por ejemplo "Medida") o escribe uno nuevo.']);
        }
        if ($opciones->where('receta', 'esta')->count() > 1) {
            throw ValidationException::withMessages(['variantes' => 'Esta receta solo puede ser de una medida. Para las otras usa una copia con %.']);
        }

        $nombres = [];
        $fichas  = [];
        foreach ($opciones as $i => $op) {
            $clave = ! empty($op['opcion_id']) ? 'id:' . (int) $op['opcion_id'] : 'n:' . mb_strtolower(trim((string) ($op['nombre'] ?? '')));
            if ($clave === 'n:') {
                throw ValidationException::withMessages(["variantes.opciones.$i.nombre" => 'Falta el nombre de una medida.']);
            }
            if (isset($nombres[$clave])) {
                throw ValidationException::withMessages(["variantes.opciones.$i.nombre" => 'Hay una medida repetida.']);
            }
            $nombres[$clave] = true;

            if ($op['receta'] === 'ficha') {
                $otra = FichaTecnica::find((int) ($op['ficha_id'] ?? 0));
                if (! $otra || $otra->id === $ficha->id || ! $esSuelta($otra)
                    || (\App\Support\Esquema::columna('fichas_tecnicas', 'archivada_at') && $otra->archivada_at)) {
                    throw ValidationException::withMessages(["variantes.opciones.$i.ficha_id" => 'Esa receta no se puede usar: tiene que ser otra receta suelta.']);
                }
                if (isset($fichas[$otra->id])) {
                    throw ValidationException::withMessages(["variantes.opciones.$i.ficha_id" => 'La misma receta está en dos medidas.']);
                }
                $fichas[$otra->id] = true;
            }
        }
    }

    /**
     * La categoría escrita como ya existe en Inventario ("sofas" → "Sofás"), para no partir una
     * categoría en dos con otra tilde o mayúscula. Si no existe, la escrita (es nueva).
     */
    private function categoriaComoExiste(string $categoria): string
    {
        $clave = \App\Services\CategoriasProducto::clave($categoria);
        $existente = DB::table('productos')->whereNotNull('categoria')->where('categoria', '!=', '')
            ->distinct()->pluck('categoria')
            ->first(fn ($c) => \App\Services\CategoriasProducto::clave($c) === $clave);

        return $existente ?? trim($categoria);
    }

    /**
     * El tipo de las medidas: el escogido (tiene que cambiar el precio, si no Inventario no muestra
     * el precio de cada una) o uno nuevo. Si ya hay uno con ese nombre, se usa (y se prende).
     */
    private function tipoParaMedidas(array $variantes): \App\Models\TipoVariante
    {
        if (! empty($variantes['tipo_variante_id'])) {
            $tipo = \App\Models\TipoVariante::findOrFail((int) $variantes['tipo_variante_id']);
            if (! $tipo->afecta_precio) {
                throw ValidationException::withMessages(['variantes.tipo_variante_id' => "«{$tipo->nombre}» no cambia el precio: escoge otro tipo o crea uno nuevo."]);
            }
            if (! $tipo->activo) $tipo->update(['activo' => true]);
            return $tipo;
        }

        $nombre = trim($variantes['tipo_nuevo']);
        $tipo = \App\Models\TipoVariante::whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre)])->first();
        if ($tipo) {
            if (! $tipo->afecta_precio) {
                throw ValidationException::withMessages(['variantes.tipo_nuevo' => "Ya hay un tipo «{$tipo->nombre}» que no cambia el precio: usa otro nombre."]);
            }
            if (! $tipo->activo) $tipo->update(['activo' => true]);
            return $tipo;
        }

        return \App\Models\TipoVariante::create(['nombre' => $nombre, 'afecta_precio' => true, 'activo' => true]);
    }

    /** La opción (1.40, 1.60…): la escogida, o la que se llama así en ese tipo (se crea o se prende). */
    private function opcionDe(\App\Models\TipoVariante $tipo, array $op): \App\Models\TipoVarianteOpcion
    {
        if (! empty($op['opcion_id'])) {
            $opcion = \App\Models\TipoVarianteOpcion::where('tipo_variante_id', $tipo->id)->find((int) $op['opcion_id']);
            if (! $opcion) {
                throw ValidationException::withMessages(['variantes' => 'Una de las medidas no es de ese tipo.']);
            }
        } else {
            $nombre = trim($op['nombre']);
            $opcion = \App\Models\TipoVarianteOpcion::where('tipo_variante_id', $tipo->id)
                ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre)])->first()
                ?? \App\Models\TipoVarianteOpcion::create(['tipo_variante_id' => $tipo->id, 'nombre' => $nombre, 'activo' => true]);
        }
        if (! $opcion->activo) $opcion->update(['activo' => true]);

        return $opcion;
    }

    /**
     * Copia los renglones de una receta a otra. `$cantidades` (id del renglón de origen ⇒
     * cantidad) cambia solo esos; lo enlazado al catálogo o a Tarifas toma el precio de hoy y
     * lo escrito a mano conserva el suyo.
     */
    private function copiarRenglones(FichaTecnica $origen, int $fichaId, \Illuminate\Support\Collection $cantidades): void
    {
        $vigentes = new PreciosVigentes();
        $columnas = ['seccion', 'descripcion', 'cantidad', 'unidad', 'precio_unitario',
            'subtotal', 'es_mano_obra', 'material_id', 'tarifa_proceso_id', 'orden'];
        if (self::hayTiposManoObra()) $columnas[] = 'tipo_mano_obra_id';

        foreach ($origen->items()->get() as $item) {
            $campos = $item->only($columnas);
            if ($cantidades->has($item->id)) {
                $campos['cantidad'] = round($cantidades[$item->id], 4);
                $campos['subtotal'] = round($campos['cantidad'] * (float) $campos['precio_unitario'], 2);
            }
            FichaTecnicaItem::create(
                $this->conPrecioVigente($campos, $vigentes, $item->material_id, $item->tarifa_proceso_id)
                + ['ficha_tecnica_id' => $fichaId]
            );
        }
    }

    /**
     * El precio de un ítem enlazado (material del catálogo o trabajo de Tarifas) es el de
     * hoy, no el que manda la pantalla. La pantalla manda lo que tenía al abrir la ficha:
     * si mientras tanto cambió el precio del material o el incentivo del oficio, guardar
     * (aunque fuera solo la foto) devolvía la ficha a los precios viejos sin que nadie
     * lo notara. Y un precio escrito a mano en un ítem enlazado lo pisaba el próximo cambio
     * del catálogo. Lo que no está enlazado sigue con el precio que se escribió.
     */
    private function conPrecioVigente(array $campos, PreciosVigentes $vigentes, ?int $materialId, ?int $tarifaId): array
    {
        $precio = $vigentes->de($materialId, $tarifaId);
        if ($precio === null) return $campos;

        return array_merge($campos, [
            'precio_unitario' => $precio,
            'subtotal'        => round((float) $campos['cantidad'] * $precio, 2),
        ]);
    }

    // ── Mano de obra sin costo fijo (usuario, 2026-11-11) ────────────────────

    private static ?bool $hayTipos = null;

    /** Los esquemas de las pruebas (o antes de migrar) no siempre tienen la columna. */
    public static function hayTiposManoObra(): bool
    {
        return self::$hayTipos ??= \Illuminate\Support\Facades\Schema::hasColumn('ficha_tecnica_items', 'tipo_mano_obra_id');
    }

    /** Registrado en CachesDePeticion: las pruebas montan esquemas distintos en el mismo proceso. */
    public static function olvidarEsquema(): void
    {
        self::$hayTipos = null;
    }

    private function reglaTipo(): string
    {
        return self::hayTiposManoObra() ? 'nullable|integer|exists:tipos_mano_obra,id' : 'nullable|integer';
    }

    /**
     * El tipo de un renglón nuevo: solo en mano de obra y si no viene de Tarifas (esa ya tiene
     * su costo calculado). Su precio es el que se escribió: PreciosVigentes no lo toca.
     */
    private function tipoDe(array $item, bool $esManoObra, ?int $tarifaId): array
    {
        if (! self::hayTiposManoObra()) return [];

        return ['tipo_mano_obra_id' => $esManoObra && ! $tarifaId ? ($item['tipo_mano_obra_id'] ?? null) : null];
    }

    /** Materiales del catálogo cuyo nombre coincide con la descripción de algún ítem. */
    private function materialesPorNombre(array $items): array
    {
        return Material::idsPorNombre(array_column($items, 'descripcion'));
    }

    /**
     * El material del catálogo de un ítem: el que eligieron en el buscador, o si lo
     * escribieron a mano, el que se llame igual. null = fuera del catálogo.
     */
    private function materialDe(array $item, array $porNombre): ?int
    {
        if (! empty($item['material_id'])) return (int) $item['material_id'];

        return $porNombre[mb_strtolower(trim($item['descripcion'] ?? ''))] ?? null;
    }

    /** Indexa la ficha para el cotizador después de responder, para no hacer esperar al usuario. */
    private function indexarDespues(int $fichaId): void
    {
        dispatch(fn () => app(FichaRetriever::class)->indexarFicha($fichaId))->afterResponse();
    }
}
