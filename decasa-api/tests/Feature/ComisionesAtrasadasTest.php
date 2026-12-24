<?php

namespace Tests\Feature;

use App\Http\Controllers\ComisionController;
use App\Models\Comision;
use App\Models\Orden;
use App\Models\TiendaAsesor;
use App\Models\TiendaReemplazo;
use App\Models\Usuario;
use App\Services\AnticiposComision;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Cuando el pago se atrasa y se juntan dos meses.
 *
 * El caso: El Edén (mensual, meta de 10M) con Juan solo en el equipo y un
 * anticipo de $200.000 al mes. Septiembre no se pagó el 20 de octubre; el 21
 * de noviembre ya toca octubre. Septiembre tiene que verse, ir primero y
 * descontar su propio anticipo, no el de octubre.
 */
class ComisionesAtrasadasTest extends TestCase
{
    private const EDEN = 1;
    private const JUAN = 1, JEFE = 50;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('acceso_comisiones')->default(false); $t->boolean('independiente')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('activa')->default(true);
            $t->string('comision_periodicidad')->default('mensual');
            $t->boolean('comisiones_compartidas')->default(false);
        });
        Schema::create('metas_tienda', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->char('mes', 7);
            $t->decimal('meta', 15, 2)->default(0); $t->unsignedInteger('divisor_asesores')->default(1);
            $t->timestamps();
        });
        Schema::create('tienda_asesores_comision', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->char('mes', 7);
            $t->unsignedBigInteger('vendedor_id'); $t->timestamps();
        });
        Schema::create('tienda_reemplazos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->string('tipo')->default('reemplazo');
            $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('reemplaza_a_id')->nullable();
            $t->date('desde'); $t->date('hasta')->nullable();
            $t->string('nota')->nullable(); $t->timestamps();
        });
        Schema::create('comisiones', function (Blueprint $t) {
            $t->id(); $t->string('clave_unica')->nullable()->unique(); $t->unsignedInteger('complemento')->default(0); $t->unique(['orden_id', 'vendedor_id', 'complemento']); $t->string('forma_pago_pagada')->nullable();
            $t->unsignedBigInteger('orden_id')->nullable(); $t->unsignedBigInteger('vendedor_id');
            $t->unsignedBigInteger('tienda_id')->nullable(); $t->string('origen')->default('venta');
            $t->char('mes_venta', 7); $t->decimal('valor_orden', 15, 2)->default(0);
            $t->date('fecha_venta')->nullable(); $t->date('fecha_disponible')->nullable();
            $t->string('estado')->default('pendiente'); $t->decimal('monto_comision', 15, 2)->nullable();
            $t->timestamp('fecha_pago')->nullable(); $t->unsignedBigInteger('pagada_por')->nullable();
            $t->boolean('notificado_lista')->default(false); $t->timestamps();
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id')->nullable(); $t->unsignedBigInteger('vendedor_id')->nullable();
            $t->unsignedBigInteger('tienda_abonada_id')->nullable(); $t->unsignedBigInteger('covendedor_id')->nullable();
            $t->unsignedBigInteger('cliente_id')->nullable();
            $t->boolean('es_compartida')->default(false);
            $t->string('estado')->default('entregado'); $t->decimal('valor_total', 15, 2)->default(0);
            $t->decimal('descuento_total', 15, 2)->default(0);
            $t->decimal('descuento_condicionado', 15, 2)->default(0);
            $t->timestamp('descuento_condicionado_revertido_at')->nullable();
            $t->unsignedInteger('numero_orden')->nullable(); $t->string('serie')->nullable();
            $t->unsignedInteger('serie_numero')->nullable();
            $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->boolean('es_restauracion')->default(false);
            $t->decimal('precio_unitario', 15, 2)->default(0); $t->integer('cantidad')->default(1);
        });
        Schema::create('pagos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->decimal('monto', 15, 2)->default(0);
            $t->string('metodo')->nullable(); $t->string('tipo')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('clientes', function (Blueprint $t) { $t->id(); $t->string('nombre'); });
        Schema::create('tienda_trimestres', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->char('trimestre', 7);
            $t->decimal('deficit_inicial', 15, 2)->default(0); $t->decimal('pool_bruto', 15, 2)->default(0);
            $t->decimal('pool_pagado', 15, 2)->default(0); $t->decimal('deficit_final', 15, 2)->default(0);
            $t->timestamp('cerrado_at')->nullable(); $t->timestamps();
        });
        Schema::create('comision_anticipos_config', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('vendedor_id'); $t->char('desde_mes', 7);
            $t->decimal('monto', 15, 2)->default(0); $t->boolean('activo')->default(true);
            $t->unsignedBigInteger('creado_por')->nullable(); $t->timestamps();
            $t->unique(['vendedor_id', 'desde_mes']);
        });
        Schema::create('comision_anticipos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('vendedor_id'); $t->string('tipo'); $t->char('mes', 7);
            $t->decimal('monto', 15, 2); $t->string('clave')->nullable()->unique();
            $t->unsignedBigInteger('comision_id')->nullable(); $t->boolean('editado_a_mano')->default(false);
            $t->string('nota')->nullable(); $t->unsignedBigInteger('creado_por')->nullable(); $t->timestamps();
        });
        AnticiposComision::olvidarEsquema();
        \Illuminate\Support\Facades\Queue::fake();
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo', 50);
            $t->string('titulo', 200); $t->string('mensaje', 500); $t->boolean('leida')->default(false);
            $t->boolean('urgente')->default(false); $t->json('datos')->nullable(); $t->timestamps();
        });

        DB::table('tiendas')->insert(['id' => self::EDEN, 'nombre' => 'Decasa El Edén', 'comisiones_compartidas' => true]);
        foreach (['2026-09', '2026-10'] as $mes) {
            DB::table('metas_tienda')->insert([
                'tienda_id' => self::EDEN, 'mes' => $mes, 'meta' => 10_000_000,
                'divisor_asesores' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('tienda_asesores_comision')->insert([
                'tienda_id' => self::EDEN, 'mes' => $mes, 'vendedor_id' => self::JUAN,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('usuarios')->insert([
            ['id' => self::JUAN, 'nombre' => 'Juan', 'rol' => 'vendedor', 'acceso_comisiones' => false,
             'tienda_default_id' => self::EDEN, 'created_at' => now()],
            ['id' => self::JEFE, 'nombre' => 'Jefe', 'rol' => 'supervisor', 'acceso_comisiones' => true,
             'tienda_default_id' => null, 'created_at' => now()],
        ]);
        DB::table('comision_anticipos_config')->insert([
            'vendedor_id' => self::JUAN, 'desde_mes' => '2026-09', 'monto' => 200_000, 'activo' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        TiendaAsesor::olvidarCache();
        TiendaReemplazo::olvidarCache();
        $this->prestarleASqliteLoQueEsDeMysql();

        // Septiembre: 20M contra 10M → (10M ÷ 1,19) × 5 % = 420.168.
        // Octubre:    15M contra 10M → ( 5M ÷ 1,19) × 5 % = 210.084.
        $this->orden('2026-09-10', 20_000_000);
        $this->orden('2026-10-10', 15_000_000);

        // El 21 de noviembre: septiembre debía pagarse el 20 de octubre.
        $this->travelTo(Carbon::parse('2026-11-21 10:00', 'America/Bogota'));
        app(ComisionController::class)->ponerAlDia();
    }

    private function orden(string $fecha, float $valor): void
    {
        $orden = Orden::create(['tienda_id' => self::EDEN, 'vendedor_id' => self::JUAN,
            'estado' => 'entregado', 'valor_total' => $valor]);
        DB::table('ordenes')->where('id', $orden->id)->update(['created_at' => $fecha . ' 15:00:00']);
        DB::table('orden_items')->insert(['orden_id' => $orden->id, 'precio_unitario' => $valor]);
        DB::table('pagos')->insert(['orden_id' => $orden->id, 'monto' => $valor, 'metodo' => 'efectivo', 'created_at' => $fecha . ' 15:00:00']);

        ComisionController::crearParaOrden($orden->fresh());
    }

    private function jefe()
    {
        return $this->actingAs(Usuario::find(self::JEFE));
    }

    public function test_listas_trae_los_dos_meses_con_septiembre_primero_y_marcado_atrasado(): void
    {
        $r = $this->jefe()->getJson('/api/comisiones/por-pagar')->assertOk()->json();

        $this->assertSame('2026-10', $r['mes_que_toca']);
        $this->assertCount(1, $r['personas']);
        $juan = $r['personas'][0];
        $this->assertTrue($juan['atrasada']);
        $this->assertSame(['2026-09', '2026-10'], array_column($juan['bloques'], 'mes'));

        [$sep, $oct] = $juan['bloques'];
        $this->assertTrue($sep['atrasada']);
        $this->assertSame('2026-10-20', $sep['se_cobra_el']);
        $this->assertFalse($oct['atrasada']);
        $this->assertEqualsWithDelta(420_168, $sep['lista'], 2);
        $this->assertEqualsWithDelta(210_084, $oct['lista'], 2);

        // Cada mes descuenta su anticipo, no los dos el de septiembre.
        $this->assertEquals(200_000, $sep['se_descuenta']);
        $this->assertEquals(200_000, $oct['se_descuenta']);
        $this->assertEquals(400_000, $juan['se_descuenta']);
        $this->assertEqualsWithDelta(630_252 - 400_000, $juan['entregar'], 3);

        $this->assertSame('2026-09', $r['atrasados'][0]['mes']);
        $this->assertCount(1, $r['atrasados']);
    }

    public function test_un_solo_mes_si_se_pide(): void
    {
        $r = $this->jefe()->getJson('/api/comisiones/por-pagar?mes=2026-10')->assertOk()->json();

        $this->assertSame(['2026-10'], array_column($r['personas'][0]['bloques'], 'mes'));
    }

    public function test_pagar_octubre_con_septiembre_sin_pagar_se_frena(): void
    {
        $this->jefe()->postJson('/api/comisiones/pagar-listas', [
            'vendedor_id' => self::JUAN, 'mes' => '2026-10', 'tienda_id' => self::EDEN,
        ])->assertStatus(409)->assertJsonPath('meses_anteriores', ['2026-09']);

        $this->assertSame(0, Comision::where('estado', 'pagada')->count());

        // Pagado septiembre, octubre ya se puede pagar suelto.
        $this->jefe()->postJson('/api/comisiones/pagar-listas', [
            'vendedor_id' => self::JUAN, 'mes' => '2026-09', 'tienda_id' => self::EDEN,
        ])->assertOk();
        $this->jefe()->postJson('/api/comisiones/pagar-listas', [
            'vendedor_id' => self::JUAN, 'mes' => '2026-10', 'tienda_id' => self::EDEN,
        ])->assertOk();
    }

    public function test_pagar_los_dos_meses_va_del_mas_viejo_al_mas_nuevo_con_un_recibo_por_mes(): void
    {
        // Llegan al revés: igual se paga septiembre primero.
        $r = $this->jefe()->postJson('/api/comisiones/pagar-meses', [
            'vendedor_id' => self::JUAN,
            'bloques' => [['mes' => '2026-10', 'tienda_id' => self::EDEN], ['mes' => '2026-09', 'tienda_id' => self::EDEN]],
        ])->assertOk()->json();

        $this->assertSame(['2026-09', '2026-10'], array_column($r['recibos'], 'mes'));
        [$sep, $oct] = $r['recibos'];
        $this->assertEquals(200_000, $sep['anticipos_descontados']);
        $this->assertEquals(200_000, $oct['anticipos_descontados']);
        $this->assertEqualsWithDelta(220_168, $sep['neto'], 2);
        $this->assertEqualsWithDelta(10_084, $oct['neto'], 2);
        $this->assertEqualsWithDelta(230_252, $r['neto'], 3);
        $this->assertSame('Decasa El Edén', $sep['tienda_nombre']);

        // Debe lo de noviembre, que es de la comisión de noviembre.
        $this->assertEquals(0, AnticiposComision::debeHasta(self::JUAN, '2026-10'));
        $this->assertSame(0, Comision::where('estado', '!=', 'pagada')->where('mes_venta', '<=', '2026-10')
            ->where('valor_orden', '>', 0)->count());

        // Y ya no queda nada en Listas.
        $this->assertSame([], $this->jefe()->getJson('/api/comisiones/por-pagar')->json('personas'));
    }

    public function test_se_puede_pagar_solo_el_mes_mas_viejo_y_el_otro_queda_igual(): void
    {
        // El botón "Pagar solo septiembre" (dueño, 2026-10-23): un mes y luego el otro.
        $antes = $this->jefe()->getJson('/api/comisiones/por-pagar')->json('personas.0.bloques.1');

        $r = $this->jefe()->postJson('/api/comisiones/pagar-meses', [
            'vendedor_id' => self::JUAN, 'bloques' => [['mes' => '2026-09', 'tienda_id' => self::EDEN]],
        ])->assertOk()->json();

        $this->assertSame(['2026-09'], array_column($r['recibos'], 'mes'));
        $this->assertEquals(200_000, $r['recibos'][0]['anticipos_descontados']);
        $this->assertEqualsWithDelta(220_168, $r['neto'], 2);

        // Octubre sigue en Listas con lo mismo que mostraba antes, su anticipo incluido.
        $oct = $this->jefe()->getJson('/api/comisiones/por-pagar')->json('personas.0.bloques');
        $this->assertCount(1, $oct);
        $this->assertSame('2026-10', $oct[0]['mes']);
        $this->assertEquals($antes['lista'], $oct[0]['lista']);
        $this->assertEquals($antes['se_descuenta'], $oct[0]['se_descuenta']);
        $this->assertEquals($antes['entregar'], $oct[0]['entregar']);

        // Y después se paga octubre suelto.
        $this->jefe()->postJson('/api/comisiones/pagar-meses', [
            'vendedor_id' => self::JUAN, 'bloques' => [['mes' => '2026-10', 'tienda_id' => self::EDEN]],
        ])->assertOk()->assertJsonPath('recibos.0.mes', '2026-10');
        $this->assertSame([], $this->jefe()->getJson('/api/comisiones/por-pagar')->json('personas'));
    }

    public function test_pagar_meses_sin_el_mas_viejo_se_frena(): void
    {
        $this->jefe()->postJson('/api/comisiones/pagar-meses', [
            'vendedor_id' => self::JUAN, 'bloques' => [['mes' => '2026-10', 'tienda_id' => self::EDEN]],
        ])->assertStatus(409);

        $this->assertSame(0, Comision::where('estado', 'pagada')->count());
    }

    public function test_el_aviso_del_20_dice_lo_que_quedo_atrasado(): void
    {
        // La tarea de la mañana ya mandó el aviso: se borra para mirarlo de nuevo.
        DB::table('notificaciones')->delete();

        $this->travelTo(Carbon::parse('2026-11-20 07:00', 'America/Bogota'));
        $aviso = app(ComisionController::class)->avisarDiaDePago();

        $this->assertSame('2026-10', $aviso['mes']);
        $mensaje = DB::table('notificaciones')->value('mensaje');
        $this->assertStringContainsString('Además quedan sin pagar', $mensaje);
        $this->assertStringContainsString('septiembre de 2026', $mensaje);
    }

    // ── Abono: una parte de un mes que ya está listo ─────────────────────────
    //
    // El caso del dueño (2026-10-19): pasó el día de pago y a los vendedores
    // les dieron un abono, no todo. Septiembre: 420.168 de comisión y 200.000
    // de anticipo fijo → faltaban 220.168. Le dan 100.000 de abono.

    private function abonar(float $monto, string $mes = '2026-09')
    {
        return $this->jefe()->postJson('/api/comisiones/abonos', [
            'vendedor_id' => self::JUAN, 'mes' => $mes, 'monto' => $monto, 'nota' => 'Abono del 18 de octubre',
        ]);
    }

    public function test_un_abono_baja_lo_que_falta_en_listas_y_al_pagar_se_entrega_el_resto(): void
    {
        $this->abonar(100_000)->assertOk()->assertJsonPath('queda', 120_168);

        $sep = $this->jefe()->getJson('/api/comisiones/por-pagar')->json('personas.0.bloques.0');
        $this->assertEqualsWithDelta(420_168, $sep['lista'], 2);   // la comisión no cambia
        $this->assertEquals(300_000, $sep['se_descuenta']);        // anticipo + abono
        $this->assertEquals(100_000, $sep['abonos']);
        $this->assertEqualsWithDelta(120_168, $sep['entregar'], 2);

        // El anticipo fijo de septiembre sigue ahí: el abono no lo pisa, ni al revés.
        AnticiposComision::asegurarHasta('2026-11');
        $this->assertEquals([100_000, 200_000], DB::table('comision_anticipos')->where('tipo', 'anticipo')
            ->where('mes', '2026-09')->orderBy('monto')->pluck('monto')->map(fn ($m) => (float) $m)->all());

        $recibo = $this->jefe()->postJson('/api/comisiones/pagar-listas', [
            'vendedor_id' => self::JUAN, 'mes' => '2026-09', 'tienda_id' => self::EDEN,
        ])->assertOk()->json();
        $this->assertEqualsWithDelta(420_168, $recibo['monto'], 2);
        $this->assertEquals(300_000, $recibo['anticipos_descontados']);
        $this->assertEqualsWithDelta(120_168, $recibo['neto'], 2);

        // Octubre descuenta solo su anticipo: el abono era de septiembre.
        $oct = $this->jefe()->getJson('/api/comisiones/por-pagar')->json('personas.0.bloques.0');
        $this->assertSame('2026-10', $oct['mes']);
        $this->assertEquals(200_000, $oct['se_descuenta']);
        $this->assertEquals(0, $oct['abonos']);
    }

    public function test_el_comprobante_dice_cuales_anticipos_y_abonos_se_descuentan(): void
    {
        // Anticipo fijo de 200.000 en septiembre y octubre + abono de 100.000 en septiembre.
        $this->abonar(100_000)->assertOk();
        $con = $this->jefe()->getJson('/api/comisiones/por-pagar?detalle=1')->assertOk()->json('personas.0');

        $detalle = collect($con['anticipos_detalle']);
        $this->assertEquals(500_000, $detalle->sum('monto'), 'lo mismo que debe hasta octubre');
        $this->assertSame(1, $detalle->where('es_abono', true)->count());
        $this->assertSame('Abono del 18 de octubre', $detalle->firstWhere('es_abono', true)['nota']);
        $this->assertSame(['2026-09', '2026-09', '2026-10'], $detalle->pluck('mes')->all());

        // Pagado septiembre, lo descontado sale de los más viejos: queda solo octubre.
        $this->jefe()->postJson('/api/comisiones/pagar-listas', [
            'vendedor_id' => self::JUAN, 'mes' => '2026-09', 'tienda_id' => self::EDEN,
        ])->assertOk();
        $despues = collect($this->jefe()->getJson('/api/comisiones/por-pagar?detalle=1')->json('personas.0.anticipos_detalle'));
        $this->assertSame(['2026-10'], $despues->pluck('mes')->all());
        $this->assertEquals(200_000, $despues->sum('monto'));
    }

    public function test_el_abono_no_puede_pasar_de_lo_que_falta_ni_ser_de_un_mes_sin_nada_listo(): void
    {
        $this->abonar(220_169)->assertStatus(422);
        $this->abonar(100_000, '2026-08')->assertStatus(422);

        // Dos abonos del mismo mes suman, y el segundo tiene de tope lo que quedó.
        $this->abonar(100_000)->assertOk();
        $this->abonar(120_169)->assertStatus(422);
        $this->abonar(120_168)->assertOk()->assertJsonPath('queda', 0);
    }

    public function test_un_abono_por_error_se_quita_mientras_no_se_haya_pagado(): void
    {
        $id = $this->abonar(100_000)->json('id');

        $this->jefe()->deleteJson("/api/comisiones/abonos/{$id}")->assertOk();
        $this->assertEquals(200_000, $this->jefe()->getJson('/api/comisiones/por-pagar')
            ->json('personas.0.bloques.0.se_descuenta'));

        $id = $this->abonar(100_000)->json('id');
        $this->jefe()->postJson('/api/comisiones/pagar-listas', [
            'vendedor_id' => self::JUAN, 'mes' => '2026-09', 'tienda_id' => self::EDEN,
        ])->assertOk();
        $this->jefe()->deleteJson("/api/comisiones/abonos/{$id}")->assertStatus(422);

        // El anticipo fijo no se quita por aquí.
        $fijo = DB::table('comision_anticipos')->where('clave', AnticiposComision::claveDe(self::JUAN, '2026-10'))->value('id');
        $this->jefe()->deleteJson("/api/comisiones/abonos/{$fijo}")->assertStatus(404);
    }

    public function test_un_vendedor_no_registra_abonos(): void
    {
        $this->actingAs(Usuario::find(self::JUAN))->postJson('/api/comisiones/abonos', [
            'vendedor_id' => self::JUAN, 'mes' => '2026-09', 'monto' => 100_000,
        ])->assertStatus(403);
    }

    public function test_en_finanzas_el_abono_sale_de_caja_el_dia_que_se_dio(): void
    {
        $this->abonar(100_000)->assertOk();   // 21 de noviembre

        $caja = \App\Services\Finanzas\FuenteComisiones::cajaPorMes('2026-09', '2026-11');
        $this->assertEquals(200_000, $caja['2026-09']['anticipos']);
        $this->assertEquals(300_000, $caja['2026-11']['anticipos']);   // anticipo de noviembre + abono
    }

    // ── Recalcular corre aparte (dentro de la petición daba 502) ────────────

    public function test_recalcular_deja_el_pedido_y_la_tarea_lo_corre(): void
    {
        $r = $this->jefe()->postJson('/api/comisiones/recalcular')->assertStatus(202)->json();
        $this->assertSame('pedido', $r['estado']);

        // Pulsar otra vez no pide otro: es el mismo.
        $this->assertSame($r['pedido_at'], $this->jefe()->postJson('/api/comisiones/recalcular')
            ->assertStatus(202)->json('pedido_at'));

        // Un vendedor no lo pide.
        $this->actingAs(Usuario::find(self::JUAN))->postJson('/api/comisiones/recalcular')->assertStatus(403);

        $this->artisan('comisiones:recalcular-pedido')->assertSuccessful();

        $e = $this->jefe()->getJson('/api/comisiones/recalcular/estado')->assertOk()->json();
        $this->assertSame('listo', $e['estado']);
        $this->assertArrayHasKey('actualizadas', $e['resultado']);

        // Sin pedido, la tarea no hace nada; y ya se puede pedir de nuevo.
        $this->artisan('comisiones:recalcular-pedido')->assertSuccessful();
        $this->assertSame('pedido', $this->jefe()->postJson('/api/comisiones/recalcular')->json('estado'));
    }

    public function test_un_pedido_que_se_quedo_colgado_no_bloquea_el_boton(): void
    {
        \Illuminate\Support\Facades\Cache::put(ComisionController::CLAVE_RECALCULO,
            ['estado' => 'corriendo', 'corriendo_at' => now()->subHour()->toIso8601String()]);

        $this->assertSame('nada', $this->jefe()->getJson('/api/comisiones/recalcular/estado')->json('estado'));
        $this->assertSame('pedido', $this->jefe()->postJson('/api/comisiones/recalcular')->json('estado'));
    }

    public function test_un_recalculo_que_se_corto_a_mitad_se_vuelve_a_correr_solo(): void
    {
        // Se reinició el servidor a mitad: quedó "corriendo" hace una hora.
        \Illuminate\Support\Facades\Cache::put(ComisionController::CLAVE_RECALCULO,
            ['estado' => 'corriendo', 'pedido_at' => now()->subHour()->toIso8601String(), 'corriendo_at' => now()->subHour()->toIso8601String(), 'por' => 'migración']);

        $r = app(ComisionController::class)->correrRecalculoPedido();
        $this->assertNotNull($r, 'lo vuelve a correr sin que nadie toque el botón');
        $estado = \Illuminate\Support\Facades\Cache::get(ComisionController::CLAVE_RECALCULO);
        $this->assertSame('listo', $estado['estado']);
        $this->assertSame(1, $estado['reintento']);

        // Uno que va corriendo hace poco no se toca: puede estar trabajando.
        \Illuminate\Support\Facades\Cache::put(ComisionController::CLAVE_RECALCULO,
            ['estado' => 'corriendo', 'corriendo_at' => now()->subMinutes(5)->toIso8601String()]);
        $this->assertNull(app(ComisionController::class)->correrRecalculoPedido());
    }

    public function test_el_historial_de_anticipos_marca_el_abono(): void
    {
        $this->abonar(100_000)->assertOk();

        $movs = collect($this->jefe()->getJson('/api/comisiones/anticipos')->json('0.movimientos'));
        $abono = $movs->firstWhere('es_abono', true);
        $this->assertEquals(100_000, $abono['monto']);
        $this->assertSame('2026-09', $abono['mes']);
        $this->assertArrayNotHasKey('clave', $abono);
    }

    // ── El Excel de Listas (?detalle=1) ──────────────────────────────────────
    // Tiene que cuadrar peso a peso con Listas: mismas cifras, más campos.

    // ── Excel "Pagos pendientes": estado de cuenta por persona ────────────────
    //
    // Usuario, 2026-11-23: "¿y si lo tengo con meses atrasados, o con algunos
    // abonos y falta?". Septiembre atrasado con un abono, octubre listo y
    // noviembre todavía en curso.

    public function test_pagos_pendientes_dice_lo_mismo_que_listas_y_lo_que_todavia_no(): void
    {
        $this->abonar(100_000)->assertOk();
        $this->orden('2026-11-05', 12_000_000);

        $listas = $this->jefe()->getJson('/api/comisiones/por-pagar?detalle=1')->assertOk()->json();
        $r = $this->jefe()->getJson('/api/comisiones/pagos-pendientes')->assertOk()->json();

        // Lo que toca es exactamente lo de Listas: lo que dice que se entrega es lo que se paga.
        foreach (['lista', 'se_descuenta', 'entregar'] as $campo) {
            $this->assertEquals($listas[$campo], $r['por_pagar'][$campo], $campo);
        }

        [$sep, $oct] = $r['por_pagar']['personas'][0]['bloques'];
        $this->assertTrue($sep['atrasada']);
        $this->assertEquals(100_000, $sep['abonos']);
        $this->assertEquals(300_000, $sep['se_descuenta']);            // anticipo + abono
        $this->assertEqualsWithDelta($sep['lista'] - 300_000, $sep['entregar'], 1);
        $this->assertEquals(0, $sep['pagado_mes']);
        $this->assertEquals(0, $sep['pendiente_mes']);
        $this->assertEqualsWithDelta($sep['lista'], $sep['comision_mes'], 1);

        // Noviembre todavía no se puede pagar: el mes no ha terminado.
        $nov = collect($r['todavia_no'])->firstWhere('mes', '2026-11');
        $this->assertNotNull($nov);
        $this->assertSame(self::JUAN, $nov['vendedor_id']);
        $this->assertTrue($nov['mes_en_curso']);
        $this->assertFalse($nov['llego_el_dia']);
        $this->assertGreaterThan(0, $nov['pendiente']);
        $this->assertNotEmpty($nov['ordenes']);
        // Lo que ya está listo no se repite como "todavía no".
        $this->assertNull(collect($r['todavia_no'])->firstWhere('mes', '2026-09'));
    }

    public function test_un_vendedor_sin_bonificaciones_no_ve_los_pagos_pendientes(): void
    {
        $this->actingAs(Usuario::find(self::JUAN))->getJson('/api/comisiones/pagos-pendientes')->assertStatus(403);
        $this->actingAs(Usuario::find(self::JUAN))->getJson('/api/comisiones/pagos-pendientes/quienes')->assertStatus(403);
    }

    public function test_la_lista_de_quien_sale_rapido_y_con_los_mismos_que_los_pagos_pendientes(): void
    {
        $r = $this->jefe()->getJson('/api/comisiones/pagos-pendientes')->assertOk()->json();
        DB::enableQueryLog();
        $q = $this->jefe()->getJson('/api/comisiones/pagos-pendientes/quienes')->assertOk()->json();
        $consultas = count(DB::getQueryLog());

        // Los que tienen algo en la cuenta completa salen en la lista.
        $personas = collect($r['por_pagar']['personas'])->pluck('vendedor_id')->merge(collect($r['todavia_no'])->pluck('vendedor_id'))->unique();
        foreach ($personas as $vid) {
            $this->assertContains($vid, array_column($q['personas'], 'id'));
        }
        $this->assertContains(self::EDEN, array_column($q['tiendas'], 'id'));
        $this->assertLessThan(10, $consultas, 'una consulta, no la cuenta de 12 meses');
    }

    public function test_el_detalle_del_excel_dice_las_mismas_cifras_que_listas(): void
    {
        // Una venta de octubre pagada con tarjeta: la franquicia le resta a la base.
        $orden = Orden::create(['tienda_id' => self::EDEN, 'vendedor_id' => self::JUAN,
            'estado' => 'entregado', 'valor_total' => 2_000_000]);
        DB::table('ordenes')->where('id', $orden->id)->update(['created_at' => '2026-10-12 15:00:00']);
        DB::table('orden_items')->insert(['orden_id' => $orden->id, 'precio_unitario' => 2_000_000]);
        DB::table('pagos')->insert(['orden_id' => $orden->id, 'monto' => 2_000_000, 'metodo' => 'tarjeta', 'created_at' => '2026-10-12 15:00:00']);
        ComisionController::crearParaOrden($orden->fresh());
        $this->abonar(50_000)->assertOk();

        $sin = $this->jefe()->getJson('/api/comisiones/por-pagar')->assertOk()->json();
        $con = $this->jefe()->getJson('/api/comisiones/por-pagar?detalle=1')->assertOk()->json();

        // Los totales y cada bloque, idénticos.
        foreach (['lista', 'se_descuenta', 'entregar'] as $campo) {
            $this->assertEquals($sin[$campo], $con[$campo], $campo);
        }
        $this->assertArrayNotHasKey('tiendas', $sin);
        foreach ($sin['personas'][0]['bloques'] as $k => $b) {
            $d = $con['personas'][0]['bloques'][$k];
            foreach (['mes', 'lista', 'se_descuenta', 'entregar', 'abonos', 'atrasada'] as $campo) {
                $this->assertEquals($b[$campo], $d[$campo], "bloque {$k}: {$campo}");
            }
            // Las órdenes suman lo listo del bloque.
            $this->assertEquals($d['lista'], round(collect($d['ordenes_listas'])->sum('monto_comision')));
            $this->assertArrayNotHasKey('debe_al_corte', $b);
        }

        [$sep, $oct] = $con['personas'][0]['bloques'];

        // La cuenta del pool: su parte entera (Juan está solo) y lo que debía.
        $this->assertTrue($sep['cuenta']['por_pool']);
        $this->assertEquals(20_000_000, $sep['cuenta']['total_tienda_mes']);
        $this->assertEquals(10_000_000, $sep['cuenta']['meta_tienda']);
        $this->assertEqualsWithDelta($sep['lista'], $sep['cuenta']['comision_asesor'] - $sep['cuenta']['ya_pagado_pool'], 1);
        // El anticipo de septiembre más el abono que ya se le dio.
        $this->assertEquals(250_000, $sep['debe_al_corte']);
        $this->assertEquals(50_000, $sep['abonos']);

        // La de tarjeta: 2M × 5,5 % = 110.000 que no comisionan.
        $tarjeta = collect($oct['ordenes_listas'])->firstWhere('orden_id', $orden->id);
        $this->assertEquals(2_000_000, $tarjeta['valor_total_orden']);
        $this->assertEquals(2_000_000, $tarjeta['pagado_tarjeta']);
        $this->assertEquals(110_000, $tarjeta['costo_datafono']);
        $this->assertEquals(1_890_000, $tarjeta['valor_orden']);
        $this->assertEquals(['tarjeta' => 2_000_000], $tarjeta['medios_de_pago']);
        $this->assertTrue($tarjeta['req_50_pct']);

        // La cuenta de la tienda en cada mes, una vez.
        $this->assertCount(2, $con['tiendas']);
        $this->assertSame(['2026-09', '2026-10'], array_column($con['tiendas'], 'mes'));
        $this->assertEquals(10_000_000, $con['tiendas'][0]['pool']['meta']);
        $this->assertArrayNotHasKey('detalle', $con['tiendas'][0]);
    }

    // ── El Excel de una tienda en un mes (para mandárselo al equipo) ─────────

    public function test_el_libro_de_la_tienda_dice_lo_mismo_que_listas(): void
    {
        $this->jefe()->getJson('/api/comisiones/libro-tienda?mes=2026-09')->assertOk()
            ->assertJsonPath('0.id', self::EDEN)->assertJsonPath('0.nombre', 'Decasa El Edén');

        $listas = $this->jefe()->getJson('/api/comisiones/por-pagar?detalle=1')->json('personas.0.bloques.0');
        $l = $this->jefe()->getJson('/api/comisiones/libro-tienda?mes=2026-09&tienda_id=' . self::EDEN)->assertOk()->json();

        $this->assertSame('2026-10-20', $l['se_cobra_el']);
        $this->assertTrue($l['llego_el_dia']);
        $this->assertEquals(10_000_000, $l['tienda']['pool']['meta']);
        $this->assertNotEmpty($l['tienda']['detalle'], 'trae todas las órdenes de la tienda');
        $juan = $l['personas'][0];
        $this->assertSame(self::JUAN, $juan['vendedor_id']);
        $this->assertEquals(30, $juan['dias']);
        $this->assertEquals($listas['lista'], $juan['lista']);
        $this->assertEquals($juan['comision_mes'], $juan['pagado'] + $juan['lista'] + $juan['pendiente']);
        // Lo que se descuenta es lo mismo que en Listas (del mes más viejo al más nuevo).
        $this->assertEquals($listas['se_descuenta'], $juan['pago']['se_descuenta']);
        $this->assertEquals($listas['entregar'], $juan['pago']['entregar']);
        $this->assertTrue($juan['pago']['atrasada']);
        $this->assertSame(1, $juan['pago']['otros_meses'], 'octubre también está en Listas');
        $this->assertEquals(200_000, collect($juan['anticipos_detalle'])->sum('monto'));
    }

    public function test_el_libro_de_un_mes_ya_pagado_dice_pagado_y_nada_listo(): void
    {
        $this->jefe()->postJson('/api/comisiones/pagar-listas', [
            'vendedor_id' => self::JUAN, 'mes' => '2026-09', 'tienda_id' => self::EDEN,
        ])->assertOk();

        $juan = $this->jefe()->getJson('/api/comisiones/libro-tienda?mes=2026-09&tienda_id=' . self::EDEN)->json('personas.0');
        $this->assertEqualsWithDelta(420_168, $juan['pagado'], 2);
        $this->assertEquals(0, $juan['lista']);
        $this->assertNull($juan['pago']);
    }

    public function test_el_libro_dice_cuales_ordenes_esperan_la_mitad_y_el_mes_en_curso(): void
    {
        // Noviembre, sin la mitad pagada: no cuenta y el día de pago no ha llegado.
        $orden = Orden::create(['tienda_id' => self::EDEN, 'vendedor_id' => self::JUAN,
            'estado' => 'entregado', 'valor_total' => 4_000_000]);
        DB::table('ordenes')->where('id', $orden->id)->update(['created_at' => '2026-11-05 15:00:00']);
        DB::table('orden_items')->insert(['orden_id' => $orden->id, 'precio_unitario' => 4_000_000]);
        DB::table('pagos')->insert(['orden_id' => $orden->id, 'monto' => 1_000_000, 'metodo' => 'efectivo', 'created_at' => '2026-11-05 15:00:00']);
        ComisionController::crearParaOrden($orden->fresh());

        $l = $this->jefe()->getJson('/api/comisiones/libro-tienda?mes=2026-11&tienda_id=' . self::EDEN)->assertOk()->json();
        $this->assertFalse($l['llego_el_dia']);
        $this->assertTrue($l['mes_en_curso']);
        $pend = collect($l['personas'][0]['ordenes_pendientes'])->firstWhere('orden_id', $orden->id);
        $this->assertNotNull($pend);
        $this->assertFalse($pend['cumple_pago']);
        $this->assertEquals(1_000_000, $pend['pagado']);
        $this->assertNull($l['personas'][0]['pago']);
    }

    public function test_el_libro_de_una_persona_junta_sus_tiendas_y_dice_lo_mismo(): void
    {
        // Juan cubre en Norte los primeros 10 días de septiembre.
        DB::table('tiendas')->insert(['id' => 2, 'nombre' => 'Decasa Norte', 'comisiones_compartidas' => false]);
        DB::table('tienda_reemplazos')->insert(['tienda_id' => 2, 'tipo' => 'reemplazo', 'usuario_id' => self::JUAN,
            'desde' => '2026-09-01', 'hasta' => '2026-09-10', 'created_at' => now(), 'updated_at' => now()]);
        TiendaReemplazo::olvidarCache();
        $orden = Orden::create(['tienda_id' => 2, 'vendedor_id' => self::JUAN, 'estado' => 'entregado', 'valor_total' => 1_190_000]);
        DB::table('ordenes')->where('id', $orden->id)->update(['created_at' => '2026-09-05 15:00:00']);
        DB::table('orden_items')->insert(['orden_id' => $orden->id, 'precio_unitario' => 1_190_000]);
        DB::table('pagos')->insert(['orden_id' => $orden->id, 'monto' => 1_190_000, 'metodo' => 'efectivo', 'created_at' => '2026-09-05 15:00:00']);
        ComisionController::crearParaOrden($orden->fresh());

        $p = $this->jefe()->getJson('/api/comisiones/libro-tienda?mes=2026-09&persona_id=' . self::JUAN)->assertOk()->json();
        $this->assertTrue($p['es_persona']);
        $this->assertSame(['Decasa El Edén', 'Decasa Norte'], array_column($p['tiendas'], 'tienda_nombre'));

        // Cada tienda dice lo mismo que el Excel de esa tienda, y él sigue saliendo ahí.
        foreach ($p['tiendas'] as $t) {
            $this->assertCount(1, $t['personas']);
            $deLaTienda = $this->jefe()->getJson('/api/comisiones/libro-tienda?mes=2026-09&tienda_id=' . $t['tienda_id'])->json();
            $enLaTienda = collect($deLaTienda['personas'])->firstWhere('vendedor_id', self::JUAN);
            $this->assertNotNull($enLaTienda, 'sigue saliendo en el Excel de ' . $t['tienda_nombre']);
            $this->assertEquals($enLaTienda['comision_mes'], $t['personas'][0]['comision_mes']);
            $this->assertEquals($enLaTienda['lista'], $t['personas'][0]['lista']);
        }
        $this->assertEquals(array_sum(array_map(fn ($t) => $t['personas'][0]['comision_mes'], $p['tiendas'])), $p['comision_mes']);
        $listas = $this->jefe()->getJson('/api/comisiones/por-pagar')->json('personas.0');
        $this->assertEqualsWithDelta(collect($listas['bloques'])->where('mes', '2026-09')->sum('lista'), $p['lista'], 1);
    }

    public function test_sin_acceso_a_comisiones_no_se_ve_el_libro_de_la_tienda(): void
    {
        $this->actingAs(Usuario::find(self::JUAN))
            ->getJson('/api/comisiones/libro-tienda?mes=2026-09&tienda_id=' . self::EDEN)->assertForbidden();
        $this->jefe()->getJson('/api/comisiones/libro-tienda?mes=2026-9')->assertStatus(422);
        $this->jefe()->getJson('/api/comisiones/libro-tienda?mes=2026-09&tienda_id=999')->assertNotFound();
    }

    // ── Comprobante para imprimir y firmar (usuario, 2026-12-24) ─────────────

    private function comprobante(array $q = [])
    {
        return $this->jefe()->getJson('/api/comisiones/comprobante?' . http_build_query(['vendedor_id' => self::JUAN] + $q));
    }

    public function test_el_comprobante_dice_lo_mismo_que_listas_y_no_paga_nada(): void
    {
        $p = $this->jefe()->getJson('/api/comisiones/por-pagar')->json('personas.0');
        $r = $this->comprobante(['ordenes' => 1])->assertOk()->json();

        $this->assertEquals($p['entregar'], $r['neto']);
        $this->assertSame(['2026-09', '2026-10'], $r['meses']);
        foreach (['Septiembre de 2026', 'Octubre de 2026', 'Firma de quien paga', 'Firma de quien recibe', 'Juan',
                  '$420.168', '$210.084', '$' . number_format($p['entregar'], 0, ',', '.'), 'Total a pagar', 'Anticipo de septiembre de 2026'] as $t) {
            $this->assertStringContainsString($t, $r['html']);
        }
        $this->assertStringNotContainsString('Queda pendiente', $r['html']);
        // Quien paga solo firma: a veces entrega la plata otra persona.
        $this->assertStringNotContainsString('Jefe', $r['html']);
        $this->assertSame(0, Comision::where('estado', 'pagada')->count());
    }

    public function test_el_comprobante_de_un_solo_mes_dice_lo_que_queda_pendiente(): void
    {
        $bloques = $this->jefe()->getJson('/api/comisiones/por-pagar')->json('personas.0.bloques');
        $foto = $this->comprobante()->json('foto');

        // Septiembre solo, y octubre solo (el mes del medio, o el último): cada
        // uno con lo que dice Listas, y el otro como pendiente.
        foreach ([['2026-09', 0, 'octubre'], ['2026-10', 1, 'septiembre']] as [$mes, $i, $otro]) {
            $r = $this->comprobante(['meses' => $mes, 'foto' => $foto])->assertOk()->json();
            $this->assertSame($foto, $r['foto']);
            $this->assertEquals($bloques[$i]['entregar'], $r['neto']);
            $this->assertStringContainsString("Queda pendiente: {$otro} de 2026", $r['html']);
            $this->assertStringContainsString('Se le debía en total', $r['html']);
        }

        $this->comprobante(['meses' => '2026-08'])->assertStatus(404);
        $this->comprobante(['meses' => 'septiembre'])->assertStatus(422);
    }

    public function test_el_comprobante_de_lo_pagado_dice_lo_que_se_registro(): void
    {
        $antes = $this->comprobante()->json('neto');
        $pago  = $this->jefe()->postJson('/api/comisiones/pagar-meses', ['vendedor_id' => self::JUAN,
            'bloques' => [['mes' => '2026-09', 'tienda_id' => self::EDEN], ['mes' => '2026-10', 'tienda_id' => self::EDEN]]])->assertOk()->json();

        // Pagado de noche en Bogotá sigue siendo ese día, no el siguiente en UTC.
        Comision::where('estado', 'pagada')->update(['fecha_pago' => '2026-11-22 02:30:00']);

        $r = $this->comprobante(['fecha' => '2026-11-21', 'ordenes' => 1])->assertOk()->json();
        $this->assertEquals($pago['neto'], $r['neto']);
        $this->assertEquals($antes, $r['neto']);
        $this->assertStringContainsString('Total pagado', $r['html']);
        $this->assertStringContainsString('21 de noviembre de 2026', $r['html']);
        $this->assertStringNotContainsString('Jefe', $r['html']);

        $solo = $this->comprobante(['fecha' => '2026-11-21', 'meses' => '2026-10'])->assertOk()->json();
        $this->assertEquals($pago['recibos'][1]['neto'], $solo['neto']);

        $this->comprobante(['fecha' => '2026-11-22'])->assertStatus(404);
        $this->comprobante()->assertStatus(404); // ya no hay nada por pagar
    }

    public function test_el_comprobante_usa_la_cuenta_que_dejo_listas_mientras_sirva(): void
    {
        $foto = $this->jefe()->getJson('/api/comisiones/por-pagar?detalle=1')->json('foto');
        $nuevo = $this->comprobante()->json();
        $foto = $this->jefe()->getJson('/api/comisiones/por-pagar?detalle=1')->json('foto');

        \App\Support\CachesDePeticion::olvidarTodo();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $r = $this->comprobante(['foto' => $foto])->assertOk()->json();
        // Sin contar las preguntas de "¿existe la tabla?", que en producción van en caché.
        $consultas = collect(DB::getQueryLog())->reject(fn ($q) => str_contains($q['query'], 'sqlite_master'))->count();
        DB::disableQueryLog();

        $this->assertSame($foto, $r['foto']);
        $this->assertSame($nuevo['html'], $r['html']);
        $this->assertLessThanOrEqual(5, $consultas, 'Con la cuenta de Listas no se vuelve a calcular nada');

        // Un abono después de cargar Listas: la foto ya no sirve y se calcula.
        $this->abonar(5_000);
        $r2 = $this->comprobante(['foto' => $foto])->assertOk()->json();
        $this->assertNotSame($foto, $r2['foto']);
        $this->assertEquals($r['neto'] - 5_000, $r2['neto']);
    }

    public function test_el_comprobante_en_pdf_y_quien_no_lo_ve(): void
    {
        $pdf = $this->jefe()->get('/api/comisiones/comprobante?pdf=1&vendedor_id=' . self::JUAN)->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->actingAs(Usuario::find(self::JUAN))
            ->getJson('/api/comisiones/comprobante?vendedor_id=' . self::JUAN)->assertStatus(403);
    }
}
