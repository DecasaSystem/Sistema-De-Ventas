<?php

namespace App\Http\Controllers;

use App\Services\RangoFechas;
use App\Services\TableroDireccion;
use Illuminate\Http\Request;

/**
 * Los números ya no van en el Inicio (usuario, 2026-12-23: "eso va en
 * reportes", y el vendedor no ve el total de su tienda). Lo de la tienda y lo
 * general está en Reportes → Tablero (GET /reportes/tablero); lo de cada
 * vendedor, en sus estadísticas (GET /stats/me, `pendientes`).
 */
class InicioController extends Controller
{
    /**
     * GET /api/inicio/indicadores. Queda para la app vieja que siga abierta en
     * algún celular: responde sin secciones y el Inicio no pinta nada.
     */
    public function indicadores(Request $request)
    {
        return response()->json(['hoy' => RangoFechas::hoyTexto(), 'secciones' => []]);
    }

    /**
     * GET /api/reportes/tablero/correo: quién recibe el resumen por correo, de
     * entre las personas que ven Reportes y tienen correo.
     */
    public function correo(Request $request)
    {
        $elegidos = TableroDireccion::destinatarios();
        $personas = \App\Models\Usuario::where('activo', true)->whereNotNull('email')->orderBy('nombre')->get()
            ->filter(fn ($u) => $u->puede('reportes.ver'))
            ->map(fn ($u) => ['id' => $u->id, 'nombre' => $u->nombre, 'email' => $u->email, 'recibe' => in_array($u->id, $elegidos, true)])
            ->values();

        return response()->json(['personas' => $personas, 'puede_cambiar' => $request->user()->rol === 'supervisor']);
    }

    /** PUT /api/reportes/tablero/correo {usuarios: [ids]}. Lo cambia un supervisor. */
    public function guardarCorreo(Request $request)
    {
        if ($request->user()->rol !== 'supervisor') {
            return response()->json(['message' => 'Quién recibe el resumen lo escoge un supervisor.'], 403);
        }
        $data = $request->validate(['usuarios' => 'present|array|max:50', 'usuarios.*' => 'integer|exists:usuarios,id']);
        TableroDireccion::definirDestinatarios($data['usuarios']);

        return $this->correo($request);
    }

    /** GET /api/reportes/tablero (solo quien ve Reportes: lo frena la ruta). */
    public function tablero(Request $request)
    {
        return response()->json((new TableroDireccion($request->user()))->tablero());
    }
}
