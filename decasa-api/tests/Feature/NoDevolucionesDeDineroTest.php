<?php

namespace Tests\Feature;

use App\Support\AnexoGarantiaTexto;
use App\Support\AnexoRestauracionTexto;
use App\Support\NoDevolucionesDeDinero;
use App\Support\PlantillasDocumento;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * "No se hacen devoluciones de dinero" (usuario, 2026-11-30): la orden de papel
 * lo traía y la del sistema no. Va en el PDF de la orden y como sección aparte
 * en los anexos de ventas y de restauraciones.
 */
class NoDevolucionesDeDineroTest extends TestCase
{
    private function ids(array $contenido): array
    {
        return array_column($contenido['secciones'], 'id');
    }

    // Es una regla de Decasa: desde la Fase 5 sus anexos viven en su base (migración
    // 2026_12_28_000001) y el de fábrica de SODEGE no la trae.
    public function test_los_dos_anexos_de_decasa_la_traen_como_seccion_aparte(): void
    {
        $this->conLosTextosDeDecasa();
        $ventas = $this->ids(PlantillasDocumento::vigente(PlantillasDocumento::ANEXO)['contenido']);
        $this->assertSame(NoDevolucionesDeDinero::ID, end($ventas));

        // En el de restauraciones va justo antes de "Aceptación".
        $rest = $this->ids(PlantillasDocumento::vigente(PlantillasDocumento::ANEXO_RESTAURACION)['contenido']);
        $pos = array_search(NoDevolucionesDeDinero::ID, $rest, true);
        $this->assertNotFalse($pos);
        $this->assertSame('aceptacion', $rest[$pos + 1]);
    }

    public function test_un_anexo_firmado_con_el_texto_viejo_se_sigue_leyendo_sin_ella(): void
    {
        $this->conLosTextosDeDecasa();
        $actual = ['anexo_garantia' => '2026-12', 'anexo_restauracion' => 'restauracion-2026-12'];
        foreach ([PlantillasDocumento::ANEXO => '2026-10', PlantillasDocumento::ANEXO_RESTAURACION => 'restauracion-2026-11'] as $clave => $vieja) {
            $leido = PlantillasDocumento::deVersion($clave, $vieja);
            $this->assertSame($vieja, $leido['version']);
            $this->assertNotContains(NoDevolucionesDeDinero::ID, $this->ids($leido['contenido']));
            $this->assertCount(count(PlantillasDocumento::deVersion($clave, $actual[$clave])['contenido']['secciones']) - 1, $leido['contenido']['secciones']);
        }

        $this->assertContains(NoDevolucionesDeDinero::ID, $this->ids(PlantillasDocumento::deVersion(PlantillasDocumento::ANEXO, '2026-12')['contenido']));
        $this->assertContains(NoDevolucionesDeDinero::ID, $this->ids(PlantillasDocumento::deVersion(PlantillasDocumento::ANEXO_RESTAURACION, 'restauracion-2026-12')['contenido']));
    }

    public function test_la_migracion_se_la_agrega_a_las_versiones_guardadas_como_version_nueva(): void
    {
        Schema::create('plantillas_documento', function (Blueprint $t) {
            $t->id(); $t->string('clave', 40); $t->string('version', 20); $t->json('contenido');
            $t->string('nota')->nullable(); $t->unsignedBigInteger('creado_por')->nullable(); $t->timestamps();
        });
        $sinElla = fn (string $clave) => collect(PlantillasDocumento::deFabrica($clave)['contenido'])
            ->put('secciones', array_values(array_filter(
                PlantillasDocumento::deFabrica($clave)['contenido']['secciones'],
                fn ($s) => $s['id'] !== NoDevolucionesDeDinero::ID,
            )))->all();
        DB::table('plantillas_documento')->insert([
            ['clave' => 'anexo_garantia', 'version' => '2026-11-01', 'contenido' => json_encode($sinElla('anexo_garantia')), 'created_at' => now(), 'updated_at' => now()],
            ['clave' => 'anexo_restauracion', 'version' => '2026-11-20', 'contenido' => json_encode($sinElla('anexo_restauracion')), 'created_at' => now(), 'updated_at' => now()],
        ]);

        $migracion = require database_path('migrations/2026_12_01_000001_no_se_hacen_devoluciones_en_los_anexos.php');
        $migracion->up();
        $migracion->up();   // otra vez: no repite

        $this->assertSame(4, DB::table('plantillas_documento')->count());
        foreach (['anexo_garantia', 'anexo_restauracion'] as $clave) {
            $ultima = json_decode(DB::table('plantillas_documento')->where('clave', $clave)->orderByDesc('id')->value('contenido'), true);
            $ids = $this->ids($ultima);
            $this->assertSame(1, count(array_keys($ids, NoDevolucionesDeDinero::ID, true)));
        }
        $rest = $this->ids(json_decode(DB::table('plantillas_documento')->where('clave', 'anexo_restauracion')->orderByDesc('id')->value('contenido'), true));
        $this->assertSame('aceptacion', $rest[array_search(NoDevolucionesDeDinero::ID, $rest, true) + 1]);

        // Las guardadas antes no se tocan: hay anexos firmados con ellas.
        $vieja = json_decode(DB::table('plantillas_documento')->where('version', '2026-11-01')->value('contenido'), true);
        $this->assertNotContains(NoDevolucionesDeDinero::ID, $this->ids($vieja));
    }

    public function test_el_pdf_de_la_orden_lo_dice_junto_a_las_firmas(): void
    {
        $vista = file_get_contents(resource_path('views/pdf/orden.blade.php'));
        $leyenda = strpos($vista, 'NoDevolucionesDeDinero::TITULO');
        $this->assertNotFalse($leyenda);
        $this->assertLessThan(strpos($vista, '<!-- Firmas -->'), $leyenda);
    }
}
