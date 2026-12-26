<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Support\SesionesAbiertas;
use Illuminate\Http\Request;

class PushSubscriptionController extends Controller
{
    public function subscribe(Request $request)
    {
        $data = $request->validate([
            'endpoint'   => 'required|string',
            'p256dh'     => 'required|string',
            'auth_token' => 'required|string',
        ]);

        // Solo el servicio push de un navegador (Chrome, Firefox, Edge,
        // Safari): el servidor le hace peticiones a esta dirección con cada
        // aviso (revisión de seguridad, 2026-11-14).
        if (! \App\Support\UrlsPermitidas::esServicioPush($data['endpoint'])) {
            return response()->json(['message' => 'Dirección de avisos no válida.'], 422);
        }

        $token  = $request->user()->currentAccessToken();
        $sesion = $token instanceof \Laravel\Sanctum\PersonalAccessToken ? $token->getKey() : null;

        PushSubscription::updateOrCreate(
            ['usuario_id' => $request->user()->id, 'endpoint' => $data['endpoint']],
            ['p256dh' => $data['p256dh'], 'auth_token' => $data['auth_token']]
                // De qué sesión es: al cerrarla dejan de llegarle avisos.
                + ($sesion && SesionesAbiertas::hayAvisosPorSesion() ? ['sesion_id' => $sesion] : [])
        );

        return response()->json(['ok' => true]);
    }

    public function unsubscribe(Request $request)
    {
        $endpoint = $request->input('endpoint');

        PushSubscription::where('usuario_id', $request->user()->id)
            ->where('endpoint', $endpoint)
            ->delete();

        return response()->json(['ok' => true]);
    }

    public function vapidKey()
    {
        return response()->json(['key' => config('app.vapid_public_key')]);
    }
}
