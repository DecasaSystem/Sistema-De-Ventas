<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * La pestaña Tiendas de Reportes (GET /api/stats/tiendas) tiene que cuadrar
 * consigo misma, igual que el Resumen y el perfil de vendedor.
 *
 * Antes "Total vendido" de una tienda era `cobrado + cartera`, donde "cobrado"
 * era toda la caja del rango (incluidos abonos de órdenes de otros meses). Eso
 * mezclaba dos períodos y no era "lo que vendió la tienda". Ahora "Total
 * vendido" es el valor de las órdenes creadas en el rango, "Cobrado" lo
 * abonado a esas órdenes, y la caja real va aparte en `cobranza_periodo`.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class TiendasStatsCuadraTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('independiente')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('ciudad')->nullable();
            $t->boolean('activa')->default(true); $t->boolean('es_fabrica')->default(false);
            $t->boolean('es_independientes')->default(false);
        });
        Schema::create('metas_tienda', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->char('mes', 7);
            $t->decimal('meta', 15, 2)->default(0); $t->unsignedInteger('divisor_asesores')->default(1);
            $t->timestamps();
        });
        Schema::create('comisiones', function (Blueprint $t) { $t->string('clave_unica')->nullable()->unique(); $t->unsignedInteger('complemento')->default(0); $t->unique(['orden_id', 'vendedor_id', 'complemento']); $t->string('forma_pago_pagada')->nullable();
            $t->id(); $t->unsignedBigInteger('orden_id')->nullable(); $t->unsignedBigInteger('vendedor_id');
            $t->unsignedBigInteger('tienda_id')->nullable(); $t->string('origen')->default('venta');
            $t->char('mes_venta', 7); $t->decimal('valor_orden', 15, 2)->default(0);
        });
        Schema::create('clientes', function (Blueprint $t) { $t->id(); $t->string('nombre'); });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id')->nullable(); $t->unsignedBigInteger('vendedor_id')->nullable();
            $t->unsignedBigInteger('covendedor_id')->nullable(); $t->unsignedBigInteger('cliente_id')->nullable();
            $t->unsignedBigInteger('tienda_abonada_id')->nullable();
            $t->boolean('es_compartida')->default(false); $t->string('estado')->default('en_produccion');
            $t->string('canal')->nullable(); $t->string('serie')->nullable();
            $t->decimal('valor_total', 15, 2)->default(0); $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->boolean('es_restauracion')->default(false);
            $t->decimal('precio_unitario', 15, 2)->default(0); $t->integer('cantidad')->default(1);
        });
        Schema::create('pagos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->decimal('monto', 15, 2)->default(0); $t->string('metodo')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        DB::statement('
            CREATE VIEW v_saldo_ordenes AS
            SELECT o.id AS orden_id, o.valor_total,
                   COALESCE(SUM(p.monto), 0) AS total_pagado,
                   o.valor_total - COALESCE(SUM(p.monto), 0) AS saldo_pendiente
            FROM ordenes o LEFT JOIN pagos p ON p.orden_id = o.id
            GROUP BY o.id, o.valor_total
        ');

        $this->prestarleASqliteLoQueEsDeMysql();

        DB::table('tiendas')->insert(['id' => 1, 'nombre' => 'Decasa Norte', 'activa' => true]);
        DB::table('usuarios')->insert([
            'id' => 1, 'nombre' => 'Vendedora', 'rol' => 'vendedor', 'tienda_default_id' => 1, 'created_at' => now(),
        ]);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Cliente']);
    }

    private function orden(Carbon $creada, float $valor): int
    {
        return DB::table('ordenes')->insertGetId([
            'tienda_id' => 1, 'vendedor_id' => 1, 'cliente_id' => 1, 'estado' => 'en_produccion',
            'valor_total' => $valor, 'created_at' => $creada, 'updated_at' => $creada,
        ]);
    }
    private function abono(int $ordenId, Carbon $fecha, float $monto): void
    {
        DB::table('pagos')->insert([
            'orden_id' => $ordenId, 'tienda_id' => 1, 'monto' => $monto, 'created_at' => $fecha,
        ]);
    }

    public function test_total_vendido_de_la_tienda_es_lo_del_periodo_no_cobrado_mas_cartera(): void
    {
        $esteMes   = Carbon::now('America/Bogota')->startOfDay()->addHours(12)->setTimezone('UTC');
        $mesPasado = Carbon::now('America/Bogota')->subMonthNoOverflow()->startOfMonth()->addDays(10)->setTimezone('UTC');

        // Este mes: vendió 10M, abonaron 3M el mismo día → falta 7M.
        $nueva = $this->orden($esteMes, 10_000_000);
        $this->abono($nueva, $esteMes, 3_000_000);

        // Mes pasado: 8M, y el cliente le abona 6M ESTE mes.
        $vieja = $this->orden($mesPasado, 8_000_000);
        $this->abono($vieja, $esteMes, 6_000_000);

        $jefe = Usuario::create([
            'nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now(),
        ]);

        $filas = $this->actingAs($jefe)->getJson('/api/stats/tiendas?periodo=mes')->assertOk()->json();
        $norte = collect($filas)->firstWhere('tienda_id', 1);

        $this->assertEquals(10_000_000, $norte['total_vendido'], 'solo lo vendido este mes');
        $this->assertEquals(3_000_000,  $norte['ingresos'], 'cobrado de lo del período');
        $this->assertLessThanOrEqual($norte['total_vendido'], $norte['ingresos']);
        $this->assertEquals(7_000_000,  $norte['cartera_pendiente']);
        // La caja real del mes: 3M de la nueva + 6M de la vieja.
        $this->assertEquals(9_000_000,  $norte['cobranza_periodo']);
        // Ticket = vendido / órdenes del período (1), no cobrado / entregadas.
        $this->assertEquals(10_000_000, $norte['ticket_promedio']);
    }

    public function test_las_restauraciones_que_comparte_un_independiente_se_muestran_aparte_sin_sumar(): void
    {
        $hoy = Carbon::now('America/Bogota')->startOfDay()->addHours(12)->setTimezone('UTC');

        // La tienda vende 10M. Henry (independiente) sube una restauración de
        // 2M compartida con la tienda, con 500 mil abonados.
        $this->orden($hoy, 10_000_000);
        DB::table('usuarios')->insert([
            'id' => 9, 'nombre' => 'Henry', 'rol' => 'vendedor', 'independiente' => true, 'created_at' => now(),
        ]);
        $rest = DB::table('ordenes')->insertGetId([
            'tienda_id' => 1, 'vendedor_id' => 9, 'cliente_id' => 1, 'estado' => 'en_produccion',
            'tienda_abonada_id' => 1, 'serie' => 'R', 'valor_total' => 2_000_000, 'created_at' => $hoy, 'updated_at' => $hoy,
        ]);
        DB::table('orden_items')->insert(['orden_id' => $rest, 'es_restauracion' => true, 'precio_unitario' => 2_000_000]);
        $this->abono($rest, $hoy, 500_000);

        $jefe = Usuario::create([
            'nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now(),
        ]);
        $norte = collect($this->actingAs($jefe)->getJson('/api/stats/tiendas?periodo=mes')->assertOk()->json())
            ->firstWhere('tienda_id', 1);

        // El total de la tienda no la cuenta: ya está en la tarjeta de Henry.
        $this->assertEquals(10_000_000, $norte['total_vendido']);
        $this->assertEquals(0, $norte['vendido_por_tipo']['restauracion']);
        // Pero se muestra aparte.
        $this->assertEquals(['ordenes' => 1, 'valor' => 2_000_000, 'cobrado' => 500_000], $norte['restauraciones_compartidas']);
    }

    public function test_mirando_el_mes_pasado_la_meta_es_la_del_mes_pasado(): void
    {
        // Mirando septiembre ya en octubre salía "Meta 2026-10 · 0%" en todas
        // las tiendas: la del mes que apenas empezaba, como si nadie la hubiera
        // cumplido.
        $pasado    = Carbon::now('America/Bogota')->subMonthNoOverflow();
        $mesPasado = $pasado->format('Y-m');
        $creada    = $pasado->copy()->startOfMonth()->addDays(10)->setTimezone('UTC');

        DB::table('metas_tienda')->insert(['tienda_id' => 1, 'mes' => $mesPasado, 'meta' => 10_000_000]);
        $orden = $this->orden($creada, 12_000_000);
        $this->abono($orden, $creada, 12_000_000);
        DB::table('comisiones')->insert([
            'orden_id' => $orden, 'vendedor_id' => 1, 'tienda_id' => 1, 'origen' => 'venta',
            'mes_venta' => $mesPasado, 'valor_orden' => 12_000_000,
        ]);

        $jefe = Usuario::create([
            'nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now(),
        ]);
        $norte = collect($this->actingAs($jefe)->getJson('/api/stats/tiendas?periodo=mes_anterior')->assertOk()->json())
            ->firstWhere('tienda_id', 1);

        $this->assertSame($mesPasado, $norte['meta_mes']['mes']);
        $this->assertEquals(10_000_000, $norte['meta_mes']['meta']);
        $this->assertGreaterThan(0, $norte['meta_mes']['total_tienda'], 'cuenta lo vendido ese mes');

        // Y mirando este mes, la de este mes
        $hoy = collect($this->actingAs($jefe)->getJson('/api/stats/tiendas?periodo=mes')->assertOk()->json())
            ->firstWhere('tienda_id', 1);
        $this->assertSame(Carbon::now('America/Bogota')->format('Y-m'), $hoy['meta_mes']['mes']);
    }

    public function test_el_perfil_del_vendedor_trae_lo_que_vendio_su_tienda_y_de_que_es(): void
    {
        // La pantalla del vendedor solo decía "cuenta para la meta": lo
        // vendido por la tienda, y cuánto era restauración, no salía.
        // Lo que el perfil del vendedor necesita además de lo de las tiendas
        Schema::create('productos', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->string('categoria')->nullable(); });
        Schema::create('tienda_asesores_comision', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->string('mes', 7); $t->unsignedBigInteger('vendedor_id'); $t->timestamps();
        });
        Schema::create('tienda_reemplazos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->string('tipo')->default('reemplazo');
            $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('reemplaza_a_id')->nullable();
            $t->date('desde'); $t->date('hasta')->nullable(); $t->string('nota')->nullable(); $t->timestamps();
        });
        Schema::table('tiendas', fn (Blueprint $t) => $t->date('cerrada_en')->nullable());
        Schema::table('orden_items', fn (Blueprint $t) => $t->unsignedBigInteger('producto_id')->nullable());
        Schema::table('ordenes', function (Blueprint $t) {
            $t->unsignedInteger('serie_numero')->nullable(); $t->unsignedInteger('numero_orden')->nullable();
        });

        $hoy = Carbon::now('America/Bogota')->startOfDay()->addHours(12)->setTimezone('UTC');
        DB::table('metas_tienda')->insert(['tienda_id' => 1, 'mes' => Carbon::now('America/Bogota')->format('Y-m'), 'meta' => 40_000_000]);

        $this->orden($hoy, 10_000_000);
        $rest = DB::table('ordenes')->insertGetId([
            'tienda_id' => 1, 'vendedor_id' => 1, 'cliente_id' => 1, 'estado' => 'en_produccion',
            'serie' => 'R', 'valor_total' => 2_000_000, 'created_at' => $hoy, 'updated_at' => $hoy,
        ]);
        DB::table('orden_items')->insert(['orden_id' => $rest, 'es_restauracion' => true, 'precio_unitario' => 2_000_000]);

        $jefe = Usuario::create([
            'nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now(),
        ]);
        $r = $this->actingAs($jefe)->getJson('/api/stats/vendedor/1?periodo=mes')->assertOk()->json();

        $t = $r['tienda_periodo'];
        $this->assertSame(1, $t['tienda_id']);
        $this->assertEquals(12_000_000, $t['total_vendido']);
        $this->assertEquals(10_000_000, $t['vendido_por_tipo']['venta']);
        $this->assertEquals(2_000_000,  $t['vendido_por_tipo']['restauracion']);
        $this->assertEquals(40_000_000, $r['meta_mes']['meta']);
    }

    public function test_a_la_meta_solo_le_suma_lo_que_tiene_el_50_pagado_igual_en_todas_las_pantallas(): void
    {
        // Lo del perfil del vendedor y del asistente
        Schema::create('productos', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->string('categoria')->nullable(); });
        Schema::create('tienda_asesores_comision', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->string('mes', 7); $t->unsignedBigInteger('vendedor_id'); $t->timestamps();
        });
        Schema::create('tienda_reemplazos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->string('tipo')->default('reemplazo');
            $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('reemplaza_a_id')->nullable();
            $t->date('desde'); $t->date('hasta')->nullable(); $t->string('nota')->nullable(); $t->timestamps();
        });
        Schema::table('tiendas', fn (Blueprint $t) => $t->date('cerrada_en')->nullable());
        Schema::table('orden_items', fn (Blueprint $t) => $t->unsignedBigInteger('producto_id')->nullable());
        Schema::table('ordenes', function (Blueprint $t) {
            $t->unsignedInteger('serie_numero')->nullable(); $t->unsignedInteger('numero_orden')->nullable();
        });
        Schema::table('comisiones', function (Blueprint $t) {
            $t->string('estado')->default('pendiente'); $t->decimal('monto_comision', 15, 2)->nullable();
        });

        $hoy = Carbon::now('America/Bogota')->startOfDay()->addHours(12)->setTimezone('UTC');
        $mes = Carbon::now('America/Bogota')->format('Y-m');
        DB::table('metas_tienda')->insert(['tienda_id' => 1, 'mes' => $mes, 'meta' => 10_000_000]);

        // Vendió 14M: una de 8M con la mitad pagada, otra de 6M con solo 1M.
        // Con todo lo vendido "pasaba" la meta; con lo que cuenta lleva 8M.
        foreach ([[8_000_000, 4_000_000], [6_000_000, 1_000_000]] as [$valor, $pagado]) {
            $id = $this->orden($hoy, $valor);
            $this->abono($id, $hoy, $pagado);
            DB::table('comisiones')->insert([
                'orden_id' => $id, 'vendedor_id' => 1, 'tienda_id' => 1, 'origen' => 'venta',
                'mes_venta' => $mes, 'valor_orden' => $valor,
            ]);
        }

        $jefe = Usuario::create([
            'nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now(),
        ]);

        // Reportes → tarjeta de la tienda
        $norte = collect($this->actingAs($jefe)->getJson('/api/stats/tiendas?periodo=mes')->assertOk()->json())
            ->firstWhere('tienda_id', 1);
        $this->assertEquals(8_000_000, $norte['meta_mes']['total_tienda']);
        $this->assertEquals(6_000_000, $norte['meta_mes']['sin_mitad'], 'lo vendido que todavía no cuenta, aparte');
        $this->assertEquals(80, $norte['meta_mes']['pct']);
        $this->assertFalse($norte['meta_mes']['cumplida'], 'no dice "meta alcanzada" con ventas sin la mitad');

        // Estadísticas del vendedor → lo mismo
        $perfil = $this->actingAs($jefe)->getJson('/api/stats/vendedor/1?periodo=mes')->assertOk()->json();
        $this->assertSame(
            array_intersect_key($norte['meta_mes'], array_flip(['mes', 'meta', 'total_tienda', 'sin_mitad', 'pct', 'cumplida'])),
            array_intersect_key($perfil['meta_mes'], array_flip(['mes', 'meta', 'total_tienda', 'sin_mitad', 'pct', 'cumplida'])),
        );

        // Comisiones (el libro del pool, que es lo que se paga) → lo mismo
        $agente = app(\App\Http\Controllers\ComisionController::class)->avanceMetaParaAgente(1, $mes);
        $this->assertEquals(8_000_000, $agente['cuenta_para_la_meta']);
        $this->assertEquals(6_000_000, $agente['vendido_sin_la_mitad_pagada']);

        // Cuando el cliente paga la mitad, ya cuenta y pasa la meta
        $segunda = DB::table('ordenes')->where('valor_total', 6_000_000)->value('id');
        $this->abono($segunda, $hoy, 2_000_000);
        $norte = collect($this->actingAs($jefe)->getJson('/api/stats/tiendas?periodo=mes')->assertOk()->json())
            ->firstWhere('tienda_id', 1);
        $this->assertEquals(14_000_000, $norte['meta_mes']['total_tienda']);
        $this->assertEquals(0, $norte['meta_mes']['sin_mitad']);
        $this->assertTrue($norte['meta_mes']['cumplida']);
    }

    public function test_una_orden_cancelada_no_cuenta_como_cartera_de_la_tienda(): void
    {
        $esteMes = Carbon::now('America/Bogota')->startOfDay()->addHours(12)->setTimezone('UTC');

        // Vendida y sin pagar → 5M de cartera real.
        $this->orden($esteMes, 5_000_000);
        // Cancelada con saldo: NO es deuda.
        $cancelada = $this->orden($esteMes, 9_000_000);
        DB::table('ordenes')->where('id', $cancelada)->update(['estado' => 'cancelado']);

        $jefe = Usuario::create([
            'nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now(),
        ]);

        $filas = $this->actingAs($jefe)->getJson('/api/stats/tiendas?periodo=mes')->assertOk()->json();
        $norte = collect($filas)->firstWhere('tienda_id', 1);

        $this->assertEquals(5_000_000, $norte['cartera_pendiente'], 'la cancelada no suma');
    }
}
