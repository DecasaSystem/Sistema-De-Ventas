<?php

namespace App\Services;

use App\Models\Orden;
use App\Support\Esquema;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Todo lo que entra, por medio de pago, con el registro de cada entrada
 * (usuario, 2027-01-02): "la caja solo cuenta el efectivo y está bien, pero
 * muchas veces entra por tarjeta y transferencia; que quede también el
 * registro de la entrada cuando no es efectivo".
 *
 * La usan Reportes → Entradas y Finanzas → Entradas: una sola cuenta para que
 * las dos digan lo mismo. Solo lee.
 *
 * Mismo criterio de "cobrado" que Reportes y Finanzas: por fecha del pago (en
 * hora de Bogotá), en la tienda que recibió la plata, con las canceladas (el
 * anticipo el día que entró y la devolución el día que salió).
 *
 * Única diferencia: el saldo a favor pasado de una orden a otra
 * (`traslado_saldo`) no sale. Ahí no entró plata: ya se contó el día que el
 * cliente la pagó. Entre todas las tiendas suma cero; mirando una sola puede
 * no dar cero, y por eso se devuelve aparte (`saldo_pasado`).
 */
class EntradasDePlata
{
    /** En el orden en que se muestran. Lo que no tiene medio anotado va en "otro". */
    public const MEDIOS = ['efectivo', 'transferencia', 'tarjeta', 'addi', 'otro'];

    public const NOMBRES = [
        'efectivo' => 'Efectivo', 'transferencia' => 'Transferencia', 'tarjeta' => 'Tarjeta',
        'addi' => 'Addi', 'otro' => 'Otro',
    ];

    public const POR_PAGINA = 50;

    /** Lo que se puede pedir en `medio`: uno, todo lo que no es efectivo, o todo. */
    public const FILTROS = ['todo', 'sin_efectivo', ...self::MEDIOS];

    private const SQL_MEDIO  = "COALESCE(p.metodo, 'otro')";
    private const SQL_TIENDA = 'COALESCE(p.tienda_id, o.tienda_id)';

    private static function pagos(string $desde, string $hasta, ?int $tiendaId): Builder
    {
        return DB::table('pagos as p')
            ->join('ordenes as o', 'o.id', '=', 'p.orden_id')
            ->whereBetween('p.created_at', RangoFechas::utc($desde, $hasta))
            ->whereNotIn('o.estado', Orden::ESTADOS_FUERA_DE_LO_COBRADO)
            ->when($tiendaId, fn ($q) => $q->whereRaw(self::SQL_TIENDA . ' = ?', [$tiendaId]));
    }

    /**
     * Los totales del rango: por medio, por tienda y por día. Una sola lectura
     * liviana y las sumas aquí: cada consulta a la base son ~200 ms.
     */
    public static function resumen(string $desde, string $hasta, ?int $tiendaId = null): array
    {
        $filas = self::pagos($desde, $hasta, $tiendaId)
            ->leftJoin('tiendas as t', fn ($j) => $j->whereRaw('t.id = ' . self::SQL_TIENDA))
            ->get([
                'p.created_at', 'p.monto', 'p.tipo', 'p.despacho_item_id',
                DB::raw(self::SQL_MEDIO . ' AS medio'), 't.id as tienda_id', 't.nombre as tienda',
            ]);

        $cero      = array_fill_keys(self::MEDIOS, 0.0);
        $porMedio  = array_fill_keys(self::MEDIOS, ['entro' => 0.0, 'devuelto' => 0.0, 'pagos' => 0]);
        $porTienda = $porDia = [];
        $alEntregar = $saldoPasado = 0.0;

        foreach ($filas as $f) {
            $monto = (float) $f->monto;
            if ($f->tipo === 'traslado_saldo') {
                $saldoPasado += $monto;
                continue;
            }
            $medio = isset($cero[$f->medio]) ? $f->medio : 'otro';

            if ($monto < 0) {
                $porMedio[$medio]['devuelto'] -= $monto;
            } else {
                $porMedio[$medio]['entro'] += $monto;
                $porMedio[$medio]['pagos']++;
            }
            // El efectivo cobrado al entregar no pasa por el cajón (Pago::scopeEntraACaja):
            // sin decirlo, el efectivo de aquí no cuadra con el de Caja.
            if ($medio === 'efectivo' && $f->despacho_item_id) $alEntregar += $monto;

            $porTienda[$f->tienda_id ?? 0] ??= ['tienda_id' => $f->tienda_id, 'tienda' => $f->tienda ?? 'Sin tienda', 'medios' => $cero];
            $porTienda[$f->tienda_id ?? 0]['medios'][$medio] += $monto;

            $dia = Carbon::parse($f->created_at, 'UTC')->setTimezone(RangoFechas::TZ_NEGOCIO)->toDateString();
            $porDia[$dia] ??= $cero;
            $porDia[$dia][$medio] += $monto;
        }

        $medios = [];
        foreach ($porMedio as $medio => $m) {
            $medios[] = ['medio' => $medio, 'nombre' => self::NOMBRES[$medio], 'neto' => $m['entro'] - $m['devuelto']] + $m;
        }
        $total = array_sum(array_column($medios, 'neto'));

        $tiendas = array_map(fn ($t) => $t + ['total' => array_sum($t['medios'])], array_values($porTienda));
        usort($tiendas, fn ($a, $b) => $b['total'] <=> $a['total']);
        krsort($porDia);

        return [
            'desde'        => $desde,
            'hasta'        => $hasta,
            'total'        => $total,
            'sin_efectivo' => $total - $medios[0]['neto'],
            'devuelto'     => array_sum(array_column($medios, 'devuelto')),
            'por_medio'    => $medios,
            'por_tienda'   => $tiendas,
            'por_dia'      => $porDia,
            'efectivo_al_entregar' => $alEntregar,
            'saldo_pasado' => round($saldoPasado, 2),
        ];
    }

