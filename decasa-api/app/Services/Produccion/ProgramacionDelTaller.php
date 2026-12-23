<?php

namespace App\Services\Produccion;

use App\Events\ProduccionActualizada;
use App\Http\Controllers\ProduccionController;
use App\Models\PasoTrabajador;
use App\Models\Produccion;
use App\Models\ProduccionPaso;
use App\Models\ProgramacionProduccion;
use App\Models\TipoProceso;
use App\Models\Usuario;
use App\Services\NotificacionService;
use App\Services\RangoFechas;
use App\Support\CalendarioNegocio;
use App\Support\Esquema;
use App\Support\PlantillasTaller;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Programación de producción (usuario, 2026-12-22): "producir programado, que
 * se seleccionen los productos que se van a producir ese día o esa semana, a
 * quién se los asignan, cuántos, con el mismo formulario de Producir".
 *
 * Cómo funciona:
 * - Se programa desde Producir con el mismo formulario. Cada producto es una
 *   pieza de `produccion` creada **pendiente**, con la tela y los materiales
 *   apartados desde ya (así lo programado tiene con qué hacerse el día que toca)
 *   y su `plan`: los pasos y quién hace cada uno.
 * - El día que le toca arranca sola (`produccion:arrancar-programadas`, cada
 *   hora de 6 a. m. a 6 p. m.): se le arman los pasos, quedan apuntados los
 *   trabajadores escogidos y se avisa como en cualquier arranque. También se
 *   puede arrancar antes con "Arrancar ya".
 * - Programada para hoy, arranca de una (es lo mismo que Producir, pero queda
 *   en la programación).
 * - Quien está asignado a un paso queda como participante de ese paso
 *   (`paso_trabajadores`): sale en el tablero y en "Mis pasos", y al cerrar el
 *   paso viene puesto. Asignar es opcional, como en Producir.
 */
final class ProgramacionDelTaller
{
    /** ¿La base ya tiene lo de la programación? (las pruebas montan esquemas a mano) */
    public static function hayEsquema(): bool
    {
        return Esquema::tabla('programaciones_produccion') && Esquema::columna('produccion', 'plan');
    }

    // ── Al programar ─────────────────────────────────────────────────────────

    /**
     * La programación a la que va la pieza (una que ya existe o una nueva) y el
     * día en que arranca. Frena un día pasado, uno fuera de la programación y,
     * salvo que digan "programar igual", uno en que no se abre.
     *
     * @param  array{programacion_id?:?int, desde?:?string, hasta?:?string, nombre?:?string, notas?:?string, arranca_el?:?string, aunque_este_cerrado?:bool}  $p
     * @return array{0: ProgramacionProduccion, 1: string}
     */
    public static function resolver(array $p, Usuario $usuario): array
    {
        $hoy = RangoFechas::hoyTexto();

        if (! empty($p['programacion_id'])) {
            $prog = ProgramacionProduccion::findOrFail($p['programacion_id']);
            if ($prog->hasta->toDateString() < $hoy) {
                throw ValidationException::withMessages([
                    'programar.programacion_id' => 'Esa programación ya pasó. Escoge otra o crea una nueva.',
                ]);
            }
        } else {
            $desde = substr((string) ($p['desde'] ?? ''), 0, 10);
            $hasta = substr((string) ($p['hasta'] ?? $desde), 0, 10) ?: $desde;
            if ($desde === '') {
                throw ValidationException::withMessages(['programar.desde' => 'Escoge para cuándo es la programación.']);
            }
            // "Esta semana" empezó el lunes aunque hoy sea martes: vale mientras
            // no haya terminado (lo que se programe arranca de hoy en adelante).
            if ($hasta < $hoy) {
                throw ValidationException::withMessages(['programar.desde' => 'Esa programación ya pasó.']);
            }
            if ($hasta < $desde) {
                throw ValidationException::withMessages(['programar.hasta' => 'El final de la programación va después del principio.']);
            }
            if (CarbonImmutable::parse($desde)->diffInDays(CarbonImmutable::parse($hasta)) > 31) {
                throw ValidationException::withMessages(['programar.hasta' => 'Una programación cubre como mucho un mes.']);
            }
            $prog = null; // se crea abajo, cuando el día ya pasó las revisiones
        }

        $desdeProg = $prog ? $prog->desde->toDateString() : $desde;
        $hastaProg = $prog ? $prog->hasta->toDateString() : $hasta;
        // Arranca el primer día de la programación que no haya pasado.
        $arranca = substr((string) ($p['arranca_el'] ?? ''), 0, 10) ?: max($desdeProg, $hoy);

        if ($arranca < $hoy) {
            throw ValidationException::withMessages(['programar.arranca_el' => 'Ese día ya pasó.']);
        }
        if ($arranca < $desdeProg || $arranca > $hastaProg) {
            throw ValidationException::withMessages([
                'programar.arranca_el' => 'Ese día no está en la programación (va del '
                    . self::legible($desdeProg) . ' al ' . self::legible($hastaProg) . ').',
            ]);
        }
        CalendarioNegocio::frenarSiCerrado(
            $arranca, null, 'programar.arranca_el', (bool) ($p[CalendarioNegocio::AUN_CERRADO] ?? false), 'Ese día',
        );

        $prog ??= ProgramacionProduccion::create([
            'desde'      => $desdeProg,
            'hasta'      => $hastaProg,
            'nombre'     => trim((string) ($p['nombre'] ?? '')) ?: null,
            'notas'      => trim((string) ($p['notas'] ?? '')) ?: null,
            'creado_por' => $usuario->id,
        ]);

        return [$prog, $arranca];
    }

