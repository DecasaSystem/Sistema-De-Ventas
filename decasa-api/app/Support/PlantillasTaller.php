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

        $espera = [];
        foreach ($carga as $paso => $n) {
            $ritmo = (int) ($hechos[$paso] ?? 0);
            if ($ritmo > 0 && $n > 0) $espera[$paso] = round($n / ($ritmo / self::DIAS_DE_RITMO), 1);
        }

        return $espera;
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
        $tipos = array_values(array_unique(array_filter($tipos, fn ($t) => isset($plantillas[$t]['dias']))));
        if (! $tipos) return null;

        $espera ??= self::esperaPorPaso();
        $mejor = null;
        foreach ($tipos as $tipo) {
            $p = $plantillas[$tipo];
            $cuello = null;
            $esperaMax = 0.0;
            foreach ($p['pasos'] as $paso) {
                if (($espera[$paso] ?? 0) > $esperaMax) { $esperaMax = $espera[$paso]; $cuello = $paso; }
            }
            $total = (int) $p['dias'] + (int) ceil($esperaMax);
            if (! $mejor || $total > $mejor['_total']) {
                $mejor = ['_total' => $total, 'tipo' => $tipo, 'dias_fabricacion' => (int) $p['dias'],
                          'dias_espera' => (int) ceil($esperaMax), 'paso_mas_cargado' => $cuello];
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
}
