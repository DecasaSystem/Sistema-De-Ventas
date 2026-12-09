<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Quitar un tipo de variante de UN producto desde Gestionar (usuario,
 * 2026-12-09): antes era el aviso del navegador y se borraba todo; ahora dice
 * qué tiene y deja reemplazarlo por otro tipo en ese producto o quitarlo.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class QuitarTipoDeUnProductoTest extends TestCase
{
    private Usuario $jefa;
    private int $medida;
    private int $tamano;
    private int $bali;
    private int $roma;
    private array $op = [];
    private array $cfg = [];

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
            $t->id(); $t->string('nombre'); $t->string('foto_url')->nullable();
            $t->decimal('precio_base', 12, 2)->default(0); $t->timestamps();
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
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->string('estado')->default('pendiente_anticipo');
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('combo_config_id')->nullable();
            $t->integer('cantidad')->default(1); $t->integer('cantidad_entregada')->default(0);
            $t->timestamp('devuelto_en')->nullable();
        });

        $this->jefa = Usuario::create(['nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x',
                                       'rol' => 'supervisor', 'created_at' => now()]);

        $this->medida = DB::table('tipos_variante')->insertGetId(['nombre' => 'Medida', 'afecta_precio' => true]);
        $this->tamano = DB::table('tipos_variante')->insertGetId(['nombre' => 'Tamaño', 'afecta_precio' => true]);
        foreach (['1.40', '1.60'] as $n) {
            $this->op[$n] = DB::table('tipo_variante_opciones')->insertGetId(['tipo_variante_id' => $this->medida, 'nombre' => $n]);
        }
        $this->op['t1.40'] = DB::table('tipo_variante_opciones')->insertGetId(['tipo_variante_id' => $this->tamano, 'nombre' => '1.40']);

        $this->bali = DB::table('productos')->insertGetId(['nombre' => 'Cama Bali', 'precio_base' => 1000000]);
        $this->roma = DB::table('productos')->insertGetId(['nombre' => 'Cama Roma']);
        foreach (['1.40' => 1200000, '1.60' => 1500000] as $n => $precio) {
            $this->cfg[$n] = DB::table('producto_variante_configs')->insertGetId([
                'producto_id' => $this->bali, 'tipo_variante_id' => $this->medida, 'opcion_id' => $this->op[$n], 'precio_adicional' => $precio,
            ]);
        }
        // Roma también usa la Medida 1.40: no debe moverse.
        $this->cfg['roma'] = DB::table('producto_variante_configs')->insertGetId([
            'producto_id' => $this->roma, 'tipo_variante_id' => $this->medida, 'opcion_id' => $this->op['1.40'],
        ]);
        DB::table('inventario_variante_configs')->insert(['config_id' => $this->cfg['1.60'], 'tienda_id' => 1, 'cantidad_disponible' => 4]);
    }

    private function url(): string
    {
        return "/api/productos/{$this->bali}/variante-configs/tipo/{$this->medida}";
    }

    public function test_dice_que_tiene_el_producto_y_con_que_se_puede_reemplazar(): void
    {
        $r = $this->actingAs($this->jefa)->getJson($this->url() . '/usos')->assertOk();

        $r->assertJsonPath('tipo.nombre', 'Medida')
          ->assertJsonCount(2, 'versiones')
          ->assertJsonPath('versiones.1.opcion_nombre', '1.60')
          ->assertJsonPath('versiones.1.stock', 4)
          ->assertJsonPath('otros_tipos.0.nombre', 'Tamaño')
          ->assertJsonPath('otros_tipos.0.afecta_precio', true);
    }

    public function test_reemplazar_pasa_solo_este_producto_y_crea_la_opcion_que_falta(): void
    {
        $this->actingAs($this->jefa)->deleteJson($this->url(), [
            'reemplazar_con_id' => $this->tamano,
            'precios' => [$this->cfg['1.40'] => 1300000, $this->cfg['1.60'] => null],
        ])->assertOk()->assertJsonPath('pasados', 2);

        $c140 = DB::table('producto_variante_configs')->find($this->cfg['1.40']);
        $this->assertSame($this->tamano, (int) $c140->tipo_variante_id);
        $this->assertSame($this->op['t1.40'], (int) $c140->opcion_id);   // se juntó por nombre
        $this->assertEquals(1300000, $c140->precio_adicional);

        $c160 = DB::table('producto_variante_configs')->find($this->cfg['1.60']);
        $nueva = DB::table('tipo_variante_opciones')->where('tipo_variante_id', $this->tamano)->where('nombre', '1.60')->first();
        $this->assertNotNull($nueva);                                     // se creó en Tamaño
        $this->assertSame((int) $nueva->id, (int) $c160->opcion_id);
        $this->assertEquals(0, $c160->precio_adicional);                  // pendiente
        $this->assertSame(4, (int) DB::table('inventario_variante_configs')->where('config_id', $this->cfg['1.60'])->value('cantidad_disponible'));

        // La opción vieja y Roma no se tocaron.
        $this->assertSame($this->medida, (int) DB::table('tipo_variante_opciones')->where('id', $this->op['1.60'])->value('tipo_variante_id'));
        $this->assertSame($this->medida, (int) DB::table('producto_variante_configs')->where('id', $this->cfg['roma'])->value('tipo_variante_id'));
    }

    public function test_si_ya_tiene_esa_opcion_en_el_otro_tipo_se_queda(): void
    {
        DB::table('producto_variante_configs')->insert([
            'producto_id' => $this->bali, 'tipo_variante_id' => $this->tamano, 'opcion_id' => $this->op['t1.40'],
        ]);

        $this->actingAs($this->jefa)->deleteJson($this->url(), ['reemplazar_con_id' => $this->tamano])
            ->assertOk()->assertJsonPath('pasados', 1)->assertJsonPath('se_quedan', ['1.40']);

        $c140 = DB::table('producto_variante_configs')->find($this->cfg['1.40']);
        $this->assertSame($this->medida, (int) $c140->tipo_variante_id);
        $this->assertEquals(1500000, DB::table('producto_variante_configs')->where('id', $this->cfg['1.60'])->value('precio_adicional'));
    }

    public function test_quitar_sin_reemplazo_borra_las_versiones_de_este_producto(): void
    {
        $this->actingAs($this->jefa)->deleteJson($this->url())->assertOk();

        $this->assertSame(0, DB::table('producto_variante_configs')->where('producto_id', $this->bali)->count());
        $this->assertSame(1, DB::table('producto_variante_configs')->where('producto_id', $this->roma)->count());
    }

    public function test_sin_reemplazo_no_se_deja_si_hay_ordenes_por_entregar(): void
    {
        $orden = DB::table('ordenes')->insertGetId(['estado' => 'en_produccion']);
        DB::table('orden_items')->insert(['orden_id' => $orden, 'combo_config_id' => $this->cfg['1.40'], 'cantidad' => 1]);

        $this->actingAs($this->jefa)->getJson($this->url() . '/usos')->assertJsonPath('versiones.0.ordenes', 1);
        $this->actingAs($this->jefa)->deleteJson($this->url())->assertStatus(422);
        $this->assertSame(2, DB::table('producto_variante_configs')->where('producto_id', $this->bali)->count());

        // Reemplazando sí se puede: la orden sigue con la misma versión.
        $this->actingAs($this->jefa)->deleteJson($this->url(), ['reemplazar_con_id' => $this->tamano])->assertOk();
    }
}
