<?php

namespace App\Support;

/**
 * Qué avisos manda el sistema, agrupados como los entiende la gente, para que
 * en Trabajadores se puedan apagar por persona.
 *
 * Pedido del dueño (2026-10-22): "hay supervisores que no necesitan las de
 * cambios de dinero, ni productos atrasados ni las de próximos de entrega pero
 * sí las de nuevas ventas, chats…". Se apaga por GRUPO y no por tipo: los ~60
 * tipos del código son detalles ("orden lista", "paso terminado", "en
 * producción" son todos el avance del taller) y una lista de 60 interruptores
 * nadie la entiende.
 *
 * Cada tipo que se le pase a NotificacionService::crear tiene que estar en un
 * grupo (lo revisa TiposNotificacionTest). Un tipo nuevo sin grupo llega siempre.
 *
 * `columna`: dos grupos ya tenían su interruptor propio en `usuarios` desde
 * antes (y se revisan donde se manda el aviso, no aquí): se siguen guardando
 * ahí para no cambiar a quién le llegan hoy. El de agotados es al revés que
 * los demás: le llega solo a quien lo tenga prendido (el que surte).
 *
 * `aviso`: grupos de algo que esa persona tiene que HACER (aprobar, validar,
 * salir a una ruta). Se pueden apagar igual, pero la pantalla advierte.
 */
