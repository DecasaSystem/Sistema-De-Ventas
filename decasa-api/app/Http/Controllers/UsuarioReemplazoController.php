<?php

namespace App\Http\Controllers;

use App\Models\Tienda;
use App\Models\TiendaAsesor;
use App\Models\TiendaReemplazo;
use App\Models\Usuario;
use App\Services\NotificacionService;
use App\Services\RangoFechas;
use App\Support\RangoDeUsuarios;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Trabajadores → ficha → "Va a reemplazar a alguien" (usuario, 2026-12-22).
 *
 * Antes, cuando alguien iba unos días a cubrir a otra tienda, había que
 * registrarlo en Bonificaciones → Reemplazos (que solo cambiaba la plata) y,
 * para que viera la otra tienda, cambiarle la sede de la ficha (que el
 * sistema toma como traslado definitivo) y acordarse de devolverla. Ahora se
 * registra una vez, aquí, con fechas:
 *
 *  - durante esas fechas trabaja con la tienda que cubre: sus órdenes, su
 *    inventario, Surtir y Traslado, su caja (Usuario::tiendaDeTrabajo), y
 *    sigue viendo, cobrando y editando las ventas suyas de siempre;
 *  - acepta lo que le mandaron a la persona que cubre (surtidos y traslados);
 *  - Bonificaciones lo cuenta solo: es el mismo renglón de Reemplazos y pasa
 *    por la misma puerta (ComisionController::registrarMovimiento), con sus
 *    mismas validaciones;
 *  - al día siguiente del regreso todo vuelve solo: no hay nada que devolver.
 *
 * Dos formas:
 *   reemplazo → cubre a alguien del equipo de esa tienda (cuenta en la
 *               bonificación, por días o por sus ventas según la regla);
 *   apoyo     → va a ayudar sin cubrir a nadie: solo cambia la tienda con la
 *               que trabaja; la bonificación no se toca.
 *
 * Lo registra quien puede administrar a esa persona en Trabajadores
 * (supervisor, con los rangos de RangoDeUsuarios).
 */
class UsuarioReemplazoController extends Controller
{
    /**
     * GET /usuarios/{id}/reemplazos
     * Lo de esta persona que sigue vigente o viene: lo que ella va a cubrir y
     * quién la cubre a ella. Más los últimos ya terminados, para tener a la mano.
     */
    public function index(int $id)
    {
        $usuario = Usuario::findOrFail($id);
        $hoy = RangoFechas::hoyTexto();

        $base = fn () => TiendaReemplazo::with(['tienda:id,nombre', 'usuario:id,nombre', 'reemplazaA:id,nombre'])
            ->where(fn ($q) => $q->where('usuario_id', $usuario->id)->orWhere('reemplaza_a_id', $usuario->id));

        $vigentes = $base()
            ->where(fn ($q) => $q->whereNull('hasta')->orWhereDate('hasta', '>=', $hoy))
            ->orderBy('desde')->get();

        $terminados = $base()
            ->whereDate('hasta', '<', $hoy)
            ->orderByDesc('hasta')->limit(5)->get();

        return response()->json([
            'vigentes'   => $vigentes->map(fn ($r) => $this->comoJson($r, $usuario->id, $hoy))->values(),
            'terminados' => $terminados->map(fn ($r) => $this->comoJson($r, $usuario->id, $hoy))->values(),
        ]);
    }

    /**
     * GET /usuarios/reemplazos/equipo?tienda_id=&desde=
     * A quiénes se puede cubrir en esa tienda: su equipo de bonificaciones el
     * mes en que empieza. Es la misma lista que exige registrarMovimiento.
     */
    public function equipo(Request $request)
    {
        $data = $request->validate([
            'tienda_id' => 'required|integer|exists:tiendas,id',
            'desde'     => 'nullable|date',
        ]);

        $mes = Carbon::parse($data['desde'] ?? RangoFechas::hoyTexto())->format('Y-m');
        $ids = collect(TiendaAsesor::vigentesEn($mes)[$data['tienda_id']] ?? [])
            ->pluck('vendedor_id')->map(fn ($v) => (int) $v)->all();

        return response()->json(
            Usuario::whereIn('id', $ids ?: [0])->orderBy('nombre')->get(['id', 'nombre'])
        );
    }

