<?php

namespace App\Support;

use App\Models\DiaEspecial;
use App\Models\Tienda;
use App\Services\RangoFechas;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Las sedes que se le dicen al cliente y el horario de atención: una sola
 * fuente para Herramientas (lo que copia el asesor) y para los agentes de chat
 * (Elena, que lee la misma base). Ver la migración
 * `2026_12_10_000001_sedes_y_horario_fuente_unica` y `docs/contrato-agentes.md`.
 *
 * El horario general vive en `configuracion.horario_atencion` (JSON) con esta
 * forma, horas "HH:MM" en hora de Colombia:
 *
 *   { "lunes_a_viernes": { "abre": "08:00", "cierra": "17:00", "ultima_cita": "16:00" },
 *     "sabado":          { "abre": "08:00", "cierra": "12:00", "ultima_cita": "11:00" },
 *     "domingo":         null,          // null = cerrado
 *     "cerrado_en_festivos": true }
 *
 * Una sede con horario distinto lo guarda con la misma forma en `tiendas.horario`.
 * Todo es opcional: sin la clave, Herramientas no arma el texto del horario y los
 * agentes usan su `negocio.json`.
 */
class SedesYHorario
{
    public const CLAVE_HORARIO = 'horario_atencion';

    /** Los grupos de días, en el orden en que se dicen. */
    public const GRUPOS = [
        'lunes_a_viernes' => 'Lunes a viernes',
        'sabado'          => 'Sábados',
        'domingo'         => 'Domingos',
    ];

    /** Cuántos días hacia adelante se avisan los días especiales en Herramientas. */
    public const DIAS_ESPECIALES_ADELANTE = 15;

    // ── Horario ──────────────────────────────────────────────────────────────

    /** El horario general, o null si nadie lo ha puesto (o la fila está dañada). */
    public static function horario(): ?array
    {
        if (! Esquema::tabla('configuracion')) return null;

        $valor = Configuracion::valor(self::CLAVE_HORARIO);
        if ($valor === null) return null;

        $h = json_decode($valor, true);
        if (! is_array($h)) return null;

        try {
            return self::normalizarHorario($h);
        } catch (ValidationException) {
            return null;
        }
    }

    public static function definirHorario(array $horario): array
    {
        $limpio = self::normalizarHorario($horario, 'horario_atencion');

        DB::table('configuracion')->updateOrInsert(
            ['clave' => self::CLAVE_HORARIO],
            ['valor' => json_encode($limpio)],
        );
        Configuracion::olvidar();

        return $limpio;
    }

    /**
     * Revisa y deja el horario en su forma exacta: "8:00" → "08:00", sin
     * llaves de más, cierre después de abrir y la última cita dentro del
     * horario. Lanza ValidationException con el campo exacto que está mal.
     */
    public static function normalizarHorario(array $h, string $prefijo = 'horario'): array
    {
        $errores = [];
        $limpio  = [];

        foreach (self::GRUPOS as $grupo => $titulo) {
            $nombre = mb_strtolower($titulo);
            if (! array_key_exists($grupo, $h)) {
                $errores["$prefijo.$grupo"] = "Falta decir cómo es el horario de los $nombre (o que no se abre).";
                continue;
            }
            $dia = $h[$grupo];
            if ($dia === null || $dia === false || (is_array($dia) && ! empty($dia['cerrado']))) {
                $limpio[$grupo] = null;
                continue;
            }
            if (! is_array($dia)) {
                $errores["$prefijo.$grupo"] = "El horario de los $nombre no se entiende.";
                continue;
            }

            $abre   = self::hora($dia['abre'] ?? null);
            $cierra = self::hora($dia['cierra'] ?? null);
            $cita   = ($dia['ultima_cita'] ?? null) === null || $dia['ultima_cita'] === ''
                ? null : self::hora($dia['ultima_cita']);

            if ($abre === null)   $errores["$prefijo.$grupo.abre"]   = "La hora en que se abre los $nombre tiene que ser HH:MM.";
            if ($cierra === null) $errores["$prefijo.$grupo.cierra"] = "La hora en que se cierra los $nombre tiene que ser HH:MM.";
            if ($cita === null && ($dia['ultima_cita'] ?? null) !== null && $dia['ultima_cita'] !== '') {
                $errores["$prefijo.$grupo.ultima_cita"] = "La última cita de los $nombre tiene que ser HH:MM.";
            }
            if ($abre === null || $cierra === null) continue;

            if ($cierra <= $abre) {
                $errores["$prefijo.$grupo.cierra"] = "La hora de cierre de los $nombre tiene que ser después de la de apertura.";
                continue;
            }
            if ($cita !== null && ($cita < $abre || $cita >= $cierra)) {
                $errores["$prefijo.$grupo.ultima_cita"] = "La última cita de los $nombre tiene que quedar entre la apertura y el cierre.";
                continue;
            }

            $limpio[$grupo] = ['abre' => $abre, 'cierra' => $cierra, 'ultima_cita' => $cita];
        }

        if ($errores) throw ValidationException::withMessages($errores);

        $limpio['cerrado_en_festivos'] = (bool) ($h['cerrado_en_festivos'] ?? true);

        return $limpio;
    }

