<?php

namespace App\Support;

use App\Jobs\AvisarIntentosDeEntrada;
use App\Models\Usuario;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;

/**
 * Freno para el que adivina contraseñas de UNA cuenta (auditoría, S6).
 *
 * El límite de la ruta va por la dirección de internet, y en Render esa es la
 * del intermediario: la misma para todos. Frenaba a la empresa entera y no a
 * quien probaba claves de una sola persona. Aquí se cuenta por cuenta: a los
 * INTENTOS fallos seguidos hay que esperar, y cada fallo más alarga la espera.
 *
 * El intento se anota ANTES de revisar la contraseña y con candado: si no, cien
 * peticiones al tiempo alcanzaban a pasar antes de que se contara la primera.
 *
 * Vive en la misma caché del límite de peticiones (archivos, un solo
 * contenedor): no le cuesta viajes a la base. Un despliegue la borra.
 */
class FrenoDeEntrada
{
    public const INTENTOS = 5;

    /** Minutos de espera: tras el 5.º fallo, el 6.º, el 7.º y de ahí en adelante. */
    public const ESPERAS = [1, 5, 15, 30];

    private const HORAS_QUE_SE_RECUERDA = 24;

    /**
     * Aparta un intento. `espera` > 0 = segundos que faltan (no se revisa nada);
     * con 0 se puede probar y `fallos` es cuántos van si este también falla.
     *
     * `$huella`: algo que cambia cuando cambia la contraseña. Con contraseña
     * nueva se empieza de cero: si un supervisor se la acaba de cambiar porque
     * no podía entrar, no tiene por qué seguir esperando.
     *
     * @return array{espera:int, fallos:int}
     */
    public static function apartar(string $llave, string $huella = ''): array
    {
        $cache = self::cache();
        $clave = self::clave($llave);

        try {
            return $cache->lock($clave . ':candado', 10)->block(3, function () use ($cache, $clave, $huella) {
                $ahora = now()->timestamp;
                $va = $cache->get($clave);
                if (! is_array($va) || ($va['huella'] ?? '') !== $huella) {
                    $va = ['fallos' => 0, 'hasta' => 0, 'huella' => $huella];
                }
                if ($va['hasta'] > $ahora) {
                    return ['espera' => $va['hasta'] - $ahora, 'fallos' => $va['fallos']];
                }

                $va['fallos']++;
                $va['hasta'] = $ahora + self::minutosTras($va['fallos']) * 60;
                $cache->put($clave, $va, now()->addHours(self::HORAS_QUE_SE_RECUERDA));

                return ['espera' => 0, 'fallos' => $va['fallos']];
            });
        } catch (LockTimeoutException) {
            // Una avalancha sobre la misma cuenta: que espere su turno.
            return ['espera' => 5, 'fallos' => self::INTENTOS];
        }
    }

    /**
     * Para lo que se escribe ya adentro (contraseña o código): revisa con el
     * mismo freno y, si falla, contesta 422 en `$campo` o 429 si hay que esperar.
     */
    public static function exigir(string $llave, Usuario $yo, string $campo, string $falla, callable $revisar): void
    {
        $freno = self::apartar($llave, substr(hash('sha256', (string) $yo->password), 0, 12));
        if ($freno['espera'] > 0) {
            throw new HttpResponseException(response()->json([
                'message' => 'Demasiados intentos. Espera ' . self::enPalabras($freno['espera']) . ' y vuelve a intentar.',
                'espera'  => $freno['espera'],
            ], 429));
        }
        if (! $revisar()) {
            if ($freno['fallos'] === self::INTENTOS) AvisarIntentosDeEntrada::dispatch($yo->id, $campo === 'codigo');
            throw new HttpResponseException(response()->json([
                'message' => $falla . self::loQueSigue($freno['fallos']), 'errors' => [$campo => [$falla]],
            ], 422));
        }
        self::soltar($llave);
    }

    /** Acertó: se olvida lo que llevaba. */
    public static function soltar(string $llave): void
    {
        self::cache()->forget(self::clave($llave));
    }

    public static function minutosTras(int $fallos): int
    {
        if ($fallos < self::INTENTOS) return 0;

        return self::ESPERAS[min($fallos - self::INTENTOS, count(self::ESPERAS) - 1)];
    }

    /** "1 minuto", "15 minutos", "20 segundos". */
    public static function enPalabras(int $segundos): string
    {
        if ($segundos < 60) return $segundos . ($segundos === 1 ? ' segundo' : ' segundos');
        $min = (int) ceil($segundos / 60);

        return $min . ($min === 1 ? ' minuto' : ' minutos');
    }

    /** Lo que se agrega al "no es correcta" para que nadie se trabe sin saber por qué. */
    public static function loQueSigue(int $fallos): string
    {
        $quedan = self::INTENTOS - $fallos;
        if ($quedan <= 0) return ' Para volver a intentar espera ' . self::enPalabras(self::minutosTras($fallos) * 60) . '.';
        if ($quedan <= 2) return $quedan === 1 ? ' Te queda 1 intento antes de tener que esperar.' : " Te quedan {$quedan} intentos antes de tener que esperar.";

        return '';
    }

    private static function clave(string $llave): string
    {
        return 'freno-entrada:' . hash('sha256', $llave);
    }

    private static function cache()
    {
        return Cache::store(config('cache.limiter'));
    }
}
