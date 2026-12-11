<?php

namespace App\Events;

use App\Models\Notificacion;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class NuevaNotificacion implements ShouldBroadcastNow
{
    use Dispatchable, SerializesModels;

    public function __construct(public Notificacion $notificacion) {}

    public function broadcastOn(): array
    {
        $uid   = $this->notificacion->usuario_id;
        $canal = $uid ? "notificaciones.{$uid}" : 'notificaciones';
        return [new PrivateChannel($canal)];
    }

    public function broadcastWith(): array
    {
        // Un resumen del día va sin su lista (la de 80 atrasados pasa del
        // tamaño de un mensaje en vivo); la app la pide al desplegarlo.
        $datos = \App\Services\NotificacionService::datosLivianos($this->notificacion);
        return ['datos' => $datos ?: null] + $this->notificacion->toArray();
    }

    public function broadcastAs(): string
    {
        return 'nueva.notificacion';
    }
}
