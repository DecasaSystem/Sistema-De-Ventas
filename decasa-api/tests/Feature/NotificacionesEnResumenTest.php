<?php

namespace Tests\Feature;

use App\Events\NuevaNotificacion;
use App\Jobs\AlertarRetrasoProduccion;
use App\Models\Notificacion;
use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\Producto;
use App\Models\Usuario;
use App\Services\NotificacionService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Avisos repetitivos: uno por uno o un resumen al día (usuario, 2026-12-03).
 *
 * "Me llegan una por una las atrasadas y me molesta mucho": cada persona
 * escoge. Uno por uno sigue igual que antes (de fábrica); en resumen le llega
 * UN aviso al día con la lista completa de lo atrasado, y lo nuevo para los
 * demás no cambia.
 */
class NotificacionesEnResumenTest extends TestCase
{
    private Usuario $paola;
    private Usuario $admin;
    private int $tienda;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00'));   // miércoles

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('facturacion')->default(false);
            $t->boolean('gestiona_produccion')->default(false);
            $t->json('notificaciones_apagadas')->nullable();
            $t->json('notificaciones_urgentes')->nullable();
            $t->json('notificaciones_resumen')->nullable();
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) { $t->id(); $t->string('nombre'); });
        Schema::create('clientes', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->string('telefono')->nullable(); $t->timestamps(); });
        Schema::create('productos', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->timestamps(); });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('cliente_id')->nullable(); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->unsignedBigInteger('vendedor_id')->nullable(); $t->string('estado')->default('en_produccion');
            $t->unsignedInteger('numero_orden')->nullable();
            $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('producto_id')->nullable();
            $t->string('nombre_custom')->nullable(); $t->date('fecha_entrega_prom')->nullable();
            $t->integer('cantidad')->default(1); $t->integer('cantidad_entregada')->default(0); $t->date('devuelto_en')->nullable();
            $t->timestamps();
        });
        Schema::create('produccion', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_item_id'); $t->date('fecha_inicio')->nullable();
            $t->date('fecha_compromiso')->nullable(); $t->date('fecha_real')->nullable();
            $t->string('estado')->default('pendiente'); $t->text('motivo_retraso')->nullable();
            $t->unsignedBigInteger('despachado_por')->nullable();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo', 50);
            $t->string('titulo', 200); $t->string('mensaje', 500); $t->boolean('leida')->default(false);
            $t->boolean('urgente')->default(false); $t->json('datos')->nullable(); $t->timestamps();
        });
        Schema::create('configuracion', function (Blueprint $t) { $t->string('clave')->primary(); $t->text('valor'); });

        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CURDATE', fn () => Carbon::now()->toDateString());
        $pdo->sqliteCreateFunction('DATEDIFF', fn ($a, $b) => Carbon::parse($a)->startOfDay()
            ->diffInDays(Carbon::parse($b)->startOfDay(), false) * -1);

        $this->tienda = DB::table('tiendas')->insertGetId(['nombre' => 'El Edén']);
        $this->paola  = Usuario::forceCreate(['nombre' => 'Paola', 'rol' => 'vendedor', 'tienda_default_id' => $this->tienda]);
        $this->admin  = Usuario::forceCreate(['nombre' => 'Admin', 'rol' => 'supervisor']);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Una pieza de Paola en el taller con esa fecha prometida y ese estado. */
    private function pieza(int $numero, string $fecha, string $estado = 'en_proceso', string $producto = 'Sofá'): void
    {
        $cliente = DB::table('clientes')->insertGetId(['nombre' => "Cliente {$numero}", 'created_at' => now(), 'updated_at' => now()]);
        $orden = Orden::forceCreate([
            'cliente_id' => $cliente, 'tienda_id' => $this->tienda, 'vendedor_id' => $this->paola->id,
            'estado' => 'en_produccion', 'numero_orden' => $numero,
        ]);
        $item = OrdenItem::create(['orden_id' => $orden->id, 'producto_id' => Producto::create(['nombre' => $producto])->id]);
        DB::table('produccion')->insert(['orden_item_id' => $item->id, 'estado' => $estado, 'fecha_compromiso' => $fecha]);
    }

    private function enResumen(Usuario $u, array $claves): void
    {
        $u->forceFill(['notificaciones_resumen' => $claves])->save();
        \App\Support\TiposNotificacion::olvidarCache();
    }

    private function deTipo(Usuario $u, string $tipo)
    {
        return Notificacion::where('usuario_id', $u->id)->where('tipo', $tipo)->get();
    }

    public function test_de_fabrica_siguen_llegando_uno_por_uno(): void
    {
        $this->pieza(4401, '2026-12-01');
        $this->pieza(4402, '2026-11-30');

        (new AlertarRetrasoProduccion())->handle();

        $this->assertCount(2, $this->deTipo($this->paola, 'retrasado'));
        $this->assertCount(2, $this->deTipo($this->admin, 'retrasado'));
        $this->assertNull($this->deTipo($this->paola, 'retrasado')->first()->datos['resumen'] ?? null);
    }

    public function test_en_resumen_llega_uno_con_todas_las_atrasadas_tambien_las_viejas(): void
    {
        $this->enResumen($this->paola, ['atrasados']);
        $this->pieza(4401, '2026-12-01');                    // se vence hoy
        $this->pieza(4402, '2026-11-30');                    // se vence hoy
        $this->pieza(4300, '2026-11-20', 'retrasado');       // ya estaba atrasada de antes

        (new AlertarRetrasoProduccion())->handle();

        $avisos = $this->deTipo($this->paola, 'retrasado');
        $this->assertCount(1, $avisos);
        $resumen = $avisos->first();
        $this->assertSame('3 órdenes atrasadas', $resumen->titulo);
        $this->assertSame('atrasados', $resumen->datos['resumen']);
        $this->assertCount(3, $resumen->datos['items']);
        $refs = collect($resumen->datos['items'])->pluck('datos.orden_ref')->sort()->values()->all();
        $this->assertSame(['#4300', '#4401', '#4402'], $refs);
        $vieja = collect($resumen->datos['items'])->firstWhere('datos.orden_ref', '#4300');
        $this->assertSame(12, $vieja['datos']['dias']);

        // El supervisor sigue uno por uno, y la vieja no se le repite.
        $this->assertCount(2, $this->deTipo($this->admin, 'retrasado'));
    }

    public function test_con_una_sola_cosa_llega_como_siempre(): void
    {
        $this->enResumen($this->paola, ['atrasados']);
        $this->pieza(4401, '2026-12-01');

        (new AlertarRetrasoProduccion())->handle();

        $aviso = $this->deTipo($this->paola, 'retrasado')->sole();
        $this->assertSame('Tu pedido está atrasado', $aviso->titulo);
        $this->assertArrayNotHasKey('resumen', $aviso->datos);
    }

    public function test_cada_tipo_tiene_su_resumen_y_lo_que_no_escogio_sigue_suelto(): void
    {
        $this->enResumen($this->paola, ['entrega_hoy']);
        $this->pieza(4501, '2026-12-02', 'en_proceso');
        $this->pieza(4502, '2026-12-02', 'listo');
        $this->pieza(4401, '2026-12-01');
        $this->pieza(4402, '2026-11-30');

        (new AlertarRetrasoProduccion())->handle();

        $hoy = $this->deTipo($this->paola, 'entrega_hoy')->sole();
        $this->assertSame('2 órdenes se entregan hoy', $hoy->titulo);
        $this->assertCount(2, $this->deTipo($this->paola, 'retrasado'));
    }

    public function test_el_supervisor_que_tambien_vendio_no_ve_la_misma_pieza_dos_veces(): void
    {
        $this->enResumen($this->admin, ['atrasados']);
        $this->paola = $this->admin;          // las órdenes son del supervisor
        $this->pieza(4401, '2026-12-01');
        $this->pieza(4402, '2026-11-30');

        (new AlertarRetrasoProduccion())->handle();

        $resumen = $this->deTipo($this->admin, 'retrasado')->sole();
        $this->assertCount(2, $resumen->datos['items']);
    }

    public function test_en_vivo_y_en_el_celular_va_sin_la_lista(): void
    {
        $this->enResumen($this->paola, ['atrasados']);
        $this->pieza(4401, '2026-12-01');
        $this->pieza(4402, '2026-11-30');
        (new AlertarRetrasoProduccion())->handle();
        $resumen = $this->deTipo($this->paola, 'retrasado')->sole();

        $enVivo = (new NuevaNotificacion($resumen))->broadcastWith();
        $this->assertArrayNotHasKey('items', $enVivo['datos']);
        $this->assertTrue($enVivo['datos']['items_aparte']);

        Queue::assertPushed(\App\Jobs\EnviarPush::class, function ($job) use ($resumen) {
            $datos = (fn () => $this->datos)->call($job);
            return ($datos['notificacion_id'] ?? null) === $resumen->id && ! isset($datos['items']);
        });

        // La lista se pide aparte, y solo el dueño.
        $this->actingAs($this->paola)->getJson("/api/notificaciones/{$resumen->id}")
            ->assertOk()->assertJsonCount(2, 'datos.items');
        $this->actingAs($this->admin)->getJson("/api/notificaciones/{$resumen->id}")->assertForbidden();
    }

    public function test_la_persona_escoge_desde_su_perfil(): void
    {
        $r = $this->actingAs($this->paola)->getJson('/api/auth/mis-notificaciones')->assertOk();
        $atrasados = collect($r->json('resumen'))->firstWhere('clave', 'atrasados');
        $this->assertFalse($atrasados['resumen']);
        // Rutas atrasadas solo le llegan a supervisores.
        $this->assertNull(collect($r->json('resumen'))->firstWhere('clave', 'rutas_atrasadas'));

        $this->actingAs($this->paola)->putJson('/api/auth/mis-notificaciones', ['resumen' => ['atrasados' => true]])
            ->assertOk();
        $this->assertSame(['atrasados'], $this->paola->fresh()->notificaciones_resumen);

        $this->actingAs($this->paola)->putJson('/api/auth/mis-notificaciones', ['resumen' => ['atrasados' => false]]);
        $this->assertNull($this->paola->fresh()->notificaciones_resumen);

        $this->actingAs($this->paola)->putJson('/api/auth/mis-notificaciones', ['resumen' => ['inventado' => true]])
            ->assertStatus(422);
    }

    public function test_un_supervisor_lo_escoge_desde_trabajadores(): void
    {
        $this->actingAs($this->admin)->putJson("/api/usuarios/{$this->paola->id}/notificaciones", [
            'resumen' => ['atrasados' => true, 'entrega_hoy' => true],
        ])->assertOk();

        $this->assertSame(['atrasados', 'entrega_hoy'], $this->paola->fresh()->notificaciones_resumen);
    }

    public function test_sin_lote_un_aviso_solo_para_el_resumen_no_le_llega_a_nadie(): void
    {
        NotificacionService::crear('retrasado', 'x', 'y', [], $this->paola->id, false, true);
        $this->assertSame(0, Notificacion::count());
    }
}
