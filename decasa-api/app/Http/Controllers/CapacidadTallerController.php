<?php

namespace App\Http\Controllers;

use App\Support\PlantillasTaller;
use Illuminate\Http\Request;

/**
 * Capacidad del taller por paso, en piezas por semana (auditoría ERP, Fase 2 paso 5; usuario
 * 2026-12-22). Arranca con el ritmo real de las últimas 4 semanas; quien configura el taller la
 * ajusta. Con eso se calcula para cuándo alcanza el taller en Nueva orden.
 */
class CapacidadTallerController extends Controller
{
    /** GET /api/taller/capacidad */
    public function index(Request $request)
    {
        $u = $request->user();
        abort_unless($u->puede('carga_trabajo.ver') || $u->puede('taller.configurar'), 403, 'No tienes acceso al taller.');

        return response()->json([
            'pasos'        => PlantillasTaller::capacidad(),
            'puede_editar' => $u->puede('taller.configurar'),
        ]);
    }

    /** PUT /api/taller/capacidad — { capacidad: { paso: piezas_por_semana } }; en blanco = ritmo real. */
    public function guardar(Request $request)
    {
        abort_unless($request->user()->puede('taller.configurar'), 403, 'Solo un supervisor ajusta la capacidad del taller.');
        $data = $request->validate([
            'capacidad'   => 'present|array|max:100',
            'capacidad.*' => 'nullable|numeric|min:0|max:1000',
        ]);
        PlantillasTaller::definirCapacidad(array_filter($data['capacidad'], fn ($v) => $v !== null));

        return response()->json(['pasos' => PlantillasTaller::capacidad(), 'puede_editar' => true]);
    }
}
