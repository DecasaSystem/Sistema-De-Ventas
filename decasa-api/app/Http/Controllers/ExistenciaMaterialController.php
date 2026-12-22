<?php

namespace App\Http\Controllers;

use App\Models\Material;
use App\Services\Materiales\ConsumoMateriales;
use App\Services\Materiales\MovimientoMaterial;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Existencias de materias primas: Costos → Materiales → Existencias (auditoría ERP, Fase 2;
 * usuario 2026-12-22). Lo lee y lo mueve quien maneja Materiales (acceso a Costos o ebanista);
 * prender o apagar lo automático, solo un supervisor.
 *
 * Las cuentas viven en Services/Materiales (MovimientoMaterial: entradas, salidas, conteos y el
 * costo promedio; ConsumoMateriales: lo que aparta y descuenta Producción por la receta).
 */
class ExistenciaMaterialController extends Controller
{
    /** GET /api/materiales/existencias — los que llevan existencias, con lo libre y el valor. */
    public function index(Request $request)
    {
        $materiales = Material::query()
            ->where('lleva_existencias', true)
            ->when(\App\Support\Esquema::columna('materiales', 'archivado_at'), fn ($q) => $q->whereNull('archivado_at'))
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'unidad', 'precio_unitario', 'color', 'existencia', 'apartado', 'costo_promedio', 'stock_minimo'])
            ->map(fn (Material $m) => $this->fila($m));

        return response()->json([
            'materiales' => $materiales,
            'automatico' => ConsumoMateriales::activo(),
            'resumen'    => [
                'materiales' => $materiales->count(),
                'valor'      => round($materiales->sum('valor'), 2),
                'bajo_minimo'=> $materiales->where('bajo_minimo', true)->count(),
                'sin_costo'  => $materiales->filter(fn ($m) => $m['costo_promedio'] === null && $m['existencia'] > 0)->count(),
            ],
        ]);
    }

    /** PATCH /api/materiales/{material}/existencias — llevarle o no existencias y su mínimo. */
    public function configurar(Request $request, Material $material)
    {
        $data = $request->validate([
            'lleva_existencias' => 'sometimes|boolean',
            'stock_minimo'      => 'sometimes|nullable|numeric|min:0',
        ]);

        // Dejar de llevarlas con material apartado por piezas en el taller las dejaría colgadas.
        if (array_key_exists('lleva_existencias', $data) && ! $data['lleva_existencias'] && (float) $material->apartado > 0.0001) {
            return response()->json(['message' => 'Tiene material apartado por piezas que están en el taller. Espera a que se terminen o se cancelen.'], 422);
        }

        $material->forceFill($data)->save();

        return response()->json($this->fila($material->fresh()));
    }

    /** POST /api/materiales/{material}/movimientos — entrada, salida o conteo a mano. */
    public function mover(Request $request, Material $material)
    {
        $data = $request->validate([
            'tipo'           => 'required|in:entrada,salida,conteo',
            'cantidad'       => 'required|numeric|min:0',
            'costo_unitario' => 'nullable|numeric|min:0',
            'motivo'         => 'nullable|string|max:200',
            'orden_id'       => 'nullable|integer|exists:ordenes,id',
        ], [
            'tipo.in' => 'Escoge entrada, salida o conteo.',
        ]);

        if (! $material->lleva_existencias) {
            return response()->json(['message' => 'Este material no lleva existencias. Préndelas primero.'], 422);
        }
        if ($data['tipo'] !== 'conteo' && (float) $data['cantidad'] <= 0) {
            return response()->json(['message' => 'La cantidad tiene que ser mayor que cero.'], 422);
        }
        if (in_array($data['tipo'], ['salida', 'conteo'], true) && trim((string) ($data['motivo'] ?? '')) === '') {
            return response()->json(['message' => $data['tipo'] === 'salida' ? 'Di para qué salió.' : 'Di por qué se cuenta (ej. conteo de fin de mes).'], 422);
        }

        $extra = ['orden_id' => $data['orden_id'] ?? null];
        $mov = match ($data['tipo']) {
            'entrada' => MovimientoMaterial::entrada($material->id, (float) $data['cantidad'], isset($data['costo_unitario']) ? (float) $data['costo_unitario'] : null, $data['motivo'] ?? null, $extra),
            'salida'  => MovimientoMaterial::salida($material->id, (float) $data['cantidad'], $data['motivo'], $extra),
            'conteo'  => MovimientoMaterial::conteo($material->id, (float) $data['cantidad'], $data['motivo'], $extra),
        };

        return response()->json(['movimiento' => $mov, 'material' => $this->fila($material->fresh())]);
    }

    /** GET /api/materiales/{material}/movimientos — el libro del material, lo más nuevo primero. */
    public function movimientos(Material $material)
    {
        $movs = DB::table('material_movimientos as mm')
            ->leftJoin('ordenes as o', 'o.id', '=', 'mm.orden_id')
            ->where('mm.material_id', $material->id)
            ->orderByDesc('mm.id')
            ->limit(200)
            ->get(['mm.*', 'o.numero_orden', 'o.serie', 'o.serie_numero']);

        $apartado = DB::table('material_reservas as r')
            ->leftJoin('orden_items as oi', 'oi.id', '=', 'r.orden_item_id')
            ->leftJoin('ordenes as o', 'o.id', '=', 'oi.orden_id')
            ->where('r.material_id', $material->id)
            ->where('r.estado', 'apartada')
            ->orderBy('r.id')
            ->get(['r.id', 'r.cantidad', 'r.detalle', 'r.produccion_id', 'o.id as orden_id', 'o.numero_orden', 'o.serie', 'o.serie_numero']);

        return response()->json([
            'material'    => $this->fila($material),
            'movimientos' => $movs,
            'apartado'    => $apartado,
        ]);
    }

    /** PUT /api/materiales/consumo-automatico — prender o apagar lo que mueve Producción (supervisor). */
    public function automatico(Request $request)
    {
        $data = $request->validate(['activo' => 'required|boolean']);
        $soltadas = ConsumoMateriales::definir((bool) $data['activo']);

        return response()->json(['automatico' => (bool) $data['activo'], 'soltadas' => $soltadas]);
    }

    private function fila(Material $m): array
    {
        $existencia = round((float) $m->existencia, 4);
        $apartado   = round((float) $m->apartado, 4);
        $promedio   = $m->costo_promedio !== null ? (float) $m->costo_promedio : null;
        $minimo     = $m->stock_minimo !== null ? (float) $m->stock_minimo : null;
        $libre      = round($existencia - $apartado, 4);

        return [
            'id'              => $m->id,
            'nombre'          => $m->nombre,
            'unidad'          => $m->unidad,
            'color'           => $m->color,
            'precio_unitario' => (float) $m->precio_unitario,
            'existencia'      => $existencia,
            'apartado'        => $apartado,
            'libre'           => $libre,
            'costo_promedio'  => $promedio,
            'stock_minimo'    => $minimo,
            // Valor a costo promedio (o al precio de la receta si nunca entró con costo)
            'valor'           => round(max(0, $existencia) * ($promedio ?? (float) $m->precio_unitario), 2),
            'bajo_minimo'     => $minimo !== null && $libre < $minimo,
        ];
    }
}