class TiposNotificacion
{
    public const GRUPOS = [
        'permisos' => [
            'nombre'      => 'Permisos delicados',
            'descripcion' => 'Cuando un supervisor le da a alguien Facturación, Costos, Bonificaciones, Nómina, Finanzas, Compras o Despacho, y cuando un supervisor o quien maneja plata entra desde un aparato nuevo. También cuando alguien sin correo confirmado pide cambiar su contraseña, y cuando alguien corrige su propio nombre o documento. Solo al super admin.',
            'tipos'       => ['permiso_delicado', 'aparato_nuevo_equipo', 'olvido_clave_equipo', 'datos_cambiados_equipo'],
        ],
        'cuenta' => [
            'nombre'      => 'Cambios en tu cuenta',
            'descripcion' => 'Cuando otra persona le cambia el correo o la contraseña con que entra al programa, cambia su código para entrar, alguien falla varias veces su contraseña o su código, o entran a su cuenta desde un aparato nuevo (solo a supervisores y quien maneja plata).',
            'tipos'       => ['cuenta_cambiada', 'intentos_de_entrada', 'aparato_nuevo'],
            'aviso'       => 'Sin este aviso no se entera si alguien le cambia la cuenta o intenta entrar por ella.',
        ],
        'ventas' => [
            'nombre'      => 'Nuevas ventas',
            'descripcion' => 'Cada orden o restauración nueva, la venta de una tienda con producto de otra y el producto tomado de la reserva de fábrica.',
            'tipos'       => ['venta_nueva', 'venta_otra_tienda', 'reserva_fabrica'],
        ],
        'asignar_fecha' => [
            'nombre'      => 'Órdenes para asignar fecha',
            'descripcion' => 'Cuando entra una orden que necesita fecha de entrega. Solo a supervisores.',
            'tipos'       => ['asignar_fecha'],
            'columna'     => 'notif_asignar_fecha',
        ],
        'pagos' => [
            'nombre'      => 'Abonos y facturación',
            'descripcion' => 'Cada pago registrado en una orden (a quien factura), los cambios por garantía con diferencia para revisar la factura y las facturas electrónicas que no salieron o que ya no cuadran.',
            'tipos'       => ['abono_registrado', 'facturar', 'factura_electronica'],
        ],
        'cambios_dinero' => [
            'nombre'      => 'Cambios de plata en órdenes',
            'descripcion' => 'Cuando cambia el valor de una orden ya facturada, el descuento por pago en efectivo se pierde o se devuelve, una caja se cierra con faltante o sobrante, o queda abierta de un día para otro.',
            'tipos'       => ['cambio_dinero', 'descuento_devuelto', 'descuento_revertido', 'caja_descuadre', 'caja_abierta'],
            'urgente_siempre' => 'Estos ya llegan siempre como urgentes: son cambios de plata.',
        ],
        'solicitudes' => [
            'nombre'      => 'Solicitudes de cambio',
            'descripcion' => 'Lo que un vendedor le pide aprobar a un supervisor (precio, abono, anticipo) y la respuesta que recibe el vendedor.',
            'tipos'       => ['solicitud_cambio', 'solicitud_cambio_respuesta'],
            'aviso'       => 'Si es quien aprueba, sin este aviso tiene que revisar las solicitudes a mano.',
        ],
        'ordenes' => [
            'nombre'      => 'Cambios en las órdenes',
            'descripcion' => 'Una orden editada o cancelada, y cuando ya tiene fecha de entrega.',
            'tipos'       => ['orden_editada', 'cancelado', 'fecha_asignada'],
        ],
        'produccion' => [
            'nombre'      => 'Avance de producción',
            'descripcion' => 'Lo que entra al taller, lo programado (y a quién se le asigna), cada paso terminado o asignado, y cuando una orden queda lista para entregar.',
            'tipos'       => ['en_produccion', 'paso_produccion', 'listo_entrega', 'produccion', 'producto_por_completar', 'prefabricado_bajo_minimo', 'produccion_programada'],
        ],
        'atrasados' => [
            'nombre'      => 'Productos atrasados',
            'descripcion' => 'Cuando un producto de una orden pasó la fecha prometida y no está listo o no se ha entregado. No son las rutas de despacho (esas van en Despacho y entregas).',
            'tipos'       => ['retrasado'],
        ],
        'por_entregar' => [
            'nombre'      => 'Próximos a entregar',
            'descripcion' => 'Las órdenes que se entregan hoy y las que están por vencer su fecha.',
            'tipos'       => ['entrega_hoy', 'por_vencer'],
        ],
        'entregas' => [
            'nombre'      => 'Despacho y entregas',
            'descripcion' => 'Orden entregada, entrega con novedad, ruta asignada o reprogramada, ruta de despacho que no salió el día que tocaba (solo supervisores), producto que volvió en el camión y recogidas.',
            'tipos'       => ['entregado', 'entrega_con_novedad', 'despacho_asignado', 'ruta_atrasada', 'devolucion', 'despacho'],
            'aviso'       => 'A un conductor este aviso le dice qué ruta le asignaron.',
        ],
        'chats' => [
            'nombre'      => 'Mensajes y chats',
            'descripcion' => 'Cuando le escriben en el chat de una orden o de una consulta de precio.',
            'tipos'       => ['orden_mensaje', 'consulta_costo_mensaje'],
        ],
        'consultas_precio' => [
            'nombre'      => 'Consultas de precio',
            'descripcion' => 'Una consulta de precio nueva para responder, y cuando le responden la suya.',
            'tipos'       => ['consulta_costo_nueva', 'consulta_costo_respondida'],
            'aviso'       => 'Si es quien pone los precios, sin este aviso no se entera de las consultas nuevas.',
        ],
        'cotizaciones' => [
            'nombre'      => 'Cotizaciones por vencer',
            'descripcion' => 'Una cotización suya que está por vencer o que ya venció.',
            'tipos'       => ['cotizacion_por_vencer', 'cotizacion_vencida'],
        ],
        'garantias' => [
            'nombre'      => 'Garantías',
            'descripcion' => 'Garantías reportadas, aprobadas o con visita programada.',
            'tipos'       => ['garantia'],
        ],
        'firmas' => [
            'nombre'      => 'Firmas del cliente',
            'descripcion' => 'Cuando el cliente firma el anexo por el enlace o pide un cambio en lo que va a firmar.',
            'tipos'       => ['anexo_firmado', 'anexo_cambio'],
        ],
        'traslados' => [
            'nombre'      => 'Traslados y surtido',
            'descripcion' => 'Mercancía que se manda entre tiendas: enviada, recibida, aceptada, rechazada o que no se pudo mover.',
            'tipos'       => [
                'traslado_pendiente', 'traslado_aceptado', 'traslado_rechazado', 'traslado_recibido',
                'traslado_completado', 'traslado_fallido',
                'surtido_enviado', 'surtido_aceptado', 'surtido_rechazado', 'surtido_cancelado',
            ],
            'aviso'       => 'Si es quien valida lo que llega a su tienda, sin este aviso tiene que revisarlo a mano.',
        ],
        'reemplazos' => [
            'nombre'      => 'Reemplazos',
            'descripcion' => 'Cuando alguien va a cubrir o a apoyar en otra tienda: a quien va, a quien cubre y a los de esa tienda.',
            'tipos'       => ['reemplazo_asignado'],
        ],
        'agotados' => [
            'nombre'      => 'Producto agotado',
            'descripcion' => 'Cuando se vende la última unidad de un producto. Le llega solo a quien lo tenga prendido (normalmente quien surte).',
            'tipos'       => ['stock_agotado'],
            'columna'     => 'notif_stock',
        ],
        'telas' => [
            'nombre'      => 'Telas recargadas',
            'descripcion' => 'Cuando se agregan metros de una tela al inventario.',
            'tipos'       => ['tela_recargada'],
        ],
        'redes' => [
            'nombre'      => 'Redes y citas',
            'descripcion' => 'Clientes de WhatsApp e Instagram que pide pasar Elena y los recordatorios de citas.',
            'tipos'       => ['redes', 'cita_recordatorio'],
        ],
        'visitas' => [
            'nombre'      => 'Visitas asignadas',
            'descripcion' => 'Cuando alguien le asigna una visita o tarea (Citas), el recordatorio del día, si se la cambian o cancelan, y cómo terminó una que esta persona asignó.',
            'tipos'       => ['visita_asignada', 'visita_cambio', 'visita_cerrada', 'visita_recordatorio'],
            'aviso'       => 'Si es quien hace las visitas, sin este aviso no se entera de las que le asignan.',
        ],
        'encargos' => [
            'nombre'      => 'Encargos y herramientas',
            'descripcion' => 'Cuando toca revisar los encargos y los descuentos por herramienta perdida.',
            'tipos'       => ['encargo_revision', 'encargo_descuento'],
        ],
        'comisiones' => [
            'nombre'      => 'Bonificaciones',
            'descripcion' => 'El día de pago: cuántas personas y cuánta plata hay en bonificaciones listas para entregar.',
            'tipos'       => ['comisiones'],
        ],
        'finanzas' => [
            'nombre'      => 'Finanzas',
            'descripcion' => 'Gastos por vencer y el resumen financiero del mes.',
            'tipos'       => ['finanzas'],
        ],
        'costos' => [
            'nombre'      => 'Costo real',
            'descripcion' => 'Cuando una pieza del taller sale más cara que lo estimado en su receta.',
            'tipos'       => ['costo_real_alto'],
        ],
        'compras' => [
            'nombre'      => 'Compras',
            'descripcion' => 'Órdenes de compra que esperan aprobación, las aprobadas o devueltas, y lo que llegó del proveedor.',
            'tipos'       => ['compra_por_aprobar', 'compra_aprobada', 'compra_recibida'],
        ],
    ];

