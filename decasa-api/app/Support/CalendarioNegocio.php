<?php

namespace App\Support;

use App\Models\DiaEspecial;
use App\Models\Tienda;
use App\Services\RangoFechas;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Qué días está abierto el negocio (o una tienda), para todo el sistema.
 *
 * Usuario, 2026-12-14: el horario, los días especiales y los festivos solo los
 * usaba lo que se le dice al cliente (Herramientas y Elena); el resto del
 * sistema no sabía cuándo se cierra y dejaba prometer un domingo, agendar una
 * cita el 25 de diciembre, programar una ruta en festivo y mandaba los avisos de
 * las 7 a. m. también esos días. Una sola regla, en este orden:
 *
 *   1. día especial de ESA tienda (Gestión → Ajustes → Días especiales);
 *   2. día especial de todas las sedes;
 *   3. festivo de Colombia, si el horario dice "cerrado en festivos";
 *   4. el horario de la tienda o, si no tiene, el general (domingo = null = cerrado).
 *
 * Sin horario cargado en ninguna parte, se toma lo de siempre del negocio:
 * domingos y festivos cerrados (MEMORY: "no abren en festivos").
 *
 * `tiendaId` null = el calendario general (la fábrica, las entregas, los avisos).
 */
final class CalendarioNegocio
{
    /** El campo que el servidor acepta para "programarlo igual aunque esté cerrado". */
    public const AUN_CERRADO = 'aunque_este_cerrado';

    /** Hasta cuántos días adelante se busca el siguiente día abierto. */
    private const MAX_BUSQUEDA = 60;

    private static ?array $general = null;
    private static bool $generalCargado = false;
    /** @var array<int, ?array> */
    private static array $deTienda = [];
    /** @var array<string, ?DiaEspecial>  "fecha|tienda" */
    private static array $especiales = [];

    public static function olvidar(): void
    {
        self::$general = null;
        self::$generalCargado = false;
        self::$deTienda = [];
        self::$especiales = [];
    }

    /** El horario que vale para la tienda (el suyo o el general), o null si no hay ninguno. */
    public static function horarioDe(?int $tiendaId): ?array
    {
        if ($tiendaId) {
            if (! array_key_exists($tiendaId, self::$deTienda)) {
                $propio = null;
                if (Esquema::columna('tiendas', 'horario')) {
                    $crudo = Tienda::whereKey($tiendaId)->value('horario');
                    $h = is_string($crudo) ? json_decode($crudo, true) : $crudo;
                    if (is_array($h)) {
                        try { $propio = SedesYHorario::normalizarHorario($h); } catch (ValidationException) { $propio = null; }
                    }
                }
                self::$deTienda[$tiendaId] = $propio;
            }
            if (self::$deTienda[$tiendaId]) return self::$deTienda[$tiendaId];
        }

        if (! self::$generalCargado) {
            self::$general = SedesYHorario::horario();
            self::$generalCargado = true;
        }

        return self::$general;
    }

