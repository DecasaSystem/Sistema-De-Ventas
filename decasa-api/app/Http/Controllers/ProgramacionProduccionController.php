<?php

namespace App\Http\Controllers;

use App\Events\ProduccionActualizada;
use App\Models\Produccion;
use App\Models\ProgramacionProduccion;
use App\Services\Produccion\ProgramacionDelTaller;
use App\Services\RangoFechas;
use App\Support\CalendarioNegocio;
use App\Support\TextoPdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Programación de producción (usuario, 2026-12-22): ver el plan del taller por
 * semana, arrancar antes, mover fechas, cambiar a quién se le asigna, quitar y
 * sacar la hoja para la pared del taller. Las piezas se programan desde
 * Producir (ProduccionController::producir con `programar`).
 *
 * La ve quien ve Producción; la cambia quien gestiona el taller.
 */
class ProgramacionProduccionController extends Controller
{
    private function puedeVer(Request $r): void
    {
        $u = $r->user();
        abort_unless($u->veProduccion() || $u->gestionaProduccion(), 403, 'No autorizado.');
        abort_unless(ProgramacionDelTaller::hayEsquema(), 422, 'Falta actualizar la base para programar la producción.');
    }

    private function puedeCambiar(Request $r): void
    {
        $this->puedeVer($r);
        abort_unless($r->user()->gestionaProduccion(), 403, 'Programar el taller lo hace quien gestiona Producción.');
    }

    /**
     * GET /produccion/programaciones?desde=&hasta=
     * Las que tocan esas fechas (de entrada, la semana de hoy), con sus piezas.
     * Con ?abiertas=1, solo la lista corta de las que no han terminado, para
     * escoger a cuál agregar desde Producir.
     */
    public function index(Request $request)
    {
        $this->puedeVer($request);
        $hoy = RangoFechas::hoyTexto();

        if ($request->boolean('abiertas')) {
            return response()->json(
                ProgramacionProduccion::whereDate('hasta', '>=', $hoy)
                    ->withCount(['piezas' => fn ($q) => $q->where('estado', '!=', 'cancelado')])
                    ->orderBy('desde')->limit(30)->get()
                    ->map(fn (ProgramacionProduccion $p) => [
                        'id'        => $p->id,
                        'titulo'    => $p->titulo(),
                        'desde'     => $p->desde->toDateString(),
                        'hasta'     => $p->hasta->toDateString(),
                        'productos' => $p->piezas_count,
                    ])->values()
            );
        }

        $data = $request->validate([
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date',
        ]);
        $lunes = CarbonImmutable::parse($hoy)->startOfWeek(CarbonImmutable::MONDAY);
        $desde = substr($data['desde'] ?? $lunes->toDateString(), 0, 10);
        $hasta = substr($data['hasta'] ?? CarbonImmutable::parse($desde)->addDays(6)->toDateString(), 0, 10);

        $lista = ProgramacionProduccion::with('creador:id,nombre')
            ->whereDate('desde', '<=', $hasta)
            ->whereDate('hasta', '>=', $desde)
            ->orderBy('desde')->orderBy('id')
            ->get()
            ->map(fn ($p) => ProgramacionDelTaller::detalle($p))
            ->values();

        return response()->json([
            'desde'          => $desde,
            'hasta'          => $hasta,
            'dias_cerrados'  => CalendarioNegocio::cerradosEntre($desde, $hasta),
            'programaciones' => $lista,
        ]);
    }

    /** GET /produccion/programaciones/{id} */
    public function show(Request $request, int $id)
    {
        $this->puedeVer($request);

        return response()->json(ProgramacionDelTaller::detalle(ProgramacionProduccion::findOrFail($id)));
    }

