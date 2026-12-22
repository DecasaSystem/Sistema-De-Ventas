<?php

namespace App\Support;

use App\Models\ProduccionPaso;
use App\Models\TipoProceso;
use App\Services\CargaDeTrabajo;
use App\Services\RangoFechas;
use Illuminate\Support\Facades\DB;

/**
 * Pasos del taller y días de fabricación por tipo de mueble (Gestión → Ajustes).
 *
 * Usuario, 2026-12-14: al arrancar una pieza los pasos se escogían a mano cada
 * vez, y la fecha prometida la ponía el vendedor sin saber cuánto tarda el
 * taller. Una plantilla por tipo de mueble dice qué pasos lleva (en orden) y
 * cuántos días de trabajo tarda. Con eso:
 *   - Producción arranca la pieza con esos pasos ya marcados (se pueden cambiar);
 *   - Nueva orden sugiere una fecha: los días del mueble más lo que espera en el
 *     paso más cargado de su receta (el ritmo de Carga de trabajo), contando
 *     solo días abiertos (CalendarioNegocio).
 *
 * El tipo de mueble es la plantilla de especificaciones (`constants/specsConfig.js`:
 * sofas, comedores, camas…); la pantalla lo saca con `resolverCategoria`.
 *
 * JSON en `configuracion.plantillas_taller`:
 *   { "sofas": { "pasos": ["esqueleto", "tapizado"], "dias": 15 }, … }
 * Solo se guardan los tipos que tienen algo. No toca plata.
 */
final class PlantillasTaller
{
    public const CLAVE = 'plantillas_taller';

    /** El ritmo de cada paso se saca de lo hecho en estas semanas (como Carga de trabajo). */
    private const DIAS_DE_RITMO = 28;

    private const MAX_DIAS = 180;

    /**
     * Capacidad de cada paso en piezas por semana, puesta a mano (auditoría ERP, Fase 2 paso 5;
     * usuario 2026-12-22: "arranca con el ritmo real de 4 semanas y se ajusta en Gestión"). JSON
     * en `configuracion.capacidad_taller`: { "tapizado": 6, … }. Un paso sin cifra va con su ritmo
     * real. Sirve para la fecha que alcanza el taller (esperaPorPaso).
     */
    public const CLAVE_CAPACIDAD = 'capacidad_taller';

    /** @return array<string, array{pasos: string[], dias: ?int}> */
    public static function todas(): array
    {
        if (! Esquema::tabla('configuracion')) return [];

        $valor = Configuracion::valor(self::CLAVE);
        $mapa  = $valor === null ? null : json_decode($valor, true);

        return is_array($mapa) ? self::limpiar($mapa) : [];
    }

    public static function definir(array $mapa): array
    {
        $limpio = self::limpiar($mapa);
        // Solo pasos que existen: un paso borrado en Producción no se cuela.
        if (Esquema::tabla('tipos_proceso')) {
            $existen = TipoProceso::pluck('clave')->all();
            foreach ($limpio as $tipo => &$p) {
                $p['pasos'] = array_values(array_intersect($p['pasos'], $existen));
            }
            unset($p);
            $limpio = array_filter($limpio, fn ($p) => $p['pasos'] || $p['dias']);
        }

        DB::table('configuracion')->updateOrInsert(
            ['clave' => self::CLAVE],
            ['valor' => json_encode((object) $limpio, JSON_UNESCAPED_UNICODE)],
        );
        Configuracion::olvidar();

        return $limpio;
    }

    private static function limpiar(array $mapa): array
    {
        $out = [];
        foreach ($mapa as $tipo => $p) {
            if (! is_string($tipo) || ! preg_match('/^[a-z_]{1,40}$/', $tipo) || ! is_array($p)) continue;

            $pasos = [];
            foreach ((array) ($p['pasos'] ?? []) as $clave) {
                if (is_string($clave) && preg_match('/^[a-z0-9_\-]{1,40}$/', $clave) && ! in_array($clave, $pasos, true)) {
                    $pasos[] = $clave;
                }
            }
            $dias = isset($p['dias']) && is_numeric($p['dias']) ? (int) $p['dias'] : null;
            if ($dias !== null && ($dias < 1 || $dias > self::MAX_DIAS)) $dias = null;

            if ($pasos || $dias) $out[$tipo] = ['pasos' => array_slice($pasos, 0, 20), 'dias' => $dias];
        }
        ksort($out);

        return $out;
    }

    /**
     * Cuántos días de trabajo tiene encima cada paso: lo que está en él o le
     * espera, al ritmo de lo que sacó en las últimas 4 semanas. La misma cuenta
     * que "días para ponerse al día" de Carga de trabajo, con dos consultas.
     *
     * @return array<string, float>
     */
    public static function esperaPorPaso(): array
    {
        [$carga, $hechos] = self::cargaYRitmo();
        $ajustada = self::capacidadAjustada();

        $espera = [];
        foreach ($carga as $paso => $n) {
            // Por día: la capacidad puesta en Gestión (piezas por semana ÷ 7) o el ritmo real.
            $porDia = isset($ajustada[$paso])
                ? $ajustada[$paso] / 7
                : ((int) ($hechos[$paso] ?? 0)) / self::DIAS_DE_RITMO;
            if ($porDia > 0 && $n > 0) $espera[$paso] = round($n / $porDia, 1);
        }

        return $espera;
    }

