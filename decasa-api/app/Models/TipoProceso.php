<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Un proceso del taller: pelar, tapizar, lacar, lo que el taller necesite.
 *
 * Los mantiene el supervisor desde Producción, sin tocar código.
 */
class TipoProceso extends Model
{
    protected $table = 'tipos_proceso';

    protected $fillable = ['clave', 'nombre', 'descripcion', 'color', 'orden', 'activo'];

    protected function casts(): array
    {
        return [
            'activo'   => 'boolean',
            'orden'    => 'integer',
        ];
    }

    /** Colores que el front sabe pintar. */
    public const COLORES = [
        'orange', 'teal', 'indigo', 'yellow', 'purple', 'pink',
        'rose', 'stone', 'blue', 'green', 'red', 'slate',
    ];

    /**
     * Las dos líneas de trabajo del taller.
     *
     * Una pieza es de una o de la otra —restaurar el mueble del cliente, o
     * hacer uno nuevo—, y sale sola de `orden_items.es_restauracion`. Una
     * PERSONA en cambio puede estar en las dos, que es lo que dice `AMBAS`.
     */
    public const LINEA_NORMAL       = 'normal';
    public const LINEA_RESTAURACION = 'restauracion';
    public const LINEA_AMBAS        = 'ambas';

    public const LINEAS = [self::LINEA_NORMAL, self::LINEA_RESTAURACION];

    /** La línea que le toca a una pieza. */
    public static function lineaDe(bool $esRestauracion): string
    {
        return $esRestauracion ? self::LINEA_RESTAURACION : self::LINEA_NORMAL;
    }

    /**
     * clave → nombre, para no consultar la tabla por cada paso de cada lista.
     * Se rearma sola en la siguiente petición, así que un cambio se ve al momento.
     */
    private static ?array $cacheNombres = null;

    public static function nombreDe(string $clave): string
    {
        if (self::$cacheNombres === null) {
            self::$cacheNombres = static::pluck('nombre', 'clave')->all();
        }
        // Un paso viejo cuyo tipo ya no está en el catálogo se sigue leyendo:
        // el trabajo se hizo, aunque el proceso ya no se ofrezca.
        return self::$cacheNombres[$clave] ?? $clave;
    }

    public static function olvidarCache(): void
    {
        self::$cacheNombres = null;
        self::$cacheSepara  = null;
        self::$cacheGrupos  = null;
        self::$cachePrefab  = null;
    }

    /**
     * Categorías de pasos (usuario, 2026-12-21: "algunos pasos son para
     * restaurar muebles y otros para hacerlos… crear tipo categorías y
     * seleccionar los pasos para meterlos en esas categorías").
     *
     * Las crea el supervisor con el nombre que quiera ("Producción",
     * "Restauración") y mete cada paso en una o varias. Cada categoría dice
     * si es la de muebles nuevos, la de restauraciones, las dos o ninguna
     * (solo para ordenar). Si ninguna categoría es de un tipo de pieza, ahí
     * salen todos los pasos, como siempre: nada cambia hasta que se armen.
     *
     * Vive en `configuracion` (JSON) y no en tablas: es una lista corta que
     * solo maneja el supervisor, como las listas de fabricación.
     */
    public const USO_NUEVO        = 'nuevo';
    public const USO_RESTAURACION = 'restauracion';
    public const USOS = [self::USO_NUEVO, self::USO_RESTAURACION];
    /** Prefabricados NO es una categoría: es su propio ajuste (ver pasosDePrefabricados). */
    public const USO_PREFABRICADO = 'prefabricado';

    private static ?array $cacheGrupos = null;
    private static ?array $cachePrefab = null;

    /** @return array<int, array{id:string, nombre:string, pasos:array<string>, usos:array<string>}> */
    public static function grupos(): array
    {
        if (self::$cacheGrupos !== null) return self::$cacheGrupos;
        $crudo = DB::table('configuracion')->where('clave', 'grupos_procesos')->value('valor');
        $lista = json_decode((string) $crudo, true);

        return self::$cacheGrupos = is_array($lista) ? array_values($lista) : [];
    }

