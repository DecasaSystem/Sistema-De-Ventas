<?php

namespace App\Http\Controllers;

use App\Models\Orden;
use App\Models\Usuario;
use App\Models\Visita;
use App\Services\NotificacionService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Citas → Visitas: visitas y tareas que alguien le asigna a otra persona.
 *
 * Pedido del usuario (2026-11-30): "hay una persona que va a las casas de los
 * clientes a cotizar restauraciones y los vendedores le asignan esas visitas".
 * Quien asigna puede ser cualquiera (vendedor a vendedor, supervisor a quien
 * sea) y a cualquiera activo que use el programa (tiene que entrar a marcarla).
 * No es una cita con hora fija: la fecha y la hora son opcionales. Sale en el
 * calendario de Citas y, cuando la persona la hace, la marca realizada o no
 * realizada y escribe qué pasó (la razón es obligatoria si no se hizo).
 *
 * Se puede ligar a una orden por su número ("R-1098", "#2567"), opcional.
 */
class VisitaController extends Controller
{
    private const CON = [
        'asignadoA:id,nombre', 'asignadoPor:id,nombre', 'cerradaPor:id,nombre', 'tienda:id,nombre',
        // Columnas que arman `referencia` (es un accesor: nunca ponerla en el select).
        'orden:id,numero_orden,serie,serie_numero,numero_anulado,cotizacion_numero,estado',
    ];

    // GET /api/visitas?ver=mias|todas
    // mias (por defecto): las que me asignaron y las que yo asigné.
    // todas: solo supervisores. Lo pendiente sale entero; lo cerrado, los últimos 90 días.
    public function index(Request $request)
    {
        $yo  = $request->user();
        $ver = $request->query('ver') === 'todas' && $yo->rol === 'supervisor' ? 'todas' : 'mias';

        $q = Visita::with(self::CON);
        if ($ver === 'mias') {
            $q->where(fn ($w) => $w->where('asignado_a_id', $yo->id)->orWhere('asignado_por_id', $yo->id));
        }
        $q->where(fn ($w) => $w->where('estado', 'pendiente')
            ->orWhere('updated_at', '>=', now()->subDays(90)));

        $visitas = $q->orderByRaw('fecha IS NULL')->orderBy('fecha')->orderBy('hora')->orderByDesc('id')
            ->limit(400)->get();

        return response()->json($visitas->map(fn ($v) => $this->json($v)));
    }

    // GET /api/visitas/pendientes/cuantas — el numerito de Citas en el Inicio.
    public function cuantasPendientes(Request $request)
    {
        $n = Visita::where('asignado_a_id', $request->user()->id)->where('estado', 'pendiente')->count();
        return response()->json(['cuantas' => $n]);
    }

