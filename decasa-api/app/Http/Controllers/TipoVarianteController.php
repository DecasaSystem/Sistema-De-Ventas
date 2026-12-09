<?php

namespace App\Http\Controllers;

use App\Models\ProductoVarianteConfig;
use App\Models\TipoVariante;
use App\Models\TipoVarianteOpcion;
use App\Support\Esquema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TipoVarianteController extends Controller
{
    /**
     * GET /api/tipos-variante
     * Devuelve todos los tipos activos con sus opciones.
     */
    public function index()
    {
        $tipos = TipoVariante::where('activo', true)
            ->orderBy('nombre')
            ->with('opciones')
            ->get();

        return response()->json($tipos);
    }

    /**
     * POST /api/tipos-variante
     * Crea un tipo nuevo.
     */
    public function store(Request $request)
    {
        $request->merge(['nombre' => trim((string) $request->input('nombre'))]);

        // Solo choca con uno que esté en uso. Eliminar un tipo lo desactiva
        // (los productos que lo usaron siguen apuntándole), y antes ese
        // desactivado seguía ocupando el nombre: borrar "alas vintage" y
        // volver a crearlo decía que ya existía, sin que se viera en la lista.
        $data = $request->validate([
            'nombre'        => ['required', 'string', 'max:100',
                                Rule::unique('tipos_variante', 'nombre')->where('activo', true)],
            'afecta_precio' => 'required|boolean',
        ], [
            'nombre.unique' => 'Ya hay un tipo de variante con ese nombre.',
        ]);

        // El nombre sigue siendo único en la tabla, así que el eliminado se
        // vuelve a usar en vez de crear otro. Vuelve sin sus opciones: se creó
        // de nuevo y arranca limpio; las que se agreguen con el mismo nombre
        // se reactivan solas (storeOpciones).
        $eliminado = TipoVariante::where('nombre', $data['nombre'])->where('activo', false)->first();
        if ($eliminado) {
            $eliminado->update(['activo' => true, 'afecta_precio' => $data['afecta_precio']]);
            TipoVarianteOpcion::where('tipo_variante_id', $eliminado->id)->update(['activo' => false]);
            $tipo = $eliminado;
        } else {
            $tipo = TipoVariante::create($data);
        }

        $tipo->load('opciones');

        return response()->json($tipo, 201);
    }

    /**
     * PATCH /api/tipos-variante/{id}
     * Cambia el nombre de un tipo.
     *
     * Los productos y el stock se enlazan por id, así que todo lo que lo usa
     * pasa a mostrar el nombre nuevo. Lo ya vendido no cambia: la orden guardó
     * el texto que se eligió (orden_items.variante_detalle).
     */
    public function update(Request $request, int $id)
    {
        $tipo = TipoVariante::where('activo', true)->findOrFail($id);
        $request->merge(['nombre' => trim((string) $request->input('nombre'))]);

        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:100',
                         Rule::unique('tipos_variante', 'nombre')->where('activo', true)->ignore($tipo->id)],
        ], [
            'nombre.unique' => 'Ya hay un tipo de variante con ese nombre.',
        ]);

        // Un eliminado con ese nombre lo sigue ocupando en la tabla: se le
        // cambia el suyo para dejarlo libre (nadie lo ve ni lo usa).
        TipoVariante::where('nombre', $data['nombre'])->where('activo', false)->get()
            ->each(fn ($t) => $t->update(['nombre' => $this->nombreDeEliminado($t->nombre, $t->id)]));

        $tipo->update(['nombre' => $data['nombre']]);

        return response()->json($tipo->load('opciones'));
    }

    /**
     * GET /api/tipos-variante/{id}/usos
     * En qué productos está el tipo, para avisar antes de eliminarlo (usuario,
     * 2026-12-07: "no me pregunta si estoy seguro, no me dice si se está usando").
     */
    public function usosTipo(int $id)
    {
        $tipo = TipoVariante::findOrFail($id);

        $configs = DB::table('producto_variante_configs as pvc')
            ->join('productos as p', 'p.id', '=', 'pvc.producto_id')
            ->join('tipo_variante_opciones as tvo', 'tvo.id', '=', 'pvc.opcion_id')
            ->where('pvc.tipo_variante_id', $tipo->id)
            ->orderBy('p.nombre')->orderBy('tvo.nombre')
            ->get(['pvc.id as config_id', 'pvc.producto_id', 'p.nombre as producto_nombre', 'p.foto_url',
                   'p.precio_base', 'pvc.precio_adicional', 'tvo.nombre as opcion_nombre']);

        $stock = $this->stockDeConfigs($configs->pluck('config_id'));

        // `versiones` lleva el precio de cada una: si se reemplaza por un tipo
        // que cambia el precio, la hoja deja escribir el nuevo de cada producto.
        $usos = $configs->groupBy('producto_id')->map(fn ($filas) => [
            'producto_id'     => (int) $filas->first()->producto_id,
            'producto_nombre' => $filas->first()->producto_nombre,
            'foto_url'        => $filas->first()->foto_url,
            'precio_base'     => (float) $filas->first()->precio_base,
            'opciones'        => $filas->pluck('opcion_nombre')->values(),
            'versiones'       => $filas->map(fn ($f) => [
                'config_id'        => (int) $f->config_id,
                'opcion_nombre'    => $f->opcion_nombre,
                'precio_adicional' => (float) $f->precio_adicional,
            ])->values(),
            'stock'           => (int) $filas->sum(fn ($f) => $stock[$f->config_id] ?? 0),
        ])->values();

        // Con qué tipo se puede reemplazar: los demás en uso, con sus opciones.
        $otros = TipoVariante::where('activo', true)->where('id', '!=', $tipo->id)
            ->orderBy('nombre')->with('opciones:id,tipo_variante_id,nombre')->get(['id', 'nombre', 'afecta_precio']);

        return response()->json([
            'tipo'        => $tipo->only(['id', 'nombre']),
            'usos'        => $usos,
            'total'       => $usos->count(),
            'otros_tipos' => $otros,
        ]);
    }

    /**
     * DELETE /api/tipos-variante/{id}
     * Body: { reemplazar_con_id?: int|null }
     *
     *   - Sin reemplazo: se desactiva. Los productos que lo tienen lo siguen
     *     usando con sus precios y su stock; solo deja de ofrecerse.
     *   - Con reemplazo (otro tipo en uso; usuario, 2026-12-07: "reemplazarlo o
     *     dejarlo vacío", como los materiales de Costos): sus productos pasan al
     *     otro tipo. Cada opción se junta con la del otro tipo que se llama igual
     *     ("1.40" con "1.40"); si no hay, la opción se muda al otro tipo con su
     *     nombre. Cada versión del producto es la misma fila, así que precio,
     *     stock, telas, recetas, promociones y órdenes siguen con ella. El
     *     producto que ya tenía esa misma opción en el otro tipo no se junta (dos
     *     versiones con stock): se queda como estaba y la respuesta lo nombra.
     *   - `precios` (opcional, { config_id: precio|null }): ver preciosNuevos().
     */
    public function destroy(Request $request, int $id)
    {
        $tipo = TipoVariante::findOrFail($id);

        $data = $request->validate([
            'reemplazar_con_id' => ['nullable', 'integer', 'not_in:' . $tipo->id,
                Rule::exists('tipos_variante', 'id')->where('activo', true)],
            'precios'   => 'sometimes|nullable|array',
            'precios.*' => 'nullable|numeric|min:0',
        ], [
            'reemplazar_con_id.not_in' => 'Escoge un tipo distinto al que se elimina.',
            'reemplazar_con_id.exists' => 'El tipo para reemplazar tiene que estar en uso.',
        ]);

        $resultado = DB::transaction(function () use ($tipo, $data) {
            $pasados = 0;
            $seQuedan = [];

            if (! empty($data['reemplazar_con_id'])) {
                $destino = (int) $data['reemplazar_con_id'];
                $precios = $this->preciosNuevos($data, (bool) TipoVariante::where('id', $destino)->value('afecta_precio'));
                $configs = ProductoVarianteConfig::where('tipo_variante_id', $tipo->id)->lockForUpdate()->get();

                // Opción vieja → opción del otro tipo (la que se llama igual, o ella misma mudada).
                $delDestino = TipoVarianteOpcion::where('tipo_variante_id', $destino)->where('activo', true)->get()
                    ->keyBy(fn ($o) => mb_strtolower(trim($o->nombre)));
                $mapa = [];
                foreach (TipoVarianteOpcion::whereIn('id', $configs->pluck('opcion_id')->unique())->get() as $op) {
                    $igual = $delDestino[mb_strtolower(trim($op->nombre))] ?? null;
                    if ($igual) { $mapa[$op->id] = $igual->id; continue; }

                    // Un eliminado del otro tipo con ese nombre lo ocupa: se le libera.
                    TipoVarianteOpcion::where('tipo_variante_id', $destino)->where('nombre', $op->nombre)
                        ->where('activo', false)->get()
                        ->each(fn ($o) => $o->update(['nombre' => $this->nombreDeEliminado($o->nombre, $o->id)]));
                    $op->update(['tipo_variante_id' => $destino, 'activo' => true]);
                    $delDestino[mb_strtolower(trim($op->nombre))] = $op;
                    $mapa[$op->id] = $op->id;
                }

                $yaTienen = ProductoVarianteConfig::where('tipo_variante_id', $destino)
                    ->whereIn('producto_id', $configs->pluck('producto_id'))
                    ->get(['producto_id', 'opcion_id'])
                    ->map(fn ($c) => $c->producto_id . ':' . $c->opcion_id)->flip();

                foreach ($configs as $config) {
                    $nueva = $mapa[$config->opcion_id];
                    if (isset($yaTienen[$config->producto_id . ':' . $nueva])) {
                        $seQuedan[] = (int) $config->producto_id;
                        continue;
                    }
                    $config->update(['tipo_variante_id' => $destino, 'opcion_id' => $nueva]
                        + ($precios === null ? [] : ['precio_adicional' => $precios[$config->id] ?? 0]));
                    $yaTienen[$config->producto_id . ':' . $nueva] = true;
                    $pasados++;
                }
                // Solo se salta una versión cuyo nombre ya existía en el otro tipo
                // (se juntó por nombre): su opción vieja no se mudó y sigue en este tipo.
            }

            $tipo->update(['activo' => false]);

            return [
                'pasados'   => $pasados,
                'se_quedan' => $seQuedan
                    ? DB::table('productos')->whereIn('id', array_unique($seQuedan))->orderBy('nombre')->pluck('nombre')->values()
                    : [],
            ];
        });

        return response()->json(['ok' => true] + $resultado);
    }

    /**
     * POST /api/tipos-variante/{id}/opciones
     * Agrega una o varias opciones a un tipo existente.
     */
    public function storeOpciones(Request $request, int $id)
    {
        $tipo = TipoVariante::where('activo', true)->findOrFail($id);

        $data = $request->validate([
            'opciones'   => 'required|array|min:1',
            'opciones.*' => 'required|string|max:100',
        ]);

        $creadas = [];
        foreach ($data['opciones'] as $nombre) {
            $opcion = TipoVarianteOpcion::firstOrCreate(
                ['tipo_variante_id' => $tipo->id, 'nombre' => trim($nombre)],
                ['activo' => true]
            );
            if (!$opcion->activo) {
                $opcion->update(['activo' => true]);
            }
            $creadas[] = $opcion;
        }

        $tipo->load('opciones');
        return response()->json($tipo, 201);
    }

    /**
     * PATCH /api/tipos-variante/opciones/{id}
     * Cambia el nombre de una opción ("3 puestos" → "Tres puestos").
     *
     * Igual que el tipo: el precio y el stock que tiene en cada producto
     * siguen con ella, y las órdenes ya hechas conservan el nombre de antes.
     */
    public function updateOpcion(Request $request, int $id)
    {
        $opcion = TipoVarianteOpcion::where('activo', true)->findOrFail($id);
        $request->merge(['nombre' => trim((string) $request->input('nombre'))]);

        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:100',
                         Rule::unique('tipo_variante_opciones', 'nombre')
                             ->where('tipo_variante_id', $opcion->tipo_variante_id)
                             ->where('activo', true)
                             ->ignore($opcion->id)],
        ], [
            'nombre.unique' => 'Este tipo ya tiene una opción con ese nombre.',
        ]);

        TipoVarianteOpcion::where('tipo_variante_id', $opcion->tipo_variante_id)
            ->where('nombre', $data['nombre'])->where('activo', false)->get()
            ->each(fn ($o) => $o->update(['nombre' => $this->nombreDeEliminado($o->nombre, $o->id)]));

        $opcion->update(['nombre' => $data['nombre']]);

        return response()->json(TipoVariante::with('opciones')->findOrFail($opcion->tipo_variante_id));
    }

    /**
     * GET /api/tipos-variante/opciones/{id}/usos
     * En qué productos está la opción ("1.40" de Medida), con su precio, stock,
     * órdenes y recetas, y las otras opciones del mismo tipo con las que se
     * puede reemplazar. Copia de "Dónde se usa" de los materiales de Costos
     * (usuario, 2026-12-07).
     */
    public function usosOpcion(int $id)
    {
        $opcion = TipoVarianteOpcion::findOrFail($id);
        $tipo   = TipoVariante::find($opcion->tipo_variante_id);

        $configs = DB::table('producto_variante_configs as pvc')
            ->join('productos as p', 'p.id', '=', 'pvc.producto_id')
            ->where('pvc.opcion_id', $opcion->id)
            ->orderBy('p.nombre')
            ->get(['pvc.id as config_id', 'pvc.producto_id', 'p.nombre as producto_nombre', 'p.foto_url',
                   'p.precio_base', 'pvc.precio_adicional']);

        $configIds = $configs->pluck('config_id');
        $stock     = $this->stockDeConfigs($configIds);

        $ordenes = Esquema::columna('orden_items', 'combo_config_id')
            ? DB::table('orden_items')->whereIn('combo_config_id', $configIds)
                ->selectRaw('combo_config_id, COUNT(DISTINCT orden_id) as n')->groupBy('combo_config_id')
                ->pluck('n', 'combo_config_id')
            : collect();

        $recetas = Esquema::columna('fichas_tecnicas', 'variante_config_id')
            ? DB::table('fichas_tecnicas')->whereIn('variante_config_id', $configIds)
                ->selectRaw('variante_config_id, COUNT(*) as n')->groupBy('variante_config_id')
                ->pluck('n', 'variante_config_id')
            : collect();

        // Qué opciones de este tipo ya tiene cada producto: si ya tiene la que
        // la reemplaza, no se puede pasar (serían dos veces la misma medida).
        $delTipo = DB::table('producto_variante_configs')
            ->where('tipo_variante_id', $opcion->tipo_variante_id)
            ->whereIn('producto_id', $configs->pluck('producto_id'))
            ->get(['producto_id', 'opcion_id'])
            ->groupBy('producto_id');

        $usos = $configs->map(fn ($c) => [
            'config_id'         => (int) $c->config_id,
            'producto_id'       => (int) $c->producto_id,
            'producto_nombre'   => $c->producto_nombre,
            'foto_url'          => $c->foto_url,
            'precio_base'       => (float) $c->precio_base,
            'precio_adicional'  => (float) $c->precio_adicional,
            'stock'             => (int) ($stock[$c->config_id] ?? 0),
            'ordenes'           => (int) ($ordenes[$c->config_id] ?? 0),
            'recetas'           => (int) ($recetas[$c->config_id] ?? 0),
            'opciones_del_tipo' => ($delTipo[$c->producto_id] ?? collect())->pluck('opcion_id')->map(fn ($x) => (int) $x)->values(),
        ])->values();

        $otras = TipoVarianteOpcion::where('tipo_variante_id', $opcion->tipo_variante_id)
            ->where('activo', true)->where('id', '!=', $opcion->id)
            ->orderBy('nombre')->get(['id', 'nombre']);

        return response()->json([
            'opcion'         => $opcion->only(['id', 'nombre']),
            'tipo'           => $tipo?->only(['id', 'nombre', 'afecta_precio']),
            'usos'           => $usos,
            'total'          => $usos->count(),
            'otras_opciones' => $otras,
        ]);
    }

    /**
     * DELETE /api/tipos-variante/opciones/{id}
     * Body: { reemplazar_con_id?: int|null }
     *
     * Igual que eliminar un material en Costos (usuario, 2026-12-07):
     *   - Sin reemplazo: se desactiva y los productos que la tienen la siguen
     *     usando con su precio, su stock y sus recetas (como siempre). Solo deja
     *     de ofrecerse para agregarla a otros productos.
     *   - Con reemplazo (otra opción del mismo tipo): en cada producto la versión
     *     pasa a llamarse con la otra opción. Es la misma fila
     *     (producto_variante_configs), así que precio, stock por tienda, telas,
     *     lo apartado, recetas, promociones y órdenes siguen con ella sin mover
     *     nada. Las órdenes ya hechas conservan el texto con que se vendieron.
     *     El producto que ya tenía la otra opción se queda como estaba (no se
     *     juntan dos versiones con stock): la respuesta dice cuáles.
     *   - `precios` (opcional, { config_id: precio|null }): ver preciosNuevos().
     */
    public function destroyOpcion(Request $request, int $id)
    {
        $opcion = TipoVarianteOpcion::findOrFail($id);

        $data = $request->validate([
            'reemplazar_con_id' => ['nullable', 'integer', 'not_in:' . $opcion->id,
                Rule::exists('tipo_variante_opciones', 'id')
                    ->where('tipo_variante_id', $opcion->tipo_variante_id)
                    ->where('activo', true)],
            'precios'   => 'sometimes|nullable|array',
            'precios.*' => 'nullable|numeric|min:0',
        ], [
            'reemplazar_con_id.not_in' => 'Escoge una opción distinta a la que se elimina.',
            'reemplazar_con_id.exists' => 'La opción para reemplazar tiene que ser del mismo tipo y estar en uso.',
        ]);

        $resultado = DB::transaction(function () use ($opcion, $data) {
            $pasados  = 0;
            $seQuedan = [];

            if (! empty($data['reemplazar_con_id'])) {
                $nuevaId = (int) $data['reemplazar_con_id'];
                $precios = $this->preciosNuevos($data, (bool) TipoVariante::where('id', $opcion->tipo_variante_id)->value('afecta_precio'));
                $configs = ProductoVarianteConfig::where('opcion_id', $opcion->id)->lockForUpdate()->get();
                $yaLaTienen = ProductoVarianteConfig::where('opcion_id', $nuevaId)
                    ->where('tipo_variante_id', $opcion->tipo_variante_id)
                    ->whereIn('producto_id', $configs->pluck('producto_id'))
                    ->pluck('producto_id')->flip();

                foreach ($configs as $config) {
                    if (isset($yaLaTienen[$config->producto_id])) {
                        $seQuedan[] = (int) $config->producto_id;
                        continue;
                    }
                    $config->update(['opcion_id' => $nuevaId]
                        + ($precios === null ? [] : ['precio_adicional' => $precios[$config->id] ?? 0]));
                    $pasados++;
                }
            }

            $opcion->update(['activo' => false]);

            return [
                'pasados'   => $pasados,
                'se_quedan' => $seQuedan
                    ? DB::table('productos')->whereIn('id', $seQuedan)->orderBy('nombre')->pluck('nombre')->values()
                    : [],
            ];
        });

        return response()->json(['ok' => true] + $resultado);
    }

    /**
     * El precio nuevo de cada versión que se pasa, o null si no se toca.
     *
     * Las medidas cambian el precio, pero no igual en todos los productos (la
     * 1.60 de la Cama Bali no vale lo de la Roma). Al reemplazar 1.40 por 1.60
     * el precio viejo ya no sirve: la hoja deja escribir el de cada producto o
     * dejarlo pendiente (usuario, 2026-12-09). Pendiente = 0, que en todo el
     * sistema es "se vende al precio general del producto" (decisión del
     * usuario ese día). Solo si el tipo al que pasa cambia el precio y la app
     * mandó `precios`; una app vieja no lo manda y el precio sigue como estaba.
     *
     * @return array<int,float>|null
     */
    private function preciosNuevos(array $data, bool $afectaPrecio): ?array
    {
        if (! $afectaPrecio || ! array_key_exists('precios', $data) || ! is_array($data['precios'])) return null;

        return collect($data['precios'])
            ->mapWithKeys(fn ($precio, $configId) => [(int) $configId => $precio === null ? 0.0 : (float) $precio])
            ->all();
    }

    /** Unidades de cada versión (config) sumando todas las tiendas. */
    private function stockDeConfigs($configIds)
    {
        if (collect($configIds)->isEmpty() || ! Esquema::tabla('inventario_variante_configs')) return collect();

        return DB::table('inventario_variante_configs')
            ->whereIn('config_id', $configIds)
            ->selectRaw('config_id, SUM(cantidad_disponible) as n')->groupBy('config_id')
            ->pluck('n', 'config_id');
    }

    /** "Roble" eliminado → "Roble (eliminado #12)", sin pasar de 100 caracteres. */
    private function nombreDeEliminado(string $nombre, int $id): string
    {
        $sufijo = " (eliminado #{$id})";
        return mb_substr($nombre, 0, 100 - mb_strlen($sufijo)) . $sufijo;
    }
}
