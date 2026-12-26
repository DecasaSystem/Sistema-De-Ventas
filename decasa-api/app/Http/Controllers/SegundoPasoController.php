<?php

namespace App\Http\Controllers;

use App\Jobs\AvisarIntentosDeEntrada;
use App\Models\Usuario;
use App\Services\NotificacionService;
use App\Services\SegundoPaso;
use App\Support\FrenoDeEntrada;
use App\Support\RangoDeUsuarios;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Configuración → Seguridad → Código para entrar. Entrar con el código va en
 * AuthController::segundoPaso; las reglas, en App\Services\SegundoPaso.
 */
class SegundoPasoController extends Controller
{
    /** Recién entró: acaba de escribir la contraseña, no se le pide otra vez. */
    private const MINUTOS_RECIEN = 15;

    /** GET /api/auth/dos-pasos */
    public function index(Request $request)
    {
        $yo = $request->user();

        return response()->json(SegundoPaso::estado($yo) + [
            'respaldos'  => SegundoPaso::activo($yo) ? SegundoPaso::quedan($yo) : 0,
            'aparatos'   => SegundoPaso::activo($yo) ? SegundoPaso::aparatos($yo) : [],
            'pide_clave' => ! SegundoPaso::activo($yo) && ! $this->recienEntro($request),
        ]);
    }

    /**
     * POST /api/auth/dos-pasos/preparar — el QR para activarlo o para pasarlo a
     * otro celular. Con la sesión abierta no basta: en un celular ajeno en la
     * mano, cualquiera pondría su propia app. Si ya lo tiene, un código de los
     * de ahora; si no, la contraseña.
     */
    public function preparar(Request $request)
    {
        $data = $request->validate(['password' => 'nullable|string|max:200', 'codigo' => 'nullable|string|max:20']);
        $yo   = $request->user();
        abort_unless(SegundoPaso::prendido(), 422, 'El código para entrar no está disponible todavía.');

        if (SegundoPaso::activo($yo)) {
            $this->exigirCodigo($yo, (string) ($data['codigo'] ?? ''));
        } elseif (! $this->recienEntro($request)) {
            $this->frenando('mi-cuenta:' . $yo->id, $yo, 'password', 'La contraseña no es correcta.',
                fn () => Hash::check((string) ($data['password'] ?? ''), (string) $yo->password));
        }

        return response()->json(SegundoPaso::preparar($yo));
    }

    /** POST /api/auth/dos-pasos/activar */
    public function activar(Request $request)
    {
        $data = $request->validate([
            'preparacion' => 'required|string|max:2000', 'codigo' => 'required|string|max:20', 'confiar' => 'boolean',
        ]);
        $yo     = $request->user();
        $cambia = SegundoPaso::activo($yo);

        $respaldos = SegundoPaso::activar($yo, $data['preparacion'], $data['codigo']);
        if (! $respaldos) {
            return response()->json([
                'message' => 'Ese código no es. Escribe el que muestra la app en este momento; si sigue igual, revisa que la hora del celular esté en automático o empieza de nuevo.',
            ], 422);
        }
        if (! $cambia) RangoDeUsuarios::anotar($yo, $yo, ['dos_pasos' => [false, true]]);
        $this->avisar($yo, $cambia ? 'Cambió el celular de tus códigos para entrar.' : 'Se activó el código para entrar a tu cuenta.');

        return response()->json([
            'respaldos' => $respaldos,
            'confianza' => ($data['confiar'] ?? false) ? SegundoPaso::confiar($yo) : null,
            'estado'    => SegundoPaso::estado($yo),
        ]);
    }

    /** POST /api/auth/dos-pasos/respaldos — códigos de respaldo nuevos; los de antes dejan de servir. */
    public function respaldos(Request $request)
    {
        $yo = $request->user();
        abort_unless(SegundoPaso::activo($yo), 422, 'Primero activa el código para entrar.');
        $this->exigirCodigo($yo, (string) $request->input('codigo'));

        return response()->json(['respaldos' => SegundoPaso::cambiarRespaldos($yo)]);
    }