    /**
     * Cada entrada (y cada devolución), la más reciente primero.
     *
     * @return array{filas: array, pagina: int, hay_mas: bool}
     */
    public static function registro(string $desde, string $hasta, ?int $tiendaId = null, string $medio = 'todo', int $pagina = 1): array
    {
        $pagina = max(1, $pagina);
        // Una de más para saber si hay otra página sin gastar un COUNT.
        $filas = self::detalle($desde, $hasta, $tiendaId, $medio)
            ->offset(($pagina - 1) * self::POR_PAGINA)->limit(self::POR_PAGINA + 1)->get();

        return [
            'filas'   => $filas->take(self::POR_PAGINA)->map(fn ($f) => self::fila($f))->all(),
            'pagina'  => $pagina,
            'hay_mas' => $filas->count() > self::POR_PAGINA,
        ];
    }

    /** Todas las del rango, para el Excel. */
    public static function todas(string $desde, string $hasta, ?int $tiendaId = null, string $medio = 'todo'): array
    {
        return self::detalle($desde, $hasta, $tiendaId, $medio)->get()->map(fn ($f) => self::fila($f))->all();
    }

    private static function detalle(string $desde, string $hasta, ?int $tiendaId, string $medio): Builder
    {
        $conCuenta = Esquema::columna('pagos', 'cuenta_bancaria_id') && Esquema::tabla('cuentas_bancarias');

        return self::pagos($desde, $hasta, $tiendaId)
            ->where(fn ($q) => $q->whereNull('p.tipo')->orWhere('p.tipo', '!=', 'traslado_saldo'))
            ->when($medio === 'sin_efectivo', fn ($q) => $q->whereRaw(self::SQL_MEDIO . " <> 'efectivo'"))
            ->when(in_array($medio, self::MEDIOS, true), fn ($q) => $q->whereRaw(self::SQL_MEDIO . ' = ?', [$medio]))
            ->leftJoin('clientes as c', 'c.id', '=', 'o.cliente_id')
            ->leftJoin('tiendas as t', fn ($j) => $j->whereRaw('t.id = ' . self::SQL_TIENDA))
            ->leftJoin('usuarios as v', 'v.id', '=', 'o.vendedor_id')
            ->leftJoin('usuarios as r', 'r.id', '=', 'p.vendedor_id')
            ->when($conCuenta, fn ($q) => $q->leftJoin('cuentas_bancarias as cb', 'cb.id', '=', 'p.cuenta_bancaria_id'))
            ->orderByDesc('p.created_at')->orderByDesc('p.id')
            ->select([
                'p.id', 'p.created_at', 'p.monto', 'p.tipo', 'p.referencia as comprobante_numero', 'p.despacho_item_id',
                'p.comprobante_url', 'p.comprobante_fotos',
                DB::raw(self::SQL_MEDIO . ' AS medio'),
                'o.id as orden_id', 'o.numero_orden', 'o.numero_anulado', 'o.serie', 'o.serie_numero', 'o.estado',
                DB::raw('COALESCE(c.nombre, o.contacto_nombre) AS cliente'),
                't.nombre as tienda', 'v.nombre as vendedor', 'r.nombre as registro',
                $conCuenta ? 'cb.nombre as cuenta' : DB::raw('NULL AS cuenta'),
            ]);
    }

    private static function fila(object $f): array
    {
        // El número que la gente conoce: la regla vive en Orden::referencia.
        $orden = (new Orden)->forceFill([
            'id' => $f->orden_id, 'numero_orden' => $f->numero_orden, 'numero_anulado' => $f->numero_anulado,
            'serie' => $f->serie, 'serie_numero' => $f->serie_numero, 'estado' => $f->estado,
        ]);
        $fotos = json_decode((string) $f->comprobante_fotos, true) ?: array_filter([$f->comprobante_url]);

        return [
            'id'          => $f->id,
            'fecha'       => Carbon::parse($f->created_at, 'UTC')->toIso8601ZuluString(),
            'dia'         => Carbon::parse($f->created_at, 'UTC')->setTimezone(RangoFechas::TZ_NEGOCIO)->toDateString(),
            'monto'       => (float) $f->monto,
            'medio'       => isset(self::NOMBRES[$f->medio]) ? $f->medio : 'otro',
            'tipo'        => $f->tipo,
            'al_entregar' => (bool) $f->despacho_item_id,
            'orden_id'    => $f->orden_id,
            'orden'       => $orden->referencia,
            'cancelada'   => $f->estado === 'cancelado',
            'cliente'     => $f->cliente,
            'tienda'      => $f->tienda,
            'vendedor'    => $f->vendedor,
            'registro'    => $f->registro,
            'referencia'  => $f->comprobante_numero,
            'cuenta'      => $f->cuenta,
            'fotos'       => array_values($fotos),
        ];
    }
}
