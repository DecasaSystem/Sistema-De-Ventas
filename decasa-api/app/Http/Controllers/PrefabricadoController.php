<?php

namespace App\Http\Controllers;

use App\Models\Prefabricado;
use App\Models\PrefabricadoMovimiento;
use App\Models\TipoProceso;
use App\Services\MovimientoPrefabricado;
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
    private function autorizar(Request $request): void
    {
        if (! $request->user()?->vePrefabricados()) {
            abort(403, 'No tienes acceso a Prefabricados.');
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
        $m = mb_strtolower(trim((string) $m));
        if ($m === '') return null;
        $m = str_replace(',', '.', $m);
        return preg_replace('/\s+|m(ts?)?\.?$/u', '', $m) ?: null;
    }

    /** POST /prefabricados — crear la pieza (con cuántas hay hoy, opcional). */
    public function store(Request $request)
    {
        $this->autorizar($request);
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

    /** PATCH /prefabricados/{id} — nombre, etapa, medida, foto, productos, mínimo. La cantidad no. */
    public function update(Request $request, int $id)
    {
        $this->autorizar($request);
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
        $this->autorizar($request);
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

        $pre = MovimientoPrefabricado::mover($pre->id, $data['tipo'], $delta, $motivo, $request->user()->id);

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

    /** Los pasos del taller para escoger "hasta dónde llega" (sin despacho). */
    private function etapas(): array
    {
        return TipoProceso::where('activo', true)
            ->where('clave', '!=', 'despacho')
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
