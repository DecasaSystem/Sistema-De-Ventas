<?php

namespace App\Support;

use App\Models\Orden;
use App\Models\Usuario;

/**
 * Qué puede hacer cada quién: una sola tabla de acciones con su regla.
 *
 * Antes la regla estaba copiada en cada sitio ("si no es supervisor y no
 * maneja Producción…", más de 150 comparaciones de rol en el servidor) y
 * bastaba con que una copia se quedara atrás para que una pantalla dejara
 * hacer algo que otra frenaba. Aquí cada acción tiene un nombre
 * ("produccion.manejar"), lo que ve la gente y de dónde sale. El código
 * pregunta `$usuario->puede('produccion.manejar')` (o `$usuario->can(...)`,
 * `Gate::allows(...)`: cada acción está registrada como Gate).
 *
 * Qué NO es esta tabla:
 *  - No reemplaza los módulos por persona: qué módulos trae cada rol y qué se
 *    le agrega o quita a cada persona sigue en Gestión → Roles y la ficha
 *    (ModulosDeVenta, `roles.modulos_venta`, `usuarios.modulos_ajustados`).
 *    Aquí cada módulo sale como "modulo.<columna>" y lee lo mismo.
 *  - No cambia quién puede qué: cada regla es la que ya estaba escrita en el
 *    código (2026-12-22). `PermisosTest` lo comprueba persona por persona.
 *  - Las reglas de una acción no se cambian desde la app (aprobar cambios de
 *    plata sigue siendo solo de supervisores: decisión del usuario, 2026-11-19).
 *
 * Una acción nueva: se agrega a ACCIONES y a `regla()`, y se pregunta con
 * `puede()`. Nunca otra comparación de rol suelta.
 */
final class Permisos
{
    /**
     * clave => [qué es, quién lo hace (para la gente), de qué registro depende].
     * `registro` null = no depende de ningún registro (va en la sesión).
     */
    public const ACCIONES = [
        // ── Órdenes ──────────────────────────────────────────────────────────
        'orden.ver'                  => ['Ver una orden', 'Quien la vendió, su tienda o quien tiene un módulo que trabaja sobre órdenes', Orden::class],
        'orden.cobrar'               => ['Registrar un pago en una orden', 'El supervisor; los demás, lo que vendieron (el vendedor, también lo de su tienda)', Orden::class],
        'orden.editar'               => ['Editar una orden', 'El supervisor; los demás, lo que vendieron (el vendedor, también lo de su tienda)', Orden::class],
        'orden.entregar_directo'     => ['Entregar en la tienda sin camión', 'Supervisor, o quien tiene Entrega directa y puede ver la orden', Orden::class],
        'ordenes.abrir_todas'        => ['Abrir cualquier orden (solo mirar)', 'Supervisor, facturación, "ve todas" o un módulo que trabaja sobre órdenes', null],
        'ordenes.tocar_todas'        => ['Cobrar y editar cualquier orden', 'Supervisor', null],
        'ordenes.reasignar_vendedor' => ['Cambiar el vendedor o la tienda de una orden', 'Supervisor', null],
        'cambios_plata.aprobar'      => ['Hacer directo un cambio de plata (sin pedir aprobación)', 'Supervisor', null],
        'saldo_a_favor.devolver'     => ['Devolverle la plata al cliente', 'Supervisor', null],
        'saldo_a_favor.aplicar'      => ['Pasar el saldo a favor a la orden de otra persona', 'Supervisor (a otra orden del mismo cliente, quien puede cobrarla)', null],

        // ── Taller ───────────────────────────────────────────────────────────
        'produccion.ver'             => ['Ver el tablero del taller', 'Quien tiene Producción o algún paso asignado', null],
        'produccion.manejar'         => ['Arrancar, cancelar y mover piezas del taller', 'Supervisor o quien maneja Producción', null],
        'carga_trabajo.ver'          => ['Ver la carga de trabajo', 'Supervisor o quien ve Producción', null],
        'produccion.consumo'         => ['Decir lo que de verdad se gastó en una pieza', 'Supervisor, quien maneja o ve Producción', null],
        'produccion.ver_costo'       => ['Ver el costo real de las piezas contra el estimado', 'Supervisor o quien tiene Costos', null],
        'taller.configurar'          => ['Cambiar los procesos y sus categorías', 'Supervisor', null],
        'taller.prefabricados'       => ['Escoger los pasos que deja un prefabricado', 'Super admin (un supervisor si no hay ninguno)', null],
        'devoluciones.recoger'       => ['Recoger y recibir lo devuelto', 'Supervisor, Despacho o quien maneja Producción', null],
        'garantias.decidir'          => ['Decidir una garantía (arreglar, cambiar igual, no procede)', 'Supervisor o quien maneja Producción', null],
        'garantias.decidir_con_plata'=> ['Decidir una garantía que mueve plata (otro producto, reembolso)', 'Supervisor', null],

        // ── Inventario, Reserva y catálogo ───────────────────────────────────
        'inventario.ver_valor'       => ['Ver cuánta plata hay en inventario', 'Supervisor', null],
        'catalogo.editar'            => ['Editar productos del catálogo (precio, nombre, fotos)', 'Supervisor o quien tiene Inventario: editar productos', null],
        'catalogo.crear'             => ['Crear productos nuevos en Inventario y desde Nueva orden', 'Quien tiene Inventario: crear productos', null],
        'reserva.editar'             => ['Editar productos desde la Reserva (precio, nombre, fotos)', 'Supervisor o quien tiene Reserva: editar productos', null],
        'reserva.manejar'            => ['Mover la Reserva de Fábrica', 'Supervisor o quien tiene Reserva', null],
        'prefabricados.ver'          => ['Ver y mover los Prefabricados', 'Supervisor o quien ve la Reserva o Producción', null],
        'prefabricados.editar'       => ['Crear, cambiar y eliminar productos de Prefabricados que todavía no se venden', 'Quien ve Prefabricados y tiene Reserva: editar los Prefabricados', null],
        'telas.recargar'             => ['Recargar metros de tela', 'Supervisor o quien tiene Telas: recargar', null],
        'telas.descontar'            => ['Descontar metros de tela', 'Supervisor o quien tiene Telas: descontar', null],

        // ── Administración ───────────────────────────────────────────────────
        'facturacion.usar'           => ['Facturación electrónica', 'Supervisor o quien tiene Facturación (cuenta activa)', null],
        'conciliacion.usar'          => ['Conciliar los extractos del banco con los pagos', 'Supervisor, quien tiene Finanzas o Facturación', null],
        'reportes.ver'               => ['Ver los reportes de toda la empresa', 'Supervisor o quien tiene Reportes', null],
        'roles.gestionar'            => ['Crear y cambiar roles', 'Supervisor', null],
        'auditoria.ver'              => ['Ver la bitácora de auditoría', 'Super admin (un supervisor si no hay ninguno)', null],

        // ── Compras ──────────────────────────────────────────────────────────
        'compras.aprobar'            => ['Aprobar una orden de compra que pasa del tope', 'Supervisor', null],
        'compras.precio_en_recetas'  => ['Poner el precio de una factura en las recetas de Costos', 'Quien maneja Costos o el ebanista', null],

        // ── Costos ───────────────────────────────────────────────────────────
        'costos.ver'                 => ['Ver lo que cuesta fabricar (cotizador, consultas de costo)', 'Supervisor, quien tiene Costos o el ebanista', null],
        'cotizador.usar'             => ['Calcular un precio con el cotizador de IA', 'Quien hace órdenes o cotizaciones, o ve costos', null],
    ];

