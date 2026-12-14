<?php

namespace Tests\Feature;

use App\Jobs\AlertarRetrasoProduccion;
use App\Models\Usuario;
use App\Support\CalendarioNegocio;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Qué días se abre, para todo el sistema (usuario, 2026-12-14).
 *
 * Orden de la regla: día especial de la tienda → día especial general →
 * festivo (si se cierra en festivos) → horario de la tienda o el general.
 * Fechas de 2026: 13 dic domingo, 8 dic martes festivo, 25 dic viernes festivo,
 * 12 dic sábado, 14 dic lunes.
 */
class CalendarioNegocioTest extends TestCase
{
    private const GENERAL = [
        'lunes_a_viernes' => ['abre' => '08:00', 'cierra' => '17:00', 'ultima_cita' => '16:00'],
        'sabado'          => ['abre' => '08:00', 'cierra' => '12:00', 'ultima_cita' => '11:00'],
        'domingo'         => null,
        'cerrado_en_festivos' => true,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('activa')->default(true);
            $t->boolean('es_fabrica')->default(false); $t->json('horario')->nullable(); $t->timestamps();
        });
        Schema::create('configuracion', function (Blueprint $t) {
            $t->string('clave')->primary(); $t->text('valor');
        });
        Schema::create('dias_especiales', function (Blueprint $t) {
            $t->id(); $t->date('fecha'); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->boolean('cerrado')->default(false); $t->string('abre', 5)->nullable(); $t->string('cierra', 5)->nullable();
            $t->string('nota', 200)->nullable(); $t->timestamps();
        });

        DB::table('configuracion')->insert(['clave' => 'horario_atencion', 'valor' => json_encode(self::GENERAL)]);
        // Unicentro abre los domingos de 10 a 6.
        DB::table('tiendas')->insert([
            ['id' => 1, 'nombre' => 'Norte', 'horario' => null],
            ['id' => 2, 'nombre' => 'Unicentro', 'horario' => json_encode([
                ...self::GENERAL, 'domingo' => ['abre' => '10:00', 'cierra' => '18:00', 'ultima_cita' => '17:00'],
            ])],
        ]);
        CalendarioNegocio::olvidar();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_domingo_y_festivo_cerrados_con_el_horario_general(): void
    {
        $this->assertFalse(CalendarioNegocio::estaAbierto('2026-12-13'));
        $this->assertSame('domingo', CalendarioNegocio::dia('2026-12-13')['motivo']);
        $this->assertFalse(CalendarioNegocio::estaAbierto('2026-12-08'));
        $this->assertStringContainsString('Inmaculada', CalendarioNegocio::dia('2026-12-08')['motivo']);
        $this->assertTrue(CalendarioNegocio::estaAbierto('2026-12-12'));
        $this->assertSame('11:00', CalendarioNegocio::dia('2026-12-12')['ultima_cita']);
    }

    public function test_la_tienda_con_horario_propio_manda_sobre_el_general(): void
    {
        $this->assertTrue(CalendarioNegocio::estaAbierto('2026-12-13', 2));
        $this->assertFalse(CalendarioNegocio::estaAbierto('2026-12-13', 1));
    }

    public function test_el_dia_especial_de_la_tienda_gana_al_general_y_al_horario(): void
    {
        DB::table('dias_especiales')->insert([
            ['fecha' => '2026-12-14', 'tienda_id' => null, 'cerrado' => true,  'abre' => null, 'cierra' => null, 'nota' => 'inventario'],
            ['fecha' => '2026-12-14', 'tienda_id' => 2,    'cerrado' => false, 'abre' => '09:00', 'cierra' => '13:00', 'nota' => null],
        ]);

        $this->assertFalse(CalendarioNegocio::estaAbierto('2026-12-14', 1));
        $this->assertSame('inventario', CalendarioNegocio::dia('2026-12-14', 1)['motivo']);
        $this->assertSame('13:00', CalendarioNegocio::dia('2026-12-14', 2)['cierra']);
    }

    public function test_el_siguiente_dia_abierto_salta_lo_cerrado(): void
    {
        // Jueves 24 (abierto) → viernes 25 festivo → sábado 26.
        $this->assertSame('2026-12-26', CalendarioNegocio::siguienteAbierto('2026-12-25'));
        $this->assertSame('2026-12-14', CalendarioNegocio::siguienteAbierto('2026-12-13'));
    }

    public function test_sin_horario_cargado_se_cierra_domingos_y_festivos(): void
    {
        DB::table('configuracion')->delete();
        CalendarioNegocio::olvidar();

        $this->assertFalse(CalendarioNegocio::estaAbierto('2026-12-13'));
        $this->assertFalse(CalendarioNegocio::estaAbierto('2026-12-25'));
        $this->assertTrue(CalendarioNegocio::estaAbierto('2026-12-12'));
    }

    public function test_frena_un_dia_cerrado_salvo_que_digan_programarlo_igual(): void
    {
        try {
            CalendarioNegocio::frenarSiCerrado('2026-12-25', null, 'fecha');
            $this->fail('Debió frenar el 25 de diciembre.');
        } catch (ValidationException $e) {
            $this->assertSame('2026-12-26', $e->errors()['dia_cerrado'][0]);
            $this->assertStringContainsString('Navidad', $e->errors()['fecha'][0]);
        }

        CalendarioNegocio::frenarSiCerrado('2026-12-25', null, 'fecha', aunAsi: true);
        CalendarioNegocio::frenarSiCerrado('2026-12-24', null, 'fecha');
        $this->addToAssertionCount(1);
    }

    public function test_frena_una_cita_despues_de_la_ultima_hora(): void
    {
        CalendarioNegocio::frenarHoraFuera('2026-12-12', '10:30', 1, 'hora');
        CalendarioNegocio::frenarHoraFuera('2026-12-12', 'en la tarde', 1, 'hora'); // escrita a mano: no se frena

        $this->expectException(ValidationException::class);
        CalendarioNegocio::frenarHoraFuera('2026-12-12', '3:00 pm', 1, 'hora'); // sábado, última cita 11
    }

    public function test_el_sabado_avisa_tambien_lo_que_se_entrega_el_lunes(): void
    {
        Carbon::setTestNow('2026-12-12 12:00:00'); // sábado
        $this->assertSame([1, 2], AlertarRetrasoProduccion::distanciasDeAviso([1]));

        Carbon::setTestNow('2026-12-10 12:00:00'); // jueves: viernes 11 abierto
        $this->assertSame([1], AlertarRetrasoProduccion::distanciasDeAviso([1]));
        $this->assertSame([1, 2], AlertarRetrasoProduccion::distanciasDeAviso([1, 2]));
    }

    public function test_la_pantalla_recibe_los_dias_cerrados_del_rango(): void
    {
        $u = Usuario::create(['nombre' => 'Ana', 'rol' => 'vendedor', 'activo' => true]);

        $r = $this->actingAs($u, 'sanctum')
            ->getJson('/api/calendario?desde=2026-12-20&hasta=2026-12-27')
            ->assertOk();

        $this->assertSame(['2026-12-20', '2026-12-25', '2026-12-27'], array_keys($r->json('cerrados')));
        $this->assertSame('16:00', $r->json('horario.lunes_a_viernes.ultima_cita'));
    }
}
