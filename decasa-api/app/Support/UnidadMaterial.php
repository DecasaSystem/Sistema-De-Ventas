<?php

namespace App\Support;

/**
 * Unidad canónica de un material (`materiales.unidad_norm`): la que ve el cotizador
 * para decir cuántas láminas, metros o tablas lleva un mueble.
 *
 * La migración `2026_07_14_120000_normalizar_materiales` la llenó una vez, y desde
 * entonces nadie la ponía al día: un material creado en la app quedaba sin ella, y uno al
 * que le cambiaban "METRO" por "LAMINA" seguía en `metro` para la IA mientras el costo se
 * multiplicaba por el precio de la lámina. Mismo mapa que la migración, más las palabras
 * con que empiezan las unidades escritas a mano ("LAMINA DE 18 MM" → lamina).
 */
class UnidadMaterial
{
    /** Igual que en la migración: unidad escrita → unidad canónica */
    private const MAPA = [
        'lamina'   => ['LAMINA', 'LAMINAS', 'LAMINA 3 x 1,22 MTS', 'LAMINA DE 12 "', 'LAMINA DE 15 M,M',
                       'LAMINA DE 18 M,M', 'LAMINA DE 2,44 X 1,22', 'LAMINA DE 244 X 122',
                       'LAMINA DE 3,00 X 122', 'LAMINA DE TRIPLEX DE 4 M.M', 'LAMINA EN CEDRO',
                       'LAMINAS DE 122 X 244', 'LAMINAS DE 244 X 151'],
        'sabana'   => ['SABANA', 'SABANAS'],
        'metro'    => ['METRO', 'METROS', 'MTS', 'MRTROS', 'METROS DE 44'],
        'tabla'    => ['TABLA', 'TABLAS', 'TABLA DE PINO 33 X 14 X 396', 'TABLAS DE 33 X 14 X 396',
                       'TABLAS DE PINO', 'TABLAS DE SAJO', 'JUEGO DE TABLAS'],
        'telera'   => ['TELERA', 'TELERAS', 'TELERAS DE PINO IMPORTADO'],
        'tira'     => ['TIRA', 'TIRAS', 'TIRAS DE 33 X 14'],
        'pulgada'  => ['PULGADAS', 'PULGADAS DE CEDRO'],
        'botella'  => ['BOTELLA', 'BOTELLAS', 'BOTELLA DE PL'],
        'juego'    => ['JUEGO', 'JUEGOS', 'JUEGO    PINTADA', 'JUEGO PINTADA', 'JUEGO DE', 'JUEGOS CON TUERCAS',
                       'JUEGOS DE 35', 'JUEGOS DE 40', 'C-15 (juego x 2 unidades)',
                       'CLIK CLAK (juego x 2 unidades)', 'PARES'],
        'bolsa'    => ['BOLSAS'],
        'carril'   => ['CARRILES'],
        'tornillo' => ['TORNILLOS', 'TORNILLOS 2"'],
        'piel'     => ['PIELEAS', 'PIELES'],
        'unidad'   => ['UNIDAD', 'UNIDADES', 'UNIDADES CON TUERCAS', 'BOTONES', 'BOMBILLOS', 'BRAZOS',
                       'MANIJAS', 'PATAS', 'TUBINO', 'TUBINOS', 'CONICAS', 'ESPEJO', 'VIDRIO',
                       'VIDRIO 10 M.M', 'HERRAJE', 'HERRAJE PARA CAMA', 'HIERRO', 'ESQUELETO',
                       'BASE', 'BASE CAMA', 'TOMA CON PUERTOS', 'TRONCO', 'COMPLETO', 'CORTE',
                       'MADERA', 'COMPRA ARMADA', 'COMPRA BOGOTA'],
    ];

