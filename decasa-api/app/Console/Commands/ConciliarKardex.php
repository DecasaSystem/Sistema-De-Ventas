<?php

namespace App\Console\Commands;

use App\Support\Esquema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Revisa que el kardex cuadre: la suma de los renglones de cada fila del
 * stock tiene que dar el saldo guardado. Lo que no cuadra es un cambio que no
 * pasó por los modelos (un `DB::table(...)`, un arreglo a mano en la base, la
 * versión vieja que siguió sirviendo unos segundos al desplegar): se anota
 * como renglón "descuadre" para que el libro vuelva a cuadrar y la
 * diferencia quede a la vista, con su fecha.
 *
 * Corre cada noche (routes/console.php). `--solo-revisar` dice qué no cuadra
 * sin anotar nada.
 */
class ConciliarKardex extends Command
{
    protected $signature = 'kardex:conciliar {--solo-revisar : Solo decir qué no cuadra, sin anotarlo}';

    protected $description = 'Compara la suma del kardex con el saldo de cada fila del stock y anota los descuadres';

    /** [tabla, nivel, llave (columna => columna del kardex), campos (columna => campo)] */
    public const NIVELES = [
        ['inventario',                        'producto',    ['producto_id' => 'producto_id', 'tienda_id' => 'tienda_id'], ['cantidad_disponible' => 'disponible', 'cantidad_reservada' => 'reservada']],
        ['inventario_variantes',              'variante',    ['variante_id' => 'variante_id', 'tienda_id' => 'tienda_id'], ['cantidad_disponible' => 'disponible', 'cantidad_reservada' => 'reservada']],
        ['inventario_variante_configs',       'medida',      ['config_id' => 'config_id', 'tienda_id' => 'tienda_id'],     ['cantidad_disponible' => 'disponible', 'cantidad_reservada' => 'reservada']],
        ['inventario_variante_combinaciones', 'combinacion', ['variante_id' => 'variante_id', 'config_id' => 'config_id', 'tienda_id' => 'tienda_id'], ['cantidad_disponible' => 'disponible', 'cantidad_reservada' => 'reservada']],
        ['catalogo_telas',                    'tela',        ['id' => 'tela_id'], ['metros_disponibles' => 'disponible', 'metros_reservados' => 'reservada']],
    ];

    public function handle(): int
    {
        if (! Esquema::tabla('kardex')) {
            $this->warn('No existe la tabla kardex.');
            return self::SUCCESS;
        }

        $descuadres = $this->descuadres();

        foreach ($descuadres as $d) {
            $this->line(sprintf('%s %s %s: libro %s, guardado %s (%+.2f)',
                $d['nivel'], json_encode($d['llave']), $d['campo'], $d['libro'], $d['guardado'], $d['diferencia']));
        }

        if ($descuadres && ! $this->option('solo-revisar')) {
            $ahora = now();
            $filas = array_map(fn ($d) => [
                'nivel'      => $d['nivel'],
                'producto_id' => $d['llave']['producto_id'] ?? null,
                'variante_id' => $d['llave']['variante_id'] ?? null,
                'config_id'  => $d['llave']['config_id'] ?? null,
                'tienda_id'  => $d['llave']['tienda_id'] ?? null,
                'tela_id'    => $d['llave']['tela_id'] ?? null,
                'campo'      => $d['campo'],
                'tipo'       => 'descuadre',
                'cantidad'   => $d['diferencia'],
                'saldo'      => $d['guardado'],
                'motivo'     => 'Diferencia hallada al revisar el libro: un cambio que no quedó anotado',
                'origen'     => 'consola',
                'created_at' => $ahora,
            ], $descuadres);
            foreach (array_chunk($filas, 200) as $trozo) {
                DB::table('kardex')->insert($trozo);
            }
            Log::warning('[kardex] descuadres anotados al conciliar', ['cuantos' => count($descuadres)]);
        }

        $this->info(count($descuadres) . ' descuadre(s).');

        return self::SUCCESS;
    }

    /** Cada fila y campo cuyo saldo guardado no es la suma del libro. */
    public function descuadres(): array
    {
        $out = [];

        foreach (self::NIVELES as [$tabla, $nivel, $llave, $campos]) {
            if (! Esquema::tabla($tabla)) continue;

            $destinos = array_values($llave);
            $clave = fn (array $v) => implode('|', array_map(fn ($d) => $v[$d] === null ? '' : (int) $v[$d], $destinos));

            // Lo que dice el libro: suma por fila y campo.
            $libro = [];
            DB::table('kardex')->where('nivel', $nivel)
                ->select(array_merge($destinos, ['campo']))
                ->selectRaw('SUM(cantidad) as total')
                ->groupBy(array_merge($destinos, ['campo']))
                ->get()
                ->each(function ($r) use (&$libro, $clave, $destinos) {
                    $v = (array) $r;
                    $libro[$clave($v) . '#' . $v['campo']] = ['llave' => array_intersect_key($v, array_flip($destinos)), 'total' => (float) $v['total']];
                });

            // Lo guardado.
            $columnas = array_merge(array_keys($llave), array_keys($campos));
            $vistos = [];
            foreach (DB::table($tabla)->get($columnas) as $r) {
                $r = (array) $r;
                $v = [];
                foreach ($llave as $c => $d) $v[$d] = $r[$c] === null ? null : (int) $r[$c];
                foreach ($campos as $col => $campo) {
                    $k = $clave($v) . '#' . $campo;
                    $vistos[$k] = true;
                    $guardado = (float) ($r[$col] ?? 0);
                    $enLibro = $libro[$k]['total'] ?? 0.0;
                    if (abs($guardado - $enLibro) > 0.004) {
                        $out[] = ['nivel' => $nivel, 'llave' => $v, 'campo' => $campo,
                            'libro' => round($enLibro, 2), 'guardado' => round($guardado, 2), 'diferencia' => round($guardado - $enLibro, 2)];
                    }
                }
            }

            // Filas que el libro tiene y la tabla ya no (se borraron por fuera).
            foreach ($libro as $k => $l) {
                if (isset($vistos[$k]) || abs($l['total']) <= 0.004) continue;
                [, $campo] = explode('#', $k);
                $out[] = ['nivel' => $nivel, 'llave' => array_map(fn ($x) => $x === null ? null : (int) $x, $l['llave']), 'campo' => $campo,
                    'libro' => round($l['total'], 2), 'guardado' => 0.0, 'diferencia' => round(-$l['total'], 2)];
            }
        }

        return $out;
    }
}
