<?php

namespace Tests\Feature;

use App\Http\Controllers\OrdenController;
use App\Models\Orden;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Buscar una orden por su número, sea de la serie que sea.
 *
 * La venta normal lleva el consecutivo (#2567), la de descuento especial
 * "FV2-45" y la restauración "R-1098". Antes una restauración solo aparecía
 * escribiendo "R-1098" completo: "1098" a secas no la encontraba, y "R" o
 * "fv2" no traían nada.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class BuscarOrdenPorNumeroTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('clientes', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('telefono')->nullable();
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('cliente_id')->nullable();
            $t->unsignedInteger('numero_orden')->nullable();
            $t->string('serie')->nullable(); $t->unsignedInteger('serie_numero')->nullable();
            $t->string('numero_anulado')->nullable();
            $t->string('estado')->default('pendiente_anticipo');
            $t->string('contacto_nombre')->nullable(); $t->string('contacto_telefono')->nullable();
        });

        DB::table('clientes')->insert([
            ['id' => 1, 'nombre' => 'Rosa Martínez'],
            ['id' => 2, 'nombre' => 'Carlos Pérez'],
        ]);
        DB::table('ordenes')->insert([
            ['id' => 1, 'cliente_id' => 2, 'numero_orden' => 2567, 'serie' => null,  'serie_numero' => null],
            ['id' => 2, 'cliente_id' => 2, 'numero_orden' => 12567, 'serie' => null, 'serie_numero' => null],
            ['id' => 3, 'cliente_id' => 2, 'numero_orden' => null, 'serie' => 'R',   'serie_numero' => 1098],
            ['id' => 4, 'cliente_id' => 2, 'numero_orden' => null, 'serie' => 'R',   'serie_numero' => 1099],
            ['id' => 5, 'cliente_id' => 2, 'numero_orden' => null, 'serie' => 'FV2', 'serie_numero' => 45],
            ['id' => 6, 'cliente_id' => 2, 'numero_orden' => null, 'serie' => 'FV2', 'serie_numero' => 450],
            ['id' => 7, 'cliente_id' => 2, 'numero_orden' => null, 'serie' => 'FV2', 'serie_numero' => 7],
            ['id' => 8, 'cliente_id' => 1, 'numero_orden' => 3000, 'serie' => null,  'serie_numero' => null],
        ]);
    }

    /** Los ids que encuentra la búsqueda, en el orden en que salen. */
    private function buscar(string $texto): array
    {
        $query = Orden::query();
        $metodo = new \ReflectionMethod(OrdenController::class, 'buscarPorClienteONumero');
        $metodo->invoke(app(OrdenController::class), $query, $texto);

        return $query->orderBy('id')->pluck('id')->all();
    }

    public function test_un_numero_solo_encuentra_tambien_las_series(): void
    {
        // "1098" es la restauración R-1098; antes no aparecía.
        $this->assertSame([3], $this->buscar('1098'));
        // "45" trae la FV2-45 y la FV2-450, que lo contienen.
        $this->assertSame([5, 6], $this->buscar('45'));
    }

    public function test_el_consecutivo_se_sigue_buscando_por_pedazos(): void
    {
        $this->assertSame([1, 2], $this->buscar('2567'));
        $this->assertSame([1, 2], $this->buscar('#2567'));
    }

    public function test_la_serie_sola_lista_todas_las_suyas(): void
    {
        // "R" es la serie de restauración: no trae a Rosa ni a Carlos por la
        // erre de su nombre, que llenaría la lista de lo que no se buscó.
        $this->assertSame([3, 4], $this->buscar('R'));
        $this->assertSame([3, 4], $this->buscar('r'));
        $this->assertSame([3, 4], $this->buscar('R-'));
        $this->assertSame([5, 6, 7], $this->buscar('fv2'));
        $this->assertSame([5, 6, 7], $this->buscar('FV2-'));
    }

    public function test_serie_con_numero_trae_las_que_empiezan_asi(): void
    {
        $this->assertSame([5, 6], $this->buscar('FV2-45'));
        $this->assertSame([5, 6], $this->buscar('fv2 45'));
        $this->assertSame([5, 6], $this->buscar('fv245'));
        $this->assertSame([3, 4], $this->buscar('r-109'));
        $this->assertSame([3], $this->buscar('R-1098'));
    }

    public function test_la_exacta_sale_primero(): void
    {
        $query = Orden::query();
        (new \ReflectionMethod(OrdenController::class, 'buscarPorClienteONumero'))
            ->invoke(app(OrdenController::class), $query, 'FV2-45');
        // Sin el orden de relevancia la 450 y la 45 saldrían en cualquier orden.
        $this->assertSame([5, 6], $query->orderByDesc('id')->pluck('id')->all());
    }

    public function test_el_nombre_del_cliente_se_sigue_buscando(): void
    {
        $this->assertSame([8], $this->buscar('rosa'));
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $this->buscar('carlos'));
    }

    // ── Mejoras del 2026-12-01 (usuario: "a veces es raro") ──────────────────

    public function test_el_nombre_se_busca_por_palabras_en_cualquier_orden(): void
    {
        DB::table('clientes')->insert(['id' => 3, 'nombre' => 'María Elena Gómez']);
        DB::table('ordenes')->insert(['id' => 9, 'cliente_id' => 3, 'numero_orden' => 3100]);

        $this->assertSame([9], $this->buscar('maría gómez'));
        $this->assertSame([9], $this->buscar('gómez maría'));
        $this->assertSame([], $this->buscar('maría pérez'));
    }

    public function test_la_orden_sin_cliente_se_encuentra_por_el_contacto(): void
    {
        DB::table('ordenes')->insert(['id' => 9, 'cliente_id' => null, 'numero_orden' => 3100, 'contacto_nombre' => 'Luisa Fernanda Ríos', 'contacto_telefono' => '3104567890']);

        $this->assertSame([9], $this->buscar('luisa ríos'));
        $this->assertSame([9], $this->buscar('3104567890'));
    }

    public function test_el_celular_del_cliente_encuentra_sus_ordenes(): void
    {
        DB::table('clientes')->where('id', 1)->update(['telefono' => '3001234567']);
        $this->assertSame([8], $this->buscar('3001234567'));
    }

    public function test_el_id_interno_no_cuenta_si_la_orden_ya_tiene_numero(): void
    {
        // La orden de id 55 es la #3200: buscar "55" no la trae por su id.
        DB::table('ordenes')->insert(['id' => 55, 'cliente_id' => 2, 'numero_orden' => 3200]);
        $this->assertSame([], $this->buscar('55'));
        // La que todavía no tiene consecutivo sí se muestra con su id.
        DB::table('ordenes')->insert(['id' => 77, 'cliente_id' => 2, 'numero_orden' => null, 'estado' => 'borrador']);
        $this->assertSame([77], $this->buscar('77'));
    }

    public function test_primero_la_exacta_luego_las_que_empiezan_asi(): void
    {
        DB::table('ordenes')->insert([
            ['id' => 20, 'cliente_id' => 2, 'numero_orden' => 2045],
            ['id' => 21, 'cliente_id' => 2, 'numero_orden' => 4512],
        ]);
        // 45 (FV2-45) exacta, después 450 y 4512 que empiezan por 45, al final 2045.
        $this->assertSame([5, 6, 21, 20], $this->buscar('45'));
    }

    public function test_al_buscar_lo_activo_va_primero_y_lo_entregado_al_final(): void
    {
        DB::table('ordenes')->where('id', 1)->update(['estado' => 'entregado']);
        DB::table('ordenes')->where('id', 3)->update(['estado' => 'cancelado']);
        DB::table('ordenes')->where('id', 4)->update(['estado' => 'en_produccion']);

        // Carlos: lo vivo primero (2, 4, 5, 6, 7), después la entregada (1) y
        // al final la cancelada (3).
        $this->assertSame([2, 4, 5, 6, 7, 1, 3], $this->buscar('carlos'));
    }
}
