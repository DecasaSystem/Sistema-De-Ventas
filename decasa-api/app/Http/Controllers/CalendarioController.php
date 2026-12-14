<?php

namespace App\Http\Controllers;

use App\Services\RangoFechas;
use App\Support\CalendarioNegocio;
use Illuminate\Http\Request;

/**
 * GET /api/calendario?desde=&hasta=&tienda_id=
 *
 * Los días cerrados de un rango (con el porqué) y el horario que vale, para que
 * Nueva orden, Citas, Visitas y Despacho avisen antes de escoger un día que no
 * se abre. Solo días y horas: nada privado, lo lee cualquiera con sesión.
 * La regla está en `App\Support\CalendarioNegocio`.
 */
class CalendarioController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'desde'     => 'nullable|date',
            'hasta'     => 'nullable|date',
            'tienda_id' => 'nullable|integer',
        ]);

        $desde = substr($data['desde'] ?? RangoFechas::hoyTexto(), 0, 10);
        $hasta = substr($data['hasta'] ?? RangoFechas::hoy()->addDays(120)->toDateString(), 0, 10);
        $tienda = isset($data['tienda_id']) ? (int) $data['tienda_id'] : null;

        return response()->json([
            'desde'    => $desde,
            'hasta'    => $hasta,
            'cerrados' => (object) CalendarioNegocio::cerradosEntre($desde, $hasta, $tienda),
            'horario'  => CalendarioNegocio::horarioDe($tienda),
        ]);
    }

    /**
     * GET /api/calendario/fecha-sugerida?tipos[]=sofas&tipos[]=comedores
     *
     * Para cuándo se puede prometer lo que va al taller: los días que tarda el
     * tipo de mueble (Gestión → Ajustes → Taller) más lo que espera en su paso
     * más cargado, en días abiertos. Sin plantilla con días: `sugerida` null.
     */
    public function fechaSugerida(Request $request)
    {
        // muebles[] (2026-12-14): con producto y medida, para descontar lo que
        // ya hay en Prefabricados. tipos[] sigue valiendo (app vieja).
        $data = $request->validate([
            'tipos'                  => 'required_without:muebles|array|max:30',
            'tipos.*'                => 'string|max:40',
            'muebles'                => 'nullable|array|max:30',
            'muebles.*.tipo'         => 'required|string|max:40',
            'muebles.*.producto_id'  => 'nullable|integer',
            'muebles.*.medida'       => 'nullable|string|max:50',
            'muebles.*.cantidad'     => 'nullable|integer|min:1|max:9999',
        ]);
        $muebles = ! empty($data['muebles'])
            ? \App\Support\PlantillasTaller::conPrefabricados($data['muebles'])
            : $data['tipos'];

        return response()->json(['sugerida' => \App\Support\PlantillasTaller::fechaSugerida($muebles)]);
    }
}
