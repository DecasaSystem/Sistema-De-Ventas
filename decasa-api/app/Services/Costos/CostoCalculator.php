<?php

namespace App\Services\Costos;

use Illuminate\Support\Facades\DB;

/**
 * Aritmética del cotizador. Sin IA.
 *
 * Recibe la receta (BOM) que armó el modelo — material_id + cantidad, cargo + horas —
 * y calcula el costo trayendo los precios de la BD por ID. El modelo nunca escribe un
 * precio: si un material_id no existe o un cargo es desconocido, la línea se descarta
 * y queda registrada en las notas.
 */
class CostoCalculator
{
    /**
     * @param array $bom       Receta devuelta por BomBuilder.
     * @param array $opciones  multiplicador, regla_venta, precio_catalogo, cantidad.
     */
    public function calcular(array $bom, array $opciones = []): array
    {
        $multiplicador  = (float) ($opciones['multiplicador'] ?? 2.2);
        $reglaVenta     = $opciones['regla_venta'] ?? 'multiplicador';
        $precioCatalogo = isset($opciones['precio_catalogo']) ? (float) $opciones['precio_catalogo'] : null;
        $cantidad       = max(1, (int) ($opciones['cantidad'] ?? 1));

        $componentes = $bom['componentes'] ?? [];

        // Precios reales desde la BD — nunca los del modelo
        $ids = [];
        foreach ($componentes as $c) {
            foreach (($c['materiales'] ?? []) as $m) {
                if (! empty($m['material_id'])) $ids[] = (int) $m['material_id'];
            }
        }

        $materiales = empty($ids)
            ? collect()
            : DB::table('materiales')->whereIn('id', array_unique($ids))
                ->get(['id', 'nombre', 'unidad', 'precio_unitario'])->keyBy('id');

        $cargos = DB::table('salarios_cargo')->get(['cargo', 'tarifa_hora'])->keyBy('cargo');

        // Trabajos por tipo (mejora 8): el precio sale de lo que cuesta ese trabajo en las
        // recetas reales, nunca del modelo
        $hayTrabajos = collect($componentes)->contains(fn ($c) => ! empty($c['trabajos']));
        $preciosTrabajo = $opciones['precios_trabajo'] ?? ($hayTrabajos ? self::preciosDeTrabajos() : []);
        $tiposNombre = $hayTrabajos && \App\Support\Esquema::tabla('tipos_mano_obra')
            ? DB::table('tipos_mano_obra')->pluck('nombre', 'id') : collect();

        $desgloseMat = [];
        $desgloseMo  = [];
        $descartes   = [];

        $multiComponente = count($componentes) > 1;

        foreach ($componentes as $comp) {
            $prefijo = $multiComponente && ! empty($comp['nombre'])
                ? trim($comp['nombre']) . ' · '
                : '';

            foreach (($comp['materiales'] ?? []) as $m) {
                $id  = (int) ($m['material_id'] ?? 0);
                $qty = (float) ($m['cantidad'] ?? 0);
                $mat = $materiales->get($id);

                if (! $mat) {
                    $descartes[] = "Material no reconocido (id {$id}) — línea omitida del cálculo.";
                    continue;
                }
                if ($qty <= 0) {
                    $descartes[] = "Cantidad inválida para {$mat->nombre} — línea omitida.";
                    continue;
                }

                $precio = (float) $mat->precio_unitario;

                $desgloseMat[] = [
                    'descripcion'     => $prefijo . $mat->nombre . ' — ' . $this->num($qty) . ' '
                                       . ($mat->unidad ?: 'und') . ' × ' . $this->cop($precio),
                    'subtotal'        => round($qty * $precio, 2),
                    'material_id'     => $id,
                    'cantidad'        => $qty,
                    'precio_unitario' => $precio,
                ];
            }

            foreach (($comp['mano_obra'] ?? []) as $mo) {
                $cargo = mb_strtolower(trim($mo['cargo'] ?? ''));
                $horas = (float) ($mo['horas'] ?? 0);
                $ref   = $cargos->get($cargo);

                if (! $ref) {
                    $descartes[] = "Cargo no reconocido ('{$cargo}') — mano de obra omitida.";
                    continue;
                }
                if ($horas <= 0) {
                    $descartes[] = "Horas inválidas para {$cargo} — línea omitida.";
                    continue;
                }

                $tarifaHora = (float) $ref->tarifa_hora;
                $proceso    = ! empty($mo['proceso']) ? ' — ' . str_replace('_', ' ', $mo['proceso']) : '';

                $desgloseMo[] = [
                    'descripcion'     => $prefijo . ucfirst($cargo) . $proceso . ': '
                                       . $this->num($horas) . ' h × ' . $this->cop($tarifaHora) . '/h',
                    'subtotal'        => round($horas * $tarifaHora, 2),
                    'cargo'           => $cargo,
                    'horas'           => $horas,
                    'precio_unitario' => $tarifaHora,
                ];
            }

            foreach (($comp['trabajos'] ?? []) as $tr) {
                $tipoId = (int) ($tr['tipo_mano_obra_id'] ?? 0);
                $cant   = (float) ($tr['cantidad'] ?? 0);
                $nombre = $tiposNombre[$tipoId] ?? "trabajo {$tipoId}";
                $precio = $preciosTrabajo[$tipoId] ?? null;

                if ($precio === null || $precio <= 0) {
                    $descartes[] = "{$nombre}: ninguna receta tiene su costo todavía — trabajo omitido.";
                    continue;
                }
                if ($cant <= 0) {
                    $descartes[] = "Cantidad inválida para {$nombre} — línea omitida.";
                    continue;
                }

                $desgloseMo[] = [
                    'descripcion'       => $prefijo . $nombre . ': ' . $this->num($cant) . ' × ' . $this->cop($precio)
                                         . ' (promedio de las recetas)',
                    'subtotal'          => round($cant * $precio, 2),
                    'tipo_mano_obra_id' => $tipoId,
                    'cantidad'          => $cant,
                    'precio_unitario'   => $precio,
                ];
            }
        }

        $totalMateriales = round(array_sum(array_column($desgloseMat, 'subtotal')), 2);
        $totalManoObra   = round(array_sum(array_column($desgloseMo,  'subtotal')), 2);

        // Desperdicio e indirectos generales (mejora 6): la misma cuenta de las recetas, así
        // un estimado se compara parejo con una ficha. En 0 % (de fábrica) no agregan nada.
        $extras = \App\Support\AjustesCostos::extras($totalMateriales, $totalManoObra);
        if ($extras['desperdicio'] > 0) {
            $desgloseMat[] = [
                'descripcion' => 'Desperdicio de materiales (' . $this->num(\App\Support\AjustesCostos::pctDesperdicio()) . ' %)',
                'subtotal'    => $extras['desperdicio'],
                'es_extra'    => true,
            ];
            $totalMateriales = round($totalMateriales + $extras['desperdicio'], 2);
        }
        if ($extras['indirectos'] > 0) {
            $desgloseMo[] = [
                'descripcion' => 'Costos indirectos (' . $this->num(\App\Support\AjustesCostos::pctIndirectos()) . ' %)',
                'subtotal'    => $extras['indirectos'],
                'es_extra'    => true,
            ];
            $totalManoObra = round($totalManoObra + $extras['indirectos'], 2);
        }

        // El desglose es por unidad; la cantidad multiplica el total
        $precioFabricacion = (int) round(($totalMateriales + $totalManoObra) * $cantidad);

        // Regla de venta
        if ($reglaVenta === 'catalogo_mas_costo' && $precioCatalogo) {
            // Retapizado / ajuste sobre mueble ya fabricado: el cliente paga el producto
            // más el costo del servicio. Sin multiplicador de fabricación.
            $precioSugerido = (int) round(($precioCatalogo * $cantidad) + $precioFabricacion);
        } else {
            $precioSugerido = (int) round($precioFabricacion * $multiplicador);
            if ($precioCatalogo) {
                $precioSugerido = max($precioSugerido, (int) round($precioCatalogo * $cantidad));
            }
        }

        $sinDatos = empty($desgloseMat) && empty($desgloseMo);

        return [
            'precio_fabricacion'    => $precioFabricacion,
            'precio_sugerido_venta' => $precioSugerido,
            'costo_materiales'      => (int) round($totalMateriales * $cantidad),
            'costo_mano_obra'       => (int) round($totalManoObra   * $cantidad),
            'desglose_materiales'   => $desgloseMat,
            'desglose_mano_obra'    => $desgloseMo,
            'notas'                 => $this->notas($bom, $descartes, $sinDatos),
            'requiere_revision'     => $sinDatos,
            'multiplicador_usado'   => $reglaVenta === 'multiplicador' ? $multiplicador : null,
            'regla_venta'           => $reglaVenta,
        ];
    }

