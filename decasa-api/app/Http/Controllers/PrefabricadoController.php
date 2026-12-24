<?php

namespace App\Http\Controllers;

use App\Models\Prefabricado;
use App\Models\PrefabricadoMovimiento;
use App\Models\TipoProceso;
use App\Services\MovimientoPrefabricado;
use App\Services\SeccionesReserva;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Prefabricados: el inventario interno de la fábrica (usuario, 2026-12-11).
 *
 * "Los esqueletos de las sillas pero sin tapizar, asientos despegados… no se
 * vería para vender, solo para que se vea cuántos y cuáles hay para mandarlos
 * a producción." Vive en la pantalla de Reserva (pestaña Prefabricados) y lo
 * ven y mueven quienes ven la Reserva o la Producción
 * (`Usuario::vePrefabricados`). Sin plata: solo unidades.
 *
 * Nada de esto toca `productos` ni `inventario`: Elena, el catálogo, Nueva
 * orden y el valor del inventario no se enteran.
 */
class PrefabricadoController extends Controller
{
    /** Sin movimiento en tantos días = quieto (filtro "Sin movimiento"). */
    public const DIAS_QUIETO = 90;

    private function autorizar(Request $request): void
    {
        if (! $request->user()?->vePrefabricados()) {
            abort(403, 'No tienes acceso a Prefabricados.');
        }
    }

    /**
     * Crear, cambiar y eliminar productos es un permiso aparte de mirar y mover
     * cantidades (usuario, 2026-12-24). Uno que ya está a la venta pide además
     * "catalogo.editar": cambia lo que se vende.
     */
    private function autorizarEditar(Request $request): void
    {
        $this->autorizar($request);
        if (! $request->user()->puede('prefabricados.editar')) {
            abort(403, 'No tienes el permiso de editar los productos de Prefabricados.');
        }
    }

    /**
     * GET /prefabricados?search=&producto_id=&etapa=&existencia=con|sin|bajo_minimo&archivados=1
     *
     * Toda la lista (son decenas, no miles), de más a menos unidades. Trae
     * también el resumen y los pasos del taller para escoger la etapa.
     */
    public function index(Request $request)
    {
        $this->autorizar($request);

        $q = Prefabricado::query()
            ->with('productos:id,nombre,foto_url,categoria')
            ->where('activo', ! $request->boolean('archivados'));

        if ($s = trim((string) $request->query('search', ''))) {
            $q->where(function ($w) use ($s) {
                $w->where('nombre', 'like', "%{$s}%")
                  ->orWhere('medida', 'like', "%{$s}%")
                  ->orWhereHas('productos', fn ($p) => $p->where('nombre', 'like', "%{$s}%"));
            });
        }
        if ($productoId = $request->integer('producto_id')) {
            $q->whereHas('productos', fn ($p) => $p->where('productos.id', $productoId));
        }
        if ($etapa = $request->query('etapa')) {
            $q->where('etapa', $etapa);
        }
        match ($request->query('existencia')) {
            'con'         => $q->where('cantidad', '>', 0),
            'sin'         => $q->where('cantidad', 0),
            'bajo_minimo' => $q->where('stock_minimo', '>', 0)->whereColumn('cantidad', '<', 'stock_minimo'),
            default       => null,
        };

        $lista = $q->orderByDesc('cantidad')->orderBy('nombre')->limit(500)->get()
            ->map(fn (Prefabricado $p) => $this->fila($p));

        // El resumen es de todo lo activo, no del filtro: arriba siempre dice
        // cuánto hay en la fábrica.
        $activos = Prefabricado::where('activo', true);
        $resumen = [
            'piezas'      => (clone $activos)->count(),
            'unidades'    => (int) (clone $activos)->sum('cantidad'),
            'bajo_minimo' => (clone $activos)->where('stock_minimo', '>', 0)->whereColumn('cantidad', '<', 'stock_minimo')->count(),
        ];

        return response()->json([
            'data'    => $lista,
            'resumen' => $resumen,
            'etapas'  => $this->etapas(),
        ]);
    }

    /**
     * GET /prefabricados/para-producto?producto_id=&medida=
     *
     * Fase 2 (usuario, 2026-12-11): al arrancar una pieza, los prefabricados
     * con unidades que sirven para ese producto, para preguntar "¿usar uno?".
     * Con medida, primero los de esa medida (y los que no tienen medida);
     * los de otra medida salen al final, no se esconden: la medida es texto
     * libre y quien conoce la pieza decide.
     *
     * Cada uno trae `salta_sugeridos`: los pasos del taller hasta su etapa,
     * que la pantalla marca para saltar y la persona puede cambiar ("puede
     * que ya esté lijado").
     */
    public function paraProducto(Request $request)
    {
        $this->autorizar($request);
        $productoId = $request->integer('producto_id');
        if (! $productoId) return response()->json(['data' => [], 'etapas' => $this->etapas()]);

        $medida = $this->normalizarMedida($request->query('medida'));
        $etapas = collect($this->etapas());

        $lista = Prefabricado::where('activo', true)
            ->where('cantidad', '>', 0)
            ->whereHas('productos', fn ($p) => $p->where('productos.id', $productoId))
            ->with('productos:id,nombre,foto_url,categoria')
            ->get()
            ->map(function (Prefabricado $p) use ($medida, $etapas) {
                $fila = $this->fila($p);
                $pm   = $this->normalizarMedida($p->medida);
                $fila['misma_medida'] = $pm === null || $medida === null ? null : $pm === $medida;
                $hasta = $p->etapa ? $etapas->search(fn ($e) => $e['clave'] === $p->etapa) : false;
                $fila['salta_sugeridos'] = $hasta === false ? [] : $etapas->take($hasta + 1)->pluck('clave')->values()->all();
                return $fila;
            })
            // Misma medida primero, sin medida después, otra medida al final.
            ->sortBy(fn ($f) => [$f['misma_medida'] === true ? 0 : ($f['misma_medida'] === null ? 1 : 2), -$f['cantidad']])
            ->values();

        return response()->json(['data' => $lista, 'etapas' => $etapas->values()]);
    }

    /** "1,40 m" y "1.40" son la misma medida. */
    private function normalizarMedida(?string $m): ?string
    {
        return Prefabricado::normalizarMedida($m);
    }

    /** POST /prefabricados — crear la pieza (con cuántas hay hoy, opcional). */
    public function store(Request $request)
    {
        $this->autorizarEditar($request);
        $data = $this->validar($request, true);

        $pre = DB::transaction(function () use ($data, $request) {
            $pre = Prefabricado::create([
                'nombre'       => $data['nombre'],
                'etapa'        => $data['etapa'] ?? null,
                'medida'       => $data['medida'] ?? null,
                'foto_url'     => $data['foto_url'] ?? null,
                'notas'        => $data['notas'] ?? null,
                'stock_minimo' => $data['stock_minimo'] ?? 0,
                'cantidad'     => 0,
                'activo'       => true,
                'creado_por'   => $request->user()->id,
            ]);
            $pre->productos()->sync($data['producto_ids'] ?? []);

            $inicial = (int) ($data['cantidad_inicial'] ?? 0);
            if ($inicial > 0) {
                MovimientoPrefabricado::mover($pre->id, 'entrada', $inicial, 'Conteo inicial', $request->user()->id);
            }

            return $pre->fresh();
        });

        return response()->json($this->fila($pre->load('productos:id,nombre,foto_url,categoria')), 201);
    }

