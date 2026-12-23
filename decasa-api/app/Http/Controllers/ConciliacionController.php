<?php

namespace App\Http\Controllers;

use App\Models\CuentaBancaria;
use App\Models\ExtractoBancario;
use App\Models\ExtractoLinea;
use App\Models\Pago;
use App\Services\Conciliacion\CruzarExtracto;
use App\Services\Conciliacion\LeerExtracto;
use App\Services\RangoFechas;
use App\Support\Esquema;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Conciliación bancaria (usuario, 2026-12-22): "subir el extracto y cruzar".
 *
 * La hace quien tiene Finanzas o facturación (y el supervisor), desde la
 * pestaña Conciliación de Finanzas. Las cuentas se crean ahí mismo cuando se
 * sepan ("no tengo ni idea… un apartado donde se puedan seleccionar cuando sepa
 * o por si cambian"). Ver CruzarExtracto para cómo se empareja.
 *
 * Nada de aquí mueve plata: solo dice qué pago llegó a qué cuenta, qué plata
 * llegó sin pago registrado y qué pago registrado no ha llegado.
 */
class ConciliacionController extends Controller
{
    private function autorizar(): void
    {
        abort_unless(auth()->user()?->puede('conciliacion.usar'), 403, 'La conciliación la hace quien tiene Finanzas o facturación.');
    }

    // ── Cuentas ─────────────────────────────────────────────────────────────

    public function cuentas()
    {
        $this->autorizar();
        $porConciliar = ExtractoLinea::whereIn('estado', ['sin_pago', 'sugerida'])
            ->groupBy('cuenta_bancaria_id')->selectRaw('cuenta_bancaria_id, COUNT(*) AS n')
            ->pluck('n', 'cuenta_bancaria_id');
        $ultimo = ExtractoBancario::groupBy('cuenta_bancaria_id')->selectRaw('cuenta_bancaria_id, MAX(hasta) AS hasta')
            ->pluck('hasta', 'cuenta_bancaria_id');

        return CuentaBancaria::orderByDesc('activa')->orderBy('nombre')->get()->map(fn ($c) => $this->filaCuenta($c) + [
            'por_revisar'   => (int) ($porConciliar[$c->id] ?? 0),
            'extracto_hasta'=> $ultimo[$c->id] ?? null,
        ]);
    }

    private function filaCuenta(CuentaBancaria $c): array
    {
        return [
            'id' => $c->id, 'nombre' => $c->nombre, 'tipo' => $c->tipo, 'tipo_nombre' => CuentaBancaria::TIPOS[$c->tipo] ?? $c->tipo,
            'ultimos_digitos' => $c->ultimos_digitos, 'recibe_transferencias' => $c->recibe_transferencias,
            'recibe_tarjeta' => $c->recibe_tarjeta, 'activa' => $c->activa, 'notas' => $c->notas,
            'tiene_columnas' => ! empty($c->columnas),
        ];
    }

    private function datosCuenta(Request $request, bool $parcial = false): array
    {
        $r = $parcial ? 'sometimes|' : '';
        $data = $request->validate([
            'nombre'                => $r . 'required|string|max:120',
            'tipo'                  => $r . 'required|in:' . implode(',', array_keys(CuentaBancaria::TIPOS)),
            'ultimos_digitos'       => 'nullable|string|max:8',
            'recibe_transferencias' => 'sometimes|boolean',
            'recibe_tarjeta'        => 'sometimes|boolean',
            'activa'                => 'sometimes|boolean',
            'notas'                 => 'nullable|string|max:1000',
        ]);
        return $data;
    }

    public function crearCuenta(Request $request)
    {
        $this->autorizar();
        $data = $this->datosCuenta($request);
        $data += ['recibe_transferencias' => $data['tipo'] !== 'datafono', 'recibe_tarjeta' => $data['tipo'] === 'datafono'];
        if (empty($data['recibe_transferencias']) && empty($data['recibe_tarjeta'])) {
            return response()->json(['message' => 'Di qué recibe la cuenta: transferencias, tarjeta o las dos.'], 422);
        }
        return response()->json($this->filaCuenta(CuentaBancaria::create($data)), 201);
    }

    public function actualizarCuenta(Request $request, int $id)
    {
        $this->autorizar();
        $cuenta = CuentaBancaria::findOrFail($id);
        $cuenta->fill($this->datosCuenta($request, true));
        if (! $cuenta->recibe_transferencias && ! $cuenta->recibe_tarjeta) {
            return response()->json(['message' => 'Di qué recibe la cuenta: transferencias, tarjeta o las dos.'], 422);
        }
        $cuenta->save();
        return $this->filaCuenta($cuenta);
    }

    /**
     * Las cuentas para escoger al registrar un pago. Solo se pregunta si hay
     * más de una que recibe ese medio (usuario, 2026-12-22). Para cualquiera
     * que registre pagos: solo nombres, nada de saldos.
     */
    public function paraPagar()
    {
        if (! Esquema::tabla('cuentas_bancarias')) return ['transferencia' => [], 'tarjeta' => []];
        $fila = fn ($c) => ['id' => $c->id, 'nombre' => $c->nombre . ($c->ultimos_digitos ? ' ··' . $c->ultimos_digitos : '')];
        return [
            'transferencia' => CuentaBancaria::paraMedio('transferencia')->map($fila)->values(),
            'tarjeta'       => CuentaBancaria::paraMedio('tarjeta')->map($fila)->values(),
        ];
    }

    // ── Subir un extracto ───────────────────────────────────────────────────

    private function archivo(Request $request)
    {
        $request->validate(['archivo' => 'required|file|max:10240|mimes:csv,txt,xlsx,xls']);
        return $request->file('archivo');
    }

    /** Lee el archivo y propone qué columna es cada cosa (o usa lo que la cuenta recuerda). */
    public function leer(Request $request, int $id)
    {
        $this->autorizar();
        $cuenta = CuentaBancaria::findOrFail($id);
        $f = $this->archivo($request);
        try {
            $filas = LeerExtracto::filas($f->getRealPath(), $f->getClientOriginalName(), 3000);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'No se pudo leer el archivo. Bájalo del banco como Excel o CSV.'], 422);
        }
        if (! $filas) return response()->json(['message' => 'El archivo está vacío.'], 422);

        // Lo que la persona va escogiendo en pantalla; si no, lo que la cuenta
        // recuerda; si no, lo que se adivina por los títulos.
        $pedido = $request->input('mapeo');
        $mapeo = is_array($pedido)
            ? array_map(fn ($v) => $v === null || $v === '' ? null : (int) $v, array_merge(
                ['encabezado' => 0, 'fecha' => null, 'descripcion' => null, 'referencia' => null, 'valor' => null, 'credito' => null, 'debito' => null],
                array_intersect_key($pedido, array_flip(['encabezado', 'fecha', 'descripcion', 'referencia', 'valor', 'credito', 'debito']))))
            : ($cuenta->columnas ?: LeerExtracto::sugerirMapeo($filas));
        $mapeo['encabezado'] ??= 0;
        $prueba = ($mapeo['fecha'] ?? null) !== null && (($mapeo['valor'] ?? null) !== null || ($mapeo['credito'] ?? null) !== null) ? LeerExtracto::entradas($filas, $mapeo) : ['entradas' => [], 'salidas' => 0, 'sin_leer' => 0];

        return [
            'filas'       => array_slice($filas, 0, 25),
            'total_filas' => count($filas),
            'mapeo'       => $mapeo,
            'recordado'   => ! empty($cuenta->columnas),
            'vista'       => array_slice($prueba['entradas'], 0, 8),
            'entradas'    => count($prueba['entradas']),
            'salidas'     => $prueba['salidas'],
            'sin_leer'    => $prueba['sin_leer'],
        ];
    }

    /** Guarda las entradas del extracto y las cruza con los pagos. */
    public function importar(Request $request, int $id)
    {
        $this->autorizar();
        $cuenta = CuentaBancaria::findOrFail($id);
        $f = $this->archivo($request);
        $m = $request->validate([
            'mapeo'             => 'required|array',
            'mapeo.encabezado'  => 'required|integer|min:0',
            'mapeo.fecha'       => 'required|integer|min:0',
            'mapeo.descripcion' => 'nullable|integer|min:0',
            'mapeo.referencia'  => 'nullable|integer|min:0',
            'mapeo.valor'       => 'nullable|integer|min:0',
            'mapeo.credito'     => 'nullable|integer|min:0',
            'mapeo.debito'      => 'nullable|integer|min:0',
        ])['mapeo'];
        if (($m['valor'] ?? null) === null && ($m['credito'] ?? null) === null) {
            return response()->json(['message' => 'Di qué columna trae el valor (o el crédito).'], 422);
        }

        try {
            $filas = LeerExtracto::filas($f->getRealPath(), $f->getClientOriginalName());
        } catch (\Throwable) {
            return response()->json(['message' => 'No se pudo leer el archivo.'], 422);
        }
        $leido = LeerExtracto::entradas($filas, $m);
        if (! $leido['entradas']) {
            return response()->json(['message' => 'Con esas columnas no sale ninguna entrada de plata. Revisa cuál es la fecha y cuál el valor.'], 422);
        }

        // La cuenta recuerda las columnas para la próxima vez.
        $cuenta->update(['columnas' => $m]);

        $r = CruzarExtracto::importar($cuenta, $leido['entradas'], $f->getClientOriginalName(), auth()->id(), $leido);
        return response()->json($r + ['salidas' => $leido['salidas'], 'sin_leer' => $leido['sin_leer']], 201);
    }

    // ── Revisar ─────────────────────────────────────────────────────────────

    /** Las entradas de una cuenta, por estado. */
    public function lineas(Request $request, int $id)
    {
        $this->autorizar();
        $cuenta = CuentaBancaria::findOrFail($id);
        $estado = $request->input('estado', 'por_revisar');
        $q = ExtractoLinea::with(['pago.orden:id,numero_orden,serie,serie_numero,cotizacion_numero,estado,cliente_id', 'pago.orden.cliente:id,nombre', 'pago.vendedor:id,nombre', 'conciliadaPor:id,nombre'])
            ->where('cuenta_bancaria_id', $cuenta->id);
        if ($estado === 'por_revisar') $q->whereIn('estado', ['sin_pago', 'sugerida']);
        elseif ($estado !== 'todas') $q->where('estado', $estado);

        $conteo = ExtractoLinea::where('cuenta_bancaria_id', $cuenta->id)->groupBy('estado')
            ->selectRaw('estado, COUNT(*) AS n, SUM(valor) AS total')->get()->keyBy('estado');

        return [
            'lineas' => $q->orderByDesc('fecha')->orderByDesc('id')->limit(300)->get()->map(fn ($l) => $this->filaLinea($l)),
            'conteo' => collect(['sin_pago', 'sugerida', 'conciliada', 'ignorada'])->mapWithKeys(fn ($e) => [$e => [
                'n' => (int) ($conteo[$e]->n ?? 0), 'total' => (float) ($conteo[$e]->total ?? 0),
            ]]),
        ];
    }

    private function filaLinea(ExtractoLinea $l): array
    {
        return [
            'id' => $l->id, 'fecha' => $l->fecha->toDateString(), 'descripcion' => $l->descripcion,
            'referencia' => $l->referencia, 'valor' => (float) $l->valor, 'estado' => $l->estado,
            'automatica' => $l->automatica, 'nota' => $l->nota,
            'conciliada_por' => $l->conciliadaPor?->nombre, 'conciliada_at' => $l->conciliada_at?->toIso8601String(),
            'pago' => $l->pago ? $this->filaPago($l->pago) : null,
        ];
    }

    private function filaPago(Pago $p): array
    {
        return [
            'id' => $p->id, 'monto' => (float) $p->monto, 'metodo' => $p->metodo, 'tipo' => $p->tipo,
            'referencia' => $p->referencia, 'fecha' => $p->created_at?->toIso8601String(),
            'orden_id' => $p->orden_id, 'orden' => $p->orden?->referencia, 'cliente' => $p->orden?->cliente?->nombre,
            'vendedor' => $p->vendedor?->nombre, 'cuenta_bancaria_id' => $p->cuenta_bancaria_id,
        ];
    }

    /** Pagos que pueden ser esa entrada: mismo valor en ±10 días, o por número de orden. */
    public function candidatos(Request $request, int $lineaId)
    {
        $this->autorizar();
        $l = ExtractoLinea::with('cuenta')->findOrFail($lineaId);
        $buscar = trim((string) $request->input('buscar', ''));

        $q = CruzarExtracto::candidatos($l, $l->cuenta, $buscar === '' ? 6 : 60, $buscar === '')
            ->with(['orden:id,numero_orden,serie,serie_numero,cotizacion_numero,estado,cliente_id', 'orden.cliente:id,nombre', 'vendedor:id,nombre']);
        if ($buscar !== '') {
            $num = preg_replace('/\D/', '', $buscar);
            $q->whereHas('orden', fn ($o) => $o->where(fn ($w) => $w
                ->when($num !== '', fn ($x) => $x->where('numero_orden', $num)->orWhere('serie_numero', $num))
                ->orWhereHas('cliente', fn ($c) => $c->where('nombre', 'like', '%' . $buscar . '%'))));
        }
        return $q->limit(30)->get()->map(fn ($p) => $this->filaPago($p));
    }

    public function confirmar(Request $request, int $lineaId)
    {
        $this->autorizar();
        $data = $request->validate(['pago_id' => 'required|integer']);
        return DB::transaction(function () use ($lineaId, $data) {
            $l = ExtractoLinea::with('cuenta')->lockForUpdate()->findOrFail($lineaId);
            $pago = CruzarExtracto::candidatos($l, $l->cuenta, 60, false)->where('pagos.id', $data['pago_id'])->first();
            if (! $pago) {
                return response()->json(['message' => 'Ese pago no puede ir con esta entrada: ya está cruzado con otra, es de otra cuenta o de un medio que no llega aquí.'], 422);
            }
            CruzarExtracto::conciliar($l, $pago, auth()->id());
            return $this->filaLinea($l->fresh(['pago.orden.cliente', 'pago.vendedor', 'conciliadaPor']));
        });
    }

    /** "No es de ventas" (intereses, un traslado entre cuentas, un préstamo…): sale de la lista. */
    public function ignorar(Request $request, int $lineaId)
    {
        $this->autorizar();
        $data = $request->validate(['nota' => 'required|string|max:500']);
        $l = ExtractoLinea::findOrFail($lineaId);
        $l->update(['estado' => 'ignorada', 'pago_id' => null, 'nota' => trim($data['nota']),
                    'conciliada_por_id' => auth()->id(), 'conciliada_at' => now(), 'automatica' => false]);
        return $this->filaLinea($l->fresh(['conciliadaPor']));
    }

    /** Deshace lo que se hizo con una entrada: vuelve a buscar su pago. */
    public function soltar(int $lineaId)
    {
        $this->autorizar();
        $l = ExtractoLinea::with('cuenta')->findOrFail($lineaId);
        $l->update(['estado' => 'sin_pago', 'pago_id' => null, 'nota' => null, 'conciliada_por_id' => null,
                    'conciliada_at' => null, 'automatica' => false]);
        CruzarExtracto::cruzar($l);
        return $this->filaLinea($l->fresh(['pago.orden.cliente', 'pago.vendedor', 'conciliadaPor']));
    }

    /**
     * Pagos registrados que no aparecen en el extracto: transferencias o
     * tarjetas de los días que ya cubre algún extracto de una cuenta que recibe
     * ese medio, con más de 2 días (lo que se registró hoy puede no haber llegado).
     */
    public function sinLlegar()
    {
        $this->autorizar();
        $cuentas = CuentaBancaria::where('activa', true)->get();
        $filas = collect();
        // Qué días cubre cada cuenta, todas en una consulta.
        $rangos = ExtractoBancario::whereIn('cuenta_bancaria_id', $cuentas->pluck('id'))
            ->groupBy('cuenta_bancaria_id')
            ->selectRaw('cuenta_bancaria_id, MIN(desde) AS desde, MAX(hasta) AS hasta')
            ->get()->keyBy('cuenta_bancaria_id');
        foreach ($cuentas as $c) {
            $rango = $rangos[$c->id] ?? null;

            if (! $rango?->desde) continue;
            $hasta = Carbon::parse($rango->hasta)->subDays(CruzarExtracto::DIAS_DESPUES)->toDateString();
            if ($hasta < $rango->desde) continue;
            [$d, $h] = RangoFechas::utc(Carbon::parse($rango->desde)->toDateString(), $hasta);

            $pagos = Pago::with(['orden:id,numero_orden,serie,serie_numero,cotizacion_numero,estado,cliente_id', 'orden.cliente:id,nombre', 'vendedor:id,nombre'])
                ->where('monto', '>', 0)
                ->whereIn('metodo', $c->mediosQueRecibe())
                ->where(fn ($q) => $q->whereNull('tipo')->orWhere('tipo', '!=', 'traslado_saldo'))
                ->where(fn ($q) => $q->whereNull('cuenta_bancaria_id')->orWhere('cuenta_bancaria_id', $c->id))
                ->whereBetween('created_at', [$d, $h])
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('extracto_lineas as ya')
                    ->whereColumn('ya.pago_id', 'pagos.id')->where('ya.estado', 'conciliada'))
                ->orderBy('created_at')->limit(300)->get();
            foreach ($pagos as $p) $filas->put($p->id, $this->filaPago($p) + ['cuenta' => $c->nombre]);
        }
        return $filas->values();
    }

    /** Los extractos subidos de una cuenta. */
    public function extractos(int $id)
    {
        $this->autorizar();
        return ExtractoBancario::with('subidoPor:id,nombre')->where('cuenta_bancaria_id', $id)->latest()->limit(50)->get()
            ->map(fn ($e) => [
                'id' => $e->id, 'archivo' => $e->archivo, 'desde' => $e->desde?->toDateString(), 'hasta' => $e->hasta?->toDateString(),
                'lineas' => $e->lineas, 'repetidas' => $e->repetidas, 'subido_por' => $e->subidoPor?->nombre,
                'fecha' => $e->created_at?->toIso8601String(),
            ]);
    }
}
