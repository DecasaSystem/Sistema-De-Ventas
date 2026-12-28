<?php

namespace App\Support;

/**
 * Los textos y parámetros de Gestión → Documentos que son una lista de campos
 * (sin secciones como el anexo): datos de la empresa, plazos de garantía,
 * condiciones de la cotización, acta de satisfacción y mensajes de WhatsApp.
 *
 * Cada esquema dice qué campos tiene, de qué tipo, su texto de fábrica y qué
 * datos se pueden poner entre llaves. La pantalla de Gestión se arma con esto
 * (un solo editor para todos) y PlantillasDocumento los valida con esto.
 *
 * Tipos de campo:
 *  - texto:      un renglón.
 *  - multilinea: un texto que conserva los saltos de línea (mensajes).
 *  - parrafos:   una lista de párrafos (un renglón = un párrafo).
 *  - numero:     un entero entre `min` y `max`.
 */
final class EsquemasPlantillas
{
    public const EMPRESA    = 'empresa';
    public const PLAZOS     = 'plazos_garantia';
    public const COTIZACION = 'cotizacion';
    public const ACTA       = 'acta_entrega';
    public const MENSAJES   = 'mensajes_whatsapp';
    /**
     * La declaración de diseños y medidas especiales que el cliente firma con
     * el anexo cuando pide algo fuera del catálogo (DeclaracionEspeciales).
     * Como el anexo, es texto que se firma: cada anexo guarda la versión.
     */
    public const DECLARACION = 'declaracion_especiales';

    /** La política de privacidad que se lee sin sesión en /privacidad (PrivacidadController). */
    public const PRIVACIDAD = 'politica_privacidad';

    /** Los datos de los mensajes de WhatsApp, iguales en todos. */
    private const DATOS_MENSAJE = ['cliente', 'asesor', 'empresa', 'empresa_completo', 'referencia', 'enlace'];

    public static function claves(): array
    {
        return [self::ACTA, self::COTIZACION, self::DECLARACION, self::EMPRESA, self::PLAZOS, self::MENSAJES, self::PRIVACIDAD];
    }

    public static function tiene(string $clave): bool
    {
        return in_array($clave, self::claves(), true);
    }

