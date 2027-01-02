<?php

namespace App\Services\Asistente;

use App\Models\Usuario;

/**
 * Las pantallas a las que el asistente puede llevar a una persona, con lo que
 * se hace en cada una paso a paso.
 *
 * Pedido del usuario (2026-12-03): le escribió "necesito subir una venta" y
 * el asistente contestó una lista genérica ("verifica que haya conexión a la
 * base de datos…"). Ahora el asistente llama `guiar_en_la_app` con una de
 * estas claves, recibe los pasos DE VERDAD de esa pantalla y la app pone un
 * botón "Ir a Nueva orden" y una guía que acompaña mientras la persona está
 * ahí.
 *
 * Seguridad:
 *  - Lista cerrada. El modelo escoge una clave (enum de la herramienta) y
 *    nunca arma una dirección; la app traduce la clave a su ruta con su propia
 *    lista y vuelve a revisar `puedeAbrir` (router) antes de navegar.
 *  - Cada pantalla trae su regla, la misma del guard de rutas
 *    (`puedeAbrir` en decasa-app/src/router/index.js). Si cambia una allá,
 *    cambiarla aquí. A quien no la puede abrir ni se le manda en el enum, ni
 *    se le explica (el prompt solo lista las suyas).
 *  - Bonificaciones (también su Ayuda) va con `acceso_comisiones`, aunque la
 *    ruta de la Ayuda la deja abrir a cualquiera: sin el módulo, el asistente
 *    no habla de comisiones (PermisosAsistente).
 *
 * Los pasos no traen cifras de plata: solo cómo se usa la pantalla. Un paso
 * nuevo de una pantalla (o una pantalla nueva) se escribe aquí; la clave tiene
 * que existir también en `PANTALLAS_DEL_ASISTENTE` de AgentChat.vue.
 */