    /** "8:00", "08:00" o "8" → "08:00"; lo demás → null. */
    public static function hora(mixed $valor): ?string
    {
        if (is_int($valor)) $valor = (string) $valor;
        if (! is_string($valor)) return null;
        if (! preg_match('/^\s*(\d{1,2})(?::(\d{2}))?\s*$/', $valor, $m)) return null;

        $hh = (int) $m[1];
        $mm = isset($m[2]) ? (int) $m[2] : 0;
        if ($hh > 23 || $mm > 59) return null;

        return sprintf('%02d:%02d', $hh, $mm);
    }

    /** "16:35" → "4:35 pm"; "12:00" → "12:00 pm". */
    public static function horaLegible(string $hhmm): string
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));
        $sufijo = $h >= 12 ? 'pm' : 'am';
        $h12    = $h % 12 === 0 ? 12 : $h % 12;

        return sprintf('%d:%02d %s', $h12, $m, $sufijo);
    }

    /** Las líneas que se le dicen al cliente ("Lunes a viernes: 8:00 am – 5:00 pm"). */
    public static function lineasHorario(array $h): array
    {
        $lineas  = [];
        $cerrado = [];
        foreach (self::GRUPOS as $grupo => $nombre) {
            $dia = $h[$grupo] ?? null;
            if ($dia === null) {
                $cerrado[] = mb_strtolower($nombre);
                continue;
            }
            $lineas[] = "$nombre: " . self::horaLegible($dia['abre']) . ' – ' . self::horaLegible($dia['cierra']);
        }
        if (! empty($h['cerrado_en_festivos'])) $cerrado[] = 'festivos';

        if ($cerrado) {
            $lineas[] = ucfirst(implode(' y ', $cerrado)) . ': cerrado';
        }

        return $lineas;
    }

    // ── Días especiales ──────────────────────────────────────────────────────

    /**
     * Los días especiales desde hoy (Bogotá) hasta `$dias` adelante, de todas
     * las sedes (`tienda_id` null) y, si se pide, de una en particular.
     *
     * @return \Illuminate\Support\Collection<int, DiaEspecial>
     */
    public static function diasEspecialesProximos(int $dias = self::DIAS_ESPECIALES_ADELANTE)
    {
        if (! Esquema::tabla('dias_especiales')) return collect();

        $hoy = RangoFechas::hoy();

        return DiaEspecial::whereDate('fecha', '>=', $hoy->toDateString())
            ->whereDate('fecha', '<=', $hoy->copy()->addDays($dias)->toDateString())
            ->orderBy('fecha')->orderBy('id')
            ->get();
    }

    /** "Mié 24 dic: 8:00 am – 12:00 pm (Nochebuena)" / "Jue 25 dic: cerrado". */
    public static function lineaDiaEspecial(DiaEspecial $d): string
    {
        // A mano: el formato de Carbon en español pone puntos ("mié. 24 dic.").
        $fecha = Carbon::parse($d->fecha);
        $dias  = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
        $meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        $texto = $dias[$fecha->dayOfWeek] . ' ' . $fecha->day . ' ' . $meses[$fecha->month - 1] . ': ';
        $texto .= $d->cerrado || ! $d->abre || ! $d->cierra
            ? 'cerrado'
            : self::horaLegible($d->abre) . ' – ' . self::horaLegible($d->cierra);

        return $texto . ($d->nota ? " ({$d->nota})" : '');
    }

    // ── Sedes ────────────────────────────────────────────────────────────────

    /**
     * Las tiendas que se le dicen al cliente: abiertas, marcadas como
     * `visible_publico` y que no son la fábrica ni la sede de independientes
     * (aunque alguien las marque). Tienda Virtual y Feria quedan fuera porque
     * no están marcadas. El teléfono NO va: es interno (usuario, 2026-12-09).
     *
     * @return array<int, array{id:int, nombre:string, ciudad:?string, direccion:string, texto:string, maps_url:string, horario:?array}>
     */
    public static function sedesPublicas(): array
    {
        if (! Esquema::columna('tiendas', 'visible_publico')) return [];

        $q = Tienda::where('activa', true)
            ->where('visible_publico', true)
            ->where('es_fabrica', false)
            ->whereNotNull('direccion')->where('direccion', '!=', '');
        if (Esquema::columna('tiendas', 'es_independientes')) $q->where('es_independientes', false);

        return $q->orderBy('id')->get()->map(function (Tienda $t) {
            $texto = self::direccionCompleta($t->direccion, $t->ciudad);
            $horarioPropio = null;
            if (is_array($t->horario)) {
                try { $horarioPropio = self::normalizarHorario($t->horario); } catch (ValidationException) {}
            }

            return [
                'id'        => (int) $t->id,
                'nombre'    => trim((string) $t->nombre_publico) !== '' ? trim($t->nombre_publico) : $t->nombre,
                'ciudad'    => $t->ciudad,
                'direccion' => $t->direccion,
                'texto'     => $texto,
                'maps_url'  => $t->maps_url ?: 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($texto),
                'horario'   => $horarioPropio,
            ];
        })->all();
    }

    /** La dirección con la ciudad, sin repetirla si ya la trae. */
    public static function direccionCompleta(string $direccion, ?string $ciudad): string
    {
        $direccion = trim($direccion);
        $ciudad    = trim((string) $ciudad);
        if ($ciudad === '' || mb_stripos($direccion, $ciudad) !== false) return $direccion;

        return "$direccion, $ciudad";
    }

    // ── Lo que se le suma al panel del asesor ────────────────────────────────

    /**
     * Las tarjetas que Herramientas arma sola (no son filas de `herramientas`):
     * una por sede pública y el texto del horario. Tienen `automatica: true` y
     * un id de texto para que la pantalla no las confunda con las editables.
     */
    public static function herramientasAutomaticas(): array
    {
        $especiales = self::diasEspecialesProximos();
        $items = [];

        foreach (self::sedesPublicas() as $i => $s) {
            $sub = array_filter([$s['ciudad']]);
            if ($s['horario']) $sub[] = 'Horario propio: ' . implode(' · ', self::lineasHorario($s['horario']));
            foreach ($especiales->where('tienda_id', $s['id']) as $d) $sub[] = self::lineaDiaEspecial($d);

            $items[] = [
                'id'         => 'sede-' . $s['id'],
                'seccion'    => 'Sedes',
                'titulo'     => $s['nombre'],
                'tipo'       => 'direccion',
                'contenido'  => $s['texto'],
                'subtitulo'  => $sub ? implode("\n", $sub) : null,
                'icono'      => 'MapPinIcon',
                'activo'     => true,
                'orden'      => $i,
                'enlace'     => $s['maps_url'],
                'automatica' => true,
            ];
        }

        $horario = self::horario();
        if ($horario) {
            $texto = "Nuestro horario de atención es:\n" . implode("\n", self::lineasHorario($horario)) . ' 😊';
            $generales = $especiales->whereNull('tienda_id');
            if ($generales->isNotEmpty()) {
                $texto .= "\n\nDías especiales:\n" . $generales->map(fn ($d) => self::lineaDiaEspecial($d))->implode("\n");
            }

            $items[] = [
                'id'         => 'horario',
                'seccion'    => 'Textos rápidos',
                'titulo'     => 'Horario de atención',
                'tipo'       => 'texto',
                'contenido'  => $texto,
                'subtitulo'  => null,
                'icono'      => 'ClockIcon',
                'activo'     => true,
                'orden'      => -1,
                'automatica' => true,
            ];
        }

        return $items;
    }
}