    private static ?array $grupoDeTipo = null;

    /**
     * De qué módulo de Gestión → Módulos es cada grupo de avisos. Con el módulo
     * apagado, esos avisos no salen. Los grupos que no están aquí (ventas,
     * pagos, órdenes, producción…) son del corazón del programa y salen siempre.
     */
    public const MODULO_DEL_GRUPO = [
        'redes'            => 'redes',
        'visitas'          => 'citas',
        'cotizaciones'     => 'cotizaciones',
        'consultas_precio' => 'consultas',
        'encargos'         => 'encargos',
        'telas'            => 'telas',
        'comisiones'       => 'comisiones',
        'finanzas'         => 'finanzas',
        'compras'          => 'compras',
    ];

    /** El módulo del que es este tipo de aviso, o null si sale siempre. */
    public static function moduloDe(string $tipo): ?string
    {
        // Recordatorio de cita de Redes: es de Citas, no de Redes.
        if ($tipo === 'cita_recordatorio') return 'citas';
        $grupo = self::grupoDe($tipo);

        return $grupo ? (self::MODULO_DEL_GRUPO[$grupo] ?? null) : null;
    }

    /** El grupo al que pertenece un tipo, o null si no está en ninguno (llega siempre). */
    public static function grupoDe(string $tipo): ?string
    {
        if (self::$grupoDeTipo === null) {
            self::$grupoDeTipo = [];
            foreach (self::GRUPOS as $clave => $g) {
                foreach ($g['tipos'] as $t) self::$grupoDeTipo[$t] = $clave;
            }
        }
        return self::$grupoDeTipo[$tipo] ?? null;
    }