class GuiaDeLaApp
{
    /**
     * clave => [titulo, para_que, pasos[]]. La clave es el nombre de la ruta
     * en la app (o "perfil-<sección>" para Configuración).
     */
    private const PANTALLAS = [
        'dashboard' => [
            'titulo'   => 'Inicio',
            'para_que' => 'Los accesos a todos tus módulos y los avisos del día.',
            'pasos'    => [
                'Toca el acceso del módulo que necesitas (solo salen los que tu perfil puede abrir).',
                'La campana de arriba tiene tus avisos; los urgentes salen en rojo hasta que los ves.',
                'La barra de abajo se personaliza con "Personalizar barra" (4 accesos y el menú "Más").',
            ],
        ],
        'nueva-orden' => [
            'titulo'   => 'Nueva orden',
            'para_que' => 'Subir una venta (o una restauración) con su cliente, productos, anticipo y firma.',
            'pasos'    => [
                'Paso 1 de 3 — Escoge la tienda y el canal (en tienda, WhatsApp, Instagram…) y busca al cliente por nombre, cédula o celular. Si no existe, créalo ahí mismo.',
                'Paso 2 de 3 — Agrega los productos: búscalos en el catálogo y escoge la versión (medida, tela, color). Si es una cama sin tela definida, se puede vender la medida con "tela por definir". Para algo que no está en el catálogo usa personalizado, diseño especial o mueble único; para restaurar, "Restauración" con sus trabajos.',
                'En cada producto puedes poner descuento (en pesos o %), si va como juego o pieza suelta, la fecha prometida y si se lo lleva ya o lo recoge en la tienda.',
                'Paso 3 de 3 — Anticipo: escoge el porcentaje (30, 50, 70 o 100 %) o escribe el monto, el medio de pago (se puede partir en dos medios) y sube la foto del comprobante. Ojo: pagar con tarjeta, Addi u "otro" hace perder el descuento por pago en efectivo.',
                'Si la venta es compartida, márcala con el otro asesor o con la otra tienda (se parte por la mitad).',
                'Firma: en una venta en tienda el cliente firma la orden y el anexo de garantías en el celular (o subes la foto del papel). Si no está, toca "Enviar al cliente" y le llega un enlace para revisar y firmar; puedes escoger que la orden se cree sola al firmar.',
                'Toca Crear orden. Si te falta algo, "Guardar borrador" la deja guardada sin gastar número y la sigues después, también desde otro aparato.',
            ],
        ],
        'ordenes' => [
            'titulo'   => 'Órdenes',
            'para_que' => 'Ver, buscar y seguir las órdenes: estado, pagos, entregas y chat de cada una.',
            'pasos'    => [
                'Busca por número de orden, nombre del cliente o celular; las activas salen primero y las entregadas al final.',
                'Filtra por estado (en producción, lista para entregar, en camino, entregada…) o por vendedor.',
                'Abre una orden para ver productos, pagos y saldo. Desde ahí registras un abono ("Registrar pago"), editas, sacas el PDF o la imagen y usas el chat de la orden (con @ avisas a un compañero).',
                'Corregir un pago o algo que mueve plata: si eres vendedor se pide con motivo y lo aprueba un supervisor.',
                'La pestaña Restauración muestra solo las restauraciones.',
            ],
        ],
        'cotizaciones' => [
            'titulo'   => 'Cotizaciones',
            'para_que' => 'Propuestas para el cliente que no apartan inventario ni gastan número de orden.',
            'pasos'    => [
                'Crea una cotización (se arma como una Nueva orden, sin anticipo ni firma; el cliente es opcional).',
                'Mándala por correo o en PDF.',
                'Márcala como enviada o perdida según cómo vaya; el sistema avisa a quien la hizo cuando está por vencer.',
                'Si el cliente acepta, "Convertir a orden" la vuelve una venta con su número.',
            ],
        ],
        'clientes' => [
            'titulo'   => 'Clientes',
            'para_que' => 'La base de clientes, con sus órdenes y datos de contacto.',
            'pasos'    => [
                'Busca al cliente por nombre, cédula o celular; el sistema avisa si ya existe antes de crear uno repetido.',
                'Abre la ficha para ver sus órdenes y corregir sus datos.',
                'La pestaña Redes (si tienes el módulo) tiene los interesados que llegaron por WhatsApp, Instagram, llamada o visita; "Pasar a clientes" los vuelve clientes.',
            ],
        ],
        'inventario' => [
            'titulo'   => 'Inventario',
            'para_que' => 'El stock de cada tienda por producto y versión: físico, apartado para clientes y libre.',
            'pasos'    => [
                'Escoge la tienda arriba (o "Todas las tiendas") y la categoría.',
                'Cada tarjeta muestra lo libre para vender y lo apartado; toca el producto para ver sus versiones (medida, tela, color).',
                'El botón Copiar arma un texto listo para WhatsApp con el precio, las medidas y las telas con stock.',
                'Las promociones de la tienda salen con la etiqueta 🏷️.',
                'Para mover mercancía entre tiendas se usa Traslado; desde la fábrica, Surtir.',
            ],
        ],
        'reserva' => [
            'titulo'   => 'Reserva de Fábrica',
            'para_que' => 'Lo que está terminado en la fábrica, sin tienda todavía.',
            'pasos'    => [
                'Mira qué hay en la fábrica, ordenado de más a menos stock y por versión.',
                'Desde aquí se surte a las tiendas o se aparta para una orden.',
            ],
        ],
        'surtir' => [
            'titulo'   => 'Traslado y surtir',
            'para_que' => 'Mover mercancía de una tienda a otra, o de la fábrica a las tiendas.',
            'pasos'    => [
                'Escoge de dónde sale y a dónde va.',
                'Agrega los productos y las cantidades (con su versión).',
                'Escoge quién lo recibe; el traslado queda pendiente hasta que esa persona lo acepta en Inventario.',
            ],
        ],
        'telas' => [
            'titulo'   => 'Telas',
            'para_que' => 'Los metros de tela disponibles, apartados y libres por marca, tipo y color.',
            'pasos'    => [
                'Busca la tela por marca o color.',
                'Descuenta lo que se usó o recarga lo que llegó (según tu permiso).',
            ],
        ],
        'produccion' => [
            'titulo'   => 'Producción',
            'para_que' => 'El taller: qué se está fabricando, en qué paso va y qué está atrasado.',
            'pasos'    => [
                'Filtra por estado o busca la orden. Un vendedor ve aquí sus propios pedidos.',
                'Cada pieza muestra su paso (ebanistería, tapizado, laca…) y su fecha de compromiso.',
                'Quien maneja producción arranca, pasa de un paso a otro y cancela piezas desde la tarjeta.',
            ],
        ],
        'carga-trabajo' => [
            'titulo'   => 'Carga de trabajo',
            'para_que' => 'Cuánto trabajo hay: órdenes por entregar y piezas en cada paso del taller.',
            'pasos'    => [
                'Arriba: órdenes por entregar, atrasadas y cuántas tienen algo por fabricar.',
                'Abajo: cada paso del taller con lo que tiene y lo que le espera; toca uno para ver la lista.',
            ],
        ],
        'despacho' => [
            'titulo'   => 'Despacho',
            'para_que' => 'Armar las rutas de entrega y seguir lo que va en camino.',
            'pasos'    => [
                'En la cola salen las órdenes listas para entregar.',
                'Arma la ruta: escoge el conductor, el día y las paradas.',
                'Sigue lo que va en camino; las devoluciones y lo que hay que recoger tienen su pestaña.',
            ],
        ],
        'facturacion-electronica' => [
            'titulo'   => 'Facturación electrónica',
            'para_que' => 'Facturar en Alegra lo que se entregó.',
            'pasos'    => [
                'Salen las órdenes entregadas por facturar (las del día y las atrasadas).',
                'Abre una, revisa los datos del cliente y los productos con sus pruebas.',
                'Toca Facturar; lo que hay que terminar en Alegra queda indicado ahí mismo.',
            ],
        ],
        'caja' => [
            'titulo'   => 'Caja',
            'para_que' => 'El efectivo de la tienda: ventas, ingresos, egresos y devoluciones.',
            'pasos'    => [
                'Mira el balance de la caja de tu tienda.',
                'Registra un egreso o un ingreso manual con su motivo y comprobante.',
                'Un movimiento equivocado no se borra: se anula y queda tachado.',
            ],
        ],
        'consultas' => [
            'titulo'   => 'Consultar costo',
            'para_que' => 'Pedirle a fábrica el costo de algo que no está en el catálogo.',
            'pasos'    => [
                'Crea la consulta con la descripción, las medidas y fotos o bocetos.',
                'Fábrica la responde con el costo; te llega el aviso.',
                'Con la respuesta ya puedes poner el precio en la orden.',
            ],
        ],
        'costos' => [
            'titulo'   => 'Costos',
            'para_que' => 'Las fichas técnicas (materiales y mano de obra) y las tarifas de fabricación.',
            'pasos'    => [
                'Los productos de Inventario sin receta salen "en espera".',
                'Abre la ficha y agrega materiales y mano de obra; el costo se calcula solo.',
                'Materiales y Tarifas tienen los precios que usan todas las fichas.',
            ],
        ],
        'comisiones' => [
            'titulo'   => 'Bonificaciones',
            'para_que' => 'Cuánto lleva cada persona, qué está listo para pagar y por qué.',
            'pasos'    => [
                'Listas: lo que ya se puede pagar, por persona, con el porqué de cada cifra.',
                'Pendientes: lo que todavía espera (el pago del cliente, la fecha o la meta).',
                'Pagadas y Resumen: lo ya pagado y el mes completo.',
                'El botón Excel saca el mes, lo por pagar, una tienda o una persona.',
            ],
        ],
        'comisiones-ayuda' => [
            'titulo'   => 'Ayuda de Bonificaciones',
            'para_que' => 'Cómo se calcula cada bonificación, con ejemplos.',
            'pasos'    => [
                'Lee la sección del caso que te interesa (tienda con meta, sin meta, restauraciones, ventas compartidas).',
            ],
        ],
        'mis-stats' => [
            'titulo'   => 'Mis estadísticas',
            'para_que' => 'Cuánto has vendido, comparado con el período anterior.',
            'pasos'    => [
                'Escoge el período arriba.',
                'Mira lo vendido, lo cobrado y lo que más vendes; el avance de la meta cuenta solo lo que ya tiene el pago requerido.',
            ],
        ],
        'reportes' => [
            'titulo'   => 'Reportes',
            'para_que' => 'Ventas de toda la empresa por tienda, vendedor, canal y producto; cartera.',
            'pasos'    => [
                'Escoge el período y la tienda.',
                'Recorre las pestañas: ventas, tiendas, vendedores, productos y cartera (saldos por cobrar y a favor).',
                'Entradas muestra lo que entró por transferencia, tarjeta, Addi y efectivo, con cada pago.',
            ],
        ],
        'redes' => [
            'titulo'   => 'Redes',
            'para_que' => 'Las conversaciones de WhatsApp e Instagram que Elena pasa a un asesor.',
            'pasos'    => [
                'Toma la tarjeta del cliente para atenderlo (el bot se calla mientras tanto).',
                'Cuando termines, márcala como terminada.',
                'Métricas muestra cuántas llegaron y cuántas se atendieron.',
            ],
        ],
        'citas' => [
            'titulo'   => 'Citas y visitas',
            'para_que' => 'Las citas de clientes y las visitas a domicilio asignadas.',
            'pasos'    => [
                'Mira el calendario con las citas y visitas.',
                'Asigna una visita a quien va a la casa del cliente (la orden es opcional).',
                'Ciérrala como Realizada o No realizada con la razón.',
            ],
        ],
        'compras' => [
            'titulo'   => 'Compras',
            'para_que' => 'Las compras a proveedores y lo que se les debe.',
            'pasos'    => [
                'Registra la compra o la factura del proveedor.',
                'Anota los abonos a medida que se pagan.',
            ],
        ],
        'proveedores' => [
            'titulo'   => 'Proveedores',
            'para_que' => 'Los datos de los proveedores.',
            'pasos'    => [
                'Busca o crea el proveedor con sus datos de contacto.',
            ],
        ],
        'nomina' => [
            'titulo'   => 'Nómina',
            'para_que' => 'Pagos a los trabajadores, novedades, horas extra, préstamos y prestaciones.',
            'pasos'    => [
                'En Gente cada trabajador tiene Faltas y novedades, Horas extra, Adelanto y Préstamos.',
                'Los ciclos por pagar salen por persona; se pagan del más viejo al más nuevo.',
                'Ajustes (arriba) tiene horas extra, lo que paga la empresa y prestaciones.',
            ],
        ],
        'finanzas' => [
            'titulo'   => 'Finanzas',
            'para_que' => 'Cómo va la empresa en plata: resultados, flujo de caja y próximos pagos.',
            'pasos'    => [
                'El resumen muestra el mes; abajo están los próximos pagos.',
                'Entradas muestra lo que entró en el mes por cada medio de pago, con cada pago.',
                'Con "+ Gasto" registras un gasto fijo o variable.',
            ],
        ],
        'usuarios' => [
            'titulo'   => 'Trabajadores',
            'para_que' => 'Las fichas de los trabajadores: rol, tienda, módulos y avisos.',
            'pasos'    => [
                'Abre la ficha de la persona.',
                'Ahí cambias su rol, su tienda, sus módulos y los grupos de avisos que le llegan.',
            ],
        ],
        'gestion' => [
            'titulo'   => 'Gestión',
            'para_que' => 'La configuración de la empresa: roles, tiendas, catálogos, documentos y ajustes.',
            'pasos'    => [
                'Roles y Tiendas: quién es quién y las sedes.',
                'Catálogos: los catálogos visuales que se le mandan al cliente.',
                'Documentos: el texto del anexo, la orden de entrega y los datos de la empresa.',
                'Ajustes: interruptores del sistema (avisos de entrega, tela por definir…).',
            ],
        ],
        'perfil-cuenta' => [
            'titulo'   => 'Mi cuenta',
            'para_que' => 'Tus datos y tu foto.',
            'pasos'    => ['Revisa tus datos y toca Guardar.'],
        ],
        'perfil-notificaciones' => [
            'titulo'   => 'Notificaciones',
            'para_que' => 'Los avisos en este aparato, cuáles te llegan urgentes y cuáles en un resumen al día.',
            'pasos'    => [
                'Activa los avisos en este aparato para que te lleguen al celular.',
                'Escoge qué avisos te llegan urgentes.',
                'En "Avisos que se repiten" escoge si te llegan uno por uno o en un resumen al día.',
            ],
        ],
        'perfil-apariencia' => [
            'titulo'   => 'Apariencia',
            'para_que' => 'Modo claro u oscuro.',
            'pasos'    => ['Escoge claro u oscuro.'],
        ],
        'perfil-firma' => [
            'titulo'   => 'Mi firma',
            'para_que' => 'La firma que sale en tus documentos.',
            'pasos'    => ['Dibuja tu firma y guárdala.'],
        ],
        'perfil-perfiles' => [
            'titulo'   => 'Varios perfiles',
            'para_que' => 'Usar dos cuentas en el mismo aparato y cambiar entre ellas.',
            'pasos'    => [
                'Agrega la otra cuenta.',
                'La otra persona lo autoriza con su propia sesión; después se cambia con un toque.',
            ],
        ],
        'perfil-seguridad' => [
            'titulo'   => 'Seguridad',
            'para_que' => 'Cambiar tu contraseña y ver o cerrar tus sesiones abiertas.',
            'pasos'    => ['En Mis sesiones ves dónde está abierta tu cuenta y cierras la que no reconozcas.', 'Para cambiar la contraseña, escribe la actual y la nueva.'],
        ],
    ];

