<?php

namespace App\Services\Compras;

use RuntimeException;

/**
 * La factura del proveedor no cuadra con la orden de compra o con lo recibido. No es un error:
 * la pantalla muestra los avisos y la persona confirma (`confirmar_diferencias`) si así es.
 */
class DiferenciasEnFactura extends RuntimeException
{
    public function __construct(public readonly array $avisos)
    {
        parent::__construct('La factura no cuadra con la orden de compra.');
    }

    public function render()
    {
        return response()->json([
            'message'     => 'La factura no cuadra con la orden de compra. Revisa y confirma.',
            'diferencias' => $this->avisos,
        ], 409);
    }
}
