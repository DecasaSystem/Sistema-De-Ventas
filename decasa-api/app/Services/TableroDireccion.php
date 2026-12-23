<?php

namespace App\Services;

use App\Http\Controllers\ComisionController;
use App\Models\MetaTienda;
use App\Models\Orden;
use App\Models\Usuario;
use App\Support\Esquema;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * El Tablero de Reportes: los números del negocio en una pantalla.
 *
 * Nació como los números del Inicio (auditoría ERP §4.16, 2026-12-22). El
 * usuario pidió el 2026-12-23 sacarlos del Inicio ("eso va en reportes") y
 * separarlos por rol: lo de la tienda y lo general va aquí, solo para quien ve
 * Reportes; lo de cada vendedor va en sus estadísticas (pendientesDe), y el
 * vendedor ya no ve el total de su tienda.
 *
 * Solo LEE, y cada número sale de la definición que ya usa su módulo, para
 * que el Tablero nunca diga una cosa y la pantalla otra:
 *  - vendido: como Estadísticas (sin cotizaciones, borradores ni canceladas;
 *    sin el flete, que no es venta: `Orden::sqlValorSinEnvio`);
 *  - cobrado: como Reportes → Ventas (por fecha del pago; las canceladas
 *    cuentan: el anticipo entró y la devolución salió, ESTADOS_FUERA_DE_LO_COBRADO);
 *  - por cobrar: `Cartera::de`, con la misma visibilidad de Reportes → Cartera;
 *  - atrasadas: `Orden::atrasadas` + `visiblesPara`, la regla de la lista de Órdenes;
 *  - meta: `ComisionController::avanceDeMetas` (lo que tiene el 50 % pagado),
 *    la misma cifra de Bonificaciones, Reportes y Estadísticas;
 *  - cotizaciones por vencer: la regla del aviso diario (`AvisarCotizacionesPorVencer`).
 *
 * Cada tarjeta lleva `ayuda`: cómo se calcula, en palabras (el diccionario de
 * indicadores de la Fase 4). Si cambia una cuenta, cambia su ayuda.
 */
class TableroDireccion
{
    private const TZ = 'America/Bogota';

    /** Días hacia adelante para "por vencer" y "para entregar pronto". */
    private const DIAS_PRONTO = 3;

    private string $hoy;

    public function __construct(private Usuario $usuario)
    {
        $this->hoy = CarbonImmutable::now(self::TZ)->toDateString();
    }

    /** GET /reportes/tablero: todo, para quien ve Reportes (la ruta lo frena). */
    public function tablero(): array
    {
        $secciones = [
            $this->seccion('negocio', 'El negocio', $this->negocio()),
            $this->seccion('metas', 'Metas del mes', $this->metas(null)),
            $this->seccion('embudo', 'Cotizaciones y clientes', $this->embudo()),
            $this->seccion('taller', 'Taller', $this->taller()),
            $this->seccion('despacho', 'Entregas', $this->despacho()),
            $this->seccion('inventario', 'Inventario y garantías', $this->inventario()),
        ];

        return [
            'hoy'       => $this->hoy,
            'secciones' => array_values(array_filter($secciones, fn ($s) => $s['tarjetas'] !== [])),
        ];
    }