    /**
     * Lo que cuesta cada trabajo (tipo_mano_obra) en las recetas vigentes: el promedio del
     * costo escrito por trabajo. id => precio. Un solo viaje a la base.
     */
    public static function preciosDeTrabajos(): array
    {
        if (! \App\Support\Esquema::columna('ficha_tecnica_items', 'tipo_mano_obra_id')) return [];

        $q = DB::table('ficha_tecnica_items as i')
            ->join('fichas_tecnicas as ft', 'ft.id', '=', 'i.ficha_tecnica_id')
            ->whereNotNull('i.tipo_mano_obra_id')
            ->where('i.precio_unitario', '>', 0);
        \App\Models\FichaTecnica::vigentes($q, 'ft');

        return $q->groupBy('i.tipo_mano_obra_id')
            ->selectRaw('i.tipo_mano_obra_id as id, AVG(i.precio_unitario) as precio')
            ->pluck('precio', 'id')
            ->mapWithKeys(fn ($p, $id) => [(int) $id => round((float) $p, 2)])
            ->all();
    }

    /**
     * Notas para el vendedor. Las líneas con ⚠️ las resalta el front.
     */
    private function notas(array $bom, array $descartes, bool $sinDatos): string
    {
        $lineas = [];

        foreach (($bom['supuestos'] ?? []) as $s) {
            if (is_string($s) && trim($s) !== '') $lineas[] = trim($s);
        }

        foreach (($bom['consultar'] ?? []) as $c) {
            if (is_string($c) && trim($c) !== '') {
                $c = trim($c);
                $lineas[] = str_starts_with($c, '⚠️') ? $c : "⚠️ CONSULTAR: {$c}";
            }
        }

        foreach (array_unique($descartes) as $d) {
            $lineas[] = "⚠️ {$d}";
        }

        if ($sinDatos) {
            $lineas[] = '⚠️ No se pudo construir el desglose con materiales del catálogo. '
                      . 'Envía una consulta de costo al ebanista.';
        }

        return implode("\n", $lineas);
    }

    private function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
    }

    private function cop(float $n): string
    {
        return '$' . number_format($n, 0, ',', '.');
    }
}
