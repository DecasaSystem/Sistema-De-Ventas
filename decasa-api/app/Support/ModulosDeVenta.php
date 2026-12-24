<?php

namespace App\Support;

/**
 * Vender ya no es el rol: son módulos que se prenden por persona
 * (docs/PROYECTO.md §7, fase 2). Antes Nueva orden,
 * Órdenes, Clientes, Cotizaciones, Caja, Consultar costo y Estadísticas los
 * veía cualquiera que no fuera conductor o despachador, y en el servidor no
 * se frenaban: un conductor podía listar todas las órdenes por la API.
 *
 * La migración `2026_11_20_000002_modulos_de_venta_en_usuarios` los prendió a
 * todos los que los tenían, así que nadie perdió nada el día del cambio.
 */
final class ModulosDeVenta
{
    /** columna => lo que ve la gente */
    public const MODULOS = [
        'acceso_nueva_orden'     => 'Nueva orden',
        'acceso_ordenes'         => 'Órdenes',
        'acceso_clientes'        => 'Clientes',
        'acceso_cotizaciones'    => 'Cotizaciones',
        'acceso_caja'            => 'Caja',
        'acceso_consultas_costo' => 'Consultar costo',
        'acceso_estadisticas'    => 'Estadísticas',
    ];

    /**
     * Los demás del día a día que también puede traer un rol (usuario,
     * 2026-12-18: "el Operario trae Producción, Telas, Reserva, Surtir…").
     * Antes el rol solo traía los de venta y estos se marcaban uno por uno,
     * y en la ficha varios ni salían si la persona no era vendedor.
     *
     * Van aparte de MODULOS porque no son ventas: sin la columna no vale "lo
     * de antes" (comoAntes), vale apagado.
     */
    public const DEL_DIA = [
        'acceso_produccion'  => 'Producción',
        'recarga_telas'      => 'Telas: recargar',
        'acceso_telas'       => 'Telas: descontar',
        'acceso_inventario'  => 'Inventario',
        'acceso_reserva'     => 'Reserva',
        'acceso_surtir'      => 'Surtir',
        'acceso_traslado'    => 'Traslado',
        'acceso_compras'     => 'Compras',
        'acceso_proveedores' => 'Proveedores',
        'acceso_encargos'    => 'Encargos',
    ];

    /**
     * Lo demás que se da por persona y que desde el 2026-12-18 también puede
     * traer un rol (usuario: "que yo cree otro rol, le ponga los módulos que
     * yo quiera y lo configure como yo quiera, y se me cree tal cual"). Antes
     * los delicados nunca venían con el rol; ahora los trae solo el rol al que
     * el super admin se los ponga.
     *
     * No están: "Reglas de bonificación" (la da únicamente quien ya la tiene)
     * ni la marca de super admin.
     */
    public const DELICADOS = [
        'edita_catalogo'    => 'Inventario: editar productos',
        'edita_reserva'     => 'Reserva: editar productos',
        'acceso_despacho'   => 'Despacho',
        'facturacion'       => 'Facturación electrónica',
        'acceso_costos'     => 'Costos',
        'acceso_comisiones' => 'Bonificaciones',
        'paga_comisiones'   => 'Bonificaciones: pagar',
        'acceso_nomina'     => 'Nómina',
        'acceso_finanzas'   => 'Finanzas',
        'acceso_reportes'   => 'Reportes',
    ];

    /** Permisos sueltos y la configuración de adentro de un módulo. */
    public const CONFIGURACION = [
        'acceso_entregas'     => 'Entrega directa',
        'acceso_redes'        => 'Redes',
        'asigna_fechas'       => 'Asignar fechas de entrega',
        'crea_productos'      => 'Inventario: crear productos',
        'edita_prefabricados' => 'Reserva: editar los Prefabricados',
        'puede_fv2_sin_iva'   => 'FV2 sin restar el IVA',
        've_todas_ordenes'    => 'Ve todas las órdenes',
        'ordenes_solo_suyas'  => 'Órdenes: solo las suyas',
        'gestiona_produccion' => 'Producción: la maneja',
        'revisa_encargos'     => 'Encargos: hace las revisiones',
    ];

    /** Todo lo que puede venir con un rol. */
    public const TODOS = self::MODULOS + self::DEL_DIA + self::DELICADOS + self::CONFIGURACION;

    /** Los roles que nunca los tuvieron en pantalla. */
    public const SIN_VENTAS_ANTES = ['conductor', 'despachador'];

    public static function es(string $columna): bool
    {
        return array_key_exists($columna, self::MODULOS);
    }

    /**
     * Lo de siempre, para cuando la columna todavía no existe (pruebas con el
     * esquema montado a mano, o la app vieja antes de migrar).
     */
    public static function comoAntes(?string $rol): bool
    {
        return ! in_array($rol, self::SIN_VENTAS_ANTES, true);
    }

    /** Con qué arrancan los que se crean de aquí en adelante. */
    public static function deArranque(?string $arquetipo): bool
    {
        return in_array($arquetipo, ['vendedor', 'supervisor'], true);
    }

