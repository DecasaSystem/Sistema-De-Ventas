<?php

namespace App\Http\Controllers;

use App\Models\Usuario;
use App\Services\InvitarCuenta;
use App\Services\NotificacionService;
use App\Support\RangoDeUsuarios;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Trabajadores → ficha → Invitar. Aceptarla va en AuthController (abre la
 * sesión como cualquier entrada); las reglas, en App\Services\InvitarCuenta.
 */
class InvitacionCuentaController extends Controller
{
    /** POST /api/usuarios/{id}/invitacion { correo } — manda una nueva; la anterior deja de servir. */
    public function store(Request $request, int $id)
    {
        $a     = Usuario::findOrFail($id);
        $quien = $request->user();
        if ($porQue = $this->porQueNo($quien, $a)) return $porQue;

        $data = $request->validate([
            'correo' => ['required', 'email', 'max:200', Rule::unique('usuarios', 'email')->ignore($a->id)],
        ], [
            'correo.required' => 'Escribe el correo de la persona.',
            'correo.email'    => 'Ese correo no está bien escrito.',
            'correo.unique'   => 'Ese correo ya lo usa otra persona en el programa.',
        ]);

        try {
            InvitarCuenta::invitar($a, $data['correo'], $quien, AnexoGarantiaController::baseApp($request));
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'No se pudo enviar el correo. Revisa que esté bien escrito e intenta de nuevo.'], 502);
        }

        // Es cambiarle con qué entra: que se entere por donde entra hoy.
        if ($quien->id !== $a->id && mb_strtolower($data['correo']) !== mb_strtolower((string) $a->email)) {
            NotificacionService::crear('cuenta_cambiada', 'Te invitaron a entrar con tu correo',
                "{$quien->nombre} te mandó una invitación a {$data['correo']}. Ábrela desde ese correo. Si no es tuyo, avísale al super admin.",
                [], $a->id, true);
        }

        return response()->json(['message' => "Invitación enviada a {$data['correo']}."] + InvitarCuenta::estado($a->unsetRelation('invitacionViva')));
    }

    /** DELETE /api/usuarios/{id}/invitacion */
    public function destroy(Request $request, int $id)
    {
        $a = Usuario::findOrFail($id);
        if ($porQue = $this->porQueNo($request->user(), $a)) return $porQue;
        InvitarCuenta::anular($a);

        return response()->json(['message' => 'La invitación ya no sirve.'] + InvitarCuenta::estado($a));
    }

    private function porQueNo(Usuario $quien, Usuario $a)
    {
        if ($porQue = RangoDeUsuarios::porQueNoPuede($quien, $a)) return response()->json(['message' => $porQue], 403);
        if (! $a->activo) return response()->json(['message' => "{$a->nombre} está desactivado. Actívalo primero."], 422);
        if ($a->no_usa_programa) {
            return response()->json(['message' => "{$a->nombre} no usa el programa. Quítale esa marca en Editar usuario."], 422);
        }

        return null;
    }
}
