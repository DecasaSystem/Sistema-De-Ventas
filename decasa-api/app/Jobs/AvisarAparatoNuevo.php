<?php

namespace App\Jobs;

use App\Models\Usuario;
use App\Services\NotificacionService;
use App\Support\RangoDeUsuarios;
use App\Support\SesionesAbiertas;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * "Entraron a la cuenta de Mónica desde un aparato nuevo".
 *
 * El código de una app quedó obligatorio solo para los super admin (usuario,
 * 2026-12-28: a los demás supervisores les queda muy difícil). A cambio, cuando
 * alguien que maneja plata o permisos entra donde nunca había entrado, se
 * enteran la persona y los super admin: si le robaron la contraseña no lo
 * frena, pero se sabe ese mismo momento. A los super admin también, porque
 * quien entró puede borrar el aviso de la campana de esa cuenta.
 */
class AvisarAparatoNuevo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** `$cuando`: la hora de Bogotá en que entró, no la de cuando corra la cola. */
    public function __construct(public int $usuarioId, public string $aparato, public string $cuando) {}

    public function handle(): void
    {
        $u = Usuario::find($this->usuarioId);
        if (! $u || ! SesionesAbiertas::esDelicada($u)) return;

        NotificacionService::crear(
            'aparato_nuevo',
            'Entraron a tu cuenta desde un aparato nuevo',
            "{$this->aparato}, {$this->cuando}. Si fuiste tú, no hagas nada. Si no, cambia tu contraseña ya y avísale al super admin.",
            [],
            $u->id,
            true,
        );

        foreach (RangoDeUsuarios::superAdmins()->where('id', '!=', $u->id) as $admin) {
            NotificacionService::crear(
                'aparato_nuevo_equipo',
                "{$u->nombre} entró desde un aparato nuevo",
                "{$this->aparato}, {$this->cuando}. Si no te suena, pregúntale; si no fue esa persona, cámbiale la contraseña en su ficha: eso cierra sus sesiones.",
                ['usuario_id' => $u->id],
                $admin->id,
                true,
            );
        }
    }
}
