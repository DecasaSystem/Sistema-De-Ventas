<?php

namespace App\Services\Produccion;

use App\Models\Produccion;
use App\Models\ProduccionPaso;
use App\Models\Usuario;
use App\Services\Costos\CostoDeItem;
use App\Services\Materiales\ConsumoMateriales;
use App\Services\NotificacionService;
use App\Support\AjustesCostos;
use App\Support\Esquema;
use Illuminate\Support\Facades\DB;

/**
 * La orden de producción (auditoría ERP, Fase 2 paso 3; usuario 2026-12-22).
 *
 * Decisiones del usuario:
 * - **Cada pieza del taller es una OP** (OP-N, N = id de la pieza): qué se fabrica, para qué
 *   orden o para la Reserva, con qué receta, materiales, pasos, fechas y quién. Nadie hace un
 *   paso más para crearla.
 * - **El consumo real se confirma al terminar:** la lista de la receta viene llena y el taller
 *   la deja igual o la corrige (más tablas, otra espuma, algo que no estaba). Eso es lo que se
 *   descuenta de las existencias (ConsumoMateriales::ajustarAlConsumoReal).
 * - **Costo real = materiales reales + mano de obra de la receta** (las horas del taller son
 *   opcionales y no son confiables). Los indirectos van con el mismo % de Tarifas; el
 *   desperdicio no, porque lo real ya trae lo que se desperdició.
 * - **Aviso** a supervisores y a quien maneja Costos si el real pasa al estimado en más del
 *   % de `produccion_alerta_costo_pct` (de fábrica 10 %).
 *
 * Estimado: el costo congelado en el renglón de la venta (lo que costaba el día que se vendió)
 * o, si no hay, la receta de hoy. Así la variación incluye lo que subieron los materiales.
 */
class OrdenDeProduccion
{
    public const CLAVE_ALERTA = 'produccion_alerta_costo_pct';
    public const ALERTA_DE_FABRICA = 10.0;

    /** Desde cuándo se puede decir lo que se gastó: el taller ya terminó con la pieza. */
    public const ESTADOS_TERMINADO_EL_TALLER = ['pendiente_despachador', 'listo', 'entregado', 'en_reserva'];

    public static function referencia(Produccion $p): string
    {
        return 'OP-' . $p->id;
    }

    public static function alertaPct(): float
    {
        $v = Esquema::tabla('configuracion') ? DB::table('configuracion')->where('clave', self::CLAVE_ALERTA)->value('valor') : null;

        return is_numeric($v) ? max(0.0, (float) $v) : self::ALERTA_DE_FABRICA;
    }

    public static function guardarAlertaPct(float $pct): void
    {
        DB::table('configuracion')->updateOrInsert(['clave' => self::CLAVE_ALERTA], ['valor' => (string) round(max(0, min(500, $pct)), 1)]);
    }

    // ── Receta ────────────────────────────────────────────────────────────

    /** La receta de la pieza: la congelada en la venta, la de la medida o la general. */
    public static function fichaDe(Produccion $p): ?int
    {
        $item = $p->ordenItem;
        if ($item) {
            if ($item->es_restauracion || $item->retapizar) return null;
            if ($item->costo_ficha_id ?? null) return (int) $item->costo_ficha_id;
            $r = CostoDeItem::recetaDe($item->producto_id ? (int) $item->producto_id : null, $item->combo_config_id ? (int) $item->combo_config_id : null);
        } else {
            $r = CostoDeItem::recetaDe($p->producto_id ? (int) $p->producto_id : null, $p->combo_config_id ? (int) $p->combo_config_id : null);
        }

        return ! empty($r['ficha_id']) ? (int) $r['ficha_id'] : null;
    }

    public static function cantidad(Produccion $p): float
    {
        return (float) ($p->ordenItem?->cantidad ?? $p->cantidad ?? 1) ?: 1.0;
    }

