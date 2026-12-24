<?php

namespace App\Services;

use App\Models\Tienda;
use App\Support\Esquema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Dónde está cada cosa de la Reserva (usuario, 2026-12-24).
 *
 * Los apartados no tienen stock propio: reparten el que ya existe. La regla que
 * se cumple siempre es que lo ubicado nunca pasa del total. Cuando algo sale
 * de la fábrica por cualquier camino (surtido, traslado, entrega, salida…) se
 * descuenta primero de lo que está "Sin apartado" y, solo si no alcanza, del
 * apartado que más tenga.
 *
 * `$col` dice de qué es la fila: 'producto_id' (terminados) o
 * 'prefabricado_id' (prefabricados).
 */
class SeccionesReserva
{
    public const PRODUCTO     = 'producto_id';
    public const PREFABRICADO = 'prefabricado_id';

    private const TABLA = 'reserva_seccion_existencias';

    private static ?bool $hayTabla = null;
    private static ?int $fabrica = null;
    private static ?bool $hayFilas = null;

    /** Se pregunta una vez por petición: esto se mira en cada salida de stock. */
    public static function hay(): bool
    {
        return self::$hayTabla ??= Esquema::tabla(self::TABLA);
    }

    /** Para `CachesDePeticion`. */
    public static function olvidarCache(): void
    {
        self::$hayTabla = null;
        self::$fabrica = null;
        self::$hayFilas = null;
    }

    /**
     * Lo ubicado de varios productos o prefabricados, de una sola consulta.
     *
     * @return array<int, array<int, array{seccion_id:int, cantidad:int}>>
     */
    public static function de(string $col, array $ids): array
    {
        if (! $ids || ! self::hay()) return [];

        $out = [];
        $filas = DB::table(self::TABLA)->whereIn($col, $ids)->where('cantidad', '>', 0)
            ->orderBy('seccion_id')->get([$col . ' as dueno', 'seccion_id', 'cantidad']);
        foreach ($filas as $f) {
            $out[(int) $f->dueno][] = ['seccion_id' => (int) $f->seccion_id, 'cantidad' => (int) $f->cantidad];
        }

        return $out;
    }

    /**
     * Deja lo ubicado dentro del total: si sobra, se quita del apartado que más
     * tenga. No hace nada si cabe.
     */
    public static function cuadrar(string $col, int $id, int $total): void
    {
        if (! self::hay() || ! self::hayFilas()) return;

        $filas = DB::table(self::TABLA)->where($col, $id)
            ->orderByDesc('cantidad')->orderBy('id')->get(['id', 'cantidad']);
        $sobra = (int) $filas->sum('cantidad') - max(0, $total);

        foreach ($filas as $f) {
            if ($sobra <= 0) break;
            $quita = min($sobra, (int) $f->cantidad);
            self::dejar((int) $f->id, (int) $f->cantidad - $quita);
            $sobra -= $quita;
        }
    }

    /**
     * El kardex avisa que bajó el stock de un producto en una tienda. Solo
     * importa la fábrica. Se mira al confirmar la transacción (con el total ya
     * final) y nunca frena la operación que lo causó.
     */
    public static function salio(int $productoId, int $tiendaId): void
    {
        try {
            if (! self::hay() || ! self::hayFilas() || $tiendaId !== self::fabricaId()) return;

            DB::afterCommit(function () use ($productoId, $tiendaId) {
                try {
                    if (! DB::table(self::TABLA)->where(self::PRODUCTO, $productoId)->exists()) return;
                    $total = (int) DB::table('inventario')
                        ->where('producto_id', $productoId)->where('tienda_id', $tiendaId)
                        ->value('cantidad_disponible');
                    self::cuadrar(self::PRODUCTO, $productoId, $total);
                } catch (\Throwable $e) {
                    Log::warning('[reserva] no se pudieron cuadrar los apartados', ['producto' => $productoId, 'error' => $e->getMessage()]);
                }
            });
        } catch (\Throwable $e) {
            Log::warning('[reserva] no se pudieron cuadrar los apartados', ['producto' => $productoId, 'error' => $e->getMessage()]);
        }
    }