    /** ¿Esta persona puede abrir la pantalla? Lo mismo que `puedeAbrir` del router. */
    public static function puedeAbrir(Usuario $u, string $clave): bool
    {
        if (! isset(self::PANTALLAS[$clave])) {
            return false;
        }
        $sup = $u->rol === 'supervisor';
        $p   = fn (string $columna) => $u->tienePermiso($columna);

        return match ($clave) {
            'nueva-orden'             => $p('acceso_nueva_orden'),
            'ordenes'                 => $p('acceso_ordenes'),
            'cotizaciones'            => $p('acceso_cotizaciones'),
            'clientes'                => $p('acceso_clientes'),
            'caja'                    => $p('acceso_caja'),
            'mis-stats'               => $p('acceso_estadisticas'),
            'consultas'               => $p('acceso_consultas_costo') || (bool) $u->acceso_costos,
            'reserva'                 => (bool) $u->acceso_reserva,
            'surtir'                  => (bool) $u->acceso_surtir || $p('acceso_traslado'),
            'telas'                   => $sup || (bool) $u->acceso_telas || (bool) $u->recarga_telas,
            'produccion'              => $u->rol === 'vendedor' || self::veProduccion($u),
            'carga-trabajo'           => $sup || self::veProduccion($u),
            'despacho'                => (bool) $u->acceso_despacho,
            'facturacion-electronica' => $sup || (bool) $u->facturacion,
            'costos'                  => (bool) $u->acceso_costos,
            'comisiones', 'comisiones-ayuda' => PermisosAsistente::veComisiones($u),
            'redes'                   => (bool) $u->acceso_redes,
            'compras'                 => (bool) $u->acceso_compras,
            'proveedores'             => $sup || (bool) $u->acceso_proveedores,
            'nomina'                  => (bool) $u->acceso_nomina,
            'finanzas'                => PermisosAsistente::veFinanzas($u),
            'reportes'                => $u->veReportes(),
            'usuarios', 'gestion'     => $sup,
            'inventario'              => $u->tienePermiso('acceso_inventario'),
            // Inicio, Citas y Configuración: todo el que usa el chat.
            default                   => true,
        };
    }

