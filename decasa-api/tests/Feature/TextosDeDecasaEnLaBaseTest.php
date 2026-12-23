<?php

namespace Tests\Feature;

use App\Services\Costos\BomBuilder;
use App\Support\AjustesCostos;
use App\Support\AnexoGarantiaTexto;
use App\Support\EsquemasPlantillas;
use App\Support\PlantillasDocumento;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Fase 5, paso 4 (2026-12-23): lo que el código traía de fábrica y era de Decasa
 * (anexos, declaración, mensajes con 🛋️, reglas del cotizador, listas de
 * fabricación) pasa a su base como versión suya, y la fábrica queda neutra.
 * Decasa no debe notar ningún cambio.
 */
class TextosDeDecasaEnLaBaseTest extends TestCase
{
    private function conConfiguracion(): void
    {
        \Illuminate\Support\Facades\Schema::create('configuracion', function ($t) {
            $t->string('clave', 100)->primary(); $t->text('valor'); $t->timestamp('updated_at')->nullable();
        });
    }

    private function contenido(string $clave): array
    {
        return PlantillasDocumento::vigente($clave)['contenido'];
    }

    public function test_decasa_sigue_con_sus_textos_de_siempre(): void
    {
        $this->conLosTextosDeDecasa();

        $anexo = PlantillasDocumento::vigente(PlantillasDocumento::ANEXO);
        $this->assertSame('2026-12', $anexo['version']);
        $this->assertSame('Garantías e instructivo de uso de los productos adquiridos en Decasa Muebles y Decoración', $anexo['contenido']['titulo']);
        $this->assertStringContainsString('De Casa Muebles y Decoración', json_encode($anexo['contenido'], JSON_UNESCAPED_UNICODE));

        $this->assertSame('restauracion-2026-12', PlantillasDocumento::vigente(PlantillasDocumento::ANEXO_RESTAURACION)['version']);

        $declaracion = PlantillasDocumento::vigente(EsquemasPlantillas::DECLARACION);
        $this->assertSame('fabrica', $declaracion['version']);
        $this->assertSame('Armenia, Quindío', $declaracion['contenido']['ciudad']);

        $mensajes = $this->contenido(EsquemasPlantillas::MENSAJES);
        $this->assertStringContainsString('🛋️', $mensajes['saludo_redes']);
        $this->assertSame('🛋️ *Productos:*', $mensajes['resumen_productos']);

        // Las reglas del cotizador y las listas de fabricación, también suyas.
        $this->assertStringContainsString('comedores (mesas) y las sillas', AjustesCostos::reglasCotizador());
        $this->assertStringStartsWith("REGLAS DE NEGOCIO DE Decasa\n- Los comedores", BomBuilder::reglasDelNegocio('Decasa'));
        $listas = json_decode(DB::table('configuracion')->where('clave', 'opciones_fabricacion')->value('valor'), true);
        $this->assertSame(['2', '3', '4', 'L / esquinero'], $listas['sofas:num_puestos']);
        $this->assertCount(29, $listas);

        // En Gestión → Documentos sale como "texto de fábrica", como antes.
        $historial = PlantillasDocumento::historial(PlantillasDocumento::ANEXO);
        $this->assertCount(1, $historial);
        $this->assertTrue($historial[0]['fabrica']);
        $this->assertSame('2026-12', $historial[0]['version']);
    }

