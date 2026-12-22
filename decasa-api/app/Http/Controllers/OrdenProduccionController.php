<?php

namespace App\Http\Controllers;

use App\Models\Produccion;
use App\Services\Produccion\OrdenDeProduccion;
use App\Services\RangoFechas;
use App\Support\TextoPdf;
use Illuminate\Http\Request;

/**
 * La orden de producción de cada pieza del taller, lo que de verdad se gastó y el costo real
 * contra el estimado (auditoría ERP, Fase 2 paso 3; usuario 2026-12-22). La regla vive en
 * App\Services\Produccion\OrdenDeProduccion; aquí solo se valida quién y se responde.
 */
class OrdenProduccionController extends Controller
{
    /** GET /api/produccion/{id}/orden-produccion */
    public function show(Request $request, int $id)
    {
        $u = $request->user();
        abort_unless($u->puede('produccion.ver') || $u->puede('produccion.manejar') || $u->puede('produccion.ver_costo'), 403,
            'No tienes acceso al taller.');

        return response()->json(OrdenDeProduccion::documento(Produccion::findOrFail($id), $u->puede('produccion.ver_costo')));
    }

    /** GET /api/produccion/{id}/orden-produccion/pdf — la hoja para imprimir (sin plata). */
    public function pdf(Request $request, int $id)
    {
        $u = $request->user();
        abort_unless($u->puede('produccion.ver') || $u->puede('produccion.manejar') || $u->puede('produccion.ver_costo'), 403,
            'No tienes acceso al taller.');

        $doc = OrdenDeProduccion::documento(Produccion::findOrFail($id), false);
        $pdf = TextoPdf::vista('pdf.orden_produccion', ['op' => $doc]);
        $pdf->setPaper('letter');

        return $pdf->download($doc['referencia'] . '.pdf');
    }

    /** POST /api/produccion/{id}/consumo — lo que de verdad se gastó. */
    public function consumo(Request $request, int $id)
    {
        abort_unless($request->user()->puede('produccion.consumo'), 403, 'No puedes anotar lo que se gastó en el taller.');

        $data = $request->validate([
            'lineas'               => 'present|array|max:80',
            'lineas.*.material_id' => 'nullable|integer',
            'lineas.*.descripcion' => 'nullable|string|max:150',
            'lineas.*.cantidad'    => 'required|numeric|min:0|max:100000',
        ], [
            'lineas.*.cantidad.required' => 'Falta la cantidad de un renglón.',
        ]);

        OrdenDeProduccion::confirmarConsumo(Produccion::findOrFail($id), $data['lineas'], $request->user());

        return $this->show($request, $id);
    }

    /** GET /api/produccion/materiales — los materiales de Costos para agregar a lo gastado (sin precios). */
    public function materiales(Request $request)
    {
        abort_unless($request->user()->puede('produccion.consumo'), 403, 'No puedes anotar lo que se gastó en el taller.');
        $cols = ['id', 'nombre', 'unidad'];
        if (\App\Support\Esquema::columna('materiales', 'lleva_existencias')) $cols[] = 'lleva_existencias';
        $q = \Illuminate\Support\Facades\DB::table('materiales')->orderBy('nombre');
        if (\App\Support\Esquema::columna('materiales', 'activo')) $q->where('activo', true);
        if (\App\Support\Esquema::columna('materiales', 'archivado_at')) $q->whereNull('archivado_at');

        return response()->json($q->get($cols)->map(fn ($m) => [
            'id' => (int) $m->id, 'nombre' => $m->nombre, 'unidad' => $m->unidad, 'lleva_existencias' => (bool) ($m->lleva_existencias ?? false),
        ]));
    }

    /** GET /api/costos/costo-real?desde&hasta — costo real contra estimado. */
    public function informe(Request $request)
    {
        abort_unless($request->user()->puede('produccion.ver_costo'), 403, 'Solo quien maneja Costos ve el costo real.');

        $data = $request->validate(['desde' => 'nullable|date', 'hasta' => 'nullable|date']);
        $hasta = $data['hasta'] ?? RangoFechas::hoyTexto();
        $desde = $data['desde'] ?? RangoFechas::hoy()->subDays(90)->toDateString();

        return response()->json(OrdenDeProduccion::informe($desde, $hasta) + [
            'puede_ajustar' => $request->user()->rol === 'supervisor',
        ]);
    }

    /** PUT /api/costos/costo-real/ajustes — desde qué % se avisa (supervisor). */
    public function guardarAjustes(Request $request)
    {
        abort_unless($request->user()->rol === 'supervisor', 403, 'Solo un supervisor cambia desde cuándo se avisa.');
        $data = $request->validate(['alerta_pct' => 'required|numeric|min:0|max:500']);
        OrdenDeProduccion::guardarAlertaPct((float) $data['alerta_pct']);

        return response()->json(['alerta_pct' => OrdenDeProduccion::alertaPct()]);
    }
}
