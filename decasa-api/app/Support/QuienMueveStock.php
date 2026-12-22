<?php

namespace App\Support;

use App\Models\Tienda;
use App\Models\Usuario;

/**
 * Quién puede subir o bajar el stock (y el de cada variante) de una tienda.
 *
 *  - El supervisor, en cualquier tienda.
 *  - Quien tiene el módulo Reserva, en la fábrica (usuario, 2026-12-04): la
 *    pantalla de Reserva le salía "solo lectura" aunque el servidor ya le
 *    dejaba agregar y quitar stock, y las variantes de la fábrica solo las
 *    movía el supervisor.
 *  - El vendedor, en la tienda donde trabaja hoy (la de su ficha o la que
 *    está cubriendo: Usuario::tiendaDeTrabajo, usuario 2026-12-22).
 *
 * Antes cada controlador repetía "si es vendedor, que sea su tienda" y las
 * entradas por variante personalizada (variante-configs/entrada y
 * variante-combinaciones/entrada) no miraban nada: cualquiera repartía stock
 * en cualquier tienda.
 */
class QuienMueveStock
{
    public static function puede(?Usuario $usuario, int $tiendaId): bool
    {
        if (! $usuario) {
            return false;
        }
        if ($usuario->rol === 'supervisor') {
            return true;
        }
        if ($usuario->tienePermiso('acceso_reserva')
            && Tienda::where('id', $tiendaId)->where('es_fabrica', true)->exists()) {
            return true;
        }

        return $usuario->rol === 'vendedor' && (int) $usuario->tiendaDeTrabajo() === $tiendaId;
    }

    /** Corta con 403 si no puede. */
    public static function exigir(?Usuario $usuario, int $tiendaId): void
    {
        if (! self::puede($usuario, $tiendaId)) {
            abort(403, 'Solo puedes mover el stock de tu propia tienda.');
        }
    }
}
