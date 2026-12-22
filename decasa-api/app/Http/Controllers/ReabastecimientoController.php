<?php

namespace App\Http\Controllers;

use App\Services\Reabastecimiento;
use Illuminate\Http\Request;

/**
 * Lo sugerido para reabastecer (auditoría ERP, Fase 2 paso 4; 2026-12-22). Solo sugiere: una
 * persona escoge y lo pasa a una orden de compra o lo manda a producir.
 */
class ReabastecimientoController extends Controller
{
    /** GET /api/compras/sugerido — materiales bajo el mínimo o que no alcanzan (ruta con permiso de Compras). */
    public function materiales()
    {
        return response()->json(Reabastecimiento::materiales());
    }

    /** GET /api/produccion/sugerido — qué fabricar para la Reserva. */
    public function fabricar(Request $request)
    {
        $u = $request->user();
        abort_unless($u->puede('produccion.manejar') || $u->puede('reserva.manejar'), 403, 'Solo quien maneja Producción o la Reserva.');

        return response()->json(Reabastecimiento::fabricar());
    }
}