    /** POST /usuarios/{id}/reemplazos */
    public function store(Request $request, int $id)
    {
        $usuario = Usuario::findOrFail($id);
        if ($porQue = $this->porQueNo($request->user(), $usuario)) {
            return response()->json(['message' => $porQue], 403);
        }

        $data = $request->validate([
            'tipo'           => 'required|in:' . TiendaReemplazo::REEMPLAZO . ',' . TiendaReemplazo::APOYO,
            'tienda_id'      => 'required|integer|exists:tiendas,id',
            'reemplaza_a_id' => 'nullable|required_if:tipo,' . TiendaReemplazo::REEMPLAZO . '|integer|exists:usuarios,id',
            'desde'          => 'required|date',
            // Con fecha de regreso siempre: sin ella la persona se queda en la
            // otra tienda hasta que alguien se acuerde. Se puede alargar.
            'hasta'          => 'required|date|after_or_equal:desde',
            'nota'           => 'nullable|string|max:200',
        ], [
            'reemplaza_a_id.required_if' => 'Escoge a quién va a cubrir.',
            'hasta.required'             => 'Pon hasta cuándo va. Si se alarga, se cambia después.',
            'hasta.after_or_equal'       => 'El regreso no puede ser antes de que empiece.',
        ]);

        $tienda = Tienda::find($data['tienda_id']);
        if (! $tienda->activa || $tienda->es_independientes) {
            return response()->json(['message' => 'Esa tienda no está abierta.'], 422);
        }
        if ((int) $data['tienda_id'] === (int) $usuario->tienda_default_id) {
            return response()->json(['message' => 'Esa ya es su tienda. Escoge la tienda a la que va.'], 422);
        }
        if ($data['tipo'] === TiendaReemplazo::REEMPLAZO && (int) $data['reemplaza_a_id'] === (int) $usuario->id) {
            return response()->json(['message' => 'No se puede cubrir a sí mismo.'], 422);
        }

        $resultado = ComisionController::registrarMovimiento([
            'tienda_id'      => (int) $data['tienda_id'],
            'tipo'           => $data['tipo'],
            'usuario_id'     => $usuario->id,
            'reemplaza_a_id' => $data['reemplaza_a_id'] ?? null,
            'desde'          => $data['desde'],
            'hasta'          => $data['hasta'],
            'nota'           => $data['nota'] ?? null,
        ]);
        if (is_string($resultado)) {
            // El mensaje de Bonificaciones habla de traslados; aquí lo que
            // sirve es decir que puede ir de apoyo.
            if ($data['tipo'] === TiendaReemplazo::REEMPLAZO && str_starts_with($resultado, 'A quien se reemplaza')) {
                $resultado = 'A quien se cubre tiene que ser del equipo de bonificaciones de esa tienda ese mes. '
                    . 'Si solo va a ayudar sin cubrir a nadie, escoge "Va a apoyar".';
            }
            return response()->json(['message' => $resultado], 422);
        }

        $this->avisar($resultado->load('tienda:id,nombre', 'reemplazaA:id,nombre'), $usuario, $request->user());

        return response()->json($this->comoJson($resultado->load('usuario:id,nombre'), $usuario->id, RangoFechas::hoyTexto()), 201);
    }

    /** PATCH /usuarios/{id}/reemplazos/{rid}  { desde?, hasta?, nota? } */
    public function update(Request $request, int $id, int $rid)
    {
        [$usuario, $movimiento] = $this->buscar($id, $rid);
        if ($porQue = $this->porQueNo($request->user(), $usuario)) {
            return response()->json(['message' => $porQue], 403);
        }

        $data = $request->validate([
            'desde' => 'sometimes|date',
            'hasta' => 'sometimes|required|date',
            'nota'  => 'nullable|string|max:200',
        ], ['hasta.required' => 'Pon hasta cuándo va.']);

        $resultado = ComisionController::editarMovimiento($movimiento, $data);
        if (is_string($resultado)) {
            return response()->json(['message' => $resultado], 422);
        }

        return response()->json($this->comoJson($resultado->load('tienda:id,nombre', 'usuario:id,nombre', 'reemplazaA:id,nombre'), $usuario->id, RangoFechas::hoyTexto()));
    }

    /**
     * POST /usuarios/{id}/reemplazos/{rid}/ya-volvio
     * Volvió antes: el movimiento termina ayer y desde hoy trabaja otra vez
     * con su tienda. Si empezaba hoy o todavía no empezaba, no pasó: se quita.
     */
    public function yaVolvio(Request $request, int $id, int $rid)
    {
        [$usuario, $movimiento] = $this->buscar($id, $rid);
        if ($porQue = $this->porQueNo($request->user(), $usuario)) {
            return response()->json(['message' => $porQue], 403);
        }

        $ayer = Carbon::parse(RangoFechas::hoyTexto())->subDay()->toDateString();

        if ($movimiento->desde->toDateString() > $ayer) {
            ComisionController::quitarMovimiento($movimiento);
            return response()->json(['quitado' => true]);
        }

        if ($movimiento->hasta && $movimiento->hasta->toDateString() <= $ayer) {
            return response()->json(['message' => 'Ese ya había terminado.'], 422);
        }

        $resultado = ComisionController::editarMovimiento($movimiento, ['hasta' => $ayer]);
        if (is_string($resultado)) {
            return response()->json(['message' => $resultado], 422);
        }

        return response()->json(['quitado' => false]);
    }

