<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Support\RangoDeUsuarios;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Para lo grave se vuelve a pedir la contraseña (auditoría de seguridad, S7). */
class ClaveParaLoGraveTest extends TestCase
{
    private Usuario $jefe;
    private Usuario $ana;
    private int $rol;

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
            $t->id(); $t->string('nombre'); $t->string('cedula')->nullable(); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('google_id')->nullable(); $t->string('rol')->default('vendedor'); $t->unsignedBigInteger('rol_id')->nullable();
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->unsignedBigInteger('nomina_sueldo_id')->nullable();
            $t->string('periodicidad')->nullable(); $t->boolean('independiente')->default(false);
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
        Schema::create('permisos_bitacora', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('actor_id')->nullable(); $t->unsignedBigInteger('usuario_id'); $t->json('cambios'); $t->timestamp('created_at')->nullable();
        });

        $sup = DB::table('roles')->insertGetId(['clave' => 'supervisor', 'nombre' => 'Supervisor', 'arquetipo' => 'supervisor']);
        $this->rol = DB::table('roles')->insertGetId(['clave' => 'vendedor', 'nombre' => 'Vendedor', 'arquetipo' => 'vendedor']);
        DB::table('tiendas')->insert(['nombre' => 'Norte']);
        $this->jefe = $this->persona('Jefe', ['rol' => 'supervisor', 'rol_id' => $sup, 'es_super_admin' => true]);
        $this->ana  = $this->persona('Ana', ['rol_id' => $this->rol, 'tienda_default_id' => 1]);
        RangoDeUsuarios::olvidar();
    }

    private function persona(string $nombre, array $mas): Usuario
    {
        return Usuario::find(DB::table('usuarios')->insertGetId($mas + [
            'nombre' => $nombre, 'email' => strtolower($nombre) . '@x.co', 'password' => Hash::make('la-buena'),
        ]));
    }

    /** Una sesión abierta hace días, como la de un celular olvidado. */
    private function sesion(string $nombre = 'Chrome en celular Android', int $horas = 48): string
    {
        $t = $this->jefe->createToken($nombre);
        DB::table('personal_access_tokens')->where('id', $t->accessToken->id)->update(['created_at' => now()->subHours($horas), 'last_used_at' => now()]);

        return $t->plainTextToken;
    }

    private function llamar(string $token, string $metodo, string $ruta, array $datos = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->json($metodo, '/api' . $ruta, $datos, ['Authorization' => "Bearer {$token}"]);
    }

    private function confirmar(string $token, string $clave = 'la-buena')
    {
        return $this->llamar($token, 'POST', '/auth/confirmar-clave', ['password' => $clave]);
    }

    public function test_cambiar_el_correo_de_alguien_la_pide_y_no_guarda_nada_antes(): void
    {
        $s = $this->sesion();
        $cambio = ['nombre' => 'Ana María', 'email' => 'ladron@x.co'];

        $this->llamar($s, 'PUT', "/usuarios/{$this->ana->id}", $cambio)->assertStatus(409)->assertJsonPath('pide_clave', true);
        $this->assertSame(['Ana', 'ana@x.co'], [$this->ana->fresh()->nombre, $this->ana->fresh()->email]);

        $this->confirmar($s, 'mala')->assertStatus(422);
        $this->llamar($s, 'PUT', "/usuarios/{$this->ana->id}", $cambio)->assertStatus(409);

        $this->confirmar($s)->assertOk();
        $this->llamar($s, 'PUT', "/usuarios/{$this->ana->id}", $cambio)->assertOk();
        $this->assertSame('ladron@x.co', $this->ana->fresh()->email);
    }

    public function test_los_demas_datos_de_la_ficha_no_la_piden(): void
    {
        // La ficha manda también lo que no cambió.
        $this->llamar($this->sesion(), 'PUT', "/usuarios/{$this->ana->id}",
            ['nombre' => 'Ana María', 'email' => 'ANA@x.co', 'rol_id' => $this->rol, 'acceso_nomina' => false])->assertOk();
    }

    public function test_permisos_contrasena_y_cuenta_nueva(): void
    {
        $s = $this->sesion();
        $this->llamar($s, 'PUT', "/usuarios/{$this->ana->id}", ['acceso_nomina' => true])->assertStatus(409);
        $this->llamar($s, 'POST', "/usuarios/{$this->ana->id}/reset-password", ['password' => 'otra-clave'])->assertStatus(409);
        $nueva = ['nombre' => 'Cómplice', 'email' => 'c@x.co', 'password' => 'otra-clave', 'password_confirmation' => 'otra-clave',
            'rol_id' => $this->rol, 'tienda_default_id' => 1, 'periodicidad' => 'quincenal'];
        $this->llamar($s, 'POST', '/usuarios', $nueva)->assertStatus(409);
        $this->assertSame(2, DB::table('usuarios')->count());
        $this->llamar($s, 'POST', '/roles', ['nombre' => 'Gerente', 'arquetipo' => 'supervisor'])->assertStatus(409);
    }

    public function test_vale_quince_minutos_y_solo_en_esa_sesion(): void
    {
        $s = $this->sesion();
        $otra = $this->sesion();
        $this->confirmar($s)->assertOk();
        $pide = fn (string $t) => $this->llamar($t, 'DELETE', '/roles/9999')->status() === 409;

        $this->assertFalse($pide($s));
        $this->assertTrue($pide($otra));
        $this->travel(16)->minutes();
        $this->assertTrue($pide($s));
    }

    public function test_recien_entrado_no_la_pide_pero_la_que_abrio_otra_cuenta_si(): void
    {
        $this->llamar($this->sesion(horas: 0), 'DELETE', '/roles/9999')->assertStatus(404);
        $this->llamar($this->sesion('Chrome · desde la cuenta de Ana', 0), 'DELETE', '/roles/9999')->assertStatus(409);
    }

    public function test_con_contrasena_nueva_lo_confirmado_antes_no_vale(): void
    {
        $s = $this->sesion();
        $this->confirmar($s)->assertOk();
        DB::table('usuarios')->where('id', $this->jefe->id)->update(['password' => Hash::make('otra')]);
        $this->llamar($s, 'DELETE', '/roles/9999')->assertStatus(409);
    }

    public function test_adivinarla_se_frena(): void
    {
        $s = $this->sesion();
        foreach (range(1, 5) as $_) $this->confirmar($s, 'mala')->assertStatus(422);
        $this->confirmar($s)->assertStatus(429);
        // Es la misma cuenta de fallos de Configuración → Seguridad.
        $this->llamar($s, 'PATCH', '/auth/mi-cuenta', ['password_actual' => 'la-buena', 'email' => 'n@x.co'])->assertStatus(429);
    }

    public function test_todo_lo_que_saca_plata_por_nomina_la_pide(): void
    {
        $con = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => in_array('clave', $r->gatherMiddleware(), true))
            ->map(fn ($r) => $r->methods()[0] . ' ' . $r->uri())->values()->all();
        foreach (['pagos', 'pagos/lote', 'prestaciones/pagar', 'prestaciones/vacaciones', 'liquidaciones', 'adelantos', 'prestamos'] as $r) {
            $this->assertContains("POST api/nomina/{$r}", $con);
        }

        DB::table('usuarios')->where('id', $this->jefe->id)->update(['acceso_nomina' => true]);
        $s = $this->sesion();
        $this->llamar($s, 'POST', '/nomina/pagos/lote', ['pagos' => []])->assertStatus(409);
        $this->confirmar($s)->assertOk();
        $this->llamar($s, 'POST', '/nomina/pagos/lote', ['pagos' => []])->assertStatus(422);
    }
}
