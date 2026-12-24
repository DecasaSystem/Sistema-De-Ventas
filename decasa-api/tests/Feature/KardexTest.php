<?php

namespace Tests\Feature;

use App\Console\Commands\ConciliarKardex;
use App\Models\CatalogoTela;
use App\Models\Inventario;
use App\Models\InventarioVariante;
use App\Models\InventarioMovimiento;
use App\Support\RegistroKardex;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * El kardex (auditoría ERP 2026-12-21): todo cambio de saldo del stock queda
 * en el libro, se haga como se haga, y la suma del libro da el saldo.
 */
class KardexTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            $t->integer('stock_minimo')->default(0); $t->timestamp('updated_at')->nullable();
            $t->unique(['producto_id', 'tienda_id']);
        });
        Schema::create('inventario_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('variante_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            $t->integer('stock_minimo')->default(0);
        });
        Schema::create('catalogo_telas', function (Blueprint $t) {
            $t->id(); $t->string('referencia')->nullable();
            $t->decimal('metros_disponibles', 10, 2)->default(0); $t->decimal('metros_reservados', 10, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('inventario_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id')->nullable(); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->unsignedBigInteger('variante_id')->nullable(); $t->string('tipo'); $t->integer('cantidad');
            $t->string('motivo')->nullable(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->timestamp('created_at')->nullable();
        });

        // Lo sembrado antes de existir el libro entra como saldo inicial.
        DB::table('inventario')->insert(['producto_id' => 1, 'tienda_id' => 1, 'cantidad_disponible' => 5, 'cantidad_reservada' => 1]);
        (require base_path('database/migrations/2026_12_21_000005_crear_kardex.php'))->up();
        RegistroKardex::olvidar();
    }

    private function libro(string $nivel = 'producto')
    {
        return DB::table('kardex')->where('nivel', $nivel)->where('tipo', '<>', 'saldo_inicial')->orderBy('id')->get();
    }

    private function cuadra(): void
    {
        $this->assertSame([], (new ConciliarKardex)->descuadres());
    }

    public function test_arranca_con_el_saldo_de_hoy(): void
    {
        $filas = DB::table('kardex')->where('tipo', 'saldo_inicial')->orderBy('campo')->get();
        $this->assertCount(2, $filas);
        $this->assertEquals([5, 1], [(float) $filas[0]->cantidad, (float) $filas[1]->cantidad]);
        $this->cuadra();
    }

    public function test_sumar_por_consulta_con_la_llave_no_lee_nada_de_mas(): void
    {
        RegistroKardex::activo(); // ya sabe que la tabla existe (en producción lo recuerda la caché)
        \App\Services\SeccionesReserva::hay(); // igual: se pregunta una vez por petición
        DB::enableQueryLog();
        Inventario::where('producto_id', 1)->where('tienda_id', 1)->decrement('cantidad_disponible', 2);
        $consultas = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        // El UPDATE y el INSERT del libro; ningún SELECT antes.
        $this->assertSame(0, $consultas->filter(fn ($q) => str_starts_with(strtolower($q), 'select'))->count());
        $f = $this->libro()->sole();
        $this->assertSame(['salida', -2.0, 1, 1], [$f->tipo, (float) $f->cantidad, (int) $f->producto_id, (int) $f->tienda_id]);
        $this->cuadra();
    }

    public function test_sumar_a_una_fila_que_no_existe_no_anota(): void
    {
        Inventario::where('producto_id', 9)->where('tienda_id', 1)->increment('cantidad_disponible', 3);
        $this->assertCount(0, $this->libro());
    }

    public function test_por_el_registro_cargado(): void
    {
        $inv = Inventario::first();
        $inv->increment('cantidad_reservada', 2);
        $inv->update(['cantidad_disponible' => 1]);

        $libro = $this->libro();
        $this->assertSame(['apartado', 'salida'], $libro->pluck('tipo')->all());
        $this->assertEquals([2, -4], $libro->pluck('cantidad')->map(fn ($c) => (float) $c)->all());
        $this->assertEquals(1.0, (float) $libro[1]->saldo);
        $this->cuadra();
    }

    public function test_update_por_consulta_lee_antes_y_anota_la_diferencia(): void
    {
        Inventario::where('id', 1)->update(['cantidad_disponible' => 8]);
        Inventario::where('producto_id', 1)->update(['cantidad_reservada' => DB::raw('cantidad_reservada + 4')]);

        $libro = $this->libro();
        $this->assertEquals([3, 4], $libro->pluck('cantidad')->map(fn ($c) => (float) $c)->all());
        $this->assertEquals([8, 5], $libro->pluck('saldo')->map(fn ($c) => (float) $c)->all());
        $this->cuadra();
    }

    public function test_crear_y_borrar(): void
    {
        $v = InventarioVariante::create(['variante_id' => 7, 'tienda_id' => 2, 'cantidad_disponible' => 4]);
        $this->assertEquals(4.0, (float) $this->libro('variante')->sole()->cantidad);

        Inventario::where('producto_id', 1)->delete();
        $v->delete();
        $this->assertEquals([-5, -1], $this->libro()->pluck('cantidad')->map(fn ($c) => (float) $c)->all());
        $this->assertEquals([4, -4], $this->libro('variante')->pluck('cantidad')->map(fn ($c) => (float) $c)->all());
        $this->cuadra();
    }

    public function test_metros_de_tela_por_id(): void
    {
        $tela = CatalogoTela::create(['referencia' => 'T1', 'metros_disponibles' => 10.5]);
        CatalogoTela::where('id', $tela->id)->decrement('metros_disponibles', 2.25);

        $libro = $this->libro('tela');
        $this->assertEquals([10.5, -2.25], $libro->pluck('cantidad')->map(fn ($c) => (float) $c)->all());
        $this->assertSame($tela->id, (int) $libro[1]->tela_id);
        $this->cuadra();
    }

    public function test_en_una_transaccion_va_de_un_solo_insert_y_toma_el_motivo(): void
    {
        DB::enableQueryLog();
        DB::transaction(function () {
            Inventario::where('producto_id', 1)->where('tienda_id', 1)->decrement('cantidad_disponible', 1);
            Inventario::where('producto_id', 1)->where('tienda_id', 1)->decrement('cantidad_reservada', 1);
            InventarioMovimiento::create(['producto_id' => 1, 'tienda_id' => 1, 'tipo' => 'salida', 'cantidad' => 1, 'motivo' => 'Entrega orden #12']);
        });
        $inserts = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'insert into "kardex"'));
        DB::disableQueryLog();

        $this->assertCount(1, $inserts);
        $this->assertSame(['Entrega orden #12', 'Entrega orden #12'], $this->libro()->pluck('motivo')->all());
        $this->cuadra();
    }

    public function test_lo_deshecho_no_queda(): void
    {
        try {
            DB::transaction(function () {
                Inventario::where('producto_id', 1)->where('tienda_id', 1)->increment('cantidad_disponible', 3);
                throw new \RuntimeException('falla');
            });
        } catch (\RuntimeException) {
        }

        DB::transaction(function () {
            Inventario::where('producto_id', 1)->where('tienda_id', 1)->increment('cantidad_disponible', 1);
            try {
                DB::transaction(function () {
                    Inventario::where('producto_id', 1)->where('tienda_id', 1)->increment('cantidad_disponible', 50);
                    throw new \RuntimeException('falla adentro');
                });
            } catch (\RuntimeException) {
            }
        });

        $this->assertEquals([1], $this->libro()->pluck('cantidad')->map(fn ($c) => (float) $c)->all());
        $this->cuadra();
    }

    /**
     * Caso real (cambiar una tela por otra): una transacción de adentro se
     * confirma y después otra, al mismo nivel, se deshace. Lo de la primera sí
     * pasó y tiene que quedar.
     */
    public function test_lo_de_una_transaccion_de_adentro_confirmada_queda_aunque_otra_se_deshaga(): void
    {
        DB::transaction(function () {
            DB::transaction(fn () => Inventario::where('producto_id', 1)->where('tienda_id', 1)->increment('cantidad_disponible', 2));
            try {
                DB::transaction(function () {
                    Inventario::where('producto_id', 1)->where('tienda_id', 1)->increment('cantidad_disponible', 50);
                    throw new \RuntimeException('falla');
                });
            } catch (\RuntimeException) {
            }
        });

        $this->assertEquals([2], $this->libro()->pluck('cantidad')->map(fn ($c) => (float) $c)->all());
        $this->cuadra();
    }

    /**
     * Caso real (cambio de producto entregado): a mitad de la operación
     * Bonificaciones limpia sus memorias con `CachesDePeticion::olvidarTodo()`.
     * Eso no puede llevarse lo que el libro tiene por escribir.
     */
    public function test_limpiar_las_memorias_a_mitad_de_la_transaccion_no_pierde_nada(): void
    {
        DB::transaction(function () {
            Inventario::where('producto_id', 1)->where('tienda_id', 1)->increment('cantidad_disponible', 2);
            \App\Support\CachesDePeticion::olvidarTodo();
            Inventario::where('producto_id', 1)->where('tienda_id', 1)->increment('cantidad_disponible', 1);
        });

        $this->assertEquals([2, 1], $this->libro()->pluck('cantidad')->map(fn ($c) => (float) $c)->all());
        $this->cuadra();
    }

    public function test_el_documento_se_dice_o_sale_de_la_ruta(): void
    {
        RegistroKardex::documento('surtido', 44, 'Surtido aceptado', function () {
            Inventario::where('producto_id', 1)->where('tienda_id', 1)->increment('cantidad_disponible', 2);
        });

        $f = $this->libro()->sole();
        $this->assertSame(['surtido', 44, 'Surtido aceptado'], [$f->documento_tipo, (int) $f->documento_id, $f->motivo]);
    }

    public function test_conciliar_anota_lo_que_se_cambio_por_fuera(): void
    {
        DB::table('inventario')->where('id', 1)->update(['cantidad_disponible' => 9]); // se salta el modelo

        $this->artisan('kardex:conciliar')->assertSuccessful();

        $d = DB::table('kardex')->where('tipo', 'descuadre')->sole();
        $this->assertEquals([4.0, 9.0], [(float) $d->cantidad, (float) $d->saldo]);
        $this->cuadra();
    }

    public function test_la_pantalla_trae_el_saldo_corrido_y_dice_si_cuadra(): void
    {
        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('rol')->nullable(); $t->unsignedBigInteger('tienda_default_id')->nullable();
            $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) { $t->id(); $t->string('nombre'); });
        Schema::create('producto_variantes', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('producto_id'); });
        DB::table('tiendas')->insert([['id' => 1, 'nombre' => 'El Edén'], ['id' => 2, 'nombre' => 'Norte']]);
        $vendedora = \App\Models\Usuario::forceCreate(['nombre' => 'Gladys', 'rol' => 'vendedor', 'tienda_default_id' => 1]);

        RegistroKardex::documento('surtido', 7, 'Surtido de la fábrica', fn () =>
            Inventario::where('producto_id', 1)->where('tienda_id', 1)->increment('cantidad_disponible', 3));
        Inventario::where('producto_id', 1)->where('tienda_id', 1)->decrement('cantidad_disponible', 1);
        Inventario::create(['producto_id' => 1, 'tienda_id' => 2, 'cantidad_disponible' => 4]); // otra tienda

        $r = $this->actingAs($vendedora)->getJson('/api/inventario/1/kardex?tienda_id=2')->assertOk();

        // La vendedora ve su tienda aunque pida otra; lo último primero, con el saldo que dejó.
        $this->assertTrue($r->json('cuadra'));
        $this->assertSame(['El Edén'], array_values(array_unique(array_column($r->json('data'), 'tienda'))));
        $this->assertEquals([7, 8, 5], array_column($r->json('data'), 'saldo'));
        $this->assertSame(['salida', 'entrada', 'saldo_inicial'], array_column($r->json('data'), 'tipo'));
        $this->assertSame('surtido', $r->json('data.1.documento_tipo'));

        // Un cambio por fuera del modelo: la pantalla dice que no cuadra.
        DB::table('inventario')->where('producto_id', 1)->where('tienda_id', 1)->update(['cantidad_disponible' => 0]);
        $this->actingAs($vendedora)->getJson('/api/inventario/1/kardex')->assertOk()->assertJsonPath('cuadra', false);
    }

    public function test_sin_la_tabla_todo_sigue_igual(): void
    {
        Schema::drop('kardex');
        RegistroKardex::olvidar();
        \App\Support\Esquema::olvidar();

        Inventario::where('producto_id', 1)->where('tienda_id', 1)->increment('cantidad_disponible', 2);
        Inventario::first()->decrement('cantidad_reservada');
        $this->assertSame(7, (int) Inventario::first()->cantidad_disponible);
        $this->assertSame(0, (int) Inventario::first()->cantidad_reservada);
    }
}