    /** Claves que se guardan en `usuarios.notificaciones_apagadas` (sin las de columna propia). */
    public static function clavesApagables(): array
    {
        return array_keys(array_filter(self::GRUPOS, fn ($g) => empty($g['columna'])));
    }

    // ── Urgentes por persona ────────────────────────────────────────────────
    //
    // Pedido del usuario (2026-11-17): que cuando a alguien lo arroban en el
    // chat de una orden le llegue como urgente (rojo y fijado arriba de la
    // campana hasta que lo ve o lo borra), y que cada uno desde su perfil, o un
    // supervisor desde Trabajadores, escoja qué otros avisos quiere así. Solo
    // se ofrecen los que tiene prendidos y le pueden llegar por su rol.
    //
    // Esto solo AGREGA urgencia: lo que el código ya manda urgente (cambios de
    // plata, garantías y devoluciones por decidir…) sigue urgente siempre.

    /** Clave aparte de los grupos: lo arrobaron en el chat de una orden. */
    public const MENCIONES = 'menciones';

    public const MENCIONES_INFO = [
        'nombre'      => 'Cuando me arroban en un chat',
        'descripcion' => 'Un mensaje del chat de una orden donde le preguntan directamente (@).',
    ];

    /** Lo de fábrica, mientras la persona no escoja nada (columna en null). */
    public const URGENTES_DE_FABRICA = [self::MENCIONES];

    /** Todas las claves que se pueden marcar urgentes. */
    public static function clavesUrgentes(): array
    {
        return [self::MENCIONES, ...array_keys(self::GRUPOS)];
    }

    /** ¿Este tipo de aviso le llega urgente a esta persona porque lo escogió? */
    public static function esUrgente(int $usuarioId, string $tipo): bool
    {
        $grupo = self::grupoDe($tipo);
        return $grupo !== null && in_array($grupo, self::urgentesDe($usuarioId), true);
    }

    /** ¿Que lo arroben en un chat le llega urgente? (de fábrica, sí) */
    public static function mencionEsUrgente(int $usuarioId): bool
    {
        return in_array(self::MENCIONES, self::urgentesDe($usuarioId), true);
    }

    public static function urgentesDe(int $usuarioId): array
    {
        self::cargarPreferencias();
        return self::$urgentes[$usuarioId] ?? self::URGENTES_DE_FABRICA;
    }