    /**
     * Lo que pide la receta para esta pieza (por la cantidad), sin la mano de obra.
     *
     * @return array<int, array{material_id: ?int, descripcion: string, unidad: ?string, cantidad: float, precio_receta: float, lleva_existencias: bool}>
     */
    public static function planeado(Produccion $p, ?int $fichaId = null): array
    {
        $fichaId ??= self::fichaDe($p);
        if (! $fichaId || ! Esquema::tabla('ficha_tecnica_items')) return [];
        $cant = self::cantidad($p);
        $conExist = Esquema::columna('materiales', 'lleva_existencias');

        $q = DB::table('ficha_tecnica_items as fi')
            ->leftJoin('materiales as m', 'm.id', '=', 'fi.material_id')
            ->where('fi.ficha_tecnica_id', $fichaId)->where('fi.es_mano_obra', false)
            ->orderBy('fi.id');
        $cols = ['fi.material_id', 'fi.descripcion', 'fi.unidad', 'fi.cantidad', 'fi.precio_unitario', 'm.nombre as material_nombre', 'm.unidad as material_unidad'];
        if ($conExist) $cols[] = 'm.lleva_existencias';

        // Un material repetido en la receta (dos secciones) se junta en un renglón.
        $lineas = [];
        foreach ($q->get($cols) as $r) {
            $clave = $r->material_id ? 'm' . $r->material_id : 't' . count($lineas);
            $cantidad = round((float) $r->cantidad * $cant, 4);
            if (isset($lineas[$clave])) {
                $lineas[$clave]['cantidad'] = round($lineas[$clave]['cantidad'] + $cantidad, 4);
                continue;
            }
            $lineas[$clave] = [
                'material_id'       => $r->material_id ? (int) $r->material_id : null,
                'descripcion'       => (string) ($r->material_nombre ?? $r->descripcion),
                'unidad'            => $r->material_unidad ?? $r->unidad,
                'cantidad'          => $cantidad,
                'precio_receta'     => (float) $r->precio_unitario,
                'lleva_existencias' => (bool) ($r->lleva_existencias ?? false),
            ];
        }

        return array_values($lineas);
    }

    /** @return array{total: ?float, mano_obra: float, ficha_id: ?int} */
    public static function estimado(Produccion $p, ?int $fichaId = null): array
    {
        $fichaId ??= self::fichaDe($p);
        $cant  = self::cantidad($p);
        $ficha = $fichaId ? DB::table('fichas_tecnicas')->where('id', $fichaId)->first(['costo_total', 'costo_mano_obra']) : null;
        $congelado = $p->ordenItem?->costo_unitario ?? null;

        $total = $congelado !== null ? (float) $congelado * $cant : ($ficha ? (float) $ficha->costo_total * $cant : null);

        return [
            'total'     => $total !== null && $total > 0 ? round($total, 2) : null,
            'mano_obra' => round((float) ($ficha->costo_mano_obra ?? 0) * $cant, 2),
            'ficha_id'  => $fichaId,
        ];
    }

    // ── Consumo real ─────────────────────────────────────────────────────

    /** Por qué no se puede decir todavía lo que se gastó, o null si sí se puede. */
    public static function porQueNoConfirmar(Produccion $p): ?string
    {
        if ($p->estado === 'cancelado') return 'La pieza está cancelada.';
        if ($p->prefabricado_id) return 'Quedó en Prefabricados: lo que se gastó se dice cuando se termine el mueble que lo use.';
        if (! in_array($p->estado, self::ESTADOS_TERMINADO_EL_TALLER, true)) {
            return 'El taller todavía no termina esta pieza.';
        }

        return null;
    }

