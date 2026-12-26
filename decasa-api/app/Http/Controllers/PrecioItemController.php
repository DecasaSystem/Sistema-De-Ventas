<?php

namespace App\Http\Controllers;

use App\Services\AgentService;
use App\Support\CostosVisibles;
use Illuminate\Http\Request;

class PrecioItemController extends Controller
{
    public function __construct(private AgentService $agent) {}

    /**
     * El cotizador de Nueva orden y Editar orden. Antes bastaba con tener sesión y
     * contestaba la receta entera con sus precios: quien no ve costos recibe solo el
     * precio de venta (CostosVisibles).
     */
    public function calcular(Request $request)
    {
        $usuario = $request->user();
        abort_unless($usuario->puede('cotizador.usar'), 403, 'El cotizador es para quien hace órdenes o cotizaciones.');

        $data = $request->validate([
            'producto_id'       => 'nullable|integer|exists:productos,id',
            'nombre'            => 'required|string|max:200',
            'categoria'         => 'nullable|string|max:100',
            'descripcion'       => 'nullable|string|max:2000',
            'notas_adicionales' => 'nullable|string|max:1000',
            'precio_referencia' => 'nullable|numeric|min:0',
            'precio_base'       => 'nullable|numeric|min:0',
            'largo_cm'          => 'nullable|numeric|min:1|max:2000',
            'ancho_cm'          => 'nullable|numeric|min:1|max:2000',
            'alto_cm'           => 'nullable|numeric|min:1|max:2000',
            'num_puestos'       => 'nullable|integer|min:1|max:20',
            'boceto_url'        => 'nullable|string|max:500',
            'es_restauracion'   => 'nullable|boolean',
            'trabajo'           => 'nullable|string|max:1000',
            'cantidad'          => 'nullable|integer|min:1',
        ]);

        $resultado = $this->agent->calcularPrecioItem($data, $usuario);

        return response()->json(CostosVisibles::ve($usuario)
            ? $resultado + ['ve_costos' => true]
            : CostosVisibles::delCotizador($resultado));
    }
}