    /** @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection} lo que tiene encima cada paso y lo que sacó en 4 semanas */
    private static function cargaYRitmo(): array
    {
        $carga = ProduccionPaso::query()
            ->whereIn('estado', ['pendiente', 'en_proceso'])
            ->whereHas('produccion', fn ($q) => $q
                ->whereIn('estado', ['en_proceso', 'retrasado', 'pendiente_despachador'])
                ->where(fn ($s) => $s->whereNull('orden_item_id')
                    ->orWhereHas('ordenItem', fn ($i) => $i->whereNull('devuelto_en')
                        ->whereHas('orden', fn ($o) => $o->whereIn('estado', CargaDeTrabajo::ESTADOS_ORDEN_ABIERTA)))))
            ->selectRaw('tipo_proceso, COUNT(*) AS n')
            ->groupBy('tipo_proceso')
            ->pluck('n', 'tipo_proceso');

        $hechos = ProduccionPaso::query()
            ->where('estado', 'completado')
            ->where('completado_at', '>=', now()->subDays(self::DIAS_DE_RITMO))
            ->selectRaw('tipo_proceso, COUNT(*) AS n')
            ->groupBy('tipo_proceso')
            ->pluck('n', 'tipo_proceso');

        return [$carga, $hechos];
    }

    /** @return array<string, float> piezas por semana puestas a mano, por paso */
    public static function capacidadAjustada(): array
    {
        if (! Esquema::tabla('configuracion')) return [];
        $mapa = json_decode((string) Configuracion::valor(self::CLAVE_CAPACIDAD), true);
        if (! is_array($mapa)) return [];

        $out = [];
        foreach ($mapa as $paso => $v) {
            if (is_string($paso) && preg_match('/^[a-z0-9_\-]{1,40}$/', $paso) && is_numeric($v) && $v > 0) {
                $out[$paso] = round(min((float) $v, 1000), 1);
            }
        }

        return $out;
    }

    /** Guarda la capacidad; un paso en blanco o en 0 vuelve a su ritmo real. */
    public static function definirCapacidad(array $mapa): array
    {
        $limpio = [];
        $existen = Esquema::tabla('tipos_proceso') ? TipoProceso::pluck('clave')->all() : null;
        foreach ($mapa as $paso => $v) {
            if (! is_string($paso) || ! is_numeric($v) || $v <= 0) continue;
            if ($existen !== null && ! in_array($paso, $existen, true)) continue;
            $limpio[$paso] = round(min((float) $v, 1000), 1);
        }
        ksort($limpio);
        DB::table('configuracion')->updateOrInsert(['clave' => self::CLAVE_CAPACIDAD], ['valor' => json_encode((object) $limpio)]);
        Configuracion::olvidar();

        return $limpio;
    }

    /**
     * Cada paso del taller con lo que tiene encima, su ritmo real (piezas por semana en las últimas
     * 4) y la capacidad puesta a mano, para Gestión.
     *
     * @return array<int, array{clave:string, nombre:string, carga:int, real:float, ajustada:?float, espera_dias:?float}>
     */
    public static function capacidad(): array
    {
        [$carga, $hechos] = self::cargaYRitmo();
        $ajustada = self::capacidadAjustada();
        $espera = self::esperaPorPaso();
        $pasos = Esquema::tabla('tipos_proceso')
            ? TipoProceso::when(Esquema::columna('tipos_proceso', 'activo'), fn ($q) => $q->where('activo', true))->orderBy('orden')->get(['clave', 'nombre'])->map(fn ($t) => [$t->clave, $t->nombre])->all()
            : [];
        $claves = array_column($pasos, 0);
        foreach (array_keys($carga->all() + $hechos->all()) as $k) {
            if (! in_array($k, $claves, true)) $pasos[] = [$k, ProduccionPaso::labelProceso($k)];
        }

        return array_map(fn ($p) => [
            'clave'       => $p[0],
            'nombre'      => $p[1],
            'carga'       => (int) ($carga[$p[0]] ?? 0),
            'real'        => round(((int) ($hechos[$p[0]] ?? 0)) / (self::DIAS_DE_RITMO / 7), 1),
            'ajustada'    => $ajustada[$p[0]] ?? null,
            'espera_dias' => $espera[$p[0]] ?? null,
        ], $pasos);
    }

