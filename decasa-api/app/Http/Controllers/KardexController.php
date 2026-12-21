<?php

namespace App\Http\Controllers;

use App\Models\Orden;
use App\Support\Esquema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * El kardex de un producto (auditoría ERP 2026-12-21): cada entrada, salida,
 * apartado y soltado de stock con el saldo que dejó, de qué documento salió y
 * quién lo hizo. Solo lectura. Lo escribe `App\Support\RegistroKardex`.
 *
 * Quién ve qué tienda: la misma regla del historial de movimientos de
 * Inventario (su tienda; el supervisor escoge cualquiera o todas).
 */
class KardexController extends Controller
{
    private const NIVELES = ['producto', 'variante', 'medida', 'combinacion'];

    public function producto(Request $request, int $productoId)
    {
        $data = $request->validate([
            'tienda_id' => ['nullable', 'integer'],
            'nivel'     => ['nullable', 'in:' . implode(',', self::NIVELES)],
            'campo'     => ['nullable', 'in:disponible,reservada'],
        ]);

        if (! Esquema::tabla('kardex')) {
            return response()->json(['data' => [], 'cuadra' => true, 'saldos' => []]);
        }

        $usuario = $request->user();
        $tiendaId = $usuario->rol === 'supervisor'
            ? ($data['tienda_id'] ?? null)
            : $usuario->tienda_default_id;
        $nivel = $data['nivel'] ?? 'producto';
        $campo = $data['campo'] ?? 'disponible';

        $q = DB::table('kardex')->where('nivel', $nivel)->where('campo', $campo);
        if ($tiendaId) $q->where('tienda_id', $tiendaId);

        // Qué filas del libro son de este producto en cada nivel.
        $variantes = DB::table('producto_variantes')->where('producto_id', $productoId)->pluck('id');
        $configs = Esquema::tabla('producto_variante_configs')
            ? DB::table('producto_variante_configs')->where('producto_id', $productoId)->pluck('id')
            : collect();
        match ($nivel) {
            'producto'    => $q->where('producto_id', $productoId),
            'variante'    => $q->whereIn('variante_id', $variantes),
            'medida'      => $q->whereIn('config_id', $configs),
            'combinacion' => $q->whereIn('variante_id', $variantes)->whereIn('config_id', $configs),
        };

        // El libro de un producto es corto: se trae entero para sacar el saldo
        // corrido de cada fila (tienda, tela, medida) y se manda lo último.
        $filas = $q->orderBy('id')->get();

        $saldos = [];
        foreach ($filas as $f) {
            $k = ($f->tienda_id ?? '') . '|' . ($nivel === 'producto' || $nivel === 'medida' ? '' : ($f->variante_id ?? '')) . '|' . ($nivel === 'producto' || $nivel === 'variante' ? '' : ($f->config_id ?? ''));
            $saldos[$k] = round(($saldos[$k] ?? 0) + (float) $f->cantidad, 2);
            $f->saldo_libro = $saldos[$k];
        }

        $ultimas = $filas->reverse()->take(150)->values();

        return response()->json([
            'data'   => $this->conNombres($ultimas),
            'cuadra' => $this->cuadra($nivel, $campo, $saldos, $productoId, $variantes, $configs, $tiendaId),
            'total'  => $filas->count(),
        ]);
    }