    /**
     * PATCH /produccion/programaciones/{id}
     * Nombre, notas y fechas. Si se corre el principio, lo que todavía espera
     * se corre los mismos días (programaron la semana que viene en vez de
     * esta); lo que ya arrancó no se mueve.
     */
    public function update(Request $request, int $id)
    {
        $this->puedeCambiar($request);
        $prog = ProgramacionProduccion::findOrFail($id);

        $data = $request->validate([
            'nombre' => 'nullable|string|max:120',
            'notas'  => 'nullable|string|max:1000',
            'desde'  => 'nullable|date',
            'hasta'  => 'nullable|date',
            CalendarioNegocio::AUN_CERRADO => 'nullable|boolean',
        ]);

        $hoy      = RangoFechas::hoyTexto();
        $desdeAnt = $prog->desde->toDateString();
        $desde    = substr($data['desde'] ?? $desdeAnt, 0, 10);
        $hasta    = substr($data['hasta'] ?? $prog->hasta->toDateString(), 0, 10);
        $corre    = (int) CarbonImmutable::parse($desdeAnt)->diffInDays(CarbonImmutable::parse($desde), false);

        if ($hasta < $desde) abort(422, 'El final de la programación va después del principio.');
        if ($corre !== 0 && $desde < $hoy) abort(422, 'La programación no puede pasar a un día que ya pasó.');
        if (CarbonImmutable::parse($desde)->diffInDays(CarbonImmutable::parse($hasta)) > 31) {
            abort(422, 'Una programación cubre como mucho un mes.');
        }

        DB::transaction(function () use ($prog, $data, $desde, $hasta, $corre, $hoy) {
            $esperan = $prog->piezas()->get()->filter(fn (Produccion $p) => $p->esperaSuDia());

            foreach ($esperan as $p) {
                $nueva = CarbonImmutable::parse($p->programada_para->toDateString())->addDays($corre)->toDateString();
                // Lo que se queda por fuera del nuevo rango cae en su borde.
                $nueva = min(max($nueva, $desde, $hoy), $hasta);
                if ($nueva !== $p->programada_para->toDateString()) {
                    CalendarioNegocio::frenarSiCerrado($nueva, null, 'desde', (bool) ($data[CalendarioNegocio::AUN_CERRADO] ?? false), 'Lo programado caería un día');
                    $p->update(['programada_para' => $nueva, 'fecha_inicio' => $nueva]);
                }
            }

            $prog->update([
                'desde'  => $desde,
                'hasta'  => $hasta,
                'nombre' => array_key_exists('nombre', $data) ? (trim((string) $data['nombre']) ?: null) : $prog->nombre,
                'notas'  => array_key_exists('notas', $data) ? (trim((string) $data['notas']) ?: null) : $prog->notas,
            ]);
        });

        // Si quedó algo para hoy (se movió a hoy), arranca ya.
        ProgramacionDelTaller::arrancarLasDeHoy();

        return response()->json(ProgramacionDelTaller::detalle($prog->fresh()));
    }

    /**
     * DELETE /produccion/programaciones/{id}
     * Se quita lo que todavía espera (se cancela: la tela, los materiales y el
     * prefabricado apartados vuelven). Si algo ya arrancó, la programación se
     * queda para que siga viéndose eso.
     */
    public function destroy(Request $request, int $id)
    {
        $this->puedeCambiar($request);
        $prog = ProgramacionProduccion::findOrFail($id);

        $canceladas = 0;
        DB::transaction(function () use ($prog, &$canceladas) {
            foreach ($prog->piezas()->get() as $p) {
                if ($p->esperaSuDia()) {
                    $p->update(['estado' => 'cancelado']);
                    $canceladas++;
                }
            }
            $siguen = $prog->piezas()->where('estado', '!=', 'cancelado')->exists();
            if (! $siguen) {
                $prog->piezas()->update(['programacion_id' => null]);
                $prog->delete();
            }
        });

        return response()->json([
            'message'    => $canceladas ? "Se quitó lo que no había arrancado ($canceladas)." : 'Listo.',
            'canceladas' => $canceladas,
            'borrada'    => ! ProgramacionProduccion::whereKey($id)->exists(),
        ]);
    }

    /** POST /produccion/programaciones/{id}/arrancar — todo lo que espera, ya. */
    public function arrancarTodo(Request $request, int $id)
    {
        $this->puedeCambiar($request);
        $prog = ProgramacionProduccion::findOrFail($id);

        $n = 0;
        foreach ($prog->piezas()->orderBy('programada_para')->orderBy('id')->get() as $p) {
            if (ProgramacionDelTaller::arrancar($p, $request->user())) $n++;
        }

        return response()->json([
            'message'      => $n ? "Arrancaron $n en el taller." : 'No había nada esperando con pasos.',
            'arrancadas'   => $n,
            'programacion' => ProgramacionDelTaller::detalle($prog->fresh()),
        ]);
    }

    /** POST /produccion/{id}/arrancar-programada — esta pieza, ya. */
    public function arrancarPieza(Request $request, int $id)
    {
        $this->puedeCambiar($request);
        $p = Produccion::findOrFail($id);
        abort_unless($p->esperaSuDia(), 422, 'Esta pieza no está esperando su día.');

        $ok = ProgramacionDelTaller::arrancar($p, $request->user());

        return response()->json([
            'message'    => $ok ? 'Arrancó en el taller.' : 'No tiene pasos: quedó pendiente para armárselos desde Producción.',
            'arrancada'  => $ok,
            'produccion' => $p->fresh(),
        ]);
    }

