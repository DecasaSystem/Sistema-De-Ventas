<?php

use App\Models\ConsultaCosto;
use App\Models\Orden;
use Illuminate\Support\Facades\Broadcast;

/*
 * Quién puede escuchar cada canal de tiempo real.
 *
 * Todos los canales con datos son PRIVADOS: Reverb le pregunta a
 * /api/broadcasting/auth (con el token de la sesión) antes de dejar que
 * alguien se suscriba, y estas reglas deciden.
 *
 * Antes los eventos iban por canales públicos y estas reglas nunca se
 * ejecutaban: con la llave de Reverb —que va dentro del front— cualquiera en
 * internet, sin cuenta, escuchaba las conversaciones de WhatsApp de los
 * clientes, los avisos de cada trabajador y los chats de las órdenes.
 * Revisión de seguridad 2026-12-10, H1.
 *
 * El único que sigue público es `anexo.{id}` (AnexoFirmado): solo lleva el id
 * y "firmado"; los datos se piden con sesión.
 */

Broadcast::channel('App.Models.User.{id}', fn ($user, $id) => (int) $user->id === (int) $id);

// Los avisos de cada quien: solo los suyos. El canal sin id es el de los
// avisos sin destinatario.
Broadcast::channel('notificaciones',          fn ($user) => true);
Broadcast::channel('notificaciones.{userId}', fn ($user, $userId) => (int) $user->id === (int) $userId);

// Cambios de listas que ya ve cualquiera con sesión (solo ids, estado y
// nombre): la pantalla los usa para recargar.
Broadcast::channel('ordenes',    fn ($user) => true);
Broadcast::channel('inventario', fn ($user) => true);
Broadcast::channel('produccion', fn ($user) => true);
Broadcast::channel('despacho',   fn ($user) => true);

// Supervisores, y cada uno su propio canal.
Broadcast::channel('supervisor',      fn ($user) => $user->rol === 'supervisor');
Broadcast::channel('supervisor.{id}', fn ($user, $id) => (int) $user->id === (int) $id);
Broadcast::channel('vendedor.{id}',   fn ($user, $id) => (int) $user->id === (int) $id);
Broadcast::channel('conductor.{id}',  fn ($user, $id) => (int) $user->id === (int) $id);

// Redes (WhatsApp/Instagram): teléfonos y conversaciones de clientes. La
// pantalla solo se suscribe con acceso_redes; el supervisor también pasa.
Broadcast::channel('redes', fn ($user) => (bool) $user->acceso_redes || $user->rol === 'supervisor');

// El chat de una orden: quien puede ver la orden.
Broadcast::channel('orden.{ordenId}', function ($user, $ordenId) {
    $orden = Orden::find((int) $ordenId);

    return $orden !== null && $orden->laPuedeVer($user);
});

// El chat de una consulta de costo: quien la pidió, a quien se le asignó y
// los supervisores (la misma regla que ConsultaCostoController::mensajes).
Broadcast::channel('consulta.{consultaId}', function ($user, $consultaId) {
    if ($user->rol === 'supervisor') return true;

    $consulta = ConsultaCosto::find((int) $consultaId);

    return $consulta !== null && in_array((int) $user->id, [
        (int) $consulta->solicitado_por_id, (int) $consulta->asignado_a_id,
    ], true);
});
