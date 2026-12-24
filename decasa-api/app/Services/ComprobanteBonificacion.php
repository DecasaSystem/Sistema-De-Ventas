<?php

namespace App\Services;

use App\Http\Controllers\ComisionController;
use App\Models\Comision;
use App\Models\Usuario;
use App\Services\Nomina\Desprendible;
use App\Services\Nomina\NumeroEnLetras;
use App\Support\PlantillasDocumento;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * El comprobante que se imprime y se firma al pagar bonificaciones (usuario,
 * 2026-12-24: "una factura de pago… la firma del que paga, la firma del que
 * recibe, cuánto se le va a pagar, cuáles meses").
 *
 * Se llama comprobante y no factura: la factura es un documento de la DIAN.
 *
 * No calcula plata. Sale de uno de dos sitios:
 *   - porPagar(): la tarjeta de la persona en Listas (loQueHayPorPagar), con
 *     los meses que se escojan. Es lo que se va a entregar si se paga.
 *   - pagado(): lo que quedó guardado en los renglones pagados ese día y lo
 *     que se les descontó. Por eso también sirve para pagos de antes.
 */
class ComprobanteBonificacion
{
    /** Lo que el comprobante usa de cada mes: lo demás del detalle pesa y no se guarda. */
    private const DEL_BLOQUE = ['mes', 'tienda_id', 'tienda_nombre', 'es_independiente', 'se_cobra_el', 'atrasada',
        'lista', 'se_descuenta', 'entregar', 'abonos', 'de_antes', 'ordenes_listas'];

    /**
     * Guarda una hora lo que Listas acaba de calcular, para armar el
     * comprobante sin repetir la cuenta. Una por usuario: la nueva pisa la
     * anterior, así no se van juntando.
     *
     * @return string la llave con que se pide
     */
    public static function guardarFoto(int $usuarioId, array $personas): string
    {
        $foto   = Str::random(32);
        $sellos = self::sellos(array_column($personas, 'vendedor_id'));

        Cache::put("comprobante_bonificacion:{$usuarioId}", ['foto' => $foto, 'personas' => collect($personas)
            ->mapWithKeys(fn ($p) => [(int) $p['vendedor_id'] => [
                'sello'   => $sellos[(int) $p['vendedor_id']],
                'persona' => ['bloques' => array_map(fn ($b) => collect($b)->only(self::DEL_BLOQUE)->all(), $p['bloques'])]
                    + collect($p)->only(['vendedor_id', 'vendedor_nombre', 'lista', 'se_descuenta', 'entregar',
                        'sigue_debiendo', 'anticipos_detalle'])->all(),
            ]])->all()], now()->addHour());

        return $foto;
    }

    /**
     * La persona como estaba en esa foto, o null si ya no sirve: venció, la
     * pisó otra, o desde entonces se le pagó, se le deshizo un pago o se le
     * movió un anticipo o abono (también desde otro aparato).
     */
    public static function deLaFoto(int $usuarioId, string $foto, int $vendedorId): ?array
    {
        $guardada = Cache::get("comprobante_bonificacion:{$usuarioId}");
        $suya     = ($guardada['foto'] ?? null) === $foto ? ($guardada['personas'][$vendedorId] ?? null) : null;

        return $suya && $suya['sello'] === self::sellos([$vendedorId])[$vendedorId] ? $suya['persona'] : null;
    }

    /**
     * Cuánto se le ha pagado y cuánto se le ha anticipado a cada uno: si
     * cambia, la foto ya no sirve.
     *
     * @return array<int, string>
     */
    private static function sellos(array $ids): array
    {
        $suma = fn ($q) => $q->whereIn('vendedor_id', $ids)->groupBy('vendedor_id');
        $pagado = $suma(DB::table('comisiones')->where('estado', 'pagada'))
            ->selectRaw('vendedor_id, COUNT(*) AS n, SUM(monto_comision) AS s')->get()->keyBy('vendedor_id');
        $anticipos = AnticiposComision::hayTablas()
            ? $suma(DB::table('comision_anticipos'))->selectRaw('vendedor_id, COUNT(*) AS n, SUM(monto) AS s, MAX(id) AS m')->get()->keyBy('vendedor_id')
            : collect();

        return collect($ids)->mapWithKeys(fn ($id) => [(int) $id => json_encode([
            (int) ($pagado[$id]->n ?? 0), round((float) ($pagado[$id]->s ?? 0)),
            (int) ($anticipos[$id]->n ?? 0), round((float) ($anticipos[$id]->s ?? 0)), (int) ($anticipos[$id]->m ?? 0),
        ])])->all();
    }

    /**
     * @param array    $persona  una de `personas` de loQueHayPorPagar(null, true)
     * @param string[] $meses    los que se pagan ('YYYY-MM'); vacío = todos
     */
    public static function porPagar(array $persona, array $meses): ?array
    {
        $todos   = collect($persona['bloques']);
        $bloques = $meses ? $todos->whereIn('mes', $meses)->values() : $todos;
        if ($bloques->isEmpty()) return null;

        $quedan      = $todos->whereNotIn('mes', $bloques->pluck('mes')->all())->values();
        $sePagaTodo  = $quedan->isEmpty();
        $descuento   = round($bloques->sum('se_descuenta'));

        // Cuáles anticipos y abonos son. Con solo unos meses escogidos no
        // siempre se sabe cuál fue a cuál: se listan si suman lo descontado.
        $anticipos = collect($persona['anticipos_detalle'] ?? [])
            ->when(! $sePagaTodo, fn ($a) => $a->where('mes', '<=', $bloques->max('mes')))->values();
        if (! $sePagaTodo && abs($anticipos->sum('monto') - $descuento) >= 1) $anticipos = collect();

        $hoy = RangoFechas::hoy();

        return self::armar((int) $persona['vendedor_id'], $hoy, [
            'pagado'    => false,
            'renglones' => $bloques->map(fn ($b) => [
                'mes'       => $b['mes'],
                'mes_texto' => self::mes($b['mes']),
                'tienda'    => $b['tienda_nombre'],
                'se_debia'  => self::fecha($b['se_cobra_el']),
                'atrasada'  => (bool) $b['atrasada'],
                'monto'     => round((float) $b['lista']),
                'descuento' => round((float) $b['se_descuenta']),
                'neto'      => round((float) $b['entregar']),
                'incluye'   => collect($b['de_antes'] ?? [])
                    ->map(fn ($d) => self::pesos($d['lista']) . ' que viene de ' . self::mes($d['mes']))->all(),
                'ordenes'   => self::conLoDelEquipo(collect($b['ordenes_listas'])->map(fn ($o) => self::renglonDeOrden(
                    $o['orden_id'] ?? null, $o['orden_referencia'] ?? null, $o['cliente_nombre'] ?? null,
                    (float) ($o['valor_orden'] ?? 0), (float) ($o['monto_comision'] ?? 0), $o['forma_pago'] ?? null,
                ))->all(), round((float) $b['lista']), ! empty($b['es_independiente'])),
            ])->all(),
            'anticipos' => $anticipos->map(fn ($a) => [
                'texto' => (! empty($a['es_cobro_de_mas']) ? 'Cobrado de más' : (! empty($a['es_abono']) ? 'Abono ya entregado' : 'Anticipo'))
                    . ' de ' . self::mes($a['mes'])
                    . (! empty($a['es_abono']) && ! empty($a['fecha']) ? ' (' . self::fecha($a['fecha']) . ')' : '')
                    . (! empty($a['nota']) ? ' · ' . $a['nota'] : ''),
                'monto' => round((float) $a['monto']),
            ])->all(),
            // Lo que se le debía antes de este pago y lo que le queda después.
            'se_debia'  => round($todos->sum('entregar')),
            'quedan'    => $quedan->map(fn ($b) => [
                'texto' => self::mes($b['mes']) . ' · ' . $b['tienda_nombre'], 'monto' => round((float) $b['entregar']),
            ])->all(),
            'sigue_debiendo' => $sePagaTodo ? round((float) ($persona['sigue_debiendo'] ?? 0)) : 0,
        ]);
    }

    /**
     * Lo que se le pagó a una persona un día (en hora de Bogotá).
     *
     * @param string[] $meses  solo esos meses; vacío = todo lo de ese día
     */
    public static function pagado(int $vendedorId, string $dia, array $meses = []): ?array
    {
        $filas = Comision::with(['orden.cliente', 'tienda'])
            ->where('vendedor_id', $vendedorId)->where('estado', 'pagada')
            ->whereBetween('fecha_pago', RangoFechas::utc($dia, $dia))
            ->when($meses, fn ($q) => $q->whereIn('mes_venta', $meses))
            ->orderBy('mes_venta')->orderBy('tienda_id')->orderBy('id')->get();
        if ($filas->isEmpty()) return null;

        $descontado = AnticiposComision::hayTablas()
            ? DB::table('comision_anticipos')->where('tipo', AnticiposComision::DESCUENTO)
                ->whereIn('comision_id', $filas->pluck('id'))->groupBy('comision_id')
                ->selectRaw('comision_id, SUM(monto) AS total')->pluck('total', 'comision_id')
            : collect();

        $renglones = $filas->groupBy(fn ($c) => $c->mes_venta . '_' . (int) $c->tienda_id)->map(function ($suyas) use ($descontado, $dia) {
            $c       = $suyas->first();
            $monto   = round($suyas->sum(fn ($f) => (float) $f->monto_comision));
            $menos   = round($suyas->sum(fn ($f) => (float) ($descontado[$f->id] ?? 0)));
            $seDebia = ComisionController::calcularFechaDisponible(Carbon::parse($c->mes_venta . '-01'), (int) $c->tienda_id);

            return [
                'mes' => $c->mes_venta, 'mes_texto' => self::mes($c->mes_venta), 'tienda' => $c->tienda?->nombre,
                'se_debia' => self::fecha($seDebia), 'atrasada' => $seDebia < $dia,
                'monto' => $monto, 'descuento' => $menos, 'neto' => $monto - $menos, 'incluye' => [],
                'ordenes' => self::conLoDelEquipo($suyas->map(fn ($f) => self::renglonDeOrden(
                    $f->orden_id, $f->orden?->referencia, $f->orden?->cliente?->nombre,
                    (float) $f->valor_orden, (float) $f->monto_comision, $f->forma_pago_pagada,
                ))->all(), $monto),
            ];
        })->values()->all();

        return self::armar($vendedorId, Carbon::parse($dia), [
            'pagado'    => true,
            'renglones' => $renglones,
            // Lo descontado queda por renglón pagado, no por anticipo, y lo que
            // se debía aquel día ya no se puede reconstruir: no se inventa.
            'anticipos' => [], 'se_debia' => null, 'quedan' => [], 'sigue_debiendo' => 0,
        ]);
    }

    private static function armar(int $vendedorId, Carbon $cuando, array $d): array
    {
        $recibe = Usuario::find($vendedorId);
        $r      = collect($d['renglones']);
        $neto   = $r->sum('neto');
        $meses  = $r->pluck('mes_texto')->unique()->values();

        return $d + [
            'empresa'    => PlantillasDocumento::empresa(),
            // La misma antes y después de registrar el pago si es el mismo día.
            'referencia' => 'BON-' . $cuando->format('Ymd') . '-' . $vendedorId,
            'fecha'      => Desprendible::fechaLarga($cuando->toDateString()),
            'recibe'     => ['nombre' => $recibe?->nombre, 'cedula' => $recibe?->cedula],
            'meses'      => $meses->join(', ', ' y '),
            'cuantos_meses' => $meses->count(),
            'monto'      => $r->sum('monto'),
            'descuento'  => $r->sum('descuento'),
            'neto'       => $neto,
            'en_letras'  => NumeroEnLetras::pesos($neto),
        ];
    }

    private static function renglonDeOrden($id, ?string $ref, ?string $cliente, float $valor, float $monto, ?string $forma): array
    {
        return $id
            ? ['orden' => $ref ?: 'Orden', 'detalle' => $cliente, 'valor' => round($valor), 'monto' => round($monto)]
            : ['orden' => '—', 'detalle' => $forma === 'bolson_restauraciones' ? 'Su parte del bolsón de restauraciones' : 'Su parte de la bonificación de la tienda',
                'valor' => null, 'monto' => round($monto)];
    }

    /**
     * La lista de órdenes tiene que sumar lo del mes: al independiente le falta
     * el bolsón, que en Listas no cuelga de ninguna orden, y en los demás puede
     * faltar el peso del redondeo.
     */
    private static function conLoDelEquipo(array $ordenes, float $total, bool $independiente = false): array
    {
        $falta = round($total - array_sum(array_column($ordenes, 'monto')));
        if (abs($falta) >= 1) {
            $ordenes[] = ['orden' => '—', 'detalle' => abs($falta) <= count($ordenes) ? 'Redondeo'
                : ($independiente ? 'Su parte del bolsón de restauraciones' : 'Su parte de la bonificación de la tienda'),
                'valor' => null, 'monto' => $falta];
        }

        return $ordenes;
    }

    private static function mes(string $mes): string
    {
        return explode(' de ', Desprendible::fechaLarga($mes . '-01'), 2)[1];
    }

    private static function fecha(?string $f): string
    {
        return $f ? Carbon::parse(substr($f, 0, 10))->format('d/m/Y') : '—';
    }

    private static function pesos($n): string
    {
        return '$' . number_format((float) $n, 0, ',', '.');
    }
}
