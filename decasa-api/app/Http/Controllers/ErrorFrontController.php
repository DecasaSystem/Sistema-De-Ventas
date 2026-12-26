<?php

namespace App\Http\Controllers;

use App\Support\RutaParaElLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * POST /api/errores-front
 *
 * Los errores que pasan en la app (sobre todo en el PWA del celular) y que
 * nadie veía. El 2026-11-30 el usuario contó que en el celular le salían
 * errores que en el computador no, al asignar fechas de entrega y en otros
 * sitios que no recordaba: no había cómo saber cuáles eran. La app los junta
 * (utils/registroErrores.js) y los manda en tanda; aquí solo se escriben en el
 * log, que en Render va a la pestaña Logs con la etiqueta "[front]".
 *
 * Es pública a propósito: lo que falla antes de entrar o justo cuando la
 * sesión se cae (un 401) también tiene que llegar. Si viene con token, se
 * anota quién era. Todo se recorta: es texto que manda el navegador.
 */
class ErrorFrontController extends Controller
{
    private const MAX_POR_TANDA = 50;

    public function store(Request $request)
    {
        $errores = $request->input('errores');
        if (! is_array($errores)) {
            return response()->json(['message' => 'Faltan los errores.'], 422);
        }

        $usuario = auth('sanctum')->user();
        $quien = $usuario ? ['usuario_id' => $usuario->id, 'usuario' => $usuario->nombre] : ['usuario_id' => null];

        foreach (array_slice($errores, 0, self::MAX_POR_TANDA) as $e) {
            if (! is_array($e)) continue;
            Log::warning('[front] ' . $this->texto($e['tipo'] ?? 'error', 40) . ': ' . $this->texto($e['mensaje'] ?? '', 300), $quien + [
                'veces'       => max(1, min(999, (int) ($e['veces'] ?? 1))),
                'cuando'      => $this->texto($e['cuando'] ?? '', 40),
                'ruta'        => $this->sinQuery($e['ruta'] ?? ''),
                'peticion'    => $this->texto($e['peticion'] ?? '', 200),
                'status'      => isset($e['status']) ? (int) $e['status'] : null,
                'codigo'      => $this->texto($e['codigo'] ?? '', 40),
                'silenciosa'  => (bool) ($e['silenciosa'] ?? false),
                'pila'        => $this->texto($e['pila'] ?? '', 1500),
                'version'     => $this->texto($e['version'] ?? '', 20),
                'instalada'   => (bool) ($e['instalada'] ?? false),
                'en_linea'    => (bool) ($e['en_linea'] ?? true),
                'red'         => $this->texto($e['red'] ?? '', 20),
                'abierta_min' => isset($e['abierta_min']) ? (int) $e['abierta_min'] : null,
                'volvio_seg'  => isset($e['volvio_seg']) ? (int) $e['volvio_seg'] : null,
                'perfil'      => isset($e['perfil']) ? (int) $e['perfil'] : null,
                'navegador'   => $this->texto($e['navegador'] ?? $request->userAgent() ?? '', 250),
            ]);
        }

        return response()->json(['ok' => true]);
    }

    private function texto($valor, int $max): string
    {
        if (! is_scalar($valor)) return '';
        return Str::limit(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $valor) ?? ''), $max, '…');
    }

    /** Sin "?…": ahí pueden ir búsquedas con nombres o teléfonos de clientes. */
    private function sinQuery($ruta): string
    {
        return $this->texto(RutaParaElLog::limpia(strtok((string) (is_scalar($ruta) ? $ruta : ''), '?') ?: ''), 200);
    }
}
