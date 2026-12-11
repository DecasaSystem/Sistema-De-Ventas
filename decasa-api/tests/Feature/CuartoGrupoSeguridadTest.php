<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-12-10, decisiones del dueño del 2026-12-11:
 *
 * - H7: el precio base de un producto lo cambia solo el supervisor (es lo que
 *   cobra Nueva orden y lo que Elena les dice a los clientes). Las fotos solo
 *   pueden ser de Cloudinary o S3.
 * - H16: el camino viejo para crear restauraciones (sin permisos, sin
 *   consecutivo, sin anticipo) ya no existe; se crean en Nueva orden.
 */
class CuartoGrupoSeguridadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamps();
        });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('categoria')->nullable();
            $t->decimal('precio_base', 12, 2)->default(0); $t->text('descripcion')->nullable();
            $t->string('foto_url')->nullable(); $t->string('foto_url_2')->nullable();
            $t->string('medidas')->nullable(); $t->string('material')->nullable();
            $t->boolean('personalizable')->default(false); $t->boolean('es_tapizado')->default(false);
            $t->boolean('tiene_tallas')->default(false); $t->boolean('activo')->default(true);
            $t->timestamps();
        });
    }

    private function usuario(string $rol): Usuario
    {
        return Usuario::create(['nombre' => ucfirst($rol), 'email' => "$rol@d.com", 'password' => 'x', 'rol' => $rol, 'tienda_default_id' => 1]);
    }

    private function producto(): int
    {
        return DB::table('productos')->insertGetId(['nombre' => 'Sofá Milán', 'precio_base' => 2500000]);
    }

    public function test_solo_el_supervisor_cambia_el_precio_base(): void
    {
        $id = $this->producto();

        foreach (['vendedor', 'conductor'] as $rol) {
            $this->actingAs($this->usuario($rol))
                ->patchJson("/api/productos/{$id}", ['precio_base' => 100])
                ->assertStatus(403);
        }
        $this->assertEquals(2500000, DB::table('productos')->where('id', $id)->value('precio_base'));

        $this->actingAs($this->usuario('supervisor'))
            ->patchJson("/api/productos/{$id}", ['precio_base' => 2600000])
            ->assertOk();
        $this->assertEquals(2600000, DB::table('productos')->where('id', $id)->value('precio_base'));
    }

    public function test_el_vendedor_sigue_editando_lo_demas(): void
    {
        $id = $this->producto();

        // Mandar el mismo precio que ya tiene no es cambiarlo.
        $this->actingAs($this->usuario('vendedor'))
            ->patchJson("/api/productos/{$id}", ['descripcion' => 'Tres puestos', 'precio_base' => 2500000])
            ->assertOk();
        $this->assertSame('Tres puestos', DB::table('productos')->where('id', $id)->value('descripcion'));
    }

    public function test_la_foto_tiene_que_ser_de_cloudinary(): void
    {
        $id  = $this->producto();
        $sup = $this->usuario('supervisor');

        foreach ([
            'https://res.cloudinary.com.atacante.tld/x.jpg',
            'http://res.cloudinary.com/demo/x.jpg',
            'http://10.0.0.5/x.jpg',
        ] as $url) {
            $this->actingAs($sup)->patchJson("/api/productos/{$id}", ['foto_url' => $url])->assertStatus(422);
        }

        $this->actingAs($sup)
            ->patchJson("/api/productos/{$id}", ['foto_url' => 'https://res.cloudinary.com/demo/image/upload/sofa.jpg'])
            ->assertOk();
    }

    public function test_ya_no_se_crean_restauraciones_por_el_camino_viejo(): void
    {
        $this->actingAs($this->usuario('vendedor'))
            ->postJson('/api/restauraciones', ['cliente_id' => 1, 'tienda_id' => 1])
            ->assertStatus(405);
    }
}
