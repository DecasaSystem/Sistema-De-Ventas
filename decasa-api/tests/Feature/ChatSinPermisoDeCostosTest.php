<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\AgentService;
use Tests\TestCase;

/**
 * El asistente no le muestra fichas técnicas (costos reales de materiales y
 * mano de obra) a quien no tiene acceso_costos.
 *
 * Por HTTP las fichas piden `permiso:acceso_costos,ebanista`; por el chat
 * salían para cualquiera con sesión, porque la única "restricción" estaba en
 * el prompt. Revisión de seguridad 2026-12-10, H4.
 *
 * No llama a OpenAI: revisa qué herramientas se le ofrecen al modelo y qué
 * pasa si el modelo pide una que no le tocaba.
 */
class ChatSinPermisoDeCostosTest extends TestCase
{
    private function llamar(string $metodo, ...$args)
    {
        $agente = app(AgentService::class);
        $m = new \ReflectionMethod($agente, $metodo);

        return $m->invoke($agente, ...$args);
    }

    private function nombres(array $tools): array
    {
        return array_map(fn ($t) => $t['function']['name'], $tools);
    }

    public function test_sin_acceso_a_costos_no_se_le_ofrecen_las_fichas(): void
    {
        $vendedora = new Usuario(['rol' => 'vendedor']);
        $vendedora->acceso_costos = false;

        $nombres = $this->nombres($this->llamar('toolsPara', $vendedora));

        $this->assertNotContains('obtener_ficha_tecnica', $nombres);
        $this->assertNotContains('buscar_fichas_por_categoria', $nombres);
        // Lo demás sigue: inventario, cotizar un mueble nuevo…
        $this->assertContains('consultar_inventario', $nombres);
        $this->assertContains('cotizar_fabricacion', $nombres);
    }

    public function test_con_acceso_a_costos_o_siendo_ebanista_si(): void
    {
        $costos = new Usuario(['rol' => 'supervisor']);
        $costos->acceso_costos = true;
        $ebanista = new Usuario(['rol' => 'ebanista']);
        $ebanista->acceso_costos = false;

        foreach ([$costos, $ebanista] as $u) {
            $this->assertContains('obtener_ficha_tecnica', $this->nombres($this->llamar('toolsPara', $u)));
        }
    }

    public function test_si_el_modelo_la_pide_igual_no_se_ejecuta(): void
    {
        $conductor = new Usuario(['rol' => 'conductor']);
        $conductor->acceso_costos = false;

        $r = $this->llamar('ejecutarTool', 'obtener_ficha_tecnica', ['nombre_producto' => 'Cama Estocolmo'], $conductor);

        $this->assertSame('sin_permiso', $r['error']);
        $this->assertArrayNotHasKey('items', $r);
    }
}