    /**
     * Cómo es ese día: abierto o no, de qué hora a qué hora y, si está cerrado,
     * por qué ("domingo", "festivo: Navidad", "inventario").
     *
     * @return array{fecha:string, abierto:bool, abre:?string, cierra:?string, ultima_cita:?string, motivo:?string}
     */
    public static function dia(string|\DateTimeInterface $fecha, ?int $tiendaId = null): array
    {
        $d = self::fecha($fecha);
        $f = $d->toDateString();
        $base = ['fecha' => $f, 'abierto' => false, 'abre' => null, 'cierra' => null, 'ultima_cita' => null, 'motivo' => null];

        // 1 y 2. Días especiales: primero el de la tienda, después el general.
        $especial = ($tiendaId ? self::especial($f, $tiendaId) : null) ?? self::especial($f, null);
        if ($especial) {
            if ($especial->cerrado) {
                return [...$base, 'motivo' => $especial->nota ?: 'día especial'];
            }
            if ($especial->abre && $especial->cierra) {
                return [...$base, 'abierto' => true, 'abre' => $especial->abre, 'cierra' => $especial->cierra,
                        'ultima_cita' => null, 'motivo' => $especial->nota ?: null];
            }
        }

        $h = self::horarioDe($tiendaId);

        // 3. Festivos.
        $festivos = FestivosColombia::delAnio($d->year);
        if (isset($festivos[$f]) && ($h['cerrado_en_festivos'] ?? true)) {
            return [...$base, 'motivo' => 'festivo (' . $festivos[$f] . ')'];
        }

        // 4. El horario de la semana.
        $grupo = match ($d->dayOfWeek) { 0 => 'domingo', 6 => 'sabado', default => 'lunes_a_viernes' };
        if ($h === null) {
            return $grupo === 'domingo' ? [...$base, 'motivo' => 'domingo'] : [...$base, 'abierto' => true];
        }
        $tramo = $h[$grupo] ?? null;
        if (! $tramo) {
            return [...$base, 'motivo' => $grupo === 'domingo' ? 'domingo' : ($grupo === 'sabado' ? 'sábado' : 'día sin horario')];
        }

        return [...$base, 'abierto' => true, 'abre' => $tramo['abre'], 'cierra' => $tramo['cierra'],
                'ultima_cita' => $tramo['ultima_cita'] ?? null];
    }

    public static function estaAbierto(string|\DateTimeInterface $fecha, ?int $tiendaId = null): bool
    {
        return self::dia($fecha, $tiendaId)['abierto'];
    }

    /** Hoy (en Bogotá) está abierto el negocio: lo usan las tareas de las 7 a. m. */
    public static function abiertoHoy(): bool
    {
        return self::estaAbierto(RangoFechas::hoyTexto());
    }

    /** El primer día abierto desde esa fecha (incluida). */
    public static function siguienteAbierto(string|\DateTimeInterface $fecha, ?int $tiendaId = null): string
    {
        $d = self::fecha($fecha);
        for ($i = 0; $i < self::MAX_BUSQUEDA; $i++) {
            if (self::estaAbierto($d, $tiendaId)) return $d->toDateString();
            $d = $d->addDay();
        }

        return self::fecha($fecha)->toDateString();
    }

    /**
     * Los días cerrados entre dos fechas, para que la pantalla avise sin
     * preguntar día por día.
     *
     * @return array<string, string>  ['Y-m-d' => motivo]
     */
    public static function cerradosEntre(string $desde, string $hasta, ?int $tiendaId = null): array
    {
        $d = self::fecha($desde);
        $fin = self::fecha($hasta);
        if ($fin->lt($d)) return [];
        if ($d->diffInDays($fin) > 400) $fin = $d->addDays(400);

        self::cargarEspeciales($d->toDateString(), $fin->toDateString(), $tiendaId);

        $cerrados = [];
        for (; $d->lte($fin); $d = $d->addDay()) {
            $dia = self::dia($d, $tiendaId);
            if (! $dia['abierto']) $cerrados[$dia['fecha']] = $dia['motivo'] ?? 'cerrado';
        }

        return $cerrados;
    }

    /**
     * Frena (422) una fecha que cae en un día cerrado, salvo que la persona ya
     * dijo "programarlo igual" (`aunque_este_cerrado`). El mensaje dice por qué
     * y cuál es el siguiente día abierto, y la llave `dia_cerrado` le sirve a la
     * pantalla para preguntar.
     */
    public static function frenarSiCerrado(?string $fecha, ?int $tiendaId, string $campo, bool $aunAsi = false, string $que = 'Ese día'): void
    {
        if (! $fecha || $aunAsi) return;

        $dia = self::dia(substr(trim($fecha), 0, 10), $tiendaId);
        if ($dia['abierto']) return;

        $siguiente = self::siguienteAbierto(self::fecha($dia['fecha'])->addDay(), $tiendaId);
        throw ValidationException::withMessages([
            $campo        => self::mensajeCerrado($dia, $siguiente, $que),
            'dia_cerrado' => $siguiente,
        ]);
    }

