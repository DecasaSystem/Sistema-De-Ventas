<?php

namespace App\Http\Middleware;

use App\Support\UrlDeArchivo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Los enlaces de fotos y archivos que manda la app tienen que ser de los que se
 * subieron desde ella (ver App\Support\UrlDeArchivo).
 *
 * Se mira por el NOMBRE del campo y en toda la API, no ruta por ruta: son más de
 * sesenta sitios y el próximo se olvidaría. Un campo nuevo que termine en
 * `_url`, `fotos`, `bocetos`… queda cubierto solo; si guarda un enlace de verdad
 * a otro sitio (un mapa, un chat), se agrega a SON_ENLACES.
 */
class SoloArchivosNuestros
{
    private const CAMPOS = '/(^|_)(urls?|url_\d+|fotos?|bocetos?|soportes?|imagenes|imagen)$/';

    /** Enlaces a otros sitios. La app los abre con `utils/enlaceSeguro.js`. */
    private const SON_ENLACES = ['whatsapp_url', 'contacto_url', 'maps_url', 'pdf_url'];

    /**
     * Lo que no pasa por aquí: el respaldo de la orden a medio hacer (solo lo ve
     * quien lo escribió y al crear la orden sí se revisa), el registro de
     * errores, el chat con el asistente (no guarda la foto) y lo que mandan los
     * agentes de WhatsApp e Instagram con su propio token: allá una foto puede
     * ser de Meta, y rechazarla perdería el aviso del cliente.
     */
    private const RUTAS_LIBRES = ['api/borradores-en-curso/*', 'api/errores-front', 'api/agent/chat', 'api/broadcasting/*',
        'api/redes/webhook', 'api/agentes/*'];

    /** Cada uno de otro sitio cuesta una consulta: tope para que no se use de martillo. */
    private const MAX_DE_ANTES = 60;

    public function handle(Request $request, Closure $next)
    {
        if ($request->isMethodSafe() || $request->is(...self::RUTAS_LIBRES)) return $next($request);

        $ajenos = [];
        $this->buscar($request->input(), '', false, $ajenos);
        // Más de los que cabe en una orden vieja no se van a buscar uno por uno.
        if (! $ajenos || (count($ajenos) <= self::MAX_DE_ANTES && UrlDeArchivo::yaEstaban(array_values($ajenos)))) return $next($request);

        // Si esto sale con personas trabajando normal, hay una pantalla que manda
        // un enlace que no se contempló: ARCHIVOS_SOLO_NUESTROS=false lo suelta.
        Log::warning('[archivo-ajeno] Se rechazó un enlace que no es de nuestra cuenta', [
            'ruta'    => $request->method() . ' ' . $request->path(),
            'usuario' => $request->user()?->id,
            'campos'  => array_map(fn ($u) => mb_substr((string) (parse_url($u, PHP_URL_HOST) ?: $u), 0, 80), $ajenos),
        ]);

        return response()->json([
            'message' => 'Una foto o archivo no se subió desde la app. Quítalo y vuelve a adjuntarlo.',
            'errors'  => array_map(fn () => ['Este archivo no se subió desde la app. Vuelve a adjuntarlo.'], $ajenos),
        ], 422);
    }

    /** Recorre lo que llegó; `$esArchivo`: estamos dentro de un campo de archivos. */
    private function buscar(array $datos, string $ruta, bool $esArchivo, array &$ajenos): void
    {
        foreach ($datos as $clave => $valor) {
            $aqui  = $ruta === '' ? (string) $clave : "{$ruta}.{$clave}";
            $campo = is_int($clave) || ctype_digit((string) $clave)
                ? $esArchivo
                : (preg_match(self::CAMPOS, (string) $clave) && ! in_array($clave, self::SON_ENLACES, true));

            if (is_array($valor)) {
                $this->buscar($valor, $aqui, $campo, $ajenos);
            } elseif ($campo && is_string($valor) && preg_match('#[:/\\\\]#', $valor) && ! UrlDeArchivo::esNuestro($valor)) {
                // Sin ":" ni barras no es un enlace (una clave, un "1"): no lleva a ninguna parte.
                $ajenos[$aqui] = $valor;
            }
        }
    }
}
