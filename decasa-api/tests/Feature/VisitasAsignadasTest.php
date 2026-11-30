<?php

namespace Tests\Feature;

use App\Events\NuevaNotificacion;
use App\Jobs\RecordatoriosCitas;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Citas → Visitas: visitas y tareas que alguien le asigna a otra persona.
 *
 * Caso real (usuario, 2026-11-30): una persona va a las casas a cotizar
 * restauraciones y los vendedores le asignan esas visitas. Ella la marca
 * realizada o no realizada con la razón, y a quien la asignó le llega cómo
 * terminó.
 *
 * El esquema se monta a mano (el historial de migraciones no corre en SQLite);
 * la tabla `visitas` sale de su migración de verdad.
 */
class VisitasAsignadasTest extends TestCase
{
    private Usuario $paola;      // vendedora que asigna
    private Usuario $henry;      // va a las casas a cotizar
    private Usuario $gladys;     // otra vendedora
    private Usuario $sup;        // supervisora

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tiendas', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->timestamps(); });
        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('no_usa_programa')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable();
            $t->json('notificaciones_apagadas')->nullable();
            $t->timestamps();
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('numero_orden')->nullable(); $t->string('serie')->nullable();
            $t->unsignedInteger('serie_numero')->nullable(); $t->string('numero_anulado')->nullable();
            $t->unsignedInteger('cotizacion_numero')->nullable(); $t->string('estado')->default('pendiente');
            $t->timestamps();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo');
            $t->string('titulo'); $t->text('mensaje'); $t->boolean('leida')->default(false);
            $t->boolean('urgente')->default(false); $t->json('datos')->nullable(); $t->timestamps();
        });
        (require database_path('migrations/2026_11_30_000001_crear_visitas.php'))->up();

        DB::table('tiendas')->insert(['id' => 1, 'nombre' => 'El Edén']);
        $this->paola  = $this->usuario('Paola', 'vendedor', 1);
        $this->henry  = $this->usuario('Henry', 'ebanista');
        $this->gladys = $this->usuario('Gladys', 'vendedor', 1);
        $this->sup    = $this->usuario('Daniela', 'supervisor');

        DB::table('ordenes')->insert([
            ['id' => 10, 'numero_orden' => 4301, 'serie' => null, 'serie_numero' => null],
            ['id' => 11, 'numero_orden' => null, 'serie' => 'R', 'serie_numero' => 1098],
        ]);

        Event::fake([NuevaNotificacion::class]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-11-30 15:00'));
    }

    private function usuario(string $nombre, string $rol, ?int $tienda = null, array $extra = []): Usuario
    {
        return Usuario::forceCreate([
            'nombre' => $nombre, 'email' => strtolower($nombre) . '@d.com', 'password' => 'x',
            'rol' => $rol, 'tienda_default_id' => $tienda,
        ] + $extra);
    }

    private function avisos(Usuario $u): array
    {
        return DB::table('notificaciones')->where('usuario_id', $u->id)->pluck('tipo')->all();
    }

    private function asignar(Usuario $quien, array $extra = [])
    {
        return $this->actingAs($quien)->postJson('/api/visitas', array_merge([
            'titulo' => 'Cotizar restauración del comedor', 'asignado_a_id' => $this->henry->id,
            'nombre_cliente' => 'Rosa Martínez', 'direccion' => 'Cra 14 # 20-30', 'fecha' => '2026-12-02',
        ], $extra));
    }

    public function test_una_vendedora_le_asigna_una_visita_a_otra_persona_y_le_llega_el_aviso(): void
    {
        $r = $this->asignar($this->paola)->assertCreated()
            ->assertJsonPath('estado', 'pendiente')
            ->assertJsonPath('asignado_a.nombre', 'Henry')
            ->assertJsonPath('asignado_por.nombre', 'Paola')
            ->assertJsonPath('tienda_id', 1)
            ->assertJsonPath('fecha', '2026-12-02');

        $this->assertSame(['visita_asignada'], $this->avisos($this->henry));
        $this->assertSame([], $this->avisos($this->paola));
        $this->assertSame([], $this->avisos($this->sup), 'No se reparte a los supervisores.');

        // Henry la ve en lo suyo y en el numerito del Inicio.
        $this->actingAs($this->henry)->getJson('/api/visitas')->assertOk()->assertJsonCount(1);
        $this->actingAs($this->henry)->getJson('/api/visitas/pendientes/cuantas')->assertJsonPath('cuantas', 1);
        // Paola también (la asignó); Gladys no.
        $this->actingAs($this->paola)->getJson('/api/visitas')->assertJsonCount(1);
        $this->actingAs($this->gladys)->getJson('/api/visitas')->assertJsonCount(0);
        $this->actingAs($this->paola)->getJson('/api/visitas/pendientes/cuantas')->assertJsonPath('cuantas', 0);
        // La supervisora ve todas con ver=todas; un vendedor que pide "todas" ve solo lo suyo.
        $this->actingAs($this->sup)->getJson('/api/visitas?ver=todas')->assertJsonCount(1);
        $this->actingAs($this->gladys)->getJson('/api/visitas?ver=todas')->assertJsonCount(0);
    }

    public function test_sin_fecha_ni_hora_tambien_vale_y_asignarse_a_si_mismo_no_avisa(): void
    {
        $this->actingAs($this->henry)->postJson('/api/visitas', [
            'titulo' => 'Llevar muestras de tela', 'tipo' => 'tarea', 'asignado_a_id' => $this->henry->id,
        ])->assertCreated()->assertJsonPath('fecha', null)->assertJsonPath('tipo', 'tarea');

        $this->assertSame([], $this->avisos($this->henry));
    }

    public function test_no_se_asigna_a_alguien_inactivo_o_que_no_usa_el_programa(): void
    {
        $inactivo = $this->usuario('Inactivo', 'vendedor', 1, ['activo' => false]);
        $taller   = $this->usuario('Tapicero', 'tapicero', null, ['no_usa_programa' => true]);

        $this->asignar($this->paola, ['asignado_a_id' => $inactivo->id])->assertStatus(422)->assertJsonValidationErrors('asignado_a_id');
        $this->asignar($this->paola, ['asignado_a_id' => $taller->id])->assertStatus(422);
        $this->asignar($this->paola, ['titulo' => ''])->assertStatus(422)->assertJsonValidationErrors('titulo');

        $ids = collect($this->actingAs($this->paola)->getJson('/api/visitas/personas')->json())->pluck('id')->all();
        $this->assertNotContains($inactivo->id, $ids);
        $this->assertNotContains($taller->id, $ids);
        $this->assertContains($this->henry->id, $ids);
    }

    public function test_la_orden_se_liga_por_su_numero(): void
    {
        $this->asignar($this->paola, ['orden' => 'r-1098'])->assertCreated()
            ->assertJsonPath('orden.id', 11)->assertJsonPath('orden.referencia', 'R-1098');
        $this->asignar($this->paola, ['orden' => '#4301'])->assertCreated()->assertJsonPath('orden.id', 10);
        $this->asignar($this->paola, ['orden' => '9999'])->assertStatus(422)->assertJsonValidationErrors('orden');
    }

    public function test_realizada_le_avisa_a_quien_la_asigno_y_liga_la_orden_que_salio(): void
    {
        $id = $this->asignar($this->paola)->json('id');

        // Solo la persona asignada (o un supervisor) la marca.
        $this->actingAs($this->gladys)->postJson("/api/visitas/{$id}/cerrar", ['estado' => 'realizada'])->assertForbidden();
        $this->actingAs($this->paola)->postJson("/api/visitas/{$id}/cerrar", ['estado' => 'realizada'])->assertForbidden();

        $this->actingAs($this->henry)->postJson("/api/visitas/{$id}/cerrar", [
            'estado' => 'realizada', 'resultado' => 'Se cotizó en $1.200.000, la clienta lo piensa', 'orden' => 'R-1098',
        ])->assertOk()
            ->assertJsonPath('estado', 'realizada')
            ->assertJsonPath('cerrada_por.nombre', 'Henry')
            ->assertJsonPath('orden.referencia', 'R-1098');

        $this->assertSame(['visita_cerrada'], $this->avisos($this->paola));
        $this->assertStringContainsString('realizada', DB::table('notificaciones')->where('usuario_id', $this->paola->id)->value('titulo'));

        // Cerrada no se vuelve a cerrar ni se edita.
        $this->actingAs($this->henry)->postJson("/api/visitas/{$id}/cerrar", ['estado' => 'no_realizada', 'resultado' => 'x'])->assertStatus(422);
        $this->actingAs($this->paola)->patchJson("/api/visitas/{$id}", ['titulo' => 'otro'])->assertStatus(422);
        $this->actingAs($this->henry)->getJson('/api/visitas/pendientes/cuantas')->assertJsonPath('cuantas', 0);
    }

    public function test_no_realizada_exige_la_razon(): void
    {
        $id = $this->asignar($this->paola)->json('id');

        $this->actingAs($this->henry)->postJson("/api/visitas/{$id}/cerrar", ['estado' => 'no_realizada'])
            ->assertStatus(422)->assertJsonValidationErrors('resultado');

        $this->actingAs($this->henry)->postJson("/api/visitas/{$id}/cerrar", [
            'estado' => 'no_realizada', 'resultado' => 'No había nadie en la casa',
        ])->assertOk()->assertJsonPath('estado', 'no_realizada')->assertJsonPath('resultado', 'No había nadie en la casa');

        $this->assertSame(['visita_cerrada'], $this->avisos($this->paola));
    }

    public function test_reasignar_le_avisa_a_la_nueva_y_a_la_que_ya_no_la_tiene(): void
    {
        $id = $this->asignar($this->paola)->json('id');

        $this->actingAs($this->gladys)->patchJson("/api/visitas/{$id}", ['asignado_a_id' => $this->gladys->id])->assertForbidden();

        $this->actingAs($this->paola)->patchJson("/api/visitas/{$id}", [
            'asignado_a_id' => $this->gladys->id, 'fecha' => '2026-12-03', 'hora' => '10:30',
        ])->assertOk()->assertJsonPath('asignado_a.nombre', 'Gladys')->assertJsonPath('hora', '10:30');

        $this->assertSame(['visita_asignada'], $this->avisos($this->gladys));
        $this->assertSame(['visita_asignada', 'visita_cambio'], $this->avisos($this->henry));
        // Henry ya no la ve; la marca Gladys.
        $this->actingAs($this->henry)->getJson('/api/visitas')->assertJsonCount(0);
        $this->actingAs($this->henry)->postJson("/api/visitas/{$id}/cerrar", ['estado' => 'realizada'])->assertForbidden();
        $this->actingAs($this->gladys)->postJson("/api/visitas/{$id}/cerrar", ['estado' => 'realizada'])->assertOk();
    }

    public function test_cancelar_es_de_quien_la_asigno_o_un_supervisor(): void
    {
        $id = $this->asignar($this->paola)->json('id');

        $this->actingAs($this->henry)->postJson("/api/visitas/{$id}/cancelar")->assertForbidden();
        $this->actingAs($this->paola)->postJson("/api/visitas/{$id}/cancelar", ['motivo' => 'La clienta ya no quiere'])
            ->assertOk()->assertJsonPath('estado', 'cancelada');

        $this->assertSame(['visita_asignada', 'visita_cambio'], $this->avisos($this->henry));

        $id2 = $this->asignar($this->paola)->json('id');
        $this->actingAs($this->sup)->postJson("/api/visitas/{$id2}/cancelar")->assertOk();
    }

    public function test_el_recordatorio_del_dia_le_llega_a_quien_la_tiene_que_hacer(): void
    {
        Schema::create('citas', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('asesor_id'); $t->string('estado'); $t->date('fecha_cita')->nullable();
            $t->string('nombre_cliente')->nullable(); $t->string('hora')->nullable(); $t->string('motivo')->nullable(); $t->timestamps();
        });
        $this->asignar($this->paola, ['fecha' => '2026-11-30', 'hora' => '16:00']);
        $this->asignar($this->paola, ['fecha' => null]);          // sin fecha: no se recuerda
        $cancelada = $this->asignar($this->paola, ['fecha' => '2026-11-30'])->json('id');
        $this->actingAs($this->paola)->postJson("/api/visitas/{$cancelada}/cancelar");
        DB::table('notificaciones')->delete();

        (new RecordatoriosCitas)->handle();

        $this->assertSame(['visita_recordatorio'], $this->avisos($this->henry));
        $this->assertStringContainsString('16:00', DB::table('notificaciones')->value('mensaje'));
    }
}
