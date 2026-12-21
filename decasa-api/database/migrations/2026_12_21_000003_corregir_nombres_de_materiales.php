<?php

use App\Models\Material;
use App\Services\Costos\PrecioDeMaterial;
use App\Support\Esquema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Corrige la escritura de 26 materiales de Costos (pedido del usuario, 2026-12-21, de la hoja
 * "Nombres para corregir" de la segunda revisión de repetidos): "VISAGRAS" con V, "DRIWALL",
 * "BARILLAS", "DEATAPIZADA", "DESLIZADORER", "TPINO", "LA FAYYETE", "MADERA" a secas (es el
 * sajo) y nombres con espacios dobles ("TELA  CHEER").
 *
 * Solo cambia el nombre: el precio y la unidad no se tocan. Pasa por PrecioDeMaterial::aplicar,
 * que lleva el nombre nuevo a los renglones de las recetas (también a los enlazados solo por el
 * nombre viejo) y lo deja en el historial. Si el material ya no se llama como en la revisión
 * (alguien lo cambió en la app) o está archivado, se salta.
 */
return new class extends Migration
{
    private const NOMBRES = [
        61  => ['VIDRIO DE 1.20 X 90   10 M.M', 'VIDRIO DE 1.20 X 90 10 M.M'],
        84  => ['VISAGRAS DE PARCHE', 'BISAGRAS DE PARCHE'],
        158 => ['MADERA', 'MADERA SAJO'],
        196 => ['TABLEX  MDF DE 12"', 'TABLEX MDF DE 12"'],
        210 => ['TORNILLOS DRIWALL DE 2"', 'TORNILLOS DRYWALL DE 2"'],
        221 => ['BARILLAS PARA MOLDURAS -', 'VARILLAS PARA MOLDURAS'],
        236 => ['TORNILLOS  DE 1"', 'TORNILLOS DE 1"'],
        250 => ['TOLEDO TIPO B DE 3,00 X 1,22  10 M.M', 'TOLEDO TIPO B DE 3,00 X 1,22 10 M.M'],
        290 => ['VISAGRAS OMEGA', 'BISAGRAS OMEGA'],
        322 => ['TELA  CHEER', 'TELA CHEER'],
        338 => ['DEATAPIZADA', 'DESTAPIZADA'],
        371 => ['DESLIZADORER DE 2 "', 'DESLIZADORES DE 2"'],
        378 => ['TPINO TELERAS', 'PINO TELERAS'],
        395 => ['RIELES  FULL STATION', 'RIELES FULL STATION'],
        408 => ['TORNILLOS  3"', 'TORNILLOS 3"'],
        462 => ['TELA  GINEBRA', 'TELA GINEBRA'],
        471 => ['TELA  NAHOMY', 'TELA NAHOMY'],
        507 => ['TELA(MORETI CRUDO)', 'TELA MORETI CRUDO'],
        535 => ['TELA  MEMPHIS', 'TELA MEMPHIS'],
        560 => ['HERRAJES  C-15', 'HERRAJES C-15'],
        561 => ['HERRAJES    CLIK CLAK', 'HERRAJES CLIK CLAK'],
        587 => ['TELA  LA FAYYETE', 'TELA LA FAYETTE'],
        606 => ['TELA  YAKARTA', 'TELA YAKARTA'],
        611 => ['TELA  MERCURY', 'TELA MERCURY'],
        612 => ['TELA  SAPORO', 'TELA SAPORO'],
        621 => ['VISAGRA DE PARCHE C.LENTO', 'BISAGRA DE PARCHE CIERRE LENTO'],
    ];

    public function up(): void
    {
        if (! Esquema::tabla('materiales') || ! Esquema::tabla('ficha_tecnica_items')) return;

        DB::transaction(function () {
            foreach (self::NOMBRES as $id => [$antes, $nuevo]) {
                $m = Material::find($id);
                // Se compara exacto (con los espacios de adentro): es justo lo que se corrige.
                if (! $m || ($m->archivado_at ?? null) || trim($m->nombre) !== trim($antes)) {
                    if ($m) Log::warning("Nombres de materiales: #{$id} ya no se llama \"{$antes}\" o está archivado, se salta");
                    continue;
                }
                // Si ya hay otro material vivo con el nombre nuevo, no se crea un repetido.
                $otro = Material::whereKeyNot($id)->whereNull('archivado_at')
                    ->whereRaw('LOWER(TRIM(nombre)) = ?', [mb_strtolower($nuevo)])->exists();
                if ($otro) {
                    Log::warning("Nombres de materiales: ya existe otro \"{$nuevo}\", #{$id} se deja como está");
                    continue;
                }
                PrecioDeMaterial::aplicar($m, ['nombre' => $nuevo, 'precio_unitario' => $m->precio_unitario], null, 'corrección de nombres de materiales');
            }
        });
    }

    public function down(): void
    {
        // Hacia adelante solamente: los nombres viejos tenían errores de escritura.
    }
};