    /** DELETE /api/auth/dos-pasos — solo a quien no le toca tenerlo. */
    public function quitarMio(Request $request)
    {
        $yo = $request->user();
        abort_unless(SegundoPaso::activo($yo), 422, 'No lo tienes activado.');
        abort_if(SegundoPaso::obligatorio($yo), 422, 'Tu cuenta mueve dinero o permisos: el código es obligatorio. Si cambiaste de celular, usa "Cambiar de celular".');
        $this->exigirCodigo($yo, (string) $request->input('codigo'));
        SegundoPaso::quitar($yo);

        return response()->json(['estado' => SegundoPaso::estado($yo)]);
    }

    /** DELETE /api/auth/dos-pasos/aparatos — en todos se vuelve a pedir el código. */
    public function olvidarAparatos(Request $request)
    {
        SegundoPaso::olvidarAparatos($request->user());

        return response()->json(['ok' => true]);
    }

    /**
     * DELETE /api/usuarios/{id}/dos-pasos — perdió el celular y los códigos de
     * respaldo. Lo hace quien le puede cambiar la contraseña. Cierra sus
     * sesiones, y si le toca tenerlo se lo pide apenas entre.
     */
    public function quitarA(Request $request, int $id)
    {
        $quien = $request->user();
        $a     = Usuario::findOrFail($id);
        if ($quien->id === $a->id) {
            return response()->json(['message' => 'El tuyo se cambia en Configuración → Seguridad.'], 422);
        }
        if ($porQue = RangoDeUsuarios::porQueNoPuede($quien, $a)) {
            return response()->json(['message' => $porQue], 403);
        }
        abort_unless(SegundoPaso::activo($a), 422, 'No lo tiene activado.');

        SegundoPaso::quitar($a, sinPlazo: true);
        $a->cortarAccesos();
        RangoDeUsuarios::anotar($quien, $a, ['dos_pasos' => [true, false]]);
        $this->avisar($a, "{$quien->nombre} te quitó el código para entrar.");

        return response()->json(['message' => 'Listo. Se cerraron sus sesiones y podrá activarlo con el celular nuevo al entrar.']);
    }

    private function exigirCodigo(Usuario $yo, string $codigo): void
    {
        $this->frenando('codigo-mio:' . $yo->id, $yo, 'codigo', 'Ese código no es o ya se usó. Espera el siguiente y escríbelo.',
            fn () => SegundoPaso::revisar($yo, $codigo) !== null);
    }

    /** El mismo freno de la entrada: 5 fallos y a esperar. */
    private function frenando(string $llave, Usuario $yo, string $campo, string $falla, callable $revisar): void
    {
        $freno = FrenoDeEntrada::apartar($llave, substr(hash('sha256', (string) $yo->password), 0, 12));
        if ($freno['espera'] > 0) {
            throw new HttpResponseException(response()->json([
                'message' => 'Demasiados intentos. Espera ' . FrenoDeEntrada::enPalabras($freno['espera']) . ' y vuelve a intentar.',
                'espera'  => $freno['espera'],
            ], 429));
        }
        if (! $revisar()) {
            if ($freno['fallos'] === FrenoDeEntrada::INTENTOS) AvisarIntentosDeEntrada::dispatch($yo->id, $campo === 'codigo');
            throw new HttpResponseException(response()->json([
                'message' => $falla . FrenoDeEntrada::loQueSigue($freno['fallos']), 'errors' => [$campo => [$falla]],
            ], 422));
        }
        FrenoDeEntrada::soltar($llave);
    }

    /**
     * ¿Escribió la contraseña hace un momento en esta sesión? La que abrió sola
     * otra cuenta (perfiles alternos) no cuenta: ahí nadie escribió la suya.
     */
    private function recienEntro(Request $request): bool
    {
        $s = $request->user()->currentAccessToken();

        return $s instanceof PersonalAccessToken
            && ! str_contains((string) $s->name, AuthController::ABIERTA_DESDE)
            && $s->created_at?->gt(now()->subMinutes(self::MINUTOS_RECIEN));
    }

    private function avisar(Usuario $a, string $que): void
    {
        try {
            NotificacionService::crear('cuenta_cambiada', 'Cambió cómo entras al programa',
                "{$que} Si no fuiste tú, avísale al super admin.", [], $a->id, true);
        } catch (\Throwable $e) {
            \Log::warning('[seguridad] No se pudo avisar el segundo paso', ['usuario' => $a->id, 'error' => $e->getMessage()]);
        }
    }
}