    /** Las claves que esta persona puede abrir, en el orden de la lista. */
    public static function clavesPara(Usuario $u): array
    {
        return array_values(array_filter(
            array_keys(self::PANTALLAS),
            fn ($c) => self::puedeAbrir($u, $c)
        ));
    }

    /** Lo que recibe el modelo (y la app como botón y guía). Null si no la puede abrir. */
    public static function pantalla(Usuario $u, string $clave): ?array
    {
        if (! self::puedeAbrir($u, $clave)) {
            return null;
        }
        $p = self::PANTALLAS[$clave];

        return [
            'pantalla' => $clave,
            'titulo'   => $p['titulo'],
            'para_que' => $p['para_que'],
            'pasos'    => $p['pasos'],
        ];
    }

    /** "- Nueva orden: subir una venta…" para el prompt, solo con lo suyo. */
    public static function mapaPara(Usuario $u): string
    {
        return implode("\n", array_map(
            fn ($c) => '- ' . $c . ' → ' . self::PANTALLAS[$c]['titulo'] . ': ' . self::PANTALLAS[$c]['para_que'],
            self::clavesPara($u)
        ));
    }

    /** El título de una pantalla que la persona puede abrir (para "dónde está ahora"). */
    public static function titulo(Usuario $u, string $clave): ?string
    {
        return self::puedeAbrir($u, $clave) ? self::PANTALLAS[$clave]['titulo'] : null;
    }

    private static function veProduccion(Usuario $u): bool
    {
        if ($u->acceso_produccion || $u->ve_produccion) {
            return true;
        }
        try {
            return $u->veProduccion();
        } catch (\Throwable) {
            return false;
        }
    }
}
