<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Eliminar una opción de variante ("1.40") o un tipo pregunta antes, dice en
 * qué productos se usa y deja reemplazarla por otra opción del mismo tipo,
 * como al eliminar un material en Costos (usuario, 2026-12-07).
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class VarianteEliminarConReemplazoTest extends TestCase
{
    private Usuario $jefa;
    private int $medida;
    private array $op = [];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('tipos_variante', function (Blueprint $t) {
            $t->id(); $t->string('nombre', 100)->unique(); $t->boolean('afecta_precio')->default(false);
            $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('tipo_variante_opciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tipo_variante_id'); $t->string('nombre', 100);
            $t->boolean('activo')->default(true); $t->timestamps();
            $t->unique(['tipo_variante_id', 'nombre']);
        });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('foto_url')->nullable(); $t->timestamps();
        });
        Schema::create('producto_variante_configs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tipo_variante_id');
            $t->unsignedBigInteger('opcion_id'); $t->decimal('precio_adicional', 12, 2)->default(0);
            $t->unsignedInteger('piezas_por_juego')->nullable(); $t->timestamps();
            $t->unique(['producto_id', 'tipo_variante_id', 'opcion_id']);
        });
        Schema::create('inventario_variante_configs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('config_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0); $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('combo_config_id')->nullable();
        });

        $this->jefa = Usuario::create(['nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x',
                                       'rol' => 'supervisor', 'created_at' => now()]);

        $this->medida = DB::table('tipos_variante')->insertGetId(['nombre' => 'Medida', 'afecta_precio' => true, 'activo' => true]);
        foreach (['1,40', '1.40', '1.60'] as $n) {
            $this->op[$n] = DB::table('tipo_variante_opciones')->insertGetId(['tipo_variante_id' => $this->medida, 'nombre' => $n, 'activo' => true]);
        }
    }

    private function producto(string $nombre, array $opciones): array
    {
        $pid = DB::table('productos')->insertGetId(['nombre' => $nombre]);
        $configs = [];
        foreach ($opciones as $n => $precio) {
            $configs[$n] = DB::table('producto_variante_configs')->insertGetId([
                'producto_id' => $pid, 'tipo_variante_id' => $this->medida, 'opcion_id' => $this->op[$n], 'precio_adicional' => $precio,
            ]);
        }
        return [$pid, $configs];
    }

    public function test_dice_donde_se_usa_la_opcion(): void
    {
        [$bali, $cb] = $this->producto('Cama Bali', ['1,40' => 1500000, '1.60' => 1800000]);
        [$nube]      = $this->producto('Cama Nube', ['1.40' => 0]);
        DB::table('inventario_variante_configs')->insert([
            ['config_id' => $cb['1,40'], 'tienda_id' => 1, 'cantidad_disponible' => 2],
            ['config_id' => $cb['1,40'], 'tienda_id' => 2, 'cantidad_disponible' => 3],
        ]);
        DB::table('orden_items')->insert([
            ['orden_id' => 7, 'combo_config_id' => $cb['1,40']],
            ['orden_id' => 7, 'combo_config_id' => $cb['1,40']],
            ['orden_id' => 9, 'combo_config_id' => $cb['1,40']],
        ]);

        $r = $this->actingAs($this->jefa)->getJson("/api/tipos-variante/opciones/{$this->op['1,40']}/usos")->assertOk();

        $r->assertJsonPath('total', 1)
          ->assertJsonPath('usos.0.producto_nombre', 'Cama Bali')
          ->assertJsonPath('usos.0.stock', 5)
          ->assertJsonPath('usos.0.ordenes', 2)
          ->assertJsonPath('usos.0.precio_adicional', 1500000);
        $this->assertEqualsCanonicalizing([$this->op['1,40'], $this->op['1.60']], $r->json('usos.0.opciones_del_tipo'));
        $this->assertEqualsCanonicalizing(['1.40', '1.60'], array_column($r->json('otras_opciones'), 'nombre'));

        $this->actingAs($this->jefa)->getJson("/api/tipos-variante/{$this->medida}/usos")
            ->assertOk()->assertJsonPath('total', 2);
    }

    public function test_reemplazar_pasa_la_version_sin_mover_precio_ni_stock(): void
    {
        [$bali, $cb] = $this->producto('Cama Bali', ['1,40' => 1500000]);
        [$roma, $cr] = $this->producto('Cama Roma', ['1,40' => 900000, '1.40' => 950000]);   // ya tiene la buena
        DB::table('inventario_variante_configs')->insert(['config_id' => $cb['1,40'], 'tienda_id' => 1, 'cantidad_disponible' => 4]);

        $this->actingAs($this->jefa)
            ->deleteJson("/api/tipos-variante/opciones/{$this->op['1,40']}", ['reemplazar_con_id' => $this->op['1.40']])
            ->assertOk()->assertJsonPath('pasados', 1)->assertJsonPath('se_quedan', ['Cama Roma']);

        // La misma fila, ahora con la otra opción: precio y stock siguen con ella.
        $config = DB::table('producto_variante_configs')->find($cb['1,40']);
        $this->assertSame($this->op['1.40'], (int) $config->opcion_id);
        $this->assertEquals(1500000, $config->precio_adicional);
        $this->assertSame(4, (int) DB::table('inventario_variante_configs')->where('config_id', $cb['1,40'])->value('cantidad_disponible'));

        // La que ya tenía las dos no se toca.
        $this->assertSame($this->op['1,40'], (int) DB::table('producto_variante_configs')->where('id', $cr['1,40'])->value('opcion_id'));

        // La opción queda eliminada.
        $this->assertFalse((bool) DB::table('tipo_variante_opciones')->where('id', $this->op['1,40'])->value('activo'));
    }

    public function test_sin_reemplazo_los_productos_la_conservan(): void
    {
        [$bali, $cb] = $this->producto('Cama Bali', ['1,40' => 1500000]);

        $this->actingAs($this->jefa)->deleteJson("/api/tipos-variante/opciones/{$this->op['1,40']}")
            ->assertOk()->assertJsonPath('pasados', 0);

        $this->assertSame($this->op['1,40'], (int) DB::table('producto_variante_configs')->where('id', $cb['1,40'])->value('opcion_id'));
        $this->assertFalse((bool) DB::table('tipo_variante_opciones')->where('id', $this->op['1,40'])->value('activo'));
    }

    public function test_solo_se_reemplaza_por_una_opcion_del_mismo_tipo_y_en_uso(): void
    {
        $color = DB::table('tipos_variante')->insertGetId(['nombre' => 'Color', 'activo' => true]);
        $azul  = DB::table('tipo_variante_opciones')->insertGetId(['tipo_variante_id' => $color, 'nombre' => 'Azul', 'activo' => true]);
        DB::table('tipo_variante_opciones')->where('id', $this->op['1.60'])->update(['activo' => false]);

        foreach ([$azul, $this->op['1.60'], $this->op['1,40']] as $malo) {
            $this->actingAs($this->jefa)
                ->deleteJson("/api/tipos-variante/opciones/{$this->op['1,40']}", ['reemplazar_con_id' => $malo])
                ->assertStatus(422);
        }
        $this->assertTrue((bool) DB::table('tipo_variante_opciones')->where('id', $this->op['1,40'])->value('activo'));
    }

    public function test_un_vendedor_no_ve_ni_elimina(): void
    {
        $vende = Usuario::create(['nombre' => 'Vende', 'email' => 'v@d.com', 'password' => 'x', 'rol' => 'vendedor', 'created_at' => now()]);
        $this->actingAs($vende)->getJson("/api/tipos-variante/opciones/{$this->op['1,40']}/usos")->assertForbidden();
        $this->actingAs($vende)->deleteJson("/api/tipos-variante/opciones/{$this->op['1,40']}")->assertForbidden();
    }
}