    /**
     * El taller dice lo que de verdad se gastó. $lineas: [{material_id?, descripcion?, unidad?, cantidad}].
     * Se puede volver a decir (corregir): se reemplaza lo anterior y se mueve solo la diferencia.
     */
    public static function confirmarConsumo(Produccion $p, array $lineas, Usuario $u): array
    {
        return DB::transaction(function () use ($p, $lineas, $u) {
            $p = Produccion::lockForUpdate()->with('ordenItem.producto', 'producto')->findOrFail($p->id);
            if ($motivo = self::porQueNoConfirmar($p)) abort(422, $motivo);

            $fichaId  = self::fichaDe($p);
            $planeado = collect(self::planeado($p, $fichaId));
            $porMat   = $planeado->filter(fn ($l) => $l['material_id'])->keyBy('material_id');
            $porTexto = $planeado->filter(fn ($l) => ! $l['material_id'])->keyBy(fn ($l) => mb_strtolower(trim($l['descripcion'])));

            $matIds = collect($lineas)->pluck('material_id')->filter()->map(fn ($v) => (int) $v)->unique()->values();
            $mats = $matIds->isNotEmpty()
                ? DB::table('materiales')->whereIn('id', $matIds)->get()->keyBy('id')
                : collect();

            $filas = [];
            foreach ($lineas as $l) {
                $cant = round((float) ($l['cantidad'] ?? 0), 4);
                $mid  = ! empty($l['material_id']) ? (int) $l['material_id'] : null;
                if ($mid) {
                    $m = $mats->get($mid);
                    abort_unless($m, 422, 'Uno de los materiales ya no existe.');
                    $existe = (bool) ($m->lleva_existencias ?? false);
                    $costo  = $existe && ($m->costo_promedio ?? null) !== null ? (float) $m->costo_promedio : (float) $m->precio_unitario;
                    $clave  = 'm' . $mid;
                    $receta = (float) ($porMat->get($mid)['cantidad'] ?? 0);
                    $filas[$clave] = [
                        'material_id' => $mid, 'descripcion' => mb_substr((string) $m->nombre, 0, 150), 'unidad' => $m->unidad,
                        'cantidad_receta' => $receta, 'cantidad' => round(($filas[$clave]['cantidad'] ?? 0) + $cant, 4),
                        'costo_unitario' => $costo, 'lleva_existencias' => $existe,
                    ];
                } else {
                    // Un renglón escrito a mano en la receta: vale lo que dice la receta.
                    $desc = trim((string) ($l['descripcion'] ?? ''));
                    $plan = $porTexto->get(mb_strtolower($desc));
                    abort_unless($plan, 422, 'Lo que no es de la receta se agrega escogiendo el material de Costos.');
                    $filas['t' . mb_strtolower($desc)] = [
                        'material_id' => null, 'descripcion' => mb_substr($desc, 0, 150), 'unidad' => $plan['unidad'],
                        'cantidad_receta' => (float) $plan['cantidad'], 'cantidad' => $cant,
                        'costo_unitario' => (float) $plan['precio_receta'], 'lleva_existencias' => false,
                    ];
                }
            }
            // Lo de la receta que no vino en la lista no se gastó (cantidad 0), y queda escrito así.
            foreach ($planeado as $pl) {
                $clave = $pl['material_id'] ? 'm' . $pl['material_id'] : 't' . mb_strtolower(trim($pl['descripcion']));
                if (isset($filas[$clave])) continue;
                $m = $pl['material_id'] ? DB::table('materiales')->where('id', $pl['material_id'])->first() : null;
                $existe = (bool) ($m->lleva_existencias ?? false);
                $filas[$clave] = [
                    'material_id' => $pl['material_id'], 'descripcion' => mb_substr($pl['descripcion'], 0, 150), 'unidad' => $pl['unidad'],
                    'cantidad_receta' => (float) $pl['cantidad'], 'cantidad' => 0,
                    'costo_unitario' => $m ? ($existe && $m->costo_promedio !== null ? (float) $m->costo_promedio : (float) $m->precio_unitario) : (float) $pl['precio_receta'],
                    'lleva_existencias' => $existe,
                ];
            }

            DB::table('produccion_consumos')->where('produccion_id', $p->id)->delete();
            $ahora = now();
            foreach ($filas as $f) {
                DB::table('produccion_consumos')->insert($f + ['produccion_id' => $p->id, 'created_at' => $ahora, 'updated_at' => $ahora]);
            }

            // Existencias: lo apartado pasa a ser lo real, o se mueve la diferencia.
            $real = [];
            foreach ($filas as $f) {
                if ($f['material_id'] && $f['lleva_existencias'] && $f['cantidad'] > 0) $real[$f['material_id']] = $f['cantidad'];
            }
            $antes = $p->costo_real !== null ? (float) $p->costo_real : null;
            $p->forceFill(['consumo_confirmado_at' => $ahora, 'consumo_confirmado_por' => $u->id])->save();
            ConsumoMateriales::ajustarAlConsumoReal($p, $real, $fichaId, self::referencia($p) . ' · ' . ($p->productoNombre() ?? 'Pieza'));

            $costos = self::costear($p, $filas, $fichaId);
            $p->forceFill($costos)->save();

            self::avisarSiSalioCaro($p, $antes);

            return $costos;
        });
    }

