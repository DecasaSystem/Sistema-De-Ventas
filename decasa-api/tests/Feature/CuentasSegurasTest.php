<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\Usuario;
use App\Support\RangoDeUsuarios;
use Database\Seeders\UsuariosSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Fase A del plan de seguridad (2026-12-24): nadie entra por la cuenta de otro.
 *
 * El caso real: un supervisor le ponía al super admin un correo suyo desde
 * Trabajadores y entraba con Google como él. El correo no se miraba como
 * permiso. Lo mismo con "no usa el programa", que lo dejaba por fuera.
 */
class CuentasSegurasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('roles', function (Blueprint $t) {
            $t->id(); $t->string('clave'); $t->string('nombre'); $t->string('arquetipo');
            $t->boolean('activo')->default(true); $t->integer('orden')->default(0); $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('ciudad')->nullable(); $t->boolean('activa')->default(true);
            $t->boolean('es_independientes')->default(false); $t->boolean('comisiones_compartidas')->default(false); $t->timestamps();
        });
        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('google_id')->nullable(); $t->string('cedula')->nullable();
            $t->string('rol')->default('vendedor'); $t->unsignedBigInteger('rol_id')->nullable();
            $t->unsignedBigInteger('tienda_default_id')->nullable();
            $t->boolean('activo')->default(true); $t->boolean('no_usa_programa')->default(false);
            foreach (['facturacion', 'independiente', 'acceso_costos', 'acceso_nomina', 'acceso_finanzas', 'acceso_compras'] as $c) {
                $t->boolean($c)->default(false);
            }
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo'); $t->string('titulo');
            $t->text('mensaje')->nullable(); $t->json('datos')->nullable(); $t->boolean('leida')->default(false);
            $t->boolean('urgente')->default(false); $t->timestamps();
        });
        Schema::create('perfiles_alternos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('alterno_id');
            $t->unsignedTinyInteger('posicion')->default(0); $t->timestamp('autorizado_at')->nullable(); $t->timestamps();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id(); $t->morphs('tokenable'); $t->string('name'); $t->string('token', 64)->unique();
            $t->text('abilities')->nullable(); $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable(); $t->timestamps();
        });
        Schema::create('tipos_proceso', function (Blueprint $t) { $t->id(); $t->string('clave')->nullable(); $t->string('linea')->nullable(); });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tipo_proceso_id'); $t->unsignedBigInteger('usuario_id'); $t->string('linea')->nullable();
        });

        (require database_path('migrations/2026_11_20_000002_modulos_de_venta_en_usuarios.php'))->up();
        (require database_path('migrations/2026_11_20_000003_super_admin_y_modulos_por_rol.php'))->up();

        Rol::create(['clave' => 'vendedor', 'nombre' => 'Vendedor', 'arquetipo' => 'vendedor']);
        Rol::create(['clave' => 'supervisor', 'nombre' => 'Supervisor', 'arquetipo' => 'supervisor']);
    }

    private function persona(string $nombre, string $rol, array $mas = []): Usuario
    {
        $u = Usuario::create($mas + [
            'nombre' => $nombre, 'email' => strtolower($nombre) . '@x.co', 'password' => Hash::make('clave-de-antes'),
            'rol_id' => Rol::where('clave', $rol)->value('id'),
        ]);
        \App\Support\ModulosDeVenta::aplicar($u);
        RangoDeUsuarios::olvidar();

        return $u->fresh();
    }

    private function entrarConGoogle(string $correo, string $sub)
    {
        config(['services.google.client_id' => 'cid']);
        Http::fake(['oauth2.googleapis.com/*' => Http::response([
            'aud' => 'cid', 'email' => $correo, 'email_verified' => 'true', 'sub' => $sub,
        ])]);
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/auth/google', ['credential' => 't']);
    }

    public function test_un_supervisor_no_le_cambia_el_correo_al_super_admin_ni_entra_como_el(): void
    {
        $jefe = $this->persona('Jefe', 'supervisor', ['es_super_admin' => true]);
        $ana  = $this->persona('Ana', 'supervisor');
        $luis = $this->persona('Luis', 'supervisor');

        $this->actingAs($ana)->putJson("/api/usuarios/{$jefe->id}", ['email' => 'otra@gmail.com'])
            ->assertForbidden()->assertJsonPath('message', 'A un super admin solo lo cambia otro super admin.');
        $this->actingAs($ana)->putJson("/api/usuarios/{$luis->id}", ['email' => 'otra@gmail.com'])->assertForbidden();

        $this->assertSame('jefe@x.co', $jefe->fresh()->email);
        $this->entrarConGoogle('otra@gmail.com', '999')->assertForbidden();
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    public function test_un_supervisor_no_deja_por_fuera_a_otro_con_no_usa_el_programa(): void
    {
        $jefe = $this->persona('Jefe', 'supervisor', ['es_super_admin' => true]);
        $ana  = $this->persona('Ana', 'supervisor');
        $luis = $this->persona('Luis', 'supervisor');
        $jefe->createToken('celular');

        $this->actingAs($ana)->putJson("/api/usuarios/{$jefe->id}", ['no_usa_programa' => true])->assertForbidden();
        $this->actingAs($ana)->putJson("/api/usuarios/{$luis->id}", ['no_usa_programa' => true])->assertForbidden();

        $this->assertSame('jefe@x.co', $jefe->fresh()->email);
        $this->assertSame(1, $jefe->tokens()->count());
    }

    public function test_un_super_admin_no_queda_sin_el_programa_mientras_tenga_la_marca(): void
    {
        $jefe = $this->persona('Jefe', 'supervisor', ['es_super_admin' => true]);
        $otra = $this->persona('Otra', 'supervisor', ['es_super_admin' => true]);

        $this->actingAs($jefe)->putJson("/api/usuarios/{$jefe->id}", ['no_usa_programa' => true])->assertStatus(422);
        $this->actingAs($jefe)->putJson("/api/usuarios/{$otra->id}", ['no_usa_programa' => true])->assertStatus(422);
        $this->assertFalse((bool) $otra->fresh()->no_usa_programa);

        // Quitándole la marca en el mismo guardado, sí.
        $this->actingAs($jefe)->putJson("/api/usuarios/{$otra->id}", ['no_usa_programa' => true, 'es_super_admin' => false])->assertOk();
        $this->assertTrue((bool) $otra->fresh()->no_usa_programa);
    }

    public function test_guardar_la_ficha_sin_tocar_la_cuenta_sigue_sirviendo(): void
    {
        $this->persona('Jefe', 'supervisor', ['es_super_admin' => true]);
        $ana  = $this->persona('Ana', 'supervisor');
        $luis = $this->persona('Luis', 'supervisor');
        $luis->createToken('celular');

        // La pantalla manda la ficha entera, con el correo de siempre.
        $this->actingAs($ana)->putJson("/api/usuarios/{$luis->id}", [
            'nombre' => 'Luis Alberto', 'email' => 'Luis@x.co', 'no_usa_programa' => false,
        ])->assertOk();

        $this->assertSame('Luis Alberto', $luis->fresh()->nombre);
        $this->assertSame(1, $luis->tokens()->count(), 'no cambió nada de su cuenta: sigue adentro');
        $this->assertSame(0, DB::table('notificaciones')->count());
    }

    public function test_al_cambiarle_el_correo_a_un_vendedor_se_cierra_todo_y_se_le_avisa(): void
    {
        $jefe  = $this->persona('Jefe', 'supervisor', ['es_super_admin' => true]);
        $ana   = $this->persona('Ana', 'supervisor');
        $pedro = $this->persona('Pedro', 'vendedor', ['google_id' => 'google-viejo']);
        $pedro->createToken('celular');
        DB::table('perfiles_alternos')->insert(['usuario_id' => $jefe->id, 'alterno_id' => $pedro->id, 'autorizado_at' => now()]);

        $this->actingAs($ana)->putJson("/api/usuarios/{$pedro->id}", ['email' => 'pedro.nuevo@x.co'])->assertOk();

        $this->assertSame(0, $pedro->tokens()->count());
        $this->assertNull($pedro->fresh()->google_id);
        $this->assertNull(DB::table('perfiles_alternos')->value('autorizado_at'));
        $aviso = DB::table('notificaciones')->where('usuario_id', $pedro->id)->first();
        $this->assertSame('cuenta_cambiada', $aviso->tipo);
        $this->assertSame('Ana te cambió el correo. Si no lo sabías, avísale al super admin.', $aviso->mensaje);

        // Con el correo nuevo entra con su cuenta de Google nueva.
        $this->entrarConGoogle('pedro.nuevo@x.co', 'google-nuevo')->assertOk();
        $this->assertSame('google-nuevo', $pedro->fresh()->google_id);
    }

    public function test_cambiarle_la_contrasena_desde_la_ficha_cierra_sus_sesiones(): void
    {
        $this->persona('Jefe', 'supervisor', ['es_super_admin' => true]);
        $ana   = $this->persona('Ana', 'supervisor');
        $pedro = $this->persona('Pedro', 'vendedor', ['google_id' => 'google-suyo']);
        $pedro->createToken('robado');

        $this->actingAs($ana)->putJson("/api/usuarios/{$pedro->id}", [
            'password' => 'clave-nueva-1', 'password_confirmation' => 'clave-nueva-1',
        ])->assertOk();

        $this->assertSame(0, $pedro->tokens()->count());
        $this->assertSame('google-suyo', $pedro->fresh()->google_id, 'el correo es el mismo: su Google sigue');
    }

    public function test_cambiar_mi_contrasena_deja_abierta_solo_esta_sesion(): void
    {
        $pedro = $this->persona('Pedro', 'vendedor');
        $pedro->createToken('otro celular');
        $este = $pedro->createToken('este');

        $this->withToken($este->plainTextToken)->patchJson('/api/auth/mi-cuenta', [
            'password_actual' => 'clave-de-antes', 'password_nuevo' => 'clave-nueva-1', 'password_nuevo_confirmation' => 'clave-nueva-1',
        ])->assertOk();

        $this->assertSame([$este->accessToken->id], $pedro->tokens()->pluck('id')->all());
    }

    public function test_el_seeder_no_corre_en_produccion_ni_pisa_una_cuenta(): void
    {
        DB::table('usuarios')->insert(['nombre' => 'Real', 'email' => 'admin@decasa.com', 'password' => 'la-suya', 'rol' => 'supervisor']);

        $this->app['env'] = 'production';
        (new UsuariosSeeder())->run();
        $this->assertSame(1, DB::table('usuarios')->count());

        $this->app['env'] = 'testing';
        (new UsuariosSeeder())->run();
        $this->assertSame(3, DB::table('usuarios')->count());
        $this->assertSame('la-suya', DB::table('usuarios')->where('email', 'admin@decasa.com')->value('password'));
    }

    /** El archivo se versiona: no puede volver a traer cuentas ni contraseñas. */
    public function test_el_repo_no_trae_contrasenas_de_usuarios(): void
    {
        $sql = file_get_contents(base_path('costos_seed.sql'));
        $this->assertStringNotContainsString('INSERT INTO `usuarios`', $sql);
        $this->assertDoesNotMatchRegularExpression('/\$2y\$\d\d\$/', $sql);

        $tablas = (new \ReflectionClass(\App\Console\Commands\ExportarCostos::class))->getDefaultProperties()['tablas'];
        $this->assertNotContains('usuarios', $tablas);
    }

    public function test_la_base_en_otro_equipo_va_cifrada_y_con_certificado_se_comprueba(): void
    {
        if (! extension_loaded('pdo_mysql')) $this->markTestSkipped('sin pdo_mysql');

        $antes = $_SERVER;
        $opciones = function (array $variables) use ($antes) {
            $_SERVER = $variables + array_diff_key($antes, array_flip(['MYSQL_ATTR_SSL_CA', 'DB_TLS', 'DB_URL', 'DB_HOST']));

            return (require config_path('database.php'))['connections']['mysql']['options'];
        };

        $pem = tempnam(sys_get_temp_dir(), 'ca');
        file_put_contents($pem, "-----BEGIN CERTIFICATE-----\nx\n-----END CERTIFICATE-----\n");
        $otro = tempnam(sys_get_temp_dir(), 'ca');
        $log  = ini_set('error_log', tempnam(sys_get_temp_dir(), 'log'));

        try {
            // Con el certificado: cifra y comprueba quién contesta.
            $con = $opciones(['DB_HOST' => 'mysql.example.com', 'MYSQL_ATTR_SSL_CA' => $pem]);
            $this->assertTrue($con[\PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]);
            $this->assertSame($pem, $con[\PDO::MYSQL_ATTR_SSL_CA]);
            // Las demás opciones no se pierden al juntarlas (llaves numéricas).
            $this->assertTrue($con[\PDO::ATTR_EMULATE_PREPARES]);
            $this->assertFalse($con[\PDO::MYSQL_ATTR_MULTI_STATEMENTS]);

            // Sin él: cifra igual. SSL_VERIFY en false, a secas, no cifraba. Y lo mismo si
            // el archivo no está o no es un certificado: antes tumbaba la API entera (2026-12-28).
            foreach ([['DB_HOST' => 'mysql.example.com'],
                      ['DB_HOST' => 'mysql.example.com', 'MYSQL_ATTR_SSL_CA' => '/no/existe.pem'],
                      ['DB_HOST' => 'mysql.example.com', 'MYSQL_ATTR_SSL_CA' => sys_get_temp_dir()],
                      ['DB_HOST' => 'mysql.example.com', 'MYSQL_ATTR_SSL_CA' => $otro],
                       ['DB_URL' => 'mysql://u:p@mysql.example.com:1234/x']] as $v) {
                $sin = $opciones($v);
                $this->assertSame('DEFAULT', $sin[\PDO::MYSQL_ATTR_SSL_CIPHER]);
                $this->assertFalse($sin[\PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]);
                $this->assertArrayNotHasKey(\PDO::MYSQL_ATTR_SSL_CA, $sin);
            }
            $this->assertSame(3, substr_count((string) file_get_contents(ini_get('error_log')), '[base-tls]'));

            // La salida de emergencia, y la base en el mismo equipo.
            $this->assertArrayNotHasKey(\PDO::MYSQL_ATTR_SSL_CIPHER, $opciones(['DB_HOST' => 'mysql.example.com', 'DB_TLS' => 'false']));
            $this->assertArrayNotHasKey(\PDO::MYSQL_ATTR_SSL_CIPHER, $opciones(['DB_HOST' => '127.0.0.1']));
            // La salida de emergencia sirve aunque el certificado siga puesto.
            $this->assertArrayNotHasKey(\PDO::MYSQL_ATTR_SSL_CA, $opciones(['DB_HOST' => 'mysql.example.com', 'DB_TLS' => 'false', 'MYSQL_ATTR_SSL_CA' => $pem]));
        } finally {
            $deAhora = ini_get('error_log');
            ini_set('error_log', (string) $log);
            array_map('unlink', [$pem, $otro, $deAhora]);
            $_SERVER = $antes;
        }
    }
}
