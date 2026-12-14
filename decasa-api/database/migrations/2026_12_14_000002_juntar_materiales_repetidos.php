<?php

use App\Models\FichaTecnica;
use App\Models\Material;
use App\Services\Costos\PrecioDeMaterial;
use App\Support\Esquema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Junta los materiales repetidos de Costos (usuario, 2026-12-14). El 1 de diciembre se sacó
 * de producción la lista de los que parecían el mismo con otra grafía ("PINO 3,96 X 0,14 X
 * 0,33" y "TABLAS DE PINO DE 33", "TRPLEX FOR MORADO", "TORNILLOS DRIWALL / DRAIWOL / DRYWALL",
 * "DE 5" y "DEL 5"…) y el usuario la revisó renglón por renglón: cuáles sí son el mismo, cuál
 * se queda, cuáles no ("no son iguales") y los precios correctos.
 *
 * Por cada repetido se hace lo mismo que "Eliminar con reemplazo" de Costos → Materiales
 * (MaterialController::destroy): las recetas que lo usan pasan al que se queda (toman su
 * nombre, unidad y precio; la cantidad no cambia), se recalculan con su historial y el
 * repetido se archiva. Además queda marcado `activo = false` + `equivalente_a_id` (como
 * CARPINFLEX → CARPINCOL en julio). Nada se borra: se devuelve desde "Archivados".
 *
 * Primero se ponen los precios y nombres que corrigió el usuario en los que se quedan, así
 * las recetas que llegan ya toman el precio bueno.
 *
 * Revisa cada material antes de tocarlo (que exista, que se siga llamando igual y que no esté
 * archivado); si alguien lo cambió después de la revisión, ese se salta y queda en el log.
 * Compras y consultas de costo viejas siguen apuntando al repetido: son historia.
 */
