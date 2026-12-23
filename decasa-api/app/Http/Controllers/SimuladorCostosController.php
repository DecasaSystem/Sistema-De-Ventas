<?php

namespace App\Http\Controllers;

use App\Models\FichaTecnica;
use App\Models\Orden;
use App\Services\Costos\RecetasDeProductos;
use App\Support\AjustesCostos;
use App\Support\Esquema;
use App\Services\RangoFechas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Costos → Simulador y Costos → Márgenes → Lo vendido (mejoras 12 y 2, usuario 2026-12-04).
 * Los dos solo leen: no cambian ningún precio, receta ni orden.
 */
class SimuladorCostosController extends Controller
{
    /**
     * POST /costos/simular — "si la espuma sube 10 % y el tapicero pasa a $X la hora, ¿cuánto
     * suben mis costos y qué productos quedan con margen bajo?".
     *
     * Body (todo opcional):
     *   materiales:      [{ id, pct?: número (sube/baja %), precio?: número (precio nuevo) }]
     *   materiales_pct:  número — todos los materiales suben/bajan ese % (además de los de arriba)
     *   cargos:          [{ cargo, pct?: número, tarifa_hora?: número }]
     *   pct_desperdicio, pct_indirectos: los generales que se quieren probar
     *
     * La cuenta es la misma de las recetas (FichaTecnica::recalcularVarias + AjustesCostos):
     * con nada cambiado da exactamente el costo de hoy de cada receta.
     */
    public function simular(Request $request)
    {
        $data = $request->validate([
            'materiales'           => 'nullable|array|max:200',
            'materiales.*.id'      => 'required|integer',
            'materiales.*.pct'     => 'nullable|numeric|min:-100|max:1000',
            'materiales.*.precio'  => 'nullable|numeric|min:0',
            'materiales_pct'       => 'nullable|numeric|min:-100|max:1000',
            'cargos'               => 'nullable|array|max:50',
            'cargos.*.cargo'       => 'required|string|max:100',
            'cargos.*.pct'         => 'nullable|numeric|min:-100|max:1000',
            'cargos.*.tarifa_hora' => 'nullable|numeric|min:0',
            'pct_desperdicio'      => 'nullable|numeric|min:0|max:100',
            'pct_indirectos'       => 'nullable|numeric|min:0|max:100',
        ]);

        // Precio nuevo de cada material tocado
        $mats = collect($data['materiales'] ?? []);
        $precioHoy = $mats->isEmpty() ? collect() : DB::table('materiales')->whereIn('id', $mats->pluck('id'))->pluck('precio_unitario', 'id');
        $nuevoMat = [];
        foreach ($mats as $m) {
            $hoy = (float) ($precioHoy[$m['id']] ?? 0);
            $nuevoMat[(int) $m['id']] = isset($m['precio']) && $m['precio'] !== null
                ? (float) $m['precio']
                : $hoy * (1 + (float) ($m['pct'] ?? 0) / 100);
        }
        $todosPct = (float) ($data['materiales_pct'] ?? 0);

        // Valor por hora nuevo de cada oficio tocado; cada trabajo de Tarifas es de un oficio
        $horaHoy = DB::table('salarios_cargo')->pluck('tarifa_hora', 'cargo');
        $nuevaHora = [];
        foreach ($data['cargos'] ?? [] as $c) {
            $hoy = (float) ($horaHoy[$c['cargo']] ?? 0);
            $nuevaHora[$c['cargo']] = isset($c['tarifa_hora']) && $c['tarifa_hora'] !== null
                ? (float) $c['tarifa_hora']
                : $hoy * (1 + (float) ($c['pct'] ?? 0) / 100);
        }
        $cargoDeTrabajo = DB::table('tarifas_proceso')->pluck('cargo', 'id');

        $pd = isset($data['pct_desperdicio']) ? (float) $data['pct_desperdicio'] : null;   // null = el de cada receta
        $pi = isset($data['pct_indirectos']) ? (float) $data['pct_indirectos'] : AjustesCostos::pctIndirectos();
        $pdGeneral = $pd ?? AjustesCostos::pctDesperdicio();

        $fichas = $this->fichasConPrecio();
        $items  = DB::table('ficha_tecnica_items')
            ->whereIn('ficha_tecnica_id', $fichas->keys())
            ->get(['ficha_tecnica_id', 'material_id', 'tarifa_proceso_id', 'cantidad', 'subtotal', 'es_mano_obra'])
            ->groupBy('ficha_tecnica_id');

        $factor = $this->factorVenta();
        $filas = [];
        $antesTotal = 0.0;
        $despuesTotal = 0.0;

        foreach ($fichas as $id => $f) {
            $mat = 0.0;
            $mo  = 0.0;
            foreach ($items->get($id, collect()) as $it) {
                $sub = (float) $it->subtotal;
                if ($it->es_mano_obra) {
                    $cargo = $it->tarifa_proceso_id ? ($cargoDeTrabajo[$it->tarifa_proceso_id] ?? null) : null;
                    if ($cargo !== null && array_key_exists($cargo, $nuevaHora)) {
                        $sub = round((float) $it->cantidad * $nuevaHora[$cargo], 2);
                    }
                    $mo += $sub;
                } else {
                    if ($it->material_id && array_key_exists((int) $it->material_id, $nuevoMat)) {
                        $sub = round((float) $it->cantidad * $nuevoMat[(int) $it->material_id], 2);
                    }
                    if ($todosPct) $sub = round($sub * (1 + $todosPct / 100), 2);
                    $mat += $sub;
                }
            }

            // Una receta con desperdicio propio lo conserva, salvo que se pruebe el general
            $pdReceta = $pd ?? ($f->pct_desperdicio !== null ? (float) $f->pct_desperdicio : $pdGeneral);
            $nuevo = AjustesCostos::extras(round($mat, 2), round($mo, 2), $pdReceta, $pi)['total'];
            $antes = round((float) $f->costo_total, 2);
            $antesTotal += $antes;
            $despuesTotal += $nuevo;
            if (abs($nuevo - $antes) < 0.5) continue;

            $precio = $f->precio;
            $filas[] = [
                'id'             => (int) $id,
                'nombre'         => $f->nombre,
                'producto_id'    => $f->producto_id ? (int) $f->producto_id : null,
                'costo_antes'    => $antes,
                'costo_despues'  => $nuevo,
                'diferencia'     => round($nuevo - $antes, 2),
                'pct'            => $antes > 0 ? round(($nuevo - $antes) / $antes * 100, 1) : null,
                'precio'         => $precio,
                'nivel_antes'    => $this->nivel($antes, $precio, $factor),
                'nivel_despues'  => $this->nivel($nuevo, $precio, $factor),
            ];
        }

        usort($filas, fn ($a, $b) => $b['diferencia'] <=> $a['diferencia']);
        $con = collect($filas);

        return response()->json([
            'resumen' => [
                'recetas'          => $fichas->count(),
                'cambian'          => count($filas),
                'costo_antes'      => round($antesTotal, 2),
                'costo_despues'    => round($despuesTotal, 2),
                'pct'              => $antesTotal > 0 ? round(($despuesTotal - $antesTotal) / $antesTotal * 100, 1) : 0,
                // Lo que cambia de nivel por esto: lo que hoy está bien y quedaría bajo o a pérdida
                'pasan_a_perdida'  => $con->where('nivel_despues', 'perdida')->where('nivel_antes', '!=', 'perdida')->count(),
                'pasan_a_bajo'     => $con->where('nivel_despues', 'bajo')->where('nivel_antes', 'ok')->count(),
                'factor_venta'     => $factor,
            ],
            'fichas' => $filas,
        ]);
    }