    /**
     * POST /prefabricados/producto-nuevo
     *
     * "Nuevo" de Prefabricados crea el producto con los datos que pide
     * Inventario (categoría, medidas, material, foto, descripción,
     * personalizable, tapizado) y le pone ahí mismo el stock prefabricado
     * (usuario, 2026-12-21: "al crearlo no me aparece para poner la categoría y
     * todo eso como se crea en el módulo de inventario"). Antes "Nuevo" dejaba
     * un prefabricado suelto, sin producto, y los datos se pedían después.
     *
     * Sin precio ni tiendas (usuario, mismo día: "son cosas que aún no están
     * listas… el precio no lo veo necesario y la tienda tampoco porque está en
     * la fábrica"): siempre queda apagado y "por completar". Elena y el
     * catálogo no lo ven. El precio y las tiendas se ponen con "Completar
     * producto" cuando ya hay algo terminado para vender; el aviso a los
     * supervisores sale entonces (al pasar a Terminados), no al crearlo.
     *
     * Queda en la fábrica (fila de inventario en 0) para que salga en
     * Terminados de la Reserva.
     */
    public function crearProducto(Request $request)
    {
        $this->autorizarEditar($request);
        $u = $request->user();

        $d = $request->validate([
            'nombre'           => 'required|string|max:150',
            // Lo del prefabricado: en qué medida (1.40), hasta qué paso y cuántos hay.
            'medida'           => 'nullable|string|max:50',
            'etapa'            => 'nullable|string|max:40',
            'cantidad_inicial' => 'nullable|integer|min:0|max:100000',
            'seccion_id'       => 'nullable|integer|min:0',
        ] + self::REGLAS_DATOS_PRODUCTO);
        if (! empty($d['etapa']) && ! TipoProceso::where('clave', $d['etapa'])->exists()) {
            abort(422, 'Ese paso del taller no existe.');
        }

        $prod = DB::transaction(function () use ($d, $u) {
            $conPend = \App\Support\Esquema::columna('productos', 'por_completar');
            $prod = \App\Models\Producto::create(array_filter($this->datosDelProducto($d) + [
                'precio_base'   => 0,
                'activo'        => false,
                'por_completar' => $conPend ? true : null,
            ], fn ($v) => $v !== null));

            $fab = \App\Models\Tienda::where('es_fabrica', true)->value('id');
            if ($fab) {
                \App\Models\Inventario::firstOrCreate(
                    ['producto_id' => $prod->id, 'tienda_id' => $fab],
                    ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
                );
            }

            $fila = Prefabricado::filaParaProducto($prod->id, $d['medida'] ?? null, $u->id);
            if (! empty($d['etapa'])) $fila->update(['etapa' => $d['etapa']]);
            $inicial = (int) ($d['cantidad_inicial'] ?? 0);
            if ($inicial > 0) {
                MovimientoPrefabricado::mover($fila->id, 'entrada', $inicial, 'Conteo inicial', $u->id);
                if (! empty($d['seccion_id'])) {
                    SeccionesReserva::sumar(SeccionesReserva::PREFABRICADO, $fila->id, (int) $d['seccion_id'], $inicial);
                }
            }

            return $prod;
        });

        return response()->json([
            'id' => $prod->id, 'nombre' => $prod->nombre, 'categoria' => $prod->categoria, 'por_completar' => true,
        ], 201);
    }

    /** Lo que se pide del producto al crearlo y al editarlo desde Prefabricados (sin precio ni tiendas). */
    private const REGLAS_DATOS_PRODUCTO = [
        'nombre'         => 'sometimes|required|string|max:150',
        'categoria'      => 'nullable|string|max:80',
        'personalizable' => 'nullable|boolean',
        'es_tapizado'    => 'nullable|boolean',
        'descripcion'    => 'nullable|string',
        'foto_url'       => 'nullable|string|max:255',
        'medidas'        => 'nullable|string|max:200',
        'material'       => 'nullable|string|max:200',
    ];

    /** Las columnas del producto con lo que llegó (solo lo que vino en la petición). */
    private function datosDelProducto(array $d): array
    {
        $txt = fn ($k) => array_key_exists($k, $d) ? (trim((string) $d[$k]) ?: null) : null;
        $out = [];
        if (array_key_exists('nombre', $d))         $out['nombre']         = trim($d['nombre']);
        if (array_key_exists('categoria', $d))      $out['categoria']      = $txt('categoria');
        if (array_key_exists('personalizable', $d)) $out['personalizable'] = (bool) $d['personalizable'];
        if (array_key_exists('es_tapizado', $d))    $out['es_tapizado']    = (bool) $d['es_tapizado'];
        if (array_key_exists('descripcion', $d))    $out['descripcion']    = $txt('descripcion');
        if (array_key_exists('foto_url', $d) && $d['foto_url']) $out['foto_url'] = $d['foto_url'];
        if (array_key_exists('medidas', $d))        $out['medidas']        = $txt('medidas');
        if (array_key_exists('material', $d))       $out['material']       = $txt('material');

        return $out;
    }

    /**
     * PATCH /prefabricados/productos/{productoId}/datos
     *
     * Cambiar después de creado el nombre, la categoría, la foto y lo demás
     * (usuario, 2026-12-21: "que también se pueda cambiar después de crearlo
     * como Gestionar de Inventario"). Sin precio: eso va en "Completar
     * producto" o en Inventario.
     *
     * Un producto por completar (no se vende todavía) lo cambia quien tiene
     * "Editar productos de Prefabricados". Uno que ya está a la venta cambia lo que Elena y el
     * catálogo le dicen al cliente: solo supervisor o quien edita el catálogo,
     * como en Inventario.
     */
    public function editarDatosProducto(Request $request, int $productoId)
    {
        $this->autorizar($request);
        $u = $request->user();
        $prod = \App\Models\Producto::findOrFail($productoId);
        $porCompletar = (bool) ($prod->por_completar ?? false);
        if ($porCompletar) $this->autorizarEditar($request);
        if (! $porCompletar && ! $u->puede('catalogo.editar') && ! $u->puede('reserva.editar')) {
            abort(403, 'Este producto ya está a la venta: lo cambia un supervisor o quien puede editar productos.');
        }

        $d = $request->validate(self::REGLAS_DATOS_PRODUCTO);
        $cambios = $this->datosDelProducto($d);
        if (! $cambios) return response()->json($prod->only(['id', 'nombre', 'categoria', 'foto_url']));

        DB::transaction(function () use ($prod, $cambios) {
            $nombreViejo = $prod->nombre;
            $prod->update($cambios);
            // Las filas de prefabricados llevan una copia del nombre del producto:
            // que no se quede con el viejo.
            if (isset($cambios['nombre']) && $cambios['nombre'] !== $nombreViejo) {
                Prefabricado::whereHas('productos', fn ($p) => $p->where('productos.id', $prod->id))
                    ->where('nombre', $nombreViejo)
                    ->update(['nombre' => $cambios['nombre']]);
            }
        });

        return response()->json($prod->fresh()->only([
            'id', 'nombre', 'categoria', 'personalizable', 'es_tapizado', 'descripcion', 'foto_url', 'medidas', 'material',
        ]));
    }

    /**
     * DELETE /prefabricados/productos/{productoId}
     *
     * Eliminar desde "Editar" un producto creado en Prefabricados (usuario,
     * 2026-12-21: "que también esté la opción de eliminarlo"). Solo los que
     * todavía no se venden (por completar): uno a la venta se elimina en
     * Inventario, que es donde se ve lo que eso le cambia a Elena y al catálogo.
     *
     * - Nunca se usó (ni en órdenes, ni en el taller, ni con movimientos de
     *   inventario, surtidos o traslados): se borra de verdad, con sus filas de
     *   prefabricados. Fue un error al crearlo y no deja historia.
     * - Ya se usó: se archiva como en Inventario (apagado y fuera de "por
     *   completar"), con sus prefabricados apagados. La historia se conserva.
     */
    public function eliminarProducto(Request $request, int $productoId)
    {
        $this->autorizarEditar($request);
        $prod = \App\Models\Producto::findOrFail($productoId);
        if (! ($prod->por_completar ?? false)) {
            abort(422, 'Este producto ya está a la venta: se elimina desde Inventario.');
        }

        $usado = $this->borrarOArchivarProducto($prod);

        return response()->json([
            'borrado' => ! $usado,
            'message' => $usado
                ? "\"{$prod->nombre}\" ya se había usado: quedó archivado y ya no sale."
                : "\"{$prod->nombre}\" eliminado.",
        ]);
    }

