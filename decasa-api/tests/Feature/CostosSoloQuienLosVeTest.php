<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\AgentService;
use App\Services\Asistente\PermisosAsistente;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Chat\CreateResponse;
use Tests\TestCase;

/**
 * Lo que cuesta fabricar lo ve el supervisor, quien tiene Costos y el ebanista; los
 * demás, solo el precio de venta (S11, decisión del dueño 2026-12-26). Antes el
 * cotizador le daba la receta con precios a cualquiera con sesión, y una consulta
 * respondida le mostraba al vendedor el desglose y el % de ganancia.
 */
class CostosSoloQuienLosVeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true); $t->boolean('acceso_costos')->default(false);
            foreach (['acceso_nueva_orden', 'acceso_ordenes', 'acceso_cotizaciones', 'acceso_consultas_costo'] as $c) {
                $t->boolean($c)->default(false);
            }
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamps();
        });
        Schema::create('clientes', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->string('telefono')->nullable(); $t->timestamps(); });
        Schema::create('tiendas', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->timestamps(); });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('categoria')->nullable(); $t->string('foto_url')->nullable();
            $t->decimal('precio_base', 15, 2)->default(0); $t->timestamps();
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('cliente_id')->nullable(); $t->unsignedBigInteger('vendedor_id')->nullable();
            $t->unsignedBigInteger('tienda_id')->nullable(); $t->string('estado'); $t->integer('numero')->nullable();
            $t->string('serie')->nullable(); $t->decimal('valor_total', 15, 2)->default(0); $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('producto_id')->nullable();
            $t->string('nombre_custom')->nullable(); $t->integer('cantidad')->default(1);
            $t->decimal('precio_unitario', 15, 2)->default(0); $t->timestamps();
        });
        Schema::create('consultas_costo', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('asignado_a_id');
            $t->unsignedBigInteger('solicitado_por_id'); $t->string('estado')->default('pendiente');
            $t->text('notas_adicionales')->nullable(); $t->timestamp('respondido_at')->nullable(); $t->timestamps();
        });
        Schema::create('consulta_costo_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('consulta_id'); $t->unsignedBigInteger('orden_item_id');
            $t->decimal('precio_base', 15, 2)->nullable(); $t->integer('margen_ganancia_pct')->nullable();
            $t->decimal('precio_final', 15, 2)->nullable(); $t->string('estado')->default('pendiente'); $t->timestamps();
        });
        Schema::create('consulta_costo_desglose', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('consulta_item_id'); $t->string('tipo'); $t->string('nombre');
            $t->decimal('cantidad', 12, 3); $t->decimal('precio_unitario', 15, 2); $t->decimal('subtotal', 15, 2); $t->timestamps();
        });
        Schema::create('materiales', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('unidad')->nullable(); $t->string('unidad_norm')->nullable();
            $t->decimal('precio_unitario', 12, 2)->default(0); $t->boolean('activo')->default(true);
            $t->unsignedBigInteger('equivalente_a_id')->nullable(); $t->timestamps();
        });
        Schema::create('salarios_cargo', function (Blueprint $t) {
            $t->id(); $t->string('cargo'); $t->decimal('tarifa_hora', 12, 2)->default(0); $t->timestamps();
        });
        if (! Schema::hasTable('configuracion')) {
            Schema::create('configuracion', function (Blueprint $t) { $t->id(); $t->string('clave'); $t->text('valor')->nullable(); $t->timestamps(); });
        }
    }

    private function persona(string $rol, array $permisos = []): Usuario
    {
        return Usuario::create($permisos + ['nombre' => $rol, 'email' => $rol . uniqid() . '@d.com', 'password' => 'x', 'rol' => $rol])->fresh();
    }

    /** Tela 1,5 m × $40.000 + 4 h × $10.000 = $100.000 de costo; venta ×1,8 = $180.000. */
    private function laIaResponde(): void
    {
        $tela = DB::table('materiales')->insertGetId(['nombre' => 'Tela para retapizar silla', 'unidad' => 'metro', 'precio_unitario' => 40000]);
        DB::table('salarios_cargo')->insert(['cargo' => 'tapicero', 'tarifa_hora' => 10000]);
        $this->mock(\App\Services\Costos\FichaRetriever::class, fn ($m) => $m->shouldReceive('buscarSimilares')->andReturn(collect()));

        OpenAI::fake([CreateResponse::fake(['choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant',
            'content' => json_encode(['componentes' => [[
                'nombre' => 'Retapizado',
                'materiales' => [['material_id' => $tela, 'cantidad' => 1.5]],
                'mano_obra' => [['cargo' => 'tapicero', 'horas' => 4]],
            ]], 'supuestos' => ['Se asume la silla sin daños', 'La tela sale a $40.000 el metro'], 'consultar' => ['Estado de la espuma']])]]]])]);
    }

    private function cotizar(Usuario $u)
    {
        return $this->actingAs($u)->postJson('/api/calcular-precio-item', [
            'es_restauracion' => true, 'nombre' => 'Silla Luis XV', 'trabajo' => 'Retapizar',
        ]);
    }

    public function test_el_vendedor_recibe_solo_el_precio_de_venta(): void
    {
        $this->laIaResponde();
        $r = $this->cotizar($this->persona('vendedor', ['acceso_nueva_orden' => true]))->assertOk();

        $this->assertSame(180000, (int) $r->json('precio_sugerido_venta'));
        $this->assertFalse($r->json('ve_costos'));
        foreach (['precio_fabricacion', 'costo_materiales', 'costo_mano_obra', 'desglose_materiales', 'desglose_mano_obra', 'bom', 'multiplicador_usado'] as $campo) {
            $this->assertArrayNotHasKey($campo, $r->json(), $campo);
        }
        // Ni el costo ni el precio de un material en ninguna parte de la respuesta.
        $this->assertStringNotContainsString('100000', $r->getContent());
        $this->assertStringNotContainsString('40.000', $r->getContent());
        // Lo que sí le sirve: qué se supuso y qué hay que consultar.
        $this->assertStringContainsString('sin daños', $r->json('notas'));
        $this->assertStringContainsString('CONSULTAR: Estado de la espuma', $r->json('notas'));
    }

    public function test_el_supervisor_y_quien_tiene_costos_ven_todo(): void
    {
        foreach ([['supervisor', []], ['vendedor', ['acceso_costos' => true]], ['ebanista', []]] as [$rol, $permisos]) {
            $this->laIaResponde();
            $r = $this->cotizar($this->persona($rol, $permisos))->assertOk();
            $this->assertSame(100000, (int) $r->json('precio_fabricacion'), $rol);
            $this->assertNotEmpty($r->json('desglose_materiales'), $rol);
        }
    }

    public function test_quien_no_hace_ordenes_ni_cotizaciones_no_usa_el_cotizador(): void
    {
        OpenAI::fake([]);
        $this->cotizar($this->persona('conductor'))->assertStatus(403);
        $this->cotizar($this->persona('vendedor'))->assertStatus(403);
        OpenAI::assertNothingSent();
    }

    public function test_un_estimado_raro_no_le_cuenta_las_cifras_al_vendedor(): void
    {
        $r = \App\Support\CostosVisibles::delCotizador([
            'ok' => true, 'precio_fabricacion' => 900000, 'precio_sugerido_venta' => 1800000, 'requiere_revision' => true,
            'revision_motivos' => ['El estimado ($900.000) se desvía +80% de lo que cuestan los muebles parecidos ($500.000).'],
        ]);
        $this->assertTrue($r['requiere_revision']);
        $this->assertStringNotContainsString('$', implode(' ', $r['revision_motivos']));

        // Sin receta, el de catálogo no se propone como si el cambio fuera gratis.
        $r = \App\Support\CostosVisibles::delCotizador(['precio_fabricacion' => 0, 'precio_sugerido_venta' => 2500000, 'requiere_revision' => true]);
        $this->assertSame(0, $r['precio_sugerido_venta']);
    }

    public function test_el_chat_no_le_da_costos_al_vendedor(): void
    {
        $vendedor = $this->persona('vendedor', ['acceso_nueva_orden' => true]);
        // El motor entero ya se prueba arriba: aquí importa qué le llega al modelo.
        $agente = $this->partialMock(AgentService::class, fn ($m) => $m->shouldReceive('calcularPrecioItem')->andReturn([
            'ok' => true, 'precio_fabricacion' => 400000, 'precio_sugerido_venta' => 800000, 'costo_materiales' => 400000,
            'desglose_materiales' => [['descripcion' => 'Tela', 'subtotal' => 400000]], 'notas' => '',
        ]));
        $args = ['descripcion_producto' => 'Cama con escritorio', 'categoria' => 'camas'];
        $r = $agente->ejecutarTool('cotizar_fabricacion', $args, $vendedor);
        $this->assertSame(800000, $r['precio_venta_sugerido']);
        $this->assertStringNotContainsString('400000', json_encode($r));
        $this->assertSame(400000, $agente->ejecutarTool('cotizar_fabricacion', $args, $this->persona('supervisor'))['costo_fabricacion']);

        $this->assertContains('cotizar_fabricacion', PermisosAsistente::herramientas($vendedor));
        $this->assertNotContains('cotizar_fabricacion', PermisosAsistente::herramientas($this->persona('vendedor')));

        $texto = $agente->promptPara($vendedor);
        $this->assertStringContainsString('PRECIO DE ALGO A LA MEDIDA', $texto);
        $this->assertStringNotContainsString('desglose_materiales', $texto);
        $this->assertStringNotContainsString('×2', $texto);
        $this->assertStringContainsString('desglose_materiales', $agente->promptPara($this->persona('supervisor')));
    }

    private function consultaRespondida(Usuario $pide, Usuario $atiende): int
    {
        $orden = DB::table('ordenes')->insertGetId(['estado' => 'cotizacion', 'vendedor_id' => $pide->id, 'valor_total' => 750000]);
        $item  = DB::table('orden_items')->insertGetId(['orden_id' => $orden, 'nombre_custom' => 'Sofá', 'precio_unitario' => 750000]);
        $c     = DB::table('consultas_costo')->insertGetId(['orden_id' => $orden, 'asignado_a_id' => $atiende->id,
            'solicitado_por_id' => $pide->id, 'estado' => 'respondida', 'created_at' => now()]);
        $ci    = DB::table('consulta_costo_items')->insertGetId(['consulta_id' => $c, 'orden_item_id' => $item, 'precio_base' => 500000,
            'margen_ganancia_pct' => 50, 'precio_final' => 750000, 'estado' => 'calculado']);
        DB::table('consulta_costo_desglose')->insert(['consulta_item_id' => $ci, 'tipo' => 'material', 'nombre' => 'Tela',
            'cantidad' => 10, 'precio_unitario' => 50000, 'subtotal' => 500000]);

        return $c;
    }

    public function test_quien_pregunto_ve_el_precio_y_no_la_ganancia(): void
    {
        $vendedor = $this->persona('vendedor', ['acceso_ordenes' => true, 'acceso_consultas_costo' => true]);
        $ebanista = $this->persona('ebanista', ['acceso_costos' => true]);
        $id = $this->consultaRespondida($vendedor, $ebanista);

        $detalle = $this->actingAs($vendedor)->getJson("/api/consultas-costo/{$id}")->assertOk();
        $this->sinCostos($detalle->json('items.0'), $detalle->json('ve_costos'));

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('FIELD', fn ($v, ...$l) => (int) array_search($v, $l) + 1);
        }
        $lista = $this->actingAs($vendedor)->getJson('/api/consultas-costo')->assertOk();
        $this->sinCostos($lista->json('0.items.0'), $lista->json('0.ve_costos'));
    }

    private function sinCostos(array $item, $veCostos): void
    {
        $this->assertFalse($veCostos);
        $this->assertSame(750000, (int) $item['precio_final']);
        foreach (['precio_base', 'margen_ganancia_pct', 'desglose'] as $campo) $this->assertArrayNotHasKey($campo, $item, $campo);
    }

    public function test_el_supervisor_y_quien_la_respondio_ven_el_desglose(): void
    {
        $atiende = $this->persona('vendedor');   // ya sin Costos: ve lo que él mismo calculó
        $id = $this->consultaRespondida($this->persona('vendedor'), $atiende);

        foreach ([$atiende, $this->persona('supervisor')] as $u) {
            $r = $this->actingAs($u)->getJson("/api/consultas-costo/{$id}")->assertOk();
            $this->assertTrue($r->json('ve_costos'));
            $this->assertSame(50, $r->json('items.0.margen_ganancia_pct'));
            $this->assertCount(1, $r->json('items.0.desglose'));
        }
    }
}