    /**
     * ¿Este grupo le puede llegar a esta persona por lo que hace?
     *
     * Es para no ofrecerle a un conductor "Bonificaciones" o "Finanzas" como
     * urgentes. Es generoso a propósito: si hay duda, se muestra (lo peor que
     * pasa es un interruptor que no usa). Además, lo que ya le ha llegado
     * alguna vez se muestra siempre (`$yaLeLlegaron`), por si un aviso le llega
     * por un camino que esta lista no conoce.
     */
    public static function leLlegaPorRol(\App\Models\Usuario $u, string $clave, array $yaLeLlegaron = []): bool
    {
        if ($u->rol === 'supervisor' || in_array($clave, $yaLeLlegaron, true)) return true;

        $vende     = $u->rol === 'vendedor';
        $conduce   = $u->rol === 'conductor';
        $taller    = ! $vende && ! $conduce;   // ebanista, tapicero, producción…
        $produce   = $taller || (bool) $u->gestiona_produccion || (bool) $u->acceso_produccion;
        $factura   = (bool) $u->facturacion;
        $despacha  = $conduce || (bool) $u->acceso_despacho || (bool) $u->acceso_entregas;
        $surte     = (bool) $u->acceso_surtir || (bool) ($u->acceso_traslado ?? false) || (bool) $u->acceso_reserva || $vende;
        $encargos  = (bool) $u->lleva_encargos || (bool) $u->acceso_encargos || (bool) $u->revisa_encargos;

        return match ($clave) {
            self::MENCIONES, 'chats' => ! $conduce || (bool) $u->gestiona_produccion,
            'ventas'           => $vende || $factura,
            'asignar_fecha'    => false,                         // solo supervisores
            'permisos'         => (bool) ($u->es_super_admin ?? false),
            'pagos', 'cambios_dinero' => $factura,
            'solicitudes'      => $vende,
            'ordenes'          => $vende || $produce || $factura || $despacha,
            'produccion', 'atrasados' => $vende || $produce,
            'por_entregar'     => $vende || $despacha || $produce,
            'entregas'         => $vende || $despacha || $factura,
            'consultas_precio' => $vende || (bool) $u->acceso_costos || $u->rol === 'ebanista',
            'cotizaciones', 'firmas' => $vende,
            'garantias'        => $vende || $produce || $despacha,
            'traslados'        => $surte,
            'agotados'         => $surte || (bool) $u->notif_stock,
            'telas'            => (bool) $u->acceso_telas || $produce,
            'redes'            => (bool) $u->acceso_redes,
            // A cualquiera activo se le puede asignar una visita.
            'visitas'          => true,
            'encargos'         => $encargos,
            'comisiones'       => (bool) $u->acceso_comisiones,
            'finanzas'         => (bool) $u->acceso_finanzas,
            'compras'          => (bool) ($u->acceso_compras ?? false),
            'costos'           => (bool) ($u->acceso_costos ?? false),
            default            => true,
        };
    }

    /** Los grupos de avisos que de verdad le han llegado a esta persona. */
    public static function gruposQueLeHanLlegado(int $usuarioId): array
    {
        $tipos = \DB::table('notificaciones')->where('usuario_id', $usuarioId)
            ->distinct()->pluck('tipo')->all();
        return array_values(array_unique(array_filter(array_map(fn ($t) => self::grupoDe((string) $t), $tipos))));
    }

    // ── Uno por uno o un resumen al día ─────────────────────────────────────
    //
    // Pedido del usuario (2026-12-03): los avisos de productos atrasados
    // llegaban uno por uno ("a mí me molesta mucho"). Que cada persona escoja:
    // uno por uno (como siempre) o UN aviso al día ("tienes N órdenes
    // atrasadas") que adentro trae la lista, cada orden se despliega y se puede
    // abrir. Las dos formas quedan; de fábrica, uno por uno.
    //
    // Solo son los avisos que mandan las tareas de la mañana, uno por cosa
    // (NotificacionService::agrupando). Lo que pasa en el momento (alguien
    // marca una pieza como retrasada a mano) sigue llegando suelto.
    //
    // `grupo`: el grupo de arriba al que pertenecen esos tipos. Si la persona
    // lo apagó, no hay nada que resumir y no se le ofrece.
    // `titulo`: cómo se llama el resumen con N cosas (%d = cuántas).
    // `completo`: en resumen la lista trae TODO lo que sigue así hoy, no solo
    // lo nuevo. Uno por uno eso sería ruido (por eso lo viejo se recuerda solo
    // los lunes); en una sola línea al día es justo lo que se quiere saber.