    /**
     * GET /costos/margen-ventas?desde=&hasta= — lo vendido con su costo congelado el día de la
     * venta (mejora 2): por producto, cuánto se vendió, cuánto costó fabricarlo y el margen
     * real. Lo vendido antes de que existiera el costo congelado sale con el costo de la
     * receta de hoy y así se dice (`estimado`).
     */
    public function margenVentas(Request $request)
    {
        $data = $request->validate([
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date|after_or_equal:desde',
        ]);
        $hoy   = RangoFechas::hoy();
        $desde = $data['desde'] ?? $hoy->copy()->startOfMonth()->toDateString();
        $hasta = $data['hasta'] ?? $hoy->toDateString();
        $rango = [
            \Illuminate\Support\Carbon::parse($desde, 'America/Bogota')->startOfDay()->utc(),
            \Illuminate\Support\Carbon::parse($hasta, 'America/Bogota')->endOfDay()->utc(),
        ];

        $q = DB::table('orden_items as oi')
            ->join('ordenes as o', 'o.id', '=', 'oi.orden_id')
            ->leftJoin('productos as p', 'p.id', '=', 'oi.producto_id')
            ->whereBetween('o.created_at', $rango)
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->where(fn ($w) => $w->whereNull('oi.es_restauracion')->orWhere('oi.es_restauracion', false));
        \App\Models\OrdenItem::vivos($q, 'oi');

        $cols = ['oi.producto_id', 'oi.combo_config_id', 'oi.cantidad', 'oi.precio_unitario', 'oi.nombre_custom', 'p.nombre as producto'];
        $hayCongelado = Esquema::columna('orden_items', 'costo_unitario');
        if ($hayCongelado) $cols[] = 'oi.costo_unitario';
        if (! Esquema::columna('orden_items', 'combo_config_id')) $cols = array_values(array_diff($cols, ['oi.combo_config_id']));

        $filas = $q->get($cols);

        // Lo que no tiene costo congelado: el de la receta de hoy de esa medida.
        // Las recetas de todos esos productos se traen de una vez: preguntarlas
        // producto por producto eran cientos de viajes a la base (2026-12-23).
        $sinCongelar = $hayCongelado ? $filas->whereNull('costo_unitario') : $filas;
        $fichas = \App\Services\Costos\CostoDeItem::fichasDe($sinCongelar->pluck('producto_id')->filter()->all());
        $recetas = [];
        $porProducto = [];
        foreach ($filas as $r) {
            $costo = $hayCongelado && $r->costo_unitario !== null ? (float) $r->costo_unitario : null;
            $estimado = false;
            if ($costo === null && $r->producto_id) {
                $clave = $r->producto_id . ':' . ($r->combo_config_id ?? 0);
                $recetas[$clave] ??= \App\Services\Costos\CostoDeItem::recetaDe((int) $r->producto_id, $r->combo_config_id ?? null, $fichas);

                $costo = $recetas[$clave]['costo'] ?? null;
                $estimado = $costo !== null;
            }

            $clave = $r->producto_id ? 'p' . $r->producto_id : 'c' . mb_strtolower(trim((string) $r->nombre_custom));
            $g = $porProducto[$clave] ??= [
                'producto_id' => $r->producto_id ? (int) $r->producto_id : null,
                'nombre'      => $r->producto ?: ($r->nombre_custom ?: 'Sin nombre'),
                'unidades'    => 0, 'vendido' => 0.0, 'vendido_con_costo' => 0.0, 'costo' => 0.0,
                'unidades_sin_costo' => 0, 'unidades_estimadas' => 0,
            ];
            $cant = (float) $r->cantidad;
            $venta = $cant * (float) $r->precio_unitario;
            $g['unidades'] += $cant;
            $g['vendido']  += $venta;
            if ($costo !== null) {
                $g['vendido_con_costo'] += $venta;
                $g['costo'] += $cant * $costo;
                if ($estimado) $g['unidades_estimadas'] += $cant;
            } else {
                $g['unidades_sin_costo'] += $cant;
            }
            $porProducto[$clave] = $g;
        }

        $productos = collect($porProducto)->map(function ($g) {
            $g['vendido'] = round($g['vendido'], 2);
            $g['costo']   = round($g['costo'], 2);
            $g['ganancia'] = round($g['vendido_con_costo'] - $g['costo'], 2);
            $g['factor']  = $g['costo'] > 0 ? round($g['vendido_con_costo'] / $g['costo'], 2) : null;
            return $g;
        })->sortBy(fn ($g) => $g['factor'] ?? INF)->values();

        $vendido = $productos->sum('vendido');
        $conCosto = $productos->sum('vendido_con_costo');
        $costo = $productos->sum('costo');

        return response()->json([
            'desde' => $desde,
            'hasta' => $hasta,
            'resumen' => [
                'vendido'          => round($vendido, 2),
                'vendido_con_costo' => round($conCosto, 2),
                'costo'            => round($costo, 2),
                'ganancia'         => round($conCosto - $costo, 2),
                'factor'           => $costo > 0 ? round($conCosto / $costo, 2) : null,
                // Qué parte de lo vendido tiene costo (el resto: personalizados sin receta, importados…)
                'cobertura'        => $vendido > 0 ? round($conCosto / $vendido, 3) : 0,
                'factor_venta'     => $this->factorVenta(),
            ],
            'productos' => $productos,
        ]);
    }

