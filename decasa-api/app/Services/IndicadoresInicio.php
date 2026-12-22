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
 * Los números del Inicio, según lo que hace cada persona (auditoría ERP §4.16,
 * 2026-12-22). Antes el Inicio era solo accesos.
 *
 * Solo LEE, y cada número sale de la definición que ya usa su módulo, para
 * que el Inicio nunca diga una cosa y la pantalla otra:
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
 * Qué ve cada uno, por permisos y no por rol (Permisos y ModulosDeVenta):
 *  - "El negocio" y las metas de todas las tiendas: quien ve Reportes.
 *  - "Lo tuyo": quien vende (Nueva orden o Cotizaciones). Si además ve Reportes,
 *    solo lo personal (sus cotizaciones), para no repetir.
 *  - "Taller": quien ve Producción.
 *  - "Despacho": quien tiene Despacho.
 * La plata de la empresa la ve solo quien ve Reportes; el vendedor ve la de su
 * tienda (la misma que ya le muestran Estadísticas y Cartera).
 */
class IndicadoresInicio
{
    private const TZ = 'America/Bogota';

    /** Días hacia adelante para "por vencer" y "para entregar pronto". */
    private const DIAS_PRONTO = 3;

    private string $hoy;

    public function __construct(private Usuario $usuario)
    {
        $this->hoy = CarbonImmutable::now(self::TZ)->toDateString();
    }

    public function calcular(): array
    {
        $u = $this->usuario;
        $veReportes = $u->puede('reportes.ver');
        $vende      = $u->tienePermiso('acceso_nueva_orden') || $u->tienePermiso('acceso_cotizaciones');

        $secciones = [];
        if ($veReportes) {
            $secciones[] = $this->seccion('negocio', 'El negocio', $this->negocio());
            $secciones[] = $this->seccion('metas', 'Metas del mes', $this->metas(null));
        }
        if ($vende) {
            $secciones[] = $this->seccion('mio', $veReportes ? 'Lo tuyo' : 'Tu tienda y lo tuyo', $this->loTuyo(! $veReportes));
        }
        if ($u->puede('produccion.ver')) {
            $secciones[] = $this->seccion('taller', 'Taller', $this->taller());
        }
        if ($u->tienePermiso('acceso_despacho')) {
            $secciones[] = $this->seccion('despacho', 'Despacho', $this->despacho());
        }

        return [
            'hoy'       => $this->hoy,
            'secciones' => array_values(array_filter($secciones, fn ($s) => $s['tarjetas'] !== [])),
        ];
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

    /**
     * Lo de quien vende. $conTienda: además lo de su tienda (meta, atrasadas
     * y lo que deben), para quien no ve Reportes.
     */
    private function loTuyo(bool $conTienda): array
    {
        $out = [];
        if ($conTienda && $this->usuario->tienda_default_id) {
            $out = $this->metas((int) $this->usuario->tienda_default_id);
        }

        if ($this->usuario->tienePermiso('acceso_cotizaciones')) {
            $techo = CarbonImmutable::parse($this->hoy, self::TZ)->addDays(self::DIAS_PRONTO)->toDateString();
            $porVencer = Orden::query()->where('estado', 'cotizacion')
                ->where('vendedor_id', $this->usuario->id)     // la cotización es de quien la hizo (el aviso diario igual)
                ->whereIn('cotizacion_estado', ['abierta', 'enviada'])
                ->whereNotNull('cotizacion_valida_hasta')
                ->whereDate('cotizacion_valida_hasta', '>=', $this->hoy)
                ->whereDate('cotizacion_valida_hasta', '<=', $techo)
                ->count();
            $out[] = $this->tarjeta('cotizaciones', 'Tus cotizaciones por vencer', $porVencer, 'numero',
                $porVencer ? 'Vencen en los próximos ' . self::DIAS_PRONTO . ' días: llama al cliente' : 'Ninguna vence pronto',
                $porVencer ? 'aviso' : 'bien', ['name' => 'cotizaciones']);
        }

        if ($conTienda) {
            $atrasadas = Orden::query()->atrasadas()->visiblesPara($this->usuario)->count();
            $out[] = $this->tarjeta('atrasadas', 'Órdenes atrasadas', $atrasadas, 'numero',
                $atrasadas ? 'Les falta algo y ya pasó la fecha' : 'Nada atrasado',
                $atrasadas ? 'peligro' : 'bien', ['name' => 'ordenes', 'query' => ['retrasadas' => 1]]);

            $proximas = Orden::query()->visiblesPara($this->usuario)
                ->whereNotIn('estado', array_merge(Orden::ESTADOS_FUERA_DE_REPORTES, ['entregado']))
                ->whereHas('items', fn ($q) => $q->porEntregar()
                    ->whereDate('fecha_entrega_prom', '>=', $this->hoy)
                    ->whereDate('fecha_entrega_prom', '<=', CarbonImmutable::parse($this->hoy, self::TZ)->addDays(7)->toDateString()))
                ->count();
            $out[] = $this->tarjeta('entregas_semana', 'Para entregar esta semana', $proximas, 'numero',
                'Prometidas en los próximos 7 días', 'normal', ['name' => 'ordenes']);

            $cartera = $this->porCobrar($this->usuario);
            $out[] = $this->tarjeta('por_cobrar', 'Por cobrar', $cartera['saldo'], 'pesos',
                "{$cartera['ordenes']} " . ($cartera['ordenes'] === 1 ? 'orden debe' : 'órdenes deben'),
                'normal', null);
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
        if (Esquema::tabla('devoluciones')) {
            $dev = DB::table('devoluciones')->where('estado', 'pendiente')->count();
            $out[] = $this->tarjeta('devoluciones', 'Devoluciones sin decidir', $dev, 'numero',
                $dev ? 'Volvieron en el camión y esperan decisión' : 'Ninguna', $dev ? 'aviso' : 'bien', ['name' => 'produccion']);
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

    /** tono: normal | bien | aviso | peligro. `pct`: barra de avance (metas). */
    private function tarjeta(string $clave, string $titulo, float|int $valor, string $formato, string $detalle, string $tono, ?array $ir, ?float $pct = null): array
    {
        return compact('clave', 'titulo', 'valor', 'formato', 'detalle', 'tono', 'ir') + ($pct !== null ? ['pct' => $pct] : []);
    }

    private function pesos(float $v): string
    {
        return '$' . number_format(round($v), 0, ',', '.');
    }
}
