<?php

namespace App\Http\Controllers;

use App\Support\Esquema;
use App\Support\SesionesAbiertas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Configuración → Seguridad → Mis sesiones. Cada quien ve y cierra solo las
 * suyas: todo sale de `$request->user()->tokens()`.
 */
class SesionesController extends Controller
{
    /** GET /api/auth/sesiones */
    public function index(Request $request)
    {
        $yo   = $request->user();
        $esta = $this->esta($request);

        return response()->json([
            'sesiones' => SesionesAbiertas::de($yo)->map(fn ($s) => [
                'id'         => $s->id,
                // Las de antes de este cambio no dicen de qué aparato son.
                'aparato'    => $s->name === 'decasa-token' ? null : $s->name,
                'actual'     => $s->id === $esta,
                'entro'      => $s->created_at?->toIso8601String(),
                'ultimo_uso' => ($s->last_used_at ?? $s->created_at)?->toIso8601String(),
                'se_cierra'  => SesionesAbiertas::seCierra($s, $yo)->toIso8601String(),
            ])->sortByDesc('actual')->values(),
            'dias_sin_uso' => SesionesAbiertas::diasSinUso($yo),
            // Quienes tienen permiso de abrir su sesión solos (perfiles
            // alternos): cerrar un aparato de ellos no basta, se vuelve a abrir.
            'cuentas' => $this->hayAutorizados() ? DB::table('perfiles_alternos as p')
                ->join('usuarios as u', 'u.id', '=', 'p.usuario_id')
                ->where('p.alterno_id', $yo->id)->whereNotNull('p.autorizado_at')
                ->orderBy('u.nombre')->get(['u.id', 'u.nombre']) : [],
        ]);
    }

    /** DELETE /api/auth/sesiones/{id} */
    public function cerrar(Request $request, int $id)
    {
        if ($id === $this->esta($request)) {
            return response()->json(['message' => 'Esta es la sesión que estás usando. Para salir de aquí usa Cerrar sesión.'], 422);
        }
        $sesion = $request->user()->tokens()->whereKey($id)->first();
        // Ya no está (venció o se cerró desde otro lado): es lo que se quería.
        if ($sesion) SesionesAbiertas::cerrar($sesion);

        return response()->json(['ok' => true]);
    }

    /** DELETE /api/auth/sesiones — todas menos la que se está usando. */
    public function cerrarLasDemas(Request $request)
    {
        $yo = $request->user();
        // La misma puerta de cuando cambia la contraseña: también retira el
        // permiso a los perfiles alternos, o ellos la volverían a abrir.
        $yo->cortarAccesos($yo->currentAccessToken());

        return response()->json(['ok' => true]);
    }

    /** DELETE /api/auth/sesiones/cuentas/{usuarioId} — que ya no le abra la sesión sola. */
    public function quitarCuenta(Request $request, int $usuarioId)
    {
        if ($this->hayAutorizados()) {
            DB::table('perfiles_alternos')->where('usuario_id', $usuarioId)->where('alterno_id', $request->user()->id)
                ->update(['autorizado_at' => null, 'updated_at' => now()]);
        }

        return response()->json(['ok' => true]);
    }

    private function esta(Request $request): ?int
    {
        $s = $request->user()->currentAccessToken();

        return $s instanceof PersonalAccessToken ? (int) $s->getKey() : null;
    }

    private function hayAutorizados(): bool
    {
        return Esquema::tabla('perfiles_alternos') && Esquema::columna('perfiles_alternos', 'autorizado_at');
    }
}
