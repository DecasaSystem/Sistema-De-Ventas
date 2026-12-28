<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\SegundoPaso;
use App\Support\CodigoDeApp;
use App\Support\RangoDeUsuarios;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** El código de una app además de la contraseña (auditoría de seguridad, S7). */
class SegundoPasoTest extends TestCase
{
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
            $t->boolean('acceso_nomina')->default(false); $t->boolean('es_super_admin')->default(false);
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
            $t->id(); $t->unsignedBigInteger('usuario_id'); $t->string('endpoint', 500); $t->text('p256dh'); $t->text('auth_token');
            $t->unsignedBigInteger('sesion_id')->nullable(); $t->timestamps();
        });
        Schema::create('permisos_bitacora', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('actor_id')->nullable(); $t->unsignedBigInteger('usuario_id'); $t->json('cambios'); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tipos_proceso', function (Blueprint $t) { $t->id(); $t->string('clave')->nullable(); $t->string('linea')->nullable(); });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tipo_proceso_id'); $t->unsignedBigInteger('usuario_id'); $t->string('linea')->nullable();
        });
        (require database_path('migrations/2026_12_31_000003_segundo_paso_al_entrar.php'))->up();
        RangoDeUsuarios::olvidar();
        // A mitad de un turno de 30 s: que la prueba no caiga en el cambio.
        $this->travelTo('2027-01-04 15:00:10');
    }

    private function persona(string $nombre, array $mas = []): Usuario
    {
        return Usuario::find(DB::table('usuarios')->insertGetId($mas + [
            'nombre' => $nombre, 'email' => strtolower($nombre) . '@x.co', 'password' => Hash::make('la-buena'),
        ]));
    }

    private function llamar(string $metodo, string $ruta, array $datos = [], ?string $token = null, array $cabeceras = [])
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->json($metodo, '/api' . $ruta, $datos, $cabeceras + ($token ? ['Authorization' => "Bearer {$token}"] : []));
    }

    private function entrar(string $nombre, array $cabeceras = [])
    {
        return $this->llamar('POST', '/auth/login', ['email' => strtolower($nombre) . '@x.co', 'password' => 'la-buena'], null, $cabeceras);
    }

    private function codigo(string $secreto): string
    {
        return CodigoDeApp::en($secreto, intdiv(now()->timestamp, 30));
    }

    /** Entra y lo activa como en la app. @return array{0: string, 1: string, 2: string[]} [secreto, token, respaldos] */
    private function activar(string $nombre): array
    {
        $token = $this->entrar($nombre)->assertOk()->json('token');
        $prep  = $this->llamar('POST', '/auth/dos-pasos/preparar', [], $token)->assertOk()->json();
        $resp  = $this->llamar('POST', '/auth/dos-pasos/activar',
            ['preparacion' => $prep['preparacion'], 'codigo' => $this->codigo($prep['secreto'])], $token)->assertOk()->json();
        $this->travel(60)->seconds(); // el código de activar ya se gastó

        return [$prep['secreto'], $token, $resp['respaldos']];
    }

    public function test_los_codigos_son_los_de_la_norma(): void
    {
        // RFC 6238, apéndice B (SHA-1): secreto "12345678901234567890", últimos 6 números.
        $s = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037'] as $t => $c) {
            $this->assertSame($c, CodigoDeApp::en($s, intdiv($t, 30)));
            $this->assertSame(intdiv($t, 30), CodigoDeApp::turno($s, $c, $t));
        }
        $this->assertNull(CodigoDeApp::turno($s, '287082', 59 + 120));
    }

    public function test_sin_activarlo_nadie_cambia_como_entra(): void
    {
        $this->persona('Ana');
        $r = $this->entrar('Ana')->assertOk()->assertJsonPath('segundo_paso.obligatorio', false)->assertJsonPath('segundo_paso.vencido', false);
        $this->travel(30)->days();
        $token = $this->entrar('Ana')->json('token');
        $this->llamar('GET', '/auth/me', [], $token)->assertOk();
        $this->llamar('GET', '/auth/dos-pasos', [], $token)->assertOk()->assertJsonPath('activo', false);
        $this->assertNotNull($r->json('token'));
    }

    public function test_activado_la_contrasena_sola_no_abre_la_sesion(): void
    {
        $sofia = $this->persona('Sofia', ['rol' => 'supervisor']);
        [$secreto] = $this->activar('Sofia');
        $antes = DB::table('personal_access_tokens')->count();

        $r = $this->entrar('Sofia')->assertStatus(409)->assertJsonPath('segundo_paso', true)->assertJsonMissingPath('token');
        $this->assertSame($antes, DB::table('personal_access_tokens')->count());

        $this->llamar('POST', '/auth/segundo-paso', ['reto' => $r->json('reto'), 'codigo' => '000000'])->assertStatus(422);
        $c = $this->codigo($secreto);
        $this->llamar('POST', '/auth/segundo-paso', ['reto' => $r->json('reto'), 'codigo' => $c])
            ->assertOk()->assertJsonPath('id', $sofia->id)->assertJsonPath('confianza', null)->assertJsonStructure(['token']);
        // Quien lo haya visto por encima del hombro no lo puede usar otra vez.
        $this->llamar('POST', '/auth/segundo-paso', ['reto' => $r->json('reto'), 'codigo' => $c])->assertStatus(422);
    }

    public function test_el_reto_no_se_inventa_ni_dura_ni_sobrevive_a_la_contrasena(): void
    {
        $sofia = $this->persona('Sofia', ['rol' => 'supervisor']);
        [$secreto] = $this->activar('Sofia');
        $entra = fn (string $reto) => $this->llamar('POST', '/auth/segundo-paso', ['reto' => $reto, 'codigo' => $this->codigo($secreto)]);

        $entra('cualquier-cosa')->assertStatus(422)->assertJsonPath('reto_vencido', true);
        // El sobre de activar no sirve de reto.
        $entra(SegundoPaso::preparar($sofia)['preparacion'])->assertStatus(422);

        $reto = $this->entrar('Sofia')->json('reto');
        $this->travel(11)->minutes();
        $entra($reto)->assertStatus(422)->assertJsonPath('reto_vencido', true);

        $reto = $this->entrar('Sofia')->json('reto');
        DB::table('usuarios')->where('id', $sofia->id)->update(['password' => Hash::make('otra')]);
        $entra($reto)->assertStatus(422);
    }

    public function test_adivinar_el_codigo_se_frena_y_avisa(): void
    {
        $sofia = $this->persona('Sofia', ['rol' => 'supervisor']);
        [$secreto] = $this->activar('Sofia');
        DB::table('notificaciones')->delete();
        $reto = $this->entrar('Sofia')->json('reto');

        foreach (range(1, 5) as $_) $this->llamar('POST', '/auth/segundo-paso', ['reto' => $reto, 'codigo' => '000000'])->assertStatus(422);
        // Volver a poner la contraseña no estrena intentos.
        $reto = $this->entrar('Sofia')->json('reto');
        $this->llamar('POST', '/auth/segundo-paso', ['reto' => $reto, 'codigo' => $this->codigo($secreto)])->assertStatus(429);
        $this->assertStringContainsString('código', DB::table('notificaciones')->where('usuario_id', $sofia->id)->where('tipo', 'intentos_de_entrada')->value('mensaje'));
    }

    public function test_el_de_respaldo_sirve_una_vez_y_avisa(): void
    {
        $sofia = $this->persona('Sofia', ['rol' => 'supervisor']);
        [, , $respaldos] = $this->activar('Sofia');
        $this->assertCount(8, $respaldos);
        // En la base no quedan escritos.
        $this->assertStringNotContainsString(str_replace('-', '', $respaldos[0]), DB::table('usuarios')->value('dos_pasos_codigos'));

        $reto = $this->entrar('Sofia')->json('reto');
        $this->llamar('POST', '/auth/segundo-paso', ['reto' => $reto, 'codigo' => strtolower($respaldos[0])])->assertOk();
        $this->llamar('POST', '/auth/segundo-paso', ['reto' => $reto, 'codigo' => $respaldos[0]])->assertStatus(422);
        $this->assertSame(7, SegundoPaso::quedan($sofia));
        $this->assertSame(1, DB::table('notificaciones')->where('titulo', 'Entraron con un código de respaldo')->count());
    }

    public function test_en_un_aparato_de_confianza_no_se_pide_por_treinta_dias(): void
    {
        $sofia = $this->persona('Sofia', ['rol' => 'supervisor']);
        $this->persona('Pedro', ['rol' => 'supervisor']);
        [$secreto] = $this->activar('Sofia');
        $this->activar('Pedro');

        $reto = $this->entrar('Sofia')->json('reto');
        $sena = $this->llamar('POST', '/auth/segundo-paso', ['reto' => $reto, 'codigo' => $this->codigo($secreto), 'confiar' => true])->assertOk()->json('confianza');
        $this->assertSame(0, DB::table('aparatos_confiables')->where('huella', $sena)->count());

        $con = ['X-Confianza' => str_repeat('a', 48) . ',' . $sena];
        $this->entrar('Sofia', $con)->assertOk();
        // Es de una persona, no del aparato entero.
        $this->entrar('Pedro', $con)->assertStatus(409);
        // Y nunca reemplaza la contraseña.
        $this->llamar('POST', '/auth/login', ['email' => 'sofia@x.co', 'password' => 'mala'], null, $con)->assertStatus(422);

        $this->travel(29)->days();
        $this->entrar('Sofia', $con)->assertOk();
        $this->travel(2)->days();
        $this->entrar('Sofia', $con)->assertStatus(409);
    }

    public function test_al_cambiar_la_contrasena_se_deja_de_confiar(): void
    {
        $sofia = $this->persona('Sofia', ['rol' => 'supervisor']);
        $this->activar('Sofia');
        $con = ['X-Confianza' => SegundoPaso::confiar($sofia)];
        $this->entrar('Sofia', $con)->assertOk();
        $sofia->fresh()->cortarAccesos();
        $this->entrar('Sofia', $con)->assertStatus(409);
    }

    public function test_siete_dias_de_plazo_y_despues_no_sigue_sin_activarlo(): void
    {
        $sofia = $this->persona('Sofia', ['rol' => 'supervisor', 'es_super_admin' => true]);
        // El plazo arranca cuando entra, no el día que se subió.
        $this->travel(20)->days();
        $token = $this->entrar('Sofia')->assertOk()->assertJsonPath('segundo_paso.dias', 7)->json('token');

        $this->travel(6)->days();
        $this->llamar('GET', '/auth/me', [], $token)->assertJsonPath('segundo_paso.dias', 1)->assertJsonPath('segundo_paso.vencido', false);
        $this->llamar('PATCH', '/auth/mis-perfiles-alternos', ['usuario_ids' => []], $token)->assertOk();

        $this->travel(25)->hours();
        $this->llamar('PATCH', '/auth/mis-perfiles-alternos', ['usuario_ids' => []], $token)->assertStatus(403)->assertJsonPath('falta_segundo_paso', true);
        $this->llamar('PATCH', '/auth/mi-cuenta', [], $token)->assertStatus(403);
        $this->llamar('GET', '/auth/me', [], $token)->assertOk()->assertJsonPath('segundo_paso.vencido', true);

        // Lo activa (con la contraseña: hace días que entró) y sigue.
        $this->llamar('POST', '/auth/dos-pasos/preparar', [], $token)->assertStatus(422);
        $prep = $this->llamar('POST', '/auth/dos-pasos/preparar', ['password' => 'la-buena'], $token)->assertOk()->json();
        $this->llamar('POST', '/auth/dos-pasos/activar', ['preparacion' => $prep['preparacion'], 'codigo' => $this->codigo($prep['secreto'])], $token)
            ->assertOk()->assertJsonPath('estado.vencido', false);
        $this->llamar('PATCH', '/auth/mis-perfiles-alternos', ['usuario_ids' => []], $token)->assertOk();
    }

    public function test_solo_es_obligatorio_para_el_super_admin(): void
    {
        // Usuario, 2026-12-28: a los demás supervisores se les hace muy difícil.
        $pedro = $this->persona('Pedro', ['rol' => 'supervisor', 'acceso_nomina' => true]);
        // Alcanzó a correrle el plazo con la regla de antes.
        DB::table('usuarios')->where('id', $pedro->id)->update(['dos_pasos_plazo' => now()->subDay()]);
        $token = $this->entrar('Pedro')->assertOk()->assertJsonPath('segundo_paso.obligatorio', false)
            ->assertJsonPath('segundo_paso.vencido', false)->assertJsonPath('segundo_paso.dias', null)->json('token');
        $this->llamar('PATCH', '/auth/mis-perfiles-alternos', ['usuario_ids' => []], $token)->assertOk();
    }

    public function test_a_quien_nombran_super_admin_tambien_le_dan_sus_siete_dias(): void
    {
        $ana = $this->persona('Ana');
        $token = $this->entrar('Ana')->json('token');
        DB::table('usuarios')->where('id', $ana->id)->update(['es_super_admin' => true]);
        $this->llamar('GET', '/auth/me', [], $token)->assertJsonPath('segundo_paso.obligatorio', true)->assertJsonPath('segundo_paso.dias', 7);
    }

    // ── Entrar desde un aparato nuevo ────────────────────────────────────────

    /** @return string[] a quién y qué tipo de aviso de aparato nuevo hay */
    private function avisosDeAparato(): array
    {
        return DB::table('notificaciones')->where('tipo', 'like', 'aparato_nuevo%')->orderBy('id')->get()
            ->map(fn ($n) => $n->usuario_id . ':' . $n->tipo)->all();
    }

    public function test_entrar_en_un_aparato_nuevo_le_avisa_a_la_persona_y_a_los_super_admin(): void
    {
        $jefe  = $this->persona('Jefe', ['rol' => 'supervisor', 'es_super_admin' => true]);
        $pedro = $this->persona('Pedro', ['rol' => 'supervisor']);
        $ana   = $this->persona('Ana');
        RangoDeUsuarios::olvidar();

        // La vendedora no: comparten el computador de la tienda y no maneja plata.
        $deAna = $this->entrar('Ana')->assertOk()->json('pase');
        $this->assertSame([], $this->avisosDeAparato());

        $pase = $this->entrar('Pedro', ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/143.0 Safari/537.36'])->assertOk()->json('pase');
        $this->assertSame(["{$pedro->id}:aparato_nuevo", "{$jefe->id}:aparato_nuevo_equipo"], $this->avisosDeAparato());
        $n = DB::table('notificaciones')->where('tipo', 'aparato_nuevo_equipo')->first();
        $this->assertStringContainsString('Pedro', $n->titulo);
        $this->assertStringContainsString('computador Windows', $n->mensaje);
        $this->assertStringContainsString('04/01/2027 10:00 am', $n->mensaje); // la hora de aquí, no UTC
        $this->assertSame($pedro->id, json_decode($n->datos, true)['usuario_id']);

        // Donde ya entró, no: ni con el pase suyo, ni revuelto con los de otros.
        $this->entrar('Pedro', ['X-Aparato' => $pase])->assertOk();
        $this->entrar('Pedro', ['X-Aparato' => $deAna, 'X-Aparatos' => "{$pase},{$deAna}"])->assertOk();
        $this->assertCount(2, $this->avisosDeAparato());
        // El de otra persona o uno inventado no sirven para que no se avise.
        $this->entrar('Pedro', ['X-Aparatos' => $deAna . ',' . $pedro->id . '.' . str_repeat('a', 24) . '.' . str_repeat('0', 64)])->assertOk();
        $this->assertCount(4, $this->avisosDeAparato());
    }

    public function test_equivocarse_de_contrasena_no_es_entrar(): void
    {
        $this->persona('Pedro', ['rol' => 'supervisor']);
        $this->llamar('POST', '/auth/login', ['email' => 'pedro@x.co', 'password' => 'mala'])->assertStatus(422);
        $this->assertSame([], $this->avisosDeAparato());
    }

    public function test_tambien_avisa_si_otra_cuenta_le_abre_la_sesion(): void
    {
        $ana   = $this->persona('Ana');
        $pedro = $this->persona('Pedro', ['rol' => 'supervisor']);
        DB::table('perfiles_alternos')->insert(['usuario_id' => $ana->id, 'alterno_id' => $pedro->id, 'autorizado_at' => now()]);
        $token = $this->entrar('Ana')->json('token');

        $pase = $this->llamar('POST', '/auth/perfiles-alternos/sesiones', [], $token)->assertOk()->json('sesiones.0.pase');
        $this->assertSame(["{$pedro->id}:aparato_nuevo"], $this->avisosDeAparato());
        $this->llamar('POST', '/auth/perfiles-alternos/sesiones', [], $token, ['X-Aparatos' => $pase])->assertOk()->assertJsonCount(1, 'sesiones');
        $this->assertCount(1, $this->avisosDeAparato());
    }

    public function test_el_super_admin_se_entera_cuando_pone_el_codigo_y_no_antes(): void
    {
        $jefe = $this->persona('Jefe', ['rol' => 'supervisor', 'es_super_admin' => true]);
        [$secreto] = $this->activar('Jefe');
        DB::table('notificaciones')->delete();
        $reto = $this->entrar('Jefe')->assertStatus(409)->json('reto');
        $this->assertSame([], $this->avisosDeAparato());
        $this->llamar('POST', '/auth/segundo-paso', ['reto' => $reto, 'codigo' => $this->codigo($secreto)])->assertOk();
        $this->assertSame(["{$jefe->id}:aparato_nuevo"], $this->avisosDeAparato());
    }

    public function test_con_la_sesion_abierta_no_se_cambia_de_celular_sin_un_codigo(): void
    {
        $this->persona('Sofia', ['rol' => 'supervisor']);
        [$secreto, $token] = $this->activar('Sofia');

        $this->llamar('POST', '/auth/dos-pasos/preparar', ['password' => 'la-buena'], $token)->assertStatus(422);
        $prep = $this->llamar('POST', '/auth/dos-pasos/preparar', ['codigo' => $this->codigo($secreto)], $token)->assertOk()->json();
        // Hasta que no escriba uno del nuevo, sigue sirviendo el de antes.
        $this->llamar('POST', '/auth/dos-pasos/activar', ['preparacion' => $prep['preparacion'], 'codigo' => '000000'], $token)->assertStatus(422);
        $this->llamar('POST', '/auth/dos-pasos/activar', ['preparacion' => $prep['preparacion'], 'codigo' => $this->codigo($prep['secreto'])], $token)->assertOk();

        $this->travel(60)->seconds();
        $reto = $this->entrar('Sofia')->json('reto');
        $this->llamar('POST', '/auth/segundo-paso', ['reto' => $reto, 'codigo' => $this->codigo($secreto)])->assertStatus(422);
        $this->llamar('POST', '/auth/segundo-paso', ['reto' => $reto, 'codigo' => $this->codigo($prep['secreto'])])->assertOk();
    }

    public function test_no_se_activa_con_el_sobre_de_otra_persona(): void
    {
        $this->persona('Sofia', ['rol' => 'supervisor']);
        $pedro = $this->persona('Pedro');
        $token = $this->entrar('Sofia')->json('token');
        $prep  = SegundoPaso::preparar($pedro);
        $this->llamar('POST', '/auth/dos-pasos/activar', ['preparacion' => $prep['preparacion'], 'codigo' => $this->codigo($prep['secreto'])], $token)->assertStatus(422);
    }

    public function test_lo_quita_quien_no_lo_necesita_y_a_quien_le_toca_no(): void
    {
        $this->persona('Sofia', ['rol' => 'supervisor', 'es_super_admin' => true]);
        $this->persona('Ana', ['rol' => 'supervisor']);
        [$s, $t] = $this->activar('Sofia');
        $this->llamar('DELETE', '/auth/dos-pasos', ['codigo' => $this->codigo($s)], $t)->assertStatus(422);
        [$s, $t] = $this->activar('Ana');
        $this->llamar('DELETE', '/auth/dos-pasos', ['codigo' => '000000'], $t)->assertStatus(422);
        $this->llamar('DELETE', '/auth/dos-pasos', ['codigo' => $this->codigo($s)], $t)->assertOk();
        $this->entrar('Ana')->assertOk();
    }

    public function test_perdio_el_celular_se_lo_quita_el_super_admin(): void
    {
        $this->persona('Jefe', ['rol' => 'supervisor', 'es_super_admin' => true]);
        $this->persona('Otro', ['rol' => 'supervisor']);
        $sofia = $this->persona('Sofia', ['rol' => 'supervisor', 'es_super_admin' => true]);
        RangoDeUsuarios::olvidar();
        [, $suya] = $this->activar('Sofia');
        $jefe = $this->entrar('Jefe')->json('token');
        $otro = $this->entrar('Otro')->json('token');

        $this->llamar('DELETE', "/usuarios/{$sofia->id}/dos-pasos", [], $otro)->assertStatus(403);
        $this->llamar('DELETE', "/usuarios/{$sofia->id}/dos-pasos", [], $jefe)->assertOk();
        $this->llamar('GET', '/auth/me', [], $suya)->assertStatus(401);
        // Entra con la contraseña, pero no hace nada hasta activarlo otra vez.
        $token = $this->entrar('Sofia')->assertOk()->assertJsonPath('segundo_paso.vencido', true)->json('token');
        $this->llamar('PATCH', '/auth/mis-perfiles-alternos', ['usuario_ids' => []], $token)->assertStatus(403);
        $this->assertSame(1, DB::table('permisos_bitacora')->where('usuario_id', $sofia->id)->whereNotNull('actor_id')->where('cambios', 'like', '%true,false%')->count());
    }

    public function test_a_un_supervisor_se_le_quita_y_sigue_trabajando(): void
    {
        $this->persona('Jefe', ['rol' => 'supervisor', 'es_super_admin' => true]);
        $pedro = $this->persona('Pedro', ['rol' => 'supervisor']);
        RangoDeUsuarios::olvidar();
        $this->activar('Pedro');
        $this->llamar('DELETE', "/usuarios/{$pedro->id}/dos-pasos", [], $this->entrar('Jefe')->json('token'))->assertOk();
        $token = $this->entrar('Pedro')->assertOk()->assertJsonPath('segundo_paso.vencido', false)->json('token');
        $this->llamar('PATCH', '/auth/mis-perfiles-alternos', ['usuario_ids' => []], $token)->assertOk();
    }

    public function test_la_consola_saca_al_unico_super_admin(): void
    {
        $this->persona('Jefe', ['rol' => 'supervisor', 'es_super_admin' => true]);
        $this->activar('Jefe');
        $this->artisan('usuarios:quitar-segundo-paso', ['correo' => 'jefe@x.co'])->assertSuccessful();
        $this->entrar('Jefe')->assertOk();
    }

    public function test_otra_cuenta_sin_codigo_no_abre_sola_la_que_lo_pide(): void
    {
        $ana   = $this->persona('Ana');
        $sofia = $this->persona('Sofia', ['rol' => 'supervisor']);
        DB::table('perfiles_alternos')->insert(['usuario_id' => $ana->id, 'alterno_id' => $sofia->id, 'autorizado_at' => now()]);
        $token = $this->entrar('Ana')->json('token');
        $pide  = fn (string $t) => $this->llamar('POST', '/auth/perfiles-alternos/sesiones', ['tengo' => []], $t)->assertOk();

        $pide($token)->assertJsonCount(1, 'sesiones');
        $this->activar('Sofia');
        $pide($token)->assertJsonCount(0, 'sesiones');
        // Vencida la que tenía: se le pide entrar, no se le abre otra.
        $this->llamar('POST', '/auth/perfiles-alternos/sesiones', ['abiertas' => [['usuario_id' => $sofia->id, 'sesion_id' => 9999]]], $token)
            ->assertJsonPath('vencidas', [$sofia->id])->assertJsonCount(0, 'sesiones');

        // Ana ya entra con código también: las dos quedan igual de cuidadas.
        [, $token] = $this->activar('Ana');
        $pide($token)->assertJsonCount(1, 'sesiones');
    }

    public function test_la_sesion_que_abrio_otra_cuenta_pide_la_contrasena_para_activarlo(): void
    {
        $ana   = $this->persona('Ana');
        $sofia = $this->persona('Sofia', ['rol' => 'supervisor']);
        DB::table('perfiles_alternos')->insert(['usuario_id' => $ana->id, 'alterno_id' => $sofia->id, 'autorizado_at' => now()]);
        $suya = $this->llamar('POST', '/auth/perfiles-alternos/sesiones', [], $this->entrar('Ana')->json('token'))->json('sesiones.0.token');
        $this->llamar('POST', '/auth/dos-pasos/preparar', [], $suya)->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_con_google_tambien_lo_pide(): void
    {
        config(['services.google.client_id' => 'cliente']);
        $this->persona('Sofia', ['rol' => 'supervisor']);
        $this->activar('Sofia');
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response([
            'aud' => 'cliente', 'iss' => 'https://accounts.google.com', 'exp' => now()->addHour()->timestamp,
            'email' => 'sofia@x.co', 'email_verified' => 'true', 'sub' => '777',
        ])]);
        $this->llamar('POST', '/auth/google', ['credential' => str_repeat('x', 40)])->assertStatus(409)->assertJsonMissingPath('token');
    }

    public function test_ningun_secreto_sale_en_la_api_ni_queda_en_claro(): void
    {
        $sofia = $this->persona('Sofia', ['rol' => 'supervisor']);
        [$secreto] = $this->activar('Sofia');
        $json = Usuario::find($sofia->id)->toJson();
        $this->assertStringNotContainsString('dos_pasos_secreto', $json);
        $this->assertStringNotContainsString('dos_pasos_codigos', $json);
        $this->assertStringNotContainsString($secreto, (string) DB::table('usuarios')->where('id', $sofia->id)->value('dos_pasos_secreto'));
    }

    public function test_se_puede_apagar_entero(): void
    {
        $this->persona('Sofia', ['rol' => 'supervisor']);
        $this->activar('Sofia');
        config(['sanctum.segundo_paso' => false]);
        $this->entrar('Sofia')->assertOk()->assertJsonPath('segundo_paso.obligatorio', false);
    }
}
