<?php

namespace Tests\Feature;

use App\Models\PersonalAccessToken;
use App\Models\Usuario;
use App\Support\FrenoDeEntrada;
use App\Support\PaseDeAparato;
use App\Support\SesionesAbiertas;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * La entrada y las sesiones (auditoría de seguridad, S6 y S7): freno por
 * cuenta, Mis sesiones y cierre por falta de uso.
 */
class EntradaYSesionesTest extends TestCase
{
    private const CHROME_ANDROID = 'Mozilla/5.0 (Linux; Android 14; SM-A155M) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('roles', function (Blueprint $t) {
            $t->id(); $t->string('clave'); $t->string('nombre'); $t->string('arquetipo');
            $t->boolean('activo')->default(true); $t->integer('orden')->default(0); $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('ciudad')->nullable(); $t->boolean('activa')->default(true); $t->timestamps();
        });
        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('google_id')->nullable(); $t->string('rol')->default('vendedor'); $t->unsignedBigInteger('rol_id')->nullable();
            $t->unsignedBigInteger('tienda_default_id')->nullable();
            $t->boolean('activo')->default(true); $t->boolean('no_usa_programa')->default(false);
            $t->boolean('acceso_nomina')->default(false);
            $t->timestamp('created_at')->nullable();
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
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id(); $t->morphs('tokenable'); $t->text('name'); $t->string('token', 64)->unique();
            $t->text('abilities')->nullable(); $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable(); $t->timestamps();
        });
        Schema::create('push_subscriptions', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id'); $t->string('endpoint', 500); $t->text('p256dh'); $t->text('auth_token'); $t->timestamps();
        });
        (require database_path('migrations/2026_12_31_000002_sesion_en_push_subscriptions.php'))->up();
        Schema::create('tipos_proceso', function (Blueprint $t) { $t->id(); $t->string('clave')->nullable(); $t->string('linea')->nullable(); });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tipo_proceso_id'); $t->unsignedBigInteger('usuario_id'); $t->string('linea')->nullable();
        });
    }

    private function persona(string $nombre, array $mas = []): Usuario
    {
        $id = DB::table('usuarios')->insertGetId($mas + [
            'nombre' => $nombre, 'email' => strtolower($nombre) . '@x.co', 'password' => Hash::make('la-buena'),
        ]);

        return Usuario::find($id);
    }

    private function entrar(string $correo, string $clave, ?string $pase = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['X-Aparato' => (string) $pase, 'User-Agent' => self::CHROME_ANDROID])
            ->postJson('/api/auth/login', ['email' => $correo, 'password' => $clave]);
    }

    private function con(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer ' . $token);
    }

    private function avisos(int $usuarioId): int
    {
        return DB::table('notificaciones')->where('usuario_id', $usuarioId)->where('tipo', 'intentos_de_entrada')->count();
    }

    // ── Freno por cuenta ────────────────────────────────────────────────────

    public function test_a_los_cinco_fallos_hay_que_esperar_aunque_acierte(): void
    {
        $ana = $this->persona('Ana');

        foreach (range(1, 2) as $_) {
            $this->entrar('ana@x.co', 'mala')->assertStatus(422)->assertJsonPath('errors.email.0', 'Las credenciales no son correctas.');
        }
        $this->entrar('ana@x.co', 'mala')->assertJsonPath('errors.email.0', 'Las credenciales no son correctas. Te quedan 2 intentos antes de tener que esperar.');
        $this->entrar('ana@x.co', 'mala')->assertStatus(422);
        $this->assertSame(0, $this->avisos($ana->id));
        $this->entrar('ana@x.co', 'mala')->assertJsonPath('errors.email.0', 'Las credenciales no son correctas. Para volver a intentar espera 1 minuto.');

        // Ni con la buena: si no, el que adivina seguiría probando.
        $this->entrar('ana@x.co', 'la-buena')->assertStatus(429)->assertHeader('Retry-After');
        $this->assertSame(1, $this->avisos($ana->id));

        $this->travel(61)->seconds();
        $this->entrar('ana@x.co', 'la-buena')->assertOk();
        // Al acertar se olvida lo que llevaba.
        $this->entrar('ana@x.co', 'mala')->assertStatus(422)->assertJsonPath('errors.email.0', 'Las credenciales no son correctas.');
    }

    public function test_la_espera_crece_y_no_se_estrena_con_mayusculas(): void
    {
        $this->persona('Ana');
        foreach (range(1, 5) as $_) $this->entrar('ana@x.co', 'mala')->assertStatus(422);

        $this->travel(61)->seconds();
        $this->entrar('ana@x.co', 'mala')->assertStatus(422);
        $this->assertGreaterThan(240, $this->entrar('ana@x.co', 'mala')->assertStatus(429)->json('espera'));

        $this->assertSame([0, 1, 5, 15, 30, 30], array_map([FrenoDeEntrada::class, 'minutosTras'], [4, 5, 6, 7, 8, 40]));
    }

    public function test_un_correo_que_no_existe_se_frena_igual_y_no_avisa_a_nadie(): void
    {
        foreach (range(1, 5) as $_) $this->entrar('Nadie@x.co', 'mala')->assertStatus(422);
        $this->entrar('nadie@x.co', 'mala')->assertStatus(429);
        $this->assertSame(0, DB::table('notificaciones')->count());
    }

    public function test_fallar_a_proposito_no_deja_por_fuera_al_aparato_conocido(): void
    {
        $this->persona('Ana');
        $beto = $this->persona('Beto');
        $pase = $this->entrar('ana@x.co', 'la-buena')->assertOk()->json('pase');

        foreach (range(1, 5) as $_) $this->entrar('ana@x.co', 'mala')->assertStatus(422);
        $this->entrar('ana@x.co', 'la-buena')->assertStatus(429);
        $this->entrar('ana@x.co', 'la-buena', $pase)->assertOk();

        // Con el pase tampoco se adivina sin límite, y el de otro no sirve.
        $this->entrar('ana@x.co', 'la-buena', PaseDeAparato::crear($beto))->assertStatus(429);
        foreach (range(1, 5) as $_) $this->entrar('ana@x.co', 'mala', $pase)->assertStatus(422);
        $this->entrar('ana@x.co', 'la-buena', $pase)->assertStatus(429);
    }

    public function test_un_pase_inventado_no_vale(): void
    {
        $ana  = $this->persona('Ana');
        $pase = PaseDeAparato::crear($ana);

        $this->assertSame($ana->id, PaseDeAparato::dueno($pase));
        $this->assertNull(PaseDeAparato::dueno('99' . $pase));
        $this->assertNull(PaseDeAparato::dueno(substr($pase, 0, -1) . (str_ends_with($pase, 'a') ? 'b' : 'a')));
        $this->assertNull(PaseDeAparato::dueno('x'));
    }

    public function test_con_contrasena_nueva_no_sigue_esperando(): void
    {
        $ana = $this->persona('Ana');
        foreach (range(1, 5) as $_) $this->entrar('ana@x.co', 'mala');
        DB::table('usuarios')->where('id', $ana->id)->update(['password' => Hash::make('otra-nueva')]);

        $this->entrar('ana@x.co', 'otra-nueva')->assertOk();
    }

    public function test_los_aparatos_nuevos_no_agotan_el_cupo_de_los_conocidos(): void
    {
        $ana  = $this->persona('Ana');
        $pase = PaseDeAparato::crear($ana);
        foreach (range(1, 30) as $i) $this->entrar("nadie{$i}@x.co", 'mala')->assertStatus(422);

        $this->entrar('ana@x.co', 'la-buena')->assertStatus(429);
        $this->entrar('ana@x.co', 'la-buena', $pase)->assertOk();
    }

    public function test_la_contrasena_actual_tampoco_se_adivina_desde_adentro(): void
    {
        $ana   = $this->persona('Ana');
        $token = $ana->createToken('x')->plainTextToken;
        $poner = fn ($clave) => $this->con($token)->patchJson('/api/auth/mi-cuenta', [
            'password_actual' => $clave, 'password_nuevo' => 'clave-nueva-1', 'password_nuevo_confirmation' => 'clave-nueva-1',
        ]);

        foreach (range(1, 5) as $_) $poner('mala')->assertStatus(422);
        $poner('la-buena')->assertStatus(429);
        $this->assertSame(1, $this->avisos($ana->id));
        $this->travel(61)->seconds();
        $poner('la-buena')->assertOk();
    }

    // ── Cierre por falta de uso ─────────────────────────────────────────────

    public function test_la_sesion_se_cierra_a_los_catorce_dias_sin_uso(): void
    {
        $token = $this->persona('Ana')->createToken('x')->plainTextToken;

        // Usándola, no se cierra.
        foreach (range(1, 3) as $_) {
            $this->travel(13)->days();
            $this->con($token)->getJson('/api/auth/me')->assertOk();
        }
        $this->travel(15)->days();
        $this->con($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_la_de_quien_mueve_plata_a_los_siete(): void
    {
        $jefe   = $this->persona('Jefe', ['rol' => 'supervisor'])->createToken('x')->plainTextToken;
        $nomina = $this->persona('Nora', ['acceso_nomina' => true])->createToken('x')->plainTextToken;
        $ana    = $this->persona('Ana')->createToken('x')->plainTextToken;

        $this->travel(8)->days();
        $this->con($jefe)->getJson('/api/auth/me')->assertUnauthorized();
        $this->con($nomina)->getJson('/api/auth/me')->assertUnauthorized();
        $this->con($ana)->getJson('/api/auth/me')->assertOk();
    }

    public function test_los_sesenta_dias_siguen_siendo_el_maximo(): void
    {
        $token = $this->persona('Ana')->createToken('x')->plainTextToken;
        foreach (range(1, 5) as $_) {
            $this->travel(11)->days();
            $this->con($token)->getJson('/api/auth/me')->assertOk();
        }
        $this->travel(6)->days();
        $this->con($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_la_limpieza_borra_solo_lo_que_ya_no_sirve(): void
    {
        $ana = $this->persona('Ana');
        $vieja = $ana->createToken('vieja')->accessToken;
        DB::table('push_subscriptions')->insert(['usuario_id' => $ana->id, 'endpoint' => 'e', 'p256dh' => 'p', 'auth_token' => 'a', 'sesion_id' => $vieja->id]);
        $this->travel(15)->days();
        $nueva = $ana->createToken('nueva')->accessToken;

        $this->artisan('sesiones:limpiar')->assertSuccessful();
        $this->assertSame([$nueva->id], PersonalAccessToken::pluck('id')->all());
        $this->assertSame(0, DB::table('push_subscriptions')->count());
    }

    // ── Perfiles alternos ───────────────────────────────────────────────────

    public function test_la_sesion_del_companero_no_se_vence_mientras_se_use_la_principal(): void
    {
        $ana  = $this->persona('Ana');
        $beto = $this->persona('Beto');
        $caro = $this->persona('Caro');
        foreach ([$beto, $caro] as $i => $u) {
            DB::table('perfiles_alternos')->insert(['usuario_id' => $ana->id, 'alterno_id' => $u->id, 'posicion' => $i,
                'autorizado_at' => $u->is($beto) ? now() : null]);
        }
        $deBeto = $beto->createToken('x');
        $deCaro = $caro->createToken('x');
        $token  = $ana->createToken('x')->plainTextToken;
        $poner  = fn () => $this->con($token)->postJson('/api/auth/perfiles-alternos/sesiones', [
            'tengo'    => [$beto->id, $caro->id],
            'abiertas' => [
                ['usuario_id' => $beto->id, 'sesion_id' => $deBeto->accessToken->id],
                ['usuario_id' => $caro->id, 'sesion_id' => $deCaro->accessToken->id],
            ],
        ])->assertOk();

        $this->travel(10)->days();
        $poner()->assertJsonPath('sesiones', [])->assertJsonPath('vencidas', []);

        // Beto autorizó: sigue. Caro no: se venció y hay que pedirle la clave.
        $this->travel(10)->days();
        $poner()->assertJsonPath('sesiones', [])->assertJsonPath('vencidas', [$caro->id]);
        $this->con($deBeto->plainTextToken)->getJson('/api/auth/me')->assertOk();
        $this->con($deCaro->plainTextToken)->getJson('/api/auth/me')->assertUnauthorized();

        // Y si la de Beto ya no está, se le abre otra con el nombre de quién la abrió.
        $deBeto->accessToken->delete();
        $r = $poner();
        $this->assertSame([$beto->id], array_column($r->json('sesiones'), 'id'));
        $this->assertStringContainsString('desde la cuenta de Ana', $beto->tokens()->value('name'));
    }

    // ── Mis sesiones ────────────────────────────────────────────────────────

    public function test_ve_solo_las_suyas_y_las_que_siguen_abiertas(): void
    {
        $ana = $this->persona('Ana');
        $this->persona('Beto')->createToken('de beto');
        $ana->createToken('vencida');
        $this->travel(15)->days();
        $ana->createToken('decasa-token');
        $token = $this->entrar('ana@x.co', 'la-buena')->assertOk()->json('token');

        $r = $this->con($token)->getJson('/api/auth/sesiones')->assertOk();
        $this->assertSame(['Chrome en celular Android', null], array_column($r->json('sesiones'), 'aparato'));
        $this->assertSame([true, false], array_column($r->json('sesiones'), 'actual'));
        $r->assertJsonPath('dias_sin_uso', 14)->assertJsonMissing(['token']);
    }

    public function test_cierra_una_suya_y_deja_de_avisarle_a_ese_aparato(): void
    {
        $ana  = $this->persona('Ana');
        $beto = $this->persona('Beto');
        $perdido = $ana->createToken('perdido');
        $deBeto  = $beto->createToken('de beto')->accessToken;
        $token   = $ana->createToken('este')->plainTextToken;

        // Los dos aparatos se anotan para recibir avisos, cada uno con su sesión.
        foreach ([[$perdido->plainTextToken, 'uno'], [$token, 'dos']] as [$t, $e]) {
            $this->con($t)->postJson('/api/push/subscribe', [
                'endpoint' => "https://fcm.googleapis.com/fcm/send/{$e}", 'p256dh' => 'p', 'auth_token' => 'a',
            ])->assertOk();
        }

        $this->con($token)->deleteJson("/api/auth/sesiones/{$deBeto->id}")->assertOk();
        $this->assertSame(1, $beto->tokens()->count(), 'la de otro no se toca');

        $this->con($token)->deleteJson("/api/auth/sesiones/{$perdido->accessToken->id}")->assertOk();
        $this->con($perdido->plainTextToken)->getJson('/api/auth/me')->assertUnauthorized();
        $this->assertSame(['https://fcm.googleapis.com/fcm/send/dos'], DB::table('push_subscriptions')->pluck('endpoint')->all());

        $esta = $ana->tokens()->value('id');
        $this->con($token)->deleteJson("/api/auth/sesiones/{$esta}")->assertStatus(422);
        $this->con($token)->getJson('/api/auth/me')->assertOk();
    }

    public function test_cerrar_las_demas_deja_solo_esta_y_nadie_la_vuelve_a_abrir_sola(): void
    {
        $ana  = $this->persona('Ana');
        $beto = $this->persona('Beto');
        DB::table('perfiles_alternos')->insert(['usuario_id' => $beto->id, 'alterno_id' => $ana->id, 'autorizado_at' => now()]);
        $ana->createToken('otro');
        $esta = $ana->createToken('este');
        foreach (['viejo' => null, 'este' => $esta->accessToken->id] as $e => $s) {
            DB::table('push_subscriptions')->insert(['usuario_id' => $ana->id, 'endpoint' => $e, 'p256dh' => 'p', 'auth_token' => 'a', 'sesion_id' => $s]);
        }

        $this->con($esta->plainTextToken)->getJson('/api/auth/sesiones')->assertJsonPath('cuentas.0.nombre', 'Beto');
        $this->con($esta->plainTextToken)->deleteJson('/api/auth/sesiones')->assertOk();

        $this->assertSame([$esta->accessToken->id], $ana->tokens()->pluck('id')->all());
        $this->assertSame(['este'], DB::table('push_subscriptions')->pluck('endpoint')->all());
        $this->con($beto->createToken('x')->plainTextToken)->postJson('/api/auth/perfiles-alternos/sesiones')
            ->assertOk()->assertJsonPath('sesiones', []);
    }

    public function test_quitar_el_permiso_a_una_cuenta(): void
    {
        $ana  = $this->persona('Ana');
        $beto = $this->persona('Beto');
        DB::table('perfiles_alternos')->insert([
            ['usuario_id' => $beto->id, 'alterno_id' => $ana->id, 'autorizado_at' => now()],
            ['usuario_id' => $ana->id, 'alterno_id' => $beto->id, 'autorizado_at' => now()],
        ]);

        $this->con($ana->createToken('x')->plainTextToken)->deleteJson("/api/auth/sesiones/cuentas/{$beto->id}")->assertOk();
        $this->assertNull(DB::table('perfiles_alternos')->where('alterno_id', $ana->id)->value('autorizado_at'));
        $this->assertNotNull(DB::table('perfiles_alternos')->where('alterno_id', $beto->id)->value('autorizado_at'), 'el que ella dio al revés no es suyo');
    }

    public function test_el_nombre_del_aparato(): void
    {
        $this->assertSame('Safari en iPhone', SesionesAbiertas::nombreDelAparato('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'));
        $this->assertSame('Edge en computador Windows', SesionesAbiertas::nombreDelAparato('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/143.0 Safari/537.36 Edg/143.0'));
        $this->assertSame('Navegador en un aparato sin identificar', SesionesAbiertas::nombreDelAparato(null));
    }
}
