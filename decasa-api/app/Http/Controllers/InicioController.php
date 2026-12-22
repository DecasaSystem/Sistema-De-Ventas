<?php

namespace App\Http\Controllers;

use App\Services\IndicadoresInicio;
use Illuminate\Http\Request;

/**
 * GET /api/inicio/indicadores — los números del Inicio de cada persona
 * (IndicadoresInicio). Cada sección sale de sus permisos; solo lee.
 */
class InicioController extends Controller
{
    public function indicadores(Request $request)
    {
        return response()->json((new IndicadoresInicio($request->user()))->calcular());
    }
}
