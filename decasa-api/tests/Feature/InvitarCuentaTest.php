<?php

namespace Tests\Feature;

use App\Mail\InvitacionCuentaMail;
use App\Models\Usuario;
use App\Services\InvitarCuenta;
use App\Support\RangoDeUsuarios;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Pasar a alguien a su correo de verdad sin perder nada, o crearlo ya con él (usuario, 2026-12-26). */
class InvitarCuentaTest extends TestCase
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
        Schema::create('perfiles_alternos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('alterno_id');
            $t->unsignedTinyInteger('posicion')->default(0); $t->timestamp('autorizado_at')->nullable(); $t->timestamps();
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

        $this->sup = DB::table('roles')->insertGetId(['clave' => 'supervisor', 'nombre' => 'Supervisor', 'arquetipo' => 'supervisor']);
        $this->ven = DB::table('roles')->insertGetId(['clave' => 'vendedor', 'nombre' => 'Vendedor', 'arquetipo' => 'vendedor']);
        DB::table('tiendas')->insert(['nombre' => 'Norte']);
        $this->jefe = $this->persona('Jefe', ['rol' => 'supervisor', 'rol_id' => $this->sup, 'es_super_admin' => true]);
        $this->ana  = $this->persona('Ana', ['rol_id' => $this->ven, 'tienda_default_id' => 1]);
        RangoDeUsuarios::olvidar();
        config(['services.google.client_id' => 'mi-app', 'app.frontend_url' => 'https://app.prueba.test']);
        Mail::fake();
    }

    private function persona(string $nombre, array $mas = []): Usuario
    {
        $id = DB::table('usuarios')->insertGetId($mas + ['nombre' => $nombre, 'email' => strtolower($nombre) . '@inventado.test',
            'password' => Hash::make('puesta-por-otro'), 'rol' => 'vendedor', 'created_at' => now()]);

        return Usuario::findOrFail($id);
    }

    /** Invita y devuelve la llave que iba en el correo. */
    private function invitar(Usuario $a, string $correo, ?Usuario $quien = null): string
    {
        $this->actingAs($quien ?? $this->jefe, 'sanctum')->postJson("/api/usuarios/{$a->id}/invitacion", ['correo' => $correo])->assertOk();
        $this->app['auth']->forgetGuards();

        return $this->llaveDelCorreo($correo);
    }

    private function llaveDelCorreo(string $correo): string
    {
        $enlace = null;
        Mail::assertSent(InvitacionCuentaMail::class, function ($m) use ($correo, &$enlace) {
            if ($m->hasTo($correo)) $enlace = $m->enlace;

            return true;
        });
        $this->assertStringStartsWith('https://app.prueba.test/invitacion/', (string) $enlace);

        return basename($enlace);
    }

    private function google(string $correo, string $sub = 'g-1'): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['aud' => 'mi-app', 'email' => $correo, 'sub' => $sub, 'email_verified' => 'true'])]);
    }

    public function test_con_google_queda_la_misma_persona_con_su_correo_real(): void
    {
        $vieja = $this->ana->createToken('celular')->accessToken->id;
        $llave = $this->invitar($this->ana, 'ana.real@gmail.com');

        // Hasta que acepte sigue entrando con lo de antes, y el enlace dice a quién y a qué correo.
        $this->postJson('/api/auth/login', ['email' => 'ana@inventado.test', 'password' => 'puesta-por-otro'])->assertOk();
        $this->getJson("/api/auth/invitaciones/{$llave}")->assertOk()
            ->assertJson(['nombre' => 'Ana', 'correo' => 'ana.real@gmail.com', 'google' => true, 'crea_clave' => false]);

        $this->google('anareal@gmail.com'); // la misma, como la escribe Google
        $r = $this->postJson("/api/auth/invitaciones/{$llave}", ['credential' => 'x'])->assertOk();
        $this->assertSame($this->ana->id, $r->json('id'));
        $this->assertNotEmpty($r->json('token'));

        $ana = $this->ana->fresh();
        $this->assertSame(['anareal@gmail.com', 'g-1', 1], [$ana->email, $ana->google_id, (int) $ana->tienda_default_id]);
        $this->assertNotNull($ana->correo_confirmado_at);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $vieja]);
        $this->assertDatabaseHas('notificaciones', ['usuario_id' => $this->jefe->id, 'titulo' => 'Ana aceptó la invitación']);

        // Ni el correo inventado, ni la contraseña que le puso otro, ni el enlace otra vez.
        $this->postJson('/api/auth/login', ['email' => 'ana@inventado.test', 'password' => 'puesta-por-otro'])->assertStatus(422);
        $this->postJson('/api/auth/login', ['email' => 'anareal@gmail.com', 'password' => 'puesta-por-otro'])->assertStatus(422);
        $this->postJson("/api/auth/invitaciones/{$llave}", ['credential' => 'x'])->assertStatus(410);
        $this->postJson('/api/auth/google', ['credential' => 'x'])->assertOk();
    }

    public function test_sin_google_crea_su_propia_contrasena(): void
    {
        $llave = $this->invitar($this->ana, 'ana@correo.com');
        $this->postJson("/api/auth/invitaciones/{$llave}", [])->assertStatus(422);
        $this->postJson("/api/auth/invitaciones/{$llave}", ['password' => 'corta', 'password_confirmation' => 'corta'])->assertStatus(422);
        $this->postJson("/api/auth/invitaciones/{$llave}", ['password' => 'la-mia-propia', 'password_confirmation' => 'la-mia-propia'])->assertOk();
        $this->postJson('/api/auth/login', ['email' => 'ana@correo.com', 'password' => 'la-mia-propia'])->assertOk();
    }

    /** La hace para WhatsApp y devuelve la llave del enlace. */
    private function porWhatsapp(string $correo): string
    {
        $r = $this->actingAs($this->jefe, 'sanctum')->postJson("/api/usuarios/{$this->ana->id}/invitacion", ['correo' => $correo, 'por' => 'whatsapp'])
            ->assertOk()->assertJson(['invitacion' => ['correo' => $correo]]);
        $this->app['auth']->forgetGuards();
        $this->assertStringStartsWith('https://app.prueba.test/invitacion/', $r->json('enlace'));

        return basename($r->json('enlace'));
    }

    public function test_por_whatsapp_no_manda_correo_y_con_google_queda_confirmado(): void
    {
        $llave = $this->porWhatsapp('ana.real@gmail.com');
        Mail::assertNothingSent();
        $this->assertDatabaseMissing('invitaciones_cuenta', ['huella' => $llave]);
        // Tampoco queda en el log, y la de antes muere al hacer otra.
        $this->assertSame('api/auth/invitaciones/…', \App\Support\RutaParaElLog::limpia("api/auth/invitaciones/{$llave}"));
        $otra = $this->porWhatsapp('ana.real@gmail.com');
        $this->getJson("/api/auth/invitaciones/{$llave}")->assertStatus(410);

        // Quien no es de ese correo no entra con su Google aunque tenga el enlace.
        $this->google('intruso@gmail.com');
        $this->postJson("/api/auth/invitaciones/{$otra}", ['credential' => 'x'])->assertStatus(422);
        $this->google('ana.real@gmail.com');
        $this->postJson("/api/auth/invitaciones/{$otra}", ['credential' => 'x'])->assertOk()->assertJson(['id' => $this->ana->id]);
        $this->assertNotNull($this->ana->fresh()->correo_confirmado_at);
    }

    public function test_por_whatsapp_con_contrasena_el_correo_queda_sin_confirmar(): void
    {
        $llave = $this->porWhatsapp('ana@correo.com');
        $this->postJson("/api/auth/invitaciones/{$llave}", ['password' => 'la-mia-propia', 'password_confirmation' => 'la-mia-propia'])->assertOk();
        $this->postJson('/api/auth/login', ['email' => 'ana@correo.com', 'password' => 'la-mia-propia'])->assertOk();
        $this->assertNull($this->ana->fresh()->correo_confirmado_at);
        // Por correo sí: abrirla prueba que el buzón es suyo.
        $llave = $this->invitar($this->ana->fresh(), 'ana.dos@correo.com');
        $this->postJson("/api/auth/invitaciones/{$llave}", ['password' => 'la-mia-propia', 'password_confirmation' => 'la-mia-propia'])->assertOk();
        $this->assertNotNull($this->ana->fresh()->correo_confirmado_at);
    }

    public function test_con_otra_cuenta_de_google_no_entra(): void
    {
        $llave = $this->invitar($this->ana, 'ana.real@gmail.com');
        $this->google('intruso@gmail.com');
        $this->postJson("/api/auth/invitaciones/{$llave}", ['credential' => 'x'])->assertStatus(422)->assertJsonFragment(['errors' => ['credential' => [
            'Escogiste intruso@gmail.com, pero la invitación es para ana.real@gmail.com. Escoge esa cuenta, o pide que te inviten con la otra.']]]);
        $this->assertSame('ana@inventado.test', $this->ana->fresh()->email);
        // Y la invitación sigue sirviendo.
        $this->google('ana.real@gmail.com');
        $this->postJson("/api/auth/invitaciones/{$llave}", ['credential' => 'x'])->assertOk();
    }

    public function test_quien_mueve_plata_crea_ademas_su_contrasena(): void
    {
        DB::table('usuarios')->where('id', $this->ana->id)->update(['acceso_nomina' => true]);
        $llave = $this->invitar($this->ana, 'ana.real@gmail.com');
        $this->getJson("/api/auth/invitaciones/{$llave}")->assertJson(['crea_clave' => true]);
        $this->google('ana.real@gmail.com');
        $this->postJson("/api/auth/invitaciones/{$llave}", ['credential' => 'x'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson("/api/auth/invitaciones/{$llave}", ['credential' => 'x', 'password' => 'la-mia-propia', 'password_confirmation' => 'la-mia-propia'])->assertOk();
        $this->assertTrue(Hash::check('la-mia-propia', $this->ana->fresh()->password));
        $this->assertSame('g-1', $this->ana->fresh()->google_id);
    }

    public function test_solo_sirve_la_ultima_y_deja_de_servir_si_cambia_algo(): void
    {
        $una = $this->invitar($this->ana, 'uno@correo.com');
        $dos = $this->invitar($this->ana, 'dos@correo.com');
        $this->getJson("/api/auth/invitaciones/{$una}")->assertStatus(410);
        $this->getJson("/api/auth/invitaciones/{$dos}")->assertOk();

        $this->travel(8)->days();
        $this->getJson("/api/auth/invitaciones/{$dos}")->assertStatus(410);
        $this->travelBack();

        DB::table('usuarios')->where('id', $this->ana->id)->update(['activo' => false]);
        $this->getJson("/api/auth/invitaciones/{$dos}")->assertStatus(410);
        DB::table('usuarios')->where('id', $this->ana->id)->update(['activo' => true]);

        // Le cambiaron la contraseña por otro lado, o se anuló a mano.
        $this->ana->fresh()->cortarAccesos();
        $this->getJson("/api/auth/invitaciones/{$dos}")->assertStatus(410);
        $tres = $this->invitar($this->ana, 'tres@correo.com');
        $this->actingAs($this->jefe, 'sanctum')->deleteJson("/api/usuarios/{$this->ana->id}/invitacion")->assertOk()->assertJson(['invitacion' => null]);
        $this->getJson("/api/auth/invitaciones/{$tres}")->assertStatus(410);
        $this->getJson('/api/auth/invitaciones/inventada')->assertStatus(410);
    }

    public function test_no_se_queda_con_el_correo_de_otro(): void
    {
        $this->actingAs($this->jefe, 'sanctum')->postJson("/api/usuarios/{$this->ana->id}/invitacion", ['correo' => 'jefe@inventado.test'])->assertStatus(422);
        $llave = $this->invitar($this->ana, 'nuevo@correo.com');
        $this->persona('Luz', ['email' => 'nuevo@correo.com']); // lo tomó otra mientras tanto
        $this->postJson("/api/auth/invitaciones/{$llave}", ['password' => 'la-mia-propia', 'password_confirmation' => 'la-mia-propia'])->assertStatus(422);
        $this->assertSame('ana@inventado.test', $this->ana->fresh()->email);
    }

    public function test_invitar_lleva_los_rangos_y_la_contrasena_de_quien_invita(): void
    {
        $sup = $this->persona('Sup', ['rol' => 'supervisor', 'rol_id' => $this->sup]);
        $this->actingAs($sup, 'sanctum')->postJson("/api/usuarios/{$this->jefe->id}/invitacion", ['correo' => 'mio@correo.com'])->assertStatus(403);
        $this->actingAs($this->ana, 'sanctum')->postJson("/api/usuarios/{$sup->id}/invitacion", ['correo' => 'mio@correo.com'])->assertStatus(403);
        Mail::assertNothingSent();

        $this->app['auth']->forgetGuards();
        $t = $this->jefe->createToken('x');
        $t->accessToken->forceFill(['created_at' => now()->subHour()])->save();
        $this->withToken($t->plainTextToken)->postJson("/api/usuarios/{$this->ana->id}/invitacion", ['correo' => 'a@correo.com'])
            ->assertStatus(409)->assertJson(['pide_clave' => true]);
    }

    public function test_a_la_persona_le_avisan_y_la_ficha_lo_muestra(): void
    {
        $this->invitar($this->ana, 'ana@correo.com');
        $this->assertDatabaseHas('notificaciones', ['usuario_id' => $this->ana->id, 'titulo' => 'Te invitaron a entrar con tu correo', 'urgente' => true]);
        $e = InvitarCuenta::estado($this->ana->fresh());
        $this->assertSame([false, 'ana@correo.com', false], [$e['correo_confirmado'], $e['invitacion']['correo'], $e['invitacion']['vencida']]);
    }

    public function test_si_el_correo_no_sale_la_invitacion_no_queda(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('caído'));
        $this->actingAs($this->jefe, 'sanctum')->postJson("/api/usuarios/{$this->ana->id}/invitacion", ['correo' => 'ana@correo.com'])->assertStatus(502);
        $this->assertDatabaseCount('invitaciones_cuenta', 0);
    }

    public function test_uno_nuevo_se_crea_sin_contrasena_y_la_pone_al_aceptar(): void
    {
        $r = $this->actingAs($this->jefe, 'sanctum')->postJson('/api/usuarios', [
            'nombre' => 'Nuevo', 'email' => 'nuevo@correo.com', 'invitar' => true, 'rol_id' => $this->ven, 'tienda_default_id' => 1,
        ])->assertCreated()->assertJson(['correo_confirmado' => false, 'invitacion' => ['correo' => 'nuevo@correo.com']]);
        // Sin invitar, la contraseña sigue siendo obligatoria.
        $this->postJson('/api/usuarios', ['nombre' => 'Otro', 'email' => 'otro@correo.com', 'rol_id' => $this->ven, 'tienda_default_id' => 1])->assertStatus(422);

        $this->app['auth']->forgetGuards();
        $llave = $this->llaveDelCorreo('nuevo@correo.com');
        $this->google('nuevo@correo.com', 'g-9');
        $this->postJson("/api/auth/invitaciones/{$llave}", ['credential' => 'x'])->assertOk()->assertJson(['id' => $r->json('id')]);
    }

    public function test_con_el_codigo_activado_se_lo_sigue_pidiendo(): void
    {
        DB::table('usuarios')->where('id', $this->ana->id)->update(['dos_pasos_desde' => now(), 'dos_pasos_secreto' => 'x']);
        $llave = $this->invitar($this->ana, 'ana@correo.com');
        $this->postJson("/api/auth/invitaciones/{$llave}", ['password' => 'la-mia-propia', 'password_confirmation' => 'la-mia-propia'])
            ->assertStatus(409)->assertJson(['segundo_paso' => true]);
    }

    public function test_la_llave_del_enlace_no_queda_en_el_log(): void
    {
        $llave = str_repeat('aB3', 16);
        $this->assertSame('/invitacion/…', \App\Support\RutaParaElLog::limpia("/invitacion/{$llave}"));
        $this->assertSame('api/auth/invitaciones/…', \App\Support\RutaParaElLog::limpia("api/auth/invitaciones/{$llave}"));
        $this->assertSame('api/ordenes/1234/historial', \App\Support\RutaParaElLog::limpia('api/ordenes/1234/historial'));
    }

    public function test_el_correo_se_arma_con_el_nombre_y_el_enlace(): void
    {
        $html = (new InvitacionCuentaMail('Ana', 'Jefe', 'https://app.prueba.test/invitacion/abc'))->render();
        $this->assertStringContainsString('Hola Ana', $html);
        $this->assertStringContainsString('https://app.prueba.test/invitacion/abc', $html);
    }
}
