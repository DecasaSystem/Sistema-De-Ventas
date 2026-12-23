<?php

namespace Tests\Feature;

use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\Produccion;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * "Atrasado" mira solo lo que al cliente todavía le falta (usuario, 2026-12-07).
 *
 * Caso real, #1328: base y 4 sillas prometidas el 4 de dic se entregaron el 5;
 * el sofá cama quedó para el 30 de enero. La orden salía "⚠ Atrasado" porque
 * se miraba también la fecha de lo ya entregado. Si la base o las sillas no se
 * hubieran entregado, ahí sí estaría atrasada.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class AtrasadoSoloLoQueFaltaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 7 de diciembre, mediodía en Bogotá.
        Carbon::setTestNow(Carbon::parse('2026-12-07 17:00:00', 'UTC'));

        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->string('estado')->default('en_produccion'); $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('producto_id')->nullable();
            $t->integer('cantidad')->default(1); $t->integer('cantidad_entregada')->default(0);
            $t->date('devuelto_en')->nullable(); $t->date('fecha_entrega_prom')->nullable();
            $t->timestamps();
        });
        Schema::create('produccion', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_item_id'); $t->date('fecha_compromiso')->nullable();
            $t->string('estado')->default('pendiente');
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function item(Orden $o, string $fecha, int $cant, int $entregadas, ?string $devuelto = null): OrdenItem
    {
        return OrdenItem::forceCreate([
            'orden_id' => $o->id, 'producto_id' => 1, 'cantidad' => $cant,
            'cantidad_entregada' => $entregadas, 'fecha_entrega_prom' => $fecha, 'devuelto_en' => $devuelto,
        ]);
    }

    /** La #1328: base ×1 y sillas ×4 (4 dic) entregadas; sofá (30 ene) en el taller. */
    private function orden1328(bool $sillasEntregadas = true): Orden
    {
        $o = Orden::forceCreate(['estado' => 'en_produccion']);
        $this->item($o, '2026-12-04', 1, 1);
        $this->item($o, '2026-12-04', 4, $sillasEntregadas ? 4 : 0);
        $this->item($o, '2027-01-30', 1, 0);
        return $o->fresh('items');
    }

    private function atrasadas(): array
    {
        return Orden::query()->atrasadas()->pluck('id')->all();
    }

    public function test_lo_ya_entregado_no_deja_la_orden_atrasada(): void
    {
        $o = $this->orden1328();

        $this->assertFalse($o->estaAtrasada());
        $this->assertNotContains($o->id, $this->atrasadas());
    }

    public function test_si_falta_algo_con_la_fecha_vencida_si_esta_atrasada(): void
    {
        $o = $this->orden1328(sillasEntregadas: false);

        $this->assertTrue($o->estaAtrasada());
        $this->assertContains($o->id, $this->atrasadas());
    }

    /** La fecha de la tarjeta de la lista (usuario, 2026-12-23). */
    public function test_la_tarjeta_dice_cuando_se_entrega(): void
    {
        $hoy = \Carbon\Carbon::parse('2026-12-23');

        // Al día: la última, igual que en el detalle.
        $this->assertSame('2027-01-30', $this->orden1328()->fechaEntregaDeLaTarjeta($hoy)->toDateString());

        // Atrasada: la de lo que quedó debiendo, no la de enero.
        $tarde = $this->orden1328(sillasEntregadas: false);
        $this->assertSame('2026-12-04', $tarde->fechaEntregaDeLaTarjeta($hoy)->toDateString());
    }

    public function test_por_fecha_de_entrega_salen_las_de_espera_y_las_atrasadas(): void
    {
        \Carbon\Carbon::setTestNow('2026-12-23 15:00:00');
        $con = function (string $estado, ?string $fecha): int {
            $o = Orden::forceCreate(['estado' => $estado]);
            OrdenItem::forceCreate(['orden_id' => $o->id, 'producto_id' => 1, 'cantidad' => 1,
                'cantidad_entregada' => 0, 'fecha_entrega_prom' => $fecha]);
            return $o->id;
        };

        $enero    = $con('pendiente_anticipo', '2027-01-15');
        $sinFecha = $con('pendiente_anticipo', null);
        $tarde    = $con('en_produccion', '2026-12-04');
        $pronto   = $con('pendiente_anticipo', '2026-12-28');
        $con('en_produccion', '2026-12-30');          // va al día y no está en espera
        $con('entregado', '2026-12-01');

        $ids = fn (bool $lejanas) => Orden::query()->esperaOAtrasadas()
            ->porFechaDeEntrega($lejanas)->pluck('id')->all();

        $this->assertSame([$tarde, $pronto, $enero, $sinFecha], $ids(false));
        $this->assertSame([$enero, $pronto, $tarde, $sinFecha], $ids(true));
    }

    public function test_si_falta_una_parte_de_lo_vencido_sigue_atrasada(): void
    {
        $o = Orden::forceCreate(['estado' => 'en_produccion']);
        $this->item($o, '2026-12-04', 4, 2);   // se entregaron 2 de las 4 sillas

        $this->assertTrue($o->fresh('items')->estaAtrasada());
        $this->assertContains($o->id, $this->atrasadas());
    }

    public function test_lo_devuelto_no_cuenta(): void
    {
        $o = Orden::forceCreate(['estado' => 'en_produccion']);
        $this->item($o, '2026-12-04', 1, 0, devuelto: '2026-12-05');
        $this->item($o, '2027-01-30', 1, 0);

        $this->assertFalse($o->fresh('items')->estaAtrasada());
        $this->assertNotContains($o->id, $this->atrasadas());
    }

    public function test_la_fecha_de_hoy_todavia_no_es_atraso(): void
    {
        $o = Orden::forceCreate(['estado' => 'en_produccion']);
        $this->item($o, '2026-12-07', 1, 0);

        $this->assertFalse($o->fresh('items')->estaAtrasada());
        $this->assertNotContains($o->id, $this->atrasadas());
    }

    public function test_una_orden_cerrada_nunca_esta_atrasada(): void
    {
        $o = $this->orden1328(sillasEntregadas: false);
        $o->update(['estado' => 'cancelado']);

        $this->assertFalse($o->fresh('items')->estaAtrasada());
        $this->assertNotContains($o->id, $this->atrasadas());
    }

    public function test_dar_una_fecha_nueva_le_quita_el_retrasado_a_la_pieza(): void
    {
        $o    = $this->orden1328();
        $sofa = $o->items->last();
        DB::table('produccion')->insert(['orden_item_id' => $sofa->id, 'fecha_compromiso' => '2026-12-04', 'estado' => 'retrasado']);

        Produccion::moverFechaCompromiso($sofa->id, '2027-01-30');

        $p = DB::table('produccion')->where('orden_item_id', $sofa->id)->first();
        $this->assertSame('2027-01-30', substr($p->fecha_compromiso, 0, 10));
        $this->assertSame('en_proceso', $p->estado);
    }

    public function test_una_fecha_que_ya_paso_no_le_quita_el_retrasado(): void
    {
        $o    = $this->orden1328();
        $sofa = $o->items->last();
        DB::table('produccion')->insert(['orden_item_id' => $sofa->id, 'fecha_compromiso' => '2026-12-01', 'estado' => 'retrasado']);

        Produccion::moverFechaCompromiso($sofa->id, '2026-12-05');

        $this->assertSame('retrasado', DB::table('produccion')->where('orden_item_id', $sofa->id)->value('estado'));
    }
}
