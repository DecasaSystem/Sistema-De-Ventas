<?php

namespace Tests\Feature;

use App\Models\Produccion;
use App\Models\ProduccionPaso;
use App\Models\Producto;
use App\Models\ProgramacionProduccion;
use App\Models\Usuario;
use App\Support\Esquema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Programación de producción (usuario, 2026-12-22): desde Producir, con el
 * mismo formulario, se programa qué se fabrica ese día o esa semana, cuántos y
 * quién hace cada paso. La pieza queda pendiente (con la tela apartada) y
 * arranca sola el día que le toca.
 *
 * El esquema se monta a mano, como en ProducirParaReservaTest.
 */
class ProgramacionProduccionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Martes 2 de febrero de 2027 al mediodía en Bogotá: la semana va del
        // lunes 1 al sábado 6 y el domingo 7 no se abre.
        $this->travelTo(\Carbon\Carbon::parse('2027-02-02 17:00:00', 'UTC'));

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('gestiona_produccion')->default(false); $t->boolean('acceso_produccion')->default(false);
            $t->boolean('ve_todas_ordenes')->default(true); $t->boolean('apto_produccion')->default(false);
            $t->boolean('no_usa_programa')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('comisiones_compartidas')->default(false);
            $t->boolean('es_fabrica')->default(false);
        });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('categoria')->nullable();
            $t->decimal('precio_base', 12, 2)->default(0); $t->string('foto_url')->nullable();
            $t->boolean('es_tapizado')->default(false); $t->boolean('tiene_tallas')->default(false);
            $t->boolean('activo')->default(true); $t->timestamp('created_at')->nullable();
        });
        Schema::create('producto_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->string('marca', 100)->nullable();
            $t->string('marca_tela', 100)->nullable(); $t->string('nombre_color', 100)->nullable();
            $t->string('medida', 50)->nullable(); $t->decimal('precio_variante', 12, 2)->nullable();
            $t->string('foto_url', 500)->nullable(); $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            $t->integer('stock_minimo')->default(0);
        });
        Schema::create('produccion', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_item_id')->nullable();
            $t->string('destino')->default('orden');
            $t->unsignedBigInteger('producto_id')->nullable(); $t->unsignedBigInteger('variante_id')->nullable();
            $t->unsignedBigInteger('combo_config_id')->nullable(); $t->string('variante_detalle')->nullable();
            $t->unsignedInteger('cantidad')->default(1); $t->json('specs')->nullable();
            $t->unsignedBigInteger('creado_por')->nullable(); $t->timestamp('depositado_at')->nullable();
            $t->date('fecha_inicio')->nullable(); $t->date('fecha_compromiso')->nullable();
            $t->date('fecha_real')->nullable();
            $t->string('estado')->default('pendiente'); $t->text('motivo_retraso')->nullable();
            $t->unsignedBigInteger('despachado_por')->nullable();
            $t->unsignedBigInteger('programacion_id')->nullable(); $t->date('programada_para')->nullable();
            $t->json('plan')->nullable();
        });
        Schema::create('programaciones_produccion', function (Blueprint $t) {
            $t->id(); $t->date('desde'); $t->date('hasta'); $t->string('nombre', 120)->nullable();
            $t->text('notas')->nullable(); $t->unsignedBigInteger('creado_por')->nullable(); $t->timestamps();
        });
        Schema::create('produccion_pasos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('produccion_id'); $t->string('tipo_proceso');
            $t->string('linea')->default('normal');
            $t->unsignedTinyInteger('orden')->default(1); $t->string('estado')->default('pendiente');
            $t->timestamp('iniciado_at')->nullable(); $t->timestamp('completado_at')->nullable();
            $t->unsignedBigInteger('completado_por')->nullable(); $t->json('trabajadores')->nullable();
            $t->unsignedTinyInteger('rechazos')->default(0); $t->text('ultimo_rechazo')->nullable();
            $t->unsignedBigInteger('rechazado_por_id')->nullable(); $t->timestamp('rechazado_at')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('tipo_proceso_id');
            $t->string('linea')->default('ambas');
        });
        Schema::create('configuracion', function (Blueprint $t) {
            $t->string('clave')->primary(); $t->text('valor');
        });
        Schema::create('tipos_proceso', function (Blueprint $t) {
            $t->id(); $t->string('clave'); $t->string('nombre'); $t->boolean('activo')->default(true);
            $t->unsignedTinyInteger('orden')->default(1); $t->string('descripcion')->nullable();
        });
        Schema::create('paso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('paso_id'); $t->unsignedBigInteger('usuario_id');
            $t->unsignedBigInteger('asignado_por')->nullable(); $t->timestamp('asignado_at')->nullable();
            $t->decimal('horas', 8, 2)->nullable(); $t->unsignedTinyInteger('calidad')->nullable();
            $t->string('comentario', 300)->nullable();
            $t->unsignedBigInteger('calificado_por')->nullable(); $t->timestamp('calificado_at')->nullable();
            $t->timestamps();
            $t->unique(['paso_id', 'usuario_id']);
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo'); $t->string('titulo');
            $t->text('mensaje'); $t->boolean('leida')->default(false); $t->boolean('urgente')->default(false);
            $t->json('datos')->nullable(); $t->timestamps();
        });
        // La capacidad del taller mira lo que está en curso de las órdenes abiertas.
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->string('estado')->default('pendiente_anticipo');
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->timestamp('devuelto_en')->nullable();
        });
        Schema::create('orden_fijadas', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id');
        });
        Esquema::olvidar();

        DB::table('tiendas')->insert(['id' => 1, 'nombre' => 'Fábrica', 'es_fabrica' => true]);
        DB::table('tipos_proceso')->insert([
            ['id' => 1, 'clave' => 'ebanisteria', 'nombre' => 'Ebanistería', 'activo' => true, 'orden' => 1],
            ['id' => 2, 'clave' => 'tapizado',    'nombre' => 'Tapizado',    'activo' => true, 'orden' => 2],
            ['id' => 3, 'clave' => 'despacho',    'nombre' => 'Despacho',    'activo' => true, 'orden' => 3],
        ]);
    }

    private function jefe(): Usuario
    {
        return Usuario::create(['nombre' => 'Jefa', 'email' => uniqid() . '@d.com', 'password' => 'x', 'rol' => 'supervisor',
                                'gestiona_produccion' => true, 'acceso_produccion' => true, 'created_at' => now()]);
    }

    private function trabajador(string $nombre, array $procesos, bool $usaElPrograma = true): Usuario
    {
        $u = Usuario::create(['nombre' => $nombre, 'email' => uniqid() . '@d.com', 'password' => 'x', 'rol' => 'trabajador',
                              'apto_produccion' => true, 'no_usa_programa' => ! $usaElPrograma, 'created_at' => now()]);
        foreach ($procesos as $id) {
            DB::table('proceso_trabajadores')->insert(['usuario_id' => $u->id, 'tipo_proceso_id' => $id]);
        }
        return $u;
    }

    private function producto(): Producto
    {
        return Producto::create(['nombre' => 'Sofá Mónaco', 'categoria' => 'sofas', 'precio_base' => 1500000]);
    }

    private function programar(Usuario $quien, array $programar, array $mas = [])
    {
        return $this->actingAs($quien)->postJson('/api/produccion/producir', array_merge([
            'modo'        => 'catalogo',
            'producto_id' => $mas['producto_id'] ?? $this->producto()->id,
            'cantidad'    => 2,
            'pasos'       => [
                ['tipo_proceso' => 'ebanisteria', 'orden' => 1],
                ['tipo_proceso' => 'tapizado', 'orden' => 2],
            ],
            'programar'   => $programar,
        ], $mas));
    }

    public function test_programar_para_otro_dia_deja_la_pieza_esperando_sin_pasos(): void
    {
        $jefe   = $this->jefe();
        $juan   = $this->trabajador('Juan', [1]);
        $pedro  = $this->trabajador('Pedro', [2], usaElPrograma: false);

        $resp = $this->programar($jefe, ['desde' => '2027-02-01', 'hasta' => '2027-02-06', 'arranca_el' => '2027-02-04'], [
            'asignados' => ['ebanisteria' => [$juan->id], 'tapizado' => [$pedro->id], 'despacho' => [$juan->id]],
        ])->assertStatus(201)->json();

        $p = Produccion::find($resp['id']);
        $this->assertSame('pendiente', $p->estado);
        $this->assertSame('2027-02-04', $p->programada_para->toDateString());
        $this->assertSame('2027-02-04', $p->fecha_inicio->toDateString());
        $this->assertTrue($p->esperaSuDia());
        $this->assertSame(0, ProduccionPaso::where('produccion_id', $p->id)->count());
        // Solo los pasos que lleva: "despacho" no estaba en los pasos.
        $this->assertSame(['ebanisteria' => [$juan->id], 'tapizado' => [$pedro->id]], $p->plan['asignados']);

        $prog = ProgramacionProduccion::find($p->programacion_id);
        $this->assertSame('2027-02-01', $prog->desde->toDateString());
        $this->assertSame('2027-02-06', $prog->hasta->toDateString());

        // A Juan le llega lo que le toca; a Pedro no (no entra al programa).
        $this->assertSame(1, DB::table('notificaciones')->where('tipo', 'produccion_programada')->where('usuario_id', $juan->id)->count());
        $this->assertSame(0, DB::table('notificaciones')->where('usuario_id', $pedro->id)->count());
        // El taller no recibe "entró al taller" todavía.
        $this->assertSame(0, DB::table('notificaciones')->where('tipo', 'en_produccion')->count());
    }

    public function test_el_dia_que_toca_arranca_sola_con_los_asignados_en_cada_paso(): void
    {
        $jefe  = $this->jefe();
        $juan  = $this->trabajador('Juan', [1]);
        $pedro = $this->trabajador('Pedro', [2]);

        $id = $this->programar($jefe, ['desde' => '2027-02-04'], [
            'asignados' => ['ebanisteria' => [$juan->id], 'tapizado' => [$pedro->id, $juan->id]],
        ])->assertStatus(201)->json('id');

        // El miércoles todavía no.
        $this->travelTo(\Carbon\Carbon::parse('2027-02-03 15:00:00', 'UTC'));
        $this->artisan('produccion:arrancar-programadas')->assertSuccessful();
        $this->assertSame('pendiente', Produccion::find($id)->estado);

        // El jueves arranca.
        $this->travelTo(\Carbon\Carbon::parse('2027-02-04 12:00:00', 'UTC'));
        $this->artisan('produccion:arrancar-programadas')->assertSuccessful();

        $p = Produccion::find($id);
        $this->assertSame('en_proceso', $p->estado);
        $this->assertFalse($p->esperaSuDia());
        $this->assertSame('2027-02-04', $p->fecha_inicio->toDateString());

        $eba = ProduccionPaso::where('produccion_id', $id)->where('tipo_proceso', 'ebanisteria')->first();
        $tap = ProduccionPaso::where('produccion_id', $id)->where('tipo_proceso', 'tapizado')->first();
        $this->assertSame('en_proceso', $eba->estado);
        $this->assertSame([$juan->id], DB::table('paso_trabajadores')->where('paso_id', $eba->id)->pluck('usuario_id')->map('intval')->all());
        $this->assertEqualsCanonicalizing([$pedro->id, $juan->id], DB::table('paso_trabajadores')->where('paso_id', $tap->id)->pluck('usuario_id')->map('intval')->all());
        // Para la Reserva: sin despacho.
        $this->assertSame(0, ProduccionPaso::where('produccion_id', $id)->where('tipo_proceso', 'despacho')->count());

        // Correr otra vez no repite nada.
        $this->artisan('produccion:arrancar-programadas')->assertSuccessful();
        $this->assertSame(2, ProduccionPaso::where('produccion_id', $id)->count());
        // Un solo aviso a los supervisores por la programación, no uno por pieza.
        $this->assertSame(1, DB::table('notificaciones')->where('tipo', 'produccion_programada')->where('titulo', 'like', 'Arrancó lo programado%')->count());
    }

    public function test_programada_para_hoy_arranca_de_una_y_queda_en_la_programacion(): void
    {
        $juan = $this->trabajador('Juan', [1]);
        $resp = $this->programar($this->jefe(), ['desde' => '2027-02-02'], [
            'asignados' => ['ebanisteria' => [$juan->id]],
        ])->assertStatus(201)->json();

        $p = Produccion::find($resp['id']);
        $this->assertSame('en_proceso', $p->estado);
        $this->assertNotNull($p->programacion_id);
        $this->assertFalse($p->esperaSuDia());
        $paso = ProduccionPaso::where('produccion_id', $p->id)->where('orden', 1)->first();
        $this->assertSame(1, DB::table('paso_trabajadores')->where('paso_id', $paso->id)->where('usuario_id', $juan->id)->count());
    }

    public function test_producir_ya_tambien_deja_a_los_asignados_en_sus_pasos(): void
    {
        $juan = $this->trabajador('Juan', [1]);
        $id = $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
            'modo' => 'catalogo', 'producto_id' => $this->producto()->id, 'cantidad' => 1,
            'pasos' => [['tipo_proceso' => 'ebanisteria', 'orden' => 1]],
            'asignados' => ['ebanisteria' => [$juan->id]],
        ])->assertStatus(201)->json('id');

        $paso = ProduccionPaso::where('produccion_id', $id)->first();
        $this->assertSame(1, DB::table('paso_trabajadores')->where('paso_id', $paso->id)->where('usuario_id', $juan->id)->count());
    }

    public function test_no_se_programa_en_el_pasado_ni_fuera_de_la_programacion(): void
    {
        $jefe = $this->jefe();
        $this->programar($jefe, ['desde' => '2027-02-01'])->assertStatus(422);
        $this->programar($jefe, ['desde' => '2027-02-03', 'hasta' => '2027-02-05', 'arranca_el' => '2027-02-08'])->assertStatus(422);
        $this->assertSame(0, Produccion::count());
        $this->assertSame(0, ProgramacionProduccion::count());
    }

    public function test_un_dia_cerrado_pregunta_y_se_puede_programar_igual(): void
    {
        $jefe = $this->jefe();
        $this->programar($jefe, ['desde' => '2027-02-07'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['dia_cerrado']);

        $this->programar($jefe, ['desde' => '2027-02-07'], ['aunque_este_cerrado' => true])->assertStatus(201);
    }

    public function test_se_agrega_a_una_programacion_que_ya_existe(): void
    {
        $jefe = $this->jefe();
        $progId = Produccion::find($this->programar($jefe, ['desde' => '2027-02-01', 'hasta' => '2027-02-06', 'arranca_el' => '2027-02-03'])->json('id'))->programacion_id;

        $id2 = $this->programar($jefe, ['programacion_id' => $progId, 'arranca_el' => '2027-02-05'])->assertStatus(201)->json('id');
        $this->assertSame($progId, Produccion::find($id2)->programacion_id);
        $this->assertSame(1, ProgramacionProduccion::count());

        $lista = $this->actingAs($jefe)->getJson('/api/produccion/programaciones?desde=2027-02-01&hasta=2027-02-07')
            ->assertOk()->json('programaciones');
        $this->assertCount(1, $lista);
        $this->assertSame(2, $lista[0]['productos']);
        $this->assertSame(4, $lista[0]['unidades']);
        $this->assertSame(2, $lista[0]['esperando']);

        $abiertas = $this->actingAs($jefe)->getJson('/api/produccion/programaciones?abiertas=1')->assertOk()->json();
        $this->assertSame($progId, $abiertas[0]['id']);
    }

    public function test_arrancar_ya_cambiar_y_quitar(): void
    {
        $jefe = $this->jefe();
        $juan = $this->trabajador('Juan', [1]);
        $id1 = $this->programar($jefe, ['desde' => '2027-02-01', 'hasta' => '2027-02-06', 'arranca_el' => '2027-02-05'])->json('id');
        $progId = Produccion::find($id1)->programacion_id;
        $id2 = $this->programar($jefe, ['programacion_id' => $progId, 'arranca_el' => '2027-02-05'])->json('id');

        // Cambiar el día y a quién se le asigna.
        $this->actingAs($jefe)->patchJson("/api/produccion/{$id1}/programa", [
            'arranca_el' => '2027-02-04', 'asignados' => ['ebanisteria' => [$juan->id]],
        ])->assertOk();
        $p1 = Produccion::find($id1);
        $this->assertSame('2027-02-04', $p1->programada_para->toDateString());
        $this->assertSame([$juan->id], $p1->plan['asignados']['ebanisteria']);

        // Arrancar ya.
        $this->actingAs($jefe)->postJson("/api/produccion/{$id1}/arrancar-programada")->assertOk()->assertJsonPath('arrancada', true);
        $this->assertSame('en_proceso', Produccion::find($id1)->estado);
        $paso = ProduccionPaso::where('produccion_id', $id1)->where('orden', 1)->first();
        $this->assertSame(1, DB::table('paso_trabajadores')->where('paso_id', $paso->id)->count());

        // Quitar la programación: cancela lo que espera y, como algo ya arrancó, se queda.
        $this->actingAs($jefe)->deleteJson("/api/produccion/programaciones/{$progId}")->assertOk()
            ->assertJsonPath('canceladas', 1)->assertJsonPath('borrada', false);
        $this->assertSame('cancelado', Produccion::find($id2)->estado);
        $this->assertSame('en_proceso', Produccion::find($id1)->estado);
    }

    public function test_correr_la_programacion_mueve_lo_que_espera(): void
    {
        $jefe = $this->jefe();
        $id = $this->programar($jefe, ['desde' => '2027-02-03', 'hasta' => '2027-02-06', 'arranca_el' => '2027-02-04'])->json('id');
        $progId = Produccion::find($id)->programacion_id;

        // Una semana después.
        $this->actingAs($jefe)->patchJson("/api/produccion/programaciones/{$progId}", [
            'desde' => '2027-02-10', 'hasta' => '2027-02-13',
        ])->assertOk();

        $this->assertSame('2027-02-11', Produccion::find($id)->programada_para->toDateString());
    }

    public function test_la_hoja_para_el_taller_sale_en_pdf(): void
    {
        $jefe = $this->jefe();
        $juan = $this->trabajador('Juan', [1]);
        $id = $this->programar($jefe, [
            'desde' => '2027-02-01', 'hasta' => '2027-02-06', 'arranca_el' => '2027-02-04', 'notas' => 'Primero lo de la feria',
        ], ['asignados' => ['ebanisteria' => [$juan->id]]])->json('id');
        $progId = Produccion::find($id)->programacion_id;

        $r = $this->actingAs($jefe)->get("/api/produccion/programaciones/{$progId}/pdf");
        // El PDF deja el reloj en 120 s; en la suite completa mataría a las pruebas siguientes.
        set_time_limit(0);
        $r->assertOk();
        $this->assertStringStartsWith('%PDF', $r->getContent());
    }

    public function test_quien_no_gestiona_el_taller_no_programa(): void
    {
        $mira = Usuario::create(['nombre' => 'M', 'email' => 'm@d.com', 'password' => 'x', 'rol' => 'trabajador',
                                 'acceso_produccion' => true, 'created_at' => now()]);
        $this->programar($mira, ['desde' => '2027-02-04'])->assertStatus(403);
        $this->actingAs($mira)->getJson('/api/produccion/programaciones')->assertOk();
    }
}