    /**
     * Lo pendiente de UNA persona, para sus estadísticas: sus cotizaciones por
     * vencer, sus órdenes atrasadas y lo suyo para entregar esta semana. Solo lo
     * que vendió o le compartieron, nunca lo de la tienda.
     */
    public function pendientesDe(Usuario $quien): array
    {
        $suyas = fn ($q) => $q->where(fn ($w) => $w->where('vendedor_id', $quien->id)->orWhere('covendedor_id', $quien->id));
        $techo = CarbonImmutable::parse($this->hoy, self::TZ)->addDays(self::DIAS_PRONTO)->toDateString();

        $sinCotizaciones = ! Esquema::columna('ordenes', 'cotizacion_valida_hasta');
        $sinEntregas     = ! Esquema::columna('orden_items', 'cantidad_entregada') || ! Esquema::columna('orden_items', 'fecha_entrega_prom');
        if ($sinCotizaciones || $sinEntregas) {
            // Esquemas de prueba hechos a mano: sin esas columnas no hay qué contar.
            return ['cotizaciones_por_vencer' => 0, 'cotizaciones_vencidas' => 0, 'atrasadas' => 0, 'entregas_semana' => 0];
        }

        $porVencer = Orden::query()->where('estado', 'cotizacion')
            ->where('vendedor_id', $quien->id)
            ->whereIn('cotizacion_estado', ['abierta', 'enviada'])
            ->whereNotNull('cotizacion_valida_hasta')
            ->whereDate('cotizacion_valida_hasta', '>=', $this->hoy)
            ->whereDate('cotizacion_valida_hasta', '<=', $techo)
            ->count();
        $vencidas = Orden::query()->where('estado', 'cotizacion')
            ->where('vendedor_id', $quien->id)
            ->whereIn('cotizacion_estado', ['abierta', 'enviada'])
            ->whereNotNull('cotizacion_valida_hasta')
            ->whereDate('cotizacion_valida_hasta', '<', $this->hoy)
            ->count();
        $atrasadas = Orden::query()->atrasadas()->tap($suyas)->count();
        $semana = Orden::query()->tap($suyas)
            ->whereNotIn('estado', array_merge(Orden::ESTADOS_FUERA_DE_REPORTES, ['entregado']))
            ->whereHas('items', fn ($q) => $q->porEntregar()
                ->whereDate('fecha_entrega_prom', '>=', $this->hoy)
                ->whereDate('fecha_entrega_prom', '<=', CarbonImmutable::parse($this->hoy, self::TZ)->addDays(7)->toDateString()))
            ->count();

        return [
            'cotizaciones_por_vencer' => $porVencer,
            'cotizaciones_vencidas'   => $vencidas,
            'atrasadas'               => $atrasadas,
            'entregas_semana'         => $semana,
        ];
    }

    // ── Resumen por correo ───────────────────────────────────────────────────

    /** Quién recibe el resumen por correo (ids de usuarios), en `configuracion`. */
    public const CLAVE_CORREO = 'reporte_correo_destinatarios';

    public static function destinatarios(): array
    {
        if (! Esquema::tabla('configuracion')) return [];
        $v = DB::table('configuracion')->where('clave', self::CLAVE_CORREO)->value('valor');
        $ids = $v ? json_decode($v, true) : [];

        return is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : [];
    }

    public static function definirDestinatarios(array $ids): void
    {
        DB::table('configuracion')->updateOrInsert(
            ['clave' => self::CLAVE_CORREO],
            ['valor' => json_encode(array_values(array_unique(array_map('intval', $ids))))],
        );
        \App\Support\Configuracion::olvidar();
    }

    /**
     * Lo que lleva el correo: lo vendido y cobrado en el periodo que cerró
     * (semana de lunes a domingo, o el mes), contra el periodo anterior, y el
     * Tablero de hoy.
     */
    public function paraCorreo(string $tipo): array
    {
        $hoy = CarbonImmutable::parse($this->hoy, self::TZ);
        if ($tipo === 'mes') {
            $desde = $hoy->subMonthNoOverflow()->startOfMonth(); $hasta = $desde->endOfMonth();
            $antDesde = $desde->subMonthNoOverflow()->startOfMonth(); $antHasta = $antDesde->endOfMonth();
            $titulo = 'Cómo cerró ' . self::MESES[$desde->month - 1] . ' de ' . $desde->year;
            $nombre = 'El mes';
        } else {
            $desde = $hoy->startOfWeek()->subWeek(); $hasta = $desde->addDays(6);
            $antDesde = $desde->subWeek(); $antHasta = $antDesde->addDays(6);
            $titulo = 'Resumen de la semana';
            $nombre = 'La semana';
        }
        [$d, $h, $ad, $ah] = [$desde->toDateString(), $hasta->toDateString(), $antDesde->toDateString(), $antHasta->toDateString()];
        $vendido = $this->vendido($d, $h); $vendidoAnt = $this->vendido($ad, $ah);
        $cobrado = $this->cobrado($d, $h); $cobradoAnt = $this->cobrado($ad, $ah);
        $comparar = fn (float $a, float $b) => $b > 0
            ? (($a >= $b ? '+' : '') . number_format(($a - $b) / $b * 100, 1, ',', '.') . ' % contra el periodo anterior (' . $this->pesos($b) . ')')
            : 'Periodo anterior: ' . $this->pesos($b);

        return [
            'titulo'         => $titulo,
            'rango'          => self::fechaCorta($desde) . ' al ' . self::fechaCorta($hasta),
            'nombre_periodo' => $nombre,
            'periodo'        => [
                ['titulo' => 'Vendido', 'valor' => $vendido['valor'], 'detalle' => "{$vendido['ordenes']} órdenes · " . $comparar($vendido['valor'], $vendidoAnt['valor'])],
                ['titulo' => 'Cobrado', 'valor' => $cobrado, 'detalle' => $comparar($cobrado, $cobradoAnt)],
            ],
            'secciones'      => $this->tablero()['secciones'],
        ];
    }

