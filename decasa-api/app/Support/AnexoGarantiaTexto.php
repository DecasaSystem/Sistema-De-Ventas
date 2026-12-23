<?php

namespace App\Support;

/**
 * El anexo de garantías e instructivo de uso que trae SODEGE de fábrica.
 *
 * Fase 5 (usuario, 2026-12-23): hasta ese día este era el anexo de Decasa, tal
 * como está en su documento impreso ("ANEXO GARANTIAS DE CASA.pdf"), con su
 * nombre, sus plazos (5 años la madera élite…) y sus reglas. La migración
 * 2026_12_28_000001_textos_de_decasa_en_la_base se lo guardó a Decasa como su
 * texto inicial (versiones "2026-10" y "2026-12"), así que los anexos que firmó
 * se siguen leyendo e imprimiendo igual. Lo de aquí es el texto neutro y corto
 * con que arranca una empresa nueva: lo cambia en Gestión → Documentos.
 *
 * El negocio lo edita en Gestión → Documentos (PlantillasDocumento, tabla
 * plantillas_documento): cada guardado es una versión nueva y cada anexo guarda
 * la versión que leyó. Si se cambia el texto de aquí, se sube VERSION (nunca a
 * una que ya exista: "2026-10" y "2026-12" son de Decasa).
 */
final class AnexoGarantiaTexto
{
    public const VERSION = 'sodege-1';

    /** El nombre de la empresa sale de la empresa (Fase 5). */
    public static function titulo(): string
    {
        return 'Garantías e instructivo de uso de los productos adquiridos en ' . EmpresaActual::nombreCompleto();
    }

    /** @return array<int,array{id:string,titulo:string,parrafos:array<int,string>}> */
    public static function secciones(): array
    {
        $empresa = EmpresaActual::nombreCompleto();

        return [
            [
                'id'     => 'garantia',
                'titulo' => 'Garantía de los productos',
                'parrafos' => [
                    "$empresa garantiza sus productos contra defectos de fabricación. La garantía empieza a contar desde la fecha de entrega.",
                    'La garantía incluye la reparación del producto o, si no se puede reparar, su cambio, sin costo para el cliente.',
                ],
            ],
            [
                'id'     => 'exclusiones',
                'titulo' => 'Cuándo no aplica la garantía',
                'parrafos' => [
                    'Cuando el daño viene del mal uso, de golpes o de no seguir las instrucciones de cuidado.',
                    'Cuando el producto se expuso al sol, la humedad, la lluvia o el calor de forma continua.',
                    "Cuando el producto fue desarmado, modificado o reparado por personas no autorizadas por $empresa.",
                    'Cuando el daño viene de fuerza mayor, caso fortuito o el hecho de un tercero.',
                ],
            ],
            [
                'id'     => 'como_pedirla',
                'titulo' => 'Cómo pedir la garantía',
                'parrafos' => [
                    'Comuníquese con el punto de venta donde hizo la compra, con el número de su orden, apenas note el defecto.',
                ],
            ],
            [
                'id'     => 'entregas',
                'titulo' => 'Entregas',
                'parrafos' => [
                    'La fecha de entrega se acuerda al confirmar la orden. Verifique que el producto quepa por puertas, escaleras y ascensores del lugar de entrega.',
                ],
            ],
        ];
    }

    /** El check list del final del documento: cada una se responde sí o no. */
    public static function checklist(): array
    {
        return [
            ['id' => 'cobertura', 'pregunta' => '¿Le explicaron qué cubre la garantía y cuándo no aplica?'],
            ['id' => 'entregas',  'pregunta' => '¿Recibió información sobre los tiempos y condiciones de entrega?'],
        ];
    }

    /** El texto de fábrica todo junto, como lo pinta la pantalla. */
    public static function contenido(): array
    {
        return [
            'version'   => self::VERSION,
            'titulo'    => self::titulo(),
            'secciones' => self::secciones(),
            'checklist' => self::checklist(),
        ];
    }

    /**
     * El texto que se firma hoy: el último que se guardó en Gestión →
     * Documentos o, si nadie lo ha cambiado, el de fábrica de arriba.
     */
    public static function vigente(string $clave = PlantillasDocumento::ANEXO): array
    {
        $v = PlantillasDocumento::vigente(self::clave($clave));

        return ['version' => $v['version'], ...$v['contenido']];
    }

    /**
     * El texto que leyó (o va a leer) el cliente de un anexo: el de la versión
     * con que se creó, aunque después se haya cambiado. Un enlace enviado
     * antes del cambio se firma con el texto que se envió.
     */
    public static function deVersion(?string $version, ?string $clave = PlantillasDocumento::ANEXO): array
    {
        $v = PlantillasDocumento::deVersion(self::clave($clave), $version);

        return ['version' => $v['version'], ...$v['contenido']];
    }

    /**
     * El texto de un anexo ya creado: el de ventas o el de restauraciones
     * (columna `plantilla`; vacía = ventas, como todos los de antes).
     */
    public static function delAnexo(\App\Models\AnexoGarantia $anexo): array
    {
        return self::deVersion($anexo->version, $anexo->plantilla ?? null);
    }

    /** Solo las dos claves de anexo; cualquier otra cosa (o null) es el de ventas. */
    private static function clave(?string $clave): string
    {
        return $clave !== null && PlantillasDocumento::esAnexo($clave) ? $clave : PlantillasDocumento::ANEXO;
    }
}