    /** Materiales reales + mano de obra de la receta + indirectos (mismo % de Tarifas). */
    private static function costear(Produccion $p, array $filas, ?int $fichaId): array
    {
        $materiales = round(array_sum(array_map(fn ($f) => (float) $f['cantidad'] * (float) $f['costo_unitario'], $filas)), 2);
        $est  = self::estimado($p, $fichaId);
        $mo   = $est['mano_obra'];
        $ind  = Esquema::tabla('configuracion') ? AjustesCostos::extras($materiales, $mo, 0.0)['indirectos'] : 0.0;

        return [
            'costo_ficha_id'        => $fichaId,
            'costo_estimado'        => $est['total'],
            'costo_materiales_real' => $materiales,
            'costo_mano_obra'       => $mo,
            'costo_indirectos'      => $ind,
            'costo_real'            => round($materiales + $mo + $ind, 2),
        ];
    }

    public static function variacionPct(?float $estimado, ?float $real): ?float
    {
        if (! $estimado || $estimado <= 0 || $real === null) return null;

        return round(($real / $estimado - 1) * 100, 1);
    }

    /** Aviso si salió más caro que el estimado por encima del %; solo la vez que cruza la raya. */
    private static function avisarSiSalioCaro(Produccion $p, ?float $antes): void
    {
        $pct = self::alertaPct();
        $est = $p->costo_estimado !== null ? (float) $p->costo_estimado : null;
        if (! $est || $est <= 0) return;
        $raya = $est * (1 + $pct / 100);
        if ((float) $p->costo_real <= $raya + 0.005) return;
        if ($antes !== null && $antes > $raya + 0.005) return;   // ya se había avisado

        $var    = self::variacionPct($est, (float) $p->costo_real);
        $nombre = $p->productoNombre() ?? 'Una pieza';
        $titulo = self::referencia($p) . ' salió ' . str_replace('.', ',', (string) $var) . ' % más cara';
        $texto  = "{$nombre}: costó $" . number_format((float) $p->costo_real, 0, ',', '.')
            . ' y se estimaba en $' . number_format($est, 0, ',', '.') . '.';
        $datos  = ['produccion_id' => $p->id, 'orden_produccion' => true];

        // A todos los supervisores (null) y, aparte, a quien maneja Costos sin ser supervisor.
        NotificacionService::crear('costo_real_alto', $titulo, $texto, $datos, null);
        if (Esquema::columna('usuarios', 'acceso_costos')) {
            Usuario::where('activo', true)->where('acceso_costos', true)->where('rol', '!=', 'supervisor')->pluck('id')
                ->each(fn ($id) => NotificacionService::crear('costo_real_alto', $titulo, $texto, $datos, (int) $id));
        }
    }

    // ── El documento ─────────────────────────────────────────────────────

