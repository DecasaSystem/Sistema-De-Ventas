<?php

namespace Tests\Feature;

use App\Http\Controllers\NominaPagoController;
use App\Models\NominaPago;
use App\Models\Usuario;
use App\Services\CicloNomina;
use App\Services\Nomina\Desprendible;
use App\Services\Nomina\NumeroEnLetras;
use App\Services\NominaLiquidador;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EsquemaNomina;
use Tests\TestCase;

/**
 * Nómina profesional (usuario, 2026-12-22): desprendible de cada pago y
 * certificado laboral en PDF, y la ficha completa del trabajador.
 */
class NominaDesprendibleYCertificadoTest extends TestCase
{
    use EsquemaNomina;

    private const DIA = 50000;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-02 15:00:00', 'America/Bogota'));
        $this->montarEsquemaNomina();
        (require base_path('database/migrations/2026_12_25_000007_ficha_de_nomina_en_usuarios.php'))->up();
        \App\Support\Esquema::olvidar();

        DB::table('nomina_sueldos')->insert(['id' => 1, 'nombre' => 'Prueba', 'valor' => self::DIA, 'unidad' => 'dia',
            'horas_dia' => 8, 'valor_auxilio_mes' => 0, 'valor_seguridad_social_mes' => 0, 'activo' => true]);
        DB::table('usuarios')->insert(['id' => 1, 'nombre' => 'Ana Pérez', 'cedula' => '1094000111', 'nomina_sueldo_id' => 1,
            'nomina_desde' => '2026-11-02', 'periodicidad' => 'quincenal', 'created_at' => '2026-11-02 12:00:00', 'activo' => true,
            'nomina_eps' => 'Sanitas', 'nomina_banco' => 'Bancolombia', 'nomina_tipo_cuenta' => 'ahorros', 'nomina_cuenta' => '12345678901']);
        DB::table('usuarios')->insert(['id' => 2, 'nombre' => 'Jefe', 'rol' => 'supervisor', 'activo' => true, 'acceso_nomina' => true]);
    }

    private function pagar(string $inicio): NominaPago
    {
        $ana = Usuario::with(NominaLiquidador::relaciones())->find(1);
        return DB::transaction(fn () => app(NominaPagoController::class)->registrar($ana, CicloNomina::fecha($inicio), null));
    }

    public function test_el_desprendible_cuadra_con_lo_pagado(): void
    {
        DB::table('nomina_ajustes')->insert(['usuario_id' => 1, 'fecha' => '2026-11-10', 'nombre' => 'Herramienta', 'monto' => -40000,
            'created_at' => now(), 'updated_at' => now()]);
        $pago = $this->pagar('2026-11-01');
        $d = Desprendible::de($pago->fresh());

        $this->assertEquals((float) $pago->total, $d['neto']);
        $this->assertEquals($d['neto'], $d['total_devengado'] - $d['total_deducciones']);
        $this->assertSame('Sueldo', $d['devengado'][0]['nombre']);
        $this->assertSame('Herramienta', $d['deducciones'][0]['nombre']);
        $this->assertSame('Bancolombia ahorros ··8901', $d['trabajador']['cuenta'], 'La cuenta sale cortada.');

        $this->actingAs(Usuario::find(2))->get("/api/nomina/pagos/{$pago->id}/desprendible")
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_el_certificado_sale_con_o_sin_salario(): void
    {
        $c = Desprendible::certificado(Usuario::find(1), true);
        $this->assertSame(1500000.0, (float) $c['salario']);
        $this->assertSame('un millón quinientos mil pesos', $c['salario_letras']);
        $this->assertSame('2 de noviembre de 2026', $c['desde']);
        $this->assertFalse($c['retirado']);
        $this->assertNull(Desprendible::certificado(Usuario::find(1), false)['salario']);

        $this->actingAs(Usuario::find(2))->get('/api/nomina/empleados/1/certificado?salario=1')
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs(Usuario::find(2))->getJson('/api/nomina/empleados/2/certificado')->assertStatus(422);
    }

    public function test_la_ficha_guarda_afiliaciones_y_cuenta(): void
    {
        $this->actingAs(Usuario::find(2))->patchJson('/api/nomina/empleados/1', [
            'nomina_fondo_pension' => 'Porvenir', 'nomina_caja_compensacion' => 'Comfenalco', 'nomina_arl' => 'Sura',
            'nomina_fin_contrato' => '2027-06-30', 'nomina_tipo_cuenta' => 'corriente',
        ])->assertOk();
        $u = Usuario::find(1);
        $this->assertSame('Porvenir', $u->nomina_fondo_pension);
        $this->assertSame('corriente', $u->nomina_tipo_cuenta);
        $this->actingAs(Usuario::find(2))->patchJson('/api/nomina/empleados/1', ['nomina_tipo_cuenta' => 'cheques'])->assertStatus(422);
    }

    public function test_numeros_en_letras(): void
    {
        $this->assertSame('un millón de pesos', NumeroEnLetras::pesos(1000000));
        $this->assertSame('un millón setecientos cincuenta mil novecientos cinco pesos', NumeroEnLetras::pesos(1750905));
        $this->assertSame('veintiún mil pesos', NumeroEnLetras::pesos(21000));
        $this->assertSame('dos millones ciento un mil pesos', NumeroEnLetras::pesos(2101000));
        $this->assertSame('cien pesos', NumeroEnLetras::pesos(100));
        $this->assertSame('ciento treinta y dos pesos', NumeroEnLetras::pesos(132));
    }
}