    private const MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    private static function fechaCorta(CarbonImmutable $f): string
    {
        return $f->day . ' de ' . self::MESES[$f->month - 1];
    }

    // ── Secciones ────────────────────────────────────────────────────────────

    private function negocio(): array
    {
        [$mesDesde, $mesHasta] = [CarbonImmutable::now(self::TZ)->startOfMonth()->toDateString(), $this->hoy];
        $vendidoMes = $this->vendido($mesDesde, $mesHasta);
        $vendidoHoy = $this->vendido($this->hoy, $this->hoy);
        $cobradoMes = $this->cobrado($mesDesde, $mesHasta);
        $cobradoHoy = $this->cobrado($this->hoy, $this->hoy);
        $cartera    = $this->porCobrar(null);
        $atrasadas  = Orden::query()->atrasadas()->visiblesPara($this->usuario)->count();

        return [
            $this->tarjeta('vendido', 'Vendido este mes', $vendidoMes['valor'], 'pesos',
                "Hoy {$this->pesos($vendidoHoy['valor'])} · {$vendidoMes['ordenes']} " . ($vendidoMes['ordenes'] === 1 ? 'orden' : 'órdenes'),
                'normal', ['name' => 'reportes']),
            $this->tarjeta('cobrado', 'Cobrado este mes', $cobradoMes, 'pesos',
                "Hoy {$this->pesos($cobradoHoy)}", 'normal', ['name' => 'reportes']),
            $this->tarjeta('por_cobrar', 'Por cobrar', $cartera['saldo'], 'pesos',
                "{$cartera['ordenes']} " . ($cartera['ordenes'] === 1 ? 'orden debe' : 'órdenes deben'),
                'normal', ['name' => 'reportes']),
            $this->tarjeta('atrasadas', 'Órdenes atrasadas', $atrasadas, 'numero',
                $atrasadas ? 'Les falta algo y ya pasó la fecha' : 'Nada atrasado',
                $atrasadas ? 'peligro' : 'bien', ['name' => 'ordenes', 'query' => ['retrasadas' => 1]]),
        ];
    }

    /** Las metas del mes: de todas las tiendas ($tiendaId null) o de una. */
    private function metas(?int $tiendaId): array
    {
        if (! Esquema::tabla('metas_tienda')) return [];
        $mes    = CarbonImmutable::now(self::TZ)->format('Y-m');
        $metas  = MetaTienda::vigentesEn($mes);
        if ($tiendaId !== null) $metas = array_intersect_key($metas, [$tiendaId => true]);
        $metas  = array_filter($metas, fn ($m) => (float) $m->meta > 0);
        if (! $metas) return [];

        $avance  = $this->avanceDeMetas();
        $nombres = DB::table('tiendas')->whereIn('id', array_keys($metas))->pluck('nombre', 'id');

        $out = [];
        foreach ($metas as $id => $m) {
            $meta    = (float) $m->meta;
            $cuenta  = (float) ($avance["{$id}_{$mes}"]['cuenta'] ?? 0);
            $vendido = (float) ($avance["{$id}_{$mes}"]['vendido'] ?? 0);
            $pct     = min(100, round($cuenta / $meta * 100, 1));
            $sinMitad = max(0, $vendido - $cuenta);
            $out[] = $this->tarjeta("meta_{$id}", (string) ($nombres[$id] ?? 'Tienda'), $cuenta, 'pesos',
                $cuenta >= $meta
                    ? '¡Meta cumplida!'
                    : 'Faltan ' . $this->pesos($meta - $cuenta) . ' de ' . $this->pesos($meta)
                        . ($sinMitad > 0 ? ' · ' . $this->pesos($sinMitad) . ' sin la mitad pagada' : ''),
                $cuenta >= $meta ? 'bien' : 'normal', null, $pct);
        }

        return $out;
    }

