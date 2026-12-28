<?php

namespace App\Http\Middleware;

use App\Models\Usuario;
use App\Services\SegundoPaso;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A quien le toca el segundo paso y ya se le acabó el plazo no se le contesta
 * nada hasta que lo active: solo salir, saber quién es, sus sesiones y activarlo.
 * La pantalla muestra lo mismo; esto es para quien no pase por ella.
 */
class PedirSegundoPaso
{
    private const LIBRES = ['api/auth/me', 'api/auth/logout', 'api/auth/dos-pasos', 'api/auth/dos-pasos/*', 'api/auth/sesiones', 'api/auth/sesiones/*'];

    public function handle(Request $request, Closure $next): Response
    {
        $u = $request->user();
        if ($u instanceof Usuario && SegundoPaso::vencido($u) && ! $request->is(...self::LIBRES)
            // Al cerrar sesión se quitan los avisos de ese aparato.
            && ! ($request->isMethod('delete') && $request->is('api/push/subscribe'))) {
            return response()->json([
                'message'            => 'Para seguir, activa el código para entrar.',
                'falta_segundo_paso' => true,
            ], 403);
        }

        return $next($request);
    }
}
