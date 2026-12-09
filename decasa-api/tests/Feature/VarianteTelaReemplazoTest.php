<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Eliminar la variante de tela/color de un producto reemplazándola por otra
 * del mismo producto (usuario, 2026-12-07): el stock se junta en la otra y
 * lo vivo (órdenes abiertas, surtidos…) pasa a ella; lo entregado no cambia.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class VarianteTelaReemplazoTest extends TestCase
{
    private Usuario $jefa;
    private int $prod;
    private int $vieja;
    private int $nueva;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('productos', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->timestamps(); });
        Schema::create('producto_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->string('marca')->nullable(); $t->string('marca_tela')->nullable();
            $t->string('nombre_color')->nullable(); $t->string('medida')->nullable(); $t->decimal('precio_variante', 12, 2)->nullable();
            $t->string('foto_url')->nullable(); $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('inventario_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('variante_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            $t->integer('stock_minimo')->default(0); $t->timestamps();
        });
        Schema::create('inventario_variante_combinaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('variante_id'); $t->unsignedBigInteger('config_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0); $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) { $t->id(); $t->string('nombre'); });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->string('estado'); $t->integer('numero_orden')->nullable();
            $t->string('serie')->nullable(); $t->integer('serie_numero')->nullable();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('variante_id')->nullable();
        });
        Schema::create('surtido_items', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('variante_id')->nullable(); });

        $this->jefa = Usuario::create(['nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now()]);
        $this->prod  = DB::table('productos')->insertGetId(['nombre' => 'Sofá Telavid']);
        $this->vieja = DB::table('producto_variantes')->insertGetId(['producto_id' => $this->prod, 'marca_tela' => 'Lino', 'nombre_color' => 'Taupe ', 'activo' => true]);
        $this->nueva = DB::table('producto_variantes')->insertGetId(['producto_id' => $this->prod, 'marca_tela' => 'Lino', 'nombre_color' => 'Taupe', 'activo' => true]);
    }

    public function test_reemplazar_junta_el_stock_y_pasa_lo_vivo(): void
    {
        DB::table('inventario_variantes')->insert([
            ['variante_id' => $this->vieja, 'tienda_id' => 1, 'cantidad_disponible' => 3, 'cantidad_reservada' => 1],
            ['variante_id' => $this->vieja, 'tienda_id' => 2, 'cantidad_disponible' => 2, 'cantidad_reservada' => 0],
            ['variante_id' => $this->nueva, 'tienda_id' => 1, 'cantidad_disponible' => 4, 'cantidad_reservada' => 2],
        ]);
        DB::table('inventario_variante_combinaciones')->insert([
            ['variante_id' => $this->vieja, 'config_id' => 9, 'tienda_id' => 1, 'cantidad_disponible' => 2, 'cantidad_reservada' => 1],
            ['variante_id' => $this->nueva, 'config_id' => 9, 'tienda_id' => 1, 'cantidad_disponible' => 1, 'cantidad_reservada' => 0],
        ]);
        $abierta   = DB::table('ordenes')->insertGetId(['estado' => 'en_produccion']);
        $entregada = DB::table('ordenes')->insertGetId(['estado' => 'entregado']);
        $itAbierta   = DB::table('orden_items')->insertGetId(['orden_id' => $abierta, 'variante_id' => $this->vieja]);
        $itEntregada = DB::table('orden_items')->insertGetId(['orden_id' => $entregada, 'variante_id' => $this->vieja]);
        $surtido = DB::table('surtido_items')->insertGetId(['variante_id' => $this->vieja]);

        $usos = $this->actingAs($this->jefa)->getJson("/api/productos/{$this->prod}/variantes/{$this->vieja}/uso")->assertOk();
        $this->assertSame([$this->nueva], array_column($usos->json('otras'), 'id'));
        // La lista de reemplazo muestra cuántas tiene cada una.
        $stockNueva = (int) \DB::table('inventario_variantes')->where('variante_id', $this->nueva)->sum('cantidad_disponible');
        $this->assertSame($stockNueva, $usos->json('otras.0.stock'));

        $this->actingAs($this->jefa)
            ->deleteJson("/api/productos/{$this->prod}/variantes/{$this->vieja}", ['reemplazar_con_id' => $this->nueva])
            ->assertOk();

        $stock = fn ($v, $t) => DB::table('inventario_variantes')->where(['variante_id' => $v, 'tienda_id' => $t])->first();
        $this->assertSame([7, 3], [(int) $stock($this->nueva, 1)->cantidad_disponible, (int) $stock($this->nueva, 1)->cantidad_reservada]);
        $this->assertSame(2, (int) $stock($this->nueva, 2)->cantidad_disponible);
        $this->assertSame(0, (int) DB::table('inventario_variantes')->where('variante_id', $this->vieja)->sum('cantidad_disponible'));

        $combo = DB::table('inventario_variante_combinaciones')->where(['variante_id' => $this->nueva, 'config_id' => 9, 'tienda_id' => 1])->first();
        $this->assertSame([3, 1], [(int) $combo->cantidad_disponible, (int) $combo->cantidad_reservada]);

        $this->assertSame($this->nueva, (int) DB::table('orden_items')->where('id', $itAbierta)->value('variante_id'));
        $this->assertSame($this->vieja, (int) DB::table('orden_items')->where('id', $itEntregada)->value('variante_id'));
        $this->assertSame($this->nueva, (int) DB::table('surtido_items')->where('id', $surtido)->value('variante_id'));
        $this->assertFalse((bool) DB::table('producto_variantes')->where('id', $this->vieja)->value('activo'));
    }

    public function test_solo_eliminar_no_mueve_nada(): void
    {
        DB::table('inventario_variantes')->insert(['variante_id' => $this->vieja, 'tienda_id' => 1, 'cantidad_disponible' => 3]);

        $this->actingAs($this->jefa)->deleteJson("/api/productos/{$this->prod}/variantes/{$this->vieja}")->assertOk();

        $this->assertSame(3, (int) DB::table('inventario_variantes')->where('variante_id', $this->vieja)->value('cantidad_disponible'));
        $this->assertFalse((bool) DB::table('producto_variantes')->where('id', $this->vieja)->value('activo'));
    }

    public function test_no_se_reemplaza_con_otro_producto_ni_lo_hace_un_vendedor(): void
    {
        $otroProd = DB::table('productos')->insertGetId(['nombre' => 'Otro']);
        $ajena = DB::table('producto_variantes')->insertGetId(['producto_id' => $otroProd, 'marca_tela' => 'Lino', 'nombre_color' => 'Taupe', 'activo' => true]);
        $this->actingAs($this->jefa)
            ->deleteJson("/api/productos/{$this->prod}/variantes/{$this->vieja}", ['reemplazar_con_id' => $ajena])
            ->assertStatus(422);

        $vende = Usuario::create(['nombre' => 'V', 'email' => 'v@d.com', 'password' => 'x', 'rol' => 'vendedor', 'created_at' => now()]);
        $this->actingAs($vende)
            ->deleteJson("/api/productos/{$this->prod}/variantes/{$this->vieja}", ['reemplazar_con_id' => $this->nueva])
            ->assertForbidden();
        $this->assertTrue((bool) DB::table('producto_variantes')->where('id', $this->vieja)->value('activo'));
    }
}
