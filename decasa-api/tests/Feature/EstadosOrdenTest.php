<?php

namespace Tests\Feature;

use App\Models\Orden;
use App\Support\EstadosOrden;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * La tabla de estados de la orden y su vigilante (ver EstadosOrden).
 */
class EstadosOrdenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('ordenes', function (Blueprint $t) {
            $t->id();
            $t->string('estado')->default('pendiente_anticipo');
            $t->unsignedBigInteger('vendedor_id')->nullable();
            $t->unsignedBigInteger('tienda_id')->nullable();
            $t->timestamp('listo_entrega_at')->nullable();
            $t->timestamps();
        });
    }

    private function orden(string $estado): Orden
    {
        return Orden::create(['estado' => $estado]);
    }

    // ── La tabla ─────────────────────────────────────────────────────────────

    public function test_la_tabla_solo_nombra_estados_que_existen(): void
    {
        $estados = array_keys(EstadosOrden::NOMBRES);

        $this->assertEqualsCanonicalizing($estados, array_keys(EstadosOrden::PASOS));
        foreach (EstadosOrden::PASOS as $de => $a) {
            $this->assertEmpty(array_diff($a, $estados), "PASOS[$de] nombra un estado que no existe");
            $this->assertNotContains($de, $a, "PASOS[$de] se nombra a sí mismo");
        }
    }

    /**
     * Lo que una persona puede pedir a mano tiene que poderlo hacer el sistema:
     * si no, el botón dejaría un paso que el vigilante marca como raro.
     */
    public function test_lo_de_a_mano_es_parte_de_lo_que_el_sistema_puede(): void
    {
        foreach (EstadosOrden::A_MANO as $de => $a) {
            $this->assertArrayHasKey($de, EstadosOrden::PASOS);
            $this->assertEmpty(array_diff($a, EstadosOrden::PASOS[$de]), "A_MANO[$de] tiene un paso que PASOS no deja");
        }
    }

    public function test_de_cancelado_no_se_sale(): void
    {
        $this->assertSame([], EstadosOrden::PASOS['cancelado']);
        $this->assertFalse(EstadosOrden::sePuede('cancelado', 'entregado'));
        $this->assertTrue(EstadosOrden::sePuede('cancelado', 'cancelado'));
    }

    // ── El vigilante ─────────────────────────────────────────────────────────

    public function test_un_paso_de_la_tabla_se_guarda(): void
    {
        $o = $this->orden('pendiente_anticipo');
        $o->update(['estado' => 'listo_entrega']);

        $this->assertSame('listo_entrega', $o->fresh()->estado);
    }

    /** En las pruebas (estricto) un paso fuera de la tabla revienta y no se guarda. */
    public function test_en_estricto_un_paso_fuera_de_la_tabla_revienta(): void
    {
        config(['app.estados_orden_estricto' => true]);
        $o = $this->orden('cancelado');

        try {
            $o->update(['estado' => 'entregado']);
            $this->fail('Debió frenar cancelado → entregado');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('"Cancelado" a "Entregado"', $e->getMessage());
        }

        $this->assertSame('cancelado', $o->fresh()->estado);
    }

    /**
     * En producción no se frena: una entrega a mitad de camino no se puede
     * caer por un camino que las pruebas no cubrían. Queda en el log con la
     * línea que lo hizo, para agregarlo a la tabla o corregirlo.
     */
    public function test_sin_estricto_se_guarda_y_queda_en_el_log(): void
    {
        config(['app.estados_orden_estricto' => false]);
        Log::spy();
        $o = $this->orden('cancelado');

        $o->update(['estado' => 'entregado']);

        $this->assertSame('entregado', $o->fresh()->estado);
        Log::shouldHaveReceived('warning')->once()->withArgs(function ($msg, $ctx) use ($o) {
            return str_starts_with($msg, '[estado-orden]')
                && $ctx['orden'] === $o->id && $ctx['de'] === 'cancelado' && $ctx['a'] === 'entregado'
                && str_starts_with((string) $ctx['sitio'], 'tests/');
        });
    }

    /** Lo que no toca el estado ni se mira. */
    public function test_cambiar_otra_cosa_no_pasa_por_la_tabla(): void
    {
        config(['app.estados_orden_estricto' => true]);
        $o = $this->orden('cancelado');

        $o->update(['vendedor_id' => 7]);

        $this->assertSame(7, (int) $o->fresh()->vendedor_id);
    }
}