    /**
     * Quién hace cada paso, limpio: solo pasos que la pieza lleva y gente
     * activa del taller. Lo demás se descarta sin frenar (una lista vieja en
     * la pantalla no debe tumbar la programación).
     *
     * @param  array<string, mixed>  $asignados  clave del paso => [usuario_id…]
     * @param  array<int, array{tipo_proceso:string}>  $pasos
     * @return array<string, int[]>
     */
    public static function limpiarAsignados(array $asignados, array $pasos): array
    {
        $claves = array_values(array_unique(array_column($pasos, 'tipo_proceso')));
        $ids = [];
        foreach ($asignados as $clave => $lista) {
            if (! in_array($clave, $claves, true) || ! is_array($lista)) continue;
            foreach ($lista as $id) if (is_numeric($id)) $ids[] = (int) $id;
        }
        if (! $ids) return [];

        $validos = Usuario::whereIn('id', array_unique($ids))->where('activo', true)->aptoProduccion()->pluck('id')->all();

        $out = [];
        foreach ($asignados as $clave => $lista) {
            if (! in_array($clave, $claves, true) || ! is_array($lista)) continue;
            $deEste = array_values(array_unique(array_filter(
                array_map('intval', array_filter($lista, 'is_numeric')),
                fn ($id) => in_array($id, $validos, true),
            )));
            if ($deEste) $out[$clave] = $deEste;
        }

        return $out;
    }

    /**
     * Deja apuntados a los asignados en los pasos de la pieza que siguen por
     * hacer. Si alguien ya está, no se repite (índice único paso + persona).
     */
    public static function aplicarAsignados(Produccion $produccion, array $asignados, ?int $autorId): void
    {
        if (! $asignados || ! Esquema::tabla('paso_trabajadores')) return;

        $pasos = ProduccionPaso::where('produccion_id', $produccion->id)
            ->whereIn('estado', ['pendiente', 'en_proceso'])
            ->get(['id', 'tipo_proceso']);

        foreach ($pasos as $paso) {
            foreach ($asignados[$paso->tipo_proceso] ?? [] as $usuarioId) {
                PasoTrabajador::firstOrCreate(
                    ['paso_id' => $paso->id, 'usuario_id' => (int) $usuarioId],
                    ['asignado_por' => $autorId, 'asignado_at' => now()],
                );
            }
        }
    }