    /** Frena una hora fuera del horario (o después de la última cita) de un día abierto. */
    public static function frenarHoraFuera(?string $fecha, ?string $hora, ?int $tiendaId, string $campo, bool $aunAsi = false): void
    {
        if (! $fecha || ! $hora || $aunAsi) return;

        $h = SedesYHorario::hora(preg_replace('/\s*(a\.?\s*m\.?|p\.?\s*m\.?)$/i', '', $hora) ?? '');
        if ($h === null) return; // una hora escrita a mano ("en la tarde") no se frena
        if (preg_match('/p\.?\s*m/i', $hora) && (int) substr($h, 0, 2) < 12) {
            $h = sprintf('%02d:%s', (int) substr($h, 0, 2) + 12, substr($h, 3, 2));
        }

        $dia = self::dia(substr(trim($fecha), 0, 10), $tiendaId);
        if (! $dia['abierto'] || ! $dia['abre']) return;

        $tope = $dia['ultima_cita'] ?? $dia['cierra'];
        if ($h < $dia['abre'] || $h > $tope) {
            $de = SedesYHorario::horaLegible($dia['abre']);
            $a  = SedesYHorario::horaLegible($tope);
            throw ValidationException::withMessages([
                $campo        => "A esa hora no se atiende: ese día la última cita es a las $a (se abre a las $de).",
                'dia_cerrado' => $dia['fecha'],
            ]);
        }
    }

    public static function mensajeCerrado(array $dia, string $siguiente, string $que = 'Ese día'): string
    {
        $legible = fn (string $f) => self::fecha($f)->locale('es')->isoFormat('dddd D [de] MMMM');

        return "$que ({$legible($dia['fecha'])}) no se abre: {$dia['motivo']}. El siguiente día abierto es el {$legible($siguiente)}.";
    }

    // ── Internos ─────────────────────────────────────────────────────────────

    private static function fecha(string|\DateTimeInterface $f): CarbonImmutable
    {
        return is_string($f)
            ? CarbonImmutable::parse(substr(trim($f), 0, 10), 'UTC')->startOfDay()
            : CarbonImmutable::instance($f)->startOfDay();
    }

    private static function especial(string $fecha, ?int $tiendaId): ?DiaEspecial
    {
        $llave = $fecha . '|' . ($tiendaId ?? 0);
        if (! array_key_exists($llave, self::$especiales)) {
            self::$especiales[$llave] = Esquema::tabla('dias_especiales')
                ? DiaEspecial::whereDate('fecha', $fecha)
                    ->when($tiendaId, fn ($q) => $q->where('tienda_id', $tiendaId), fn ($q) => $q->whereNull('tienda_id'))
                    ->first()
                : null;
        }

        return self::$especiales[$llave];
    }

    /** Trae de una vez los días especiales del rango (una consulta en vez de una por día). */
    private static function cargarEspeciales(string $desde, string $hasta, ?int $tiendaId): void
    {
        if (! Esquema::tabla('dias_especiales')) return;

        $filas = DiaEspecial::whereDate('fecha', '>=', $desde)->whereDate('fecha', '<=', $hasta)
            ->where(fn ($q) => $q->whereNull('tienda_id')->when($tiendaId, fn ($s) => $s->orWhere('tienda_id', $tiendaId)))
            ->get();

        for ($d = self::fecha($desde), $fin = self::fecha($hasta); $d->lte($fin); $d = $d->addDay()) {
            $f = $d->toDateString();
            self::$especiales["$f|0"] = null;
            if ($tiendaId) self::$especiales["$f|$tiendaId"] = null;
        }
        foreach ($filas as $fila) {
            self::$especiales[$fila->fecha->toDateString() . '|' . ($fila->tienda_id ?? 0)] = $fila;
        }
    }
}
