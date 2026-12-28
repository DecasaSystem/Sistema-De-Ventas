<?php

namespace Tests\Feature;

use App\Jobs\EnviarRecuperarClave;
use App\Mail\InvitacionCuentaMail;
use App\Mail\RecuperarClaveMail;
use App\Models\Usuario;
use App\Services\RecuperarClave;
use App\Support\RangoDeUsuarios;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** "Olvidé mi contraseña" (usuario, 2026-12-28). */
class RecuperarClaveTest extends TestCase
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
        $id = DB::table('usuarios')->insertGetId($mas + ['nombre' => $nombre, 'email' => strtolower($nombre) . '@correo.test',
            'password' => Hash::make('la-de-antes'), 'rol' => 'vendedor', 'correo_confirmado_at' => now(), 'created_at' => now()]);

        return Usuario::findOrFail($id);
    }

    private function pedir(string $correo, array $cabeceras = [])
    {
        return $this->postJson('/api/auth/olvide-clave', ['email' => $correo], $cabeceras);
    }

    private function llaveDelCorreo(): string
    {
        $enlace = '';
        Mail::assertSent(RecuperarClaveMail::class, function ($m) use (&$enlace) { $enlace = $m->enlace; return true; });
        $this->assertStringStartsWith('https://app.prueba.test/nueva-clave#', $enlace);

        return explode('#', $enlace)[1];
    }

    private function cambiar(string $llave, string $clave = 'mi-clave-nueva', ?string $repetida = null)
    {
        return $this->postJson('/api/auth/nueva-clave', ['llave' => $llave, 'password' => $clave, 'password_confirmation' => $repetida ?? $clave]);
    }

    public function test_llega_el_enlace_cambia_la_contrasena_y_queda_adentro(): void
    {
        $this->ana->createToken('celular');
        $this->pedir('ana@correo.test')->assertOk();
        $llave = $this->llaveDelCorreo();
        Mail::assertSent(RecuperarClaveMail::class, fn ($m) => $m->hasTo('ana@correo.test'));

        $this->postJson('/api/auth/nueva-clave/ver', ['llave' => $llave])->assertOk()->assertExactJson(['nombre' => 'Ana', 'correo' => 'ana@correo.test']);
        // Lo mal escrito no gasta el enlace.
        $this->cambiar($llave, 'corta')->assertStatus(422);
        $this->cambiar($llave, 'mi-clave-nueva', 'otra-distinta')->assertStatus(422);

        $r = $this->cambiar($llave)->assertOk();
        $this->assertSame($this->ana->id, $r->json('id'));
        $this->assertNotEmpty($r->json('token'));
        $this->assertSame(1, DB::table('personal_access_tokens')->where('tokenable_id', $this->ana->id)->count(), 'la sesión vieja se cerró; queda la de ahora');
        $this->assertNotNull($this->ana->fresh()->correo_confirmado_at, 'el correo sigue confirmado');
        $this->assertSame(1, DB::table('notificaciones')->where(['usuario_id' => $this->ana->id, 'tipo' => 'cuenta_cambiada'])->count());

        $this->postJson('/api/auth/login', ['email' => 'ana@correo.test', 'password' => 'la-de-antes'])->assertStatus(422);
        $this->postJson('/api/auth/login', ['email' => 'ana@correo.test', 'password' => 'mi-clave-nueva'])->assertOk();

        // Sirve una sola vez.
        $this->cambiar($llave, 'otra-clave-mas')->assertStatus(410);
        $this->postJson('/api/auth/nueva-clave/ver', ['llave' => $llave])->assertStatus(410);
    }

    public function test_el_enlace_vence_y_no_se_puede_inventar_ni_pasar_a_otra_cuenta(): void
    {
        $llave = RecuperarClave::llave($this->ana);
        [$id, $hasta, $firma] = explode('.', $llave);
        foreach ([
            "{$this->jefe->id}.{$hasta}.{$firma}", "{$id}." . ((int) $hasta + 999) . ".{$firma}", "{$id}.{$hasta}." . str_repeat('0', 64),
            "{$llave}\n", "{$llave}x", 'x', "{$id}.{$hasta}.",
        ] as $mala) {
            $this->assertNull(RecuperarClave::deQuien($mala), $mala);
        }
        $this->assertNotNull(RecuperarClave::deQuien($llave));

        $this->travel(RecuperarClave::MINUTOS + 1)->minutes();
        $this->cambiar($llave)->assertStatus(410);
    }

    public function test_deja_de_servir_si_cambia_la_contrasena_o_el_correo_o_se_apaga_la_cuenta(): void
    {
        foreach ([['password' => Hash::make('otra')], ['email' => 'ana.otra@correo.test'], ['activo' => false], ['no_usa_programa' => true]] as $cambio) {
            $u = $this->persona('P' . uniqid());
            $llave = RecuperarClave::llave($u);
            $this->assertNotNull(RecuperarClave::deQuien($llave));
            DB::table('usuarios')->where('id', $u->id)->update($cambio);
            $this->assertNull(RecuperarClave::deQuien($llave), json_encode(array_keys($cambio)));
        }
    }

    /** La respuesta no puede decir qué correos tienen cuenta, y la búsqueda va en la cola. */
    public function test_contesta_lo_mismo_haya_o_no_cuenta(): void
    {
        Queue::fake();
        $this->assertSame($this->pedir('ana@correo.test')->assertOk()->json(), $this->pedir('nadie@correo.test')->assertOk()->json());
        Queue::assertPushed(EnviarRecuperarClave::class, 2);
        $this->pedir('esto no es')->assertStatus(422);
    }

    public function test_no_se_manda_a_quien_no_puede_entrar(): void
    {
        $this->persona('Apagado', ['activo' => false]);
        $this->persona('Taller', ['no_usa_programa' => true]);
        foreach (['apagado@correo.test', 'taller@correo.test', 'nadie@correo.test'] as $c) $this->pedir($c)->assertOk();
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('notificaciones')->count());
    }

    /** Un correo inventado puede ser de un extraño: no se le manda, y se entera quien la puede ayudar. */
    public function test_a_un_correo_sin_confirmar_no_se_le_manda_y_avisa_al_super_admin(): void
    {
        $sofia = $this->persona('Sofia', ['correo_confirmado_at' => null]);
        $this->pedir('sofia@correo.test')->assertOk();
        $this->pedir('sofia@correo.test')->assertOk();
        Mail::assertNothingSent();

        $avisos = DB::table('notificaciones')->get();
        $this->assertCount(1, $avisos, 'uno, aunque insista');
        $this->assertSame([$this->jefe->id, 'olvido_clave_equipo'], [(int) $avisos[0]->usuario_id, $avisos[0]->tipo]);
        $this->assertSame($sofia->id, json_decode($avisos[0]->datos, true)['usuario_id']);
    }

    /** Con el Origin de otro sitio, el enlace mandaría a la persona (y su llave) allá. */
    public function test_el_enlace_no_sale_de_lo_que_diga_la_peticion(): void
    {
        $malo = ['Origin' => 'https://malo.test', 'Referer' => 'https://malo.test/x', 'X-Forwarded-Host' => 'malo.test'];
        $this->pedir('ana@correo.test', $malo)->assertOk();
        $this->llaveDelCorreo();

        config(['app.frontend_url' => null]);
        $this->pedir('jefe@correo.test', $malo)->assertOk();
        Mail::assertSent(RecuperarClaveMail::class, fn ($m) => $m->hasTo('jefe@correo.test') && ! str_contains($m->enlace, 'malo.test'));
    }

    public function test_no_le_llenan_el_buzon(): void
    {
        for ($i = 0; $i < EnviarRecuperarClave::POR_HORA + 3; $i++) $this->pedir('ana@correo.test')->assertOk();
        Mail::assertSent(RecuperarClaveMail::class, EnviarRecuperarClave::POR_HORA);
    }

    /** Abrir el correo no reemplaza la app de códigos. */
    public function test_a_quien_tiene_el_codigo_se_le_sigue_pidiendo(): void
    {
        DB::table('usuarios')->where('id', $this->jefe->id)->update(['dos_pasos_secreto' => encrypt('GEZDGNBVGY3TQOJQ', false), 'dos_pasos_desde' => now()]);
        $r = $this->cambiar(RecuperarClave::llave($this->jefe->fresh()))->assertStatus(409)->assertJson(['segundo_paso' => true]);
        $this->assertNull($r->json('token'));
        $this->assertTrue(Hash::check('mi-clave-nueva', $this->jefe->fresh()->password));
    }

    public function test_los_correos_se_arman_y_no_dejan_meter_html(): void
    {
        foreach ([new RecuperarClaveMail('Ana <b>x</b>', 'https://app.prueba.test/nueva-clave#1.2.3'),
                  new InvitacionCuentaMail('Ana <b>x</b>', 'Jefe', 'https://app.prueba.test/invitacion/abc')] as $correo) {
            $html = $correo->render();
            $this->assertStringContainsString('Ana &lt;b&gt;x&lt;/b&gt;', $html);
            $this->assertStringContainsString('href="' . $correo->enlace . '"', $html);
            $this->assertStringContainsString('src="https://app.prueba.test/logo_192x192.png"', $html);
        }
    }
}
