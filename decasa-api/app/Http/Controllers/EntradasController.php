<?php

namespace App\Http\Controllers;

use App\Services\EntradasDePlata;
use App\Services\Finanzas\Periodo;
use App\Services\RangoFechas;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Lo que entra por cada medio de pago y el registro de cada entrada (usuario,
 * 2027-01-02). Las dos puertas dan lo mismo (EntradasDePlata); cambia quién
 * entra y cómo se escogen las fechas.
 *
 *   ?medio=todo|sin_efectivo|efectivo|transferencia|tarjeta|addi|otro
 *   ?tienda_id=  la tienda que recibió la plata
 *   ?pagina=     la 1 trae además los totales (salvo con solo_registro=1)
 *   ?todas=1     sin páginas, para el Excel
 */
class EntradasController extends Controller
{
    /** GET /api/reportes/entradas?periodo=|desde=&hasta= — quien ve Reportes. */
    public function reportes(Request $request)
    {
        $request->validate(['desde' => 'nullable|date_format:Y-m-d', 'hasta' => 'nullable|date_format:Y-m-d']);

        return $this->responder($request, ...RangoFechas::de($request));
    }

    /** GET /api/finanzas/entradas?mes=YYYY-MM — quien tiene Finanzas. */
    public function finanzas(Request $request)
    {
        $mes = $request->query('mes');
        [$desde, $hasta] = Periodo::limites(Periodo::valido($mes) ? $mes : Periodo::mesActual());

        return $this->responder($request, $desde->toDateString(), $hasta->toDateString());
    }

    private function responder(Request $request, string $desde, string $hasta)
    {
        $data = $request->validate([
            'medio'         => ['nullable', Rule::in(EntradasDePlata::FILTROS)],
            'tienda_id'     => 'nullable|integer',
            'pagina'        => 'nullable|integer|min:1',
            'solo_registro' => 'nullable|boolean',
            'todas'         => 'nullable|boolean',
        ]);
        $tienda = isset($data['tienda_id']) ? (int) $data['tienda_id'] : null;
        $medio  = $data['medio'] ?? 'todo';
        $pagina = (int) ($data['pagina'] ?? 1);

        if ($request->boolean('todas')) {
            return response()->json(['filas' => EntradasDePlata::todas($desde, $hasta, $tienda, $medio)]);
        }

        return response()->json([
            'resumen'  => $pagina === 1 && ! $request->boolean('solo_registro')
                ? EntradasDePlata::resumen($desde, $hasta, $tienda)
                : null,
            'registro' => EntradasDePlata::registro($desde, $hasta, $tienda, $medio, $pagina),
        ]);
    }
}