    /** Todas las claves, también las de los módulos ("modulo.acceso_costos"…). */
    public static function claves(): array
    {
        return array_merge(
            array_keys(self::ACCIONES),
            array_map(fn ($c) => 'modulo.' . $c, array_keys(ModulosDeVenta::TODOS)),
        );
    }

    public static function existe(string $clave): bool
    {
        return isset(self::ACCIONES[$clave])
            || (str_starts_with($clave, 'modulo.') && isset(ModulosDeVenta::TODOS[substr($clave, 7)]));
    }

    /**
     * ¿Puede `$u` hacer `$clave` (sobre `$registro`, si la acción lo pide)?
     * Una clave que no existe es un error de programación: revienta siempre,
     * para que no pase en silencio como "no puede" ni como "sí puede".
     */
    public static function tiene(?Usuario $u, string $clave, mixed $registro = null): bool
    {
        if (! self::existe($clave)) {
            throw new \InvalidArgumentException("La acción \"{$clave}\" no está en App\\Support\\Permisos.");
        }
        if (! $u) return false;

        if (str_starts_with($clave, 'modulo.')) {
            return $u->tienePermiso(substr($clave, 7));
        }

        $clase = self::ACCIONES[$clave][2];
        if ($clase && ! $registro instanceof $clase) {
            throw new \InvalidArgumentException("La acción \"{$clave}\" se pregunta sobre un " . class_basename($clase) . '.');
        }

        return self::regla($u, $clave, $registro);
    }

    /** Las de la sesión (sin registro) que tiene esta persona, para la app. */
    public static function deLaSesion(Usuario $u): array
    {
        return array_values(array_filter(
            self::claves(),
            fn ($c) => ! str_starts_with($c, 'modulo.') ? (self::ACCIONES[$c][2] === null && self::tiene($u, $c)) : self::tiene($u, $c),
        ));
    }

