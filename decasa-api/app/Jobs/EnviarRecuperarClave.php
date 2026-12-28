<?php

namespace App\Jobs;

use App\Http\Controllers\AnexoGarantiaController;
use App\Mail\RecuperarClaveMail;
use App\Models\Usuario;
use App\Services\InvitarCuenta;
use App\Services\NotificacionService;
use App\Services\RecuperarClave;
use App\Support\RangoDeUsuarios;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Busca la cuenta y le manda el enlace para crear otra contraseña. Todo aquí, en
 * la cola, y no en la petición: así contesta lo mismo y tarda lo mismo haya o no
 * una cuenta con ese correo.
 */
class EnviarRecuperarClave implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const POR_HORA = 3;

    public int $tries = 3;
    public array $backoff = [10, 60];

    public function __construct(public string $correo) {}

    public function handle(): void
    {
        $u = Usuario::query()->puedeEntrar()->where('email', $this->correo)->first();
        if (! $u) return;

        if (! InvitarCuenta::disponible() || ! $u->correo_confirmado_at) {
            $this->avisarQueNoPuedeEntrar($u);

            return;
        }

        // Que nadie le llene el buzón a otro. Un reintento de la cola no gasta cupo.
        if ($this->attempts() <= 1 && ! RateLimiter::attempt('recuperar-clave:' . $u->id, self::POR_HORA, fn () => true, 3600)) return;

        // La dirección de la app sale de la configuración, nunca de la petición:
        // con el Origin que mandara cualquiera, el enlace llevaría a su página.
        $app = AnexoGarantiaController::baseApp(null);
        // Al correo guardado, no al que escribieron: MySQL toma por iguales dos que no lo son.
        Mail::to($u->email)->send(new RecuperarClaveMail($u->nombre, "{$app}/nueva-clave#" . RecuperarClave::llave($u)));
    }

    /** Su correo puede ser inventado: no se le manda nada y se entera quien sí lo puede ayudar. */
    private function avisarQueNoPuedeEntrar(Usuario $u): void
    {
        if (! Cache::store(config('cache.limiter'))->add('aviso-olvido:' . $u->id, 1, now()->addHours(12))) return;

        // Sin super admin nombrado, a los supervisores.
        $aQuien = RangoDeUsuarios::activo() ? RangoDeUsuarios::superAdmins()->where('id', '!=', $u->id)->pluck('id')->all() : [null];
        foreach ($aQuien as $id) {
            NotificacionService::crear(
                'olvido_clave_equipo',
                "{$u->nombre} no recuerda su contraseña",
                "Alguien la pidió con {$u->email}, un correo sin confirmar, y por eso no se le mandó nada. Pregúntale y, si fue esa persona, mándale la invitación por WhatsApp desde su ficha.",
                ['usuario_id' => $u->id],
                $id,
                true,
            );
        }
    }
}
