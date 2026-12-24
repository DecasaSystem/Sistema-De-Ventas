<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Crear, cambiar y eliminar productos de Prefabricados es un permiso por
 * persona (usuario, 2026-12-24: "cuando yo le activo un trabajador de reserva…
 * no me pregunta si tiene permiso de editar los productos"). Antes lo hacía
 * todo el que viera la Reserva o Producción.
 *
 * No le quita nada a nadie: se le prende a quien ya podía hacerlo, y lo que su
 * rol no trae queda anotado como ajuste suyo. De aquí en adelante arranca
 * apagado (menos en los supervisores).
 */
return new class extends Migration
{
    private const COLUMNA = 'edita_prefabricados';

    public function up(): void
    {
        if (Schema::hasColumn('usuarios', self::COLUMNA)) return;
        Schema::table('usuarios', fn (Blueprint $t) => $t->boolean(self::COLUMNA)->default(false));

        // Un rol de supervisor con lista propia no lo traería: se le agrega.
        $rolesQueLoTraen = [];
        if (Schema::hasTable('roles') && Schema::hasColumn('roles', 'modulos_venta')) {
            foreach (DB::table('roles')->where('arquetipo', 'supervisor')->get(['id', 'modulos_venta']) as $rol) {
                $rolesQueLoTraen[] = (int) $rol->id;
                if ($rol->modulos_venta === null) continue;
                $lista = array_merge(json_decode($rol->modulos_venta, true) ?: [], [self::COLUMNA]);
                DB::table('roles')->where('id', $rol->id)
                    ->update(['modulos_venta' => json_encode(array_values(array_unique($lista)))]);
            }
        }

        // Quien ya entraba a Prefabricados: supervisor, Reserva, Producción o un paso del taller.
        $q = DB::table('usuarios')->where(function ($w) {
            $w->where('rol', 'supervisor');
            foreach (['acceso_reserva', 'acceso_produccion'] as $c) {
                if (Schema::hasColumn('usuarios', $c)) $w->orWhere($c, true);
            }
            if (Schema::hasTable('proceso_trabajadores')) {
                $w->orWhereIn('id', DB::table('proceso_trabajadores')->select('usuario_id'));
            }
        });
        if (Schema::hasColumn('usuarios', 'no_usa_programa')) $q->where('no_usa_programa', false);

        $conAjustes = Schema::hasColumn('usuarios', 'modulos_ajustados');
        $conRol     = Schema::hasColumn('usuarios', 'rol_id');
        foreach ($q->orderBy('id')->get() as $u) {
            $cambios = [self::COLUMNA => true];
            $loTrae  = $conRol && $u->rol_id
                ? in_array((int) $u->rol_id, $rolesQueLoTraen, true)
                : $u->rol === 'supervisor';
            if ($conAjustes && ! $loTrae) {
                $cambios['modulos_ajustados'] = json_encode(
                    (json_decode($u->modulos_ajustados ?? '', true) ?: []) + [self::COLUMNA => true]
                );
            }
            DB::table('usuarios')->where('id', $u->id)->update($cambios);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('usuarios', self::COLUMNA)) {
            Schema::table('usuarios', fn (Blueprint $t) => $t->dropColumn(self::COLUMNA));
        }
    }
};