    /** Las filas de prefabricados de este producto que no comparte con otro. */
    private function filasPropias(int $productoId): \Illuminate\Support\Collection
    {
        return DB::table('prefabricado_producto')->where('producto_id', $productoId)->pluck('prefabricado_id')
            ->filter(fn ($id) => DB::table('prefabricado_producto')
                ->where('prefabricado_id', $id)->where('producto_id', '!=', $productoId)->doesntExist())
            ->values();
    }

    /** Borra un producto por completar, o lo archiva si ya se usó. Devuelve si se había usado. */
    private function borrarOArchivarProducto(\App\Models\Producto $prod): bool
    {
        $usado = false;
        foreach (['orden_items', 'produccion', 'inventario_movimientos', 'surtido_items', 'traslado_items'] as $tabla) {
            if (\App\Support\Esquema::tabla($tabla)
                && DB::table($tabla)->where('producto_id', $prod->id)->exists()) {
                $usado = true;
                break;
            }
        }
        if (! $usado && \App\Support\Esquema::tabla('inventario')) {
            $usado = DB::table('inventario')->where('producto_id', $prod->id)
                ->where(fn ($q) => $q->where('cantidad_disponible', '>', 0)->orWhere('cantidad_reservada', '>', 0))
                ->exists();
        }

        $propias = $this->filasPropias($prod->id);

        DB::transaction(function () use ($prod, $usado, $propias) {
            if ($usado) {
                $prod->update(array_filter([
                    'activo'        => false,
                    'por_completar' => \App\Support\Esquema::columna('productos', 'por_completar') ? false : null,
                ], fn ($v) => $v !== null));
                Prefabricado::whereIn('id', $propias)->update(['activo' => false]);
                return;
            }
            DB::table('prefabricado_movimientos')->whereIn('prefabricado_id', $propias)->delete();
            DB::table('prefabricado_producto')->where('producto_id', $prod->id)->delete();
            Prefabricado::whereIn('id', $propias)->delete();
            if (\App\Support\Esquema::tabla('inventario')) {
                DB::table('inventario')->where('producto_id', $prod->id)->delete();
            }
            $prod->delete();
        });

        return $usado;
    }

    /**
     * POST /prefabricados/productos/{productoId}/pasar (uno creado con "Nuevo")
     * POST /prefabricados/{id}/pasar                   (un suelto de antes)
     * { destino_id, que_pasa: dejar|eliminar, medidas?: { filaId: medida } }
     *
     * "Es otro producto" (usuario, 2026-12-24): a medio hacer un mueble no se
     * parece al terminado, y se crea como nuevo uno que ya estaba en el
     * inventario. Pasa su stock prefabricado al producto correcto, en la misma
     * medida (o la que se escriba), con su apartado; y el que se creó por error
     * se deja en 0 o se elimina (si ya se usó, se archiva).
     *
     * Solo desde lo que todavía no se vende: uno a la venta es un producto de verdad.
     */
    public function pasarProducto(Request $request, int $productoId)
    {
        $this->autorizarEditar($request);
        $prod = \App\Models\Producto::findOrFail($productoId);
        if (! ($prod->por_completar ?? false)) {
            abort(422, 'Este producto ya está a la venta: solo se pasa uno creado en Prefabricados.');
        }

        return $this->pasar($request, $prod->nombre, $prod, null);
    }

    public function pasarSuelto(Request $request, int $id)
    {
        $this->autorizarEditar($request);
        $pre = Prefabricado::where('activo', true)->findOrFail($id);
        if ($pre->productos()->exists()) abort(422, 'Este ya tiene producto: pásalo desde su tarjeta.');

        return $this->pasar($request, $pre->nombre, null, $pre);
    }

    private function pasar(Request $request, string $nombre, ?\App\Models\Producto $prod, ?Prefabricado $suelto)
    {
        $d = $request->validate([
            'destino_id' => 'required|integer',
            'que_pasa'   => 'required|in:dejar,eliminar',
            'medidas'    => 'nullable|array',
            'medidas.*'  => 'nullable|string|max:50',
        ], ['que_pasa.required' => 'Escoge qué hacer con el que creaste.']);

        $destino = \App\Models\Producto::find($d['destino_id']);
        if (! $destino || (! $destino->activo && ! ($destino->por_completar ?? false))) {
            abort(422, 'Ese producto ya no existe o está apagado. Escoge otro.');
        }
        if ($prod && $destino->id === $prod->id) abort(422, 'Escoge un producto distinto.');

        $eliminar = $d['que_pasa'] === 'eliminar';
        if ($eliminar && $prod) $this->frenarSiTieneAlgoVivo($prod);
        $uid = $request->user()->id;

        [$total, $usado] = DB::transaction(function () use ($d, $prod, $suelto, $nombre, $destino, $eliminar, $uid) {
            // Con candado: un doble toque no pasa dos veces lo mismo.
            $filas = Prefabricado::whereIn('id', $prod ? $this->filasPropias($prod->id) : [$suelto->id])
                ->where('activo', true)->orderBy('id')->lockForUpdate()->get();
            if (! $eliminar && (int) $filas->sum('cantidad') === 0) {
                abort(422, "\"{$nombre}\" no tiene unidades para pasar.");
            }

            $total = 0;
            foreach ($filas as $fila) {
                $n = (int) $fila->cantidad;
                // El mínimo era del que se creó por error: que no avise "bajo el mínimo" al vaciarlo.
                $minimo = (int) $fila->stock_minimo;
                if ($minimo) $fila->update(['stock_minimo' => 0]);
                if ($n === 0) continue;

                $medida = array_key_exists($fila->id, $d['medidas'] ?? []) ? $d['medidas'][$fila->id] : $fila->medida;
                $va     = Prefabricado::filaParaProducto($destino->id, $medida, $uid);
                $datos  = [];
                // Vacía, toma hasta qué paso llegan; con unidades se respeta lo que ya decía.
                if ((int) $va->cantidad === 0 && $fila->etapa) $datos['etapa'] = $fila->etapa;
                if (! $va->stock_minimo && $minimo) $datos['stock_minimo'] = $minimo;

                $donde = SeccionesReserva::de(SeccionesReserva::PREFABRICADO, [$fila->id])[$fila->id] ?? [];
                MovimientoPrefabricado::mover($fila->id, 'pasado', -$n, "Pasó a \"{$destino->nombre}\"", $uid);
                MovimientoPrefabricado::mover($va->id, 'pasado', $n, "Venía de \"{$nombre}\"", $uid);
                foreach ($donde as $s) {
                    SeccionesReserva::sumar(SeccionesReserva::PREFABRICADO, $va->id, $s['seccion_id'], $s['cantidad']);
                }
                if ($datos) $va->update($datos);
                $total += $n;
            }

            $usado = false;
            if ($eliminar) $usado = $prod ? $this->borrarOArchivarProducto($prod) : $this->borrarOArchivarSuelto($suelto);

            return [$total, $usado];
        });

        $msg = $total ? "{$total} pasaron a \"{$destino->nombre}\"." : '';
        if ($eliminar) $msg .= $usado ? " \"{$nombre}\" ya se había usado: quedó archivado." : " \"{$nombre}\" se eliminó.";

        return response()->json(['pasados' => $total, 'borrado' => $eliminar && ! $usado, 'message' => trim($msg)]);
    }

