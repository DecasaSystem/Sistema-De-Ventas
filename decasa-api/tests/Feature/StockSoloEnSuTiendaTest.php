<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Meter y sacar stock piden lo mismo (auditoría de seguridad, 2026-12-24): un
 * vendedor de una tienda subió de 3 a 53 las unidades de otra por la API; al
 * sacarlas sí lo frenaba.
 */
class StockSoloEnSuTiendaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->unsignedBigInteger('tienda_default_id')->nullable();
            $t->boolean('acceso_reserva')->default(false);
            $t->boolean('activo')->default(true); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('activa')->default(true); $t->boolean('es_fabrica')->default(false);
        });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('categoria')->nullable(); $t->boolean('activo')->default(true);
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            $t->integer('stock_minimo')->default(0);
        });
        Schema::create('inventario_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->unsignedBigInteger('variante_id')->nullable(); $t->string('tipo'); $t->integer('cantidad');
            $t->string('motivo')->nullable(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->timestamps();
        });
        Schema::create('producto_variantes', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('producto_id'); });
        Schema::create('producto_variante_configs', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('producto_id'); });
        Schema::create('inventario_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('variante_id'); $t->unsignedBigInteger('tienda_id'); $t->integer('cantidad_disponible')->default(0);
        });
        Schema::create('inventario_variante_configs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('config_id'); $t->unsignedBigInteger('tienda_id'); $t->integer('cantidad_disponible')->default(0);
        });

        DB::table('tiendas')->insert([
            ['id' => 1, 'nombre' => 'Centro', 'es_fabrica' => false],
            ['id' => 2, 'nombre' => 'Norte', 'es_fabrica' => false],
            ['id' => 3, 'nombre' => 'Fábrica', 'es_fabrica' => true],
        ]);
        DB::table('productos')->insert(['id' => 1, 'nombre' => 'Armonia']);
        foreach ([1, 2, 3] as $t) {
            DB::table('inventario')->insert(['producto_id' => 1, 'tienda_id' => $t, 'cantidad_disponible' => 3]);
        }
    }

    private function persona(string $rol, ?int $tienda = null, bool $reserva = false): Usuario
    {
        return Usuario::create(['nombre' => $rol, 'email' => uniqid() . '@d.com', 'password' => 'x', 'rol' => $rol,
                                'tienda_default_id' => $tienda, 'acceso_reserva' => $reserva, 'created_at' => now()]);
    }

    private function mover(Usuario $u, string $que, int|string $tienda)
    {
        return $this->actingAs($u)->postJson("/api/inventario/{$que}", ['producto_id' => 1, 'tienda_id' => $tienda, 'cantidad' => 2]);
    }

    private function hay(int $tienda): int
    {
        return (int) DB::table('inventario')->where('tienda_id', $tienda)->value('cantidad_disponible');
    }

    public function test_un_vendedor_solo_mueve_el_stock_de_su_tienda(): void
    {
        $v = $this->persona('vendedor', 1);

        $this->mover($v, 'entrada', 1)->assertCreated();
        $this->assertSame(5, $this->hay(1));
        $this->mover($v, 'salida', 1)->assertSuccessful();
        $this->assertSame(3, $this->hay(1));

        foreach (['entrada', 'salida'] as $que) {
            $this->mover($v, $que, 2)->assertForbidden();
            $this->mover($v, $que, 3)->assertForbidden();
        }
        $this->mover($v, 'entrada', 'todas')->assertForbidden();
        $this->assertSame([3, 3], [$this->hay(2), $this->hay(3)]);
        $this->assertSame(0, DB::table('inventario_movimientos')->where('tienda_id', '!=', 1)->count());
    }

    public function test_quien_no_vende_no_mueve_stock_de_ninguna_tienda(): void
    {
        $c = $this->persona('conductor', 1);

        foreach (['entrada', 'salida'] as $que) {
            $this->mover($c, $que, 1)->assertForbidden();
            $this->mover($c, $que, 2)->assertForbidden();
        }
        $this->assertSame([3, 3], [$this->hay(1), $this->hay(2)]);
    }

    public function test_quien_tiene_reserva_mueve_la_fabrica_y_el_supervisor_todas(): void
    {
        // El Operario con Reserva entra por las rutas de la Reserva; por estas,
        // solo vendedores y supervisores.
        $r = $this->persona('vendedor', 2, true);
        $this->mover($r, 'entrada', 3)->assertCreated();
        $this->mover($r, 'entrada', 1)->assertForbidden();

        $s = $this->persona('supervisor');
        $this->mover($s, 'entrada', 1)->assertCreated();
        $this->mover($s, 'salida', 2)->assertSuccessful();
        $this->assertSame([5, 1, 5], [$this->hay(1), $this->hay(2), $this->hay(3)]);
    }
}
