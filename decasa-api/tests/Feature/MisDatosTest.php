<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Support\RangoDeUsuarios;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Configuración → Mi cuenta: cada uno corrige sus datos (usuario, 2026-12-28). */
class MisDatosTest extends TestCase
{
    private Usuario $jefe;
    private Usuario $ana;
    private int $sup;
    private int $ven;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('roles', function (Blueprint $t) {
            $t->id(); $t->string('clave'); $t->string('nombre'); $t->string('arquetipo'); $t->json('modulos_venta')->nullable();
            $t->boolean('activo')->default(true); $t->integer('orden')->default(0); $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('ciudad')->nullable(); $t->boolean('activa')->default(true); $t->timestamps();
        });
        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('cedula')->nullable(); $t->string('email')->nullable()->unique(); $t->string('password')->nullable();
            $t->string('google_id')->nullable(); $t->string('rol')->default('vendedor'); $t->unsignedBigInteger('rol_id')->nullable();
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->unsignedBigInteger('nomina_sueldo_id')->nullable();
            $t->string('periodicidad')->nullable(); $t->boolean('independiente')->default(false); $t->boolean('facturacion')->default(false);
            foreach (['apto_comisiones', 'apto_produccion', 'notif_asignar_fecha', 'notif_stock', 'lleva_encargos'] as $c) $t->boolean($c)->default(false);
            $t->integer('encargo_revision_dias')->nullable();
            $t->boolean('activo')->default(true); $t->boolean('no_usa_programa')->default(false);
            $t->boolean('acceso_nomina')->default(false); $t->boolean('es_super_admin')->default(false);
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id(); $t->morphs('tokenable'); $t->text('name'); $t->string('token', 64)->unique();
            $t->text('abilities')->nullable(); $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable(); $t->timestamps();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo'); $t->string('titulo');
            $t->text('mensaje')->nullable(); $t->json('datos')->nullable(); $t->boolean('leida')->default(false);
            $t->boolean('urgente')->default(false); $t->timestamps();
        });
        Schema::create('tipos_proceso', function (Blueprint $t) { $t->id(); $t->string('clave')->nullable(); $t->string('linea')->nullable(); });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tipo_proceso_id'); $t->unsignedBigInteger('usuario_id'); $t->string('linea')->nullable();
        });
        Schema::create('permisos_bitacora', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('actor_id')->nullable(); $t->unsignedBigInteger('usuario_id'); $t->json('cambios'); $t->timestamp('created_at')->nullable();
        });
        (require database_path('migrations/2026_12_31_000003_segundo_paso_al_entrar.php'))->up();
        (require database_path('migrations/2026_12_31_000004_invitaciones_de_cuenta.php'))->up();
        (require database_path('migrations/2026_12_31_000005_datos_personales_en_usuarios.php'))->up();

        $this->sup = DB::table('roles')->insertGetId(['clave' => 'supervisor', 'nombre' => 'Supervisor', 'arquetipo' => 'supervisor']);
        $this->ven = DB::table('roles')->insertGetId(['clave' => 'vendedor', 'nombre' => 'Vendedor', 'arquetipo' => 'vendedor']);
        DB::table('tiendas')->insert(['nombre' => 'Norte']);
        $this->jefe = $this->persona('Jefe', ['rol' => 'supervisor', 'rol_id' => $this->sup, 'es_super_admin' => true]);
        $this->ana  = $this->persona('Ana', ['rol_id' => $this->ven, 'tienda_default_id' => 1]);
        RangoDeUsuarios::olvidar();
        Sanctum::actingAs($this->ana);
    }

    private function persona(string $nombre, array $mas = []): Usuario
    {
        return Usuario::findOrFail(DB::table('usuarios')->insertGetId($mas + ['nombre' => $nombre,
            'email' => strtolower($nombre) . '@correo.test', 'rol' => 'vendedor', 'created_at' => now()]));
    }

    private function guardar(array $datos)
    {
        return $this->patchJson('/api/auth/mis-datos', $datos);
    }

    public function test_cada_uno_corrige_sus_datos(): void
    {
        $this->guardar(['nombre' => '  Ana   María Ñáñez ', 'cedula' => '1.094.123.456', 'telefono' => '300 123 4567',
            'emergencia_nombre' => 'Marta, mi mamá', 'emergencia_telefono' => '(606) 745-1234'])
            ->assertOk()->assertExactJson(['nombre' => 'Ana María Ñáñez', 'cedula' => '1094123456', 'telefono' => '300 123 4567',
                'emergencia_nombre' => 'Marta, mi mamá', 'emergencia_telefono' => '(606) 745-1234']);
        $this->getJson('/api/auth/mis-datos')->assertOk()->assertJsonPath('cedula', '1094123456');

        // El teléfono se puede quitar; lo que no se manda queda igual.
        $this->guardar(['telefono' => ''])->assertOk()->assertJsonPath('telefono', null)->assertJsonPath('cedula', '1094123456');
        $this->guardar(['cedula' => ''])->assertStatus(422)->assertJsonValidationErrors('cedula');
    }

    public function test_no_deja_cambiar_nada_mas_ni_a_otra_persona(): void
    {
        $this->guardar(['id' => $this->jefe->id, 'telefono' => '3001234567', 'rol' => 'supervisor', 'rol_id' => $this->sup, 'es_super_admin' => true,
            'email' => 'otro@correo.test', 'tienda_default_id' => null, 'acceso_nomina' => true, 'nomina_sueldo_id' => 9])->assertOk();

        $ana = $this->ana->fresh();
        $this->assertSame(['vendedor', $this->ven, 'ana@correo.test', 1, null], [$ana->rol, $ana->rol_id, $ana->email, $ana->tienda_default_id, $ana->nomina_sueldo_id]);
        $this->assertFalse((bool) $ana->es_super_admin || (bool) $ana->acceso_nomina);
        $this->assertNull($this->jefe->fresh()->telefono);
    }

    public function test_lo_mal_escrito_no_se_guarda(): void
    {
        $this->persona('Beto Ruiz', ['cedula' => '1.234.567']);
        foreach ([
            ['nombre' => ''], ['nombre' => 'An'], ['nombre' => 'Ana 123'], ['nombre' => 'beto ruiz'],
            ['cedula' => '12'], ['cedula' => 'ANA'], ['cedula' => '1234567'],
            ['telefono' => '300'], ['telefono' => 'mi celular'],
        ] as $mal) {
            $this->guardar($mal)->assertStatus(422)->assertJsonValidationErrors(array_key_first($mal));
        }
        $this->assertStringNotContainsString('Beto', $this->guardar(['cedula' => '1234567'])->json('errors.cedula.0'), 'no dice de quién es');
        $this->assertSame(['Ana', null], [$this->ana->fresh()->nombre, $this->ana->fresh()->cedula]);
    }

    public function test_lo_que_ya_tenia_no_estorba(): void
    {
        DB::table('usuarios')->where('id', $this->ana->id)->update(['nombre' => 'Ana 2', 'cedula' => '1.2']);
        Sanctum::actingAs($this->ana->fresh());

        $this->guardar(['nombre' => 'Ana 2', 'cedula' => '1.2', 'telefono' => '3001234567'])->assertOk();
        $this->assertSame(0, DB::table('notificaciones')->count());
    }

    public function test_el_super_admin_se_entera_del_nombre_y_el_documento_pero_no_del_telefono(): void
    {
        $this->guardar(['telefono' => '3001234567'])->assertOk();
        $this->assertSame(0, DB::table('notificaciones')->count());

        $this->guardar(['nombre' => 'Ana Ruiz', 'cedula' => '1094123456'])->assertOk();
        $aviso = DB::table('notificaciones')->sole();
        $this->assertSame([$this->jefe->id, 'datos_cambiados_equipo'], [(int) $aviso->usuario_id, $aviso->tipo]);
        $this->assertStringContainsString('antes Ana', $aviso->mensaje);
        $this->assertStringNotContainsString('1094123456', $aviso->mensaje);
    }

    public function test_el_telefono_no_viaja_con_la_persona_pero_si_en_su_ficha(): void
    {
        $this->guardar(['telefono' => '3001234567'])->assertOk();
        $this->assertArrayNotHasKey('telefono', $this->ana->fresh()->toArray());

        Sanctum::actingAs($this->jefe);
        $this->putJson("/api/usuarios/{$this->ana->id}", ['cedula' => '1094123456', 'telefono' => '3119876543'])->assertOk()
            ->assertJsonPath('telefono', '3119876543')->assertJsonPath('cedula', '1094123456');
        $this->putJson("/api/usuarios/{$this->ana->id}", ['telefono' => '12'])->assertStatus(422);
    }
}
