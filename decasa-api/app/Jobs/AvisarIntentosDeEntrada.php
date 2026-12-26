<?php

namespace App\Jobs;

use App\Services\NotificacionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * "Alguien falló varias veces tu contraseña". Va por la cola, y se manda a la
 * cola también cuando el correo no existe (sin usuario, no hace nada): si solo
 * se hiciera con los que existen, la demora diría qué correos tienen cuenta.
 */
class AvisarIntentosDeEntrada implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** `$codigo`: falló el código de la app, o sea que la contraseña ya la sabía. */
    public function __construct(public ?int $usuarioId, public bool $codigo = false) {}

    public function handle(): void
    {
        if (! $this->usuarioId) return;
        // Uno cada 12 horas: si insisten todo el día, no se llena la campana.
        if (! Cache::store(config('cache.limiter'))->add('aviso-intentos:' . ($this->codigo ? 'codigo:' : '') . $this->usuarioId, 1, now()->addHours(12))) return;

        NotificacionService::crear(
            'intentos_de_entrada',
            'Intentos de entrar a tu cuenta',
            $this->codigo
                ? 'Alguien que sabe tu contraseña falló varias veces el código para entrar. Si no fuiste tú, cambia la contraseña ya en Configuración → Seguridad.'
                : 'Alguien falló varias veces la contraseña de tu cuenta. Si no fuiste tú, cámbiala y revisa tus sesiones en Configuración → Seguridad.',
            [],
            $this->usuarioId,
            true,
        );
    }
}
