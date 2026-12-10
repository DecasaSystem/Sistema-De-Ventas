<?php

namespace App\Http\Controllers;

use App\Models\Tienda;
use App\Support\Esquema;
use App\Support\SedesYHorario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TiendaController extends Controller
{
    public function index()
    {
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

        // Las pruebas montan `tiendas` a mano: sin la columna, se ignora.
        foreach (['visible_publico', 'nombre_publico', 'maps_url', 'horario'] as $col) {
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
