<?php

namespace Tests\Feature;

use App\Events\NuevaConversacionWa;
use App\Events\NuevaNotificacion;
use App\Models\ConversacionWa;
use App\Models\Notificacion;
use App\Models\Usuario;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Los canales de tiempo real con datos son privados.
 *
 * Antes iban por canales públicos: con la llave de Reverb (que viaja dentro
 * del front) cualquiera en internet, sin cuenta, escuchaba las conversaciones
 * de WhatsApp de los clientes y los avisos de cada trabajador. Revisión de
 * seguridad 2026-12-10, H1.
 *
 * Se monta un Reverb de mentira (llave y secreto inventados): firmar el
 * permiso no necesita red. El esquema se monta a mano: las migraciones no
 * corren en SQLite.
 */
class CanalesPrivadosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->unsignedBigInteger('rol_id')->nullable();
            $t->boolean('activo')->default(true); $t->boolean('acceso_redes')->default(false);
            $t->timestamps();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id(); $t->morphs('tokenable'); $t->string('name'); $t->string('token', 64)->unique();
            $t->text('abilities')->nullable(); $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable(); $t->timestamps();
        });

        // En las pruebas la conexión es `null`, que no revisa nada. Se cambia
        // a Reverb y se vuelven a registrar las reglas de los canales en él.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb' => [
                'driver' => 'reverb', 'key' => 'llave-de-prueba', 'secret' => 'secreto-de-prueba',
                'app_id' => '1', 'options' => ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
            ],
        ]);
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
    }

    private function usuario(string $nombre, string $rol, array $extra = []): Usuario
    {
        return Usuario::create(array_merge([
            'nombre' => $nombre, 'email' => strtolower($nombre) . '@decasa.com',
            'password' => Hash::make('x'), 'rol' => $rol,
        ], $extra));
    }

    private function pedirCanal(?Usuario $quien, string $canal)
    {
        $this->app['auth']->forgetGuards();
        $peticion = $quien ? $this->withToken($quien->createToken('t')->plainTextToken) : $this;

        return $peticion->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678', 'channel_name' => $canal,
        ]);
    }

    public function test_sin_sesion_no_entra_a_ningun_canal(): void
    {
        $this->pedirCanal(null, 'private-redes')->assertUnauthorized();
        $this->pedirCanal(null, 'private-notificaciones.1')->assertUnauthorized();
    }

    public function test_redes_solo_con_acceso_a_redes_o_supervisor(): void
    {
        $this->pedirCanal($this->usuario('Conductor', 'conductor'), 'private-redes')->assertForbidden();
        $this->pedirCanal($this->usuario('Sofia', 'vendedor', ['acceso_redes' => true]), 'private-redes')
            ->assertOk()->assertJsonStructure(['auth']);
        $this->pedirCanal($this->usuario('Jefe', 'supervisor'), 'private-redes')->assertOk();
    }

    public function test_cada_quien_escucha_solo_sus_avisos(): void
    {
        $marta = $this->usuario('Marta', 'vendedor');
        $otro  = $this->usuario('Otro', 'vendedor');

        $this->pedirCanal($marta, "private-notificaciones.{$marta->id}")->assertOk();
        $this->pedirCanal($marta, "private-notificaciones.{$otro->id}")->assertForbidden();
        $this->pedirCanal($marta, "private-conductor.{$otro->id}")->assertForbidden();
    }

    public function test_los_eventos_con_datos_van_por_canal_privado(): void
    {
        $conversacion = new ConversacionWa(['telefono' => '+573001112233']);
        $aviso = new Notificacion(['usuario_id' => 7]);

        $this->assertInstanceOf(PrivateChannel::class, (new NuevaConversacionWa($conversacion))->broadcastOn()[0]);
        $this->assertInstanceOf(PrivateChannel::class, (new NuevaNotificacion($aviso))->broadcastOn()[0]);
        $this->assertSame('private-notificaciones.7', (new NuevaNotificacion($aviso))->broadcastOn()[0]->name);
    }
}
