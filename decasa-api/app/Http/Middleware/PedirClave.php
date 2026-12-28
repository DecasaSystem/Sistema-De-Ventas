<?php

namespace App\Http\Middleware;

use App\Support\ClaveReciente;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** `clave` en una ruta: hay que haber escrito la contraseña hace poco. Ver ClaveReciente. */
class PedirClave
{
    public function handle(Request $request, Closure $next): Response
    {
        ClaveReciente::exigir($request);

        return $next($request);
    }
}