    /**
     * A cada asignado que usa el programa le llega lo que le toca. Los del
     * taller que no entran al programa lo ven en la hoja impresa.
     */
    public static function avisarAsignados(Produccion $produccion, array $asignados, string $productoNombre, ?string $arrancaEl): void
    {
        if (! $asignados) return;

        $porPersona = [];
        foreach ($asignados as $clave => $ids) {
            foreach ($ids as $id) $porPersona[$id][] = TipoProceso::nombreDe($clave) ?? $clave;
        }

        $usan = Usuario::whereIn('id', array_keys($porPersona))->where('activo', true)->usaElPrograma()->pluck('id')->all();
        $cuando = $arrancaEl && $arrancaEl > RangoFechas::hoyTexto() ? ', arranca el ' . self::legible($arrancaEl) : '';

        foreach ($usan as $id) {
            NotificacionService::crear(
                'produccion_programada',
                'Te asignaron trabajo en el taller',
                "\"{$productoNombre}\" x{$produccion->cantidad}: " . implode(', ', $porPersona[$id]) . $cuando . '.',
                ['produccion_id' => $produccion->id, 'programacion_id' => $produccion->programacion_id],
                (int) $id,
            );
        }
    }

    // ── El día que toca ──────────────────────────────────────────────────────

    /**
     * Arranca una pieza programada: sus pasos, sus trabajadores y los avisos de
     * siempre. Si no trae pasos, se queda pendiente como en Producir (se le
     * arman desde el tablero) y deja de esperar su día.
     *
     * @return bool si quedó en el taller
     */
    public static function arrancar(Produccion $produccion, ?Usuario $quien): bool
    {
        $produccion->refresh();
        if (! $produccion->esperaSuDia()) return false;

        $plan  = $produccion->plan ?? [];
        $pasos = array_values(array_filter($plan['pasos'] ?? [], fn ($p) => ($p['tipo_proceso'] ?? null) !== ProduccionPaso::DESPACHO));
        $hoy   = RangoFechas::hoyTexto();

        if (! $pasos) {
            // Sin pasos: queda como cualquier fabricación pendiente.
            $produccion->update(['fecha_inicio' => $hoy, 'plan' => array_merge($plan, ['arrancada_at' => now()->toIso8601String()])]);
            NotificacionService::crear(
                'en_produccion',
                'Llegó el día de una fabricación sin pasos',
                '"' . ($produccion->productoNombre() ?? 'Producto') . "\" x{$produccion->cantidad} estaba programada para hoy y no tiene pasos: hay que asignárselos desde Producción.",
                ['produccion_id' => $produccion->id],
            );

            return false;
        }

        $primerPaso = DB::transaction(function () use ($produccion, $pasos, $plan, $quien, $hoy) {
            $produccion->update([
                'estado'       => 'en_proceso',
                'fecha_inicio' => $hoy,
                'plan'         => array_merge($plan, [
                    'arrancada_at'  => now()->toIso8601String(),
                    'arrancada_por' => $quien?->id,
                ]),
            ]);
            $primero = ProduccionController::agregarPasos($produccion, $pasos, TipoProceso::LINEA_NORMAL, conDespacho: ! $produccion->esReserva());
            self::aplicarAsignados($produccion, $plan['asignados'] ?? [], $quien?->id ?? $produccion->creado_por);

            return $primero;
        });

        $nombre = $produccion->productoNombre() ?? 'Producto';
        if ($primerPaso) {
            ProduccionController::notificarTrabajadores($primerPaso->tipo_proceso, $primerPaso->linea, $produccion->id, null, $nombre);
        }
        try { event(new ProduccionActualizada($produccion->id, null, 'en_proceso')); } catch (\Throwable) {}

        return true;
    }