    /** DELETE /usuarios/{id}/reemplazos/{rid} */
    public function destroy(Request $request, int $id, int $rid)
    {
        [$usuario, $movimiento] = $this->buscar($id, $rid);
        if ($porQue = $this->porQueNo($request->user(), $usuario)) {
            return response()->json(['message' => $porQue], 403);
        }

        ComisionController::quitarMovimiento($movimiento);

        return response()->json(['message' => 'Quitado.']);
    }

    // ── Apoyo ────────────────────────────────────────────────────────────────

    /** La persona y su movimiento (el que ella hace, no uno donde la cubren). */
    private function buscar(int $id, int $rid): array
    {
        $usuario = Usuario::findOrFail($id);
        $movimiento = TiendaReemplazo::where('id', $rid)->where('usuario_id', $usuario->id)->firstOrFail();

        return [$usuario, $movimiento];
    }

    private function porQueNo(Usuario $quien, Usuario $a): ?string
    {
        if (! $a->activo) return 'Esa persona está desactivada.';
        if ($a->rol === 'supervisor') return 'Un supervisor ya ve todas las tiendas: no necesita reemplazo.';
        if ($a->independiente) return 'Un independiente no pertenece a ninguna tienda.';

        return RangoDeUsuarios::porQueNoPuede($quien, $a);
    }

    private function comoJson(TiendaReemplazo $r, int $deQuien, string $hoy): array
    {
        $desde = $r->desde?->toDateString();
        $hasta = $r->hasta?->toDateString();

        return [
            'id'             => $r->id,
            'tipo'           => $r->tipo,
            'tienda_id'      => (int) $r->tienda_id,
            'tienda_nombre'  => $r->tienda?->nombre,
            'usuario_id'     => (int) $r->usuario_id,
            'usuario_nombre' => $r->usuario?->nombre,
            'reemplaza_a_id' => $r->reemplaza_a_id ? (int) $r->reemplaza_a_id : null,
            'reemplaza_a'    => $r->reemplazaA?->nombre,
            'desde'          => $desde,
            'hasta'          => $hasta,
            'nota'           => $r->nota,
            // Si es ella la que va (se puede cambiar desde su ficha) o si es a
            // ella a quien cubren (se cambia en la ficha de quien la cubre).
            'es_suyo'        => (int) $r->usuario_id === $deQuien,
            'en_curso'       => $desde <= $hoy && ($hasta === null || $hasta >= $hoy),
        ];
    }

    /**
     * A quien va, a quien cubre y a los que trabajan en esa tienda (su ficha):
     * van a ver a alguien más en sus listas de Surtir, Traslado y el chat.
     */
    private function avisar(TiendaReemplazo $r, Usuario $quien, Usuario $registro): void
    {
        $fechas = Carbon::parse($r->desde)->format('d/m') . ' al ' . Carbon::parse($r->hasta)->format('d/m');
        $tienda = $r->tienda?->nombre ?? 'otra tienda';
        $cubre  = $r->reemplazaA?->nombre;
        $datos  = ['reemplazo_id' => $r->id, 'tienda_id' => (int) $r->tienda_id];

        try {
            if ($quien->id !== $registro->id) {
                NotificacionService::crear('reemplazo_asignado',
                    $cubre ? "Vas a cubrir a {$cubre}" : "Vas a apoyar en {$tienda}",
                    "En {$tienda} del {$fechas}. Esos días trabajas con esa tienda: sus órdenes, su inventario y su caja; tus ventas las sigues viendo.",
                    $datos, (int) $quien->id);
            }

            if ($r->reemplaza_a_id && (int) $r->reemplaza_a_id !== (int) $registro->id) {
                NotificacionService::crear('reemplazo_asignado',
                    "{$quien->nombre} te cubre",
                    "En {$tienda} del {$fechas}. Lo que te manden en surtidos y traslados también lo puede aceptar.",
                    $datos, (int) $r->reemplaza_a_id);
            }

            $companeros = Usuario::where('tienda_default_id', $r->tienda_id)
                ->where('activo', true)->where('rol', 'vendedor')
                ->whereNotIn('id', array_filter([$quien->id, $r->reemplaza_a_id, $registro->id]))
                ->pluck('id');
            foreach ($companeros as $uid) {
                NotificacionService::crear('reemplazo_asignado',
                    $cubre ? "{$quien->nombre} cubre a {$cubre}" : "{$quien->nombre} viene a apoyar",
                    "En {$tienda} del {$fechas}.",
                    $datos, (int) $uid);
            }
        } catch (\Throwable $e) {
            // El reemplazo ya quedó: un aviso que falla no lo deshace.
            \Log::warning('[DECASA] No se pudo avisar del reemplazo', ['id' => $r->id, 'error' => $e->getMessage()]);
        }
    }
}
