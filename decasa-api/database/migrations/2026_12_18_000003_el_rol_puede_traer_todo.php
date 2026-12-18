<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un rol puede traer cualquier módulo con su configuración, también los
 * delicados, y Reportes y pagar Bonificaciones se le pueden dar a quien no es
 * supervisor (usuario, 2026-12-18).
 *
 * No le cambia nada a nadie: lo que cada persona tiene hoy y su rol no trae se
 * anota como ajuste suyo, para que al recalcular no se le apague. Lo único que
 * se apaga es Finanzas a quien no es supervisor: la marca no le servía de nada
 * y ahora sí se la abriría sin que nadie lo haya decidido.
 */
return new class extends Migration
{
    // Copiado de ModulosDeVenta (una migración no depende de código que cambia).
    private const COLUMNAS = [
        'acceso_nueva_orden', 'acceso_ordenes', 'acceso_clientes', 'acceso_cotizaciones',
        'acceso_caja', 'acceso_consultas_costo', 'acceso_estadisticas',
        'acceso_produccion', 'recarga_telas', 'acceso_telas', 'acceso_reserva', 'acceso_surtir',
        'acceso_traslado', 'acceso_compras', 'acceso_proveedores', 'acceso_encargos',
        'edita_catalogo', 'acceso_despacho', 'facturacion', 'acceso_costos', 'acceso_comisiones',
        'paga_comisiones', 'acceso_nomina', 'acceso_finanzas', 'acceso_reportes',
        'acceso_entregas', 'acceso_redes', 'asigna_fechas', 'puede_fv2_sin_iva', 've_todas_ordenes',
        'ordenes_solo_suyas', 'gestiona_produccion', 'revisa_encargos',
    ];

    private const DEL_ARQUETIPO = [
        'vendedor'   => ['acceso_nueva_orden', 'acceso_ordenes', 'acceso_clientes', 'acceso_cotizaciones',
                         'acceso_consultas_costo', 'acceso_estadisticas',
                         'acceso_traslado', 'acceso_reserva', 'acceso_compras', 'acceso_proveedores'],
        'supervisor' => ['acceso_nueva_orden', 'acceso_ordenes', 'acceso_clientes', 'acceso_cotizaciones',
                         'acceso_caja', 'acceso_consultas_costo', 'acceso_estadisticas',
                         'acceso_surtir', 'acceso_traslado', 'acceso_reserva', 'acceso_compras', 'acceso_proveedores',
                         'asigna_fechas', 'edita_catalogo'],
    ];

    public function up(): void
    {
        foreach (['acceso_reportes', 'paga_comisiones'] as $c) {
            if (! Schema::hasColumn('usuarios', $c)) {
                Schema::table('usuarios', fn (Blueprint $t) => $t->boolean($c)->default(false));
            }
        }
        if (Schema::hasColumn('usuarios', 'acceso_finanzas')) {
            DB::table('usuarios')->where('rol', '!=', 'supervisor')->update(['acceso_finanzas' => false]);
        }
        if (! Schema::hasTable('roles') || ! Schema::hasColumn('roles', 'modulos_venta')
            || ! Schema::hasColumn('usuarios', 'modulos_ajustados')) {
            return;
        }

        // Asignar fechas y editar el catálogo los traía todo supervisor sin
        // estar en la lista del rol: a un rol con lista propia se le agregan.
        foreach (DB::table('roles')->where('arquetipo', 'supervisor')->whereNotNull('modulos_venta')->get(['id', 'modulos_venta']) as $rol) {
            $lista = array_merge(json_decode($rol->modulos_venta, true) ?: [], ['asigna_fechas', 'edita_catalogo']);
            DB::table('roles')->where('id', $rol->id)
                ->update(['modulos_venta' => json_encode(array_values(array_unique($lista)))]);
        }

        $roles    = DB::table('roles')->get(['id', 'arquetipo', 'modulos_venta'])->keyBy('id');
        $columnas = array_values(array_filter(self::COLUMNAS, fn ($c) => Schema::hasColumn('usuarios', $c)));

        foreach (DB::table('usuarios')->orderBy('id')->get(array_merge(['id', 'rol', 'rol_id', 'no_usa_programa'], $columnas)) as $u) {
            if ($u->no_usa_programa) continue;

            $rol    = $roles[$u->rol_id] ?? null;
            $delRol = $rol?->modulos_venta !== null
                ? (json_decode($rol->modulos_venta, true) ?: [])
                : (self::DEL_ARQUETIPO[$rol?->arquetipo ?? $u->rol] ?? []);

            $ajustes = [];
            foreach ($columnas as $c) {
                if ((bool) $u->$c !== in_array($c, $delRol, true)) $ajustes[$c] = (bool) $u->$c;
            }
            DB::table('usuarios')->where('id', $u->id)
                ->update(['modulos_ajustados' => $ajustes ? json_encode($ajustes) : null]);
        }
    }

    public function down(): void
    {
        foreach (['acceso_reportes', 'paga_comisiones'] as $c) {
            if (Schema::hasColumn('usuarios', $c)) {
                Schema::table('usuarios', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
    }
};
