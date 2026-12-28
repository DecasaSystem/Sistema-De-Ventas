<?php

namespace App\Support;

use App\Models\Auditoria;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Escribe la bitácora de auditoría (tabla `auditoria`).
 *
 * Por qué no se escribe cada renglón apenas pasa: cada consulta a la base
 * cuesta ~200 ms (Render en Oregón, Aiven en Nueva York). Crear una orden con
 * cinco productos dispararía seis escrituras de más. Dentro de una
 * transacción los renglones se juntan y se escriben de un solo INSERT cuando
 * la transacción se confirma; si se deshace, se descartan con ella (nunca
 * queda en la bitácora algo que no pasó). Fuera de una transacción se
 * escribe de una vez: es un solo cambio.
 *
 * Que la bitácora falle nunca frena el trabajo: se anota en el log y sigue.
 */
class RegistroAuditoria
{
    /** Renglones esperando que se confirme la transacción: [nivel, fila]. */
    private static array $pendientes = [];

    private static bool $programado = false;

    /** Apagada (migraciones de datos, comandos masivos, pruebas que no la quieren). */
    private static bool $apagada = false;

    private static ?bool $hayTabla = null;

    /** La conexión de lo pendiente (para no arrastrarlo a otra prueba o trabajo). */
    private static ?int $conexion = null;

    /** Campos que no vale la pena anotar en ningún modelo. */
    private const SIEMPRE_FUERA = ['updated_at'];

    /** Campos que se anotan como "cambió" sin mostrar el valor. */
    private const SECRETOS = ['password', 'remember_token', 'google_id', 'token', 'secret', 'dos_pasos_secreto', 'dos_pasos_codigos'];

    /** Lo más largo que se guarda de un valor (fotos en base64, textos enormes). */
    private const LARGO_MAXIMO = 1000;

