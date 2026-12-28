<?php

namespace App\Services;

use App\Mail\InvitacionCuentaMail;
use App\Models\InvitacionCuenta;
use App\Models\Usuario;
use App\Support\CuentaDeGoogle;
use App\Support\Esquema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Pasar a alguien a su correo de verdad, o crearle la cuenta ya con él
 * (usuario, 2026-12-26: muchas cuentas tienen correos inventados y las
 * contraseñas las puso otro).
 *
 * Le llega un enlace a ese correo. Al abrirlo entra con su Google o escribe su
 * propia contraseña, y solo ahí cambia la cuenta: es la MISMA persona, con sus
 * ventas, bonificaciones, nómina y permisos. Hasta que acepte sigue entrando
 * con lo de antes. Al aceptar, el correo y la contraseña viejos dejan de servir
 * y se cierran las sesiones que hubiera (Usuario::cortarAccesos).
 *
 * El enlace sirve una vez, vence, y solo hay uno vivo por persona. Cambiarle el
 * correo o la contraseña por otro lado lo anula.
 */
final class InvitarCuenta
{
    public const DIAS = 7;

    public static function disponible(): bool
    {
        return Esquema::tabla('invitaciones_cuenta') && Esquema::columna('usuarios', 'correo_confirmado_at');
    }

    /** Lanza si no se pudo mandar el correo: la invitación no queda viva. */
    public static function invitar(Usuario $a, string $correo, Usuario $quien, string $app): InvitacionCuenta
    {
        abort_unless(self::disponible(), 422, 'Las invitaciones no están disponibles todavía.');
        self::anular($a);

        $llave = Str::random(48);
        $inv = InvitacionCuenta::create([
            'usuario_id' => $a->id, 'correo' => trim($correo), 'huella' => self::huella($llave),
            'invitado_por_id' => $quien->id, 'vence_at' => now()->addDays(self::DIAS),
        ]);

        try {
            Mail::to($inv->correo)->send(new InvitacionCuentaMail($a->nombre, $quien->nombre, "{$app}/invitacion/{$llave}"));
        } catch (\Throwable $e) {
            $inv->delete();
            throw $e;
        }

        return $inv;
    }

    /** Las que no se han aceptado dejan de servir. */
    public static function anular(Usuario $a): void
    {
        if (self::disponible()) {
            InvitacionCuenta::where('usuario_id', $a->id)->whereNull('aceptada_at')->delete();
        }
    }

    /** La viva de ese enlace, con su persona, o null si no sirve (vencida, usada, anulada, cuenta apagada). */
    public static function deLlave(string $llave): ?InvitacionCuenta
    {
        if (! self::disponible()) return null;
        $inv = InvitacionCuenta::with('usuario')->where('huella', self::huella($llave))
            ->whereNull('aceptada_at')->where('vence_at', '>', now())->first();

        return $inv?->usuario?->activo && ! $inv->usuario->no_usa_programa ? $inv : null;
    }

    /**
     * La acepta: la cuenta queda con ese correo, enlazada a Google si entró con
     * él, y con la contraseña que escribió. Si no escribió ninguna queda con una
     * que nadie conoce: la que le había puesto otro deja de servir.
     *
     * @param array{email:string, sub:string}|null $google
     */
    public static function aceptar(InvitacionCuenta $inv, ?array $google, ?string $clave): Usuario
    {
        if ($google && ! CuentaDeGoogle::mismoCorreo($google['email'], $inv->correo)) {
            throw ValidationException::withMessages(['credential' => [
                "Escogiste {$google['email']}, pero la invitación es para {$inv->correo}. Escoge esa cuenta, o pide que te inviten con la otra.",
            ]]);
        }

        // Como la escribe Google: es la que va a llegar cada vez que entre.
        $correo = $google['email'] ?? $inv->correo;

        return DB::transaction(function () use ($inv, $google, $clave, $correo) {
            // Con la fila bloqueada: dos toques seguidos no la aceptan dos veces.
            $viva = InvitacionCuenta::whereKey($inv->id)->whereNull('aceptada_at')->lockForUpdate()->first();
            abort_unless((bool) $viva, 410, 'Esta invitación ya se usó. Entra como siempre.');

            $u = Usuario::lockForUpdate()->findOrFail($inv->usuario_id);
            if (Usuario::whereKeyNot($u->id)->where('email', $correo)->exists()) {
                throw ValidationException::withMessages(['correo' => ["{$correo} ya lo usa otra persona en el programa."]]);
            }

            $viva->update(['aceptada_at' => now()]);
            $u->forceFill([
                'email'                => $correo,
                'password'             => Hash::make($clave ?? Str::random(40)),
                'correo_confirmado_at' => now(),
            ])->save();
            $u->cortarAccesos(null, true);
            if ($google) $u->forceFill(['google_id' => $google['sub']])->save();

            return $u;
        });
    }

    /** Lo que muestran la lista y la ficha de Trabajadores. */
    public static function estado(Usuario $u): array
    {
        if (! self::disponible() || $u->no_usa_programa) return ['correo_confirmado' => null, 'invitacion' => null];
        $inv = $u->invitacionViva;

        return [
            'correo_confirmado' => (bool) $u->correo_confirmado_at,
            'invitacion'        => $inv ? [
                'correo'   => $inv->correo,
                'vence_at' => $inv->vence_at,
                'vencida'  => (bool) $inv->vence_at?->isPast(),
                'enviada_at' => $inv->created_at,
            ] : null,
        ];
    }

    private static function huella(string $llave): string
    {
        return hash('sha256', $llave);
    }
}