    /**
     * La suma del libro de cada fila es lo guardado (una consulta). Si no
     * cuadra, la pantalla lo dice: `kardex:conciliar` lo anota esa noche.
     */
    private function cuadra(string $nivel, string $campo, array $saldos, int $productoId, $variantes, $configs, ?int $tiendaId): bool
    {
        $columna = $campo === 'disponible' ? 'cantidad_disponible' : 'cantidad_reservada';
        [$tabla, $cols] = match ($nivel) {
            'producto'    => ['inventario', ['tienda_id']],
            'variante'    => ['inventario_variantes', ['tienda_id', 'variante_id']],
            'medida'      => ['inventario_variante_configs', ['tienda_id', 'config_id']],
            'combinacion' => ['inventario_variante_combinaciones', ['tienda_id', 'variante_id', 'config_id']],
        };
        if (! Esquema::tabla($tabla)) return true;

        $q = DB::table($tabla);
        match ($nivel) {
            'producto'    => $q->where('producto_id', $productoId),
            'variante'    => $q->whereIn('variante_id', $variantes),
            'medida'      => $q->whereIn('config_id', $configs),
            'combinacion' => $q->whereIn('variante_id', $variantes)->whereIn('config_id', $configs),
        };
        if ($tiendaId) $q->where('tienda_id', $tiendaId);

        $guardado = [];
        foreach ($q->get(array_merge($cols, [$columna])) as $r) {
            $k = ($r->tienda_id ?? '') . '|' . ($r->variante_id ?? '') . '|' . ($r->config_id ?? '');
            $guardado[$k] = (float) $r->{$columna};
        }

        foreach ($guardado + $saldos as $k => $_) {
            if (abs(($guardado[$k] ?? 0) - ($saldos[$k] ?? 0)) > 0.004) return false;
        }

        return true;
    }

    private function conNombres($filas)
    {
        $tiendas = DB::table('tiendas')->whereIn('id', $filas->pluck('tienda_id')->filter()->unique())->pluck('nombre', 'id');
        $variantes = DB::table('producto_variantes')->whereIn('id', $filas->pluck('variante_id')->filter()->unique())
            ->get(['id', 'marca', 'marca_tela', 'nombre_color'])->keyBy('id');
        $medidas = $filas->pluck('config_id')->filter()->isEmpty() ? collect() : DB::table('producto_variante_configs as c')
            ->leftJoin('tipo_variante_opciones as o', 'o.id', '=', 'c.opcion_id')
            ->whereIn('c.id', $filas->pluck('config_id')->filter()->unique())
            ->pluck('o.nombre', 'c.id');

        // La orden se muestra con su número de verdad (#4300, FV2-3), no con el id.
        $idsOrden = $filas->where('documento_tipo', 'orden')->pluck('documento_id')->filter()->unique();
        $ordenes = $idsOrden->isEmpty() ? collect() : Orden::whereIn('id', $idsOrden)->get()->keyBy('id');

        return $filas->map(function ($f) use ($tiendas, $variantes, $medidas, $ordenes) {
            $v = $f->variante_id ? $variantes[$f->variante_id] ?? null : null;
            $detalle = array_filter([
                $v ? implode(' · ', array_filter([$v->marca, $v->marca_tela, $v->nombre_color])) : null,
                $f->config_id ? ($medidas[$f->config_id] ?? null) : null,
            ]);

            return [
                'id'           => $f->id,
                // La base guarda UTC sin zona: se manda con ella para que la pantalla no la lea como hora local.
                'fecha'        => $f->created_at ? \Illuminate\Support\Carbon::parse($f->created_at, 'UTC')->toIso8601String() : null,
                'tienda'       => $f->tienda_id ? ($tiendas[$f->tienda_id] ?? "Tienda {$f->tienda_id}") : null,
                'detalle'      => $detalle ? implode(' · ', $detalle) : null,
                'tipo'         => $f->tipo,
                'cantidad'     => (float) $f->cantidad,
                'saldo'        => $f->saldo_libro,
                'documento_tipo' => $f->documento_tipo,
                'documento_id' => $f->documento_id ? (int) $f->documento_id : null,
                'documento_ref' => $f->documento_tipo === 'orden' && isset($ordenes[$f->documento_id])
                    ? $ordenes[$f->documento_id]->referencia : null,
                'motivo'       => $f->motivo,
                'usuario'      => $f->usuario_nombre,
                'origen'       => $f->origen,
            ];
        })->values();
    }
}