    public static function guardarGrupos(array $grupos): void
    {
        DB::table('configuracion')->updateOrInsert(
            ['clave' => 'grupos_procesos'],
            ['valor' => json_encode(array_values($grupos), JSON_UNESCAPED_UNICODE)],
        );
        self::$cacheGrupos = array_values($grupos);
    }

    /**
     * Qué pasos se pueden escoger en Prefabricados (usuario, 2026-12-21: "no
     * es otra categoría: se selecciona alguna categoría o los pasos uno por
     * uno"). Lo arma el super admin: categorías completas (traen todos sus
     * pasos y siguen a la categoría: un paso que se le agregue después
     * también sale) y/o pasos sueltos.
     *
     * @return array{grupos: array<string>, pasos: array<string>}
     */
    public static function ajustePrefabricados(): array
    {
        if (self::$cachePrefab !== null) return self::$cachePrefab;
        $crudo = DB::table('configuracion')->where('clave', 'pasos_prefabricados')->value('valor');
        $d = json_decode((string) $crudo, true);

        return self::$cachePrefab = [
            'grupos' => array_values((array) ($d['grupos'] ?? [])),
            'pasos'  => array_values((array) ($d['pasos'] ?? [])),
        ];
    }

    public static function guardarAjustePrefabricados(array $grupos, array $pasos): void
    {
        $d = ['grupos' => array_values(array_unique($grupos)), 'pasos' => array_values(array_unique($pasos))];
        DB::table('configuracion')->updateOrInsert(
            ['clave' => 'pasos_prefabricados'],
            ['valor' => json_encode($d, JSON_UNESCAPED_UNICODE)],
        );
        self::$cachePrefab = $d;
    }

    /**
     * Las claves de los pasos que se ofrecen en un sitio ('nuevo',
     * 'restauracion' o 'prefabricado'), o null = todos los pasos, como antes.
     */
    public static function pasosPara(string $uso): ?array
    {
        if ($uso === self::USO_PREFABRICADO) {
            $a = self::ajustePrefabricados();
            if (! $a['grupos'] && ! $a['pasos']) return null;
            $deGrupos = array_filter(self::grupos(), fn ($g) => in_array($g['id'] ?? null, $a['grupos'], true));

            return array_values(array_unique(array_merge($a['pasos'], ...array_map(fn ($g) => $g['pasos'] ?? [], array_values($deGrupos)))));
        }

        $con = array_filter(self::grupos(), fn ($g) => in_array($uso, $g['usos'] ?? [], true));
        if (! $con) return null;

        return array_values(array_unique(array_merge(...array_map(fn ($g) => $g['pasos'] ?? [], array_values($con)))));
    }

    /**
     * ¿El taller lleva las restauraciones aparte de lo nuevo?
     *
     * Con el interruptor apagado la línea no decide nada: quien está en un
     * proceso lo trabaja entero, como siempre. Encendido, cada quien ve solo
     * la línea que le tocó (y quien quedó en 'ambas' las sigue viendo las dos).
     *
     * Es una casilla y no una estructura aparte a propósito: esto puede
     * cambiar, y volver atrás tiene que costar un clic.
     */
    private static ?bool $cacheSepara = null;

    public static function separaRestauraciones(): bool
    {
        return self::$cacheSepara ??= (bool) DB::table('configuracion')
            ->where('clave', 'produccion_separa_restauraciones')
            ->value('valor');
    }

    public static function definirSeparacion(bool $activo): void
    {
        DB::table('configuracion')->updateOrInsert(
            ['clave' => 'produccion_separa_restauraciones'],
            ['valor' => $activo ? '1' : '0'],
        );
        self::$cacheSepara = $activo;
    }

    /**
     * Trabajadores asignados a este proceso, con la línea que lleva cada uno.
     */
    public function trabajadores()
    {
        return $this->belongsToMany(Usuario::class, 'proceso_trabajadores', 'tipo_proceso_id', 'usuario_id')
            ->withPivot('linea');
    }

}