    // GET /api/visitas/personas — a quién se le puede asignar: cualquiera activo que use el programa.
    public function personas()
    {
        $gente = Usuario::where('activo', true)->usaElPrograma()
            ->with('tiendaDefault:id,nombre')
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'rol', 'tienda_default_id']);

        return response()->json($gente->map(fn ($u) => [
            'id' => $u->id, 'nombre' => $u->nombre, 'rol' => $u->rol,
            'tienda' => $u->tiendaDefault?->nombre,
        ]));
    }

    // POST /api/visitas
    public function store(Request $request)
    {
        $yo   = $request->user();
        $data = $this->validar($request, true);

        // Un día que no se trabaja (domingo, festivo, día especial): se pregunta antes.
        \App\Support\CalendarioNegocio::frenarSiCerrado($data['fecha'] ?? null, null, 'fecha', $request->boolean(\App\Support\CalendarioNegocio::AUN_CERRADO));

        $asignado = $this->asignable($data['asignado_a_id']);
        $ordenId  = $this->ordenDe($data['orden'] ?? null);

        $visita = Visita::create([
            'tipo'            => $data['tipo'] ?? 'visita',
            'titulo'          => $data['titulo'],
            'detalle'         => $data['detalle'] ?? null,
            'asignado_a_id'   => $asignado->id,
            'asignado_por_id' => $yo->id,
            'tienda_id'       => $yo->tienda_default_id ?? null,
            'nombre_cliente'  => $data['nombre_cliente'] ?? null,
            'telefono'        => $data['telefono'] ?? null,
            'direccion'       => $data['direccion'] ?? null,
            'fecha'           => $data['fecha'] ?? null,
            'hora'            => $data['hora'] ?? null,
            'orden_id'        => $ordenId,
            'estado'          => 'pendiente',
        ]);

        if ($asignado->id !== $yo->id) {
            $this->avisarAsignada($visita, $yo);
        }

        return response()->json($this->json($visita->load(self::CON)), 201);
    }

    // PATCH /api/visitas/{id} — corregir datos, cambiar la fecha o reasignar.
    // Mientras esté pendiente: quien la asignó, a quien se la asignaron o un supervisor.
    public function update(Request $request, $id)
    {
        $yo     = $request->user();
        $visita = Visita::findOrFail($id);

        if (! $visita->laPuedeVer($yo)) {
            return response()->json(['message' => 'No puedes cambiar esta visita.'], 403);
        }
        if (! $visita->estaPendiente()) {
            return response()->json(['message' => 'La visita ya se cerró: no se puede cambiar.'], 422);
        }

        $data = $this->validar($request, false);

        if (! empty($data['fecha']) && substr($data['fecha'], 0, 10) !== $visita->fecha?->toDateString()) {
            \App\Support\CalendarioNegocio::frenarSiCerrado($data['fecha'], null, 'fecha', $request->boolean(\App\Support\CalendarioNegocio::AUN_CERRADO));
        }

        $antes = $visita->asignado_a_id;
        if (array_key_exists('asignado_a_id', $data)) {
            $data['asignado_a_id'] = $this->asignable($data['asignado_a_id'])->id;
        }
        if (array_key_exists('orden', $data)) {
            $data['orden_id'] = $this->ordenDe($data['orden']);
            unset($data['orden']);
        }

        $visita->update($data);

        // Reasignada: le llega a la persona nueva y a la que ya no la tiene.
        if ((int) $visita->asignado_a_id !== (int) $antes) {
            if ((int) $visita->asignado_a_id !== (int) $yo->id) {
                $this->avisarAsignada($visita, $yo);
            }
            if ((int) $antes !== (int) $yo->id) {
                NotificacionService::crear(
                    'visita_cambio',
                    '↪️ Visita reasignada — ' . $this->quien($visita),
                    "{$yo->nombre} se la pasó a " . ($visita->asignadoA()->value('nombre') ?? 'otra persona') . ": {$visita->titulo}",
                    ['visita_id' => $visita->id],
                    (int) $antes,
                );
            }
        }

        return response()->json($this->json($visita->load(self::CON)));
    }

    // POST /api/visitas/{id}/cerrar — realizada o no realizada, con qué pasó.
    public function cerrar(Request $request, $id)
    {
        $yo     = $request->user();
        $visita = Visita::findOrFail($id);

        if (! $visita->laPuedeCerrar($yo)) {
            return response()->json(['message' => 'Solo la persona a la que se le asignó la puede marcar.'], 403);
        }
        if (! $visita->estaPendiente()) {
            return response()->json(['message' => 'Esta visita ya estaba cerrada.'], 422);
        }

        $data = $request->validate([
            'estado'    => 'required|in:realizada,no_realizada',
            'resultado' => 'required_if:estado,no_realizada|nullable|string|max:2000',
            'orden'     => 'nullable|string|max:30',
        ], [
            'resultado.required_if' => 'Escribe por qué no se realizó.',
        ]);

        $cambios = [
            'estado'         => $data['estado'],
            'resultado'      => $data['resultado'] ?? null,
            'cerrada_at'     => now(),
            'cerrada_por_id' => $yo->id,
        ];
        // La orden que salió de la visita (la restauración que se vendió).
        if (! empty($data['orden'])) {
            $cambios['orden_id'] = $this->ordenDe($data['orden']);
        }
        $visita->update($cambios);

        // A quien la asignó le llega cómo terminó.
        if ($visita->asignado_por_id && (int) $visita->asignado_por_id !== (int) $yo->id) {
            $hecha = $data['estado'] === 'realizada';
            NotificacionService::crear(
                'visita_cerrada',
                ($hecha ? '✅ Visita realizada — ' : '❌ Visita no realizada — ') . $this->quien($visita),
                "{$yo->nombre}: " . ($visita->resultado ?: $visita->titulo),
                ['visita_id' => $visita->id],
                (int) $visita->asignado_por_id,
            );
        }

        return response()->json($this->json($visita->load(self::CON)));
    }

    // POST /api/visitas/{id}/cancelar — ya no hace falta. Quien la asignó o un supervisor.
    public function cancelar(Request $request, $id)
    {
        $yo     = $request->user();
        $visita = Visita::findOrFail($id);

        if (! $visita->laPuedeCancelar($yo)) {
            return response()->json(['message' => 'Solo quien la asignó la puede cancelar.'], 403);
        }
        if (! $visita->estaPendiente()) {
            return response()->json(['message' => 'Esta visita ya estaba cerrada.'], 422);
        }

        $data = $request->validate(['motivo' => 'nullable|string|max:1000']);

        $visita->update([
            'estado'         => 'cancelada',
            'resultado'      => $data['motivo'] ?? null,
            'cerrada_at'     => now(),
            'cerrada_por_id' => $yo->id,
        ]);

        if ((int) $visita->asignado_a_id !== (int) $yo->id) {
            NotificacionService::crear(
                'visita_cambio',
                '🚫 Visita cancelada — ' . $this->quien($visita),
                "{$yo->nombre} canceló: {$visita->titulo}" . (! empty($data['motivo']) ? " ({$data['motivo']})" : ''),
                ['visita_id' => $visita->id],
                (int) $visita->asignado_a_id,
            );
        }

        return response()->json($this->json($visita->load(self::CON)));
    }

    // ── Ayudas ──────────────────────────────────────────────────────────────

    private function validar(Request $request, bool $creando): array
    {
        $req = $creando ? 'required' : 'sometimes|required';
        $opc = $creando ? 'nullable' : 'sometimes|nullable';

        return $request->validate([
            'tipo'           => "$opc|in:visita,tarea",
            'titulo'         => "$req|string|max:200",
            'detalle'        => "$opc|string|max:2000",
            'asignado_a_id'  => "$req|integer",
            'nombre_cliente' => "$opc|string|max:200",
            'telefono'       => "$opc|string|max:30",
            'direccion'      => "$opc|string|max:300",
            'fecha'          => "$opc|date",
            // Con regex la regla va en lista (el | de la expresión la partiría).
            'hora'           => [...explode('|', $opc), 'regex:/^\d{1,2}:\d{2}$/'],
            'orden'          => "$opc|string|max:30",
        ], [
            'titulo.required'        => 'Escribe qué hay que hacer.',
            'asignado_a_id.required' => 'Escoge a quién se le asigna.',
            'hora.regex'             => 'La hora no es válida.',
        ]);
    }

    /** Solo a alguien activo que entre al programa: si no, nunca la vería ni la podría marcar. */
    private function asignable($id): Usuario
    {
        $u = Usuario::where('id', $id)->where('activo', true)->usaElPrograma()->first();
        if (! $u) {
            throw ValidationException::withMessages([
                'asignado_a_id' => 'Esa persona no está activa o no usa el programa.',
            ]);
        }
        return $u;
    }

    /**
     * La orden por su número tal como se dice: "R-1098", "FV2-45", "#2567" o "2567".
     * Vacío = sin orden. Si no existe, se dice (mejor que guardar nada en silencio).
     * Con dos órdenes del mismo número (Armenia y Pereira llevan consecutivos
     * distintos), la más reciente.
     */
    private function ordenDe(?string $texto): ?int
    {
        $t = strtoupper(trim(ltrim(trim((string) $texto), '#')));
        if ($t === '') return null;

        $q = Orden::query();
        if (preg_match('/^([A-Z0-9]+)\s*-\s*(\d+)$/', $t, $m) && ! ctype_digit($m[1])) {
            $q->where('serie', $m[1])->where('serie_numero', (int) $m[2]);
        } elseif (ctype_digit($t)) {
            $q->where('numero_orden', (int) $t)->whereNull('serie');
        } else {
            $q->whereRaw('1 = 0');
        }

        $id = $q->orderByDesc('id')->value('id');
        if (! $id) {
            throw ValidationException::withMessages(['orden' => "No encontré la orden {$texto}."]);
        }
        return (int) $id;
    }

    private function avisarAsignada(Visita $visita, Usuario $quien): void
    {
        $cuando = $visita->fecha ? ' · ' . $this->fechaTexto($visita) : '';
        NotificacionService::crear(
            'visita_asignada',
            ($visita->tipo === 'tarea' ? '📋 Tarea asignada — ' : '📍 Visita asignada — ') . $this->quien($visita),
            "{$quien->nombre} te asignó: {$visita->titulo}{$cuando}",
            ['visita_id' => $visita->id],
            (int) $visita->asignado_a_id,
        );
    }

    private function quien(Visita $v): string
    {
        return $v->nombre_cliente ?: $v->titulo;
    }

    private function fechaTexto(Visita $v): string
    {
        $meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        $f = Carbon::parse($v->fecha);
        return "{$f->day} {$meses[$f->month - 1]}" . ($v->hora ? " a las {$v->hora}" : '');
    }

    private function json(Visita $v): array
    {
        // Solo id y número de la orden: la orden entera trae sus $appends y
        // datos que quien hace la visita no necesariamente puede ver.
        $orden = $v->orden ? ['id' => $v->orden->id, 'referencia' => $v->orden->referencia] : null;
        $a = $v->unsetRelation('orden')->toArray();
        $a['orden'] = $orden;
        return $a;
    }
}
