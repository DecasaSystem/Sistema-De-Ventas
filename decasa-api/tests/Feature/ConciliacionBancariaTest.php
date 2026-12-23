<?php

namespace Tests\Feature;

use App\Models\Pago;
use App\Models\Usuario;
use App\Services\Conciliacion\LeerExtracto;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Conciliación bancaria (usuario, 2026-12-22): "subir el extracto y cruzar".
 * Las cuentas se crean cuando se sepan; la hace quien tiene Finanzas o
 * facturación; al pagar se pregunta la cuenta solo si hay varias.
 */
class ConciliacionBancariaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true); $t->boolean('facturacion')->default(false);
            $t->boolean('acceso_finanzas')->default(false); $t->boolean('independiente')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', fn (Blueprint $t) => [$t->id(), $t->string('nombre')]);
        Schema::create('clientes', fn (Blueprint $t) => [$t->id(), $t->string('nombre')]);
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
        (require database_path('migrations/2026_12_25_000005_conciliacion_bancaria.php'))->up();
        \App\Support\Esquema::olvidar();

        DB::table('tiendas')->insert(['id' => 1, 'nombre' => 'Norte']);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Juan Pérez']);
        DB::table('ordenes')->insert(['id' => 1, 'cliente_id' => 1, 'tienda_id' => 1, 'numero_orden' => 4401, 'valor_total' => 9000000, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function jefa(): Usuario
    {
        return Usuario::create(['nombre' => 'Daniela', 'email' => 'd@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now()]);
    }

    private function pago(float $monto, string $metodo, string $cuando): Pago
    {
        $this->travelTo(Carbon::parse($cuando));
        $p = Pago::create(['orden_id' => 1, 'tipo' => 'abono', 'monto' => $monto, 'metodo' => $metodo]);
        $this->travelBack();
        return $p;
    }

    public function test_las_cuentas_las_crea_quien_tiene_finanzas_o_facturacion(): void
    {
        $vende = Usuario::create(['nombre' => 'Paola', 'email' => 'p@d.com', 'password' => 'x', 'rol' => 'vendedor', 'created_at' => now()]);
        $conta = Usuario::create(['nombre' => 'Contador', 'email' => 'c@d.com', 'password' => 'x', 'rol' => 'vendedor', 'facturacion' => true, 'created_at' => now()]);

        $this->actingAs($vende)->postJson('/api/conciliacion/cuentas', ['nombre' => 'Davivienda', 'tipo' => 'banco'])->assertForbidden();
        $this->actingAs($conta)->postJson('/api/conciliacion/cuentas', ['nombre' => 'Davivienda', 'tipo' => 'banco', 'ultimos_digitos' => '4321'])
            ->assertCreated()->assertJsonPath('recibe_transferencias', true)->assertJsonPath('recibe_tarjeta', false);
        $this->actingAs($conta)->postJson('/api/conciliacion/cuentas', ['nombre' => 'Bold', 'tipo' => 'datafono'])
            ->assertCreated()->assertJsonPath('recibe_tarjeta', true);

        // Para pagar: cualquiera ve los nombres.
        $this->actingAs($vende)->getJson('/api/cuentas-bancarias/para-pagar')
            ->assertJsonPath('transferencia.0.nombre', 'Davivienda ··4321')->assertJsonPath('tarjeta.0.nombre', 'Bold');
    }

    public function test_con_una_sola_cuenta_el_pago_la_toma_solo_y_el_efectivo_ninguna(): void
    {
        $this->actingAs($this->jefa())->postJson('/api/conciliacion/cuentas', ['nombre' => 'Davivienda', 'tipo' => 'banco'])->assertCreated();
        $t = Pago::create(['orden_id' => 1, 'tipo' => 'abono', 'monto' => 100, 'metodo' => 'transferencia']);
        $e = Pago::create(['orden_id' => 1, 'tipo' => 'abono', 'monto' => 100, 'metodo' => 'efectivo']);
        $c = Pago::create(['orden_id' => 1, 'tipo' => 'abono', 'monto' => 100, 'metodo' => 'tarjeta']);
        $this->assertNotNull($t->fresh()->cuenta_bancaria_id);
        $this->assertNull($e->fresh()->cuenta_bancaria_id);
        $this->assertNull($c->fresh()->cuenta_bancaria_id);   // ninguna cuenta recibe tarjeta

        // Con dos, no se adivina.
        $this->actingAs($this->jefa2())->postJson('/api/conciliacion/cuentas', ['nombre' => 'Bancolombia', 'tipo' => 'banco'])->assertCreated();
        $this->assertNull(Pago::create(['orden_id' => 1, 'tipo' => 'abono', 'monto' => 100, 'metodo' => 'transferencia'])->fresh()->cuenta_bancaria_id);
    }

    private function jefa2(): Usuario
    {
        return Usuario::create(['nombre' => 'Otra', 'email' => 'o@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now()]);
    }

    public function test_se_sube_el_extracto_y_se_cruza_con_los_pagos(): void
    {
        $jefa = $this->jefa();
        $cuenta = $this->actingAs($jefa)->postJson('/api/conciliacion/cuentas', ['nombre' => 'Davivienda', 'tipo' => 'banco'])->json('id');

        $uno   = $this->pago(1250000, 'transferencia', '2026-12-04 15:00:00');
        $dos1  = $this->pago(300000, 'transferencia', '2026-12-05 14:00:00');
        $dos2  = $this->pago(300000, 'transferencia', '2026-12-07 14:00:00');
        $this->pago(1250000, 'efectivo', '2026-12-04 15:00:00');          // efectivo: no va al banco
        $falta = $this->pago(800000, 'transferencia', '2026-12-06 15:00:00'); // nunca llegó

        $csv = "Banco Davivienda;;\nFecha;Descripción;Valor\n05/12/2026;Transf Juan Pérez;1.250.000\n"
             . "06/12/2026;Pago PSE;300.000,00\n06/12/2026;Intereses;99.000\n07/12/2026;Comisión;-12.000\n10/12/2026;GMF;-5.000\n";
        $archivo = fn () => UploadedFile::fake()->createWithContent('extracto.csv', $csv);

        $leido = $this->actingAs($jefa)->post("/api/conciliacion/cuentas/{$cuenta}/leer", ['archivo' => $archivo()])->assertOk();
        $leido->assertJsonPath('mapeo.encabezado', 1)->assertJsonPath('mapeo.fecha', 0)->assertJsonPath('mapeo.valor', 2)
            ->assertJsonPath('entradas', 3)->assertJsonPath('salidas', 2);

        $mapeo = $leido->json('mapeo');
        $this->actingAs($jefa)->post("/api/conciliacion/cuentas/{$cuenta}/importar", ['archivo' => $archivo(), 'mapeo' => $mapeo])
            ->assertCreated()->assertJsonPath('nuevas', 3)->assertJsonPath('conciliada', 1)
            ->assertJsonPath('sugerida', 1)->assertJsonPath('sin_pago', 1);
        $this->assertSame($cuenta, (int) $uno->fresh()->cuenta_bancaria_id);

        // Otra vez el mismo archivo: nada nuevo.
        $this->actingAs($jefa)->post("/api/conciliacion/cuentas/{$cuenta}/importar", ['archivo' => $archivo(), 'mapeo' => $mapeo])
            ->assertCreated()->assertJsonPath('nuevas', 0)->assertJsonPath('repetidas', 3);

        // La sugerida: la persona escoge el otro de los dos.
        $sug = DB::table('extracto_lineas')->where('estado', 'sugerida')->first();
        // Se propone el más cercano al día de la entrada (el del 7, a 21 horas).
        $this->assertSame($dos2->id, (int) $sug->pago_id);
        $this->actingAs($jefa)->getJson("/api/conciliacion/lineas/{$sug->id}/candidatos")->assertJsonCount(2);
        $this->actingAs($jefa)->postJson("/api/conciliacion/lineas/{$sug->id}/confirmar", ['pago_id' => $dos1->id])
            ->assertOk()->assertJsonPath('estado', 'conciliada')->assertJsonPath('pago.id', $dos1->id);
        // Un pago ya cruzado no se cruza dos veces.
        $sin = DB::table('extracto_lineas')->where('estado', 'sin_pago')->first();
        $this->actingAs($jefa)->postJson("/api/conciliacion/lineas/{$sin->id}/confirmar", ['pago_id' => $uno->id])->assertStatus(422);
        // Los intereses no son de ventas.
        $this->actingAs($jefa)->postJson("/api/conciliacion/lineas/{$sin->id}/ignorar", ['nota' => 'Intereses del banco'])
            ->assertOk()->assertJsonPath('estado', 'ignorada');

        // Registrados que no llegaron: el de $800.000 y el otro de $300.000.
        $ids = collect($this->actingAs($jefa)->getJson('/api/conciliacion/sin-llegar')->assertOk()->json())->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$falta->id, $dos2->id], $ids);

        // Soltar: vuelve a buscar.
        $conc = DB::table('extracto_lineas')->where('pago_id', $dos1->id)->first();
        $this->actingAs($jefa)->postJson("/api/conciliacion/lineas/{$conc->id}/soltar")->assertOk()->assertJsonPath('estado', 'sugerida');
    }

    public function test_lee_los_numeros_y_fechas_como_vienen(): void
    {
        $this->assertSame(1250000.0, LeerExtracto::numero('1.250.000'));
        $this->assertSame(1250000.5, LeerExtracto::numero('$ 1.250.000,50'));
        $this->assertSame(1250000.5, LeerExtracto::numero('1,250,000.50'));
        $this->assertSame(-50000.0, LeerExtracto::numero('(50.000)'));
        $this->assertSame(12.5, LeerExtracto::numero('12.5'));
        $this->assertSame('2026-12-05', LeerExtracto::fecha('05/12/2026'));
        $this->assertSame('2026-12-05', LeerExtracto::fecha('2026-12-05 10:30'));
        $this->assertSame('2026-12-05', LeerExtracto::fecha('20261205'));
        $this->assertSame('2026-12-05', LeerExtracto::fecha(46361));
        $this->assertNull(LeerExtracto::fecha('Saldo anterior'));
    }
}
