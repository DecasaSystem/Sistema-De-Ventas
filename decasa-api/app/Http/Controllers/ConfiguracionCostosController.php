<?php

namespace App\Http\Controllers;

use App\Models\FichaTecnica;
use App\Support\AjustesCostos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ConfiguracionCostosController extends Controller
{
    public function index(array $extra = [])
    {
        $salarios = DB::table('salarios_cargo')
            ->orderBy('cargo')
            ->get()
            ->map(fn($s) => (array) $s + [
                'tarifa_diaria' => round($s->tarifa_hora * 8, 0),
            ]);

        $procesos = DB::table('tarifas_proceso as tp')
            ->leftJoin('salarios_cargo as sc', 'sc.cargo', '=', 'tp.cargo')
            ->orderBy('tp.cargo')
            ->orderBy('tp.proceso')
            ->get([
                'tp.id', 'tp.proceso', 'tp.descripcion', 'tp.unidad',
                'tp.cargo', 'tp.dias_por_unidad', 'tp.tarifa',
                'sc.salario_mensual', 'sc.dias_laborales_mes', 'sc.tarifa_hora',
            ]);

        return response()->json([
            'salarios'              => $salarios,
            'procesos'              => $procesos,
            'factor_venta_sugerido' => $this->factorVentaSugerido(),
            'factor_venta_restauracion' => AjustesCostos::factorRestauracion(),
            // Desperdicio e indirectos generales (AjustesCostos)
            'pct_desperdicio'       => AjustesCostos::pctDesperdicio(),
            'pct_indirectos'        => AjustesCostos::pctIndirectos(),
            'historial_tarifas'     => $this->historialTarifas(),
            // Lo que el cotizador de IA respeta del negocio (Fase 5: antes escrito en BomBuilder)
            'reglas_cotizador'      => AjustesCostos::reglasCotizador(),
        ] + $extra);
    }

    /**
     * PUT /configuracion/costos/reglas-cotizador — las reglas del negocio que el cotizador de
     * IA respeta al armar una receta. No cambia ningún costo guardado: vale para las
     * cotizaciones que se pidan desde ahora.
     */
    public function guardarReglasCotizador(Request $request)
    {
        $data = $request->validate([
            'reglas_cotizador' => 'nullable|string|max:' . AjustesCostos::MAX_REGLAS_COTIZADOR,
        ]);

        return response()->json([
            'reglas_cotizador' => AjustesCostos::guardarReglasCotizador((string) ($data['reglas_cotizador'] ?? '')),
        ]);
    }

    /** Los últimos cambios del valor por hora de cada oficio (mejora 4). */
    private function historialTarifas(): array
    {
        if (! \App\Support\Esquema::tabla('tarifa_hora_historial')) return [];

        return DB::table('tarifa_hora_historial as h')
            ->leftJoin('usuarios as u', 'u.id', '=', 'h.usuario_id')
            ->orderByDesc('h.created_at')->orderByDesc('h.id')
            ->limit(30)
            ->get(['h.id', 'h.cargo', 'h.tarifa_anterior', 'h.tarifa_nueva', 'h.fichas_afectadas',
                   'h.impacto_total', 'h.created_at', 'u.nombre as usuario'])
            ->map(fn ($h) => [
                'id'               => $h->id,
                'cargo'            => $h->cargo,
                'antes'            => (float) $h->tarifa_anterior,
                'despues'          => (float) $h->tarifa_nueva,
                'fichas_afectadas' => (int) $h->fichas_afectadas,
                'impacto_total'    => (float) $h->impacto_total,
                'usuario'          => $h->usuario,
                'fecha'            => \Illuminate\Support\Carbon::parse($h->created_at)->toIso8601String(),
            ])->all();
    }

    /**
     * PUT /configuracion/costos/extras — desperdicio (% de los materiales) e indirectos (% del
     * costo) generales (mejora 6). Todas las recetas se recalculan y queda en su historial.
     */
    public function guardarExtras(Request $request)
    {
        $data = $request->validate([
            'pct_desperdicio' => 'required|numeric|min:0|max:100',
            'pct_indirectos'  => 'required|numeric|min:0|max:100',
        ]);

        $antesD = AjustesCostos::pctDesperdicio();
        $antesI = AjustesCostos::pctIndirectos();
        $nuevoD = round((float) $data['pct_desperdicio'], 2);
        $nuevoI = round((float) $data['pct_indirectos'], 2);

        $motivo = [];
        if ($antesD !== $nuevoD) $motivo[] = "Desperdicio general: {$this->pct($antesD)} → {$this->pct($nuevoD)}";
        if ($antesI !== $nuevoI) $motivo[] = "Indirectos: {$this->pct($antesI)} → {$this->pct($nuevoI)}";

        $cambios = [];
        if ($motivo) {
            $cambios = DB::transaction(function () use ($nuevoD, $nuevoI, $motivo) {
                AjustesCostos::guardar(AjustesCostos::CLAVE_DESPERDICIO, $nuevoD);
                AjustesCostos::guardar(AjustesCostos::CLAVE_INDIRECTOS, $nuevoI);
                return FichaTecnica::recalcularVarias(null, implode(' · ', $motivo));
            });
        }

        return $this->index(['fichas_afectadas' => count($cambios), 'impacto_total' => round(array_sum($cambios), 2)]);
    }

    private function pct(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',') . ' %';
    }

    /** Factor con el que se sugiere el precio de venta (costo × factor). Default ×2.0. */
    private function factorVentaSugerido(): float
    {
        $valor = DB::table('configuracion')->where('clave', 'factor_venta_sugerido')->value('valor');
        return is_numeric($valor) && (float) $valor > 0 ? (float) $valor : 2.0;
    }

    /** PUT /configuracion/costos/factor-venta — ajusta el factor de sugerencia de venta. */
    public function guardarFactorVenta(Request $request)
    {
        $data = $request->validate([
            'factor_venta_sugerido'     => 'required|numeric|min:1|max:10',
            // El de las restauraciones (mejora 10); opcional para que una app vieja siga guardando
            'factor_venta_restauracion' => 'nullable|numeric|min:1|max:10',
        ]);

        DB::table('configuracion')->updateOrInsert(
            ['clave' => 'factor_venta_sugerido'],
            ['valor' => (string) $data['factor_venta_sugerido'], 'updated_at' => now()],
        );
        if (isset($data['factor_venta_restauracion'])) {
            DB::table('configuracion')->updateOrInsert(
                ['clave' => AjustesCostos::CLAVE_FACTOR_RESTAURACION],
                ['valor' => (string) $data['factor_venta_restauracion'], 'updated_at' => now()],
            );
        }

        return response()->json([
            'factor_venta_sugerido'     => (float) $data['factor_venta_sugerido'],
            'factor_venta_restauracion' => AjustesCostos::factorRestauracion(),
        ]);
    }

    public function guardar(Request $request)
    {
        $data = $request->validate([
            'salarios'                        => 'required|array',
            'salarios.*.cargo'                => 'required|string',
            'salarios.*.salario_mensual'      => 'required|numeric|min:0',
            'salarios.*.dias_laborales_mes'   => 'required|integer|min:1|max:31',
            'salarios.*.tarifa_hora'          => 'required|numeric|min:0',
            'procesos'                        => 'required|array',
            'procesos.*.id'                   => 'required|integer|exists:tarifas_proceso,id',
            'procesos.*.dias_por_unidad'      => 'required|numeric|min:0',
        ]);

        $usuarioId = $request->user()?->id;

        $cambios = DB::transaction(function () use ($data, $usuarioId) {
            // Lo de antes, para el historial: valor por hora de cada oficio
            $antes = DB::table('salarios_cargo')->pluck('tarifa_hora', 'cargo')->map(fn ($v) => round((float) $v, 2));

            // 1. Actualizar salarios (salario_mensual y tarifa_hora son independientes)
            foreach ($data['salarios'] as $s) {
                DB::table('salarios_cargo')
                    ->where('cargo', $s['cargo'])
                    ->update([
                        'salario_mensual'    => $s['salario_mensual'],
                        'dias_laborales_mes' => $s['dias_laborales_mes'],
                        'tarifa_hora'        => $s['tarifa_hora'],
                        'updated_at'         => now(),
                    ]);
            }

            // 2. Reindexar salarios para cálculo
            $salarios = DB::table('salarios_cargo')->get()->keyBy('cargo');

            // 3. Actualizar días_por_unidad y recalcular tarifa usando tarifa_hora (incentivo)
            $fichasPorCargo = [];
            foreach ($data['procesos'] as $p) {
                $proceso = DB::table('tarifas_proceso')->find($p['id']);
                $salario = $proceso->cargo ? $salarios->get($proceso->cargo) : null;

                // tarifa por pieza = tarifa_hora × horas_por_pieza (dias_por_unidad × 8)
                $nuevaTarifa = $salario && $salario->tarifa_hora > 0
                    ? round($salario->tarifa_hora * 8 * $p['dias_por_unidad'], 0)
                    : $proceso->tarifa;

                DB::table('tarifas_proceso')
                    ->where('id', $p['id'])
                    ->update([
                        'dias_por_unidad' => $p['dias_por_unidad'],
                        'tarifa'          => $nuevaTarifa,
                        'updated_at'      => now(),
                    ]);

                // Propagar a los ítems vinculados con la tarifa_hora del incentivo (una consulta
                // por trabajo, no una por ítem)
                $tarifaHora = $salario ? round($salario->tarifa_hora, 2) : 0;
                if ($tarifaHora > 0) {
                    $vinculados = DB::table('ficha_tecnica_items')->where('tarifa_proceso_id', $p['id']);
                    $fichas = (clone $vinculados)->distinct()->pluck('ficha_tecnica_id')->all();
                    if (! $fichas) continue;

                    $vinculados->update([
                        'precio_unitario' => $tarifaHora,
                        'subtotal'        => DB::raw('ROUND(cantidad * ' . $tarifaHora . ', 2)'),
                        'updated_at'      => now(),
                    ]);
                    $fichasPorCargo[$proceso->cargo] = array_merge($fichasPorCargo[$proceso->cargo] ?? [], $fichas);
                }
            }

            // 4. Qué oficios cambiaron de valor por hora: eso es lo que mueve las recetas
            $cambiaron = [];
            foreach ($salarios as $cargo => $s) {
                $a = $antes[$cargo] ?? 0.0;
                $n = round((float) $s->tarifa_hora, 2);
                if ($a !== $n) $cambiaron[$cargo] = [$a, $n];
            }

            $motivo = $cambiaron
                ? implode(' · ', array_map(fn ($c, $v) => 'Tarifa de ' . $c . ': ' . $this->pesos($v[0]) . ' → ' . $this->pesos($v[1]) . '/h',
                    array_keys($cambiaron), $cambiaron))
                : 'Se guardaron las tarifas';

            $todas = array_values(array_unique(array_merge(...array_values($fichasPorCargo ?: [[]]))));
            $cambios = $todas ? FichaTecnica::recalcularVarias($todas, $motivo) : [];

            if (\App\Support\Esquema::tabla('tarifa_hora_historial')) {
                foreach ($cambiaron as $cargo => [$a, $n]) {
                    $suyas = array_unique($fichasPorCargo[$cargo] ?? []);
                    $mov   = array_intersect_key($cambios, array_flip($suyas));
                    DB::table('tarifa_hora_historial')->insert([
                        'cargo'            => $cargo,
                        'tarifa_anterior'  => $a,
                        'tarifa_nueva'     => $n,
                        'fichas_afectadas' => count($mov),
                        'impacto_total'    => round(array_sum($mov), 2),
                        'usuario_id'       => $usuarioId,
                        'created_at'       => now(),
                    ]);
                }
            }

            return $cambios;
        });

        // La pantalla dice cuántas recetas movió el cambio
        return $this->index(['fichas_afectadas' => count($cambios), 'impacto_total' => round(array_sum($cambios), 2)]);
    }

    private function pesos(float $n): string
    {
        return '$' . number_format($n, 0, ',', '.');
    }

    // POST /configuracion/costos/cargos — crear nuevo tipo de operario
    public function crearCargo(Request $request)
    {
        $data = $request->validate([
            'cargo'             => 'required|string|max:50',
            'descripcion'       => 'required|string|max:200',
            'salario_mensual'   => 'required|numeric|min:0',
            'dias_laborales_mes'=> 'nullable|integer|min:1|max:31',
            'tarifa_hora'       => 'nullable|numeric|min:0',
        ]);

        $slug = Str::slug($data['cargo'], '_');

        if (DB::table('salarios_cargo')->where('cargo', $slug)->exists()) {
            return response()->json(['message' => "Ya existe un cargo con ese nombre ({$slug})."], 422);
        }

        DB::table('salarios_cargo')->insert([
            'cargo'             => $slug,
            'descripcion'       => $data['descripcion'],
            'salario_mensual'   => $data['salario_mensual'],
            'dias_laborales_mes'=> $data['dias_laborales_mes'] ?? 26,
            'tarifa_hora'       => $data['tarifa_hora'] ?? 0,
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);

        return $this->index();
    }

    // DELETE /configuracion/costos/cargos/{cargo}
    public function eliminarCargo(string $cargo)
    {
        $base = ['carpintero', 'tapicero', 'costurera', 'lacador'];
        if (in_array($cargo, $base)) {
            return response()->json(['message' => 'No se puede eliminar un cargo base del sistema.'], 422);
        }

        if (DB::table('tarifas_proceso')->where('cargo', $cargo)->exists()) {
            return response()->json(['message' => 'Elimina primero los trabajos vinculados a este cargo.'], 422);
        }

        DB::table('salarios_cargo')->where('cargo', $cargo)->delete();
        return $this->index();
    }

    // POST /configuracion/costos/procesos — crear nuevo trabajo dentro de un cargo
    public function crearProceso(Request $request)
    {
        $data = $request->validate([
            'nombre'      => 'required|string|max:100',
            'descripcion' => 'nullable|string|max:300',
            'unidad'      => 'required|in:pieza,m2,ml,hora,puesto',
            'cargo'       => 'required|exists:salarios_cargo,cargo',
            'horas'       => 'required|numeric|min:0',
        ]);

        // Generar clave única: cargo_nombre_timestamp si hay colisión
        $base = Str::slug($data['cargo'] . '_' . $data['nombre'], '_');
        $slug = $base;
        $i    = 2;
        while (DB::table('tarifas_proceso')->where('proceso', $slug)->exists()) {
            $slug = $base . '_' . $i++;
        }

        $salario     = DB::table('salarios_cargo')->where('cargo', $data['cargo'])->first();
        $diasPorUnidad = $data['horas'] / 8;
        $tarifa      = ($salario && $salario->tarifa_hora > 0)
            ? round($salario->tarifa_hora * $data['horas'], 0)
            : 0;

        DB::table('tarifas_proceso')->insert([
            'proceso'        => $slug,
            'descripcion'    => $data['descripcion'] ?: $data['nombre'],
            'unidad'         => $data['unidad'],
            'cargo'          => $data['cargo'],
            'aplica_a'       => 'personalizado',
            'dias_por_unidad'=> $diasPorUnidad,
            'tarifa'         => $tarifa,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        return $this->index();
    }

    // DELETE /configuracion/costos/procesos/{id}
    public function eliminarProceso(int $id)
    {
        if (DB::table('ficha_tecnica_items')->where('tarifa_proceso_id', $id)->exists()) {
            return response()->json(['message' => 'Este trabajo está en uso en fichas técnicas. Desvinculado primero.'], 422);
        }

        DB::table('tarifas_proceso')->where('id', $id)->delete();
        return $this->index();
    }
}