    /** Recetas vigentes con su precio de venta (el de su medida; la general con medidas, sin precio). */
    private function fichasConPrecio()
    {
        $cols = ['ft.id', 'ft.nombre', 'ft.producto_id', 'ft.costo_total', 'p.precio_base'];
        $hayVersiones = RecetasDeProductos::hayVersiones();
        if ($hayVersiones) $cols[] = 'ft.variante_config_id';
        if (FichaTecnica::hayExtras()) $cols[] = 'ft.pct_desperdicio';

        $q = DB::table('fichas_tecnicas as ft')->leftJoin('productos as p', 'p.id', '=', 'ft.producto_id');
        FichaTecnica::vigentes($q, 'ft');
        $fichas = $q->get($cols)->keyBy('id');

        $configs = $hayVersiones
            ? DB::table('producto_variante_configs as c')
                ->join('tipos_variante as t', 't.id', '=', 'c.tipo_variante_id')
                ->whereIn('c.producto_id', $fichas->pluck('producto_id')->filter()->unique())
                ->get(['c.id', 'c.producto_id', 'c.precio_adicional', 't.afecta_precio'])
            : collect();
        $conMedidas = $configs->where('afecta_precio', true)->pluck('producto_id')->flip();
        $precioConfig = $configs->pluck('precio_adicional', 'id');

        return $fichas->each(function ($f) use ($hayVersiones, $conMedidas, $precioConfig) {
            $f->pct_desperdicio ??= null;
            $f->precio = null;
            if (! $f->producto_id) return;
            $cfg = $hayVersiones ? ($f->variante_config_id ?? null) : null;
            if ($cfg) {
                $p = (float) ($precioConfig[$cfg] ?? 0);
                $f->precio = $p > 0 ? $p : (float) $f->precio_base;
            } elseif (! $conMedidas->has($f->producto_id)) {
                $f->precio = (float) $f->precio_base;
            }
        });
    }

    /** Mismo criterio que la pantalla (useCostos.margenDe). */
    private function nivel(float $costo, ?float $precio, float $factor): ?string
    {
        if (! $costo || ! $precio) return null;
        if ($precio <= $costo) return 'perdida';

        return $precio / $costo < $factor ? 'bajo' : 'ok';
    }

    private function factorVenta(): float
    {
        $v = DB::table('configuracion')->where('clave', 'factor_venta_sugerido')->value('valor');

        return is_numeric($v) && (float) $v > 0 ? (float) $v : 2.0;
    }
}