    /**
     * Cada regla, tal como estaba escrita en su sitio (comentado de dónde
     * salió). Cambiar una aquí la cambia en todos lados.
     */
    private static function regla(Usuario $u, string $clave, mixed $r): bool
    {
        $sup = $u->rol === 'supervisor';

        return match ($clave) {
            // Orden::laPuede* (las reglas de "las ventas de la tienda son de la tienda").
            'orden.ver'                  => $r->laPuedeVer($u),
            'orden.cobrar'               => $r->laPuedeCobrar($u),
            'orden.editar'               => $r->laPuedeEditar($u),
            'orden.entregar_directo'     => $r->laPuedeEntregarDirecto($u),
            'ordenes.abrir_todas'        => $u->abreCualquierOrden(),
            'ordenes.tocar_todas'        => $u->tocaCualquierOrden(),
            // OrdenController::update (reasignar), CambiosDePlata, SolicitudCambioController.
            'ordenes.reasignar_vendedor',
            'cambios_plata.aprobar',
            // SaldoAFavorController::devolver.
            'saldo_a_favor.devolver'     => $sup,
            // TrasladoDeSaldo::puede (2026-12-30: el del mismo cliente ya no lo pide).
            'saldo_a_favor.aplicar'      => $sup,

            'produccion.ver'             => $u->veProduccion(),
            // ProduccionController (descancelar, quitar de la orden, eliminar, cancelar sacándolo de la orden), GarantiaService.
            'produccion.manejar'         => $sup || $u->gestionaProduccion(),
            // CargaTrabajoController.
            'carga_trabajo.ver'          => $sup || $u->veProduccion(),
            // OrdenProduccionController (orden de producción, 2026-12-22).
            'produccion.consumo'         => $sup || $u->veProduccion() || $u->gestionaProduccion(),
            'produccion.ver_costo'       => $sup || $u->tienePermiso('acceso_costos'),
            // TipoProcesoController.
            'taller.configurar'          => $sup,
            'taller.prefabricados',
            'auditoria.ver'              => RangoDeUsuarios::esSuperAdmin($u)
                                             || ($sup && RangoDeUsuarios::superAdmins()->isEmpty()),
            // DevolucionController::puedeRecoger.
            'devoluciones.recoger'       => $sup || (bool) $u->acceso_despacho || (bool) $u->gestiona_produccion,
            // GarantiaService.
            'garantias.decidir'          => $sup || (bool) $u->gestiona_produccion,
            'garantias.decidir_con_plata'=> $sup,

            // InventarioController (con_valor), ReservaController, AuthController (ver_valor).
            'inventario.ver_valor'       => $sup,
            // PrefabricadoController (editar un producto a la venta, eliminar), ProductoController.
            'catalogo.editar'            => $sup || $u->tienePermiso('edita_catalogo'),
            // ProductoController::store.
            'catalogo.crear'             => $u->tienePermiso('crea_productos'),
            // ProductoController::update, completar o editar desde Prefabricados.
            'reserva.editar'             => $sup || ($u->acceso_reserva && $u->tienePermiso('edita_reserva')),
            // PrefabricadoController (pasar a terminados, mínimo).
            'reserva.manejar'            => $sup || (bool) $u->acceso_reserva,
            'prefabricados.ver'          => $u->vePrefabricados(),
            // PrefabricadoController (nuevo, editar, eliminar, archivar). Usuario, 2026-12-24.
            'prefabricados.editar'       => $u->vePrefabricados() && $u->tienePermiso('edita_prefabricados'),
            // InventarioTelaController, ModuloItemController.
            'telas.recargar'             => $sup || (bool) $u->recarga_telas,
            'telas.descontar'            => $sup || (bool) $u->acceso_telas,

            // FacturacionElectronicaController::puedeFacturar.
            // CicloDeCompras (ciclo de compras, 2026-12-22).
            'compras.aprobar'            => $sup,
            // CompraController::marcarComprado y CicloDeCompras: cambiar un precio mueve las recetas.
            'compras.precio_en_recetas'  => $u->tienePermiso('acceso_costos') || $u->rol === 'ebanista',

            // CostosVisibles (S11, 2026-12-26). El ebanista ya ve Materiales y las recetas.
            'costos.ver'                 => $sup || $u->tienePermiso('acceso_costos') || $u->rol === 'ebanista',
            // PrecioItemController y el chat: Nueva orden, Cotizaciones y Editar orden.
            'cotizador.usar'             => self::regla($u, 'costos.ver', null) || $u->tienePermiso('acceso_nueva_orden')
                                             || $u->tienePermiso('acceso_cotizaciones') || $u->tienePermiso('acceso_ordenes'),

            'facturacion.usar'           => $u->activo !== false && ($sup || (bool) $u->facturacion),
            // ConciliacionController (usuario, 2026-12-22).
            'conciliacion.usar'          => $u->activo !== false && ($sup || $u->tienePermiso('acceso_finanzas') || (bool) $u->facturacion),
            'reportes.ver'               => $u->veReportes(),
            // RolController.
            'roles.gestionar'            => $sup,
        };
    }
}