    public function test_lo_guardado_en_gestion_manda_y_no_se_toca(): void
    {
        (require base_path('database/migrations/2026_10_22_000001_crear_plantillas_documento.php'))->up();
        $propio = ['titulo' => 'El anexo que guardó Decasa', 'secciones' => [['id' => 'a', 'titulo' => 'A', 'parrafos' => ['Uno.']]], 'checklist' => []];
        $mensajes = ['firma_pedido' => 'Hola {enlace}', 'firma_orden' => 'Hola {enlace}', 'resumen_saludo' => 'Hola', 'resumen_despedida' => 'Chao', 'saludo_redes' => 'Hola'];
        DB::table('plantillas_documento')->insert([
            ['clave' => 'anexo_garantia', 'version' => '2026-11-05', 'contenido' => json_encode($propio), 'created_at' => now(), 'updated_at' => now()],
            ['clave' => 'mensajes_whatsapp', 'version' => '2026-11-06', 'contenido' => json_encode($mensajes), 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->conConfiguracion();
        DB::table('configuracion')->insert(['clave' => 'opciones_fabricacion', 'valor' => json_encode(['comedores:material' => ['Roble']])]);

        $this->conLosTextosDeDecasa();
        $this->conLosTextosDeDecasa();   // otra vez: no repite nada

        $vigente = PlantillasDocumento::vigente(PlantillasDocumento::ANEXO);
        $this->assertSame('2026-11-05', $vigente['version']);
        $this->assertSame('El anexo que guardó Decasa', $vigente['contenido']['titulo']);
        $this->assertSame(2, DB::table('plantillas_documento')->where('clave', 'anexo_garantia')->where('origen', 'inicial')->count());

        // Lo firmado con la versión de fábrica de antes se sigue leyendo igual.
        $this->assertStringContainsString('De Casa', json_encode(PlantillasDocumento::deVersion(PlantillasDocumento::ANEXO, '2026-12')['contenido'], JSON_UNESCAPED_UNICODE));

        // El historial: lo guardado primero y el texto inicial de Decasa al final.
        $historial = PlantillasDocumento::historial(PlantillasDocumento::ANEXO);
        $this->assertSame(['2026-11-05', '2026-12'], array_column($historial, 'version'));
        $this->assertTrue(end($historial)['fabrica']);

        // Los mensajes guardados ganan el rótulo de siempre, sin cambiar lo demás.
        $m = $this->contenido(EsquemasPlantillas::MENSAJES);
        $this->assertSame('🛋️ *Productos:*', $m['resumen_productos']);
        $this->assertSame('Chao', $m['resumen_despedida']);

        // La lista que ya habían cambiado (con la clave de antes de partirse) se respeta.
        $listas = json_decode(DB::table('configuracion')->where('clave', 'opciones_fabricacion')->value('valor'), true);
        $this->assertSame(['Roble'], $listas['comedores:material']);
        $this->assertArrayNotHasKey('comedores:material_base', $listas);
        $this->assertArrayNotHasKey('comedores:material_cubierta', $listas);
    }

    public function test_la_fabrica_de_sodege_es_neutra(): void
    {
        $todo = json_encode([
            PlantillasDocumento::deFabrica(PlantillasDocumento::ANEXO),
            PlantillasDocumento::deFabrica(PlantillasDocumento::ANEXO_RESTAURACION),
            PlantillasDocumento::deFabrica(EsquemasPlantillas::DECLARACION),
            PlantillasDocumento::deFabrica(EsquemasPlantillas::MENSAJES),
        ], JSON_UNESCAPED_UNICODE);

        foreach (['De Casa', 'DE CASA', 'Armenia', 'Quindío', 'mueble', '🛋'] as $palabra) {
            $this->assertStringNotContainsString($palabra, $todo, "La fábrica todavía dice \"$palabra\"");
        }

        // Ninguna versión de fábrica choca con una que firmó Decasa.
        $this->assertNotContains(AnexoGarantiaTexto::VERSION, ['2026-10', '2026-12']);
        $this->assertNotSame('fabrica', PlantillasDocumento::deFabrica(EsquemasPlantillas::DECLARACION)['version']);

        // Sin reglas propias, el cotizador no lleva el bloque de reglas del negocio.
        $this->assertSame('', AjustesCostos::reglasCotizador());
        $this->assertSame('', BomBuilder::reglasDelNegocio('Otra'));
    }

    public function test_las_reglas_del_cotizador_se_guardan_limpias(): void
    {
        $this->conConfiguracion();
        $guardado = AjustesCostos::guardarReglasCotizador("  Mesas y sillas aparte.  \r\n\n\n\n- Todo a pedido.\n");
        $this->assertSame("Mesas y sillas aparte.\n\n- Todo a pedido.", $guardado);
        $this->assertSame("REGLAS DE NEGOCIO DE X\n- Mesas y sillas aparte.\n- Todo a pedido.\n\n", BomBuilder::reglasDelNegocio('X'));

        $this->assertSame('', AjustesCostos::guardarReglasCotizador(''));
        $this->assertSame('', BomBuilder::reglasDelNegocio('X'));
    }
}