    private function taller(): array
    {
        if (! Esquema::tabla('produccion')) return [];
        $enTaller = CargaDeTrabajo::ESTADOS_PIEZA_EN_TALLER;
        $piezas = DB::table('produccion')->whereIn('estado', $enTaller)
            ->selectRaw("
                SUM(CASE WHEN estado = 'retrasado' OR (fecha_compromiso IS NOT NULL AND fecha_compromiso < ?) THEN 1 ELSE 0 END) AS atrasadas,
                SUM(CASE WHEN estado = 'pendiente' THEN 1 ELSE 0 END) AS sin_arrancar,
                SUM(CASE WHEN fecha_compromiso >= ? AND fecha_compromiso <= ? THEN 1 ELSE 0 END) AS pronto,
                COUNT(*) AS total
            ", [$this->hoy, $this->hoy, CarbonImmutable::parse($this->hoy, self::TZ)->addDays(self::DIAS_PRONTO)->toDateString()])
            ->first();

        $out = [
            $this->tarjeta('piezas_atrasadas', 'Piezas atrasadas', (int) $piezas->atrasadas, 'numero',
                'De ' . (int) $piezas->total . ' en el taller', (int) $piezas->atrasadas ? 'peligro' : 'bien',
                ['name' => 'produccion', 'query' => ['estado' => 'retrasado']]),
            $this->tarjeta('sin_arrancar', 'Sin arrancar', (int) $piezas->sin_arrancar, 'numero',
                ((int) $piezas->pronto === 1 ? '1 se prometió' : (int) $piezas->pronto . ' se prometieron') . ' para los próximos ' . self::DIAS_PRONTO . ' días', 'normal',
                ['name' => 'produccion', 'query' => ['estado' => 'pendiente']]),
        ];

        // Cuello de botella: el paso donde más piezas están paradas ahora (el
        // paso en proceso es el actual, como en Carga de trabajo).
        if (Esquema::tabla('produccion_pasos')) {
            $paso = DB::table('produccion_pasos as pp')
                ->join('produccion as p', 'p.id', '=', 'pp.produccion_id')
                ->whereIn('p.estado', $enTaller)
                ->where('pp.estado', 'en_proceso')
                ->selectRaw('pp.tipo_proceso, COUNT(*) AS piezas')
                ->groupBy('pp.tipo_proceso')
                ->orderByDesc('piezas')
                ->first();
            if ($paso) {
                $nombre = Esquema::tabla('tipos_proceso')
                    ? (DB::table('tipos_proceso')->where('clave', $paso->tipo_proceso)->value('nombre') ?? $paso->tipo_proceso)
                    : $paso->tipo_proceso;
                $out[] = $this->tarjeta('cuello', 'Paso más cargado', (int) $paso->piezas, 'numero',
                    "{$nombre}: piezas en ese paso ahora", 'normal', ['name' => 'carga-trabajo']);
            }
        }

        return $out;
    }

    private function despacho(): array
    {
        $listas = Orden::query()->where('estado', 'listo_entrega')
            ->when(Esquema::columna('ordenes', 'recoge_en_tienda'), fn ($q) => $q->where(fn ($w) => $w->whereNull('recoge_en_tienda')->orWhere('recoge_en_tienda', false)))
            ->count();
        $enCamino = Orden::query()->where('estado', 'en_camino')->count();

        $out = [
            $this->tarjeta('listas', 'Listas para entregar', $listas, 'numero',
                $enCamino ? ($enCamino === 1 ? '1 va en camino' : "{$enCamino} van en camino") : 'Esperando ruta', 'normal', ['name' => 'despacho']),
        ];
        if (Esquema::tabla('despachos')) {
            $rutas = DB::table('despachos')->whereDate('fecha_despacho', $this->hoy)->selectRaw("COUNT(*) AS total, SUM(CASE WHEN estado = 'completado' THEN 1 ELSE 0 END) AS hechas")->first();
            $out[] = $this->tarjeta('rutas_hoy', 'Rutas de hoy', (int) $rutas->total, 'numero',
                (int) $rutas->hechas . ((int) $rutas->hechas === 1 ? ' terminada' : ' terminadas'), 'normal', ['name' => 'despacho']);
        }
        if (Esquema::tabla('entrega_lineas')) {
            // Hora de Bogotá en PHP: la fecha de la entrega es la del día en Colombia.
            $desde = CarbonImmutable::parse($this->hoy, self::TZ)->subDays(30)->startOfDay()->utc()->toDateTimeString();
            $filas = DB::table('entrega_lineas as el')
                ->join('orden_items as i', 'i.id', '=', 'el.orden_item_id')
                ->where('el.resultado', 'entregado')
                ->where('el.created_at', '>=', $desde)
                ->whereNotNull('i.fecha_entrega_prom')
                ->get(['el.created_at', 'i.fecha_entrega_prom']);
            if ($filas->isNotEmpty()) {
                $bien = $filas->filter(fn ($f) => date('Y-m-d', strtotime($f->created_at . ' UTC') - 5 * 3600) <= substr((string) $f->fecha_entrega_prom, 0, 10))->count();
                $pct = round($bien / $filas->count() * 100, 1);
                $out[] = $this->tarjeta('a_tiempo', 'Entregado a tiempo', $pct, 'porcentaje',
                    "{$bien} de {$filas->count()} entregas de los últimos 30 días", $pct >= 90 ? 'bien' : ($pct >= 75 ? 'normal' : 'aviso'), null);
            }
        }
        if (Esquema::tabla('devoluciones')) {
            $dev = DB::table('devoluciones')->where('estado', 'pendiente')->count();
            $out[] = $this->tarjeta('devoluciones', 'Devoluciones sin decidir', $dev, 'numero',
                $dev ? 'Volvieron en el camión y esperan decisión' : 'Ninguna', $dev ? 'aviso' : 'bien', ['name' => 'produccion']);
        }

        return $out;
    }

    private function embudo(): array
    {
        $out = [];
        $mesDesde = CarbonImmutable::now(self::TZ)->startOfMonth()->toDateString();

        if (Esquema::columna('ordenes', 'cotizacion_estado')) {
            $c = DB::table('ordenes')->whereNotNull('cotizacion_estado')
                ->whereBetween('created_at', RangoFechas::utc($mesDesde, $this->hoy))
                ->selectRaw("COUNT(*) AS total,
                    SUM(CASE WHEN cotizacion_estado = 'convertida' THEN 1 ELSE 0 END) AS ganadas,
                    SUM(CASE WHEN cotizacion_estado = 'perdida' THEN 1 ELSE 0 END) AS perdidas,
                    SUM(CASE WHEN cotizacion_estado IN ('abierta','enviada') AND cotizacion_valida_hasta < ? THEN 1 ELSE 0 END) AS vencidas,
                    COALESCE(SUM(" . Orden::sqlValorSinEnvio('ordenes') . "), 0) AS valor", [$this->hoy])
                ->first();
            $total = (int) $c->total; $ganadas = (int) $c->ganadas; $perdidas = (int) $c->perdidas; $vencidas = (int) $c->vencidas;
            $abiertas = max(0, $total - $ganadas - $perdidas - $vencidas);
            $out[] = $this->tarjeta('cotizado', 'Cotizado este mes', (float) $c->valor, 'pesos',
                "{$total} " . ($total === 1 ? 'cotización' : 'cotizaciones') . " · {$ganadas} ganadas · {$perdidas} perdidas · {$abiertas} abiertas",
                'normal', ['name' => 'cotizaciones']);
            $decididas = $ganadas + $perdidas + $vencidas;
            if ($decididas > 0) {
                $tasa = round($ganadas / $decididas * 100, 1);
                $out[] = $this->tarjeta('cierre', 'Se cierran', $tasa, 'porcentaje',
                    "{$ganadas} de {$decididas} ya decididas" . ($vencidas ? " ({$vencidas} vencieron sin respuesta)" : ''),
                    $tasa >= 30 ? 'bien' : ($tasa >= 15 ? 'normal' : 'aviso'), null);
            }

            if (Esquema::columna('ordenes', 'motivo_perdida_lista')) {
                $desde90 = CarbonImmutable::parse($this->hoy, self::TZ)->subDays(90)->toDateString();
                $motivos = DB::table('ordenes')->where('cotizacion_estado', 'perdida')
                    ->whereBetween('updated_at', RangoFechas::utc($desde90, $this->hoy))
                    ->selectRaw("COALESCE(motivo_perdida_lista, 'Sin motivo') AS motivo, COUNT(*) AS n")
                    ->groupByRaw("COALESCE(motivo_perdida_lista, 'Sin motivo')")
                    ->orderByDesc('n')->get();
                if ($motivos->isNotEmpty()) {
                    $out[] = $this->tarjeta('motivos', 'Por qué se pierden', (int) $motivos->sum('n'), 'numero',
                        $motivos->take(3)->map(fn ($m) => "{$m->motivo}: {$m->n}")->implode(' · '), 'normal', null);
                }
            }
        }

        if (Esquema::columna('clientes', 'origen')) {
            $origenes = DB::table('clientes')->whereBetween('created_at', RangoFechas::utc($mesDesde, $this->hoy))
                ->selectRaw("COALESCE(origen, 'Sin dato') AS origen, COUNT(*) AS n")
                ->groupByRaw("COALESCE(origen, 'Sin dato')")->orderByDesc('n')->get();
            $n = (int) $origenes->sum('n');
            $out[] = $this->tarjeta('origen', 'Clientes nuevos', $n, 'numero',
                $n ? $origenes->take(3)->map(fn ($o) => "{$o->origen} {$o->n}")->implode(' · ') : 'Ninguno este mes', 'normal', null);
        }

        if (Esquema::columna('ordenes', 'conversacion_wa_id')) {
            $e = DB::table('ordenes')->whereNotNull('conversacion_wa_id')
                ->whereNotIn('estado', Orden::ESTADOS_FUERA_DE_REPORTES)
                ->whereBetween('created_at', RangoFechas::utc($mesDesde, $this->hoy))
                ->selectRaw('COUNT(*) AS n, COALESCE(SUM(' . Orden::sqlValorSinEnvio('ordenes') . '), 0) AS valor')->first();
            $out[] = $this->tarjeta('elena', 'Vendido desde Elena', (float) $e->valor, 'pesos',
                (int) $e->n === 1 ? '1 orden salió de un chat' : (int) $e->n . ' órdenes salieron de un chat', 'normal', null);
        }

        return $out;
    }

    private function inventario(): array
    {
        $out = [];
        $desde90 = CarbonImmutable::parse($this->hoy, self::TZ)->subDays(90)->toDateString();

        // Lo vendido por producto en 90 días: sirve para el ABC y para saber qué no se mueve.
        $porProducto = DB::table('orden_items as i')
            ->join('ordenes as o', 'o.id', '=', 'i.orden_id')
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->whereNotNull('i.producto_id')
            ->when(Esquema::columna('orden_items', 'devuelto_en'), fn ($q) => $q->whereNull('i.devuelto_en'))
            ->whereBetween('o.created_at', RangoFechas::utc($desde90, $this->hoy))
            ->selectRaw('i.producto_id, SUM(i.cantidad * i.precio_unitario) AS valor')
            ->groupBy('i.producto_id')->orderByDesc('valor')
            ->pluck('valor', 'producto_id');

        $total = (float) $porProducto->sum();
        if ($total > 0) {
            $acum = 0.0; $a = 0;
            foreach ($porProducto as $v) { $acum += (float) $v; $a++; if ($acum >= $total * 0.8) break; }
            $out[] = $this->tarjeta('abc', 'Lo que más se vende', $a, 'numero',
                "{$a} de {$porProducto->count()} productos hacen el 80 % de lo vendido (90 días)", 'normal', ['name' => 'reportes']);
        }

        if (Esquema::tabla('inventario') && Esquema::columna('inventario', 'cantidad_disponible')) {
            $conStock = DB::table('inventario as inv')
                ->join('productos as p', 'p.id', '=', 'inv.producto_id')
                ->when(Esquema::columna('productos', 'activo'), fn ($q) => $q->where('p.activo', true))
                ->when(Esquema::columna('tiendas', 'activa'), fn ($q) => $q->join('tiendas as t', 't.id', '=', 'inv.tienda_id')->where('t.activa', true))
                ->where('inv.cantidad_disponible', '>', 0)
                ->selectRaw('inv.producto_id, SUM(inv.cantidad_disponible) AS unidades')
                ->groupBy('inv.producto_id')->pluck('unidades', 'producto_id');

            if ($conStock->isNotEmpty()) {
                $desde180 = CarbonImmutable::parse($this->hoy, self::TZ)->subDays(180)->toDateString();
                $vendidos180 = DB::table('orden_items as i')->join('ordenes as o', 'o.id', '=', 'i.orden_id')
                    ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_REPORTES)
                    ->whereIn('i.producto_id', $conStock->keys())
                    ->whereBetween('o.created_at', RangoFechas::utc($desde180, $this->hoy))
                    ->distinct()->pluck('i.producto_id')->flip();
                $quietos = $conStock->keys()->reject(fn ($id) => isset($porProducto[$id]));
                $quietos180 = $quietos->reject(fn ($id) => isset($vendidos180[$id]));
                $unidades = (int) $quietos->sum(fn ($id) => $conStock[$id]);
                $out[] = $this->tarjeta('sin_movimiento', 'Sin venderse en 90 días', $quietos->count(), 'numero',
                    "{$unidades} unidades en tienda · {$quietos180->count()} llevan 180 días", $quietos->count() ? 'aviso' : 'bien',
                    ['name' => 'inventario']);
            }
        }

        if (Esquema::tabla('garantias') && Esquema::columna('garantias', 'fecha_reporte')) {
            $g = DB::table('garantias as g')
                ->leftJoin('orden_items as i', 'i.id', '=', 'g.orden_item_id')
                ->leftJoin('productos as p', 'p.id', '=', 'i.producto_id')
                ->whereDate('g.fecha_reporte', '>=', $desde90)
                ->selectRaw("COALESCE(p.nombre, 'Otro') AS producto, COUNT(*) AS n")
                ->groupByRaw("COALESCE(p.nombre, 'Otro')")->orderByDesc('n')->get();
            $n = (int) $g->sum('n');
            $out[] = $this->tarjeta('garantias', 'Garantías (90 días)', $n, 'numero',
                $n ? 'La que más: ' . $g->first()->producto . " ({$g->first()->n})" : 'Ninguna', $n ? 'normal' : 'bien', null);
        }

        return $out;
    }

    // ── Cuentas ──────────────────────────────────────────────────────────────

    /** Lo vendido entre dos días de Bogotá, como Estadísticas. */
    private function vendido(string $desde, string $hasta): array
    {
        $fila = DB::table('ordenes')
            ->whereNotIn('estado', Orden::ESTADOS_FUERA_DE_REPORTES)
            ->whereBetween('created_at', RangoFechas::utc($desde, $hasta))
            ->selectRaw('COUNT(*) AS ordenes, COALESCE(SUM(' . Orden::sqlValorSinEnvio('ordenes') . '), 0) AS valor')
            ->first();

        return ['ordenes' => (int) $fila->ordenes, 'valor' => (float) $fila->valor];
    }

    /** Lo cobrado por fecha del pago, como Reportes → Ventas. */
    private function cobrado(string $desde, string $hasta): float
    {
        return (float) DB::table('pagos as p')
            ->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->whereBetween('p.created_at', RangoFechas::utc($desde, $hasta))
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_LO_COBRADO)
            ->sum('p.monto');
    }