    /**
     * Arranca todo lo programado hasta hoy que siga esperando. Un aviso por
     * programación a los supervisores (no uno por pieza).
     *
     * @return int cuántas piezas arrancaron
     */
    public static function arrancarLasDeHoy(): int
    {
        if (! self::hayEsquema()) return 0;

        $piezas = Produccion::with('producto:id,nombre')
            ->where('estado', 'pendiente')
            ->whereNotNull('programada_para')
            ->whereNotNull('plan')
            ->whereDate('programada_para', '<=', RangoFechas::hoyTexto())
            ->orderBy('programada_para')->orderBy('id')
            ->get();

        $porProgramacion = [];
        foreach ($piezas as $p) {
            try {
                if (self::arrancar($p, null)) {
                    $porProgramacion[$p->programacion_id ?? 0][] = ($p->productoNombre() ?? 'Producto') . " x{$p->cantidad}";
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        foreach ($porProgramacion as $progId => $nombres) {
            $prog = $progId ? ProgramacionProduccion::find($progId) : null;
            NotificacionService::crear(
                'produccion_programada',
                'Arrancó lo programado' . ($prog ? ': ' . $prog->titulo() : ''),
                count($nombres) . ' al taller: ' . implode(', ', array_slice($nombres, 0, 6)) . (count($nombres) > 6 ? '…' : '') . '.',
                ['programacion_id' => $progId ?: null],
            );
        }

        return array_sum(array_map('count', $porProgramacion));
    }

    // ── Para mostrar ─────────────────────────────────────────────────────────

    /**
     * La programación con cada pieza (qué, cuántas, cuándo arranca, en qué va y
     * quién hace cada paso) y lo que pasa de la capacidad del taller.
     */
    public static function detalle(ProgramacionProduccion $prog): array
    {
        $piezas = $prog->piezas()
            ->with([
                'producto:id,nombre,categoria,foto_url',
                'variante:id,marca,marca_tela,nombre_color,medida',
                'pasos.participantes.usuario:id,nombre',
            ])
            ->orderBy('programada_para')->orderBy('id')
            ->get();

        $ids = [];
        foreach ($piezas as $p) {
            foreach (($p->plan['asignados'] ?? []) as $lista) foreach ((array) $lista as $id) $ids[] = (int) $id;
        }
        $nombres = $ids ? Usuario::whereIn('id', array_unique($ids))->pluck('nombre', 'id') : collect();

        $filas = $piezas->map(fn (Produccion $p) => self::fila($p, $nombres))->values();
        $vivas = $filas->reject(fn ($f) => $f['estado'] === 'cancelado');

        return [
            'id'          => $prog->id,
            'titulo'      => $prog->titulo(),
            'nombre'      => $prog->nombre,
            'notas'       => $prog->notas,
            'desde'       => $prog->desde->toDateString(),
            'hasta'       => $prog->hasta->toDateString(),
            'creador'     => $prog->creador?->nombre,
            'productos'   => $vivas->count(),
            'unidades'    => (int) $vivas->sum('cantidad'),
            'esperando'   => $vivas->where('etapa', 'programada')->count(),
            'en_taller'   => $vivas->where('etapa', 'en_taller')->count(),
            'terminadas'  => $vivas->where('etapa', 'terminada')->count(),
            'capacidad'   => self::contraLaCapacidad($prog, $vivas->all()),
            'piezas'      => $filas->all(),
        ];
    }

    /** Una pieza de la programación, lista para la pantalla y la hoja impresa. */
    private static function fila(Produccion $p, $nombres): array
    {
        $plan  = $p->plan ?? [];
        $pasosVivos = $p->pasos->reject(fn ($x) => $x->estado === 'cancelado' || $x->tipo_proceso === ProduccionPaso::DESPACHO)->values();
        $actual = $pasosVivos->firstWhere('estado', 'en_proceso');

        $etapa = match (true) {
            $p->estado === 'cancelado'                                   => 'cancelada',
            $p->esperaSuDia()                                            => 'programada',
            in_array($p->estado, ['listo', 'entregado', 'en_reserva', 'pendiente_despachador'], true) => 'terminada',
            $p->estado === 'pendiente'                                   => 'sin_pasos',
            default                                                      => 'en_taller',
        };

        // Los pasos: los que ya tiene la pieza o, si no ha arrancado, los del plan.
        $pasos = $pasosVivos->isNotEmpty()
            ? $pasosVivos->map(fn ($x) => [
                'clave'   => $x->tipo_proceso,
                'nombre'  => TipoProceso::nombreDe($x->tipo_proceso) ?? $x->tipo_proceso,
                'estado'  => $x->estado,
                'quienes' => $x->participantes->map(fn ($pt) => $pt->usuario?->nombre)->filter()->values()->all(),
            ])->all()
            : collect($plan['pasos'] ?? [])->sortBy('orden')->map(fn ($x) => [
                'clave'   => $x['tipo_proceso'],
                'nombre'  => TipoProceso::nombreDe($x['tipo_proceso']) ?? $x['tipo_proceso'],
                'estado'  => 'programado',
                'quienes' => collect($plan['asignados'][$x['tipo_proceso']] ?? [])->map(fn ($id) => $nombres[$id] ?? null)->filter()->values()->all(),
            ])->values()->all();

        $v = $p->variante;
        $detalle = $v ? implode(' · ', array_filter([$v->marca_tela ?? $v->marca, $v->nombre_color, $v->medida])) : null;

        return [
            'id'               => $p->id,
            'producto'         => $p->productoNombre() ?? 'Producto',
            'producto_id'      => $p->producto_id,
            'foto_url'         => $p->producto?->foto_url,
            'detalle'          => $detalle ?: ($p->variante_detalle ?: null),
            'cantidad'         => (int) ($p->cantidad ?? 1),
            'estado'           => $p->estado,
            'etapa'            => $etapa,
            'arranca_el'       => $p->programada_para?->toDateString(),
            'fecha_compromiso' => $p->fecha_compromiso?->toDateString(),
            'paso_actual'      => $actual ? (TipoProceso::nombreDe($actual->tipo_proceso) ?? $actual->tipo_proceso) : null,
            'pasos'            => $pasos,
            'plan_pasos'       => array_values($plan['pasos'] ?? []),
            'asignados'        => $plan['asignados'] ?? (object) [],
            'notas'            => is_array($p->specs) ? ($p->specs['notas'] ?? null) : null,
        ];
    }

    /**
     * Lo programado por paso contra lo que el taller saca: la capacidad puesta
     * en Gestión (piezas por semana) o el ritmo real de 4 semanas, llevada a
     * los días abiertos de la programación. Cuenta piezas, no unidades (como
     * la capacidad de Gestión). Solo avisa: nada se frena.
     *
     * @return array<int, array{clave:string, nombre:string, programadas:int, alcanza:float}>
     */
    private static function contraLaCapacidad(ProgramacionProduccion $prog, array $filas): array
    {
        $porPaso = [];
        foreach ($filas as $f) {
            if ($f['etapa'] === 'terminada') continue;
            foreach ($f['pasos'] as $paso) {
                if (in_array($paso['estado'], ['completado'], true)) continue;
                $porPaso[$paso['clave']] = ($porPaso[$paso['clave']] ?? 0) + 1;
            }
        }
        if (! $porPaso) return [];

        // Días en que se trabaja dentro de la programación (sin domingos ni
        // festivos); la semana del taller se cuenta de 6 días.
        $desde = $prog->desde->toDateString();
        $hasta = $prog->hasta->toDateString();
        $dias  = (int) $prog->desde->copy()->startOfDay()->diffInDays($prog->hasta->copy()->startOfDay()) + 1;
        $abiertos = max(1, $dias - count(CalendarioNegocio::cerradosEntre($desde, $hasta)));

        $out = [];
        foreach (PlantillasTaller::capacidad() as $c) {
            $n = $porPaso[$c['clave']] ?? 0;
            if (! $n) continue;
            $porSemana = $c['ajustada'] ?? $c['real'];
            if (! $porSemana) continue; // sin cifra ni historia, no se adivina
            $alcanza = round($porSemana / 6 * $abiertos, 1);
            if ($n > $alcanza) {
                $out[] = ['clave' => $c['clave'], 'nombre' => $c['nombre'], 'programadas' => $n, 'alcanza' => $alcanza];
            }
        }

        return $out;
    }

    public static function legible(string $fecha): string
    {
        return CarbonImmutable::parse($fecha)->locale('es')->isoFormat('dddd D [de] MMMM');
    }
}
