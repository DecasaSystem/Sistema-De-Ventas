<?php

namespace App\Support;

/**
 * El anexo que firma el cliente en una RESTAURACIÓN (arreglo de un producto
 * suyo), como lo trae SODEGE de fábrica.
 *
 * Desde 2026-11-17 una orden que es solo restauración (Orden::esSoloRestauracion)
 * firma este; una que mezcla producto y restauración es venta y firma el de
 * ventas (AnexoGarantiaTexto).
 *
 * Fase 5 (usuario, 2026-12-23): hasta ese día este era el anexo de Decasa, el
 * del papel "FORMATO ANEXO REFACCIONES.docx" (espuma 6 meses, bodegaje a los 15
 * días…). La migración 2026_12_28_000001_textos_de_decasa_en_la_base se lo
 * guardó a Decasa como su texto inicial (versiones "restauracion-2026-11" y
 * "restauracion-2026-12"). Lo de aquí es el texto neutro con que arranca una
 * empresa nueva.
 *
 * El negocio lo cambia en Gestión → Documentos (clave
 * PlantillasDocumento::ANEXO_RESTAURACION), con versiones, igual que el de
 * ventas. Si se cambia el texto de aquí, se sube VERSION.
 */
final class AnexoRestauracionTexto
{
    public const VERSION = 'restauracion-sodege-1';

    public const TITULO = 'Condiciones de la restauración';

    /** @return array<int,array{id:string,titulo:string,parrafos:array<int,string>}> */
    public static function secciones(): array
    {
        return [
            [
                'id'     => 'estado_del_producto',
                'titulo' => 'Estado del producto',
                'parrafos' => [
                    'La restauración se hace sobre el producto que entrega el cliente. La empresa no responde por los defectos que el producto ya tenía y que no hacen parte del trabajo acordado.',
                ],
            ],
            [
                'id'     => 'cotizacion',
                'titulo' => 'Cotización y trabajos adicionales',
                'parrafos' => [
                    'La cotización se hace por lo que se puede ver del producto. Si al empezar el trabajo aparece un arreglo adicional, se le informa antes, con su costo, para que usted decida.',
                ],
            ],
            [
                'id'     => 'garantia',
                'titulo' => 'Garantía del trabajo',
                'parrafos' => [
                    'La garantía cubre el trabajo realizado, desde la fecha de entrega. No cubre el mal uso, los golpes ni la exposición continua al sol o la humedad.',
                ],
            ],
            [
                'id'     => 'aceptacion',
                'titulo' => 'Aceptación',
                'parrafos' => [
                    'Acepto haber recibido y entendido la anterior información y las condiciones antes expuestas.',
                ],
            ],
        ];
    }

    /** Sin check list de fábrica; se le pueden agregar preguntas desde Gestión. */
    public static function checklist(): array
    {
        return [];
    }
}
