<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Reportes → Entradas y Finanzas → Entradas (usuario, 2027-01-02): la caja solo
 * lleva el efectivo; aquí queda también lo que entra por transferencia, tarjeta
 * y Addi, con el registro de cada entrada.
 *
 * Hoy es el 20 de octubre de 2026. El esquema se monta a mano (SQLite).
 */
class EntradasDePlataTest extends TestCase
{
    private int $orden;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-20 15:00:00', 'America/Bogota'));

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('acceso_reportes')->default(false); $t->boolean('acceso_finanzas')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->boolean('activa')->default(true); });
        Schema::create('clientes', function (Blueprint $t) { $t->id(); $t->string('nombre'); });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id')->nullable(); $t->unsignedBigInteger('vendedor_id')->nullable();
            $t->unsignedBigInteger('cliente_id')->nullable(); $t->string('contacto_nombre')->nullable();
            $t->string('estado')->default('en_produccion'); $t->string('serie')->nullable(); $t->integer('serie_numero')->nullable();
            $t->integer('numero_orden')->nullable(); $t->string('numero_anulado')->nullable();
            $t->decimal('valor_total', 15, 2)->default(0); $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->boolean('es_restauracion')->default(false);
            $t->decimal('precio_unitario', 15, 2)->default(0); $t->integer('cantidad')->default(1);
        });
        Schema::create('cuentas_bancarias', function (Blueprint $t) { $t->id(); $t->string('nombre'); });
        Schema::create('pagos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->unsignedBigInteger('vendedor_id')->nullable(); $t->string('tipo')->nullable(); $t->string('metodo')->nullable();
            $t->decimal('monto', 15, 2)->default(0); $t->string('referencia')->nullable();
            $t->unsignedBigInteger('despacho_item_id')->nullable(); $t->unsignedBigInteger('cuenta_bancaria_id')->nullable();
            $t->string('comprobante_url')->nullable(); $t->json('comprobante_fotos')->nullable(); $t->timestamps();
        });

        DB::table('tiendas')->insert([['id' => 1, 'nombre' => 'Norte'], ['id' => 2, 'nombre' => 'El Edén']]);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Cliente Uno']);
        DB::table('cuentas_bancarias')->insert(['id' => 7, 'nombre' => 'Banco A']);
        DB::table('usuarios')->insert([
            ['id' => 1, 'nombre' => 'Jefa', 'rol' => 'supervisor', 'acceso_reportes' => true, 'acceso_finanzas' => true],
            ['id' => 2, 'nombre' => 'Vendedora', 'rol' => 'vendedor', 'acceso_reportes' => false, 'acceso_finanzas' => false],
            ['id' => 3, 'nombre' => 'Contadora', 'rol' => 'vendedor', 'acceso_reportes' => false, 'acceso_finanzas' => true],
        ]);
        $this->orden = $this->orden(['numero_orden' => 1300, 'cliente_id' => 1]);
    }

    private function orden(array $datos = []): int
    {
        return DB::table('ordenes')->insertGetId($datos + [
            'tienda_id' => 1, 'vendedor_id' => 2, 'valor_total' => 10_000_000, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function pago(?string $metodo, float $monto, array $datos = [], string $cuando = '2026-10-10 10:00:00'): int
    {
        return DB::table('pagos')->insertGetId($datos + [
            'orden_id' => $this->orden, 'tienda_id' => 1, 'vendedor_id' => 2, 'tipo' => 'abono', 'metodo' => $metodo, 'monto' => $monto,
            'created_at' => Carbon::parse($cuando, 'America/Bogota')->utc()->toDateTimeString(),
        ]);
    }

    private function pedir(string $ruta, int $quien = 1)
    {
        return $this->actingAs(Usuario::find($quien))->getJson("/api/{$ruta}");
    }

    private function medios(array $resumen): array
    {
        return array_column($resumen['por_medio'], 'neto', 'medio');
    }

    public function test_suma_cada_medio_y_cuadra_con_lo_cobrado_de_reportes(): void
    {
        $this->pago('efectivo', 1_000_000);
        $this->pago('efectivo', 300_000, ['despacho_item_id' => 9]);
        $this->pago('transferencia', 2_000_000);
        $this->pago('tarjeta', 500_000, ['tienda_id' => 2]);
        $this->pago('addi', 400_000);
        $this->pago(null, 50_000);
        $this->pago('transferencia', -200_000, ['tipo' => 'reembolso']);

        $r = $this->pedir('reportes/entradas?periodo=mes')->assertOk()->json('resumen');

        $this->assertEquals(
            ['efectivo' => 1_300_000, 'transferencia' => 1_800_000, 'tarjeta' => 500_000, 'addi' => 400_000, 'otro' => 50_000],
            $this->medios($r)
        );
        $this->assertEquals(4_050_000, $r['total']);
        $this->assertEquals(2_750_000, $r['sin_efectivo']);
        $this->assertEquals(200_000, $r['devuelto']);
        $this->assertEquals(300_000, $r['efectivo_al_entregar'], 'lo cobrado al entregar no pasó por la caja');
        // La tarjeta la recibió El Edén aunque la orden es de Norte.
        $this->assertEquals([['Norte', 3_550_000], ['El Edén', 500_000]],
            array_map(fn ($t) => [$t['tienda'], $t['total']], $r['por_tienda']));

        $cobrado = $this->pedir('reportes/ventas?periodo=mes')->assertOk()->json('resumen.total_cobrado');
        $this->assertEquals($cobrado, $r['total'], 'la misma plata que el "cobrado" de Reportes');
    }

    public function test_finanzas_da_lo_mismo_que_reportes(): void
    {
        $this->pago('tarjeta', 700_000);
        $this->pago('transferencia', 900_000, [], '2026-09-15 10:00:00');

        $finanzas = $this->pedir('finanzas/entradas?mes=2026-10')->assertOk()->json();
        $reportes = $this->pedir('reportes/entradas?desde=2026-10-01&hasta=2026-10-31')->assertOk()->json();
        $this->assertSame($reportes, $finanzas);
        $this->assertEquals(700_000, $finanzas['resumen']['total']);
        $this->assertEquals(900_000, $this->pedir('finanzas/entradas?mes=2026-09')->json('resumen.total'));
    }

    public function test_el_registro_dice_de_quien_es_cada_entrada_y_se_filtra_por_medio(): void
    {
        $this->pago('efectivo', 100_000);
        $this->pago('transferencia', 200_000, [
            'referencia' => 'ABC123', 'cuenta_bancaria_id' => 7, 'comprobante_fotos' => json_encode(['https://res.cloudinary.com/x/a.jpg']),
        ], '2026-10-12 10:00:00');
        $this->pago('tarjeta', 300_000, ['orden_id' => $this->orden(['serie' => 'FV2', 'serie_numero' => 4, 'contacto_nombre' => 'Sin ficha'])], '2026-10-13 10:00:00');

        $filas = $this->pedir('reportes/entradas?periodo=mes&medio=sin_efectivo')->assertOk()->json('registro.filas');
        $this->assertSame(['tarjeta', 'transferencia'], array_column($filas, 'medio'), 'la más reciente primero y sin el efectivo');
        $this->assertSame(['FV2-4', '#1300'], array_column($filas, 'orden'));
        $this->assertSame('Sin ficha', $filas[0]['cliente']);
        $this->assertSame(
            ['Cliente Uno', 'Norte', 'Vendedora', 'ABC123', 'Banco A', ['https://res.cloudinary.com/x/a.jpg'], '2026-10-12'],
            [$filas[1]['cliente'], $filas[1]['tienda'], $filas[1]['registro'], $filas[1]['referencia'], $filas[1]['cuenta'], $filas[1]['fotos'], $filas[1]['dia']]
        );

        $this->assertCount(3, $this->pedir('reportes/entradas?periodo=mes')->json('registro.filas'));
        $this->assertCount(1, $this->pedir('reportes/entradas?periodo=mes&medio=tarjeta')->json('registro.filas'));
        $this->pedir('reportes/entradas?medio=cheque')->assertStatus(422);
    }

    /** Pasar un saldo a favor de una orden a otra no es plata que entra. */
    public function test_el_saldo_pasado_entre_ordenes_no_es_una_entrada(): void
    {
        $this->pago('tarjeta', 800_000);
        $otra = $this->orden(['numero_orden' => 1301, 'tienda_id' => 2]);
        $this->pago(null, -300_000, ['tipo' => 'traslado_saldo']);
        $this->pago(null, 300_000, ['tipo' => 'traslado_saldo', 'orden_id' => $otra, 'tienda_id' => 2]);

        $d = $this->pedir('reportes/entradas?periodo=mes')->json();
        $this->assertEquals(800_000, $d['resumen']['total']);
        $this->assertEquals(0, $d['resumen']['saldo_pasado']);
        $this->assertCount(1, $d['registro']['filas']);

        $eden = $this->pedir('reportes/entradas?periodo=mes&tienda_id=2')->json('resumen');
        $this->assertEquals(0, $eden['total']);
        $this->assertEquals(300_000, $eden['saldo_pasado'], 'la tienda que lo recibió lo ve aparte');
    }

    public function test_canceladas_si_y_borradores_no(): void
    {
        $this->pago('transferencia', 100_000, ['orden_id' => $this->orden(['numero_orden' => 1302, 'estado' => 'cancelado'])]);
        $this->pago('transferencia', 900_000, ['orden_id' => $this->orden(['estado' => 'borrador'])]);

        $d = $this->pedir('reportes/entradas?periodo=mes')->json();
        $this->assertEquals(100_000, $d['resumen']['total']);
        $this->assertTrue($d['registro']['filas'][0]['cancelada']);
    }

    /** Un pago del 31 a las 8 p. m. (1 de noviembre en UTC) es de octubre. */
    public function test_el_dia_es_el_de_bogota(): void
    {
        $this->pago('tarjeta', 100_000, [], '2026-10-31 20:00:00');

        $this->assertEquals(0, $this->pedir('finanzas/entradas?mes=2026-11')->json('resumen.total'));
        $oct = $this->pedir('finanzas/entradas?mes=2026-10')->json();
        $this->assertEquals(100_000, $oct['resumen']['por_dia']['2026-10-31']['tarjeta']);
        $this->assertSame('2026-10-31', $oct['registro']['filas'][0]['dia']);
    }

    public function test_las_paginas_no_repiten_ni_saltan_y_el_excel_trae_todas(): void
    {
        for ($i = 0; $i < 60; $i++) $this->pago('tarjeta', 1_000 + $i);

        $uno = $this->pedir('reportes/entradas?periodo=mes')->json('registro');
        $dos = $this->pedir('reportes/entradas?periodo=mes&pagina=2')->json();
        $this->assertTrue($uno['hay_mas']);
        $this->assertFalse($dos['registro']['hay_mas']);
        $this->assertNull($dos['resumen'], 'los totales solo con la primera página');
        $ids = array_merge(array_column($uno['filas'], 'id'), array_column($dos['registro']['filas'], 'id'));
        $this->assertCount(60, array_unique($ids));

        $this->assertCount(60, $this->pedir('reportes/entradas?periodo=mes&todas=1')->json('filas'));
    }

    public function test_solo_quien_tiene_el_modulo(): void
    {
        $this->pedir('reportes/entradas', 2)->assertForbidden();
        $this->pedir('finanzas/entradas', 2)->assertForbidden();
        $this->pedir('reportes/entradas', 3)->assertForbidden();
        $this->pedir('finanzas/entradas', 3)->assertOk();
    }
}