    /**
     * PATCH /produccion/{id}/programa
     * Cambiar el día, a quién se le asigna cada paso, los pasos o a qué
     * programación va una pieza que todavía espera. Una que ya arrancó solo
     * cambia sus asignados en lo que le falta (como "Asignar" del tablero).
     */
    public function cambiarPieza(Request $request, int $id)
    {
        $this->puedeCambiar($request);
        $p = Produccion::findOrFail($id);
        abort_unless($p->programacion_id, 422, 'Esta pieza no está programada.');

        $data = $request->validate([
            'arranca_el'            => 'nullable|date',
            'programacion_id'       => 'nullable|integer|exists:programaciones_produccion,id',
            'pasos'                 => 'nullable|array',
            'pasos.*.tipo_proceso'  => 'required|exists:tipos_proceso,clave',
            'pasos.*.orden'         => 'required|integer|min:1',
            'asignados'             => 'nullable|array',
            'asignados.*'           => 'nullable|array',
            'asignados.*.*'         => 'integer',
            CalendarioNegocio::AUN_CERRADO => 'nullable|boolean',
        ]);

        $plan = $p->plan ?? [];

        if (! $p->esperaSuDia()) {
            // Ya arrancó: solo quién hace lo que falta.
            if (array_key_exists('asignados', $data)) {
                $pasos = $p->pasos()->whereIn('estado', ['pendiente', 'en_proceso'])->get(['tipo_proceso'])
                    ->map(fn ($x) => ['tipo_proceso' => $x->tipo_proceso])->all();
                $asignados = ProgramacionDelTaller::limpiarAsignados($data['asignados'] ?? [], $pasos);
                ProgramacionDelTaller::aplicarAsignados($p, $asignados, $request->user()->id);
                $p->update(['plan' => array_merge($plan, ['asignados' => $asignados + ($plan['asignados'] ?? [])])]);
            }

            return response()->json(ProgramacionDelTaller::detalle($p->programacion()->first()));
        }

        $prog = isset($data['programacion_id']) ? ProgramacionProduccion::findOrFail($data['programacion_id']) : $p->programacion()->first();
        $arranca = substr($data['arranca_el'] ?? $p->programada_para->toDateString(), 0, 10);
        // Si se pasa a otra programación sin decir el día, su primer día que no haya pasado.
        if (isset($data['programacion_id']) && empty($data['arranca_el'])) {
            $arranca = max($prog->desde->toDateString(), RangoFechas::hoyTexto());
        }

        [, $arranca] = ProgramacionDelTaller::resolver([
            'programacion_id'              => $prog->id,
            'arranca_el'                   => $arranca,
            CalendarioNegocio::AUN_CERRADO => (bool) ($data[CalendarioNegocio::AUN_CERRADO] ?? false),
        ], $request->user());

        $pasos = array_key_exists('pasos', $data) ? array_values($data['pasos'] ?? []) : ($plan['pasos'] ?? []);
        $asignados = array_key_exists('asignados', $data)
            ? ProgramacionDelTaller::limpiarAsignados($data['asignados'] ?? [], $pasos)
            : ProgramacionDelTaller::limpiarAsignados($plan['asignados'] ?? [], $pasos);

        $antes = $plan['asignados'] ?? [];
        $p->update([
            'programacion_id' => $prog->id,
            'programada_para' => $arranca,
            'fecha_inicio'    => $arranca,
            'plan'            => array_filter(['pasos' => $pasos, 'asignados' => $asignados ?: null], fn ($v) => $v !== null),
        ]);

        // A quien se le agregó algo, se le avisa; a los de antes no se les repite.
        $nuevos = [];
        foreach ($asignados as $clave => $ids) {
            $ya = $antes[$clave] ?? [];
            $mas = array_values(array_diff($ids, $ya));
            if ($mas) $nuevos[$clave] = $mas;
        }
        ProgramacionDelTaller::avisarAsignados($p, $nuevos, $p->productoNombre() ?? 'Producto', $arranca);

        // Movida a hoy: arranca ya.
        if ($arranca <= RangoFechas::hoyTexto()) {
            ProgramacionDelTaller::arrancar($p, $request->user());
        }
        try { event(new ProduccionActualizada($p->id, null, $p->fresh()->estado)); } catch (\Throwable) {}

        return response()->json(ProgramacionDelTaller::detalle($prog->fresh()));
    }

    /** GET /produccion/programaciones/{id}/pdf — la hoja para la pared del taller (sin plata). */
    public function pdf(Request $request, int $id)
    {
        $this->puedeVer($request);
        $doc = ProgramacionDelTaller::detalle(ProgramacionProduccion::findOrFail($id));

        $pdf = TextoPdf::vista('pdf.programacion_produccion', ['prog' => $doc]);
        $pdf->setPaper('letter');

        return $pdf->download('Programacion ' . $doc['desde'] . '.pdf');
    }
}