    /** La OP completa para la pantalla y el PDF. Las cifras de plata solo si $conCostos. */
    public static function documento(Produccion $p, bool $conCostos): array
    {
        $p->loadMissing(['ordenItem.producto', 'ordenItem.orden.cliente', 'ordenItem.orden.vendedor', 'producto', 'creador', 'pasos.participantes.usuario', 'pasos.completadoPor']);
        $item  = $p->ordenItem;
        $orden = $item?->orden;
        $fichaId  = $p->costo_ficha_id ?? self::fichaDe($p);
        $planeado = self::planeado($p, $fichaId);
        $consumo  = Esquema::tabla('produccion_consumos')
            ? DB::table('produccion_consumos')->where('produccion_id', $p->id)->orderBy('id')->get() : collect();
        $confirmado = Esquema::columna('produccion', 'consumo_confirmado_at') && $p->consumo_confirmado_at;
        $quien = $confirmado && $p->consumo_confirmado_por ? Usuario::where('id', $p->consumo_confirmado_por)->value('nombre') : null;
        $ficha = $fichaId ? DB::table('fichas_tecnicas')->where('id', $fichaId)->first(['id', 'nombre']) : null;

        $pasos = $p->pasos->sortBy('orden')->values()->map(fn (ProduccionPaso $s) => [
            'nombre'       => ProduccionPaso::labelProceso($s->tipo_proceso),
            'estado'       => $s->estado,
            'completado'   => $s->completado_at ? (string) $s->completado_at : null,
            'quien'        => method_exists($s, 'nombresParticipantes') && $s->nombresParticipantes()
                ? implode(', ', $s->nombresParticipantes())
                : $s->completadoPor?->nombre,
        ])->all();

        $doc = [
            'id'              => $p->id,
            'referencia'      => self::referencia($p),
            'estado'          => $p->estado,
            'producto'        => $p->productoNombre() ?? 'Pieza',
            'detalle'         => $item?->variante_detalle ?? $p->variante_detalle,
            'cantidad'        => self::cantidad($p),
            'para'            => $orden ? 'Orden ' . $orden->referencia : 'Reserva de Fábrica',
            'orden_id'        => $orden?->id,
            'cliente'         => $orden?->cliente?->nombre,
            'responsable'     => $orden ? $orden->vendedor?->nombre : $p->creador?->nombre,
            'fecha_inicio'    => $p->fecha_inicio?->toDateString(),
            'fecha_compromiso'=> $p->fecha_compromiso?->toDateString(),
            'fecha_real'      => $p->fecha_real?->toDateString(),
            'especificaciones'=> $item?->specs_personalizacion ?: ($p->specs ?: null),
            'receta'          => $ficha ? ['id' => (int) $ficha->id, 'nombre' => $ficha->nombre] : null,
            'pasos'           => $pasos,
            'planeado'        => array_map(fn ($l) => array_diff_key($l, $conCostos ? [] : ['precio_receta' => 1]), $planeado),
            'consumo'         => $consumo->map(fn ($c) => [
                'material_id'       => $c->material_id ? (int) $c->material_id : null,
                'descripcion'       => $c->descripcion,
                'unidad'            => $c->unidad,
                'cantidad_receta'   => (float) $c->cantidad_receta,
                'cantidad'          => (float) $c->cantidad,
                'lleva_existencias' => (bool) $c->lleva_existencias,
            ] + ($conCostos ? ['costo_unitario' => (float) $c->costo_unitario, 'subtotal' => round((float) $c->cantidad * (float) $c->costo_unitario, 2)] : []))->all(),
            'consumo_confirmado'     => (bool) $confirmado,
            'consumo_confirmado_en'  => $confirmado ? $p->consumo_confirmado_at->toIso8601String() : null,
            'consumo_confirmado_por' => $quien,
            'puede_confirmar'        => self::porQueNoConfirmar($p) === null,
            'por_que_no'             => self::porQueNoConfirmar($p),
            'automatico'             => ConsumoMateriales::activo(),
        ];

        if ($conCostos) {
            $est = $confirmado ? ['total' => $p->costo_estimado !== null ? (float) $p->costo_estimado : null] : self::estimado($p, $fichaId);
            $doc['costos'] = [
                'estimado'       => $est['total'],
                'real'           => $confirmado && $p->costo_real !== null ? (float) $p->costo_real : null,
                'materiales'     => $confirmado ? (float) $p->costo_materiales_real : null,
                'mano_obra'      => $confirmado ? (float) $p->costo_mano_obra : null,
                'indirectos'     => $confirmado ? (float) $p->costo_indirectos : null,
                'variacion_pct'  => $confirmado ? self::variacionPct($est['total'], (float) $p->costo_real) : null,
                'alerta_pct'     => self::alertaPct(),
            ];
        }

        return $doc;
    }