    public static function anotar(Model $modelo, string $accion): void
    {
        if (self::$apagada || ! self::hayTabla()) {
            return;
        }

        try {
            $cambios = self::cambiosDe($modelo, $accion);
            if ($accion === 'actualizado' && $cambios === []) {
                return;
            }

            $fila = [
                'modelo'         => class_basename($modelo),
                'registro_id'    => (int) $modelo->getKey(),
                'accion'         => $accion,
                'cambios'        => $cambios === [] ? null : json_encode($cambios, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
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
        } catch (\Throwable $e) {
            Log::warning('No se pudo anotar en la bitácora de auditoría', ['error' => $e->getMessage()]);
        }
    }

    /** Escribe lo que esté esperando (lo llama la confirmación de la transacción). */
    public static function guardarPendientes(): void
    {
        $filas = array_column(self::$pendientes, 1);
        self::$pendientes = [];
        self::$programado = false;

        if ($filas) {
            self::escribir($filas);
        }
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

    /**
     * La transacción (o un punto intermedio) se deshizo: se descarta lo que se
     * anotó dentro de lo que se deshizo. Lo llama el escucha de
     * `TransactionRolledBack` (AppServiceProvider).
     */
    public static function alDeshacer(int $nivelQueQueda): void
    {
        self::$pendientes = array_values(array_filter(
            self::$pendientes,
            fn ($p) => $p[0] <= $nivelQueQueda
        ));
        if (self::$pendientes === []) {
            self::$programado = false;
        }
    }

    /** Corre algo sin anotarlo en la bitácora (p. ej. una migración de datos masiva). */
    public static function sinAnotar(callable $hacer): mixed
    {
        $antes = self::$apagada;
        self::$apagada = true;
        try {
            return $hacer();
        } finally {
            self::$apagada = $antes;
        }
    }

    /**
     * Para `CachesDePeticion`: entre pruebas o trabajos no se arrastra nada.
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
        self::$conexion   = null;
    }

    /**
     * Qué cambió. Al actualizar, solo los campos tocados con su valor de antes
     * y de después; al crear, lo que quedó guardado; al borrar, lo que tenía.
     */
    private static function cambiosDe(Model $modelo, string $accion): array
    {
        $fuera = array_merge(self::SIEMPRE_FUERA, method_exists($modelo, 'camposSinAuditar') ? $modelo->camposSinAuditar() : []);

        if ($accion === 'actualizado') {
            $cambios = [];
            foreach ($modelo->getChanges() as $campo => $despues) {
                if (in_array($campo, $fuera, true)) continue;
                $antes = $modelo->getRawOriginal($campo);
                if (self::mismoValor($antes, $despues)) continue;
                $cambios[$campo] = self::esSecreto($campo)
                    ? ['(oculto)', '(cambió)']
                    : [self::recortar($antes), self::recortar($despues)];
            }
            return $cambios;
        }

        $valores = $accion === 'eliminado' ? $modelo->getRawOriginal() : $modelo->getAttributes();
        $foto = [];
        foreach ($valores as $campo => $valor) {
            if (in_array($campo, $fuera, true) || $campo === 'created_at' || $valor === null) continue;
            $foto[$campo] = self::esSecreto($campo) ? '(oculto)' : self::recortar($valor);
        }

        return $accion === 'eliminado'
            ? array_map(fn ($v) => [$v, null], $foto)
            : array_map(fn ($v) => [null, $v], $foto);
    }

    /** "150000.00" y 150000 son lo mismo; Eloquent a veces marca sucio lo que no cambió. */
    private static function mismoValor($a, $b): bool
    {
        if ($a === $b) return true;
        if ($a === null || $b === null) return false;
        if (is_numeric($a) && is_numeric($b)) return (float) $a === (float) $b;
        if (is_bool($a) || is_bool($b)) return (int) $a === (int) $b;

        return (string) $a === (string) $b;
    }

    private static function esSecreto(string $campo): bool
    {
        foreach (self::SECRETOS as $s) {
            if ($campo === $s || str_ends_with($campo, '_' . $s)) return true;
        }
        return false;
    }

    private static function recortar($valor)
    {
        if ($valor instanceof \DateTimeInterface) {
            return $valor->format('Y-m-d H:i:s');
        }
        if (is_array($valor) || is_object($valor)) {
            $valor = json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        if (is_string($valor) && mb_strlen($valor) > self::LARGO_MAXIMO) {
            return mb_substr($valor, 0, self::LARGO_MAXIMO) . '…';
        }
        return $valor;
    }

    private static function quienYDesdeDonde(): array
    {
        $usuario = null;
        try {
            $usuario = auth()->user();
        } catch (\Throwable) {
            // Sin sesión (cola, consola): queda sin usuario.
        }

        $enConsola = app()->runningInConsole() && ! app()->runningUnitTests();
        $origen = $enConsola
            ? (self::esTrabajoDeCola() ? 'cola' : 'consola')
            : 'web';

        $request = $enConsola ? null : request();

        return [
            'usuario_id'     => $usuario?->getKey(),
            'usuario_nombre' => $usuario ? mb_substr((string) ($usuario->nombre ?? $usuario->name ?? ''), 0, 120) : null,
            'origen'         => $origen,
            'ruta'           => $request ? mb_substr($request->method() . ' ' . $request->path(), 0, 160) : null,
            'ip'             => $request?->ip(),
        ];
    }

    private static function esTrabajoDeCola(): bool
    {
        $argv = $_SERVER['argv'] ?? [];
        return in_array('queue:work', $argv, true) || in_array('queue:listen', $argv, true);
    }

    private static function escribir(array $filas): void
    {
        try {
            foreach (array_chunk($filas, 200) as $trozo) {
                Auditoria::query()->insert($trozo);
            }
        } catch (\Throwable $e) {
            Log::warning('No se pudo escribir la bitácora de auditoría', [
                'error' => $e->getMessage(),
                'filas' => count($filas),
            ]);
        }
    }

    /**
     * Las pruebas montan sus tablas a mano y muchas no traen `auditoria`; en
     * producción la crea la migración. `Esquema` lo recuerda en la caché (no
     * cuesta un viaje a la base en cada petición).
     */
    private static function hayTabla(): bool
    {
        return self::$hayTabla ??= Esquema::tabla('auditoria');
    }
}
