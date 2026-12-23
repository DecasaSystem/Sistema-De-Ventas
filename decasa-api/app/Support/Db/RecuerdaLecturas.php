<?php

namespace App\Support\Db;

use Closure;

/**
 * Dentro de una misma carga, la misma pregunta a la base se hace una vez.
 *
 * Cada consulta es un viaje de ~200 ms (la base está lejos del servidor) y hay
 * pantallas que preguntan lo mismo muchas veces: el Excel de Pagos pendientes
 * calcula 13 meses y en cada uno volvía a leer metas, reglas y equipos
 * (2026-12-23). Aquí se guarda la respuesta de cada SELECT y, si llega otro
 * idéntico (mismo SQL y mismos valores), se devuelve una copia sin ir a la base.
 *
 * Cuándo NO se usa lo guardado, para que nunca salga algo viejo:
 *   - Solo está prendido mientras se atiende un GET (middleware RecordarLecturas).
 *     Crear, pagar, editar, la cola y las tareas leen siempre de la base.
 *   - Cualquier cosa que no sea un SELECT (insertar, actualizar, borrar), abrir
 *     o deshacer una transacción y un SELECT … FOR UPDATE lo borran todo.
 *   - Al terminar la petición se borra.
 *
 * Las filas se devuelven clonadas porque hay código que las modifica (los
 * totales de Bonificaciones les suman encima).
 */
trait RecuerdaLecturas
{
    /** Una respuesta más grande que esto no se guarda, ni más filas que estas en total. */
    private const MAX_FILAS       = 3000;
    private const MAX_FILAS_TOTAL = 30000;

    private bool $recordando = false;

    /** @var array<string, array> */
    private array $lecturas = [];
    private int $filasGuardadas = 0;

    public function recordarLecturas(bool $si): void
    {
        $this->recordando = $si;
        $this->olvidarLecturas();
    }

    public function olvidarLecturas(): void
    {
        $this->lecturas = [];
        $this->filasGuardadas = 0;
    }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        if (! $this->recordando || $fetchUsing || $this->pretending() || ! self::sePuedeRecordar($query)) {
            return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
        }

        $clave = $query . '|' . serialize($this->prepareBindings($bindings));
        if (isset($this->lecturas[$clave])) return self::copia($this->lecturas[$clave]);

        $filas = parent::select($query, $bindings, $useReadPdo, $fetchUsing);
        $n = count($filas);
        if ($n <= self::MAX_FILAS && $this->filasGuardadas + $n <= self::MAX_FILAS_TOTAL) {
            $this->lecturas[$clave] = self::copia($filas);
            $this->filasGuardadas += $n;
        }

        return $filas;
    }

    /** Por aquí pasa todo lo que se le manda a la base. */
    protected function run($query, $bindings, Closure $callback)
    {
        if ($this->lecturas && ! self::sePuedeRecordar($query)) $this->olvidarLecturas();

        return parent::run($query, $bindings, $callback);
    }

    public function beginTransaction()
    {
        $this->olvidarLecturas();
        parent::beginTransaction();
    }

    public function rollBack($toLevel = null)
    {
        parent::rollBack($toLevel);
        $this->olvidarLecturas();
    }

    private static function sePuedeRecordar(string $sql): bool
    {
        return preg_match('/^[\s(]*(select|pragma)\b/i', $sql) === 1
            && preg_match('/\b(for update|for share|lock in share mode|rand\(|random\()/i', $sql) !== 1;
    }

    private static function copia(array $filas): array
    {
        return array_map(fn ($f) => is_object($f) ? clone $f : $f, $filas);
    }
}
