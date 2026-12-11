<?php

namespace App\Http\Controllers;

use App\Models\DiaEspecial;
use App\Services\RangoFechas;
use App\Support\SedesYHorario;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Gestión → Ajustes → Días especiales: el 24 y el 31 de diciembre, un
 * inventario, un cierre por obra. Una sede o todas; cerrado o con otro
 * horario. Lo leen Herramientas (texto del horario y tarjeta de cada sede) y
 * los agentes de chat, directo de la base. Los festivos no se cargan aquí.
 *
 * Solo supervisor (la ruta va con `role:supervisor`).
 */
class DiaEspecialController extends Controller
{
    /** GET /api/dias-especiales — de los últimos 7 días en adelante. */
    public function index()
    {
        $desde = RangoFechas::hoy()->subDays(7)->toDateString();

        return response()->json(
            DiaEspecial::with('tienda:id,nombre,nombre_publico')
                ->whereDate('fecha', '>=', $desde)
                ->orderBy('fecha')->orderBy('id')
                ->get()
        );
    }

    /** POST /api/dias-especiales */
    public function store(Request $request)
    {
        $data = $this->validar($request);

        return response()->json(DiaEspecial::create($data)->load('tienda:id,nombre,nombre_publico'), 201);
    }

    /** PATCH /api/dias-especiales/{id} */
    public function update(Request $request, int $id)
    {
        $dia  = DiaEspecial::findOrFail($id);
        $data = $this->validar($request, $dia);
        $dia->update($data);

        return response()->json($dia->fresh()->load('tienda:id,nombre,nombre_publico'));
    }

    /** DELETE /api/dias-especiales/{id} */
    public function destroy(int $id)
    {
        DiaEspecial::findOrFail($id)->delete();

        return response()->json(['ok' => true]);
    }

    private function validar(Request $request, ?DiaEspecial $actual = null): array
    {
        $data = $request->validate([
            'fecha'     => 'required|date_format:Y-m-d',
            'tienda_id' => 'nullable|integer|exists:tiendas,id',
            'cerrado'   => 'required|boolean',
            'abre'      => 'nullable|string|max:5',
            'cierra'    => 'nullable|string|max:5',
            'nota'      => 'nullable|string|max:200',
        ], [
            'fecha.required' => 'Escoge el día.',
        ]);

        $data['tienda_id'] = $data['tienda_id'] ?? null;
        $data['nota']      = trim((string) ($data['nota'] ?? '')) ?: null;

        if ($data['cerrado']) {
            $data['abre'] = $data['cierra'] = null;
        } else {
            $abre   = SedesYHorario::hora($data['abre'] ?? null);
            $cierra = SedesYHorario::hora($data['cierra'] ?? null);
            $errores = [];
            if ($abre === null)   $errores['abre']   = 'Pon la hora en que se abre ese día (HH:MM), o márcalo cerrado.';
            if ($cierra === null) $errores['cierra'] = 'Pon la hora en que se cierra ese día (HH:MM), o márcalo cerrado.';
            if (! $errores && $cierra <= $abre) $errores['cierra'] = 'La hora de cierre tiene que ser después de la de apertura.';
            if ($errores) throw ValidationException::withMessages($errores);
            $data['abre']   = $abre;
            $data['cierra'] = $cierra;
        }

        // Uno por día y por sede (o uno por día para todas). En MySQL dos NULL no
        // chocan en un índice único, así que se revisa aquí.
        $repetido = DiaEspecial::whereDate('fecha', $data['fecha'])
            ->when($data['tienda_id'], fn ($q, $t) => $q->where('tienda_id', $t), fn ($q) => $q->whereNull('tienda_id'))
            ->when($actual, fn ($q) => $q->where('id', '!=', $actual->id))
            ->exists();
        if ($repetido) {
            throw ValidationException::withMessages([
                'fecha' => $data['tienda_id']
                    ? 'Esa sede ya tiene un día especial esa fecha: edítalo.'
                    : 'Ya hay un día especial para todas las sedes esa fecha: edítalo.',
            ]);
        }

        return $data;
    }
}
