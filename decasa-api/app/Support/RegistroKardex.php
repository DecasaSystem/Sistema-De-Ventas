<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Escribe el kardex (tabla `kardex`): el libro único del inventario.
 *
 * Por qué se captura aquí y no en cada pantalla: el stock se mueve en ~100
 * lugares de 19 archivos (órdenes, entregas, surtidos, traslados, Reserva,
 * devoluciones, garantías, telas…) y solo la mitad dejaba rastro en
 * `inventario_movimientos`. Los modelos del stock llevan el trait
 * `LlevaKardex`, que avisa aquí de todo cambio de saldo: guardar, `increment`,
 * `decrement`, `update` y `delete`, sobre el registro o con una consulta
 * (`Inventario::where(...)->increment(...)`). Ningún sitio tiene que
 * acordarse; un sitio nuevo queda cubierto solo.
 *
 * Lo que NO ve: `DB::table('inventario')->…` (se salta los modelos). Para eso
 * está `kardex:conciliar`, que cada noche compara la suma del libro con el
 * saldo guardado y anota la diferencia como "descuadre".
 *
 * Igual que la bitácora de auditoría (cada consulta cuesta ~200 ms): dentro de
 * una transacción los renglones se juntan y van en un solo INSERT al
 * confirmar; si se deshace, se descartan. Que el libro falle nunca frena la
 * venta: se anota en el log y sigue.
 */
class RegistroKardex
{
    /** Renglones esperando la confirmación: [nivel de transacción, fila]. */
    private static array $pendientes = [];

    private static bool $programado = false;

    private static bool $apagado = false;

    private static ?bool $hayTabla = null;

    /** Documento que se está trabajando (pila: un documento puede abrir otro). */
    private static array $documentos = [];

    /**
     * Motivo que dejó `inventario_movimientos` en esta misma transacción, por
     * producto/variante y tienda: el libro lo toma si no tiene uno propio.
     */
    private static array $motivos = [];

    /** La conexión de lo pendiente (para no arrastrarlo a otra prueba o trabajo). */
    private static ?int $conexion = null;

    /** Segmento de la dirección → tipo de documento ("ordenes/{id}" → orden). */
    private const DOCUMENTOS = [
        'ordenes'       => 'orden',
        'cotizaciones'  => 'cotizacion',
        'surtidos'      => 'surtido',
        'traslados'     => 'traslado',
        'devoluciones'  => 'devolucion',
        'garantias'     => 'garantia',
        'entregas'      => 'entrega',
        'mis-entregas'  => 'entrega',
        'despacho'      => 'despacho',
        'rutas'         => 'ruta',
        'produccion'    => 'produccion',
        'prefabricados' => 'prefabricado',
        'productos'     => 'producto',
        'variantes'     => 'variante',
        'compras'       => 'compra',
        'reserva'       => 'reserva',
        'inventario'    => 'inventario',
        'telas'         => 'tela',
        'catalogo-telas' => 'tela',
    ];

    // ── Lo que llaman los modelos (trait LlevaKardex) ─────────────────────

