<?php

namespace App\Support;

/**
 * "No se hacen devoluciones de dinero".
 *
 * La orden de pedido en papel lo traía impreso al lado de la firma ("LECTURA:
 * NO SE HACEN DEVOLUCIONES DE DINERO") y la del sistema no lo decía, ni en el
 * PDF, ni en la imagen, ni en los anexos (usuario, 2026-11-30: "si no lo dice,
 * nos toca devolverle el dinero"). Desde entonces:
 *  - el PDF de la orden (y la imagen, que sale de ese PDF) lo dice junto a las
 *    firmas;
 *  - los anexos de ventas y de restauraciones lo traen como sección aparte, que
 *    el cliente marca como leída antes de firmar.
 *
 * Es una sección más del anexo: en Gestión → Documentos se puede editar o
 * quitar como cualquier otra. La migración
 * 2026_12_01_000001_no_se_hacen_devoluciones_en_los_anexos se la agregó a las
 * versiones que ya estaban guardadas.
 */
final class NoDevolucionesDeDinero
{
    public const ID = 'no_devoluciones_dinero';

    public const TITULO = 'No se hacen devoluciones de dinero';

    public const PARRAFO = 'No se hacen devoluciones de dinero. Los anticipos, abonos y pagos hechos a esta orden no se devuelven.';

    /** @return array{id:string,titulo:string,parrafos:array<int,string>} */
    public static function seccion(): array
    {
        return ['id' => self::ID, 'titulo' => self::TITULO, 'parrafos' => [self::PARRAFO]];
    }
}