    /**
     * Los que trae un rol cuando no se le han escogido (`roles.modulos_venta`
     * null). Vendedor: lo que dijo el usuario el 2026-11-19 ("Nueva orden,
     * Órdenes, Clientes, Cotizaciones, Mis estadísticas, Consultar costo; solo
     * eso"): Caja va aparte. Supervisor: todos. Traslado, Reserva, Compras y
     * Proveedores son los que el formulario ya les ponía de entrada.
     */
    public const DEL_ARQUETIPO = [
        'vendedor'   => ['acceso_nueva_orden', 'acceso_ordenes', 'acceso_clientes', 'acceso_cotizaciones',
                         'acceso_consultas_costo', 'acceso_estadisticas',
                         'acceso_inventario', 'crea_productos',
                         'acceso_traslado', 'acceso_reserva', 'acceso_compras', 'acceso_proveedores'],
        'taller'     => ['acceso_inventario'],
        'supervisor' => ['acceso_nueva_orden', 'acceso_ordenes', 'acceso_clientes', 'acceso_cotizaciones',
                         'acceso_caja', 'acceso_consultas_costo', 'acceso_estadisticas',
                         'acceso_surtir', 'acceso_traslado', 'acceso_reserva', 'acceso_compras', 'acceso_proveedores',
                         'acceso_inventario', 'asigna_fechas', 'edita_catalogo', 'crea_productos',
                         'edita_reserva', 'edita_prefabricados'],
    ];

    /**
     * Permisos que viven dentro de un módulo (usuario, 2026-12-24: "permisos
     * que vayan dentro de cada módulo"): sin el módulo no valen. Los de
     * Prefabricados no están: ahí también entra quien solo ve Producción.
     */
    public const DENTRO_DE = [
        'edita_catalogo' => 'acceso_inventario',
        'crea_productos' => 'acceso_inventario',
        'edita_reserva'  => 'acceso_reserva',
    ];

    /** Las columnas que existen de verdad (las pruebas montan el esquema a mano). */
    public static function columnas(): array
    {
        return array_values(array_filter(array_keys(self::TODOS), fn ($c) => Esquema::columna('usuarios', $c)));
    }

    /** Los módulos que trae un rol (lista de columnas). */
    public static function delRol(?\App\Models\Rol $rol, ?string $rolTexto = null): array
    {
        if ($rol && is_array($rol->modulos_venta ?? null)) {
            return array_values(array_intersect(array_keys(self::TODOS), $rol->modulos_venta));
        }

        return self::DEL_ARQUETIPO[$rol?->arquetipo ?? $rolTexto] ?? [];
    }

    /**
     * Lo que le queda a la persona: lo de su rol, más lo que se le agregó,
     * menos lo que se le quitó. Devuelve columna => bool.
     */
    public static function quedan(array $delRol, array $ajustes): array
    {
        $out = [];
        foreach (self::columnas() as $c) {
            $out[$c] = array_key_exists($c, $ajustes) ? (bool) $ajustes[$c] : in_array($c, $delRol, true);
        }
        foreach (self::DENTRO_DE as $permiso => $modulo) {
            if (isset($out[$permiso], $out[$modulo]) && ! $out[$modulo]) $out[$permiso] = false;
        }

        return $out;
    }

    /**
     * Los ajustes que hacen falta para que la persona quede con `$quiere`
     * siendo `$delRol` lo de su rol: solo las diferencias. Lo que coincide con
     * el rol no se guarda, así sigue al rol si el rol cambia después.
     */
    public static function ajustesPara(array $delRol, array $quiere): array
    {
        $ajustes = [];
        foreach (self::columnas() as $c) {
            if (! array_key_exists($c, $quiere)) continue;
            if ((bool) $quiere[$c] !== in_array($c, $delRol, true)) {
                $ajustes[$c] = (bool) $quiere[$c];
            }
        }

        return $ajustes;
    }

    /**
     * Lo que esta persona tiene distinto de lo que trae su rol, mirando sus
     * columnas y no lo anotado: lo que se prendió por otro camino (Encargos →
     * quién revisa) también es suyo y no se puede perder al recalcular.
     */
    public static function ajustesDe(\App\Models\Usuario $u, array $delRol): array
    {
        if ($u->no_usa_programa) return [];

        return self::ajustesPara($delRol, collect(self::columnas())
            ->mapWithKeys(fn ($c) => [$c => (bool) $u->getAttribute($c)])->all());
    }

    /**
     * Vuelve a poner las columnas de una persona según su rol y sus ajustes.
     * Las columnas son lo que lee todo el código (middleware, pantallas); el
     * rol y los ajustes son de dónde salen.
     */
    public static function aplicar(\App\Models\Usuario $u): void
    {
        if (! Esquema::columna('usuarios', 'modulos_ajustados')) return;

        $u->loadMissing('rolAsignado');
        $quedan = self::quedan(self::delRol($u->rolAsignado, $u->rol), $u->modulos_ajustados ?? []);

        // Quien no usa el programa no lleva módulos, aunque su rol los traiga:
        // si no, los Operarios sin cuenta saldrían como quien recibe surtidos.
        if ($u->no_usa_programa) {
            $quedan = array_map(fn () => false, $quedan);
        }
        // Hacer las revisiones necesita el módulo abierto, y mandar en el
        // taller necesita verlo.
        if (($quedan['revisa_encargos'] ?? $u->revisa_encargos) && ! $u->no_usa_programa && array_key_exists('acceso_encargos', $quedan)) {
            $quedan['acceso_encargos'] = true;
        }
        if (array_key_exists('acceso_produccion', $quedan) && ! $quedan['acceso_produccion'] && ($quedan['gestiona_produccion'] ?? $u->gestiona_produccion)) {
            $quedan['gestiona_produccion'] = false;
        }

        $u->forceFill($quedan)->saveQuietly();
    }
}
