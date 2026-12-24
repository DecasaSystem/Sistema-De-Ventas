<?php

namespace App\Http\Controllers;

use App\Models\Prefabricado;
use App\Models\ReservaSeccion;
use App\Models\Tienda;
use App\Services\SeccionesReserva;
use App\Support\Esquema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Los apartados de la Reserva: crearlos, nombrarlos y decir qué hay en cada uno
 * (usuario, 2026-12-24). Valen para Terminados y para Prefabricados: son el
 * mismo lugar físico.
 *
 * Los ven y los crean quienes ven la Reserva o los Prefabricados. Ubicar
 * terminados lo hace quien mueve la Reserva; ubicar prefabricados, quien los
 * mueve. No toca el stock ni la plata.
 */
class ReservaSeccionController extends Controller
{
    private function autorizar(Request $request): void
    {
        if (! $request->user()?->vePrefabricados()) {
            abort(403, 'No tienes acceso a la Reserva.');
        }
    }

    /**
     * GET /reserva/secciones — los apartados con cuántas unidades tiene cada
     * uno, y cuántas quedan sin apartado.
     */
    public function index(Request $request)
    {
        $this->autorizar($request);

        $secciones = ReservaSeccion::orderBy('id')->get(['id', 'nombre']);

        // Terminados: los mismos productos que lista la Reserva.
        $fabricaId = (int) Tienda::where('es_fabrica', true)->value('id');
        $conPend   = Esquema::columna('productos', 'por_completar');
        $visibles  = fn ($q) => $q->where(fn ($w) => $conPend
            ? $w->where('productos.activo', true)->orWhere('productos.por_completar', true)
            : $w->where('productos.activo', true));

        $terminados = $visibles(DB::table('reserva_seccion_existencias as e')
            ->join('productos', 'productos.id', '=', 'e.producto_id'))
            ->groupBy('e.seccion_id')
            ->selectRaw('e.seccion_id, SUM(e.cantidad) as unidades')
            ->pluck('unidades', 'seccion_id');
        $totalTerminados = (int) $visibles(DB::table('inventario')
            ->join('productos', 'productos.id', '=', 'inventario.producto_id'))
            ->where('inventario.tienda_id', $fabricaId)
            ->where('inventario.cantidad_disponible', '>', 0)
            ->sum('inventario.cantidad_disponible');

        $prefabricados = DB::table('reserva_seccion_existencias as e')
            ->join('prefabricados as p', 'p.id', '=', 'e.prefabricado_id')
            ->where('p.activo', true)
            ->groupBy('e.seccion_id')
            ->selectRaw('e.seccion_id, SUM(e.cantidad) as unidades')
            ->pluck('unidades', 'seccion_id');
        $totalPrefabricados = (int) Prefabricado::where('activo', true)->sum('cantidad');

        return response()->json([
            'secciones' => $secciones->map(fn ($s) => [
                'id'            => $s->id,
                'nombre'        => $s->nombre,
                'terminados'    => (int) ($terminados[$s->id] ?? 0),
                'prefabricados' => (int) ($prefabricados[$s->id] ?? 0),
            ])->values(),
            'sin' => [
                'terminados'    => max(0, $totalTerminados - (int) $terminados->sum()),
                'prefabricados' => max(0, $totalPrefabricados - (int) $prefabricados->sum()),
            ],
        ]);
    }

    /** POST /reserva/secciones {nombre} */
    public function store(Request $request)
    {
        $this->autorizar($request);
        $nombre = $this->nombreValido($request);

        $s = ReservaSeccion::create(['nombre' => $nombre, 'creado_por' => $request->user()->id]);

        return response()->json($s->only(['id', 'nombre']), 201);
    }

    /** PATCH /reserva/secciones/{id} {nombre} */
    public function update(Request $request, int $id)
    {
        $this->autorizar($request);
        $s = ReservaSeccion::findOrFail($id);
        $s->update(['nombre' => $this->nombreValido($request, $s->id)]);

        return response()->json($s->only(['id', 'nombre']));
    }

    /**
     * DELETE /reserva/secciones/{id} — lo que tenía queda "Sin apartado"; no se
     * pierde ninguna unidad.
     */
    public function destroy(Request $request, int $id)
    {
        $this->autorizar($request);
        $s = ReservaSeccion::findOrFail($id);

        DB::transaction(function () use ($s) {
            DB::table('reserva_seccion_existencias')->where('seccion_id', $s->id)->delete();
            $s->delete();
        });

        return response()->json(['message' => "Apartado \"{$s->nombre}\" eliminado."]);
    }

    /** PUT /reserva/secciones/producto/{productoId} {reparto: [{seccion_id, cantidad}]} */
    public function repartirProducto(Request $request, int $productoId)
    {
        if (! $request->user()?->puede('reserva.manejar')) {
            abort(403, 'Ubicar la Reserva lo hace un supervisor o quien la maneja.');
        }
        abort_unless(DB::table('productos')->where('id', $productoId)->exists(), 404);
        $reparto = $this->repartoValido($request);
        $fabricaId = (int) Tienda::where('es_fabrica', true)->value('id');

        DB::transaction(function () use ($productoId, $reparto, $fabricaId) {
            $total = (int) DB::table('inventario')
                ->where('producto_id', $productoId)->where('tienda_id', $fabricaId)
                ->lockForUpdate()->value('cantidad_disponible');
            SeccionesReserva::repartir(SeccionesReserva::PRODUCTO, $productoId, $reparto, $total);
        });

        return response()->json([
            'apartados' => SeccionesReserva::de(SeccionesReserva::PRODUCTO, [$productoId])[$productoId] ?? [],
        ]);
    }

    /** PUT /reserva/secciones/prefabricado/{id} {reparto: [{seccion_id, cantidad}]} */
    public function repartirPrefabricado(Request $request, int $id)
    {
        $this->autorizar($request);
        $reparto = $this->repartoValido($request);

        DB::transaction(function () use ($id, $reparto) {
            $pre = Prefabricado::whereKey($id)->lockForUpdate()->firstOrFail();
            SeccionesReserva::repartir(SeccionesReserva::PREFABRICADO, $pre->id, $reparto, (int) $pre->cantidad);
        });

        return response()->json([
            'apartados' => SeccionesReserva::de(SeccionesReserva::PREFABRICADO, [$id])[$id] ?? [],
        ]);
    }

    private function repartoValido(Request $request): array
    {
        return $request->validate([
            'reparto'              => 'present|array|max:100',
            'reparto.*.seccion_id' => 'required|integer',
            'reparto.*.cantidad'   => 'required|integer|min:0|max:100000',
        ])['reparto'];
    }

    /** Sin repetir nombres: dos "Bodega" no dejan saber en cuál está. */
    private function nombreValido(Request $request, ?int $salvo = null): string
    {
        $nombre = trim((string) $request->validate(['nombre' => 'required|string|max:60'])['nombre']);
        if ($nombre === '') abort(422, 'Escribe el nombre del apartado.');

        $repetido = ReservaSeccion::when($salvo, fn ($q) => $q->where('id', '!=', $salvo))
            ->get(['nombre'])
            ->contains(fn ($s) => mb_strtolower($s->nombre) === mb_strtolower($nombre));
        if ($repetido) abort(422, "Ya hay un apartado llamado \"{$nombre}\".");

        return $nombre;
    }
}
