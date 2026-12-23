<?php
// Llena las tablas que `sembrar.php` deja vacías (nómina, taller, telas, costos,
// citas, compras…) con filas inventadas, leyendo el esquema: las llaves foráneas
// apuntan a filas que existen y los enum toman un valor permitido. Una tabla
// vacía esconde las consultas repetidas por fila (así se escapó el 502 de
// Finanzas del 2026-10-10). Solo sirve para contar consultas, no cifras.
$base = getenv('API_DIR');
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
mt_srand(7);
DB::statement('PRAGMA foreign_keys = OFF');

// Lo que no es del negocio, o que cambia cómo se calcula todo lo demás.
$fuera = '/^(sqlite_|migrations|jobs|job_batches|failed_jobs|cache|sessions|password|personal_access|configuracion|modulos|roles|empresas|'
    . 'reglas_comision|auditoria|kardex|plantillas_documento|idempotencia|push_|dias_especiales|cierres_financieros|perfiles_alternos|borradores_en_curso|caja_bitacora|cajas_)/';

DB::table('usuarios')->where('rol', 'supervisor')->update(array_fill_keys(
    array_filter(array_column(DB::select('PRAGMA table_info(usuarios)'), 'name'),
        fn ($c) => str_starts_with($c, 'acceso_') || $c === 'gestiona_produccion'), 1));

$tablas = DB::select("SELECT name, sql FROM sqlite_master WHERE type='table'");
$porTabla = array_column($tablas, 'sql', 'name');
$hechas = []; $enCurso = [];
$ids = [];
$idsDe = function (string $t) use (&$ids) {
    return $ids[$t] ??= DB::table($t)->orderBy('id')->limit(400)->pluck('id')->all();
};

$llenar = function (string $t) use (&$llenar, &$hechas, &$enCurso, &$ids, $porTabla, $fuera, $idsDe) {
    if (isset($hechas[$t]) || isset($enCurso[$t]) || ! isset($porTabla[$t]) || preg_match($fuera, $t)) return;
    $enCurso[$t] = true;
    $fks = [];
    foreach (DB::select("PRAGMA foreign_key_list($t)") as $f) {
        $fks[$f->from] = $f->table;
        $llenar($f->table);
    }
    if (DB::table($t)->exists()) { $hechas[$t] = 0; return; }
    preg_match_all('/check \("(\w+)" in \(([^)]*)\)\)/i', $porTabla[$t], $m, PREG_SET_ORDER);
    $enums = [];
    foreach ($m as $x) $enums[$x[1]] = array_map(fn ($v) => trim($v, " '"), explode(',', $x[2]));
    $cols = DB::select("PRAGMA table_info($t)");
    $filas = [];
    for ($i = 0; $i < 80; $i++) {
        $f = [];
        foreach ($cols as $c) {
            if ($c->pk) continue;
            $n = $c->name; $ty = strtolower($c->type);
            $dia = now()->subDays($i);
            if (isset($fks[$n])) {
                $p = $fks[$n] === $t ? [] : $idsDe($fks[$n]);
                $f[$n] = $p ? $p[($i * 7) % count($p)] : null;
                if (preg_match('/^(usuario_id|asignado_a|responsable_id)$/', $n) && $p) $f[$n] = $p[$i % min(12, count($p))];
            } elseif (isset($enums[$n])) $f[$n] = $enums[$n][$i % count($enums[$n])];
            elseif (preg_match('/(eliminad|anulad|cancelad|borrad|archivad)/', $n)) $f[$n] = $c->notnull ? 0 : null;
            elseif (preg_match('/^(mes|mes_venta|desde_mes)$/', $n)) $f[$n] = $dia->format('Y-m');
            elseif (str_contains($ty, 'tinyint')) $f[$n] = preg_match('/activ/', $n) ? 1 : $i % 2;
            elseif (str_contains($ty, 'date') || str_contains($ty, 'time')) $f[$n] = $ty === 'date' ? $dia->toDateString() : $dia->toDateTimeString();
            elseif (str_contains($ty, 'int')) $f[$n] = $i % 9 + 1;
            elseif (preg_match('/numeric|decimal|real|float|double/', $ty)) $f[$n] = ($i % 9 + 1) * 10;
            elseif (! $c->notnull && preg_match('/(json|fotos|imagenes|detalle|datos|lista|_ids|ediciones|especificaciones|plan|url|token)/', $n)) $f[$n] = null;
            elseif ($c->dflt_value !== null) continue;
            else $f[$n] = "$n $i";
        }
        $filas[] = $f;
    }
    foreach ($filas as $f) { try { DB::table($t)->insertOrIgnore($f); } catch (\Throwable $e) { $malo = $e->getMessage(); } }
    unset($ids[$t]);
    $hechas[$t] = DB::table($t)->count();
    if (! $hechas[$t]) echo "  vacía: $t " . substr($malo ?? '', 0, 140) . "\n";
};
DB::beginTransaction();
foreach (array_keys($porTabla) as $t) $llenar($t);
DB::commit();
echo 'rellenadas: ' . count(array_filter($hechas)) . " tablas\n";

// Un texto inventado en una columna que el modelo lee como JSON tumba la
// respuesta ("Syntax error"): esas quedan en blanco.
foreach (glob($base . '/app/Models/*.php') as $archivo) {
    $clase = 'App\\Models\\' . basename($archivo, '.php');
    if (! is_subclass_of($clase, Illuminate\Database\Eloquent\Model::class) || (new ReflectionClass($clase))->isAbstract()) continue;
    $m = new $clase;
    if (! isset($porTabla[$m->getTable()])) continue;
    foreach ($m->getCasts() as $col => $tipo) {
        if (! in_array($tipo, ['array', 'json', 'collection', 'object'], true)) continue;
        try {
            $q = DB::table($m->getTable())->whereNotNull($col)->whereRaw("json_valid(\"$col\") = 0");
            try { (clone $q)->update([$col => null]); } catch (\Throwable $e) { $q->update([$col => '[]']); }
        } catch (\Throwable $e) {}
    }
}
