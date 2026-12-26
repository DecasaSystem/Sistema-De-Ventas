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

    public function __construct(public ?int $usuarioId) {}

    public function handle(): void
    {
        if (! $this->usuarioId) return;
        // Uno cada 12 horas: si insisten todo el día, no se llena la campana.
        if (! Cache::store(config('cache.limiter'))->add("aviso-intentos:{$this->usuarioId}", 1, now()->addHours(12))) return;

        NotificacionService::crear(
            'intentos_de_entrada',
            'Intentos de entrar a tu cuenta',
            'Alguien falló varias veces la contraseña de tu cuenta. Si no fuiste tú, cámbiala y revisa tus sesiones en Configuración → Seguridad.',
            [],
            $this->usuarioId,
            true,
        );
    }
}
