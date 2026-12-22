<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Los números del Inicio (IndicadoresInicio, 2026-12-22): cada persona ve lo
 * de lo que hace, y cada número dice lo mismo que su módulo (vendido como
 * Estadísticas, cobrado como Reportes, atrasadas como Órdenes, meta como
 * Bonificaciones).
 */
class IndicadoresInicioTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 22 de diciembre, 3 p. m. en Bogotá.
        Carbon::setTestNow(Carbon::parse('2026-12-22 15:00', 'America/Bogota'));

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true); $t->boolean('independiente')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->boolean('gestiona_produccion')->default(false);
            $t->boolean('acceso_produccion')->default(false); $t->boolean('acceso_despacho')->default(false);
            $t->boolean('acceso_nueva_orden')->default(true); $t->boolean('acceso_cotizaciones')->default(true);
            $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->date('cerrada_at')->nullable(); });
        Schema::create('clientes', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->string('telefono')->nullable(); $t->timestamps(); });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->string('estado')->default('pendiente_anticipo'); $t->unsignedBigInteger('cliente_id')->nullable();
            $t->unsignedBigInteger('tienda_id')->nullable(); $t->unsignedBigInteger('vendedor_id')->nullable();
            $t->unsignedBigInteger('covendedor_id')->nullable(); $t->unsignedBigInteger('tienda_abonada_id')->nullable();
            $t->decimal('valor_total', 15, 2)->default(0); $t->decimal('costo_envio', 15, 2)->default(0);
            $t->string('serie')->nullable(); $t->unsignedInteger('serie_numero')->nullable();
            $t->unsignedInteger('numero_orden')->nullable(); $t->unsignedInteger('numero_anulado')->nullable();
            $t->unsignedInteger('cotizacion_numero')->nullable(); $t->string('cotizacion_estado')->nullable();
            $t->date('cotizacion_valida_hasta')->nullable(); $t->boolean('recoge_en_tienda')->default(false);
            $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('producto_id')->nullable();
            $t->integer('cantidad')->default(1); $t->integer('cantidad_entregada')->default(0);
            $t->decimal('precio_unitario', 15, 2)->default(0); $t->boolean('es_restauracion')->default(false);
            $t->date('devuelto_en')->nullable(); $t->date('fecha_entrega_prom')->nullable(); $t->timestamps();
        });
        Schema::create('pagos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->decimal('monto', 15, 2); $t->string('tipo')->default('abono');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('metas_tienda', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->char('mes', 7); $t->decimal('meta', 15, 2);
            $t->unsignedInteger('divisor_asesores')->nullable(); $t->timestamps();
        });
        Schema::create('produccion', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_item_id')->nullable(); $t->date('fecha_compromiso')->nullable();
            $t->string('estado')->default('pendiente');
        });
        Schema::create('produccion_pasos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('produccion_id'); $t->string('tipo_proceso'); $t->string('estado')->default('pendiente');
        });
        Schema::create('tipos_proceso', function (Blueprint $t) { $t->id(); $t->string('clave'); $t->string('nombre'); });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tipo_proceso_id'); $t->unsignedBigInteger('usuario_id'); $t->string('linea')->nullable();
        });
        Schema::create('despachos', function (Blueprint $t) {
            $t->id(); $t->date('fecha_despacho'); $t->string('estado')->default('asignado'); $t->timestamps();
        });
        Schema::create('devoluciones', function (Blueprint $t) { $t->id(); $t->string('estado')->default('pendiente'); $t->timestamps(); });
        $this->completarEsquemaDeEntregas();

        DB::table('tiendas')->insert([['id' => 1, 'nombre' => 'El Edén'], ['id' => 2, 'nombre' => 'Norte']]);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Cliente']);
        DB::table('metas_tienda')->insert([
            ['tienda_id' => 1, 'mes' => '2026-12', 'meta' => 40000000],
            ['tienda_id' => 2, 'mes' => '2026-12', 'meta' => 30000000],
        ]);
        // El avance de las metas es la cuenta de Bonificaciones: aquí se pone a mano.
        Cache::put('inicio:avance-metas:2026-12', [
            '1_2026-12' => ['cuenta' => 10000000, 'vendido' => 12000000],
            '2_2026-12' => ['cuenta' => 31000000, 'vendido' => 31000000],
        ], 300);

        // El Edén: venta de hoy $5.000.000 + flete $100.000, pagó $2.000.000 hoy.
        $this->orden(1, 1, 5100000, '2026-12-22 10:00', costoEnvio: 100000, pagos: [[2000000, '2026-12-22 11:00']]);
        // El Edén: del 5, $3.000.000, pagada, con un producto prometido para el 20 que no ha salido (atrasada).
        $this->orden(2, 1, 3000000, '2026-12-05 10:00', pagos: [[3000000, '2026-12-05 10:00']], prometido: '2026-12-20');
        // Norte: del 10, $4.000.000, debe $1.000.000; prometida para el 26 (esta semana).
        $this->orden(3, 2, 4000000, '2026-12-10 10:00', pagos: [[3000000, '2026-12-10 10:00']], prometido: '2026-12-26');
        // Cancelada hoy en El Edén: no es venta, pero su anticipo sí entró.
        $this->orden(4, 1, 2000000, '2026-12-22 09:00', estado: 'cancelado', pagos: [[500000, '2026-12-22 09:00']]);
        // Del mes pasado: no cuenta en este mes.
        $this->orden(5, 2, 9000000, '2026-11-28 10:00', estado: 'entregado', pagos: [[9000000, '2026-11-28 10:00']]);
        // Lista para entregar y en camino.
        $this->orden(6, 2, 1000000, '2026-12-01 10:00', estado: 'listo_entrega', pagos: [[1000000, '2026-12-01 10:00']]);
        DB::table('ordenes')->where('id', 3)->update(['estado' => 'en_camino']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function orden(int $id, int $tienda, float $valor, string $creada, string $estado = 'pendiente_anticipo',
        float $costoEnvio = 0, array $pagos = [], ?string $prometido = null, ?int $vendedor = null): void
    {
        $utc = Carbon::parse($creada, 'America/Bogota')->utc();
        DB::table('ordenes')->insert([
            'id' => $id, 'estado' => $estado, 'cliente_id' => 1, 'tienda_id' => $tienda, 'vendedor_id' => $vendedor,
            'valor_total' => $valor, 'costo_envio' => $costoEnvio, 'numero_orden' => 4000 + $id,
            'created_at' => $utc, 'updated_at' => $utc,
        ]);
        DB::table('orden_items')->insert([
            'orden_id' => $id, 'producto_id' => 1, 'cantidad' => 1, 'precio_unitario' => $valor - $costoEnvio,
            'cantidad_entregada' => $estado === 'entregado' ? 1 : 0, 'fecha_entrega_prom' => $prometido,
        ]);
        foreach ($pagos as [$monto, $cuando]) {
            DB::table('pagos')->insert(['orden_id' => $id, 'monto' => $monto, 'created_at' => Carbon::parse($cuando, 'America/Bogota')->utc()]);
        }
    }

    private function usuario(string $rol, array $extra = []): Usuario
    {
        // Como en la base: el supervisor trae Despacho; quien no vende no trae los módulos de venta.
        $base = match ($rol) {
            'supervisor' => ['acceso_despacho' => true, 'acceso_produccion' => true],
            'vendedor'   => [],
            default      => ['acceso_nueva_orden' => false, 'acceso_cotizaciones' => false],
        };
        return Usuario::forceCreate(['nombre' => ucfirst($rol), 'rol' => $rol, 'activo' => true] + $extra + $base);
    }

    private function indicadores(Usuario $u): array
    {
        return $this->actingAs($u)->getJson('/api/inicio/indicadores')->assertOk()->json();
    }

    /** [clave_seccion => [clave_tarjeta => tarjeta]] */
    private function porClave(array $r): array
    {
        $out = [];
        foreach ($r['secciones'] as $s) {
            foreach ($s['tarjetas'] as $t) $out[$s['clave']][$t['clave']] = $t;
        }
        return $out;
    }

    public function test_la_supervisora_ve_el_negocio_con_las_cuentas_de_cada_modulo(): void
    {
        $c = $this->porClave($this->indicadores($this->usuario('supervisor')));

        // Vendido: hoy la #1 sin el flete; el mes además la #2, #3 y #6. Ni la cancelada ni la de noviembre.
        $this->assertEquals(5000000 + 3000000 + 4000000 + 1000000, $c['negocio']['vendido']['valor']);
        $this->assertStringContainsString('Hoy $5.000.000', $c['negocio']['vendido']['detalle']);
        // Cobrado: por fecha del pago; el anticipo de la cancelada entró hoy.
        $this->assertEquals(2000000 + 3000000 + 3000000 + 500000 + 1000000, $c['negocio']['cobrado']['valor']);
        $this->assertStringContainsString('Hoy $2.500.000', $c['negocio']['cobrado']['detalle']);
        // Por cobrar: #1 debe $3.100.000 y #3 $1.000.000 (Cartera).
        $this->assertEquals(4100000, $c['negocio']['por_cobrar']['valor']);
        // Atrasadas: solo la #2.
        $this->assertSame(1, $c['negocio']['atrasadas']['valor']);
        $this->assertSame('peligro', $c['negocio']['atrasadas']['tono']);

        // Metas: lo que cuenta (50 % pagado) contra la meta, como Bonificaciones.
        $this->assertEquals(10000000, $c['metas']['meta_1']['valor']);
        $this->assertEquals(25.0, $c['metas']['meta_1']['pct']);
        $this->assertStringContainsString('$2.000.000 sin la mitad pagada', $c['metas']['meta_1']['detalle']);
        $this->assertSame('bien', $c['metas']['meta_2']['tono']);

        // Despacho y taller también los ve.
        $this->assertSame(1, $c['despacho']['listas']['valor']);
        $this->assertArrayHasKey('taller', $c);
    }

    public function test_el_vendedor_ve_su_tienda_y_lo_suyo_sin_la_plata_de_la_empresa(): void
    {
        $gladys = $this->usuario('vendedor', ['tienda_default_id' => 1]);
        // Una cotización suya que vence pasado mañana y una de otra persona.
        DB::table('ordenes')->insert([
            ['estado' => 'cotizacion', 'vendedor_id' => $gladys->id, 'tienda_id' => 1, 'cotizacion_estado' => 'abierta', 'cotizacion_valida_hasta' => '2026-12-24'],
            ['estado' => 'cotizacion', 'vendedor_id' => 999, 'tienda_id' => 1, 'cotizacion_estado' => 'abierta', 'cotizacion_valida_hasta' => '2026-12-24'],
        ]);

        $r = $this->indicadores($gladys);
        $c = $this->porClave($r);

        $this->assertArrayNotHasKey('negocio', $c);
        $this->assertArrayNotHasKey('metas', $c);
        $this->assertArrayNotHasKey('despacho', $c);
        // Solo la meta de El Edén.
        $this->assertArrayHasKey('meta_1', $c['mio']);
        $this->assertArrayNotHasKey('meta_2', $c['mio']);
        $this->assertSame(1, $c['mio']['cotizaciones']['valor']);
        // Atrasadas y lo que deben: lo de su tienda (#2 atrasada; #1 debe $3.100.000).
        $this->assertSame(1, $c['mio']['atrasadas']['valor']);
        $this->assertEquals(3100000, $c['mio']['por_cobrar']['valor']);
        // La #3 de Norte (esta semana) no es de su tienda.
        $this->assertSame(0, $c['mio']['entregas_semana']['valor']);
    }

    public function test_el_taller_ve_sus_piezas_y_el_paso_mas_cargado(): void
    {
        DB::table('tipos_proceso')->insert([['clave' => 'tapiceria', 'nombre' => 'Tapicería'], ['clave' => 'lijado', 'nombre' => 'Lijado']]);
        $p = fn (string $estado, ?string $fecha) => DB::table('produccion')->insertGetId(['estado' => $estado, 'fecha_compromiso' => $fecha]);
        $a = $p('en_proceso', '2026-12-18');   // atrasada por fecha
        $b = $p('retrasado', null);            // marcada retrasada
        $c = $p('pendiente', '2026-12-24');    // sin arrancar, pronto
        $d = $p('en_proceso', '2027-01-10');
        $p('listo', '2026-12-01');             // ya salió del taller: no cuenta
        foreach ([[$a, 'tapiceria'], [$b, 'tapiceria'], [$d, 'lijado']] as [$id, $paso]) {
            DB::table('produccion_pasos')->insert(['produccion_id' => $id, 'tipo_proceso' => $paso, 'estado' => 'en_proceso']);
        }

        $jefe = $this->usuario('operario', ['gestiona_produccion' => true, 'acceso_produccion' => true]);
        $s = $this->porClave($this->indicadores($jefe));

        $this->assertSame(['taller'], array_keys($s));
        $this->assertSame(2, $s['taller']['piezas_atrasadas']['valor']);
        $this->assertStringContainsString('De 4 en el taller', $s['taller']['piezas_atrasadas']['detalle']);
        $this->assertSame(1, $s['taller']['sin_arrancar']['valor']);
        $this->assertSame(2, $s['taller']['cuello']['valor']);
        $this->assertStringStartsWith('Tapicería', $s['taller']['cuello']['detalle']);
    }

    public function test_quien_no_vende_ni_maneja_nada_no_ve_numeros(): void
    {
        $r = $this->indicadores($this->usuario('conductor'));
        $this->assertSame([], $r['secciones']);
    }
}