    /** Lo que deben las órdenes que ve esa persona (Cartera). Null = la empresa (quien ve Reportes). */
    private function porCobrar(?Usuario $quien): array
    {
        $filas = Cartera::de($quien ?? $this->usuario);
        return [
            'ordenes' => $filas->count(),
            'saldo'   => (float) $filas->sum('saldo_pendiente'),
        ];
    }

    /**
     * El avance de las metas pide la cuenta de Bonificaciones (pesada): es el
     * mismo para todos, así que se guarda 5 minutos. Una meta que se cumple
     * se ve en el Inicio a más tardar 5 minutos después.
     */
    private function avanceDeMetas(): array
    {
        return Cache::remember('inicio:avance-metas:' . CarbonImmutable::now(self::TZ)->format('Y-m'), 300,
            fn () => ComisionController::avanceDeMetas());
    }

    // ── Forma ────────────────────────────────────────────────────────────────

    private function seccion(string $clave, string $titulo, array $tarjetas): array
    {
        return ['clave' => $clave, 'titulo' => $titulo, 'tarjetas' => $tarjetas];
    }

    /**
     * tono: normal | bien | aviso | peligro. formato: pesos | numero | porcentaje.
     * `pct`: barra de avance (metas). La ayuda sale del diccionario (AYUDA).
     */
    private function tarjeta(string $clave, string $titulo, float|int $valor, string $formato, string $detalle, string $tono, ?array $ir, ?float $pct = null): array
    {
        $ayuda = self::AYUDA[str_starts_with($clave, 'meta_') ? 'meta' : $clave] ?? null;

        return compact('clave', 'titulo', 'valor', 'formato', 'detalle', 'tono', 'ir', 'ayuda') + ($pct !== null ? ['pct' => $pct] : []);
    }