return new class extends Migration
{
    /** Correcciones del usuario en los que se quedan: id => [nombre esperado, cambios, valor de antes] */
    private const CORRECCIONES = [
        307 => ['MADERA FLOR MORADO',        ['precio_unitario' => 4000],   ['precio_unitario' => 3000]],
        285 => ['TRIPLEX 4 M.M FLOR MORADO', ['precio_unitario' => 94000],  ['precio_unitario' => 90000]],
        172 => ['FLOR MORADO DE 12 M.M',     ['precio_unitario' => 420000], ['precio_unitario' => 390000]],
        35  => ['PINO DE 12 M.M',            ['precio_unitario' => 130000], ['precio_unitario' => 98000]],
        64  => ['MDF DE 12 M.M',             ['precio_unitario' => 150000], ['precio_unitario' => 160000]],
        272 => ['ESPUMA DEL 5 LILA',         ['precio_unitario' => 50000],  ['precio_unitario' => 40000]],
        427 => ['MDF 15 M.M',                ['unidad' => 'LAMINA'],        ['unidad' => 'LAMINA 3 x 1,22 MTS']],
        178 => ['ESPUMA DEL 2 ROSADA',       ['nombre' => 'ESPUMA DEL 2 ROSADA D-18'], []],
    ];

    /** El que se queda => [repetido => nombre esperado del repetido] */
    private const REPETIDOS = [
        8   => [42 => 'PINO IMPORTADO', 540 => 'TABLAS DE PINO DE 33', 119 => 'TABLAS DE PINO IMPORTADO',
                270 => 'PINO TELERAS', 348 => 'TELERA DE PINO'],
        // "FLOR MORADO" (#1) también es la madera por pulgada (usuario: los 3 son uno)
        307 => [444 => 'FLOR MORADO MADERA', 1 => 'FLOR MORADO'],
        158 => [516 => 'SAJO'],
        275 => [301 => 'TABLAS'],
        285 => [217 => 'TRIPLEX DE FLOR MORADO', 620 => 'TRIPLEZ DE FLOR MORADO', 449 => 'TRPLEX DE FLOR MORADO',
                440 => 'TRPLEX FOR MORADO'],
        409 => [20 => 'TRIPLEX DE 122 X 244'],
        392 => [445 => 'PINO DE 18 M.M'],
        109 => [118 => 'LAMINA DE TOLEDO B', 134 => 'LAMINA TOLEDO DE 1 CMS', 241 => 'TOLEDO PEGAS DE 3,00 X 1,22  1 CM'],
        463 => [477 => 'ESPUMA DEL 2 D-26'],
        163 => [591 => 'ESPUMA DEL 5 ROSADA D-18', 593 => 'ESPUMA DEL 5 D-18'],
        568 => [584 => 'ESPUMA PENTA D 36'],
        170 => [603 => 'TEFETA'],
        588 => [460 => 'HERRAJES GRILLOS'],
        262 => [251 => 'RIELES FULL STATION DE 30'],
        24  => [114 => 'TORNILLOSDE 2 "'],
        312 => [58 => 'TORNILLOS DE 2 1/2"'],
        156 => [277 => 'TORNILLO CARRIEJE', 291 => 'TORNILLOS DE CARRIAJE 4 "', 142 => 'TORNILLOS DE CARRIAJE DE 3,5"'],
        61  => [72 => 'VIDRIO DE 10 M.M'],
        622 => [86 => 'BOTONES'],
        // 15 mm con 12 mm: el usuario dijo juntar los grupos sin marcar con el más usado
        172 => [106 => 'MADERA FLORMORADO 12 M.M', 220 => 'FLOR MORADO LAMINA 12 M.M',
                288 => 'FLOR MORADO DE 2,44 X 1,20 12 M.M', 99 => 'FLOR MORADO 15 M.M'],
        76  => [53 => 'SABANA DE FLOR MORADO', 450 => 'BANAS DE FLOR MORADO', 44 => 'FLOR MORADO CHAPILLA'],
        129 => [483 => 'SABANAS 20 X 260'],
        35  => [199 => 'TRIPLEX DE 12 M.M', 242 => 'LAMINA TRIPLEX PINO DE 12', 83 => 'LAMINA PINO DE 12 M.M',
                171 => 'TRIPLES DE PINO', 377 => 'TRIPLEX DE PINO'],
        16  => [97 => 'LAMINA PINO 3,00 X 1,22', 151 => 'TRIPLEX PINO IMPORTADO'],
        250 => [300 => 'LAMINA TOLEDO DE 3,00 X 1,22', 414 => 'TOLEDO TIPO B'],
        51  => [197 => 'TOLEDO TIPO A 10 M.M', 413 => 'TOLEDO TIPO A'],
        64  => [256 => 'MDF', 2 => 'MFD DE 12 M.M'],
        427 => [399 => 'MDF 2,44 X 1,83 15"', 25 => 'TAPA MDF 15 M.M'],
        178 => [583 => 'ESPUMA DE 2 ROSADA D-18', 589 => 'ESPUMA DE 2 ROSADA D-20', 605 => 'ESPUMA DEL 2 ROSADA D-12'],
        464 => [179 => 'ESPUMA DEL 3 ROSADA'],
        227 => [65 => 'ESPUMA DEL 5 ROSADA', 91 => 'ESPUMA ROSADA', 311 => 'ESPUMA DEL 5 D-26'],
        272 => [169 => 'ESPUMA DEL 5'],
        67  => [537 => 'CAMBRE O TAFETA'],
        183 => [522 => 'CINCHA NEGRA'],
        371 => [6 => 'DESLIZADORES'],
        190 => [207 => 'MOLDURAS PECHO DE PALOMA'],
        298 => [306 => 'TAPIZADA'],
        11  => [71 => 'ANGULO METALICO'],
        313 => [159 => 'GRAPA'],
        22  => [231 => 'PEGANTE'],
        84  => [113 => 'BISAGRAS DE PARCHE'],
        133 => [79 => 'VISAGRAS'],
        395 => [80 => 'RIELES DE 40 FULL STATION', 194 => 'RIELES FULL STATION DE 40'],
        155 => [124 => 'RIELES DE 45 FULL STATION'],
        240 => [355 => 'RIEL FULL STATION DE 50'],
        140 => [184 => 'TORNILLOS CATO 1,25"', 283 => 'TORNILLOS DE 1,25 CATO', 345 => 'TORNILLOS DE 1  1/4"'],
        210 => [548 => 'TORNILLOS DE 2 " DRYWALL', 246 => 'TORNILLOS DRAIWOL', 175 => 'TORNILLOS DRIWALL',
                243 => 'TORNILLO DRAWOL', 315 => 'TORNILLOS DRYWALL'],
        // Gris y penta: el usuario dijo que son la misma y que se deja la penta
        318 => [512 => 'ESPUMA DEL 5 GRIS'],
        204 => [550 => 'ESPUMA DEL 3 GRIS'],
        341 => [506 => 'ESPUMA DEL 10 GRIS'],
        222 => [228 => 'ESPUMA DEL 5 D-20'],
        587 => [534 => 'TELA  LEIA FAYETTE'],
        196 => [95 => 'TABLEX', 101 => 'TABLEX DE 12 M.M'],
        519 => [604 => 'HILO VERDE'],
        145 => [326 => 'TABLAS DE CAMA'],
        359 => [357 => 'ESPEJO'],
    ];

    public function up(): void
    {
        if (! Esquema::tabla('materiales') || ! Esquema::tabla('ficha_tecnica_items')) return;
        // Con una base vacía (pruebas, instalación nueva) no hay nada que juntar
        if (! Material::whereKey(8)->where('nombre', 'PINO 3,96 X 0,14 X 0,33')->exists()) return;

        DB::transaction(function () {
            foreach (self::CORRECCIONES as $id => [$nombre, $cambios, $antes]) {
                $m = $this->vigente($id, $nombre);
                if (! $m) continue;
                $antesBien = collect($antes)->every(fn ($v, $k) => $k === 'precio_unitario'
                    ? (float) $m->{$k} === (float) $v
                    : trim((string) $m->{$k}) === $v);
                if (! $antesBien) {
                    Log::warning("Materiales repetidos: #{$id} cambió después de la revisión, no se corrige", $antes);
                    continue;
                }
                PrecioDeMaterial::aplicar($m, $cambios + ['precio_unitario' => $m->precio_unitario], null, 'revisión de materiales repetidos');
            }

            // "FLOR MORADO" (#1) es la madera por pulgada ($2.500) en 86 renglones, pero en uno
            // (receta #1538, base comedor pedestal) está a $390.000: ahí es la lámina de 12 mm.
            // Ese renglón va a la lámina, no a la pulgada (si no, la receta bajaba $386.000).
            if (($flor = $this->vigente(1, 'FLOR MORADO')) && ($lamina = Material::find(172)) && ! ($lamina->archivado_at ?? null)) {
                $this->pasar($flor, $lamina, fn ($q) => $q->where('precio_unitario', '>=', 100000), false);
            }

            foreach (self::REPETIDOS as $quedaId => $repetidos) {
                $queda = Material::find($quedaId);
                if (! $queda || ($queda->archivado_at ?? null)) {
                    Log::warning("Materiales repetidos: el que se queda (#{$quedaId}) no está, no se junta su grupo");
                    continue;
                }
                foreach ($repetidos as $id => $nombre) {
                    $m = $this->vigente($id, $nombre);
                    if ($m) $this->pasar($m, $queda);
                }
            }
        });
    }

    /** El material, si sigue como estaba en la revisión (mismo nombre, sin archivar). */
    private function vigente(int $id, string $nombre): ?Material
    {
        $m = Material::find($id);
        if (! $m || ($m->archivado_at ?? null)
            || mb_strtolower(trim($m->nombre)) !== mb_strtolower(trim($nombre))) {
            Log::warning("Materiales repetidos: #{$id} ({$nombre}) ya no está igual, se salta");
            return null;
        }
        return $m;
    }

    /**
     * Igual que "Eliminar con reemplazo" (MaterialController::destroy) + la marca de repetido.
     * Con $soloEstos pasa solo esos renglones y el repetido no se archiva todavía.
     */
    private function pasar(Material $repetido, Material $queda, ?\Closure $soloEstos = null, bool $archivar = true): void
    {
        $items    = PrecioDeMaterial::itemsDe($repetido->id, $repetido->nombre);
        if ($soloEstos) $soloEstos($items);
        $fichaIds = (clone $items)->distinct()->pluck('ficha_tecnica_id');
        if ($fichaIds->isEmpty() && ! $archivar) return;
        $precio   = (float) $queda->precio_unitario;

        $items->update([
            'material_id'     => $queda->id,
            'descripcion'     => trim($queda->nombre),
            'unidad'          => $queda->unidad,
            'precio_unitario' => $precio,
            'subtotal'        => DB::raw('ROUND(cantidad * ' . $precio . ', 2)'),
            'updated_at'      => now(),
        ]);
        FichaTecnica::recalcularVarias($fichaIds->all(), 'Se juntó ' . trim($repetido->nombre) . ' con ' . trim($queda->nombre) . ' (materiales repetidos)');

        if (! $archivar) {
            Log::info("Materiales repetidos: algunos renglones de #{$repetido->id} {$repetido->nombre} → #{$queda->id} {$queda->nombre} ({$fichaIds->count()} recetas)");
            return;
        }

        // Lo que ya apuntaba a este repetido (de otra limpieza) pasa al que se queda
        if (Esquema::columna('materiales', 'equivalente_a_id')) {
            DB::table('materiales')->where('equivalente_a_id', $repetido->id)->update(['equivalente_a_id' => $queda->id]);
        }

        $campos = ['updated_at' => now()];
        if (Esquema::columna('materiales', 'activo'))           $campos['activo'] = false;
        if (Esquema::columna('materiales', 'equivalente_a_id')) $campos['equivalente_a_id'] = $queda->id;
        if (Esquema::columna('materiales', 'archivado_at'))     $campos['archivado_at'] = now();
        DB::table('materiales')->where('id', $repetido->id)->update($campos);

        Log::info("Materiales repetidos: #{$repetido->id} {$repetido->nombre} → #{$queda->id} {$queda->nombre} ({$fichaIds->count()} recetas)");
    }

    public function down(): void
    {
        // Solo hacia adelante: los repetidos se devuelven desde "Archivados" si hace falta.
    }
};
