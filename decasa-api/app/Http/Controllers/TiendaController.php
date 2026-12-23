<?php

namespace App\Http\Controllers;

use App\Models\Tienda;
use App\Support\Esquema;
use App\Support\SedesYHorario;
use App\Support\ZonasDeNumeracion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TiendaController extends Controller
{
    public function index(Request $request)
    {
        // ?con_cerradas=1 (Traslado): también las cerradas, para sacar el stock que
        // quedó en ellas. Circunvalar cerró con 109 unidades que no se podían mover.
        // Cada una trae `activa`; solo sirven de origen, nunca de destino.
        if ($request->boolean('con_cerradas')) {
            return response()->json(Tienda::where('es_fabrica', false)->orderByDesc('activa')->get());
        }
        return response()->json(Tienda::where('activa', true)->where('es_fabrica', false)->get());
    }

    /**
     * GET /api/tiendas/admin — para el módulo de Gestión. A diferencia de
     * index(), trae todas: activas e inactivas, incluida la fábrica.
     */
    public function adminIndex()
    {
        return response()->json(Tienda::orderBy('es_fabrica', 'desc')->orderBy('nombre')->get());
    }

    public function store(Request $request)
    {
        $data = $this->validarDatos($request);

        $tienda = DB::transaction(function () use ($data) {
            $this->asegurarUnicidad($data);

            return Tienda::create([...$data, 'activa' => true]);
        });

        return response()->json($tienda, 201);
    }

    public function update(Request $request, int $id)
    {
        $tienda = Tienda::findOrFail($id);
        $data   = $this->validarDatos($request, sometimes: true);

        // Cerrarla o reabrirla desde aquí mueve la fecha de cierre igual que
        // eliminarla: es lo que mira Comisiones para dejar de arrastrarle
        // meta y equipo.
        if (array_key_exists('activa', $data)) {
            $activa = (bool) $data['activa'];
            if (! $activa && $tienda->activa) {
                $data['cerrada_en'] = ComisionController::hoy()->toDateString();
            } elseif ($activa) {
                $data['cerrada_en'] = null;
            }
        }

        DB::transaction(function () use ($tienda, $data) {
            $this->asegurarUnicidad($data, exceptoId: $tienda->id);
            $tienda->update($data);
        });
        Tienda::olvidarCerradas();

        return response()->json($tienda->fresh());
    }

    /**
     * GET /api/tiendas/{id}/cierre — lo que queda en una tienda antes de cerrarla.
     *
     * Usuario, 2026-12-14: con Circunvalar todo se hizo a mano (el traslado de
     * Génesis, el stock, las órdenes). El asistente de cierre muestra la gente
     * que tiene esa tienda, el stock (libre y apartado) y las órdenes abiertas,
     * y a dónde se puede mandar cada cosa.
     */
    public function cierre(int $id)
    {
        $tienda = Tienda::findOrFail($id);

        $personas = $tienda->usuarios()->where('activo', true)->orderBy('nombre')
            ->get(['id', 'nombre', 'rol'])->map(fn ($u) => ['id' => $u->id, 'nombre' => $u->nombre, 'rol' => $u->rol])->values();

        $inv = $tienda->inventarios()->where('cantidad_disponible', '>', 0)
            ->get(['producto_id', 'cantidad_disponible', 'cantidad_reservada']);
        $libres    = (int) $inv->sum(fn ($i) => max(0, $i->cantidad_disponible - $i->cantidad_reservada));
        $apartadas = (int) $inv->sum(fn ($i) => min($i->cantidad_disponible, max(0, $i->cantidad_reservada)));

        $abiertas = $tienda->ordenes()
            ->whereIn('estado', \App\Services\CargaDeTrabajo::ESTADOS_ORDEN_ABIERTA)
            ->with('cliente:id,nombre')->orderBy('id')->get();

        $destinos = Tienda::where('activa', true)->where('id', '!=', $tienda->id)
            ->where('es_fabrica', false)->where('es_independientes', false)
            ->orderBy('nombre')->get(['id', 'nombre']);

        return response()->json([
            'tienda'    => ['id' => $tienda->id, 'nombre' => $tienda->nombre, 'activa' => (bool) $tienda->activa],
            'personas'  => $personas,
            'inventario'=> ['productos' => $inv->filter(fn ($i) => $i->cantidad_disponible > $i->cantidad_reservada)->count(),
                            'libres' => $libres, 'apartadas' => $apartadas],
            'ordenes_abiertas' => [
                'cuantas' => $abiertas->count(),
                'lista'   => $abiertas->take(30)->map(fn ($o) => [
                    'id' => $o->id, 'referencia' => $o->referencia, 'estado' => $o->estado,
                    'cliente' => $o->cliente?->nombre ?? $o->contacto_nombre,
                ])->values(),
            ],
            'destinos'  => $destinos,
        ]);
    }

    /**
     * POST /api/tiendas/{id}/cerrar — cierra la tienda y pasa a su gente a otra.
     *
     * Cada persona se pasa por el mismo camino que cambiarle la tienda en
     * Trabajadores (ComisionController::trasladarPorCambioDeSede: traslado en
     * Bonificaciones desde hoy y equipo del mes siguiente). El stock no se mueve
     * aquí: se manda con el Traslado de siempre (alguien lo recibe y queda en el
     * historial). Las órdenes abiertas siguen siendo de esta tienda (las ventas
     * de la tienda son de la tienda) y se entregan normal.
     */
    public function cerrar(Request $request, int $id)
    {
        $tienda = Tienda::findOrFail($id);
        if ($tienda->es_fabrica || $tienda->es_independientes) {
            return response()->json(['message' => 'La fábrica y la sede de independientes no se cierran desde aquí.'], 422);
        }
        if (! $tienda->activa) {
            return response()->json(['message' => 'Esta tienda ya está cerrada.'], 422);
        }

        $data = $request->validate([
            'personas'             => 'nullable|array|max:100',
            'personas.*.usuario_id'=> 'required|integer',
            'personas.*.tienda_id' => 'required|integer',
        ]);

        $destinos = Tienda::where('activa', true)->where('id', '!=', $tienda->id)
            ->where('es_fabrica', false)->where('es_independientes', false)->pluck('id')->all();

        $mover = [];
        foreach ($data['personas'] ?? [] as $i => $p) {
            $u = \App\Models\Usuario::where('id', $p['usuario_id'])->where('tienda_default_id', $tienda->id)->first();
            if (! $u) {
                return response()->json(['message' => 'Una de las personas ya no está en esta tienda. Recarga y vuelve a intentar.'], 422);
            }
            if (! in_array((int) $p['tienda_id'], $destinos, true)) {
                return response()->json(['message' => "La tienda escogida para {$u->nombre} no está abierta."], 422);
            }
            $mover[] = [$u, (int) $p['tienda_id']];
        }

        $movidas = [];
        foreach ($mover as [$u, $destino]) {
            $u->update(['tienda_default_id' => $destino]);
            try {
                ComisionController::trasladarPorCambioDeSede($u, $tienda->id, $destino);
            } catch (\Throwable $e) {
                // Igual que en Trabajadores: la persona ya quedó en la otra tienda;
                // lo de bonificaciones se puede registrar a mano desde Reemplazos.
                \Log::warning('[DECASA] Cierre de tienda: no se pudo trasladar en bonificaciones', [
                    'usuario' => $u->id, 'error' => $e->getMessage(),
                ]);
            }
            $movidas[] = ['id' => $u->id, 'nombre' => $u->nombre, 'tienda_id' => $destino];
        }

        $tienda->update(['activa' => false, 'cerrada_en' => ComisionController::hoy()->toDateString()]);
        Tienda::olvidarCerradas();

        return response()->json(['tienda' => $tienda->fresh(), 'movidas' => $movidas]);
    }

    /**
     * No es un DELETE físico si algo depende de la tienda: se desactiva
     * (mismo criterio que ya se usa para filtrar tiendas en el resto de la
     * app). Solo se borra de verdad si está completamente limpia.
     */
    public function destroy(int $id)
    {
        $tienda = Tienda::findOrFail($id);

        if ($tienda->es_fabrica) {
            return response()->json([
                'message' => 'No se puede eliminar la tienda marcada como fábrica. Asigna otra fábrica primero.',
            ], 422);
        }
        if ($tienda->es_independientes) {
            return response()->json([
                'message' => 'No se puede eliminar la sede de vendedores independientes.',
            ], 422);
        }

        $dependencias = [];
        if ($tienda->ordenes()->exists())    $dependencias[] = 'órdenes';
        if ($tienda->usuarios()->exists())   $dependencias[] = 'trabajadores';
        if ($tienda->inventarios()->where('cantidad_disponible', '>', 0)->exists()) $dependencias[] = 'inventario';

        if ($dependencias) {
            // Con fecha: desde el mes siguiente Comisiones deja de arrastrarle
            // la meta y el equipo (ver Tienda::cerradasAntesDe).
            $tienda->update(['activa' => false, 'cerrada_en' => ComisionController::hoy()->toDateString()]);
            Tienda::olvidarCerradas();
            return response()->json([
                'message'    => 'Tiene ' . implode(', ', $dependencias) . ' asociados, así que se desactivó en vez de eliminarla.',
                'desactivada' => true,
            ]);
        }

        $tienda->delete();

        return response()->json(['ok' => true]);
    }

    private function validarDatos(Request $request, bool $sometimes = false): array
    {
        // En una lista de reglas cada regla va en su propio elemento: un
        // "sometimes|required" junto revienta ("validateSometimes|required
        // does not exist") y no dejaba editar ninguna tienda.
        $nombre = $sometimes ? ['sometimes', 'required'] : ['required'];

        $data = $request->validate([
            'nombre'            => [...$nombre, 'string', 'max:100'],
            'ciudad'            => 'nullable|string|max:80',
            'direccion'         => 'nullable|string|max:200',
            'telefono'          => 'nullable|string|max:20',
            'es_fabrica'        => 'boolean',
            'es_independientes' => 'boolean',
            'activa'            => 'boolean',
            // Lo que se le dice al cliente: Herramientas y los agentes de chat
            // lo leen de aquí (SedesYHorario, docs/contrato-agentes.md).
            'visible_publico'   => 'boolean',
            'nombre_publico'    => 'nullable|string|max:80',
            'maps_url'          => 'nullable|url:https|max:500',
            'horario'           => 'nullable|array',
            // Con qué consecutivo numera sus órdenes ("armenia", "pereira"…).
            'grupo_secuencia'   => 'nullable|string|max:40',
        ], [
            'nombre.required' => 'El nombre es obligatorio.',
            'maps_url.url'    => 'El enlace del mapa tiene que empezar por https://',
        ]);

        // Solo si esta sede abre distinto del general; misma forma y mismas reglas.
        if (! empty($data['horario'])) {
            $data['horario'] = SedesYHorario::normalizarHorario($data['horario'], 'horario');
        } elseif (array_key_exists('horario', $data)) {
            $data['horario'] = null;
        }

        if (array_key_exists('grupo_secuencia', $data)) {
            $data['grupo_secuencia'] = ZonasDeNumeracion::normalizar($data['grupo_secuencia']);
        }

        // Las pruebas montan `tiendas` a mano: sin la columna, se ignora.
        foreach (['visible_publico', 'nombre_publico', 'maps_url', 'horario', 'grupo_secuencia'] as $col) {
            if (array_key_exists($col, $data) && ! Esquema::columna('tiendas', $col)) unset($data[$col]);
        }

        return $data;
    }

    /**
     * Solo puede haber una fábrica y una sede de independientes a la vez:
     * ~50 sitios del backend asumen exactamente una de cada una con
     * firstOrFail()/->value('id'), sin ningún candado real hasta ahora.
     */
    private function asegurarUnicidad(array $data, ?int $exceptoId = null): void
    {
        if (! empty($data['es_fabrica'])) {
            Tienda::where('es_fabrica', true)
                ->when($exceptoId, fn($q) => $q->where('id', '!=', $exceptoId))
                ->update(['es_fabrica' => false]);
        }
        if (! empty($data['es_independientes'])) {
            Tienda::where('es_independientes', true)
                ->when($exceptoId, fn($q) => $q->where('id', '!=', $exceptoId))
                ->update(['es_independientes' => false]);
        }
    }
}
