<?php

namespace App\Services\Conciliacion;

use App\Models\CuentaBancaria;
use App\Models\ExtractoBancario;
use App\Models\ExtractoLinea;
use App\Models\Pago;
use App\Services\RangoFechas;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cruza las entradas de un extracto con los pagos registrados (conciliación
 * bancaria, usuario 2026-12-22).
 *
 * Una entrada busca un pago del mismo valor, de un medio que llega a esa
 * cuenta (transferencia/otro a un banco; tarjeta/Addi a un datáfono),
 * registrado entre 4 días antes y 2 después (la transferencia del sábado
 * aparece el lunes; el abono se registra a veces al día siguiente) y que no
 * esté ya cruzado con otra entrada:
 *  - uno solo → queda conciliada sola (`automatica`);
 *  - varios → queda "sugerida" con el más cercano en fecha, y una persona confirma;
 *  - ninguno → "sin pago": plata que llegó y no está registrada en ninguna orden.
 *
 * No toca la plata de nada: solo anota con qué pago se cruzó y a qué cuenta
 * entró (`pagos.cuenta_bancaria_id`).
 */
class CruzarExtracto
{
    public const DIAS_ANTES   = 4;
    public const DIAS_DESPUES = 2;
    public const TOLERANCIA   = 0.5;

    /** Guarda las entradas (sin repetir las que ya estaban) y las cruza. */
    public static function importar(CuentaBancaria $cuenta, array $entradas, ?string $archivo, ?int $usuarioId, array $periodo = []): array
    {
        return DB::transaction(function () use ($cuenta, $entradas, $archivo, $usuarioId, $periodo) {
            $fechas = array_filter(array_merge(array_column($entradas, 'fecha'), [$periodo['desde'] ?? null, $periodo['hasta'] ?? null]));
            $extracto = ExtractoBancario::create([
                'cuenta_bancaria_id' => $cuenta->id,
                'archivo'            => $archivo ? mb_substr($archivo, 0, 200) : null,
                'desde'              => $fechas ? min($fechas) : null,
                'hasta'              => $fechas ? max($fechas) : null,
                'subido_por_id'      => $usuarioId,
            ]);

            $vistas = [];
            $nuevas = [];
            $repetidas = 0;
            foreach ($entradas as $e) {
                // La n-ésima entrada igual del mismo día: dos transferencias
                // iguales el mismo día son dos, no una repetida.
                $base = $e['fecha'] . '|' . number_format($e['valor'], 2, '.', '') . '|' . mb_strtolower((string) $e['descripcion']) . '|' . mb_strtolower((string) $e['referencia']);
                $n = $vistas[$base] = ($vistas[$base] ?? 0) + 1;
                $huella = hash('sha256', $base . '|' . $n);

                if (ExtractoLinea::where('cuenta_bancaria_id', $cuenta->id)->where('huella', $huella)->exists()) {
                    $repetidas++;
                    continue;
                }
                $nuevas[] = ExtractoLinea::create($e + [
                    'extracto_id'        => $extracto->id,
                    'cuenta_bancaria_id' => $cuenta->id,
                    'estado'             => 'sin_pago',
                    'huella'             => $huella,
                ]);
            }

            // Primero las más viejas: el pago más cercano se lo lleva quien llegó antes.
            usort($nuevas, fn ($a, $b) => [$a->fecha, $a->id] <=> [$b->fecha, $b->id]);
            $cuenta_ = ['conciliada' => 0, 'sugerida' => 0, 'sin_pago' => 0];
            foreach ($nuevas as $l) {
                $cuenta_[self::cruzar($l, $cuenta)]++;
            }

            $extracto->update(['lineas' => count($nuevas), 'repetidas' => $repetidas]);

            return ['extracto_id' => $extracto->id, 'nuevas' => count($nuevas), 'repetidas' => $repetidas] + $cuenta_;
        });
    }

    /** Busca el pago de una entrada y la deja conciliada, sugerida o sin pago. */
    public static function cruzar(ExtractoLinea $l, ?CuentaBancaria $cuenta = null): string
    {
        $cuenta ??= $l->cuenta;
        $candidatos = self::candidatos($l, $cuenta)->get();

        if ($candidatos->count() === 1) {
            self::conciliar($l, $candidatos->first(), null, true);
            return 'conciliada';
        }
        if ($candidatos->count() > 1) {
            $dia = Carbon::parse($l->fecha->toDateString(), RangoFechas::TZ_NEGOCIO)->setTime(12, 0);
            $cerca = $candidatos->sortBy(fn ($p) => abs($p->created_at->diffInMinutes($dia)))->first();
            $l->update(['estado' => 'sugerida', 'pago_id' => $cerca->id, 'automatica' => false]);
            return 'sugerida';
        }
        $l->update(['estado' => 'sin_pago', 'pago_id' => null]);
        return 'sin_pago';
    }

    /**
     * Pagos que pueden ser esa entrada. `$ancho` = buscar en más días (al
     * escoger a mano). Con `$soloValor = false` no exige el mismo valor (para
     * buscar por número de orden).
     */
    public static function candidatos(ExtractoLinea $l, CuentaBancaria $cuenta, int $ancho = 0, bool $soloValor = true)
    {
        $fecha = $l->fecha->toDateString();
        [$desde, $hasta] = RangoFechas::utc(
            Carbon::parse($fecha)->subDays(self::DIAS_ANTES + $ancho)->toDateString(),
            Carbon::parse($fecha)->addDays(self::DIAS_DESPUES + $ancho)->toDateString(),
        );

        return Pago::query()
            ->where('monto', '>', 0)
            ->whereIn('metodo', $cuenta->mediosQueRecibe())
            ->where(fn ($q) => $q->whereNull('tipo')->orWhere('tipo', '!=', 'traslado_saldo'))
            ->where(fn ($q) => $q->whereNull('cuenta_bancaria_id')->orWhere('cuenta_bancaria_id', $cuenta->id))
            ->when($soloValor, fn ($q) => $q->whereBetween('monto', [(float) $l->valor - self::TOLERANCIA, (float) $l->valor + self::TOLERANCIA]))
            ->whereBetween('created_at', [$desde, $hasta])
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('extracto_lineas as ya')
                ->whereColumn('ya.pago_id', 'pagos.id')
                ->whereIn('ya.estado', ['conciliada', 'sugerida'])
                ->where('ya.id', '!=', $l->id))
            ->orderBy('created_at');
    }

    /** Deja la entrada cruzada con ese pago y le anota al pago la cuenta. */
    public static function conciliar(ExtractoLinea $l, Pago $pago, ?int $usuarioId, bool $automatica = false): void
    {
        $l->update([
            'estado'            => 'conciliada',
            'pago_id'           => $pago->id,
            'automatica'        => $automatica,
            'conciliada_por_id' => $usuarioId,
            'conciliada_at'     => now(),
        ]);
        if ((int) $pago->cuenta_bancaria_id !== (int) $l->cuenta_bancaria_id) {
            // Sin pasar por los eventos del pago: no cambia nada de plata ni de caja.
            Pago::where('id', $pago->id)->update(['cuenta_bancaria_id' => $l->cuenta_bancaria_id]);
        }
    }
}
