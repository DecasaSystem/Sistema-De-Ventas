<?php

namespace Tests\Feature;

use App\Models\FichaTecnica;
use App\Models\OrdenItem;
use App\Models\Usuario;
use App\Services\Costos\CostoDeItem;
use App\Services\Costos\FichaRetriever;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Las 13 mejoras del módulo de Costos (usuario, 2026-12-04): desperdicio e indirectos,
 * historial del costo de cada receta y de las tarifas, archivar en vez de borrar, costo
 * congelado por venta y por medida, simulador y la factura de Compras que pone el precio.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class MejorasModuloCostosTest extends TestCase
{
    private Usuario $ebanista;
    private Usuario $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('acceso_costos')->default(false); $t->boolean('acceso_compras')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('fichas_tecnicas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('categoria'); $t->unsignedBigInteger('producto_id')->nullable();
            $t->unsignedBigInteger('variante_config_id')->nullable();
            $t->decimal('costo_materiales', 12, 2)->default(0); $t->decimal('costo_mano_obra', 12, 2)->default(0);
            $t->decimal('costo_indirectos', 12, 2)->default(0); $t->decimal('costo_desperdicio', 12, 2)->default(0);
            $t->decimal('pct_desperdicio', 5, 2)->nullable();
            $t->decimal('costo_total', 12, 2)->default(0); $t->string('ruta_excel')->nullable();
            $t->string('foto_url', 500)->nullable(); $t->longText('embedding')->nullable();
            $t->timestamp('embedding_at')->nullable(); $t->timestamp('archivada_at')->nullable(); $t->timestamps();
        });
        Schema::create('ficha_tecnica_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('ficha_tecnica_id'); $t->string('seccion')->nullable();
            $t->string('descripcion'); $t->decimal('cantidad', 12, 4)->default(0); $t->string('unidad')->nullable();
            $t->decimal('precio_unitario', 12, 2)->default(0); $t->decimal('subtotal', 12, 2)->default(0);
            $t->boolean('es_mano_obra')->default(false); $t->unsignedBigInteger('tarifa_proceso_id')->nullable();
            $t->unsignedBigInteger('material_id')->nullable();
            $t->integer('orden')->default(0); $t->timestamps();
        });
        Schema::create('materiales', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('descripcion')->nullable(); $t->string('unidad')->nullable();
            $t->string('unidad_norm')->nullable(); $t->boolean('activo')->default(true);
            $t->unsignedBigInteger('equivalente_a_id')->nullable(); $t->timestamp('archivado_at')->nullable();
            $t->decimal('precio_unitario', 12, 2)->default(0); $t->timestamps();
        });
        Schema::create('salarios_cargo', function (Blueprint $t) {
            $t->id(); $t->string('cargo')->unique(); $t->string('descripcion')->nullable();
            $t->decimal('salario_mensual', 12, 2)->default(0); $t->integer('dias_laborales_mes')->default(26);
            $t->decimal('tarifa_hora', 12, 2)->default(0); $t->timestamps();
        });
        Schema::create('tarifas_proceso', function (Blueprint $t) {
            $t->id(); $t->string('proceso'); $t->string('descripcion')->nullable(); $t->string('unidad')->nullable();
            $t->string('cargo')->nullable(); $t->string('aplica_a')->nullable();
            $t->decimal('dias_por_unidad', 8, 4)->default(0); $t->decimal('tarifa', 12, 2)->default(0); $t->timestamps();
        });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('categoria')->nullable(); $t->string('foto_url')->nullable();
            $t->decimal('precio_base', 12, 2)->default(0); $t->boolean('activo')->default(true);
        });
        Schema::create('material_precio_historial', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('material_id')->nullable(); $t->string('material_nombre');
            $t->decimal('precio_anterior', 12, 2); $t->decimal('precio_nuevo', 12, 2);
            $t->unsignedInteger('productos_afectados')->default(0); $t->decimal('impacto_total', 14, 2)->default(0);
            $t->unsignedBigInteger('usuario_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('ficha_costo_historial', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('ficha_tecnica_id');
            $t->decimal('costo_total_anterior', 14, 2)->default(0); $t->decimal('costo_materiales', 14, 2)->default(0);
            $t->decimal('costo_mano_obra', 14, 2)->default(0); $t->decimal('costo_total', 14, 2)->default(0);
            $t->string('motivo')->nullable(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tarifa_hora_historial', function (Blueprint $t) {
            $t->id(); $t->string('cargo'); $t->decimal('tarifa_anterior', 12, 2)->default(0); $t->decimal('tarifa_nueva', 12, 2)->default(0);
            $t->unsignedInteger('fichas_afectadas')->default(0); $t->decimal('impacto_total', 14, 2)->default(0);
            $t->unsignedBigInteger('usuario_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tipos_variante', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('afecta_precio')->default(true); $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('tipo_variante_opciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tipo_variante_id'); $t->string('nombre'); $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('producto_variante_configs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tipo_variante_id');
            $t->unsignedBigInteger('opcion_id'); $t->decimal('precio_adicional', 12, 2)->default(0);
            $t->integer('piezas_por_juego')->nullable(); $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id')->nullable(); $t->unsignedBigInteger('producto_id')->nullable();
            $t->unsignedBigInteger('combo_config_id')->nullable(); $t->unsignedInteger('cantidad')->default(1);
            $t->decimal('precio_unitario', 12, 2)->default(0); $t->boolean('es_restauracion')->default(false); $t->timestamps();
        });
        Schema::create('configuracion', function (Blueprint $t) {
            $t->string('clave')->primary(); $t->text('valor')->nullable(); $t->timestamp('updated_at')->nullable();
        });

        $this->completarEsquemaDeEntregas();

        $this->ebanista   = Usuario::forceCreate(['nombre' => 'Ebanista', 'rol' => 'ebanista', 'created_at' => now()]);
        $this->supervisor = Usuario::forceCreate(['nombre' => 'Sup', 'rol' => 'supervisor', 'acceso_costos' => true, 'created_at' => now()]);

        $this->mock(FichaRetriever::class)->shouldReceive('indexarFicha')->andReturnTrue()->byDefault();
    }

    /** Receta con materiales y mano de obra; devuelve su id. */
    private function ficha(string $nombre, float $mat, float $mo = 0, array $extra = []): int
    {
        $id = DB::table('fichas_tecnicas')->insertGetId($extra + ['nombre' => $nombre, 'categoria' => 'SOFAS']);
        if ($mat) DB::table('ficha_tecnica_items')->insert(['ficha_tecnica_id' => $id, 'descripcion' => 'TELA',
            'cantidad' => 1, 'precio_unitario' => $mat, 'subtotal' => $mat]);
        if ($mo) DB::table('ficha_tecnica_items')->insert(['ficha_tecnica_id' => $id, 'descripcion' => 'Tapizado',
            'cantidad' => 1, 'precio_unitario' => $mo, 'subtotal' => $mo, 'es_mano_obra' => true]);
        FichaTecnica::recalcularTotales($id);
        return $id;
    }

    // ── 6 y 3. Desperdicio, indirectos e historial de la receta ──────────────

    public function test_desperdicio_e_indirectos_suben_las_recetas_y_quedan_en_su_historial(): void
    {
        $id = $this->ficha('SOFA A', 100000, 50000);
        $this->assertEquals(150000, DB::table('fichas_tecnicas')->where('id', $id)->value('costo_total')); // en 0 %: lo de siempre

        $r = $this->actingAs($this->ebanista)->putJson('/api/configuracion/costos/extras', ['pct_desperdicio' => 10, 'pct_indirectos' => 20]);
        $r->assertOk()->assertJsonPath('fichas_afectadas', 1);

        // 100.000 + 10 % desperdicio + 50.000 = 160.000; + 20 % indirectos = 192.000
        $f = DB::table('fichas_tecnicas')->find($id);
        $this->assertEquals(10000, $f->costo_desperdicio);
        $this->assertEquals(32000, $f->costo_indirectos);
        $this->assertEquals(192000, $f->costo_total);

        $h = $this->actingAs($this->ebanista)->getJson("/api/fichas-tecnicas/{$id}/historial")->assertOk();
        $this->assertEquals(150000, $h->json('0.antes'));
        $this->assertEquals(192000, $h->json('0.despues'));
        $this->assertStringContainsString('Desperdicio general', $h->json('0.motivo'));
        $this->assertSame('Ebanista', $h->json('0.usuario'));
    }

    public function test_una_receta_con_su_propio_desperdicio_no_usa_el_general(): void
    {
        $id = $this->ficha('SOFA B', 100000, 0, ['pct_desperdicio' => 5]);
        $this->actingAs($this->ebanista)->putJson('/api/configuracion/costos/extras', ['pct_desperdicio' => 15, 'pct_indirectos' => 0])->assertOk();

        $this->assertEquals(105000, DB::table('fichas_tecnicas')->where('id', $id)->value('costo_total'));
    }

    // ── 4. Historial de tarifas y cuántas recetas movió ─────────────────────

    public function test_cambiar_la_tarifa_queda_en_el_historial_con_las_recetas_que_movio(): void
    {
        DB::table('salarios_cargo')->insert(['cargo' => 'tapicero', 'tarifa_hora' => 10000, 'dias_laborales_mes' => 26]);
        $tp = DB::table('tarifas_proceso')->insertGetId(['proceso' => 'tapizado', 'cargo' => 'tapicero', 'dias_por_unidad' => 0.5, 'tarifa' => 40000]);
        $id = $this->ficha('SOFA C', 100000);
        DB::table('ficha_tecnica_items')->insert(['ficha_tecnica_id' => $id, 'descripcion' => 'Tapizado',
            'precio_unitario' => 10000, 'subtotal' => 40000, 'es_mano_obra' => true, 'tarifa_proceso_id' => $tp, 'cantidad' => 4]);
        FichaTecnica::recalcularTotales($id);

        $r = $this->actingAs($this->ebanista)->putJson('/api/configuracion/costos', [
            'salarios' => [['cargo' => 'tapicero', 'salario_mensual' => 0, 'dias_laborales_mes' => 26, 'tarifa_hora' => 12000]],
            'procesos' => [['id' => $tp, 'dias_por_unidad' => 0.5]],
        ])->assertOk();

        // 4 horas de tapicero: 4 × 12.000 = 48.000 (antes 4 × 10.000)
        $this->assertEquals(148000, DB::table('fichas_tecnicas')->where('id', $id)->value('costo_total'));
        $this->assertSame(1, $r->json('fichas_afectadas'));
        $h = DB::table('tarifa_hora_historial')->first();
        $this->assertSame('tapicero', $h->cargo);
        $this->assertEquals(10000, $h->tarifa_anterior);
        $this->assertEquals(12000, $h->tarifa_nueva);
        $this->assertSame(1, (int) $h->fichas_afectadas);
    }

    // ── 13. Archivar en vez de borrar ───────────────────────────────────────

    public function test_borrar_una_receta_la_archiva_y_se_puede_devolver(): void
    {
        $id = $this->ficha('SOFA D', 100000);

        $this->actingAs($this->supervisor)->deleteJson("/api/fichas-tecnicas/{$id}")->assertOk()->assertJsonPath('archivada', true);
        $this->assertNotNull(DB::table('fichas_tecnicas')->where('id', $id)->value('archivada_at'));
        $this->assertSame(1, DB::table('ficha_tecnica_items')->where('ficha_tecnica_id', $id)->count());

        // No sale en la lista ni en los costos, sí en "Archivadas"
        $this->actingAs($this->supervisor)->getJson('/api/fichas-tecnicas')->assertOk()->assertJsonCount(0, 'fichas');
        $this->actingAs($this->supervisor)->getJson('/api/fichas-tecnicas?archivadas=1')->assertOk()->assertJsonPath('fichas.0.id', $id);
        $this->assertSame(0, FichaTecnica::vigentes(DB::table('fichas_tecnicas'))->count());

        $this->actingAs($this->supervisor)->postJson("/api/fichas-tecnicas/{$id}/restaurar")->assertOk();
        $this->assertNull(DB::table('fichas_tecnicas')->where('id', $id)->value('archivada_at'));
    }

    public function test_borrar_un_material_lo_archiva_sin_soltarlo_de_las_recetas(): void
    {
        $mat = DB::table('materiales')->insertGetId(['nombre' => 'ESPUMA', 'unidad' => 'unidad', 'precio_unitario' => 20000]);
        $id = $this->ficha('SOFA E', 0);
        DB::table('ficha_tecnica_items')->insert(['ficha_tecnica_id' => $id, 'descripcion' => 'ESPUMA', 'cantidad' => 2,
            'precio_unitario' => 20000, 'subtotal' => 40000, 'material_id' => $mat]);

        $this->actingAs($this->ebanista)->deleteJson("/api/materiales/{$mat}")->assertForbidden();
        $this->actingAs($this->supervisor)->deleteJson("/api/materiales/{$mat}")->assertOk()->assertJsonPath('archivado', true);

        $m = DB::table('materiales')->find($mat);
        $this->assertNotNull($m->archivado_at);
        $this->assertSame(0, (int) $m->activo); // el cotizador ya no lo ofrece
        $this->assertSame($mat, (int) DB::table('ficha_tecnica_items')->where('ficha_tecnica_id', $id)->value('material_id'));

        $this->actingAs($this->supervisor)->postJson("/api/materiales/{$mat}/restaurar")->assertOk();
        $m = DB::table('materiales')->find($mat);
        $this->assertNull($m->archivado_at);
        $this->assertSame(1, (int) $m->activo);
    }

    // ── 1 y 2. Costo por medida, congelado el día de la venta ───────────────

    public function test_el_costo_se_congela_con_la_receta_de_la_medida_vendida_y_no_viaja_con_la_orden(): void
    {
        $prod = DB::table('productos')->insertGetId(['nombre' => 'Cama Bali', 'precio_base' => 2000000]);
        $general = $this->ficha('CAMA BALI', 500000, 100000, ['producto_id' => $prod]);
        $m140    = $this->ficha('CAMA BALI 1.40', 600000, 100000, ['producto_id' => $prod, 'variante_config_id' => 7]);

        $item = new OrdenItem(['producto_id' => $prod, 'combo_config_id' => 7, 'cantidad' => 1, 'precio_unitario' => 2000000]);
        CostoDeItem::congelar($item);
        $this->assertEquals(700000, $item->costo_unitario);
        $this->assertEquals(600000, $item->costo_materiales_unitario);
        $this->assertSame($m140, $item->costo_ficha_id);

        // Una medida sin receta usa la general
        $otra = new OrdenItem(['producto_id' => $prod, 'combo_config_id' => 99, 'cantidad' => 1]);
        CostoDeItem::congelar($otra);
        $this->assertSame($general, $otra->costo_ficha_id);
        $this->assertEquals(600000, $otra->costo_unitario);

        // Si mañana sube la receta, lo congelado no cambia
        DB::table('ficha_tecnica_items')->where('ficha_tecnica_id', $m140)->where('es_mano_obra', false)->update(['subtotal' => 900000]);
        FichaTecnica::recalcularTotales($m140);
        CostoDeItem::congelar($item); // sin forzar: ya tenía costo
        $this->assertEquals(700000, $item->costo_unitario);

        // Las restauraciones no tienen receta
        $rest = new OrdenItem(['producto_id' => $prod, 'es_restauracion' => true, 'cantidad' => 1]);
        CostoDeItem::congelar($rest);
        $this->assertNull($rest->costo_unitario);

        // El costo no sale en el JSON de la orden (lo ve solo Costos)
        $this->assertArrayNotHasKey('costo_unitario', $item->attributesToArray());
        $this->assertArrayNotHasKey('costo_materiales_unitario', $item->attributesToArray());
    }

    public function test_una_receta_archivada_ya_no_es_el_costo_de_nada(): void
    {
        $prod = DB::table('productos')->insertGetId(['nombre' => 'Sofá Roma', 'precio_base' => 1000000]);
        $id = $this->ficha('SOFA ROMA', 300000, 0, ['producto_id' => $prod]);
        DB::table('fichas_tecnicas')->where('id', $id)->update(['archivada_at' => now()]);

        $this->assertNull(CostoDeItem::recetaDe($prod, null));
    }

    // ── 12. Simulador ───────────────────────────────────────────────────────

    public function test_el_simulador_recalcula_en_memoria_sin_tocar_nada(): void
    {
        $prod = DB::table('productos')->insertGetId(['nombre' => 'Sofá Milán', 'precio_base' => 220000]);
        $mat = DB::table('materiales')->insertGetId(['nombre' => 'TELA', 'unidad' => 'metro', 'precio_unitario' => 10000]);
        $id = DB::table('fichas_tecnicas')->insertGetId(['nombre' => 'SOFA MILAN', 'categoria' => 'SOFAS', 'producto_id' => $prod]);
        DB::table('ficha_tecnica_items')->insert(['ficha_tecnica_id' => $id, 'descripcion' => 'TELA', 'cantidad' => 10,
            'precio_unitario' => 10000, 'subtotal' => 100000, 'material_id' => $mat]);
        FichaTecnica::recalcularTotales($id);
        DB::table('configuracion')->insert(['clave' => 'factor_venta_sugerido', 'valor' => '2']);

        $r = $this->actingAs($this->ebanista)->postJson('/api/costos/simular', ['materiales' => [['id' => $mat, 'pct' => 20]]]);

        $r->assertOk()->assertJsonPath('resumen.cambian', 1);
        $this->assertEquals(100000, $r->json('fichas.0.costo_antes'));
        $this->assertEquals(120000, $r->json('fichas.0.costo_despues'));
        // 220.000 ÷ 100.000 = 2,2 (bien) → ÷ 120.000 = 1,83 (bajo el ×2)
        $this->assertSame('ok', $r->json('fichas.0.nivel_antes'));
        $this->assertSame('bajo', $r->json('fichas.0.nivel_despues'));
        $this->assertSame(1, $r->json('resumen.pasan_a_bajo'));

        // Nada cambió de verdad
        $this->assertEquals(10000, DB::table('materiales')->where('id', $mat)->value('precio_unitario'));
        $this->assertEquals(100000, DB::table('fichas_tecnicas')->where('id', $id)->value('costo_total'));
    }

    // ── 5. La factura de Compras pone el precio del material ────────────────

    public function test_la_factura_de_compras_actualiza_el_precio_del_material_solo_con_acceso_a_costos(): void
    {
        Schema::create('compras', function (Blueprint $t) {
            $t->id(); $t->string('item'); $t->unsignedInteger('cantidad')->default(1); $t->text('notas')->nullable();
            $t->unsignedBigInteger('solicitado_por_id')->nullable(); $t->string('estado')->default('pendiente');
            $t->string('comprador_nombre')->nullable(); $t->decimal('precio', 12, 2)->nullable(); $t->date('fecha_compra')->nullable();
            $t->string('factura_foto_url', 500)->nullable(); $t->unsignedBigInteger('registrado_por_id')->nullable();
            $t->unsignedBigInteger('material_id')->nullable(); $t->decimal('cantidad_material', 12, 4)->nullable();
            $t->boolean('precio_material_actualizado')->default(false); $t->timestamps();
        });
        $mat = DB::table('materiales')->insertGetId(['nombre' => 'ESPUMA', 'unidad' => 'unidad', 'precio_unitario' => 20000]);
        $id  = $this->ficha('SOFA F', 0);
        DB::table('ficha_tecnica_items')->insert(['ficha_tecnica_id' => $id, 'descripcion' => 'ESPUMA', 'cantidad' => 2,
            'precio_unitario' => 20000, 'subtotal' => 40000, 'material_id' => $mat]);
        FichaTecnica::recalcularTotales($id);

        $compra = fn () => DB::table('compras')->insertGetId(['item' => 'Espuma', 'estado' => 'pendiente', 'created_at' => now(), 'updated_at' => now()]);
        $datos = ['comprador_nombre' => 'Pedro', 'precio' => 250000, 'fecha_compra' => '2026-12-04',
            'factura_foto_url' => 'https://res.cloudinary.com/x/f.jpg',
            'material_id' => $mat, 'cantidad_material' => 10, 'actualizar_precio' => true];

        // Sin Costos no puede tocar el precio de un material
        $comprador = Usuario::forceCreate(['nombre' => 'Compras', 'rol' => 'vendedor', 'acceso_compras' => true, 'created_at' => now()]);
        $c1 = $compra();
        $this->actingAs($comprador)->patchJson("/api/compras/{$c1}/comprar", $datos)->assertForbidden();
        $this->assertSame('pendiente', DB::table('compras')->where('id', $c1)->value('estado'));

        $jefe = Usuario::forceCreate(['nombre' => 'Jefe', 'rol' => 'supervisor', 'acceso_compras' => true, 'acceso_costos' => true, 'created_at' => now()]);
        $c2 = $compra();
        $this->actingAs($jefe)->patchJson("/api/compras/{$c2}/comprar", $datos)->assertOk();

        // $250.000 ÷ 10 unidades = $25.000 c/u; la receta (2 unidades) pasa de 40.000 a 50.000
        $this->assertEquals(25000, DB::table('materiales')->where('id', $mat)->value('precio_unitario'));
        $this->assertEquals(50000, DB::table('fichas_tecnicas')->where('id', $id)->value('costo_total'));
        $this->assertSame(1, (int) DB::table('compras')->where('id', $c2)->value('precio_material_actualizado'));
        $this->assertSame(1, DB::table('material_precio_historial')->count());
    }
}