    /**
     * La fecha sugerida para lo que lleva una orden: el tipo que más tarda manda.
     * Sin plantilla con días para ninguno, null (no se inventa una fecha).
     *
     * @param  string[]  $tipos
     * @return array{fecha:string, dias_fabricacion:int, dias_espera:int, paso_mas_cargado:?string, tipo:string}|null
     */
    public static function fechaSugerida(array $tipos, ?array $espera = null): ?array
    {
        $plantillas = self::todas();
        // Cada mueble: un tipo suelto ("sofas") o, desde 2026-12-14,
        // ['tipo' => …, 'hechos' => [pasos], 'prefabricado' => [...]] cuando hay
        // prefabricados de ese producto (ver conPrefabricados): los pasos que ya
        // traen no se cuentan.
        $items = [];
        foreach ($tipos as $t) {
            $it = is_array($t) ? $t : ['tipo' => $t];
            if (isset($plantillas[$it['tipo'] ?? '']['dias'])) $items[] = $it;
        }
        if (! $items) return null;

        $espera ??= self::esperaPorPaso();
        $mejor = null;
        foreach ($items as $it) {
            $tipo = $it['tipo'];
            $p = $plantillas[$tipo];
            $hechos = array_values(array_intersect($it['hechos'] ?? [], $p['pasos']));
            $quedan = array_values(array_diff($p['pasos'], $hechos));
            // Los días son del mueble entero: con pasos ya hechos se cuenta la
            // parte que falta, en proporción a los pasos (ej. 2 de 4 → la mitad).
            $dias = (int) $p['dias'];
            if ($hechos && $p['pasos']) $dias = (int) ceil($dias * count($quedan) / count($p['pasos']));

            $cuello = null;
            $esperaMax = 0.0;
            foreach ($quedan as $paso) {
                if (($espera[$paso] ?? 0) > $esperaMax) { $esperaMax = $espera[$paso]; $cuello = $paso; }
            }
            $total = $dias + (int) ceil($esperaMax);
            if (! $mejor || $total > $mejor['_total']) {
                $mejor = ['_total' => $total, 'tipo' => $tipo, 'dias_fabricacion' => $dias,
                          'dias_espera' => (int) ceil($esperaMax), 'paso_mas_cargado' => $cuello,
                          'con_prefabricado' => $hechos && ! empty($it['prefabricado'])
                              ? $it['prefabricado'] + ['pasos_hechos' => count($hechos), 'de' => count($p['pasos'])]
                              : null];
            }
        }

        // Se cuentan días abiertos desde mañana (hoy ya está en curso).
        $d = RangoFechas::hoy()->startOfDay();
        for ($faltan = $mejor['_total']; $faltan > 0;) {
            $d = $d->addDay();
            if (CalendarioNegocio::estaAbierto($d)) $faltan--;
        }
        unset($mejor['_total']);

        if ($mejor['paso_mas_cargado'] && Esquema::tabla('tipos_proceso')) {
            $mejor['paso_mas_cargado'] = TipoProceso::where('clave', $mejor['paso_mas_cargado'])->value('nombre')
                ?? $mejor['paso_mas_cargado'];
        }

        return ['fecha' => $d->toDateString(), ...$mejor];
    }

    /**
     * Los muebles de una orden con lo que ya hay hecho en Prefabricados
     * (usuario, 2026-12-14: "hay 4 esqueletos listos: alcanza antes").
     *
     * @param  array<int, array{tipo: string, producto_id?: int, medida?: string, cantidad?: int}>  $muebles
     */
    public static function conPrefabricados(array $muebles): array
    {
        if (! Esquema::tabla('prefabricados')) return $muebles;
        $plantillas = self::todas();
        $orden = Esquema::tabla('tipos_proceso')
            ? TipoProceso::orderBy('orden')->pluck('clave')->all() : [];

        foreach ($muebles as &$m) {
            if (empty($m['producto_id'])) continue;
            $fila = \App\Models\Prefabricado::filaDe((int) $m['producto_id'], $m['medida'] ?? null)
                ?? \App\Models\Prefabricado::filaDe((int) $m['producto_id'], null);
            $cant = max(1, (int) ($m['cantidad'] ?? 1));
            if (! $fila || ! $fila->etapa || $fila->cantidad < $cant) continue;

            // Hechos: los pasos de la plantilla que van antes o en el paso
            // al que llega el prefabricado (en el orden de Producción).
            $hasta = array_search($fila->etapa, $orden, true);
            if ($hasta === false) continue;
            $pasos = $plantillas[$m['tipo']]['pasos'] ?? [];
            $m['hechos'] = array_values(array_filter($pasos, function ($paso) use ($orden, $hasta) {
                $i = array_search($paso, $orden, true);
                return $i !== false && $i <= $hasta;
            }));
            $m['prefabricado'] = [
                'hay'   => (int) $fila->cantidad,
                'hasta' => TipoProceso::where('clave', $fila->etapa)->value('nombre') ?? $fila->etapa,
            ];
        }

        return $muebles;
    }
}