    // ── Informe: costo real contra estimado ──────────────────────────────

    /** Las OP con consumo confirmado en el rango, y el resumen por producto. */
    public static function informe(string $desde, string $hasta): array
    {
        $ops = Produccion::query()
            ->with(['ordenItem.producto', 'ordenItem.orden', 'producto'])
            ->whereNotNull('consumo_confirmado_at')
            ->whereBetween('consumo_confirmado_at', [$desde . ' 00:00:00', $hasta . ' 23:59:59'])
            ->orderByDesc('consumo_confirmado_at')->limit(500)->get();

        $filas = $ops->map(function (Produccion $p) {
            $est = $p->costo_estimado !== null ? (float) $p->costo_estimado : null;
            $real = (float) $p->costo_real;

            return [
                'id'            => $p->id,
                'referencia'    => self::referencia($p),
                'producto_id'   => $p->ordenItem?->producto_id ?? $p->producto_id,
                'producto'      => $p->productoNombre() ?? 'Pieza',
                'detalle'       => $p->ordenItem?->variante_detalle ?? $p->variante_detalle,
                'cantidad'      => self::cantidad($p),
                'para'          => $p->ordenItem?->orden ? 'Orden ' . $p->ordenItem->orden->referencia : 'Reserva',
                'fecha'         => $p->consumo_confirmado_at?->toDateString(),
                'estimado'      => $est,
                'real'          => $real,
                'materiales'    => (float) $p->costo_materiales_real,
                'mano_obra'     => (float) $p->costo_mano_obra,
                'variacion_pct' => self::variacionPct($est, $real),
            ];
        });

        $porProducto = $filas->groupBy(fn ($f) => $f['producto_id'] ?: $f['producto'])->map(function ($g) {
            $conEst = $g->filter(fn ($f) => $f['estimado']);
            $est  = $conEst->sum('estimado');
            $real = $conEst->sum('real');

            return [
                'producto'      => $g->first()['producto'],
                'piezas'        => $g->count(),
                'unidades'      => $g->sum('cantidad'),
                'estimado'      => round($est, 2),
                'real'          => round($g->sum('real'), 2),
                'variacion_pct' => self::variacionPct($est ?: null, $real),
            ];
        })->sortByDesc(fn ($r) => $r['variacion_pct'] ?? -INF)->values();

        $conEst = $filas->filter(fn ($f) => $f['estimado']);

        return [
            'desde'        => $desde,
            'hasta'        => $hasta,
            'alerta_pct'   => self::alertaPct(),
            'total'        => [
                'piezas'        => $filas->count(),
                'estimado'      => round($conEst->sum('estimado'), 2),
                'real'          => round($conEst->sum('real'), 2),
                'variacion_pct' => self::variacionPct($conEst->sum('estimado') ?: null, $conEst->sum('real')),
                'sin_estimado'  => $filas->count() - $conEst->count(),
            ],
            'por_producto' => $porProducto->all(),
            'ordenes'      => $filas->values()->all(),
        ];
    }
}
