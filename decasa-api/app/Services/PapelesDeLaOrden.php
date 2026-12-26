<?php

namespace App\Services;

use App\Models\Orden;
use App\Models\OrdenEdicion;
use App\Models\Usuario;

/**
 * La firma del cliente, el anexo y los comprobantes de una orden: la prueba de
 * lo que el cliente aceptó y pagó.
 *
 * Decisión del usuario (2026-12-26): en una orden que ya salió, quien no es
 * supervisor no los reemplaza ni los quita solo; lo pide con motivo y soporte y
 * un supervisor lo aprueba viendo el de antes y el nuevo (va por la misma
 * solicitud de los cambios de dinero, ver CambiosDePlata). Agregar uno que
 * falta sigue libre: salió sin el anexo y se sube después.
 *
 * Y siempre, en cualquier estado y lo haga quien lo haga, el historial guarda el
 * archivo anterior. Antes solo decía "se reemplazó" y nadie podía ver qué había.
 */
final class PapelesDeLaOrden
{
    /** La orden ya salió: tampoco se le cambian productos (OrdenController::update). */
    public const ESTADOS = ['listo_entrega', 'en_camino', 'entregado'];

    private const NOMBRES = [
        'firma_url'        => 'Firma del cliente',
        'anexo_foto_url'   => 'Foto anexa',
        'factura_foto_url' => 'Foto de la factura',
        'factura_fotos'    => 'Fotos del comprobante',
    ];

    /**
     * Lo que este payload (el de PATCH /ordenes/{id}) reemplaza o quita en una
     * orden que ya salió, como filas para mostrar: campo => fila. Vacío si no
     * toca ningún papel que ya estaba.
     *
     * @return array<string, array>
     */
    public static function protegidos(Orden $orden, array $payload): array
    {
        if (! in_array($orden->estado, self::ESTADOS, true)) return [];

        $filas = [];
        foreach (self::NOMBRES as $campo => $nombre) {
            if (! array_key_exists($campo, $payload)) continue;

            $antes   = self::actuales($orden, $campo);
            $despues = self::lista($payload[$campo]);
            // La firma vacía no la borra: la edición la ignora.
            if ($campo === 'firma_url' && ! $despues) continue;
            // Si todo lo que había sigue, solo se agregó.
            if (! array_diff($antes, $despues)) continue;

            $filas[$campo] = [
                'label'   => $nombre,
                'antes'   => 'el de antes',
                'despues' => $despues ? 'se reemplaza' : 'se quita',
                'tipo'    => 'papel',
            ] + self::fotos($antes, $despues);
        }

        return $filas;
    }

    /** Los archivos de un cambio, para verlos en el historial y al aprobar. */
    public static function fotos($antes, $despues): array
    {
        return ['fotos_antes' => self::lista($antes), 'fotos_despues' => self::lista($despues)];
    }

    /**
     * La foto del anexo que se toma al entregar. La pantalla solo la pide si
     * falta; si ya había una (la subieron mientras tanto, o llega por otro lado)
     * no la pisa: las dos quedan, la nueva en el historial.
     */
    public static function anexoAlEntregar(Orden $orden, string $foto, Usuario $usuario): void
    {
        if (! $orden->anexo_foto_url) {
            $orden->update(['anexo_foto_url' => $foto]);
            return;
        }

        OrdenEdicion::create([
            'orden_id'   => $orden->id,
            'usuario_id' => $usuario->id,
            'cambios'    => [[
                'campo'   => 'anexo_al_entregar',
                'label'   => 'Otra foto del anexo, tomada al entregar',
                'antes'   => 'ya tenía foto',
                'despues' => 'se dejó la que tenía',
            ] + self::fotos([], $foto)],
        ]);
    }

    private static function actuales(Orden $orden, string $campo): array
    {
        $fotos = self::lista($orden->factura_fotos ?? []);

        return match ($campo) {
            // Cambiarla reemplaza también la primera de la lista (la misma, casi siempre).
            'factura_foto_url' => self::lista([$orden->factura_foto_url, $fotos[0] ?? null]),
            'factura_fotos'    => $fotos ?: self::lista($orden->factura_foto_url),
            default            => self::lista($orden->$campo),
        };
    }

    /** @return string[] */
    private static function lista($valor): array
    {
        return array_values(array_unique(array_filter((array) $valor, fn ($v) => is_string($v) && $v !== '')));
    }
}