    /** @return array{nombre:string,descripcion:string,grupo:string,datos:array,aviso:?string,campos:array} */
    public static function de(string $clave): array
    {
        return match ($clave) {
            self::EMPRESA => [
                'nombre'      => 'Datos de la empresa',
                'descripcion' => 'El nombre y los datos que salen en los PDF (orden, cotización, actas, anexo, nómina), en los correos y en los mensajes de WhatsApp.',
                'grupo'       => 'negocio',
                'datos'       => [],
                'aviso'       => null,
                'campos'      => [
                    self::campo('nombre', 'texto', 'Nombre corto', EmpresaActual::nombre(), max: 60, requerido: true,
                        ayuda: 'El que va en los asuntos de correo y los pies de página.'),
                    self::campo('nombre_completo', 'texto', 'Nombre completo', EmpresaActual::nombreCompleto(), max: 120, requerido: true,
                        ayuda: 'El que va en los encabezados de los documentos y en los saludos.'),
                    // El logo vive en `empresas.logo` (Fase 5): de fábrica, el que ya
                    // tiene. Lo leen los PDF, los correos y el catálogo público.
                    self::campo('logo', 'imagen', 'Logo', (string) EmpresaActual::get()?->logo, max: 255,
                        ayuda: 'Sale en los PDF, los correos y el catálogo público. Mejor un PNG con fondo blanco o transparente.'),
                    self::campo('nit', 'texto', 'NIT', '', max: 30),
                    self::campo('direccion', 'texto', 'Dirección principal', '', max: 150),
                    self::campo('telefono', 'texto', 'Teléfono', '', max: 40),
                    self::campo('correo', 'texto', 'Correo', '', max: 120),
                    self::campo('sitio_web', 'texto', 'Página web', '', max: 120),
                ],
            ],
            self::PLAZOS => [
                'nombre'      => 'Plazos de garantía',
                'descripcion' => 'Con estos meses el sistema calcula si un daño reportado todavía está en garantía. Deben decir lo mismo que el anexo.',
                'grupo'       => 'negocio',
                'datos'       => [],
                'aviso'       => 'Un cambio vale para las garantías que se reporten desde hoy: las ya reportadas conservan la fecha de vencimiento que se les calculó. Cambia también el texto del anexo para que diga lo mismo.',
                'campos'      => [
                    self::campo('madera_elite_promocional', 'numero', 'Madera — línea élite y promocional (meses)', 60, min: 0, max: 240, requerido: true),
                    self::campo('madera_economica', 'numero', 'Madera — línea económica (meses)', 24, min: 0, max: 240, requerido: true),
                    self::campo('tela_espuma', 'numero', 'Telas y espumas (meses)', 6, min: 0, max: 240, requerido: true),
                ],
            ],
            self::COTIZACION => [
                'nombre'      => 'Cotización',
                'descripcion' => 'Las condiciones que salen al final del PDF de la cotización y cuántos días vale por defecto.',
                'grupo'       => 'documentos',
                'datos'       => ['valida_hasta'],
                'aviso'       => null,
                'campos'      => [
                    self::campo('condiciones', 'parrafos', 'Condiciones', [
                        'Esta cotización es informativa y no reserva mercancía. La disponibilidad se confirma al generar la orden.',
                        'Precios válidos hasta el {valida_hasta} y sujetos a cambio después de esa fecha.',
                        'Los tiempos de entrega se acuerdan al confirmar la orden y registrar el anticipo.',
                    ], max: 600, maxItems: 10,
                        ayuda: 'Cada renglón es una condición. El renglón que lleve {valida_hasta} solo sale si la cotización tiene fecha de validez.'),
                    self::campo('dias_vigencia', 'numero', 'Días que vale por defecto', 15, min: 1, max: 180, requerido: true,
                        ayuda: 'Lo que sale escogido en Nueva orden al cotizar; el vendedor lo puede cambiar.'),
                ],
            ],
            self::ACTA => [
                'nombre'      => 'Acta de satisfacción',
                'descripcion' => 'Lo que firma quien recibe en la entrega. Sale en la pantalla de entrega y en el PDF del acta.',
                'grupo'       => 'documentos',
                'datos'       => ['referencia'],
                'aviso'       => 'Cada acta sale con el texto que estaba vigente el día de la entrega: cambiarlo no cambia las actas ya firmadas.',
                'campos'      => [
                    self::campo('titulo', 'texto', 'Título', 'ACTA DE SATISFACCIÓN', max: 60, requerido: true),
                    self::campo('declaracion', 'multilinea', 'Declaración', 'Declaro que recibí los productos relacionados en esta acta, correspondientes a la orden {referencia}, en la fecha y dirección indicadas.', max: 1500, requerido: true),
                    self::campo('texto_parcial', 'multilinea', 'Si es entrega parcial, se agrega', 'Esta es una entrega parcial: lo que aparece como pendiente se entregará aparte.', max: 500),
                    self::campo('texto_conforme', 'multilinea', 'Si llegó bien, se agrega', 'Manifiesto que llegaron en buen estado y a satisfacción.', max: 500, requerido: true),
                    self::campo('texto_novedad', 'multilinea', 'Si hubo novedad, se agrega', 'Dejo constancia de la siguiente novedad al momento de recibir.', max: 500, requerido: true),
                    self::campo('firma_recibe', 'texto', 'Rótulo bajo la firma', 'Recibe conforme', max: 60, requerido: true),
                ],
            ],
            self::DECLARACION => [
                'nombre'      => 'Declaración de diseños especiales',
                'descripcion' => 'Lo que el cliente aprueba y firma, junto con el anexo, cuando pide un mueble fuera del catálogo: cómo va cada producto (lo escribe el vendedor en la orden), los bocetos y esta constancia. Queda en PDF con su firma.',
                'grupo'       => 'documentos',
                'datos'       => [],
                'aviso'       => 'Cada declaración firmada guarda el texto que leyó el cliente: cambiarlo aquí no cambia las ya firmadas. En qué productos se pide se escoge en Gestión → Ajustes.',
                'campos'      => [
                    // Fase 5: de fábrica, neutra. La de Decasa ("muebles", "Armenia, Quindío",
                    // "DE CASA MUEBLES Y DECORACIÓN") quedó guardada como su texto inicial
                    // (migración 2026_12_28_000001), con la versión "fabrica" que tienen sus
                    // declaraciones firmadas.
                    self::campo('titulo', 'texto', 'Título', 'DECLARACIÓN PARA LA FABRICACIÓN DE PRODUCTOS CON DISEÑOS Y MEDIDAS ESPECIALES', max: 200, requerido: true),
                    self::campo('ciudad', 'texto', 'Ciudad del encabezado', '', max: 80,
                        ayuda: 'Sale antes de la fecha: "Armenia, Quindío, 21 de octubre de 2026". Vacía, sale solo la fecha.'),
                    self::campo('introduccion', 'multilinea', 'Antes de los productos', 'De los productos descritos a continuación:', max: 600, requerido: true),
                    self::campo('rotulo_descripcion', 'texto', 'I. Rótulo de la descripción',
                        'Descripción del producto a fabricar (materiales y acabados)', max: 200, requerido: true),
                    self::campo('rotulo_medidas', 'texto', 'II. Rótulo de las medidas',
                        'Descripción detallada de las medidas', max: 200, requerido: true),
                    self::campo('rotulo_tipo', 'texto', 'III. Rótulo del tipo de producto', 'Descripción del tipo de producto a fabricar', max: 200, requerido: true),
                    self::campo('constancia', 'multilinea', 'Constancia del cliente',
                        'Dejo constancia de que suministré las medidas y especificaciones de los productos que deseo que ' . EmpresaActual::nombreCompleto() . ' fabrique y, por tratarse de un diseño exclusivo hecho a mi gusto, la exonero de cualquier responsabilidad en cuanto a ellas.',
                        max: 4000, requerido: true),
                    self::campo('aprobacion', 'texto', 'Botón para aprobar cada producto', 'Revisé este diseño y lo apruebo', max: 120, requerido: true,
                        ayuda: 'El cliente lo toca en cada producto antes de poder firmar.'),
                    self::campo('cierre', 'texto', 'Antes de la firma', 'Cordialmente,', max: 120),
                ],
            ],
            self::PRIVACIDAD => [
                'nombre'      => 'Política de privacidad',
                'descripcion' => 'Qué datos de clientes y trabajadores se guardan y para qué. La lee cualquiera en /privacidad; Google la pide para poder entrar con sus cuentas.',
                'grupo'       => 'negocio',
                'datos'       => ['empresa'],
                'aviso'       => 'Es un texto legal: que lo revise un abogado o el contador. El NIT, la dirección y el teléfono salen de Datos de la empresa.',
                'campos'      => [
                    self::campo('responsable', 'texto', 'Razón social', '', max: 160,
                        ayuda: 'Quién responde por los datos. Vacía, sale el nombre completo de la empresa.'),
                    self::campo('correo', 'texto', 'Correo para temas de datos personales', '', max: 120,
                        ayuda: 'A donde escribe quien quiera ver, corregir o borrar sus datos. Vacío, sale el correo de la empresa.'),
                    self::campo('trabajadores', 'multilinea', 'Datos de los trabajadores',
                        "De quienes trabajan con {empresa} y usan el programa se guarda:\n- Nombre, documento, teléfono, correo y tienda o área.\n- Si lo quieren anotar, a quién llamar en una emergencia.\n- Lo que hacen en el programa: ventas, entregas, pasos del taller, mensajes y cambios.\n- Lo de su contrato y su pago: sueldo, novedades, préstamos, afiliaciones y bonificaciones.\n- Desde qué aparatos entran, para proteger su cuenta.",
                        max: 3000, requerido: true),
                    self::campo('clientes', 'multilinea', 'Datos de los clientes',
                        "De quienes compran, cotizan o preguntan se guarda:\n- Nombre, documento, teléfono, correo y dirección de entrega.\n- Sus cotizaciones, órdenes, pagos, comprobantes, garantías y visitas.\n- Su firma y las fotos o videos de la entrega o del daño reportado.\n- Las conversaciones por WhatsApp o Instagram con los canales de atención, que pueden ser contestadas por un asistente automático.",
                        max: 3000, requerido: true),
                    self::campo('google', 'multilinea', 'Entrar con Google',
                        "Los trabajadores pueden entrar con su cuenta de Google. De esa cuenta el programa solo usa el correo y el identificador de la cuenta, para saber quién es la persona y dejarla entrar.\n- No lee correos, contactos, archivos ni calendario, ni recibe la contraseña de Google.\n- No vende esos datos, no los comparte para publicidad y no los usa para nada distinto de entrar.\n- El acceso se puede quitar cuando se quiera desde la cuenta de Google, en Seguridad.",
                        max: 3000, requerido: true),
                    self::campo('uso', 'multilinea', 'Para qué se usan',
                        "- Atender, cotizar, vender, fabricar, entregar y responder garantías.\n- Cobrar, facturar y cumplir con las obligaciones contables, tributarias y laborales.\n- Pagar la nómina y las bonificaciones.\n- Comunicarse con la persona sobre su pedido, su cita o su trabajo.\n- Cuidar la seguridad del programa y revisar quién hizo cada cambio.",
                        max: 3000, requerido: true),
                    self::campo('terceros', 'multilinea', 'Con quién se comparten',
                        "Los datos no se venden. Los tratan, solo para prestar su servicio, las empresas de tecnología con las que funciona el programa: alojamiento, base de datos, archivos, correo, mensajería, inteligencia artificial y facturación electrónica. Algunas guardan la información fuera de Colombia.\n\nTambién se entregan a las autoridades cuando la ley lo ordena.",
                        max: 3000, requerido: true),
                    self::campo('seguridad', 'multilinea', 'Cuánto tiempo y cómo se cuidan',
                        "Se guardan mientras exista la relación con la persona y después el tiempo que piden las normas contables, tributarias y laborales.\n\nCada trabajador entra con su propia cuenta, ve solo lo que su trabajo necesita y la conexión va cifrada.",
                        max: 3000, requerido: true),
                    self::campo('derechos', 'multilinea', 'Los derechos de cada persona',
                        "Según la Ley 1581 de 2012, cada persona puede:\n- Conocer, actualizar y corregir sus datos.\n- Pedir prueba de la autorización que dio y saber para qué se han usado.\n- Pedir que se borren o retirar la autorización, si ninguna ley obliga a conservarlos.\n- Quejarse ante la Superintendencia de Industria y Comercio, después de haber reclamado a {empresa}.\n\nPara hacerlo, escribe al correo de contacto con tu nombre y lo que necesitas. Las consultas se responden en máximo 10 días hábiles y los reclamos en máximo 15.",
                        max: 3000, requerido: true),
                ],
            ],
            self::MENSAJES => [
                'nombre'      => 'Mensajes de WhatsApp',
                'descripcion' => 'Los textos que se le abren al vendedor para mandarle al cliente: el enlace para firmar, el resumen del pedido y el saludo de Redes y Citas.',
                'grupo'       => 'negocio',
                'datos'       => self::DATOS_MENSAJE,
                'aviso'       => 'Si el cliente no tiene nombre, {cliente} se quita junto con el espacio de antes ("Hola, soy…").',
                'campos'      => [
                    self::campo('firma_pedido', 'multilinea', 'Enlace para firmar un pedido nuevo (Nueva orden)',
                        'Hola {cliente}, soy {asesor} de {empresa}. Aquí puedes revisar tu pedido completo y firmarlo junto con el documento de garantías: {enlace}',
                        max: 1000, requerido: true, ayuda: 'Tiene que llevar {enlace}.'),
                    self::campo('firma_orden', 'multilinea', 'Enlace para firmar una orden ya creada',
                        'Hola {cliente}, soy {asesor} de {empresa}. Aquí puedes revisar tu orden {referencia} completa y firmarla junto con el documento de garantías: {enlace}',
                        max: 1000, requerido: true, ayuda: 'Tiene que llevar {enlace}.'),
                    self::campo('resumen_saludo', 'multilinea', 'Resumen del pedido — comienzo',
                        "Hola {cliente} 👋\n\nAquí tienes el resumen de tu pedido en *{empresa}* (Orden {referencia}):",
                        max: 1000, requerido: true, ayuda: 'Después de esto el sistema pone los productos, el total, lo pagado y el saldo.'),
                    self::campo('resumen_despedida', 'multilinea', 'Resumen del pedido — final',
                        "Adjunto encontrarás la cotización en PDF con todos los detalles.\n¡Gracias por tu compra!",
                        max: 1000),
                    // Antes escrito en OrdenDetalleView ("🛋️ *Productos:*"); el de Decasa quedó
                    // guardado como suyo (migración 2026_12_28_000001).
                    self::campo('resumen_productos', 'texto', 'Resumen del pedido — rótulo de los productos', '📦 *Productos:*',
                        max: 80, requerido: true, ayuda: 'Va antes de la lista de productos.'),
                    self::campo('saludo_redes', 'multilinea', 'Saludo al tomar un cliente de Redes o Citas',
                        'Hola {cliente}, soy {asesor} de {empresa_completo}. Me da mucho gusto atenderte.',
                        max: 1000, requerido: true, ayuda: 'Después el sistema agrega lo de la cita o lo que el cliente pidió.'),
                ],
            ],
        };
    }

    /**
     * La versión del texto de fábrica. La de la declaración no puede ser "fabrica":
     * esa es la que tienen firmada los clientes de Decasa con su texto (Fase 5).
     */
    public static function version(string $clave): string
    {
        return $clave === self::DECLARACION ? 'sodege-1' : 'fabrica';
    }

    /** El texto de fábrica de un esquema. */
    public static function fabrica(string $clave): array
    {
        $out = [];
        foreach (self::de($clave)['campos'] as $c) $out[$c['campo']] = $c['defecto'];

        return $out;
    }

    /** Campos que tienen que llevar un dato sí o sí (sin él el mensaje no sirve). */
    public static function datoObligatorio(string $clave, string $campo): ?string
    {
        return $clave === self::MENSAJES && in_array($campo, ['firma_pedido', 'firma_orden'], true) ? 'enlace' : null;
    }

    private static function campo(
        string $campo, string $tipo, string $etiqueta, mixed $defecto,
        int $max = 255, bool $requerido = false, ?string $ayuda = null,
        int $min = 0, int $maxItems = 20,
    ): array {
        return compact('campo', 'tipo', 'etiqueta', 'defecto', 'max', 'requerido', 'ayuda', 'min', 'maxItems');
    }
}
