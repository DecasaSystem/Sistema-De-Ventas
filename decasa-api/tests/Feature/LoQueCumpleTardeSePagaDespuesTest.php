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
 * Lo que no cumplió a tiempo se paga cuando cumple (usuario, 2026-12-18).
 *
 * El caso: una venta de agosto no tenía la mitad pagada el 20 de septiembre,
 * y agosto se pagó sin ella. El cliente completa la mitad en noviembre: tiene
 * que salir en Listas como agosto atrasado y pagarse, aunque agosto ya se
 * haya pagado.
 */
class LoQueCumpleTardeSePagaDespuesTest extends TestCase
{
    private const EDEN = 1, NORTE = 2;
    private const JUAN = 1, PAOLA = 2, JEFE = 50;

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
        // El Edén: meta de 10M en agosto, Juan solo en el equipo (pool).
        // Norte: sin meta, Paola cobra su 5 % directo.
        DB::table('tiendas')->insert([
            ['id' => self::EDEN, 'nombre' => 'Decasa El Edén', 'comisiones_compartidas' => true],
            ['id' => self::NORTE, 'nombre' => 'Decasa Norte', 'comisiones_compartidas' => false],
        ]);
        DB::table('metas_tienda')->insert([
            'tienda_id' => self::EDEN, 'mes' => '2026-08', 'meta' => 10_000_000,
            'divisor_asesores' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('tienda_asesores_comision')->insert([
            'tienda_id' => self::EDEN, 'mes' => '2026-08', 'vendedor_id' => self::JUAN,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('usuarios')->insert([
            ['id' => self::JUAN, 'nombre' => 'Juan', 'rol' => 'vendedor', 'acceso_comisiones' => false,
             'tienda_default_id' => self::EDEN, 'created_at' => now()],
            ['id' => self::PAOLA, 'nombre' => 'Paola', 'rol' => 'vendedor', 'acceso_comisiones' => false,
             'tienda_default_id' => self::NORTE, 'created_at' => now()],
            ['id' => self::JEFE, 'nombre' => 'Jefe', 'rol' => 'supervisor', 'acceso_comisiones' => true,
             'tienda_default_id' => null, 'created_at' => now()],
        ]);

        TiendaAsesor::olvidarCache();
        TiendaReemplazo::olvidarCache();
        $this->prestarleASqliteLoQueEsDeMysql();
    }

    private function orden(int $tienda, int $vendedor, string $fecha, float $valor, float $pagado): Orden
    {
        $orden = Orden::create(['tienda_id' => $tienda, 'vendedor_id' => $vendedor,
            'estado' => 'entregado', 'valor_total' => $valor]);
        DB::table('ordenes')->where('id', $orden->id)->update(['created_at' => $fecha . ' 15:00:00']);
        DB::table('orden_items')->insert(['orden_id' => $orden->id, 'precio_unitario' => $valor]);
        if ($pagado > 0) $this->pago($orden, $pagado, $fecha);

        ComisionController::crearParaOrden($orden->fresh());

        return $orden;
    }

    private function pago(Orden $orden, float $monto, string $fecha): void
    {
        DB::table('pagos')->insert(['orden_id' => $orden->id, 'monto' => $monto, 'metodo' => 'efectivo', 'created_at' => $fecha . ' 15:00:00']);
    }

    /** Un día de la vida: la tarea de las 6:30 y lo que dice Listas. */
    private function el(string $dia): array
    {
        \App\Support\CachesDePeticion::olvidarTodo();
        $this->travelTo(Carbon::parse($dia . ' 10:00', 'America/Bogota'));
        app(ComisionController::class)->ponerAlDia();

        return $this->actingAs(Usuario::find(self::JEFE))->getJson('/api/comisiones/por-pagar')->assertOk()->json();
    }

    private function pagar(int $vendedor, string $mes, int $tienda): void
    {
        $this->actingAs(Usuario::find(self::JEFE))->postJson('/api/comisiones/pagar-listas', [
            'vendedor_id' => $vendedor, 'mes' => $mes, 'tienda_id' => $tienda,
        ])->assertOk();
    }

    private static function bloques(array $r, int $vendedor): array
    {
        $p = collect($r['personas'])->firstWhere('vendedor_id', $vendedor);

        return $p ? $p['bloques'] : [];
    }

    /** El bloque del mes que toca y lo que trae de antes. */
    private static function bloqueDe(array $r, int $vendedor, string $mes): ?array
    {
        return collect(self::bloques($r, $vendedor))->firstWhere('mes', $mes);
    }

    /**
     * Usuario, 2026-12-21: un mes ya pagado no se vuelve a abrir. Lo que
     * cumple después va en el pago que le toca, marcado con su mes.
     */
    public function test_cinco_directo_agosto_sin_la_mitad_se_paga_cuando_la_completa(): void
    {
        $this->orden(self::NORTE, self::PAOLA, '2026-08-05', 2_380_000, 2_380_000); // lista en sep
        $tarde = $this->orden(self::NORTE, self::PAOLA, '2026-08-10', 4_760_000, 1_000_000); // 21 %

        // 20 de septiembre: agosto sale solo con la primera y se paga.
        $r = $this->el('2026-09-21');
        $this->assertEquals(100_000, self::bloques($r, self::PAOLA)[0]['lista']);
        $this->pagar(self::PAOLA, '2026-08', self::NORTE);

        // Octubre: sigue sin la mitad, no sale nada.
        $this->assertSame([], self::bloques($this->el('2026-10-21'), self::PAOLA));

        // 10 de noviembre completa la mitad: el pago del 20 de octubre ya
        // pasó, así que espera al del 20 de noviembre (el de octubre).
        $this->pago($tarde, 1_500_000, '2026-11-10');
        $this->assertSame([], self::bloques($this->el('2026-11-11'), self::PAOLA));

        $r = $this->el('2026-11-21');
        $b = self::bloques($r, self::PAOLA);
        $this->assertCount(1, $b);
        $this->assertSame('2026-10', $b[0]['mes']);          // el pago que toca, no agosto
        $this->assertFalse($b[0]['atrasada']);
        $this->assertEquals(200_000, $b[0]['lista']);         // 4.760.000 ÷ 1,19 × 5 %
        $this->assertSame('2026-08', $b[0]['de_antes'][0]['mes']);
        $this->assertSame('2026-08', $b[0]['ordenes_listas'][0]['de_mes']);

        // Se paga con el mes que toca, sin que agosto lo frene.
        $this->pagar(self::PAOLA, '2026-10', self::NORTE);
        $this->assertSame([], self::bloques($this->el('2026-11-22'), self::PAOLA));
        $this->assertEquals(300_000, (float) Comision::where('vendedor_id', self::PAOLA)->where('estado', 'pagada')->sum('monto_comision'));
    }

    /**
     * Usuario, 2026-12-18: una de octubre que no se pudo pagar el 20 de
     * noviembre y el cliente termina de pagar el 18 de noviembre se paga ese
     * mismo 20 de noviembre; si termina el 25, se paga el 20 de diciembre,
     * dentro del pago de noviembre (octubre ya se pagó).
     */
    public function test_la_que_completa_antes_del_20_se_paga_ese_mismo_20(): void
    {
        $antes   = $this->orden(self::NORTE, self::PAOLA, '2026-10-05', 2_380_000, 0);
        $despues = $this->orden(self::NORTE, self::PAOLA, '2026-10-06', 4_760_000, 0);

        $this->pago($antes, 1_190_000, '2026-11-18');
        $r = $this->el('2026-11-20');
        $b = self::bloques($r, self::PAOLA);
        $this->assertSame('2026-11-20', $r['dia_de_pago']);
        $this->assertCount(1, $b);
        $this->assertEquals(100_000, $b[0]['lista']); // solo la que completó el 18
        $this->pagar(self::PAOLA, '2026-10', self::NORTE);

        // La otra completa el 25: sale para el pago del 20 de diciembre, en noviembre.
        $this->pago($despues, 2_380_000, '2026-11-25');
        $r = $this->el('2026-12-20');
        $b = self::bloques($r, self::PAOLA);
        $this->assertSame('2026-12-20', $r['dia_de_pago']);
        $this->assertCount(1, $b);
        $this->assertSame('2026-11', $b[0]['mes']);
        $this->assertEquals(200_000, $b[0]['lista']);
        $this->assertSame('2026-10', $b[0]['de_antes'][0]['mes']);
    }

    /**
     * El caso de la R-1132 (usuario, 2026-12-21): octubre de El Edén ya se
     * pagó, la orden de octubre se completa el 12 de diciembre y noviembre se
     * paga tarde, el 21. Va dentro de noviembre; octubre no reabre ni frena.
     * Lo que se completa después del 20 espera al pago de enero.
     */
    public function test_mes_pagado_no_se_reabre_y_lo_de_despues_del_20_espera(): void
    {
        $this->orden(self::NORTE, self::PAOLA, '2026-10-02', 2_380_000, 2_380_000);
        $r1132 = $this->orden(self::NORTE, self::PAOLA, '2026-10-22', 2_380_000, 0);
        $tarde = $this->orden(self::NORTE, self::PAOLA, '2026-10-23', 4_760_000, 0);
        $this->orden(self::NORTE, self::PAOLA, '2026-11-03', 2_380_000, 2_380_000);

        $this->el('2026-11-21');
        $this->pagar(self::PAOLA, '2026-10', self::NORTE);        // octubre: solo la primera

        $this->pago($r1132, 2_380_000, '2026-12-12');             // antes del 20
        $this->pago($tarde, 2_380_000, '2026-12-21');             // después del 20

        $r = $this->el('2026-12-21');
        $b = self::bloques($r, self::PAOLA);
        $this->assertCount(1, $b);                                // nada de "octubre"
        $nov = self::bloqueDe($r, self::PAOLA, '2026-11');
        $this->assertEquals(200_000, $nov['lista']);              // noviembre 100.000 + R-1132 100.000
        $this->assertCount(1, $nov['de_antes']);
        $this->assertEquals(100_000, $nov['de_antes'][0]['lista']);

        $this->pagar(self::PAOLA, '2026-11', self::NORTE);
        $this->assertNotNull(Comision::where('orden_id', $r1132->id)->where('estado', 'pagada')->first());
        $this->assertNull(Comision::where('orden_id', $tarde->id)->where('estado', 'pagada')->first());

        // La que se completó el 21 no sale hasta el pago del 20 de enero.
        $this->assertSame([], self::bloques($this->el('2026-12-22'), self::PAOLA));
        $b = self::bloques($this->el('2027-01-20'), self::PAOLA);
        $this->assertSame('2026-12', $b[0]['mes']);
        $this->assertEquals(200_000, $b[0]['lista']);
    }

    public function test_pool_agosto_ya_pagado_crece_cuando_la_venta_completa_la_mitad(): void
    {
        $this->orden(self::EDEN, self::JUAN, '2026-08-05', 11_190_000, 11_190_000);
        $tarde = $this->orden(self::EDEN, self::JUAN, '2026-08-10', 2_380_000, 0);

        // Agosto: 11,19M − 10M = 1,19M ÷ 1,19 × 5 % = 50.000.
        $r = $this->el('2026-09-21');
        $this->assertEquals(50_000, self::bloques($r, self::JUAN)[0]['lista']);
        $this->pagar(self::JUAN, '2026-08', self::EDEN);

        $this->pago($tarde, 1_190_000, '2026-11-10');
        $r = $this->el('2026-12-21');
        $b = self::bloques($r, self::JUAN);

        // Con ella: 13,57M − 10M = 3,57M → 150.000; ya se pagaron 50.000.
        // Va en el pago de noviembre, que es el que toca.
        $this->assertCount(1, $b);
        $this->assertSame('2026-11', $b[0]['mes']);
        $this->assertEquals(100_000, $b[0]['lista']);
        $this->assertSame('2026-08', $b[0]['de_antes'][0]['mes']);
        $this->pagar(self::JUAN, '2026-11', self::EDEN);
        $this->assertEquals(150_000, (float) Comision::where('vendedor_id', self::JUAN)->where('estado', 'pagada')->sum('monto_comision'));
    }

    public function test_pool_que_no_llegaba_a_la_meta_llega_cuando_la_venta_completa_la_mitad(): void
    {
        $this->orden(self::EDEN, self::JUAN, '2026-08-05', 8_000_000, 8_000_000);
        $tarde = $this->orden(self::EDEN, self::JUAN, '2026-08-10', 3_190_000, 0);

        // Agosto no llegó a la meta: nada que pagar (y nada pagado: no se cerró).
        $this->assertSame([], self::bloques($this->el('2026-09-21'), self::JUAN));

        $this->pago($tarde, 1_600_000, '2026-11-10');
        $b = self::bloques($this->el('2026-12-21'), self::JUAN);

        $this->assertCount(1, $b);
        $this->assertSame('2026-08', $b[0]['mes']);
        $this->assertEquals(50_000, $b[0]['lista']); // 11,19M − 10M
    }

    /**
     * La que cumple tarde en una tienda con equipo: al compañero también le
     * sale, con todas las de ese mes menos lo que ya se le pagó (2026-12-30).
     */
    public function test_la_de_un_companero_que_cumple_tarde_sale_con_la_cuenta_de_su_mes(): void
    {
        DB::table('tienda_asesores_comision')->insert([
            'tienda_id' => self::EDEN, 'mes' => '2026-08', 'vendedor_id' => self::PAOLA,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        TiendaAsesor::olvidarCache();
        $aTiempo = $this->orden(self::EDEN, self::JUAN, '2026-08-05', 20_000_000, 20_000_000);
        $tarde   = $this->orden(self::EDEN, self::JUAN, '2026-08-10', 4_760_000, 1_000_000);

        $this->el('2026-09-21');
        $this->pagar(self::PAOLA, '2026-08', self::EDEN);
        $this->pagar(self::JUAN, '2026-08', self::EDEN);
        $this->pago($tarde, 1_500_000, '2026-10-15');

        $r = $this->actingAs(Usuario::find(self::JEFE));
        $this->el('2026-10-21');
        $b = self::bloqueDe($r->getJson('/api/comisiones/por-pagar?detalle=1')->assertOk()->json(), self::PAOLA, '2026-09');

        $this->assertEquals(100_000, $b['lista']);              // 4.760.000 ÷ 1,19 × 5 % ÷ 2
        $this->assertCount(1, $b['cuentas_tienda']);
        $c = $b['cuentas_tienda'][0];
        $this->assertSame('2026-08', $c['mes']);
        $this->assertEquals(100_000, $c['por_pagar']);
        $this->assertEquals(0, $c['espera']);
        $this->assertEquals($c['parte'], $c['ya_pagado'] + 100_000);
        $this->assertEquals($c['parte'], array_sum(array_column($c['ordenes'], 'aporte')));

        $por = collect($c['ordenes'])->keyBy('orden_id');
        $this->assertTrue($por[$tarde->id]['entro_despues']);
        $this->assertFalse($por[$aTiempo->id]['entro_despues']);
        $this->assertSame(['Juan'], $por[$tarde->id]['de']);
    }
}