    /** Primera palabra de una unidad escrita a mano → canónica (sin tildes, en mayúscula). */
    private const PRIMERA_PALABRA = [
        'LAMINA' => 'lamina', 'LAMINAS' => 'lamina',
        'SABANA' => 'sabana', 'SABANAS' => 'sabana',
        'METRO' => 'metro', 'METROS' => 'metro', 'MTS' => 'metro', 'MT' => 'metro', 'M' => 'metro',
        'TABLA' => 'tabla', 'TABLAS' => 'tabla',
        'TELERA' => 'telera', 'TELERAS' => 'telera',
        'TIRA' => 'tira', 'TIRAS' => 'tira',
        'PULGADA' => 'pulgada', 'PULGADAS' => 'pulgada',
        'BOTELLA' => 'botella', 'BOTELLAS' => 'botella',
        'JUEGO' => 'juego', 'JUEGOS' => 'juego', 'PAR' => 'juego', 'PARES' => 'juego',
        'BOLSA' => 'bolsa', 'BOLSAS' => 'bolsa',
        'CARRIL' => 'carril', 'CARRILES' => 'carril',
        'TORNILLO' => 'tornillo', 'TORNILLOS' => 'tornillo',
        'PIEL' => 'piel', 'PIELES' => 'piel',
        'UNIDAD' => 'unidad', 'UNIDADES' => 'unidad', 'UND' => 'unidad', 'UN' => 'unidad', 'U' => 'unidad',
    ];

    /** null si no hay unidad (el cotizador cae a "unidad"); 'otro' si no se reconoce. */
    public static function normalizar(?string $unidad): ?string
    {
        $u = trim((string) $unidad);
        if ($u === '') return null;

        $clave = self::clave($u);
        foreach (self::MAPA as $norm => $variantes) {
            foreach ($variantes as $v) {
                if (self::clave($v) === $clave) return $norm;
            }
        }

        $primera = strtok($clave, ' .,(');
        return self::PRIMERA_PALABRA[$primera] ?? 'otro';
    }

    /**
     * La cantidad de un renglón de receta está en una unidad y el material del catálogo se
     * cobra en otra (la receta dice "metros", el material se cobra por "lámina"): el costo sale mal
     * y nadie lo nota (mejora 7, usuario 2026-12-04). No se convierte nada: solo se avisa.
     * Si alguna de las dos no se reconoce ('otro' o vacía) no se marca, para no llenar de
     * avisos lo que vino del Excel con unidades escritas a mano.
     */
    public static function distintas(?string $unidadItem, ?string $unidadMaterial, ?string $normMaterial = null): bool
    {
        $a = self::normalizar($unidadItem);
        $b = $normMaterial ?: self::normalizar($unidadMaterial);

        return $a && $b && $a !== 'otro' && $b !== 'otro' && $a !== $b;
    }

    /**
     * Cuántos renglones de cada receta tienen una unidad distinta a la de su material.
     *
     * @param  int[]|null  $fichaIds  null = todas
     * @return array<int, int>  ficha_id => renglones
     */
    public static function distintasPorFicha(?array $fichaIds = null): array
    {
        $q = \Illuminate\Support\Facades\DB::table('ficha_tecnica_items as fti')
            ->join('materiales as m', 'm.id', '=', 'fti.material_id')
            ->where('fti.es_mano_obra', false)
            ->when($fichaIds !== null, fn ($q) => $q->whereIn('fti.ficha_tecnica_id', $fichaIds ?: [0]));
        $cols = ['fti.ficha_tecnica_id', 'fti.unidad', 'm.unidad as m_unidad'];
        if (Esquema::columna('materiales', 'unidad_norm')) $cols[] = 'm.unidad_norm';

        $out = [];
        foreach ($q->get($cols) as $r) {
            if (self::distintas($r->unidad, $r->m_unidad, $r->unidad_norm ?? null)) {
                $out[$r->ficha_tecnica_id] = ($out[$r->ficha_tecnica_id] ?? 0) + 1;
            }
        }

        return $out;
    }

    /** Mayúsculas, sin tildes y con un solo espacio entre palabras. */
    private static function clave(string $s): string
    {
        $s = strtr(mb_strtoupper($s), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
        return trim(preg_replace('/\s+/', ' ', $s));
    }
}