    /** El diccionario de indicadores: cómo se calcula cada número, en palabras. */
    public const AYUDA = [
        'vendido'         => 'Valor de las órdenes hechas en el mes, sin cotizaciones, borradores ni canceladas, y sin el flete. Es la misma cuenta de Estadísticas.',
        'cobrado'         => 'Pagos que entraron en el mes, por la fecha del pago. Cuentan también los anticipos de órdenes que después se cancelaron (y las devoluciones restan). Igual que Reportes → Ventas.',
        'por_cobrar'      => 'Lo que deben hoy todas las órdenes vivas, de cualquier mes. Igual que Reportes → Cartera.',
        'atrasadas'       => 'Órdenes con algo que el cliente todavía no tiene y cuya fecha prometida ya pasó. Lo ya entregado no cuenta.',
        'meta'            => 'Lo que cuenta para la meta: solo las ventas cuyo cliente ya pagó la mitad. Lo vendido sin la mitad sale aparte. Es la cifra de Bonificaciones.',
        'cotizado'        => 'Cotizaciones hechas este mes y qué pasó con cada una: ganadas (pasaron a orden), perdidas (alguien dijo por qué) y abiertas.',
        'cierre'          => 'De las cotizaciones del mes que ya se decidieron (ganadas, perdidas o vencidas sin respuesta), cuántas se ganaron.',
        'motivos'         => 'Por qué se perdieron las cotizaciones de los últimos 90 días, según lo que escogió el vendedor. La lista se cambia en Gestión → Ajustes.',
        'origen'          => 'Clientes nuevos del mes y cómo nos conocieron. Se pregunta al crear el cliente; los de antes quedan sin dato.',
        'elena'           => 'Ventas del mes que salieron de una conversación de Elena (WhatsApp o Instagram): se marcan al abrir Nueva orden desde la tarjeta de Redes.',
        'piezas_atrasadas'=> 'Piezas en el taller marcadas retrasadas o con la fecha de compromiso vencida.',
        'sin_arrancar'    => 'Piezas en el taller que todavía no empiezan ningún paso.',
        'cuello'          => 'El paso del taller donde hay más piezas trabajándose ahora mismo. Es donde se forma la fila.',
        'listas'          => 'Órdenes listas para entregar que esperan ruta (sin las que el cliente recoge en la tienda).',
        'rutas_hoy'       => 'Rutas de despacho programadas para hoy y cuántas ya terminaron.',
        'devoluciones'    => 'Productos que volvieron en el camión y todavía nadie decide qué pasa con ellos.',
        'a_tiempo'        => 'De lo entregado en los últimos 30 días, cuánto llegó el día prometido o antes. Lo que no tenía fecha prometida no cuenta.',
        'garantias'       => 'Garantías reportadas en los últimos 90 días y el producto que más tuvo.',
        'sin_movimiento'  => 'Productos con unidades en tiendas abiertas que no se han vendido en 90 días. Dinero quieto en inventario.',
        'abc'             => 'Cuántos productos hacen el 80 % de lo vendido en los últimos 90 días (los "A"). Son los que nunca deberían faltar.',
    ];

    private function pesos(float $v): string
    {
        return '$' . number_format(round($v), 0, ',', '.');
    }
}