    /**
     * Eliminarlo con piezas en el taller o ya terminadas las dejaría en un
     * producto que ya no sale en ninguna pantalla.
     */
    private function frenarSiTieneAlgoVivo(\App\Models\Producto $prod): void
    {
        if (\App\Support\Esquema::tabla('produccion')) {
            $taller = (int) DB::table('produccion')->where('producto_id', $prod->id)
                ->whereNotIn('estado', ['en_reserva', 'entregado', 'cancelado'])->count();
            if ($taller) {
                abort(422, "\"{$prod->nombre}\" tiene {$taller} " . ($taller === 1 ? 'fabricación' : 'fabricaciones')
                    . ' en el taller. Escoge "Dejarlo" y elimínalo cuando terminen.');
            }
        }
        if (\App\Support\Esquema::tabla('inventario')) {
            $hay = (int) DB::table('inventario')->where('producto_id', $prod->id)
                ->sum(DB::raw('cantidad_disponible + cantidad_reservada'));
            if ($hay > 0) {
                abort(422, "\"{$prod->nombre}\" tiene {$hay} en Terminados de la Reserva. Escoge \"Dejarlo\", o sácalos de allá primero.");
            }
        }
    }

    /**
     * Un producto por completar que ya tiene unidades terminadas: que un
     * supervisor le ponga precio y tiendas para venderlo.
     */
    public static function avisarPorCompletar(int $productoId, string $nombre): void
    {
        try {
            \App\Services\NotificacionService::crear(
                'producto_por_completar',
                'Producto nuevo por completar',
                "\"{$nombre}\" ya tiene unidades terminadas en la Reserva y le falta precio y tiendas para venderlo. Complétalo en la Reserva.",
                ['producto_id' => $productoId],
                null,
            );
        } catch (\Throwable) {}
    }

    /**
     * GET /prefabricados/productos/{productoId}/datos — lo que ya tiene un
     * producto por completar, para que "Completar producto" arranque con eso
     * (y no borre la categoría, el material o la descripción que se pusieron al
     * crearlo). `/productos/{id}` no sirve: solo da los activos.
     */
    public function datosProducto(Request $request, int $productoId)
    {
        $u = $request->user();
        if (! $u->puede('catalogo.editar') && ! $u->puede('prefabricados.ver')) {
            abort(403);
        }
        $p = \App\Models\Producto::findOrFail($productoId);

        return response()->json($p->only([
            'id', 'nombre', 'categoria', 'precio_base', 'personalizable', 'es_tapizado',
            'descripcion', 'foto_url', 'medidas', 'material',
        ]));
    }

    /** PATCH /prefabricados/{id} — nombre, etapa, medida, foto, productos, mínimo. La cantidad no. */
    public function update(Request $request, int $id)
    {
        $this->autorizarEditar($request);
        $pre  = Prefabricado::findOrFail($id);
        $data = $this->validar($request, false);

        DB::transaction(function () use ($pre, $data) {
            $pre->update(collect($data)->only(['nombre', 'etapa', 'medida', 'foto_url', 'notas', 'stock_minimo'])->all());
            if (array_key_exists('producto_ids', $data)) {
                $pre->productos()->sync($data['producto_ids'] ?? []);
            }
        });

        return response()->json($this->fila($pre->fresh()->load('productos:id,nombre,foto_url,categoria')));
    }

    /**
     * PATCH /prefabricados/{id}/activo {activo} — archivar o volver a usar.
     * Nunca se borra (tiene historial). Con unidades no se archiva: se
     * perderían de vista piezas que siguen en la fábrica.
     */
    public function activo(Request $request, int $id)
    {
        $this->autorizarEditar($request);
        $pre    = Prefabricado::findOrFail($id);
        $activo = $request->validate(['activo' => 'required|boolean'])['activo'];

        if (! $activo && $pre->cantidad > 0) {
            return response()->json([
                'message' => "Todavía hay {$pre->cantidad}. Sácalas o ajusta el conteo a 0 antes de archivarlo.",
            ], 422);
        }

        $pre->update(['activo' => $activo]);

        return response()->json($this->fila($pre->load('productos:id,nombre,foto_url,categoria')));
    }

    /**
     * POST /prefabricados/{id}/movimiento
     *  - entrada {cantidad}: llegaron piezas (hechas por fuera del sistema).
     *  - salida  {cantidad, motivo}: se usaron, se dañaron, se regalaron…
     *  - ajuste  {cantidad = lo que se contó, motivo}: conteo físico.
     */
    public function movimiento(Request $request, int $id)
    {
        $this->autorizar($request);
        $pre = Prefabricado::findOrFail($id);
        if (! $pre->activo) {
            return response()->json(['message' => 'Está archivado: vuelve a activarlo para moverlo.'], 422);
        }

        $data = $request->validate([
            'tipo'     => 'required|in:entrada,salida,ajuste',
            'cantidad' => 'required|integer|min:0|max:99999',
            'motivo'   => 'required_unless:tipo,entrada|nullable|string|max:200',
            'seccion_id' => 'nullable|integer|min:0',
        ], [
            'motivo.required_unless' => 'Escribe el motivo.',
        ]);

        $delta = match ($data['tipo']) {
            'entrada' => (int) $data['cantidad'],
            'salida'  => -(int) $data['cantidad'],
            'ajuste'  => (int) $data['cantidad'] - $pre->cantidad,
        };
        if ($data['tipo'] !== 'ajuste' && $delta === 0) {
            return response()->json(['message' => 'La cantidad tiene que ser mayor que 0.'], 422);
        }

        $motivo = $data['motivo'] ?? null;
        if ($data['tipo'] === 'ajuste') {
            $motivo = "Conteo: había {$pre->cantidad}, hay {$data['cantidad']}" . ($motivo ? " · {$motivo}" : '');
        }

        $pre = $this->moverEnSeccion($pre, $data['tipo'], $delta, $motivo, $data['seccion_id'] ?? null, $request->user()->id);

        return response()->json($this->fila($pre->fresh()->load('productos:id,nombre,foto_url,categoria')));
    }

    /** GET /prefabricados/{id}/movimientos — el historial, lo más nuevo primero. */
    public function movimientos(Request $request, int $id)
    {
        $this->autorizar($request);
        Prefabricado::findOrFail($id);

        $movs = PrefabricadoMovimiento::where('prefabricado_id', $id)
            ->with('usuario:id,nombre')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn ($m) => [
                'id'            => $m->id,
                'tipo'          => $m->tipo,
                'cantidad'      => $m->cantidad,
                'saldo'         => $m->saldo,
                'motivo'        => $m->motivo,
                'produccion_id' => $m->produccion_id,
                'usuario'       => $m->usuario?->nombre,
                'fecha'         => $m->created_at?->toIso8601String(),
            ]);