    /** Un registro del stock se creó, cambió o borró. */
    public static function delModelo(Model $modelo, string $accion): void
    {
        if (! self::activo()) return;

        try {
            $def = $modelo::kardexDefinicion();
            $llave = self::llaveDelModelo($modelo, $def, $accion === 'eliminado');
            if ($llave === null) return;

            foreach ($def['campos'] as $columna => $campo) {
                if ($accion === 'creado') {
                    $nuevo = self::numero($modelo->getAttribute($columna));
                    if ($nuevo === null || $nuevo == 0.0) continue;
                    self::mover($def, $llave, $columna, $nuevo, $nuevo);
                } elseif ($accion === 'eliminado') {
                    $antes = self::numero($modelo->getRawOriginal($columna));
                    if ($antes === null || $antes == 0.0) continue;
                    self::mover($def, $llave, $columna, -$antes, 0.0);
                } else {
                    if (! array_key_exists($columna, $modelo->getChanges())) continue;
                    $nuevo = self::numero($modelo->getAttribute($columna));
                    $antes = self::numero($modelo->getRawOriginal($columna)) ?? 0.0;
                    if ($nuevo === null || $nuevo == $antes) continue;
                    self::mover($def, $llave, $columna, $nuevo - $antes, $nuevo);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[kardex] no se pudo anotar el cambio de un registro', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Un cambio de saldo. `$llave` = columnas del kardex (producto_id,
     * tienda_id…) con su valor; `$columna` = la del stock que cambió.
     */
    public static function mover(array $def, array $llave, string $columna, float $cantidad, ?float $saldo): void
    {
        if (! self::activo() || $cantidad == 0.0) return;

        $campo = $def['campos'][$columna] ?? null;
        if ($campo === null) return;

        // Salió stock de un producto: si era de la fábrica, lo ubicado en los
        // apartados de la Reserva no puede quedar por encima del total. Se
        // engancha aquí porque por aquí pasa todo cambio de stock.
        if ($campo === 'disponible' && $cantidad < 0 && $def['nivel'] === 'producto') {
            \App\Services\SeccionesReserva::salio((int) ($llave['producto_id'] ?? 0), (int) ($llave['tienda_id'] ?? 0));
        }

        $tipo = $campo === 'disponible'
            ? ($cantidad > 0 ? 'entrada' : 'salida')
            : ($cantidad > 0 ? 'apartado' : 'soltado');

        $doc = end(self::$documentos) ?: self::documentoDeLaRuta();

        $fila = [
            'nivel'          => $def['nivel'],
            'producto_id'    => $llave['producto_id'] ?? null,
            'variante_id'    => $llave['variante_id'] ?? null,
            'config_id'      => $llave['config_id'] ?? null,
            'tienda_id'      => $llave['tienda_id'] ?? null,
            'tela_id'        => $llave['tela_id'] ?? null,
            'campo'          => $campo,
            'tipo'           => $tipo,
            'cantidad'       => round($cantidad, 2),
            'saldo'          => $saldo === null ? null : round($saldo, 2),
            'documento_tipo' => $doc['tipo'] ?? null,
            'documento_id'   => $doc['id'] ?? null,
            'motivo'         => isset($doc['motivo']) ? mb_substr((string) $doc['motivo'], 0, 200) : null,
            'created_at'     => now(),
        ] + self::quienYDesdeDonde();

        $nivel = DB::transactionLevel();
        if ($nivel === 0) {
            self::escribir([$fila]);
            return;
        }

        self::$pendientes[] = [$nivel, $fila];
        self::$conexion = spl_object_id(DB::connection());
        if (! self::$programado) {
            self::$programado = true;
            DB::afterCommit(fn () => self::guardarPendientes());
        }
    }

    /**
     * `inventario_movimientos` guardó un motivo ("Entrega orden #12…"): los
     * renglones del libro de esta transacción sin motivo propio lo toman.
     */
    public static function motivoDelMovimiento(?int $productoId, ?int $varianteId, ?int $tiendaId, ?string $motivo): void
    {
        if (! $motivo || ! $tiendaId || DB::transactionLevel() === 0) return;

        if ($productoId) self::$motivos["producto:$productoId:$tiendaId"] = $motivo;
        if ($varianteId) self::$motivos["variante:$varianteId:$tiendaId"] = $motivo;
    }

    /** Tabla del stock → su modelo (los que llevan el kardex). */
    public const MODELOS = [
        'inventario'                        => \App\Models\Inventario::class,
        'inventario_variantes'              => \App\Models\InventarioVariante::class,
        'inventario_variante_configs'       => \App\Models\InventarioVarianteConfig::class,
        'inventario_variante_combinaciones' => \App\Models\InventarioVarianteCombinacion::class,
        'catalogo_telas'                    => \App\Models\CatalogoTela::class,
    ];

    /**
     * Para el código que escoge la tabla en una variable: la consulta por el
     * modelo si es del stock (queda en el kardex), `DB::table` si no.
     * `RegistroKardex::consulta($tabla)->where('id', $id)->update([...])`.
     */
    public static function consulta(string $tabla)
    {
        $modelo = self::MODELOS[$tabla] ?? null;
        if (! $modelo) {
            return DB::table($tabla);
        }

        // Sin tocar updated_at: igual que el DB::table al que reemplaza.
        $m = new $modelo;
        $m->timestamps = false;

        return $m->newQuery();
    }

    // ── Documento ─────────────────────────────────────────────────────────

    /**
     * Corre algo diciendo de qué documento son los movimientos que haga:
     * `RegistroKardex::documento('surtido', $id, 'Surtido aceptado', fn () => …)`.
     * Sin esto, el libro lo saca de la dirección de la petición.
     */
    public static function documento(string $tipo, ?int $id, ?string $motivo, callable $hacer): mixed
    {
        self::$documentos[] = ['tipo' => $tipo, 'id' => $id, 'motivo' => $motivo];
        try {
            return $hacer();
        } finally {
            array_pop(self::$documentos);
        }
    }

    // ── Transacciones ─────────────────────────────────────────────────────

    public static function guardarPendientes(): void
    {
        $filas = array_column(self::$pendientes, 1);
        $motivos = self::$motivos;
        self::$pendientes = [];
        self::$programado = false;
        self::$motivos = [];

        if (! $filas) return;

        foreach ($filas as &$f) {
            if ($f['motivo'] !== null || $f['tienda_id'] === null) continue;
            $clave = $f['producto_id'] ? "producto:{$f['producto_id']}:{$f['tienda_id']}"
                : ($f['variante_id'] && $f['nivel'] === 'variante' ? "variante:{$f['variante_id']}:{$f['tienda_id']}" : null);
            if ($clave && isset($motivos[$clave])) {
                $f['motivo'] = mb_substr($motivos[$clave], 0, 200);
            }
        }
        unset($f);

        self::escribir($filas);
    }

    /**
     * Una transacción de adentro se confirmó: lo suyo pasa a ser de la de
     * afuera. Sin esto, si después otra de adentro (al mismo nivel) se
     * deshacía, se llevaba también lo de la que sí se confirmó.
     */
    public static function alConfirmar(int $nivelQueQueda): void
    {
        foreach (self::$pendientes as &$p) {
            if ($p[0] > $nivelQueQueda) $p[0] = $nivelQueQueda;
        }
        unset($p);
    }

    /** Lo deshecho no pasó: se descarta (escucha de `TransactionRolledBack`). */
    public static function alDeshacer(int $nivelQueQueda): void
    {
        self::$pendientes = array_values(array_filter(self::$pendientes, fn ($p) => $p[0] <= $nivelQueQueda));
        if (self::$pendientes === []) {
            self::$programado = false;
            self::$motivos = [];
        }
    }

    /** Corre algo sin anotarlo (migraciones de datos, limpiezas de prueba). */
    public static function sinAnotar(callable $hacer): mixed
    {
        $antes = self::$apagado;
        self::$apagado = true;
        try {
            return $hacer();
        } finally {
            self::$apagado = $antes;
        }
    }

    public static function activo(): bool
    {
        return ! self::$apagado && self::hayTabla();
    }

    /**
     * Para `CachesDePeticion`.
     *
     * Lo pendiente de una transacción abierta NO se suelta: `olvidarTodo()` se
     * llama también a mitad de una petición (Bonificaciones lo hace para sacar
     * sus fotos) y antes se llevaba lo que faltaba escribir. Solo se suelta si
     * no hay transacción o si es otra conexión (otra prueba, otro trabajo).
     */
    public static function olvidar(): void
    {
        self::$hayTabla = null;

        $mismaConexion = self::$conexion !== null && self::$conexion === spl_object_id(DB::connection());
        if ($mismaConexion && DB::transactionLevel() > 0) {
            return;
        }

        self::$pendientes = [];
        self::$programado = false;
        self::$documentos = [];
        self::$motivos = [];
        self::$conexion = null;
    }

    // ── Por dentro ────────────────────────────────────────────────────────

    /**
     * La llave del renglón sacada del registro. Si el registro se cargó sin
     * esas columnas (un `select` corto), se buscan por su id.
     */
    private static function llaveDelModelo(Model $modelo, array $def, bool $borrado): ?array
    {
        $valores = $borrado ? $modelo->getRawOriginal() : $modelo->getAttributes();
        $faltan = array_diff(array_keys($def['llave']), array_keys($valores));

        if ($faltan && $modelo->getKey()) {
            $extra = (array) DB::table($modelo->getTable())->where($modelo->getKeyName(), $modelo->getKey())->first($faltan);
            $valores += $extra;
        }

        $llave = [];
        foreach ($def['llave'] as $columna => $destino) {
            if (! array_key_exists($columna, $valores)) return null;
            $llave[$destino] = $valores[$columna] === null ? null : (int) $valores[$columna];
        }

        return $llave;
    }

    private static function numero($v): ?float
    {
        return is_numeric($v) ? (float) $v : null;
    }

    /**
     * "POST api/ordenes/12/estado" → orden #12. El primer `{parámetro}` de la
     * ruta y el segmento que va antes.
     */
    private static function documentoDeLaRuta(): array
    {
        try {
            if (app()->runningInConsole() && ! app()->runningUnitTests()) return [];
            $ruta = request()->route();
            if (! $ruta || ! is_object($ruta)) return [];

            $segmentos = explode('/', $ruta->uri());
            foreach ($segmentos as $i => $s) {
                if (! preg_match('/^\{(\w+)\??\}$/', $s, $m)) continue;
                $anterior = $segmentos[$i - 1] ?? null;
                $valor = $ruta->parameter($m[1]);
                if (! $anterior || ! is_numeric($valor)) return [];
                return [
                    'tipo' => self::DOCUMENTOS[$anterior] ?? mb_substr($anterior, 0, 30),
                    'id'   => (int) $valor,
                ];
            }
        } catch (\Throwable) {
            // Sin petición (cola, consola): sin documento.
        }

        return [];
    }

    private static function quienYDesdeDonde(): array
    {
        $usuario = null;
        try {
            $usuario = auth()->user();
        } catch (\Throwable) {
        }

        $enConsola = app()->runningInConsole() && ! app()->runningUnitTests();
        $argv = $_SERVER['argv'] ?? [];
        $origen = $enConsola
            ? ((in_array('queue:work', $argv, true) || in_array('queue:listen', $argv, true)) ? 'cola' : 'consola')
            : 'web';
        $request = $enConsola ? null : request();

        return [
            'usuario_id'     => $usuario?->getKey(),
            'usuario_nombre' => $usuario ? mb_substr((string) ($usuario->nombre ?? ''), 0, 120) : null,
            'origen'         => $origen,
            'ruta'           => $request ? mb_substr($request->method() . ' ' . $request->path(), 0, 160) : null,
        ];
    }

    private static function escribir(array $filas): void
    {
        try {
            foreach (array_chunk($filas, 200) as $trozo) {
                DB::table('kardex')->insert($trozo);
            }
        } catch (\Throwable $e) {
            Log::warning('[kardex] no se pudo escribir el libro', ['error' => $e->getMessage(), 'filas' => count($filas)]);
        }
    }

    private static function hayTabla(): bool
    {
        return self::$hayTabla ??= Esquema::tabla('kardex');
    }
}
