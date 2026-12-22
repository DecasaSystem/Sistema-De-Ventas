<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Lo común de las tablas de estados (órdenes, piezas del taller, surtidos):
 * cada una dice sus estados (NOMBRES) y por dónde se pasa de uno a otro
 * (PASOS), y su modelo llama `vigilar` antes de guardar.
 *
 * Un paso que no está en PASOS:
 *  - en las pruebas (ESTADOS_ORDEN_ESTRICTO=true en phpunit.xml) revienta: un
 *    camino nuevo tiene que entrar a la tabla, con su porqué;
 *  - en producción NO frena: queda en el log como "[estado-…]" con la línea
 *    del código que lo hizo. Así un camino que las pruebas no cubren no tumba
 *    una entrega a mitad de camino. Cuando el log lleve semanas limpio, se
 *    prende el modo estricto también allá. Un solo interruptor para todas las
 *    tablas (`app.estados_orden_estricto`).
 *
 * Solo ve lo que se guarda con el modelo. Un `Modelo::where(...)->update()`
 * no pasa por aquí: los que quedan están listados en docs/PROYECTO.md §6.1.
 */
abstract class TablaDeEstados
{
    public const NOMBRES = [];

    public const PASOS = [];

    /** "una orden", "una pieza del taller"… para los mensajes. */
    abstract protected static function que(): string;

    /** Llave del log y del contexto: "orden", "produccion"… */
    abstract protected static function llave(): string;

    public static function nombre(?string $estado): string
    {
        return static::NOMBRES[$estado] ?? (string) $estado;
    }

    /** ¿El sistema puede pasar de `$de` a `$a`? Quedarse en el mismo siempre vale. */
    public static function sePuede(?string $de, ?string $a): bool
    {
        if ($de === null || $de === $a) return true;

        return in_array($a, static::PASOS[$de] ?? [], true);
    }

    /** Lo llama el modelo antes de guardar. */
    public static function vigilar(Model $modelo): void
    {
        if (! $modelo->isDirty('estado')) return;

        $de = $modelo->getOriginal('estado');
        $a  = $modelo->estado;
        if (static::sePuede($de, $a)) return;

        $texto = 'No se puede pasar ' . static::que() . ' de "' . static::nombre($de) . '" a "' . static::nombre($a) . '"';

        if (config('app.estados_orden_estricto')) {
            throw new \DomainException($texto . ' (#' . $modelo->getKey() . '). Si es un camino nuevo, agrégalo a '
                . class_basename(static::class) . '::PASOS con su porqué.');
        }

        Log::warning('[estado-' . static::llave() . '] ' . $texto, [
            static::llave() => $modelo->getKey(),
            'de'            => $de,
            'a'             => $a,
            'sitio'         => self::sitio(),
            'ruta'          => request()?->path(),
        ]);
    }

    /** La primera línea de la app que pidió el cambio (para el log). */
    private static function sitio(): ?string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 50) as $f) {
            $archivo = str_replace('\\', '/', $f['file'] ?? '');
            if ($archivo === '' || str_contains($archivo, '/vendor/')
                || str_contains($archivo, '/app/Models/')
                || preg_match('#/app/Support/(TablaDeEstados|Estados\w+)\.php$#', $archivo)) {
                continue;
            }

            return preg_replace('#^.*/(app|tests|routes)/#', '$1/', $archivo) . ':' . ($f['line'] ?? 0);
        }

        return null;
    }
}
