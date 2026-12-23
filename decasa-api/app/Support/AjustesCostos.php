<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Lo general del costo de fabricación que no es un material ni una hora de trabajo
 * (usuario, 2026-12-04, mejora 6 del análisis de Costos):
 *
 * - **Desperdicio** (% sobre los materiales): la tela que sobra del corte, la madera que se
 *   pierde. Cada receta puede tener el suyo (`fichas_tecnicas.pct_desperdicio`); si no, usa este.
 * - **Indirectos** (% sobre materiales + desperdicio + mano de obra): transporte, luz,
 *   arriendo y demás gastos de la fábrica repartidos en cada mueble.
 *
 * De fábrica los dos en 0 %: así nadie ve cambiar un costo hasta que los ponga en Tarifas.
 * Se guardan en `configuracion`; el cotizador, las recetas y el simulador los leen de aquí.
 */
class AjustesCostos
{
    public const CLAVE_DESPERDICIO = 'costos_pct_desperdicio';
    public const CLAVE_INDIRECTOS  = 'costos_pct_indirectos';

    public static function pctDesperdicio(): float
    {
        return self::pct(self::CLAVE_DESPERDICIO);
    }

    public static function pctIndirectos(): float
    {
        return self::pct(self::CLAVE_INDIRECTOS);
    }

    /**
     * Factor con el que se sugiere el precio de una RESTAURACIÓN (costo × factor). Antes era un
     * ×1,8 escrito en el texto que se le mandaba a la IA; ahora lo multiplica el código y se
     * cambia en Tarifas (mejora 10). De fábrica 1,8: lo mismo de siempre.
     */
    public const CLAVE_FACTOR_RESTAURACION = 'factor_venta_restauracion';
    public const FACTOR_RESTAURACION_DEFAULT = 1.8;

    public static function factorRestauracion(): float
    {
        if (! Esquema::tabla('configuracion')) return self::FACTOR_RESTAURACION_DEFAULT;
        $v = DB::table('configuracion')->where('clave', self::CLAVE_FACTOR_RESTAURACION)->value('valor');

        return is_numeric($v) && (float) $v > 0 ? (float) $v : self::FACTOR_RESTAURACION_DEFAULT;
    }

    /**
     * Las reglas del negocio que el cotizador de IA tiene que respetar al armar una receta
     * ("los comedores y las sillas se venden por separado", "todo se fabrica a pedido"…).
     * Fase 5 (usuario, 2026-12-23): eran de Decasa y estaban escritas en el texto que se le
     * manda a la IA (BomBuilder); ahora cada empresa escribe las suyas en Costos → Tarifas. La
     * migración 2026_12_28_000001 le guardó a Decasa las de siempre. De fábrica, ninguna.
     * Un renglón = una regla.
     */
    public const CLAVE_REGLAS_COTIZADOR = 'costos_reglas_cotizador';
    public const MAX_REGLAS_COTIZADOR   = 3000;

    public static function reglasCotizador(): string
    {
        if (! Esquema::tabla('configuracion')) return '';

        return trim((string) Configuracion::valor(self::CLAVE_REGLAS_COTIZADOR));
    }

    /** Sin espacios de más ni renglones vacíos repetidos; vacío = sin reglas propias. */
    public static function guardarReglasCotizador(string $texto): string
    {
        $lineas = array_map(fn ($l) => rtrim(preg_replace('/[ \t]+/u', ' ', $l)), explode("\n", str_replace("\r", '', $texto)));
        $limpio = trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lineas)));

        DB::table('configuracion')->updateOrInsert(
            ['clave' => self::CLAVE_REGLAS_COTIZADOR],
            ['valor' => $limpio, 'updated_at' => now()],
        );
        Configuracion::olvidar();

        return $limpio;
    }

    public static function guardar(string $clave, float $pct): void
    {
        DB::table('configuracion')->updateOrInsert(
            ['clave' => $clave],
            ['valor' => (string) round($pct, 2), 'updated_at' => now()],
        );
        Configuracion::olvidar();
    }

    /**
     * Lo que suman el desperdicio y los indirectos a un costo de materiales y mano de obra.
     * La misma cuenta en las recetas, el cotizador y el simulador.
     *
     * @return array{desperdicio: float, indirectos: float, total: float}
     */
    public static function extras(float $materiales, float $manoObra, ?float $pctDesperdicio = null, ?float $pctIndirectos = null): array
    {
        $pd = $pctDesperdicio ?? self::pctDesperdicio();
        $pi = $pctIndirectos ?? self::pctIndirectos();

        $desperdicio = round($materiales * $pd / 100, 2);
        $indirectos  = round(($materiales + $desperdicio + $manoObra) * $pi / 100, 2);

        return [
            'desperdicio' => $desperdicio,
            'indirectos'  => $indirectos,
            'total'       => round($materiales + $desperdicio + $manoObra + $indirectos, 2),
        ];
    }

    private static function pct(string $clave): float
    {
        // Sin la tabla (esquemas de prueba hechos a mano) no hay ajustes: 0 %, lo de siempre
        if (! Esquema::tabla('configuracion')) return 0.0;
        $v = Configuracion::valor($clave, [self::CLAVE_DESPERDICIO, self::CLAVE_INDIRECTOS]);

        return is_numeric($v) ? max(0.0, min(100.0, (float) $v)) : 0.0;
    }
}