    public const RESUMIBLES = [
        'atrasados' => [
            'nombre'      => 'Productos atrasados',
            'descripcion' => 'Productos de órdenes que pasaron la fecha prometida (en el taller o sin entregar). En resumen: un aviso al día con todas las órdenes atrasadas.',
            'tipos'       => ['retrasado'],
            'grupo'       => 'atrasados',
            'titulo'      => ['1 orden atrasada', '%d órdenes atrasadas'],
            'cuenta'      => 'ordenes',
            'completo'    => true,
        ],
        'entrega_hoy' => [
            'nombre'      => 'Entregas de hoy',
            'descripcion' => 'Los productos que se tienen que entregar hoy.',
            'tipos'       => ['entrega_hoy'],
            'grupo'       => 'por_entregar',
            'titulo'      => ['1 orden se entrega hoy', '%d órdenes se entregan hoy'],
            'cuenta'      => 'ordenes',
        ],
        'por_vencer' => [
            'nombre'      => 'Entregas próximas',
            'descripcion' => 'Los productos a los que les faltan pocos días para la fecha prometida.',
            'tipos'       => ['por_vencer'],
            'grupo'       => 'por_entregar',
            'titulo'      => ['1 orden vence pronto', '%d órdenes vencen pronto'],
            'cuenta'      => 'ordenes',
        ],
        'rutas_atrasadas' => [
            'nombre'      => 'Rutas de despacho atrasadas',
            'descripcion' => 'Rutas de despacho que no salieron el día programado. Es otra cosa que las órdenes atrasadas: aquí se mira el camión, no el producto.',
            'tipos'       => ['ruta_atrasada'],
            'grupo'       => 'entregas',
            'titulo'      => ['1 ruta de despacho atrasada', '%d rutas de despacho atrasadas'],
            'cuenta'      => 'items',
            'completo'    => true,
        ],
        'cotizaciones' => [
            'nombre'      => 'Cotizaciones por vencer',
            'descripcion' => 'Sus cotizaciones que están por vencer o que vencieron ayer.',
            'tipos'       => ['cotizacion_por_vencer', 'cotizacion_vencida'],
            'grupo'       => 'cotizaciones',
            'titulo'      => ['1 cotización por vencer', '%d cotizaciones por vencer o vencidas'],
            'cuenta'      => 'items',
        ],
        'recordatorios' => [
            'nombre'      => 'Citas y visitas del día',
            'descripcion' => 'El recordatorio de las citas de hoy y mañana y de las visitas de hoy.',
            'tipos'       => ['cita_recordatorio', 'visita_recordatorio'],
            'grupo'       => 'redes',
            'titulo'      => ['1 cita o visita', '%d citas y visitas'],
            'cuenta'      => 'items',
        ],
    ];

    private static ?array $resumibleDeTipo = null;

    /** El resumible al que pertenece un tipo, o null si siempre llega suelto. */
    public static function resumibleDe(string $tipo): ?string
    {
        if (self::$resumibleDeTipo === null) {
            self::$resumibleDeTipo = [];
            foreach (self::RESUMIBLES as $clave => $r) {
                foreach ($r['tipos'] as $t) self::$resumibleDeTipo[$t] = $clave;
            }
        }
        return self::$resumibleDeTipo[$tipo] ?? null;
    }

    /** ¿Esta persona quiere este tipo de aviso en el resumen del día? */
    public static function vaEnResumen(int $usuarioId, string $tipo): bool
    {
        $clave = self::resumibleDe($tipo);
        return $clave !== null && in_array($clave, self::resumenDe($usuarioId), true);
    }

    /** ¿Alguien quiere esto en resumen? (para no consultar de más si nadie). */
    public static function alguienConResumen(string $clave): bool
    {
        self::cargarPreferencias();
        foreach (self::$resumen as $lista) {
            if (in_array($clave, $lista, true)) return true;
        }
        return false;
    }

    public static function resumenDe(int $usuarioId): array
    {
        self::cargarPreferencias();
        return self::$resumen[$usuarioId] ?? [];
    }