    /** Pone $n unidades más en un apartado (lo que entra con apartado escogido). */
    public static function sumar(string $col, int $id, int $seccionId, int $n): void
    {
        if ($n <= 0) return;
        self::exigirSeccion($seccionId);

        $fila = DB::table(self::TABLA)->where('seccion_id', $seccionId)->where($col, $id)
            ->lockForUpdate()->first(['id', 'cantidad']);
        if ($fila) {
            self::dejar((int) $fila->id, (int) $fila->cantidad + $n);
        } else {
            DB::table(self::TABLA)->insert(['seccion_id' => $seccionId, $col => $id, 'cantidad' => $n]);
            self::$hayFilas = true;
        }
    }

    /**
     * Antes de sacar $n unidades: la persona dijo de dónde salen (0 = de lo que
     * está sin apartado). 422 si allí no hay tantas. $total es lo que hay antes
     * de sacar.
     */
    public static function sacar(string $col, int $id, int $seccionId, int $n, int $total): void
    {
        if (! self::hay()) return;

        $filas = DB::table(self::TABLA)->where($col, $id)->lockForUpdate()->get(['id', 'seccion_id', 'cantidad']);

        if ($seccionId === 0) {
            $sin = max(0, $total - (int) $filas->sum('cantidad'));
            if ($n > $sin) abort(422, "Sin apartado solo hay {$sin}. Escoge de qué apartado salen las demás.");
            return;
        }

        self::exigirSeccion($seccionId);
        $fila = $filas->firstWhere('seccion_id', $seccionId);
        $hay  = (int) ($fila->cantidad ?? 0);
        if ($n > $hay) {
            $nombre = DB::table('reserva_secciones')->where('id', $seccionId)->value('nombre');
            abort(422, "En \"{$nombre}\" solo hay {$hay}.");
        }
        self::dejar((int) $fila->id, $hay - $n);
    }

    /**
     * Guarda el reparto completo de un producto o prefabricado: lo que no se
     * nombre queda sin apartado.
     *
     * @param  array<int, array{seccion_id:int, cantidad:int}>  $reparto
     */
    public static function repartir(string $col, int $id, array $reparto, int $total): void
    {
        $porSeccion = [];
        foreach ($reparto as $r) {
            $n = (int) $r['cantidad'];
            if ($n > 0) $porSeccion[(int) $r['seccion_id']] = ($porSeccion[(int) $r['seccion_id']] ?? 0) + $n;
        }

        $suma = array_sum($porSeccion);
        if ($suma > $total) {
            abort(422, "Solo hay {$total} y estás ubicando {$suma}.");
        }
        foreach (array_keys($porSeccion) as $seccionId) self::exigirSeccion($seccionId);

        DB::table(self::TABLA)->where($col, $id)->delete();
        foreach ($porSeccion as $seccionId => $n) {
            DB::table(self::TABLA)->insert(['seccion_id' => $seccionId, $col => $id, 'cantidad' => $n]);
        }
        self::$hayFilas = null;
    }

    private static function exigirSeccion(int $seccionId): void
    {
        if (! DB::table('reserva_secciones')->where('id', $seccionId)->exists()) {
            abort(422, 'Ese apartado ya no existe. Vuelve a abrir la pantalla.');
        }
    }

    private static function dejar(int $filaId, int $cantidad): void
    {
        $q = DB::table(self::TABLA)->where('id', $filaId);
        $cantidad > 0 ? $q->update(['cantidad' => $cantidad]) : $q->delete();
    }

    /** Sin nada ubicado (lo normal hasta que usen apartados) no se consulta más. */
    private static function hayFilas(): bool
    {
        return self::$hayFilas ??= DB::table(self::TABLA)->exists();
    }

    private static function fabricaId(): int
    {
        return self::$fabrica ??= (int) Tienda::where('es_fabrica', true)->value('id');
    }
}
