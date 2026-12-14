<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Asistente para cerrar una tienda (usuario, 2026-12-14).
 *
 * - Muestra la gente, el stock libre y apartado y las órdenes abiertas.
 * - Al cerrar pasa a cada persona a la tienda escogida y deja la tienda
 *   desactivada con su fecha de cierre; solo un supervisor.
 * - No cierra la fábrica ni mueve a alguien que ya no es de esa tienda.
 */
class CerrarTiendaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('activa')->default(true); $t->date('cerrada_en')->nullable();
            $t->boolean('es_fabrica')->default(false); $t->boolean('es_independientes')->default(false); $t->timestamps();
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0); $t->timestamps();
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id')->nullable(); $t->string('estado'); $t->timestamps();
        });

        DB::table('tiendas')->insert([
            ['id' => 1, 'nombre' => 'Circunvalar', 'es_fabrica' => false], ['id' => 2, 'nombre' => 'Unicentro', 'es_fabrica' => false],
            ['id' => 3, 'nombre' => 'Fábrica', 'es_fabrica' => true],
        ]);
        DB::table('inventario')->insert([
            ['producto_id' => 10, 'tienda_id' => 1, 'cantidad_disponible' => 5, 'cantidad_reservada' => 2],
            ['producto_id' => 11, 'tienda_id' => 1, 'cantidad_disponible' => 1, 'cantidad_reservada' => 1],
        ]);
    }

    private function sup(): Usuario
    {
        return Usuario::create(['nombre' => 'Sup', 'rol' => 'supervisor', 'activo' => true, 'tienda_default_id' => 2]);
    }

    public function test_muestra_lo_que_queda_en_la_tienda(): void
    {
        Usuario::create(['nombre' => 'Génesis', 'rol' => 'vendedor', 'activo' => true, 'tienda_default_id' => 1]);

        $this->actingAs($this->sup(), 'sanctum')->getJson('/api/tiendas/1/cierre')
            ->assertOk()
            ->assertJsonPath('personas.0.nombre', 'Génesis')
            ->assertJsonPath('inventario.libres', 3)
            ->assertJsonPath('inventario.apartadas', 3)
            ->assertJsonPath('inventario.productos', 1)
            ->assertJsonPath('destinos.0.nombre', 'Unicentro')
            ->assertJsonCount(1, 'destinos'); // ni ella misma ni la fábrica
    }

    public function test_cierra_y_pasa_a_su_gente(): void
    {
        $g = Usuario::create(['nombre' => 'Génesis', 'rol' => 'vendedor', 'activo' => true, 'tienda_default_id' => 1]);
        $m = Usuario::create(['nombre' => 'María', 'rol' => 'vendedor', 'activo' => true, 'tienda_default_id' => 1]);

        $this->actingAs($this->sup(), 'sanctum')
            ->postJson('/api/tiendas/1/cerrar', ['personas' => [['usuario_id' => $g->id, 'tienda_id' => 2]]])
            ->assertOk()
            ->assertJsonPath('movidas.0.nombre', 'Génesis');

        $this->assertSame(2, (int) $g->fresh()->tienda_default_id);
        $this->assertSame(1, (int) $m->fresh()->tienda_default_id);   // "dejarla así"
        $t = DB::table('tiendas')->find(1);
        $this->assertSame(0, (int) $t->activa);
        $this->assertNotNull($t->cerrada_en);
    }

    public function test_no_cierra_la_fabrica_ni_mueve_a_alguien_de_otra_tienda(): void
    {
        $otro = Usuario::create(['nombre' => 'Juan', 'rol' => 'vendedor', 'activo' => true, 'tienda_default_id' => 2]);
        $sup = $this->sup();

        $this->actingAs($sup, 'sanctum')->postJson('/api/tiendas/3/cerrar', [])->assertStatus(422);
        $this->actingAs($sup, 'sanctum')
            ->postJson('/api/tiendas/1/cerrar', ['personas' => [['usuario_id' => $otro->id, 'tienda_id' => 2]]])
            ->assertStatus(422);
        $this->assertSame(1, (int) DB::table('tiendas')->find(1)->activa);
    }

    public function test_solo_un_supervisor(): void
    {
        $v = Usuario::create(['nombre' => 'Ana', 'rol' => 'vendedor', 'activo' => true, 'tienda_default_id' => 1]);
        $this->actingAs($v, 'sanctum')->postJson('/api/tiendas/1/cerrar', [])->assertForbidden();
    }
}