    /**
     * ¿Se le ofrece escoger esto? Solo si el grupo está prendido y le puede
     * llegar por lo que hace (la visita no es de Redes: le llega a quien se la
     * asignan, que puede ser cualquiera).
     */
    public static function resumibleLeLlega(\App\Models\Usuario $u, string $clave, array $apagadas, array $yaLeLlegaron = []): bool
    {
        $grupo = self::RESUMIBLES[$clave]['grupo'];
        if ($clave === 'recordatorios') {
            $citas   = ! in_array('redes', $apagadas, true) && self::leLlegaPorRol($u, 'redes', $yaLeLlegaron);
            $visitas = ! in_array('visitas', $apagadas, true);
            return $citas || $visitas;
        }
        // Rutas atrasadas: solo a supervisores (AlertarRutasAtrasadas).
        if ($clave === 'rutas_atrasadas' && $u->rol !== 'supervisor') return false;
        return ! in_array($grupo, $apagadas, true) && self::leLlegaPorRol($u, $grupo, $yaLeLlegaron);
    }

    // ── Quién tiene qué apagado (se lee una vez por petición) ───────────────

    private static ?array $apagadas = null;
    private static ?array $urgentes = null;
    private static ?array $resumen  = null;

    /**
     * ¿Esta persona apagó los avisos de este tipo? Una sola consulta por
     * petición para todos: crear un aviso no puede costar una consulta más
     * por destinatario (cada una son ~200 ms con la base lejos).
     */
    public static function estaApagado(int $usuarioId, string $tipo): bool
    {
        $grupo = self::grupoDe($tipo);
        if ($grupo === null || ! empty(self::GRUPOS[$grupo]['columna'])) return false;

        return in_array($grupo, self::apagadasDe($usuarioId), true);
    }

    public static function apagadasDe(int $usuarioId): array
    {
        self::cargarPreferencias();
        return self::$apagadas[$usuarioId] ?? [];
    }

    /**
     * Apagadas y urgentes de todos, en una sola consulta por petición. En las
     * urgentes, una lista vacía guardada cuenta (la persona quitó todo); solo
     * el null es "lo de fábrica".
     */
    private static function cargarPreferencias(): void
    {
        if (self::$apagadas !== null) return;
        self::$apagadas = [];
        self::$urgentes = [];
        self::$resumen  = [];

        $conApagadas = Esquema::columna('usuarios', 'notificaciones_apagadas');
        $conUrgentes = Esquema::columna('usuarios', 'notificaciones_urgentes');
        $conResumen  = Esquema::columna('usuarios', 'notificaciones_resumen');
        if (! $conApagadas && ! $conUrgentes && ! $conResumen) return;

        $cols = array_values(array_filter([
            'id',
            $conApagadas ? 'notificaciones_apagadas' : null,
            $conUrgentes ? 'notificaciones_urgentes' : null,
            $conResumen ? 'notificaciones_resumen' : null,
        ]));
        $filas = \DB::table('usuarios')
            ->where(function ($q) use ($conApagadas, $conUrgentes, $conResumen) {
                if ($conApagadas) $q->orWhereNotNull('notificaciones_apagadas');
                if ($conUrgentes) $q->orWhereNotNull('notificaciones_urgentes');
                if ($conResumen) $q->orWhereNotNull('notificaciones_resumen');
            })
            ->get($cols);

        foreach ($filas as $f) {
            $id = (int) $f->id;
            if ($conApagadas && $f->notificaciones_apagadas !== null) {
                $lista = json_decode((string) $f->notificaciones_apagadas, true);
                if (is_array($lista) && $lista) self::$apagadas[$id] = $lista;
            }
            if ($conUrgentes && $f->notificaciones_urgentes !== null) {
                $lista = json_decode((string) $f->notificaciones_urgentes, true);
                if (is_array($lista)) self::$urgentes[$id] = array_values($lista);
            }
            if ($conResumen && $f->notificaciones_resumen !== null) {
                $lista = json_decode((string) $f->notificaciones_resumen, true);
                if (is_array($lista) && $lista) self::$resumen[$id] = array_values($lista);
            }
        }
    }

    public static function olvidarCache(): void
    {
        self::$apagadas = null;
        self::$urgentes = null;
        self::$resumen  = null;
    }
}
