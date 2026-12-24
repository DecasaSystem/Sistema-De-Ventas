<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los permisos van dentro de cada módulo (usuario, 2026-12-24: "si yo le activo
 * a una persona el módulo de inventario, que me pregunte ahí mismo si le doy el
 * permiso de editar los productos… lo mismo si activo el módulo de reserva").
 *
 * - `acceso_inventario`: Inventario lo veía todo el mundo; ahora se prende.
 * - `crea_productos`: crear uno nuevo no pedía permiso.
 * - `edita_reserva`: editar los productos desde la Reserva, aparte de Inventario.
 *
 * A nadie le cambia nada: cada uno queda con lo que ya podía hacer, y lo que su
 * rol no trae (o trae y no tenía) queda anotado como ajuste suyo.
 */
return new class extends Migration
{
    private const COLUMNAS = ['acceso_inventario', 'crea_productos', 'edita_reserva'];

    /** Lo que trae cada base (igual que ModulosDeVenta::DEL_ARQUETIPO, congelado aquí). */
    private const TRAE = [
        'supervisor' => ['acceso_inventario', 'crea_productos', 'edita_reserva'],
        'vendedor'   => ['acceso_inventario', 'crea_productos'],
        'taller'     => ['acceso_inventario'],
    ];

    public function up(): void
    {
        if (Schema::hasColumn('usuarios', 'acceso_inventario')) return;
        Schema::table('usuarios', function (Blueprint $t) {
            foreach (self::COLUMNAS as $c) $t->boolean($c)->default(false);
        });

        // Un rol con lista propia no los traería: se le agregan los de su base.
        $trae = [];
        if (Schema::hasTable('roles')) {
            $conLista = Schema::hasColumn('roles', 'modulos_venta');
            foreach (DB::table('roles')->get() as $rol) {
                $trae[(int) $rol->id] = self::TRAE[$rol->arquetipo] ?? [];
                if (! $conLista || $rol->modulos_venta === null || ! $trae[(int) $rol->id]) continue;
                $lista = array_merge(json_decode($rol->modulos_venta, true) ?: [], $trae[(int) $rol->id]);
                DB::table('roles')->where('id', $rol->id)
                    ->update(['modulos_venta' => json_encode(array_values(array_unique($lista)))]);
            }
        }

        foreach (DB::table('usuarios')->orderBy('id')->get() as $u) {
            if ($u->no_usa_programa ?? false) continue;
            $sup = $u->rol === 'supervisor';

            // El conductor nunca tuvo Inventario a la vista, salvo que se le
            // hubiera dado otro módulo: ahí le salía el Inicio, y por él entraba.
            $entraba = ! in_array($u->rol, ['conductor', 'despachador'], true);
            foreach ((array) $u as $campo => $v) {
                if ($v && $campo !== 'acceso_telas' && preg_match('/^(acceso_|facturacion$)/', $campo)) $entraba = true;
            }
            $tiene = [
                'acceso_inventario' => $entraba,
                'crea_productos'    => $sup || $u->rol === 'vendedor',
                // Quien ya editaba y ve la Reserva lo sigue haciendo también desde ahí.
                'edita_reserva'     => ($u->edita_catalogo ?? $sup) && ($u->acceso_reserva ?? false),
            ];
            $cambios = array_map(fn ($v) => (bool) $v, $tiene);

            if (property_exists($u, 'modulos_ajustados')) {
                $delRol  = ($u->rol_id ?? null) ? ($trae[(int) $u->rol_id] ?? []) : (self::TRAE[$u->rol] ?? []);
                $ajustes = json_decode($u->modulos_ajustados ?? '', true) ?: [];
                foreach ($cambios as $c => $v) {
                    if ($v !== in_array($c, $delRol, true)) $ajustes[$c] = $v;
                }
                $cambios['modulos_ajustados'] = $ajustes ? json_encode($ajustes) : null;
            }
            DB::table('usuarios')->where('id', $u->id)->update($cambios);
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNAS as $c) {
            if (Schema::hasColumn('usuarios', $c)) Schema::table('usuarios', fn (Blueprint $t) => $t->dropColumn($c));
        }
    }
};
