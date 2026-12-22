<?php

namespace Tests\Feature;

use App\Models\Produccion;
use App\Models\SurtidoTienda;
use App\Support\EstadosOrden;
use App\Support\EstadosProduccion;
use App\Support\EstadosSurtido;
use App\Support\EstadosSurtidoTienda;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Las tablas de estados del taller y de los surtidos (y las reglas que
 * comparten todas, la de órdenes incluida). Ver TablaDeEstados.
 */
class EstadosTallerYSurtidosTest extends TestCase
{
    private const TABLAS = [
        EstadosOrden::class,
        EstadosProduccion::class,
        EstadosSurtido::class,
        EstadosSurtidoTienda::class,
    ];

    /**
     * Los estados que deja guardar la base (los ENUM de las migraciones). Si
     * se agrega uno, hay que ponerlo en su tabla: si no, todo paso hacia él
     * sale como raro.
     */
    private const DE_LA_BASE = [
        EstadosProduccion::class    => ['pendiente', 'en_proceso', 'listo', 'retrasado', 'entregado', 'cancelado', 'pendiente_despachador', 'en_reserva'],
        EstadosSurtido::class       => ['programado', 'enviado', 'completado', 'rechazado_parcial', 'cancelado'],
        EstadosSurtidoTienda::class => ['pendiente', 'aceptado', 'rechazado', 'cancelado'],
    ];

    public function test_cada_tabla_solo_nombra_estados_que_existen(): void
    {
        foreach (self::TABLAS as $tabla) {
            $estados = array_keys($tabla::NOMBRES);
            $this->assertEqualsCanonicalizing($estados, array_keys($tabla::PASOS), $tabla);
            foreach ($tabla::PASOS as $de => $a) {
                $this->assertEmpty(array_diff($a, $estados), "$tabla: PASOS[$de] nombra un estado que no existe");
                $this->assertNotContains($de, $a, "$tabla: PASOS[$de] se nombra a sí mismo");
            }
        }
    }

    public function test_las_tablas_tienen_los_estados_de_la_base(): void
    {
        foreach (self::DE_LA_BASE as $tabla => $estados) {
            $this->assertEqualsCanonicalizing($estados, array_keys($tabla::NOMBRES), $tabla);
        }
    }

    /**
     * Las cancelaciones en bloque (`Produccion::whereIn(...)->update(cancelado)`)
     * no pasan por el vigilante; todas filtran que no esté cancelada ni
     * entregada. Que la tabla deje cancelar desde lo demás que puede tener una
     * pieza de una orden (una de la Reserva nunca entra a esas consultas).
     */
    public function test_lo_que_se_cancela_en_bloque_esta_en_la_tabla(): void
    {
        foreach (['pendiente', 'en_proceso', 'retrasado', 'pendiente_despachador', 'listo'] as $de) {
            $this->assertTrue(EstadosProduccion::sePuede($de, 'cancelado'), $de);
        }
        $this->assertTrue(EstadosProduccion::sePuede('retrasado', 'en_proceso'), 'moverFechaCompromiso');
    }

    // ── El vigilante en cada modelo ──────────────────────────────────────────

    private function crearTablaProduccion(): void
    {
        Schema::create('produccion', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('orden_item_id')->nullable();
            $t->string('destino')->nullable();
            $t->unsignedBigInteger('producto_id')->nullable();
            $t->string('estado')->default('pendiente');
            $t->timestamps();
        });
    }

    public function test_una_pieza_cancelada_no_pasa_a_lista_en_estricto(): void
    {
        config(['app.estados_orden_estricto' => true]);
        $this->crearTablaProduccion();
        $p = Produccion::create(['estado' => 'cancelado']);

        try {
            $p->update(['estado' => 'listo']);
            $this->fail('Debió frenar cancelado → listo');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('una pieza del taller de "Cancelado" a "Listo"', $e->getMessage());
        }

        $this->assertSame('cancelado', $p->fresh()->estado);
    }

    public function test_sin_estricto_la_pieza_se_guarda_y_queda_en_el_log(): void
    {
        config(['app.estados_orden_estricto' => false]);
        Log::spy();
        $this->crearTablaProduccion();
        $p = Produccion::create(['estado' => 'entregado']);

        $p->update(['estado' => 'en_proceso']);

        $this->assertSame('en_proceso', $p->fresh()->estado);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($msg, $ctx) =>
            str_starts_with($msg, '[estado-produccion]') && $ctx['produccion'] === $p->id
            && $ctx['de'] === 'entregado' && $ctx['a'] === 'en_proceso');
    }

    public function test_lo_respondido_de_un_surtido_no_cambia(): void
    {
        config(['app.estados_orden_estricto' => true]);
        Schema::create('surtido_tiendas', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('surtido_id')->nullable();
            $t->unsignedBigInteger('tienda_id')->nullable();
            $t->string('estado')->default('pendiente');
        });
        $st = SurtidoTienda::create(['surtido_id' => 1, 'tienda_id' => 1, 'estado' => 'pendiente']);

        $st->update(['estado' => 'aceptado']);
        $this->assertSame('aceptado', $st->fresh()->estado);

        $this->expectException(\DomainException::class);
        $st->update(['estado' => 'rechazado']);
    }
}
