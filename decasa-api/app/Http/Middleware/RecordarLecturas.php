<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mientras se atiende una consulta (GET), la misma pregunta a la base se hace
 * una sola vez. Ver App\Support\Db\RecuerdaLecturas.
 */
class RecordarLecturas
{
    public function handle(Request $request, Closure $next): Response
    {
        $db = $request->isMethodSafe() ? DB::connection() : null;
        if (! $db || ! method_exists($db, 'recordarLecturas')) {
            return $next($request);
        }

        $db->recordarLecturas(true);
        try {
            return $next($request);
        } finally {
            $db->recordarLecturas(false);
        }
    }
}
