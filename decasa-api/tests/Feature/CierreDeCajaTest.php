<?php

namespace Tests\Feature;

use App\Models\CajaCierre;
use App\Models\Orden;
use App\Models\Pago;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Cierre diario de caja con arqueo (usuario, 2026-12-22): "se abre con una
 * base, al cerrar se cuenta el efectivo y queda la diferencia; un día cerrado
 * no se mueve (una corrección entra el día en que se hace)".
 */
class CierreDeCajaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('independiente')->default(false); $t->unsignedBigInteger('tienda_default_id')->nullable();
            $t->boolean('acceso_caja')->default(true); $t->boolean('no_usa_programa')->default(false);
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('activa')->default(true);
            $t->boolean('es_independientes')->default(false); $t->boolean('es_fabrica')->default(false);
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('cliente_id')->nullable(); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->unsignedBigInteger('vendedor_id')->nullable(); $t->string('estado')->default('en_produccion');
            $t->decimal('valor_total', 12, 2)->default(0); $t->string('serie')->nullable();
            $t->unsignedInteger('serie_numero')->nullable(); $t->unsignedInteger('numero_orden')->nullable();
            $t->unsignedInteger('cotizacion_numero')->nullable(); $t->timestamps();
        });
        Schema::create('pagos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('vendedor_id')->nullable();
            $t->unsignedBigInteger('tienda_id')->nullable(); $t->unsignedBigInteger('despacho_item_id')->nullable();
            $t->string('tipo')->nullable(); $t->decimal('monto', 15, 2)->default(0); $t->string('metodo')->nullable();
            $t->string('referencia')->nullable(); $t->text('notas')->nullable();
            $t->string('comprobante_url')->nullable(); $t->json('comprobante_fotos')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('caja_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id')->nullable(); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->string('tipo'); $t->decimal('monto', 12, 2); $t->string('concepto')->nullable();
            $t->text('descripcion')->nullable(); $t->string('comprobante_url')->nullable(); $t->timestamps();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo'); $t->string('titulo');
            $t->text('mensaje'); $t->boolean('leida')->default(false); $t->boolean('urgente')->default(false);
            $t->json('datos')->nullable(); $t->timestamps();
        });
        (require database_path('migrations/2026_11_24_000001_bitacora_de_caja.php'))->up();
        (require database_path('migrations/2026_12_25_000002_cierres_de_caja.php'))->up();

        DB::table('tiendas')->insert(['id' => 1, 'nombre' => 'Decasa Norte']);
        DB::table('ordenes')->insert(['id' => 1, 'tienda_id' => 1, 'valor_total' => 5000000, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function vendedora(): Usuario
    {
        return Usuario::create(['nombre' => 'Paola', 'email' => 'p@d.com', 'password' => 'x', 'rol' => 'vendedor',
                                'tienda_default_id' => 1, 'created_at' => now()]);
    }

    private function efectivo(float $monto): Pago
    {
        return Pago::create(['orden_id' => 1, 'tienda_id' => 1, 'tipo' => 'abono', 'monto' => $monto, 'metodo' => 'efectivo']);
    }

    public function test_se_abre_con_base_y_al_cerrar_queda_la_diferencia(): void
    {
        $paola = $this->vendedora();
        $this->efectivo(300000);   // de antes: ya está en el saldo del sistema

        $this->actingAs($paola)->postJson('/api/caja/abrir', ['base' => 200000])->assertCreated()
            ->assertJsonPath('esperado', 200000);

        // Durante el día: una venta en efectivo y un egreso.
        $this->efectivo(500000);
        DB::table('caja_movimientos')->insert(['tienda_id' => 1, 'usuario_id' => $paola->id, 'tipo' => 'egreso',
            'monto' => 50000, 'concepto' => 'Taxi', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($paola)->getJson('/api/caja/sesion')->assertOk()
            ->assertJsonPath('abierta.esperado', 650000)
            ->assertJsonPath('abierta.movido', 450000);

        // Con diferencia se pide qué pasó.
        $this->actingAs($paola)->postJson('/api/caja/cerrar', ['contado' => 640000])->assertStatus(422)
            ->assertJsonPath('esperado', 650000);
        $this->actingAs($paola)->postJson('/api/caja/cerrar', ['contado' => 640000, 'notas' => 'Faltó un billete'])
            ->assertOk()->assertJsonPath('diferencia', -10000)->assertJsonPath('abierta', false);

        // A los supervisores les llega el faltante.
        $this->assertSame(1, DB::table('notificaciones')->where('tipo', 'caja_descuadre')->count());
    }

    public function test_un_dia_cerrado_no_se_mueve_y_la_correccion_entra_en_la_siguiente_sesion(): void
    {
        $paola = $this->vendedora();
        $this->actingAs($paola)->postJson('/api/caja/abrir', ['base' => 100000])->assertCreated();
        $pago = $this->efectivo(400000);
        $this->actingAs($paola)->postJson('/api/caja/cerrar', ['contado' => 500000])->assertOk()
            ->assertJsonPath('diferencia', 0);

        // Al otro día se sugiere abrir con lo contado.
        $this->actingAs($paola)->getJson('/api/caja/sesion')->assertJsonPath('base_sugerida', 500000);
        $this->actingAs($paola)->postJson('/api/caja/abrir', ['base' => 500000])->assertCreated();

        // Se corrige el pago de ayer: era de $350.000.
        $pago->update(['monto' => 350000]);

        $cerrado = CajaCierre::whereNotNull('cerrada_at')->first();
        $this->assertEquals(500000, (float) $cerrado->esperado);   // el cerrado sigue igual
        $this->actingAs($paola)->getJson('/api/caja/sesion')
            ->assertJsonPath('abierta.esperado', 450000);          // la corrección cuenta hoy
    }

    public function test_si_la_base_no_es_lo_que_deberia_haber_se_pide_por_que(): void
    {
        $paola = $this->vendedora();
        $this->actingAs($paola)->postJson('/api/caja/abrir', ['base' => 100000])->assertCreated();
        $this->actingAs($paola)->postJson('/api/caja/cerrar', ['contado' => 100000])->assertOk();

        // Después del cierre entra una venta de $50.000: el cajón debería tener $150.000.
        $this->efectivo(50000);
        $this->actingAs($paola)->getJson('/api/caja/sesion')->assertJsonPath('base_sugerida', 150000);
        $this->actingAs($paola)->postJson('/api/caja/abrir', ['base' => 100000])->assertStatus(422);
        $this->actingAs($paola)->postJson('/api/caja/abrir', ['base' => 100000, 'notas' => 'Se consignaron 50 mil'])
            ->assertCreated()->assertJsonPath('esperado', 100000);
    }

    public function test_no_se_abre_dos_veces_ni_se_cierra_sin_abrir(): void
    {
        $paola = $this->vendedora();
        $this->actingAs($paola)->postJson('/api/caja/cerrar', ['contado' => 0])->assertStatus(422);
        $this->actingAs($paola)->postJson('/api/caja/abrir', ['base' => 0])->assertCreated();
        $this->actingAs($paola)->postJson('/api/caja/abrir', ['base' => 0])->assertStatus(422);
        $this->assertSame(1, CajaCierre::count());
    }

    public function test_el_saldo_sin_sesiones_no_cambia(): void
    {
        $paola = $this->vendedora();
        $this->efectivo(300000);
        $this->actingAs($paola)->getJson('/api/caja/balance')->assertOk()->assertJsonPath('balance', 300000);
        $this->actingAs($paola)->getJson('/api/caja/sesion')->assertOk()
            ->assertJsonPath('abierta', null)->assertJsonPath('base_sugerida', null);
    }

    // ── Caja del conductor: apagada de fábrica (usuario, 2026-12-22) ────────

    private function cobroAlEntregar(Usuario $quien, float $monto): Pago
    {
        return Pago::create(['orden_id' => 1, 'vendedor_id' => $quien->id, 'despacho_item_id' => 99, 'tipo' => 'abono',
                             'monto' => $monto, 'metodo' => 'efectivo']);
    }

    private function prenderCajaDelConductor(): void
    {
        Schema::create('configuracion', function (Blueprint $t) {
            $t->id(); $t->string('clave')->unique(); $t->text('valor')->nullable(); $t->timestamps();
        });
        (require database_path('migrations/2026_12_25_000003_efectivo_de_entregas.php'))->up();
        $jefa = Usuario::create(['nombre' => 'Daniela', 'email' => 'd@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now()]);
        $this->actingAs($jefa)->patchJson('/api/ajustes-sistema', ['caja_conductor' => true])->assertOk()
            ->assertJsonPath('caja_conductor', true);
    }

    public function test_apagada_el_efectivo_de_entregas_no_entra_a_ninguna_caja(): void
    {
        $paola = $this->vendedora();
        $conductor = Usuario::create(['nombre' => 'Wilmar', 'email' => 'w@d.com', 'password' => 'x', 'rol' => 'conductor', 'created_at' => now()]);
        $this->cobroAlEntregar($conductor, 800000);

        $this->actingAs($paola)->getJson('/api/caja/balance')->assertJsonPath('balance', 0);
        $this->actingAs($paola)->getJson('/api/caja/efectivo-de-entregas')->assertJsonPath('activo', false);
        $this->actingAs($conductor)->getJson('/api/mi-efectivo-de-entregas')->assertJsonPath('activo', false);
        $this->actingAs($paola)->postJson('/api/caja/recibir-efectivo', ['usuario_id' => $conductor->id, 'monto' => 100])->assertStatus(422);
    }

    public function test_prendida_el_conductor_lo_entrega_en_una_tienda_y_entra_a_esa_caja(): void
    {
        $paola = $this->vendedora();
        $conductor = Usuario::create(['nombre' => 'Wilmar', 'email' => 'w@d.com', 'password' => 'x', 'rol' => 'conductor', 'created_at' => now()]);
        $this->prenderCajaDelConductor();
        $this->cobroAlEntregar($conductor, 800000);

        $this->actingAs($conductor)->getJson('/api/mi-efectivo-de-entregas')->assertJsonPath('saldo', 800000);
        $this->actingAs($paola)->getJson('/api/caja/efectivo-de-entregas')
            ->assertJsonPath('personas.0.usuario_id', $conductor->id)->assertJsonPath('personas.0.saldo', 800000);

        // No más de lo que trae.
        $this->actingAs($paola)->postJson('/api/caja/recibir-efectivo', ['usuario_id' => $conductor->id, 'monto' => 900000])->assertStatus(422);
        $this->actingAs($paola)->postJson('/api/caja/recibir-efectivo', ['usuario_id' => $conductor->id, 'monto' => 500000])
            ->assertCreated()->assertJsonPath('saldo', 300000);

        $this->actingAs($paola)->getJson('/api/caja/balance')->assertJsonPath('balance', 500000);
        $this->actingAs($conductor)->getJson('/api/mi-efectivo-de-entregas')->assertJsonPath('saldo', 300000);

        // El ingreso no se anula: dejaría al conductor debiendo lo que ya entregó.
        $mov = DB::table('caja_movimientos')->where('tipo', 'ingreso_manual')->first();
        $jefa = Usuario::where('rol', 'supervisor')->first();
        $this->actingAs($jefa)->deleteJson('/api/caja/movimiento/' . $mov->id, ['motivo' => 'x'])->assertStatus(422);
    }
}