        return response()->json($movs);
    }

    // ── Por producto (usuario, 2026-12-11) ────────────────────────────────
    //
    // "Quiero en ese apartado un INVENTARIO de cosas que están prefabricadas:
    // usa los mismos productos de inventario y de reserva, solo es agregarle
    // el stock y poder pasarlo a producción." La pantalla lista TODOS los
    // productos, como la Reserva, y cada tarjeta lleva su stock prefabricado.
    // Por dentro cada producto guarda su stock en filas de `prefabricados`
    // (una por medida, la medida es opcional), que crea el sistema solo.

    /**
     * GET /prefabricados/productos?search=&categoria=&existencia=con|sin&page=
     * Productos activos con cuántos prefabricados tienen; primero los que tienen.
     */
    public function productos(Request $request)
    {
        $this->autorizar($request);

        $total = DB::table('prefabricado_producto as pp')
            ->join('prefabricados as pf', 'pf.id', '=', 'pp.prefabricado_id')
            ->where('pf.activo', true)
            ->groupBy('pp.producto_id')
            ->select('pp.producto_id', DB::raw('SUM(pf.cantidad) as total'));

        $conFoto = \App\Support\Esquema::columna('productos', 'foto_url');
        $conPend = \App\Support\Esquema::columna('productos', 'por_completar');
        $q = DB::table('productos')
            ->leftJoinSub($total, 't', 't.producto_id', '=', 'productos.id')
            // Los que creó el sistema desde un prefabricado siguen saliendo
            // aunque estén apagados (les falta el precio).
            ->where(fn ($w) => $conPend
                ? $w->where('productos.activo', true)->orWhere('productos.por_completar', true)
                : $w->where('productos.activo', true))
            ->select('productos.id', 'productos.nombre', 'productos.categoria',
                DB::raw($conFoto ? 'productos.foto_url' : 'NULL as foto_url'),
                DB::raw($conPend ? 'productos.por_completar' : '0 as por_completar'),
                DB::raw('COALESCE(t.total, 0) as prefabricados'));

        if ($s = trim((string) $request->query('search'))) {
            $q->where(fn ($w) => $w->where('productos.nombre', 'like', "%{$s}%")->orWhere('productos.categoria', 'like', "%{$s}%"));
        }
        if ($c = $request->query('categoria')) $q->where('productos.categoria', $c);
        $ex = $request->query('existencia');
        if ($ex === 'con') $q->whereRaw('COALESCE(t.total, 0) > 0');
        if ($ex === 'sin') $q->whereRaw('COALESCE(t.total, 0) = 0');
        // Ver solo un apartado (o lo que no tiene: "sin"). `$alli` = cuántos hay
        // allí de una fila de prefabricados.
        $seccion = (string) $request->query('seccion', '');
        $alli    = null;
        if ($seccion !== '' && SeccionesReserva::hay()) {
            $enApartados = fn (string $f) => "(SELECT COALESCE(SUM(e.cantidad), 0) FROM reserva_seccion_existencias e WHERE e.prefabricado_id = {$f}.id";
            $alli = fn (string $f) => $seccion === 'sin'
                ? "({$f}.cantidad - {$enApartados($f)}))"
                : $enApartados($f) . ' AND e.seccion_id = ' . (int) $seccion . ')';
            $q->whereExists(fn ($w) => $w->from('prefabricado_producto as sp')
                ->join('prefabricados as sf', 'sf.id', '=', 'sp.prefabricado_id')
                ->whereColumn('sp.producto_id', 'productos.id')
                ->where('sf.activo', true)
                ->whereRaw($alli('sf') . ' > 0'));
            // De más a menos según lo que hay ALLÍ.
            $deEstos = '(SELECT COALESCE(SUM(oe.cantidad), 0) FROM reserva_seccion_existencias oe'
                . ' JOIN prefabricado_producto op ON op.prefabricado_id = oe.prefabricado_id WHERE op.producto_id = productos.id';
            $q->orderByRaw($seccion === 'sin'
                ? "(COALESCE(t.total, 0) - {$deEstos})) DESC"
                : $deEstos . ' AND oe.seccion_id = ' . (int) $seccion . ') DESC');
        }
        // Con alguna medida por debajo de su mínimo (2026-12-14).
        if ($ex === 'bajo') $q->whereExists(fn ($w) => $w->from('prefabricado_producto as bp')
            ->join('prefabricados as bf', 'bf.id', '=', 'bp.prefabricado_id')
            ->whereColumn('bp.producto_id', 'productos.id')
            ->where('bf.activo', true)->where('bf.stock_minimo', '>', 0)
            ->whereColumn('bf.cantidad', '<', 'bf.stock_minimo'));
        // Quietos (2026-12-14): con unidades y sin ningún movimiento en 90 días.
        // Esqueletos olvidados que ocupan espacio: usarlos o sacarlos.
        $corte = now()->subDays(self::DIAS_QUIETO);
        $quieta = fn ($w, string $f) => $w->where("$f.activo", true)->where("$f.cantidad", '>', 0)
            ->whereNotExists(fn ($m) => $m->from('prefabricado_movimientos as qm')
                ->whereColumn('qm.prefabricado_id', "$f.id")->where('qm.created_at', '>=', $corte));
        if ($ex === 'quieto') $q->whereExists(fn ($w) => $quieta($w->from('prefabricado_producto as qp')
            ->join('prefabricados as qf', 'qf.id', '=', 'qp.prefabricado_id')
            ->whereColumn('qp.producto_id', 'productos.id'), 'qf'));

        // De más a menos prefabricados en todas las categorías y en Todos, como la
        // Reserva (OrdenExistencias). El id al final fija el orden entre empates:
        // sin él, al cargar la página siguiente un producto podía salir dos veces y otro ninguna.
        $pag = $q->orderByDesc(DB::raw('COALESCE(t.total, 0)'))->orderBy('productos.nombre')->orderBy('productos.id')
            ->paginate(20, ['*'], 'page', (int) $request->query('page', 1));

        // Las filas (una por medida) de los productos de esta página.
        $ids   = $pag->getCollection()->pluck('id');
        $filas = Prefabricado::where('activo', true)
            ->whereHas('productos', fn ($p) => $p->whereIn('productos.id', $ids))
            ->with('productos:id')
            ->orderBy('medida')
            ->get();
        $ultimoMov = DB::table('prefabricado_movimientos')->whereIn('prefabricado_id', $filas->pluck('id'))
            ->groupBy('prefabricado_id')->selectRaw('prefabricado_id, MAX(created_at) AS ultimo')
            ->pluck('ultimo', 'prefabricado_id');
        $ubicado = SeccionesReserva::de(SeccionesReserva::PREFABRICADO, $filas->pluck('id')->all());

        $pag->getCollection()->transform(function ($r) use ($filas, $ultimoMov, $corte, $ubicado) {
            $r->prefabricados = (int) $r->prefabricados;
            $r->por_completar = (bool) $r->por_completar;
            $r->filas = $filas->filter(fn ($f) => $f->productos->contains('id', $r->id))
                ->map(fn ($f) => ['id' => $f->id, 'medida' => $f->medida, 'etapa' => $f->etapa, 'cantidad' => (int) $f->cantidad,
                    'stock_minimo' => (int) $f->stock_minimo, 'bajo_minimo' => $f->bajoMinimo(),
                    'ultimo_movimiento' => $ultimoMov[$f->id] ?? null,
                    'secciones' => $ubicado[$f->id] ?? [],
                    'quieta' => $f->cantidad > 0 && (! isset($ultimoMov[$f->id]) || $ultimoMov[$f->id] < $corte->toDateTimeString())])
                ->values();
            return $r;
        });

        $resumen = [
            'productos' => (int) DB::query()->fromSub($total, 'x')->where('total', '>', 0)->count(),
            'unidades'  => (int) Prefabricado::where('activo', true)->sum('cantidad'),
            'bajo_minimo' => Prefabricado::where('activo', true)->where('stock_minimo', '>', 0)
                ->whereColumn('cantidad', '<', 'stock_minimo')->count(),
        ];

        // Sueltos: prefabricados que no están en el inventario (un modelo viejo
        // que no está en el catálogo). Van arriba, en la primera página.
        $sueltos = [];
        if ((int) $request->query('page', 1) === 1 && ! $c) {
            $sq = Prefabricado::where('activo', true)->whereDoesntHave('productos');
            if ($s) $sq->where('nombre', 'like', "%{$s}%");
            if ($ex === 'con') $sq->where('cantidad', '>', 0);
            if ($ex === 'sin') $sq->where('cantidad', '<=', 0);
            if ($ex === 'bajo') $sq->whereRaw('1 = 0');   // un suelto no lleva mínimo
            if ($ex === 'quieto') $sq->where(fn ($w) => $quieta($w, 'prefabricados'));
            if ($alli) $sq->whereRaw($alli('prefabricados') . ' > 0');
            $sueltos = $sq->orderByDesc('cantidad')->orderBy('nombre')->orderBy('id')->limit(100)->get();
            $donde = SeccionesReserva::de(SeccionesReserva::PREFABRICADO, $sueltos->pluck('id')->all());
            $sueltos = $sueltos->map(fn ($p) => [
                    'id' => $p->id, 'nombre' => $p->nombre, 'foto_url' => $p->foto_url, 'medida' => $p->medida,
                    'etapa' => $p->etapa, 'notas' => $p->notas, 'cantidad' => (int) $p->cantidad,
                    'secciones' => $donde[$p->id] ?? [],
                ])->values();
        }
        $resumen['unidades'] = (int) Prefabricado::where('activo', true)->sum('cantidad');

        return response()->json(['lista' => $pag, 'sueltos' => $sueltos, 'resumen' => $resumen, 'etapas' => $this->etapas()]);
    }

    /**
     * POST /prefabricados/productos/{productoId}/stock
     * { tipo: entrada|salida|ajuste, cantidad, medida?, etapa?, motivo? }
     *
     * Mueve el stock prefabricado de ese producto en esa medida. Si todavía no
     * tiene fila para esa medida, se crea (con el nombre del producto).
     */
    public function stockProducto(Request $request, int $productoId)
    {
        $this->autorizar($request);
        $producto = DB::table('productos')->where('id', $productoId)->first(['id', 'nombre']);
        abort_unless($producto, 404);

        $d = $request->validate([
            'tipo'     => 'required|in:entrada,salida,ajuste',
            'cantidad' => 'required|integer|min:0|max:100000',
            'medida'   => 'nullable|string|max:50',
            'etapa'    => 'nullable|string|max:40',
            'motivo'   => 'nullable|string|max:200',
            // Al agregar: en qué apartado quedan. Al quitar: de cuál salen (0 = sin apartado).
            'seccion_id' => 'nullable|integer|min:0',
        ]);
        if (! empty($d['etapa']) && ! TipoProceso::where('clave', $d['etapa'])->exists()) {
            abort(422, 'Ese paso del taller no existe.');
        }
        if ($d['tipo'] !== 'ajuste' && (int) $d['cantidad'] === 0) abort(422, 'Escribe una cantidad.');
        if ($d['tipo'] !== 'entrada' && empty(trim((string) ($d['motivo'] ?? '')))) abort(422, 'Escribe el motivo.');

        $medida = $this->normalizarMedida($d['medida'] ?? null);
        $fila = Prefabricado::where('activo', true)
            ->whereHas('productos', fn ($p) => $p->where('productos.id', $productoId))
            ->get()
            ->first(fn ($f) => $this->normalizarMedida($f->medida) === $medida);

        if (! $fila) {
            if ($d['tipo'] === 'salida') abort(422, 'Ese producto no tiene prefabricados en esa medida.');
            $fila = Prefabricado::create([
                'nombre'     => $producto->nombre,
                'medida'     => trim((string) ($d['medida'] ?? '')) ?: null,
                'etapa'      => $d['etapa'] ?? null,
                'cantidad'   => 0,
                'activo'     => true,
                'creado_por' => $request->user()->id,
            ]);
            $fila->productos()->sync([$productoId]);
        } elseif (array_key_exists('etapa', $d) && $d['etapa'] !== null && $d['etapa'] !== $fila->etapa) {
            $fila->update(['etapa' => $d['etapa']]);
        }

        $motivo = trim((string) ($d['motivo'] ?? '')) ?: null;
        $cant   = (int) $d['cantidad'];
        if ($d['tipo'] === 'ajuste') {
            $delta = $cant - (int) $fila->cantidad;
            if ($delta === 0) return response()->json(['id' => $fila->id, 'cantidad' => (int) $fila->cantidad]);
            $motivo = "Conteo: había {$fila->cantidad}, hay {$cant}" . ($motivo ? " · {$motivo}" : '');
        } else {
            $delta = $d['tipo'] === 'entrada' ? $cant : -$cant;
        }

        $fila = $this->moverEnSeccion($fila, $d['tipo'], $delta, $motivo, $d['seccion_id'] ?? null, $request->user()->id);

        return response()->json(['id' => $fila->id, 'cantidad' => (int) $fila->cantidad]);
    }

    /**
     * Un movimiento a mano, diciendo (opcional) en qué apartado quedan las que
     * entran o de cuál salen las que se quitan.
     */
    private function moverEnSeccion(Prefabricado $fila, string $tipo, int $delta, ?string $motivo, $seccionId, int $usuarioId): Prefabricado
    {
        return DB::transaction(function () use ($fila, $tipo, $delta, $motivo, $seccionId, $usuarioId) {
            if ($tipo === 'salida' && $seccionId !== null) {
                SeccionesReserva::sacar(SeccionesReserva::PREFABRICADO, $fila->id, (int) $seccionId, -$delta, (int) $fila->cantidad);
            }
            $movida = MovimientoPrefabricado::mover($fila->id, $tipo, $delta, $motivo, $usuarioId);
            if ($tipo === 'entrada' && $seccionId) {
                SeccionesReserva::sumar(SeccionesReserva::PREFABRICADO, $fila->id, (int) $seccionId, $delta);
            }

            return $movida;
        });
    }

    /**
     * POST /prefabricados/productos/{productoId}/minimo { medida?, minimo }
     *
     * Cuántos deberían haber siempre de ese producto en esa medida (usuario,
     * 2026-12-14: "siempre 10 esqueletos de la silla Bali"). Al bajar de ahí
     * llega un aviso y la tarjeta ofrece Reponer. 0 = sin mínimo. Crea la fila
     * si todavía no hay.
     */
    public function minimoProducto(Request $request, int $productoId)
    {
        $this->autorizar($request);
        abort_unless(DB::table('productos')->where('id', $productoId)->exists(), 404);
        $d = $request->validate([
            'medida' => 'nullable|string|max:50',
            'minimo' => 'required|integer|min:0|max:100000',
        ]);

        $fila = Prefabricado::filaDe($productoId, $d['medida'] ?? null);
        if (! $fila && (int) $d['minimo'] === 0) return response()->json(['ok' => true]);
        $fila ??= Prefabricado::filaParaProducto($productoId, $d['medida'] ?? null, $request->user()->id);

        $estabaBien = ! $fila->bajoMinimo();
        $fila->update(['stock_minimo' => (int) $d['minimo']]);
        // Si con el mínimo nuevo ya quedó abajo, avisa de una vez.
        if ($estabaBien && $fila->bajoMinimo()) MovimientoPrefabricado::avisarBajoMinimo($fila);

        return response()->json(['id' => $fila->id, 'stock_minimo' => (int) $fila->stock_minimo, 'bajo_minimo' => $fila->bajoMinimo()]);
    }

    /**
     * POST /prefabricados/productos/{productoId}/terminar { cantidad, medida?, motivo? }
     *
     * Atajo (usuario, 2026-12-12): "por si se les pasa pasarlo a producción,
     * que se pueda pasar directamente a terminado y quede ahí en reserva de
     * terminados". Saca las unidades del prefabricado de esa medida y las suma
     * al stock de la Reserva de Fábrica (Terminados), con su movimiento de
     * inventario. Entra al stock del producto sin repartir por medida/tela:
     * eso se hace en la Reserva, como cualquier entrada sin variante.
     *
     * Mueve inventario vendible: solo supervisor o quien maneja la Reserva.
     */
    public function terminarProducto(Request $request, int $productoId)
    {
        $this->autorizar($request);
        $u = $request->user();
        if (! $u->puede('reserva.manejar')) {
            abort(403, 'Pasar a Terminados lo hace un supervisor o quien maneja la Reserva.');
        }
        $producto = DB::table('productos')->where('id', $productoId)->first(['id', 'nombre']);
        abort_unless($producto, 404);

        $d = $request->validate([
            'cantidad' => 'required|integer|min:1|max:100000',
            'medida'   => 'nullable|string|max:50',
            'motivo'   => 'nullable|string|max:200',
        ]);
        $medida = $this->normalizarMedida($d['medida'] ?? null);
        $fila = Prefabricado::where('activo', true)
            ->whereHas('productos', fn ($p) => $p->where('productos.id', $productoId))
            ->get()
            ->first(fn ($f) => $this->normalizarMedida($f->medida) === $medida);
        if (! $fila) abort(422, 'Ese producto no tiene prefabricados en esa medida.');

        $this->terminarFila($fila, $productoId, (int) $d['cantidad'], trim((string) ($d['motivo'] ?? '')), $u);

        // Creado en Prefabricados sin precio: ya hay algo terminado para vender.
        if (\App\Support\Esquema::columna('productos', 'por_completar')
            && DB::table('productos')->where('id', $productoId)->value('por_completar')) {
            self::avisarPorCompletar($productoId, $producto->nombre);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Saca $cant de la fila de prefabricados y las suma al stock de la
     * fábrica (Terminados de la Reserva), con su movimiento de inventario.
     */
    private function terminarFila(Prefabricado $fila, int $productoId, int $cant, string $nota, $u): void
    {
        $fabrica = \App\Models\Tienda::where('es_fabrica', true)->first();
        if (! $fabrica) abort(422, 'No hay una tienda marcada como fábrica.');

        $medTx = $fila->medida ? " ({$fila->medida})" : '';

        DB::transaction(function () use ($fila, $cant, $nota, $medTx, $fabrica, $productoId, $u) {
            MovimientoPrefabricado::mover($fila->id, 'terminado', -$cant,
                'Pasó a Terminados (Reserva)' . ($nota ? " · {$nota}" : ''), $u->id);

            $inv = \App\Models\Inventario::firstOrCreate(
                ['producto_id' => $productoId, 'tienda_id' => $fabrica->id],
                ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
            );
            $inv->increment('cantidad_disponible', $cant);

            \App\Models\InventarioMovimiento::create([
                'producto_id' => $productoId,
                'tienda_id'   => $fabrica->id,
                'usuario_id'  => $u->id,
                'tipo'        => 'entrada',
                'cantidad'    => $cant,
                'motivo'      => "Terminado desde Prefabricados{$medTx}" . ($nota ? " · {$nota}" : ''),
            ]);
        });

        try {
            event(new \App\Events\InventarioActualizado($fabrica->id, $productoId, 'entrada'));
        } catch (\Throwable) {}
    }

    // ── Sueltos: lo que no está en el inventario (usuario, 2026-12-12) ────
    //
    // "Puede ser que tengan un modelo de silla guardado prefabricado desde
    // hace mucho tiempo y no esté en el catálogo." Se crea aquí (store, sin
    // productos). Cuando pasa a Terminados —directo o porque se mandó a
    // producción y salió del taller a la Reserva— el sistema crea el producto
    // con ese nombre y su foto, APAGADO y "por completar" (Elena y el catálogo
    // solo leen activos: no lo ofrecen a $0). Alguien le pone precio,
    // categoría, material… en "Completar producto" y ahí se prende.

    /** El producto del prefabricado suelto; si no tiene, se crea pendiente. */
    private function productoPendiente(Prefabricado $pre, $u, bool $avisar = true): \App\Models\Producto
    {
        $ya = $pre->productos()->first();
        if ($ya) return \App\Models\Producto::findOrFail($ya->id);

        return DB::transaction(function () use ($pre, $u, $avisar) {
            $prod = \App\Models\Producto::create(array_filter([
                'nombre'        => $pre->nombre,
                'precio_base'   => 0,
                'foto_url'      => $pre->foto_url,
                'medidas'       => $pre->medida,
                'descripcion'   => $pre->notas,
                'activo'        => false,
                'por_completar' => \App\Support\Esquema::columna('productos', 'por_completar') ? true : null,
            ], fn ($v) => $v !== null));

            $fab = \App\Models\Tienda::where('es_fabrica', true)->first();
            if ($fab) {
                \App\Models\Inventario::firstOrCreate(
                    ['producto_id' => $prod->id, 'tienda_id' => $fab->id],
                    ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
                );
            }
            $pre->productos()->sync([$prod->id]);

            // Que alguien le ponga el precio: aviso a los supervisores. Al
            // editarlo (sin unidades terminadas todavía) no se avisa.
            if ($avisar) try {
                \App\Services\NotificacionService::crear(
                    'producto_por_completar',
                    'Producto nuevo por completar',
                    "\"{$prod->nombre}\" salió de Prefabricados y le falta precio y datos para venderlo. Complétalo en la Reserva.",
                    ['producto_id' => $prod->id],
                    null,
                );
            } catch (\Throwable) {}

            return $prod;
        });
    }

    /** POST /prefabricados/{id}/producto — para mandarlo a producción: el producto (pendiente si no tenía). */
    public function asegurarProducto(Request $request, int $id)
    {
        $this->autorizar($request);
        $pre = Prefabricado::where('activo', true)->findOrFail($id);
        $prod = $this->productoPendiente($pre, $request->user());

        return response()->json(['producto' => [
            'id' => $prod->id, 'nombre' => $prod->nombre, 'categoria' => $prod->categoria,
        ], 'prefabricado_id' => $pre->id]);
    }

    /**
     * POST /prefabricados/{id}/editar — "Editar" en un suelto de antes (sin
     * producto). Usuario, 2026-12-21: "no me aparece el de gestionar". Un
     * suelto no tiene dónde guardar la categoría ni lo demás, así que al
     * editarlo se le crea su producto por completar (el mismo camino de
     * mandarlo a producción) con esos datos, y desde ahí es una tarjeta más con
     * su Editar y su Eliminar. No avisa: todavía no hay nada que vender.
     */
    public function editarSuelto(Request $request, int $id)
    {
        $this->autorizarEditar($request);
        $pre = Prefabricado::where('activo', true)->findOrFail($id);
        if ($pre->productos()->exists()) abort(422, 'Este ya tiene producto: edítalo desde su tarjeta.');

        $d = $request->validate(self::REGLAS_DATOS_PRODUCTO);
        $prod = DB::transaction(function () use ($pre, $d, $request) {
            $prod = $this->productoPendiente($pre, $request->user(), false);
            $cambios = $this->datosDelProducto($d);
            if ($cambios) $prod->update($cambios);
            // La fila lleva una copia del nombre y la foto del suelto.
            $pre->update(array_filter([
                'nombre'   => $cambios['nombre'] ?? null,
                'foto_url' => $cambios['foto_url'] ?? null,
            ]));
            return $prod;
        });

        return response()->json(['producto_id' => $prod->id, 'nombre' => $prod->nombre, 'message' => 'Cambios guardados.']);
    }

    /**
     * DELETE /prefabricados/{id} — "Eliminar" en un suelto de antes. Si el
     * taller ya lo usó (una pieza salió de él o iba para él) se archiva, con
     * su historia; si no, se borra con sus movimientos.
     */
    public function eliminarSuelto(Request $request, int $id)
    {
        $this->autorizarEditar($request);
        $pre = Prefabricado::findOrFail($id);
        if ($pre->productos()->exists()) abort(422, 'Este ya tiene producto: elimínalo desde su tarjeta.');

        $usado = $this->borrarOArchivarSuelto($pre);

        return response()->json([
            'borrado' => ! $usado,
            'message' => $usado ? "\"{$pre->nombre}\" ya se usó en el taller: quedó archivado." : "\"{$pre->nombre}\" eliminado.",
        ]);
    }

    private function borrarOArchivarSuelto(Prefabricado $pre): bool
    {
        $usado = false;
        if (\App\Support\Esquema::tabla('produccion')) {
            foreach (['prefabricado_id', 'para_prefabricado_id'] as $col) {
                if (\App\Support\Esquema::columna('produccion', $col)
                    && DB::table('produccion')->where($col, $pre->id)->exists()) {
                    $usado = true;
                }
            }
        }

        DB::transaction(function () use ($pre, $usado) {
            if ($usado) {
                $pre->update(['activo' => false]);
                return;
            }
            DB::table('prefabricado_movimientos')->where('prefabricado_id', $pre->id)->delete();
            $pre->delete();
        });

        return $usado;
    }

    /** POST /prefabricados/{id}/terminar { cantidad, motivo? } — un suelto pasa a Terminados. */
    public function terminarSuelto(Request $request, int $id)
    {
        $this->autorizar($request);
        $u = $request->user();
        if (! $u->puede('reserva.manejar')) {
            abort(403, 'Pasar a Terminados lo hace un supervisor o quien maneja la Reserva.');
        }
        $d = $request->validate([
            'cantidad' => 'required|integer|min:1|max:100000',
            'motivo'   => 'nullable|string|max:200',
        ]);
        $pre = Prefabricado::where('activo', true)->findOrFail($id);
        if ((int) $d['cantidad'] > (int) $pre->cantidad) abort(422, "Solo hay {$pre->cantidad} de \"{$pre->nombre}\".");

        $prod = $this->productoPendiente($pre, $u);
        $this->terminarFila($pre, $prod->id, (int) $d['cantidad'], trim((string) ($d['motivo'] ?? '')), $u);

        return response()->json(['ok' => true, 'producto_id' => $prod->id, 'por_completar' => (bool) $prod->por_completar]);
    }

    /**
     * POST /prefabricados/productos/{productoId}/completar
     * Lo mismo que pide Inventario al crear un producto. Lo prende (Elena y
     * el catálogo ya lo ven) y lo deja en las tiendas escogidas. Toca precio
     * y nombre: supervisor o quien edita el catálogo.
     */
    public function completarProducto(Request $request, int $productoId)
    {
        $u = $request->user();
        if (! $u->puede('catalogo.editar') && ! $u->puede('reserva.editar')) {
            abort(403, 'Completar el producto lo hace un supervisor o quien puede editar productos.');
        }
        $prod = \App\Models\Producto::findOrFail($productoId);
        if (! $prod->por_completar) abort(422, 'Este producto ya está completo: cámbialo en Inventario.');

        $d = $request->validate([
            'nombre'         => 'required|string|max:150',
            'categoria'      => 'nullable|string|max:80',
            // Nunca $0: al completarlo se prende y Elena lo ofrece.
            'precio_base'    => 'required|numeric|min:1',
            'personalizable' => 'nullable|boolean',
            'es_tapizado'    => 'nullable|boolean',
            'descripcion'    => 'nullable|string',
            'foto_url'       => 'nullable|string|max:255',
            'medidas'        => 'nullable|string|max:200',
            'material'       => 'nullable|string|max:200',
            'tiendas'        => 'required|array|min:1',
            'tiendas.*'      => 'integer|exists:tiendas,id',
        ]);

        DB::transaction(function () use ($prod, $d) {
            $prod->update([
                'nombre'         => $d['nombre'],
                'categoria'      => $d['categoria'] ?? null,
                'precio_base'    => $d['precio_base'],
                'personalizable' => (bool) ($d['personalizable'] ?? false),
                'es_tapizado'    => (bool) ($d['es_tapizado'] ?? false),
                'descripcion'    => $d['descripcion'] ?? null,
                'foto_url'       => $d['foto_url'] ?? $prod->foto_url,
                'medidas'        => $d['medidas'] ?? null,
                'material'       => $d['material'] ?? null,
                'activo'         => true,
                'por_completar'  => false,
            ]);
            foreach ($d['tiendas'] as $tid) {
                \App\Models\Inventario::firstOrCreate(
                    ['producto_id' => $prod->id, 'tienda_id' => $tid],
                    ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 1]
                );
            }
        });

        return response()->json($prod->fresh());
    }

    /** GET /prefabricados/productos/{productoId}/movimientos — historial de todas sus medidas. */
    public function movimientosProducto(Request $request, int $productoId)
    {
        $this->autorizar($request);
        $ids = DB::table('prefabricado_producto')->where('producto_id', $productoId)->pluck('prefabricado_id');

        return response()->json(PrefabricadoMovimiento::whereIn('prefabricado_id', $ids)
            ->with(['usuario:id,nombre', 'prefabricado:id,medida'])
            ->orderByDesc('id')->limit(200)->get()
            ->map(fn ($m) => [
                'id'       => $m->id,
                'tipo'     => $m->tipo,
                'cantidad' => $m->cantidad,
                'saldo'    => $m->saldo,
                'medida'   => $m->prefabricado?->medida,
                'motivo'   => $m->motivo,
                'usuario'  => $m->usuario?->nombre,
                'fecha'    => $m->created_at?->toIso8601String(),
            ]));
    }

    // ──────────────────────────────────────────────────────────────────────

    private function validar(Request $request, bool $creando): array
    {
        $req = $creando ? 'required' : 'sometimes|required';

        $data = $request->validate([
            'nombre'           => "{$req}|string|max:150",
            'etapa'            => 'nullable|string|max:40',
            'medida'           => 'nullable|string|max:50',
            'foto_url'         => 'nullable|string|max:500',
            'notas'            => 'nullable|string|max:1000',
            'stock_minimo'     => 'nullable|integer|min:0|max:99999',
            'producto_ids'     => 'nullable|array|max:50',
            'producto_ids.*'   => 'integer|exists:productos,id',
            'cantidad_inicial' => 'nullable|integer|min:0|max:99999',
        ]);

        if (! empty($data['etapa']) && ! TipoProceso::where('clave', $data['etapa'])->exists()) {
            abort(422, 'Ese paso del taller no existe.');
        }
        if (array_key_exists('nombre', $data)) {
            $data['nombre'] = trim($data['nombre']);
        }
        if (array_key_exists('medida', $data)) {
            $data['medida'] = trim((string) $data['medida']) ?: null;
        }
        if (array_key_exists('stock_minimo', $data)) {
            $data['stock_minimo'] = (int) ($data['stock_minimo'] ?? 0);
        }

        return $data;
    }

    /**
     * Los pasos del taller para escoger "hasta dónde llega" (sin despacho).
     * Si en Producción → Procesos hay una categoría para Prefabricados, solo
     * los de esa categoría (2026-12-21); si no, todos.
     */
    private function etapas(): array
    {
        $solo = TipoProceso::pasosPara(TipoProceso::USO_PREFABRICADO);

        return TipoProceso::where('activo', true)
            ->where('clave', '!=', 'despacho')
            ->when($solo !== null, fn ($q) => $q->whereIn('clave', $solo))
            ->orderBy('orden')
            ->get(['clave', 'nombre'])
            ->map(fn ($t) => ['clave' => $t->clave, 'nombre' => $t->nombre])
            ->all();
    }

    private function fila(Prefabricado $p): array
    {
        return [
            'id'           => $p->id,
            'nombre'       => $p->nombre,
            'etapa'        => $p->etapa,
            'medida'       => $p->medida,
            'foto_url'     => $p->foto_url,
            'notas'        => $p->notas,
            'cantidad'     => (int) $p->cantidad,
            'stock_minimo' => (int) $p->stock_minimo,
            'bajo_minimo'  => $p->bajoMinimo(),
            'activo'       => (bool) $p->activo,
            'productos'    => $p->relationLoaded('productos')
                ? $p->productos->map(fn ($x) => [
                    'id' => $x->id, 'nombre' => $x->nombre, 'foto_url' => $x->foto_url,
                ])->values()
                : [],
        ];
    }
}
