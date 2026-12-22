<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Support\CalendarioNegocio;
use App\Support\PlantillasTaller;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pasos y días de fabricación por tipo de mueble (usuario, 2026-12-14).
 *
 * - Gestión guarda, por tipo, los pasos en orden y los días que tarda; un paso
 *   que no existe en Producción no se cuela.
 * - La fecha sugerida = días del mueble + espera del paso más cargado de su
 *   receta, en días abiertos; el mueble que más tarda manda.
 */
class PlantillasTallerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamps();
        });
        Schema::create('configuracion', function (Blueprint $t) {
            $t->string('clave')->primary(); $t->text('valor');
        });
        Schema::create('tipos_proceso', function (Blueprint $t) {
            $t->id(); $t->string('clave'); $t->string('nombre'); $t->string('descripcion')->nullable();
            $t->string('color')->nullable(); $t->integer('orden')->default(0); $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->string('estado'); $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->timestamp('devuelto_en')->nullable(); $t->timestamps();
        });
        Schema::create('produccion', function (Blueprint $t) {
            $t->id(); $t->string('estado'); $t->unsignedBigInteger('orden_item_id')->nullable(); $t->timestamps();
        });
        Schema::create('produccion_pasos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('produccion_id'); $t->string('tipo_proceso'); $t->string('estado');
            $t->integer('orden')->default(1);
            $t->timestamp('iniciado_at')->nullable(); $t->timestamp('completado_at')->nullable(); $t->timestamps();
        });

        foreach ([['esqueleto', 'Esqueleto'], ['tapizado', 'Tapizado'], ['lijado', 'Lijado'], ['laca', 'Laca']] as $i => [$c, $n]) {
            DB::table('tipos_proceso')->insert(['clave' => $c, 'nombre' => $n, 'orden' => $i]);
        }
        CalendarioNegocio::olvidar();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_guarda_pasos_en_orden_y_quita_los_que_no_existen(): void
    {
        $out = PlantillasTaller::definir([
            'sofas'     => ['pasos' => ['esqueleto', 'tapizado', 'pintura_inventada', 'tapizado'], 'dias' => 15],
            'comedores' => ['pasos' => [], 'dias' => null],
            'camas'     => ['pasos' => ['lijado'], 'dias' => 999],
        ]);

        $this->assertSame(['esqueleto', 'tapizado'], $out['sofas']['pasos']);
        $this->assertSame(15, $out['sofas']['dias']);
        $this->assertArrayNotHasKey('comedores', $out);   // vacío: no se guarda
        $this->assertNull($out['camas']['dias']);          // fuera de rango
        $this->assertSame($out, PlantillasTaller::todas());
    }

    public function test_la_fecha_sugerida_salta_los_dias_cerrados_y_suma_la_espera(): void
    {
        Carbon::setTestNow('2026-12-11 15:00:00'); // viernes
        PlantillasTaller::definir([
            'sofas'     => ['pasos' => ['esqueleto', 'tapizado'], 'dias' => 3],
            'comedores' => ['pasos' => ['lijado', 'laca'], 'dias' => 1],
        ]);

        // Sin horario cargado: domingos y festivos cerrados.
        // 3 días abiertos desde el sábado 12: sáb 12, lun 14, mar 15.
        $s = PlantillasTaller::fechaSugerida(['sofas'], []);
        $this->assertSame('2026-12-15', $s['fecha']);
        $this->assertSame(0, $s['dias_espera']);

        // Con 1,5 días de espera en Tapizado → 2 más: mié 16, jue 17.
        $s = PlantillasTaller::fechaSugerida(['sofas', 'comedores'], ['tapizado' => 1.5, 'laca' => 0.5]);
        $this->assertSame('2026-12-17', $s['fecha']);
        $this->assertSame('sofas', $s['tipo']);
        $this->assertSame('Tapizado', $s['paso_mas_cargado']);

        $this->assertNull(PlantillasTaller::fechaSugerida(['camas'], []));
    }

    /** 2026-12-14: "hay 4 esqueletos listos" → no se cuentan los pasos que ya traen. */
    public function test_los_prefabricados_quitan_los_pasos_que_ya_estan_hechos(): void
    {
        Carbon::setTestNow('2026-12-11 15:00:00'); // viernes
        PrefabricadosTest::crearTablasPrefabricados();
        Schema::create('productos', fn (Blueprint $t) => $t->id());
        DB::table('productos')->insert(['id' => 7]);
        PlantillasTaller::definir(['sofas' => ['pasos' => ['esqueleto', 'tapizado', 'lijado', 'laca'], 'dias' => 8]]);
        $fila = DB::table('prefabricados')->insertGetId(['nombre' => 'Sofá Roma', 'medida' => '2.00', 'etapa' => 'tapizado', 'cantidad' => 4]);
        DB::table('prefabricado_producto')->insert(['prefabricado_id' => $fila, 'producto_id' => 7]);

        // Sin prefabricados: 8 días.
        $this->assertSame(8, PlantillasTaller::fechaSugerida(['sofas'], [])['dias_fabricacion']);

        // Hay 4 hasta Tapizado: quedan 2 de 4 pasos → 4 días, sin la espera de Tapizado.
        $m = PlantillasTaller::conPrefabricados([['tipo' => 'sofas', 'producto_id' => 7, 'medida' => '2,00', 'cantidad' => 2]]);
        $s = PlantillasTaller::fechaSugerida($m, ['tapizado' => 5, 'laca' => 1]);
        $this->assertSame(4, $s['dias_fabricacion']);
        $this->assertSame('Laca', $s['paso_mas_cargado']);
        $this->assertSame(['hay' => 4, 'hasta' => 'Tapizado', 'pasos_hechos' => 2, 'de' => 4], $s['con_prefabricado']);

        // Piden más de los que hay: se cuenta todo.
        $m = PlantillasTaller::conPrefabricados([['tipo' => 'sofas', 'producto_id' => 7, 'medida' => '2.00', 'cantidad' => 5]]);
        $this->assertSame(8, PlantillasTaller::fechaSugerida($m, [])['dias_fabricacion']);
    }

    public function test_la_espera_sale_del_ritmo_de_las_ultimas_semanas(): void
    {
        Carbon::setTestNow('2026-12-11 15:00:00');
        DB::table('ordenes')->insert([['id' => 1, 'estado' => 'en_produccion'], ['id' => 2, 'estado' => 'cancelada']]);
        DB::table('orden_items')->insert([['id' => 1, 'orden_id' => 1], ['id' => 2, 'orden_id' => 2]]);
        DB::table('produccion')->insert([
            ['id' => 1, 'estado' => 'en_proceso', 'orden_item_id' => 1],
            ['id' => 2, 'estado' => 'en_proceso', 'orden_item_id' => null],   // Reserva: cuenta
            ['id' => 3, 'estado' => 'en_proceso', 'orden_item_id' => 2],      // orden cancelada: no
        ]);
        foreach ([1, 2, 3] as $p) {
            DB::table('produccion_pasos')->insert(['produccion_id' => $p, 'tipo_proceso' => 'tapizado', 'estado' => 'pendiente']);
        }
        // 14 tapizados en 28 días = 0,5 por día → 2 en cola = 4 días.
        for ($i = 0; $i < 14; $i++) {
            DB::table('produccion_pasos')->insert(['produccion_id' => 9, 'tipo_proceso' => 'tapizado', 'estado' => 'completado',
                'completado_at' => now()->subDays($i + 1)]);
        }

        $this->assertSame(['tapizado' => 4.0], PlantillasTaller::esperaPorPaso());
    }

    public function test_la_pantalla_pide_la_fecha_sugerida(): void
    {
        Carbon::setTestNow('2026-12-11 15:00:00');
        PlantillasTaller::definir(['sofas' => ['pasos' => ['esqueleto'], 'dias' => 3]]);
        $u = Usuario::create(['nombre' => 'Ana', 'rol' => 'vendedor', 'activo' => true]);

        $this->actingAs($u, 'sanctum')
            ->getJson('/api/calendario/fecha-sugerida?tipos[]=sofas&tipos[]=mesas')
            ->assertOk()
            ->assertJsonPath('sugerida.fecha', '2026-12-15')
            ->assertJsonPath('sugerida.dias_fabricacion', 3);
    }

    /** Fase 2 paso 5 (2026-12-22): la capacidad puesta en Gestión manda sobre el ritmo real. */
    public function test_la_capacidad_ajustada_cambia_la_espera(): void
    {
        Carbon::setTestNow('2026-12-11 15:00:00');
        DB::table('ordenes')->insert(['id' => 1, 'estado' => 'en_produccion']);
        DB::table('orden_items')->insert(['id' => 1, 'orden_id' => 1]);
        DB::table('produccion')->insert([['id' => 1, 'estado' => 'en_proceso', 'orden_item_id' => 1], ['id' => 2, 'estado' => 'en_proceso', 'orden_item_id' => null]]);
        foreach ([1, 2] as $p) {
            DB::table('produccion_pasos')->insert(['produccion_id' => $p, 'tipo_proceso' => 'tapizado', 'estado' => 'pendiente']);
        }
        for ($i = 0; $i < 14; $i++) {   // 14 en 28 días = 3,5 por semana → 2 en cola = 4 días
            DB::table('produccion_pasos')->insert(['produccion_id' => 9, 'tipo_proceso' => 'tapizado', 'estado' => 'completado',
                'completado_at' => now()->subDays($i + 1)]);
        }
        $this->assertSame(['tapizado' => 4.0], PlantillasTaller::esperaPorPaso());

        // Se contrató otro tapicero: 7 por semana → 2 días. Un paso inventado no se guarda.
        $this->assertSame(['tapizado' => 7.0], PlantillasTaller::definirCapacidad(['tapizado' => 7, 'pintura' => 3, 'laca' => 0]));
        $this->assertSame(['tapizado' => 2.0], PlantillasTaller::esperaPorPaso());

        $tap = collect(PlantillasTaller::capacidad())->firstWhere('clave', 'tapizado');
        $this->assertSame(['clave' => 'tapizado', 'nombre' => 'Tapizado', 'carga' => 2, 'real' => 3.5, 'ajustada' => 7.0, 'espera_dias' => 2.0], $tap);
        $this->assertSame(['esqueleto', 'tapizado', 'lijado', 'laca'], array_column(PlantillasTaller::capacidad(), 'clave'));
    }

    public function test_solo_un_supervisor_ajusta_la_capacidad(): void
    {
        // veProduccion() mira a qué pasos está apuntado el vendedor.
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('tipo_proceso_id'); $t->string('linea')->default('ambas');
        });
        $v = Usuario::create(['nombre' => 'Ana', 'rol' => 'vendedor', 'activo' => true]);
        $s = Usuario::create(['nombre' => 'Sup', 'rol' => 'supervisor', 'activo' => true]);
        $cuerpo = ['capacidad' => ['tapizado' => 5, 'laca' => null]];

        $this->actingAs($v, 'sanctum')->getJson('/api/taller/capacidad')->assertForbidden();
        $this->actingAs($v, 'sanctum')->putJson('/api/taller/capacidad', $cuerpo)->assertForbidden();
        $this->actingAs($s, 'sanctum')->putJson('/api/taller/capacidad', $cuerpo)
            ->assertOk()
            ->assertJsonPath('puede_editar', true)
            ->assertJsonPath('pasos.1.ajustada', 5);
        $this->actingAs($s, 'sanctum')->getJson('/api/taller/capacidad')->assertOk()->assertJsonCount(4, 'pasos');
    }

    public function test_solo_un_supervisor_cambia_las_plantillas(): void
    {
        $v = Usuario::create(['nombre' => 'Ana', 'rol' => 'vendedor', 'activo' => true]);
        $s = Usuario::create(['nombre' => 'Sup', 'rol' => 'supervisor', 'activo' => true]);
        $cuerpo = ['plantillas_taller' => ['sofas' => ['pasos' => ['esqueleto'], 'dias' => 10]]];

        $this->actingAs($v, 'sanctum')->patchJson('/api/ajustes-sistema', $cuerpo)->assertForbidden();
        $this->actingAs($s, 'sanctum')->patchJson('/api/ajustes-sistema', $cuerpo)
            ->assertOk()
            ->assertJsonPath('plantillas_taller.sofas.dias', 10);
    }
}
