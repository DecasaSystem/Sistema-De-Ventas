<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El rol ya no trae solo los módulos de venta: también los del día a día
 * (Producción, Telas, Reserva, Surtir, Traslado, Compras, Proveedores,
 * Encargos). Usuario, 2026-12-18. No crea columnas: usa `roles.modulos_venta`
 * y `usuarios.modulos_ajustados`, de la migración 2026_11_20_000003.
 *
 * - **Operario** queda con los módulos que dijo el usuario. Los Operarios que
 *   ya usan el programa los reciben; lo que tenían de más no se les quita
 *   (queda como "agregado" y se apaga en su ficha).
 * - **A todos los demás no les cambia nada**: lo que tienen distinto de su rol
 *   se guarda como ajuste.
 * - **Quien no usa el programa** queda sin módulos ni ajustes: no entra, y
 *   traía prendidos los de venta desde noviembre. Así, el día que se le dé
 *   cuenta, arranca con los de su rol y no con los de un vendedor.
 */
return new class extends Migration
{
    // Copiado de ModulosDeVenta: una migración no debe depender de código que
    // puede cambiar después.
    private const DE_VENTA = [
        'acceso_nueva_orden', 'acceso_ordenes', 'acceso_clientes', 'acceso_cotizaciones',
        'acceso_caja', 'acceso_consultas_costo', 'acceso_estadisticas',
    ];

    private const DEL_DIA = [
        'acceso_produccion', 'recarga_telas', 'acceso_telas', 'acceso_reserva', 'acceso_surtir',
        'acceso_traslado', 'acceso_compras', 'acceso_proveedores', 'acceso_encargos',
    ];

    private const VENTA_DEL_ARQUETIPO = [
        'vendedor'   => ['acceso_nueva_orden', 'acceso_ordenes', 'acceso_clientes', 'acceso_cotizaciones',
                         'acceso_consultas_costo', 'acceso_estadisticas'],
        'supervisor' => self::DE_VENTA,
    ];

    private const DIA_DEL_ARQUETIPO = [
        'vendedor'   => ['acceso_traslado', 'acceso_reserva', 'acceso_compras', 'acceso_proveedores'],
        'supervisor' => ['acceso_surtir', 'acceso_traslado', 'acceso_reserva', 'acceso_compras', 'acceso_proveedores'],
    ];

    /** Lo que dijo el usuario (Herramientas e Inventario ya los ve todo el mundo). */
    private const DEL_OPERARIO = [
        'acceso_produccion', 'recarga_telas', 'acceso_telas', 'acceso_reserva', 'acceso_surtir',
        'acceso_compras', 'acceso_proveedores', 'acceso_encargos',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasColumn('roles', 'modulos_venta')
            || ! Schema::hasColumn('usuarios', 'modulos_ajustados')) {
            return;
        }

        // Un rol al que ya se le escogieron los de venta guarda una lista
        // cerrada: se le agregan los del día a día que trae su tipo.
        $operarios = [];
        foreach (DB::table('roles')->get(['id', 'clave', 'arquetipo', 'modulos_venta']) as $rol) {
            $lista = $rol->modulos_venta === null ? null : (json_decode($rol->modulos_venta, true) ?: []);
            if ($rol->clave === 'operario') {
                $operarios[] = (int) $rol->id;
                $lista = array_merge($lista ?? [], self::DEL_OPERARIO);
            } elseif ($lista !== null) {
                $lista = array_merge($lista, self::DIA_DEL_ARQUETIPO[$rol->arquetipo] ?? []);
            } else {
                continue;
            }
            DB::table('roles')->where('id', $rol->id)
                ->update(['modulos_venta' => json_encode(array_values(array_unique($lista)))]);
        }

        $roles    = DB::table('roles')->get(['id', 'arquetipo', 'modulos_venta'])->keyBy('id');
        $columnas = array_values(array_filter(
            array_merge(self::DE_VENTA, self::DEL_DIA),
            fn ($c) => Schema::hasColumn('usuarios', $c),
        ));

        $usuarios = DB::table('usuarios')->orderBy('id')
            ->get(array_merge(['id', 'rol', 'rol_id', 'no_usa_programa'], $columnas));

        foreach ($usuarios as $u) {
            if ($u->no_usa_programa) {
                DB::table('usuarios')->where('id', $u->id)
                    ->update(array_fill_keys($columnas, false) + ['modulos_ajustados' => null]);
                continue;
            }

            $rol    = $roles[$u->rol_id] ?? null;
            $delRol = $rol?->modulos_venta !== null
                ? (json_decode($rol->modulos_venta, true) ?: [])
                : $this->delArquetipo($rol?->arquetipo ?? $u->rol);
            $esOperario = in_array((int) $u->rol_id, $operarios, true);

            $ajustes = [];
            $prende  = [];
            foreach ($columnas as $c) {
                $tiene = (bool) $u->$c;
                $trae  = in_array($c, $delRol, true);
                if ($tiene === $trae) continue;
                if ($esOperario && $trae) {
                    $prende[$c] = true;
                    continue;
                }
                $ajustes[$c] = $tiene;
            }

            DB::table('usuarios')->where('id', $u->id)
                ->update($prende + ['modulos_ajustados' => $ajustes ? json_encode($ajustes) : null]);
        }
    }

    private function delArquetipo(?string $arquetipo): array
    {
        return array_merge(
            self::VENTA_DEL_ARQUETIPO[$arquetipo] ?? [],
            self::DIA_DEL_ARQUETIPO[$arquetipo] ?? [],
        );
    }

    public function down(): void
    {
        // Las listas con los módulos nuevos no le estorban al código de antes
        // (toma solo los de venta). No se deshace nada a propósito.
    }
};
