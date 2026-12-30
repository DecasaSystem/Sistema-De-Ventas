<?php

namespace Tests\Feature;

use App\Models\CajaMovimiento;
use App\Models\Devolucion;
use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\OrdenMensaje;
use App\Models\Produccion;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Qué se hace con lo que vuelve en el camión.
 *
 * Se prueba porque acá se mueven tres cosas que duelen si quedan mal: el estado
 * de la orden, el inventario y la plata que sale de la caja.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite
 * (hay `ALTER ... MODIFY`, sintaxis de MySQL).
 */
class DevolucionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('gestiona_produccion')->default(false); $t->boolean('acceso_despacho')->default(false);
            $t->boolean('no_usa_programa')->default(false); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('es_fabrica')->default(false);
            // La tabla real la tiene: de ella sale si la comision es del
            // equipo o de cada quien.
            $t->boolean('comisiones_compartidas')->default(false);
        });
        Schema::create('clientes', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->timestamps();
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('cliente_id')->nullable(); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->unsignedBigInteger('vendedor_id')->nullable(); $t->string('estado')->default('pendiente_anticipo');
            $t->decimal('valor_total', 12, 2)->default(0); $t->string('serie')->nullable();
            $t->unsignedInteger('serie_numero')->nullable(); $t->unsignedInteger('numero_orden')->nullable();
            $t->unsignedInteger('cotizacion_numero')->nullable(); $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('producto_id')->nullable();
            // La tabla real siempre la tiene, y de ella sale si una orden es
            // restauracion: sin la columna, cualquier cosa que toque comisiones
            // revienta aqui y no en el codigo que se esta probando.
            $t->boolean('es_restauracion')->default(false);
            $t->string('nombre_custom')->nullable(); $t->unsignedBigInteger('variante_id')->nullable();
            $t->unsignedBigInteger('combo_config_id')->nullable(); $t->unsignedBigInteger('tienda_origen_id')->nullable();
            $t->integer('cantidad')->default(1); $t->decimal('precio_unitario', 12, 2)->default(0);
            $t->boolean('es_personalizado')->default(false); $t->timestamps();
        });
        Schema::create('productos', function (Blueprint $t) { $t->id(); $t->string('nombre'); });
        Schema::create('produccion', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_item_id'); $t->date('fecha_inicio')->nullable();
            $t->date('fecha_compromiso')->nullable(); $t->date('fecha_real')->nullable();
            $t->string('estado')->default('pendiente'); $t->text('motivo_retraso')->nullable();
            $t->unsignedBigInteger('despachado_por')->nullable();
        });
        Schema::create('caja_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id')->nullable(); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->string('tipo'); $t->decimal('monto', 12, 2); $t->string('concepto')->nullable();
            $t->text('descripcion')->nullable(); $t->string('comprobante_url')->nullable(); $t->timestamps();
        });
        Schema::create('orden_mensajes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->text('mensaje'); $t->string('imagen_url')->nullable(); $t->json('mencionados')->nullable(); $t->timestamps();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo'); $t->string('titulo');
            $t->text('mensaje'); $t->boolean('leida')->default(false); $t->boolean('urgente')->default(false);
            $t->json('datos')->nullable(); $t->timestamps();
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
        });
        Schema::create('inventario_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('variante_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
        });
        Schema::create('inventario_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->string('tipo'); $t->integer('cantidad'); $t->string('motivo')->nullable();
            $t->unsignedBigInteger('usuario_id')->nullable(); $t->timestamps();
        });
        Schema::create('devoluciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('orden_item_id');
            $t->unsignedBigInteger('despacho_item_id')->nullable(); $t->unsignedInteger('cantidad')->default(1);
            $t->text('motivo'); $t->string('foto_url')->nullable(); $t->date('fecha');
            $t->unsignedBigInteger('reportado_por_id')->nullable(); $t->string('estado')->default('pendiente');
            $t->unsignedBigInteger('decidido_por_id')->nullable(); $t->timestamp('decidido_at')->nullable();
            $t->text('notas_decision')->nullable(); $t->decimal('monto_devuelto', 12, 2)->nullable();
            $t->unsignedBigInteger('caja_movimiento_id')->nullable(); $t->timestamps();
        });

        $this->completarEsquemaDeEntregas();
    }

    private function jefa(): Usuario
    {
        return Usuario::create(['nombre' => 'Manuela', 'email' => 'm@d.com', 'password' => 'x',
                                'rol' => 'supervisor', 'gestiona_produccion' => true, 'created_at' => now()]);
    }

    /** Una orden con una cama personalizada ($2M) y dos mesas de catálogo ($300k c/u). */
    private function ordenConTresCosas(): array
    {
        DB::table('tiendas')->insert(['id' => 1, 'nombre' => 'Decasa Norte']);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Sra. Pérez', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('productos')->insert(['id' => 7, 'nombre' => 'Mesa de noche']);

        $orden = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'estado' => 'devuelto',
                                'valor_total' => 2600000, 'serie' => 'FV2', 'serie_numero' => 100]);

        $cama = OrdenItem::create(['orden_id' => $orden->id, 'nombre_custom' => 'Cama Macarena 1.40',
                                   'cantidad' => 1, 'precio_unitario' => 2000000, 'es_personalizado' => true]);
        $mesas = OrdenItem::create(['orden_id' => $orden->id, 'producto_id' => 7, 'tienda_origen_id' => 1,
                                    'cantidad' => 2, 'precio_unitario' => 300000, 'es_personalizado' => false]);

        Produccion::create(['orden_item_id' => $cama->id, 'estado' => 'entregado',
                            'fecha_inicio' => '2026-08-01', 'fecha_real' => '2026-08-20']);

        DB::table('inventario')->insert(['producto_id' => 7, 'tienda_id' => 1,
                                         'cantidad_disponible' => 5, 'cantidad_reservada' => 2]);

        return [$orden, $cama, $mesas];
    }

    private function devolver(Orden $orden, OrdenItem $item, int $cantidad = 1): Devolucion
    {
        return Devolucion::create([
            'orden_id' => $orden->id, 'orden_item_id' => $item->id, 'cantidad' => $cantidad,
            'motivo' => 'Llegó con la madera partida', 'fecha' => '2026-08-25', 'estado' => 'pendiente',
        ]);
    }

    public function test_vuelve_al_taller_y_reaparece_en_produccion(): void
    {
        [$orden, $cama] = $this->ordenConTresCosas();
        $devolucion = $this->devolver($orden, $cama);

        $this->actingAs($this->jefa())
            ->postJson("/api/devoluciones/{$devolucion->id}/decidir", ['decision' => 'a_produccion'])
            ->assertOk()->assertJsonPath('estado', 'a_produccion');

        // La producción de esa pieza se reabre en vez de crearse otra: así el
        // mueble conserva su historia y el arreglo queda pegado a ella.
        $produccion = Produccion::where('orden_item_id', $cama->id)->get();
        $this->assertCount(1, $produccion);
        $this->assertSame('pendiente', $produccion->first()->estado);
        $this->assertNull($produccion->first()->fecha_real);

        // Y la orden vuelve al taller, que es donde el tablero la muestra.
        $this->assertSame('en_produccion', $orden->fresh()->estado);
        // Sin plata de por medio.
        $this->assertSame(0, CajaMovimiento::count());
    }

    public function test_un_producto_de_catalogo_devuelto_estrena_produccion(): void
    {
        [$orden, , $mesas] = $this->ordenConTresCosas();
        $devolucion = $this->devolver($orden, $mesas);

        $this->actingAs($this->jefa())
            ->postJson("/api/devoluciones/{$devolucion->id}/decidir", ['decision' => 'a_produccion'])
            ->assertOk();

        // Nunca se fabricó, así que no tenía producción: se le crea una para el
        // arreglo, que es lo que la hace aparecer en el tablero.
        $this->assertSame(1, Produccion::where('orden_item_id', $mesas->id)->count());
    }

    /** El cliente pagó la orden (sin plata recibida no hay qué devolver). */
    private function pagar(Orden $orden, float $monto, string $metodo = 'efectivo'): void
    {
        \App\Models\Pago::create(['orden_id' => $orden->id, 'tienda_id' => 1, 'tipo' => 'abono',
                                  'monto' => $monto, 'metodo' => $metodo]);
    }

    /**
     * Antes solo se anotaba un egreso en la caja y la orden seguía valiendo lo
     * mismo: se devolvían $2 M de la cama y quedaba entregada por $2,6 M, con
     * la comisión y la meta contando la plata devuelta (revisión 2026-11-17).
     * Ahora es como el reembolso de una garantía.
     */
    public function test_el_reembolso_saca_el_producto_de_la_venta_y_queda_como_pago_negativo(): void
    {
        [$orden, $cama, $mesas] = $this->ordenConTresCosas();
        $mesas->update(['cantidad_entregada' => 2]);   // las mesas sí se quedaron
        $this->pagar($orden, 2600000);
        $devolucion = $this->devolver($orden, $cama);

        $this->actingAs($this->jefa())->postJson("/api/devoluciones/{$devolucion->id}/decidir", [
            'decision' => 'reembolso', 'monto' => 2000000, 'notas' => 'No quiso esperar el arreglo',
        ])->assertOk()->assertJsonPath('estado', 'reembolsada');

        $o = $orden->fresh();
        $this->assertEquals(600000, (float) $o->valor_total, 'la venta baja a las mesas');
        $this->assertNotNull($cama->fresh()->devuelto_en, 'la cama ya no es de la orden');

        $pago = \App\Models\Pago::where('tipo', 'reembolso')->first();
        $this->assertEquals(-2000000, (float) $pago->monto);
        $this->assertSame('efectivo', $pago->metodo);
        $this->assertSame(1, (int) $pago->tienda_id);
        $this->assertEquals(600000, $o->totalPagado(), 'el saldo queda al día');
        // La caja la baja el pago en efectivo: un egreso aparte la bajaría dos veces.
        $this->assertSame(0, CajaMovimiento::count());

        // Al cliente le quedaron las dos mesas, así que la orden no se cancela:
        // esa parte sí llegó a la casa.
        $this->assertSame('entregado', $o->estado);
    }

    public function test_por_transferencia_no_sale_de_la_caja(): void
    {
        [$orden, $cama] = $this->ordenConTresCosas();
        $this->pagar($orden, 2600000, 'transferencia');
        $devolucion = $this->devolver($orden, $cama);

        $this->actingAs($this->jefa())->postJson("/api/devoluciones/{$devolucion->id}/decidir", [
            'decision' => 'reembolso', 'monto' => 2000000, 'metodo' => 'transferencia', 'referencia' => 'TR-55',
        ])->assertOk();

        $pago = \App\Models\Pago::where('tipo', 'reembolso')->first();
        $this->assertSame('transferencia', $pago->metodo);
        $this->assertSame('TR-55', $pago->referencia);
        $this->assertSame(0, \App\Models\Pago::entraACaja()->where('tipo', 'reembolso')->count());
    }

    public function test_no_se_devuelve_mas_de_lo_que_pago(): void
    {
        [$orden, $cama] = $this->ordenConTresCosas();
        $this->pagar($orden, 500000);
        $devolucion = $this->devolver($orden, $cama);

        $this->actingAs($this->jefa())->postJson("/api/devoluciones/{$devolucion->id}/decidir",
            ['decision' => 'reembolso', 'monto' => 2000000])->assertStatus(422);

        $this->assertSame('pendiente', $devolucion->fresh()->estado);
        $this->assertEquals(2600000, (float) $orden->fresh()->valor_total, 'no se tocó nada');
        $this->assertSame(0, \App\Models\Pago::where('tipo', 'reembolso')->count());
    }

    /** Antes quedaba "entregado" con la cama en el taller: Despacho ya no la mostraba. */
    public function test_con_algo_en_el_taller_la_orden_no_se_cierra_como_entregada(): void
    {
        [$orden, $cama, $mesas] = $this->ordenConTresCosas();
        Produccion::where('orden_item_id', $cama->id)->update(['estado' => 'en_proceso', 'fecha_real' => null]);
        $this->pagar($orden, 1000000);
        $d = $this->devolver($orden, $mesas, 2);

        $this->actingAs($this->jefa())->postJson("/api/devoluciones/{$d->id}/decidir",
            ['decision' => 'reembolso', 'monto' => 600000])->assertOk();

        $this->assertSame('en_produccion', $orden->fresh()->estado);
        $this->assertEquals(2000000, (float) $orden->fresh()->valor_total);
    }

    public function test_si_no_queda_nada_en_la_casa_la_orden_se_cancela(): void
    {
        [$orden, $cama, $mesas] = $this->ordenConTresCosas();
        $this->pagar($orden, 2600000);
        $vendedora = Usuario::create(['nombre' => 'Paola', 'email' => 'p@d.com', 'password' => 'x',
                                      'rol' => 'vendedor', 'created_at' => now()]);
        $orden->update(['vendedor_id' => $vendedora->id]);
        DB::table('comisiones')->insert(['orden_id' => $orden->id, 'vendedor_id' => $vendedora->id, 'tienda_id' => 1,
            'mes_venta' => '2026-08', 'valor_orden' => 2600000, 'estado' => 'pendiente']);

        $d1 = $this->devolver($orden, $cama, 1);
        $d2 = $this->devolver($orden, $mesas, 2);

        $jefa = $this->jefa();
        $this->actingAs($jefa)->postJson("/api/devoluciones/{$d1->id}/decidir",
            ['decision' => 'reembolso', 'monto' => 2000000])->assertOk();
        // Con la primera todavía queda la devolución de las mesas sin decidir.
        $this->assertSame('devuelto', $orden->fresh()->estado);

        $this->actingAs($jefa)->postJson("/api/devoluciones/{$d2->id}/decidir",
            ['decision' => 'reembolso', 'monto' => 600000])->assertOk();

        // Ya no le quedó nada: la venta no existió. Y se cancela por la puerta
        // de siempre: la comisión pendiente se borra y la vendedora se entera.
        $this->assertSame('cancelado', $orden->fresh()->estado);
        $this->assertSame(0, DB::table('comisiones')->where('orden_id', $orden->id)->count());
        $this->assertTrue(DB::table('notificaciones')->where('usuario_id', $vendedora->id)
            ->where('titulo', 'Tu orden fue cancelada')->exists());
        $this->assertEquals(0, $orden->fresh()->totalPagado());
    }

    public function test_lo_devuelto_de_catalogo_no_vuelve_a_estar_a_la_venta(): void
    {
        [$orden, , $mesas] = $this->ordenConTresCosas();
        $this->pagar($orden, 600000);
        $devolucion = $this->devolver($orden, $mesas, 2);

        $this->actingAs($this->jefa())->postJson("/api/devoluciones/{$devolucion->id}/decidir",
            ['decision' => 'reembolso', 'monto' => 600000])->assertOk();

        // Las mesas volvieron rotas: salen del stock. Devolverlas a disponible
        // las pondría otra vez a la venta, y lo que hay en la bodega es justo
        // lo que el cliente no quiso.
        $inv = DB::table('inventario')->where('producto_id', 7)->first();
        $this->assertSame(3, (int) $inv->cantidad_disponible);
        $this->assertSame(0, (int) $inv->cantidad_reservada);

        $mov = DB::table('inventario_movimientos')->first();
        $this->assertSame('salida', $mov->tipo);
        $this->assertStringContainsString('Devolución dañada', $mov->motivo);
    }

    public function test_queda_escrito_en_la_orden(): void
    {
        [$orden, $cama] = $this->ordenConTresCosas();
        $devolucion = $this->devolver($orden, $cama);

        $this->actingAs($this->jefa())
            ->postJson("/api/devoluciones/{$devolucion->id}/decidir",
                ['decision' => 'a_produccion', 'notas' => 'Se cambia el espaldar'])
            ->assertOk();

        // El rastro va en el hilo de la orden, que es donde la gente ya mira.
        $mensaje = OrdenMensaje::where('orden_id', $orden->id)->latest('id')->first();
        $this->assertStringContainsString('vuelve al taller', $mensaje->mensaje);
        $this->assertStringContainsString('Se cambia el espaldar', $mensaje->mensaje);
    }

    public function test_solo_decide_quien_gestiona_produccion(): void
    {
        [$orden, $cama] = $this->ordenConTresCosas();
        $devolucion = $this->devolver($orden, $cama);

        $otro = Usuario::create(['nombre' => 'Vendedor', 'email' => 'v@d.com', 'password' => 'x',
                                 'rol' => 'vendedor', 'created_at' => now()]);

        $this->actingAs($otro)->postJson("/api/devoluciones/{$devolucion->id}/decidir",
            ['decision' => 'a_produccion'])->assertStatus(403);

        $this->assertSame('pendiente', $devolucion->fresh()->estado);
    }

    public function test_una_devolucion_no_se_resuelve_dos_veces(): void
    {
        [$orden, $cama] = $this->ordenConTresCosas();
        $this->pagar($orden, 2600000);
        $devolucion = $this->devolver($orden, $cama);
        $jefa = $this->jefa();

        $this->actingAs($jefa)->postJson("/api/devoluciones/{$devolucion->id}/decidir",
            ['decision' => 'reembolso', 'monto' => 2000000])->assertOk();

        // Volver a decidir sacaría la plata de la caja por segunda vez.
        $this->actingAs($jefa)->postJson("/api/devoluciones/{$devolucion->id}/decidir",
            ['decision' => 'reembolso', 'monto' => 2000000])->assertStatus(422);

        $this->assertSame(1, \App\Models\Pago::where('tipo', 'reembolso')->count());
    }

    public function test_el_reembolso_exige_decir_cuanto(): void
    {
        [$orden, $cama] = $this->ordenConTresCosas();
        $devolucion = $this->devolver($orden, $cama);

        $this->actingAs($this->jefa())
            ->postJson("/api/devoluciones/{$devolucion->id}/decidir", ['decision' => 'reembolso'])
            ->assertStatus(422);
    }

    // ── Cambiar: por otro igual, o por otro producto ─────────────────────────

    public function test_cambiar_por_otro_igual_aparta_otra_unidad_y_la_danada_es_merma(): void
    {
        [$orden, , $mesas] = $this->ordenConTresCosas();
        $devolucion = $this->devolver($orden, $mesas);

        $this->actingAs($this->jefa())
            ->postJson("/api/devoluciones/{$devolucion->id}/decidir", ['decision' => 'cambio_mismo'])
            ->assertOk()->assertJsonPath('estado', 'cambio_mismo');

        // Había 5 disponibles con 2 apartadas: la rota sale (4) y se aparta
        // otra para esta orden (las 2 apartadas siguen siendo 2).
        $inv = DB::table('inventario')->where('producto_id', 7)->first();
        $this->assertSame(4, (int) $inv->cantidad_disponible);
        $this->assertSame(2, (int) $inv->cantidad_reservada);

        // La orden no cambia de valor ni de renglones.
        $orden->refresh();
        $this->assertSame(2600000.0, (float) $orden->valor_total);
        $this->assertSame(2, (int) $mesas->fresh()->cantidad);
        $this->assertNotSame('devuelto', $orden->estado);
    }

    public function test_cambiar_por_otro_igual_sin_stock_no_se_puede(): void
    {
        [$orden, , $mesas] = $this->ordenConTresCosas();
        DB::table('inventario')->where('producto_id', 7)->update(['cantidad_disponible' => 2, 'cantidad_reservada' => 2]);
        $devolucion = $this->devolver($orden, $mesas);

        $this->actingAs($this->jefa())
            ->postJson("/api/devoluciones/{$devolucion->id}/decidir", ['decision' => 'cambio_mismo'])
            ->assertStatus(422);

        $this->assertSame('pendiente', $devolucion->fresh()->estado);
    }

    public function test_cambiar_por_otro_igual_lo_fabricado_se_hace_de_nuevo(): void
    {
        [$orden, $cama] = $this->ordenConTresCosas();
        $devolucion = $this->devolver($orden, $cama);

        $this->actingAs($this->jefa())
            ->postJson("/api/devoluciones/{$devolucion->id}/decidir", ['decision' => 'cambio_mismo'])
            ->assertOk();

        $produccion = Produccion::where('orden_item_id', $cama->id)->first();
        $this->assertSame('pendiente', $produccion->estado);
        $this->assertStringContainsString('Se hace de nuevo', $produccion->motivo_retraso);
        $this->assertSame('en_produccion', $orden->fresh()->estado);
    }

    public function test_cambiar_por_otro_producto_deja_de_cobrarlo_y_abre_la_orden(): void
    {
        [$orden, $cama] = $this->ordenConTresCosas();
        // Se dañó en la bodega, antes de salir: el taller la tenía lista.
        Produccion::where('orden_item_id', $cama->id)->update(['estado' => 'listo']);
        $devolucion = $this->devolver($orden, $cama);

        $this->actingAs($this->jefa())
            ->postJson("/api/devoluciones/{$devolucion->id}/decidir", ['decision' => 'cambio_otro'])
            ->assertOk()->assertJsonPath('estado', 'cambio');

        $orden->refresh();
        // La cama ($2M) deja de cobrarse: quedan las dos mesas.
        $this->assertNotNull($cama->fresh()->devuelto_en);
        $this->assertSame(600000.0, (float) $orden->valor_total);
        // Abierta para que el vendedor agregue el producto nuevo.
        $this->assertSame('pendiente_anticipo', $orden->estado);
        // Y el taller deja de trabajar en la vieja.
        $this->assertSame('cancelado', Produccion::where('orden_item_id', $cama->id)->first()->estado);
    }

    public function test_cambiar_por_otro_producto_una_de_dos_solo_quita_esa(): void
    {
        [$orden, , $mesas] = $this->ordenConTresCosas();
        $devolucion = $this->devolver($orden, $mesas, 1);

        $this->actingAs($this->jefa())
            ->postJson("/api/devoluciones/{$devolucion->id}/decidir", ['decision' => 'cambio_otro'])
            ->assertOk();

        // Vuelve una mesa: el renglón queda con una, y la rota es merma.
        $this->assertSame(1, (int) $mesas->fresh()->cantidad);
        $this->assertNull($mesas->fresh()->devuelto_en);
        $this->assertSame(2300000.0, (float) $orden->fresh()->valor_total);
        $inv = DB::table('inventario')->where('producto_id', 7)->first();
        $this->assertSame(4, (int) $inv->cantidad_disponible);
        $this->assertSame(1, (int) $inv->cantidad_reservada);
    }

    public function test_el_vendedor_registra_el_dano_con_lo_que_prefiere_el_cliente(): void
    {
        [$orden, , $mesas] = $this->ordenConTresCosas();
        $vendedor = Usuario::create(['nombre' => 'Vende', 'email' => 'v@d.com', 'password' => 'x',
                                     'rol' => 'vendedor', 'created_at' => now()]);
        $orden->update(['estado' => 'pendiente_anticipo', 'vendedor_id' => $vendedor->id]);

        $this->actingAs($vendedor)->postJson('/api/devoluciones', [
            'orden_item_id' => $mesas->id, 'cantidad' => 1, 'motivo' => 'Se rayó en la tienda',
            'fecha' => '2026-09-10', 'preferencia_cliente' => 'cambiar_otro',
        ])->assertStatus(201)->assertJsonPath('preferencia_cliente', 'cambiar_otro');

        // Queda esperando decisión, y la orden lo dice.
        $this->assertSame('devuelto', $orden->fresh()->estado);
    }
    // ── Caso real #1231: lo que volvió en el camión y dejó la orden trabada ──

    /**
     * Cama ($5.780.000) y bolsa de obsequio entregadas; los 2 tomacorrientes
     * ($165.000 c/u) volvieron en el camión porque no eran los que iban.
     * Pagada completa. Los tomas siguen apartados en la tienda (2 de 2).
     */
    private function orden1231(): array
    {
        DB::table('tiendas')->insert(['id' => 1, 'nombre' => 'Decasa Unicentro Pereira']);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'INOVAR', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('productos')->insert([['id' => 4, 'nombre' => 'CAMA FIGY'], ['id' => 385, 'nombre' => 'Toma corriente cama']]);

        $orden = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'estado' => 'devuelto',
                                'valor_total' => 6110000, 'numero_orden' => 1231]);
        $cama  = OrdenItem::create(['orden_id' => $orden->id, 'producto_id' => 4, 'cantidad' => 1, 'cantidad_entregada' => 1,
                                    'precio_unitario' => 5780000, 'es_personalizado' => false]);
        $tomas = OrdenItem::create(['orden_id' => $orden->id, 'producto_id' => 385, 'cantidad' => 2, 'cantidad_entregada' => 0,
                                    'precio_unitario' => 165000, 'es_personalizado' => false]);
        DB::table('inventario')->insert(['producto_id' => 385, 'tienda_id' => 1, 'cantidad_disponible' => 2, 'cantidad_reservada' => 2]);
        DB::table('pagos')->insert(['orden_id' => $orden->id, 'monto' => 6110000, 'metodo' => 'tarjeta', 'tipo' => 'anticipo', 'created_at' => now()]);

        $dev = Devolucion::create(['orden_id' => $orden->id, 'orden_item_id' => $tomas->id, 'cantidad' => 2,
                                   'motivo' => 'nocheros por toma corriente', 'fecha' => '2026-09-23', 'estado' => 'pendiente',
                                   'despacho_item_id' => 82]);

        return [$orden, $cama, $tomas, $dev];
    }

    private function invTomas(): array
    {
        $f = DB::table('inventario')->where('producto_id', 385)->first();

        return [(int) $f->cantidad_disponible, (int) $f->cantidad_reservada];
    }

    public function test_1231_otra_igual_falla_porque_las_unicas_son_las_apartadas(): void
    {
        [, , , $dev] = $this->orden1231();

        // Lo que pasaba: pide OTRAS dos libres y no las hay.
        $this->actingAs($this->jefa())->postJson("/api/devoluciones/{$dev->id}/decidir", ['decision' => 'cambio_mismo'])
            ->assertStatus(422);
    }

    public function test_1231_se_le_vuelve_a_llevar_sin_mover_inventario(): void
    {
        [$orden, , $tomas, $dev] = $this->orden1231();

        $this->actingAs($this->jefa())->postJson("/api/devoluciones/{$dev->id}/decidir", ['decision' => 'reentregar'])
            ->assertOk()->assertJsonPath('estado', 'reentrega');

        // Sale de "devuelto": lista para llevarle los tomas.
        $this->assertSame('listo_entrega', $orden->fresh()->estado);
        // Siguen apartados para ella y por entregar; el valor no cambia.
        $this->assertSame([2, 2], $this->invTomas());
        $this->assertSame(2, $tomas->fresh()->pendienteEntregar());
        $this->assertEquals(6110000, (float) $orden->fresh()->valor_total);
    }

    public function test_1231_se_queda_sin_los_tomas_y_la_orden_se_cierra(): void
    {
        [$orden, , $tomas, $dev] = $this->orden1231();

        $this->actingAs($this->jefa())->postJson("/api/devoluciones/{$dev->id}/decidir",
            ['decision' => 'quitar', 'vuelve_al_stock' => true])
            ->assertOk()->assertJsonPath('estado', 'quitada');

        $orden->refresh();
        // Ya tiene todo lo demás en la casa: queda entregada.
        $this->assertSame('entregado', $orden->estado);
        // Los tomas dejan de cobrarse; lo pagado queda a favor.
        $this->assertNotNull($tomas->fresh()->devuelto_en);
        $this->assertEquals(5780000, (float) $orden->valor_total);
        $this->assertEquals(-330000, $orden->saldoPendiente());
        // Estaban buenos: se sueltan para venderlos (nunca salieron de la tienda).
        $this->assertSame([2, 0], $this->invTomas());
    }

    public function test_1231_si_estaban_danados_salen_como_merma(): void
    {
        [, , , $dev] = $this->orden1231();

        $this->actingAs($this->jefa())->postJson("/api/devoluciones/{$dev->id}/decidir",
            ['decision' => 'quitar', 'vuelve_al_stock' => false])->assertOk();

        $this->assertSame([0, 0], $this->invTomas());
    }

    public function test_no_se_vuelve_a_llevar_lo_que_el_cliente_ya_tiene(): void
    {
        [, , $tomas, $dev] = $this->orden1231();
        $tomas->update(['cantidad_entregada' => 2]);

        $this->actingAs($this->jefa())->postJson("/api/devoluciones/{$dev->id}/decidir", ['decision' => 'reentregar'])
            ->assertStatus(422);
    }

    public function test_con_otra_devolucion_sin_decidir_la_orden_sigue_devuelta(): void
    {
        [$orden, $cama, , $dev] = $this->orden1231();
        Devolucion::create(['orden_id' => $orden->id, 'orden_item_id' => $cama->id, 'cantidad' => 1,
                            'motivo' => 'Rayada', 'fecha' => '2026-09-23', 'estado' => 'pendiente']);

        $this->actingAs($this->jefa())->postJson("/api/devoluciones/{$dev->id}/decidir", ['decision' => 'reentregar'])->assertOk();

        $this->assertSame('devuelto', $orden->fresh()->estado);
    }
    /**
     * `referencia` no es columna de `ordenes`: se arma en el modelo. Pedirla en
     * un select revienta en MySQL ("Unknown column") y la lista salía vacía en
     * la orden y en Producción: nadie veía la devolución de la #1231. SQLite
     * lo deja pasar (la toma como texto), así que se mira la consulta misma.
     */
    public function test_la_lista_no_pide_columnas_que_no_existen(): void
    {
        [$orden, , , $dev] = $this->orden1231();
        $consultas = [];
        DB::listen(function ($q) use (&$consultas) { $consultas[] = $q->sql; });

        $this->actingAs($this->jefa())->getJson("/api/devoluciones?orden_id={$orden->id}")->assertOk()
            ->assertJsonPath('0.id', $dev->id)
            ->assertJsonPath('0.orden_referencia', '#1231');
        $this->actingAs($this->jefa())->getJson('/api/devoluciones?estado=pendiente')->assertOk()->assertJsonCount(1);

        foreach ($consultas as $sql) {
            $this->assertStringNotContainsString('"referencia"', $sql, "Pide una columna que no existe: {$sql}");
        }
    }

    /** Antes devolver la plata siempre mandaba a merma, también lo que volvía sano. */
    public function test_al_devolver_la_plata_lo_sano_vuelve_al_inventario(): void
    {
        [$orden, , $mesas] = $this->ordenConTresCosas();   // 5 en tienda, 2 apartadas para la orden
        $this->pagar($orden, 600000);
        $d = $this->devolver($orden, $mesas, 2);

        $this->actingAs($this->jefa())->postJson("/api/devoluciones/{$d->id}/decidir",
            ['decision' => 'reembolso', 'monto' => 600000, 'vuelve_al_stock' => true])->assertOk();

        $inv = DB::table('inventario')->where('producto_id', 7)->first();
        $this->assertSame(5, (int) $inv->cantidad_disponible, 'nunca salió: sigue en la tienda');
        $this->assertSame(0, (int) $inv->cantidad_reservada, 'y queda libre para vender');
    }

    /** Lo que el cliente ya tiene en la casa va por Garantías o Cambiar producto. */
    public function test_no_se_registra_devolucion_de_lo_ya_entregado(): void
    {
        [$orden, , $mesas] = $this->ordenConTresCosas();
        $mesas->update(['cantidad_entregada' => 2]);

        $this->actingAs($this->jefa())->postJson('/api/devoluciones', [
            'orden_item_id' => $mesas->id, 'cantidad' => 1, 'motivo' => 'La trajo rayada', 'fecha' => '2026-08-26',
        ])->assertStatus(422);

        $this->assertSame(0, Devolucion::count());
    }

    // ── Saldo a favor (usuario, 2026-11-17) ─────────────────────────────────

    public function test_devolver_plata_de_una_orden_cancelada_hasta_lo_que_tiene_a_favor(): void
    {
        [$orden] = $this->ordenConTresCosas();
        $orden->update(['estado' => 'cancelado']);
        $this->pagar($orden, 500000);
        $jefa = $this->jefa();

        // En una cancelada, todo lo pagado es suyo.
        $this->actingAs($jefa)->getJson('/api/saldos-a-favor')->assertOk()
            ->assertJsonPath('0.id', $orden->id)->assertJsonPath('0.a_favor', 500000);

        $this->actingAs($jefa)->postJson("/api/ordenes/{$orden->id}/devolver-plata",
            ['monto' => 300000, 'metodo' => 'efectivo', 'motivo' => 'Ya no quiso la cama'])->assertOk()
            ->assertJsonPath('saldo_a_favor', 200000);

        $pago = \App\Models\Pago::where('tipo', 'reembolso')->first();
        $this->assertEquals(-300000, (float) $pago->monto);
        $this->assertSame('efectivo', $pago->metodo);

        // No más de lo que le queda a favor.
        $this->actingAs($jefa)->postJson("/api/ordenes/{$orden->id}/devolver-plata",
            ['monto' => 300000, 'metodo' => 'transferencia', 'motivo' => 'El resto'])->assertStatus(422);
        $this->assertSame(1, \App\Models\Pago::where('tipo', 'reembolso')->count());
    }

    public function test_en_una_orden_viva_solo_se_devuelve_lo_pagado_de_mas(): void
    {
        [$orden] = $this->ordenConTresCosas();   // vale $2,6 M
        $orden->update(['estado' => 'entregado']);
        $this->pagar($orden, 2600000);
        $jefa = $this->jefa();

        $this->actingAs($jefa)->postJson("/api/ordenes/{$orden->id}/devolver-plata",
            ['monto' => 100000, 'metodo' => 'efectivo', 'motivo' => 'x x x'])->assertStatus(422);
        $this->actingAs($jefa)->getJson('/api/saldos-a-favor')->assertOk()->assertJsonCount(0);
    }

    public function test_devolver_plata_es_de_supervisor(): void
    {
        [$orden] = $this->ordenConTresCosas();
        $orden->update(['estado' => 'cancelado']);
        $this->pagar($orden, 500000);
        $otro = Usuario::create(['nombre' => 'Vendedor', 'email' => 'v2@d.com', 'password' => 'x',
                                 'rol' => 'vendedor', 'created_at' => now()]);

        $this->actingAs($otro)->postJson("/api/ordenes/{$orden->id}/devolver-plata",
            ['monto' => 100000, 'metodo' => 'efectivo', 'motivo' => 'x x x'])->assertStatus(403);
        $this->actingAs($otro)->getJson('/api/saldos-a-favor')->assertStatus(403);
    }

    // ── Pasar el saldo a favor a otra orden (usuario, 2026-12-22) ───────────
    // "Solo a órdenes del mismo cliente". Antes se usaba Devolver plata en
    // efectivo y la caja bajaba una plata que nunca salió (#1275 → #1316).

    /** Otra orden del mismo cliente, viva, que todavía debe. */
    private function otraOrden(float $valor = 1000000, int $clienteId = 1): Orden
    {
        return Orden::create(['cliente_id' => $clienteId, 'tienda_id' => 1, 'estado' => 'en_produccion',
                              'valor_total' => $valor, 'serie' => 'FV2', 'serie_numero' => 101]);
    }

    public function test_el_saldo_a_favor_pasa_a_otra_orden_del_mismo_cliente_sin_tocar_la_caja(): void
    {
        [$orden] = $this->ordenConTresCosas();
        $orden->update(['estado' => 'cancelado']);
        $this->pagar($orden, 500000);
        $otra = $this->otraOrden();
        $jefa = $this->jefa();

        $this->actingAs($jefa)->getJson("/api/ordenes/{$orden->id}/saldo-a-favor/destinos")->assertOk()
            ->assertJsonPath('a_favor', 500000)
            ->assertJsonPath('ordenes.0.id', $otra->id)
            ->assertJsonPath('ordenes.0.debe', 1000000);

        $this->actingAs($jefa)->postJson("/api/ordenes/{$orden->id}/aplicar-saldo",
            ['destino_id' => $otra->id, 'monto' => 300000, 'motivo' => 'Se lleva otra cama'])->assertOk()
            ->assertJsonPath('saldo_a_favor', 200000);

        $this->assertEquals(200000, $orden->fresh()->saldoAFavor());
        $this->assertEquals(700000, $otra->fresh()->saldoPendiente());

        // Dos pagos enlazados, sin medio de pago: ninguno entra a una caja.
        $pagos = \App\Models\Pago::where('tipo', 'traslado_saldo')->orderBy('id')->get();
        $this->assertCount(2, $pagos);
        $this->assertEquals(-300000, (float) $pagos[0]->monto);
        $this->assertEquals(300000, (float) $pagos[1]->monto);
        $this->assertNull($pagos[0]->metodo);
        $this->assertSame(0, \App\Models\Pago::entraACaja()->where('tipo', 'traslado_saldo')->count());
        $this->assertSame(0, \App\Models\Pago::where('tipo', 'reembolso')->count());

        // Queda dicho en las dos órdenes.
        $this->assertSame(1, DB::table('orden_mensajes')->where('orden_id', $orden->id)->count());
        $this->assertSame(1, DB::table('orden_mensajes')->where('orden_id', $otra->id)->count());

        // No se edita como un abono: descuadraría la otra orden.
        $this->actingAs($jefa)->patchJson("/api/pagos/{$pagos[1]->id}", ['monto' => 100000])->assertStatus(422);
    }

    public function test_no_pasa_mas_de_lo_que_tiene_a_favor_ni_de_lo_que_debe_la_otra(): void
    {
        [$orden] = $this->ordenConTresCosas();
        $orden->update(['estado' => 'cancelado']);
        $this->pagar($orden, 500000);
        $otra = $this->otraOrden(200000);
        $jefa = $this->jefa();

        $this->actingAs($jefa)->postJson("/api/ordenes/{$orden->id}/aplicar-saldo",
            ['destino_id' => $otra->id, 'monto' => 600000])->assertStatus(422);
        // La otra solo debe $200.000: pasarle más dejaría la plata a favor allá.
        $this->actingAs($jefa)->postJson("/api/ordenes/{$orden->id}/aplicar-saldo",
            ['destino_id' => $otra->id, 'monto' => 300000])->assertStatus(422);
        $this->assertSame(0, \App\Models\Pago::where('tipo', 'traslado_saldo')->count());
    }

    public function test_a_la_orden_de_otra_persona_lo_pasa_un_supervisor_buscandola(): void
    {
        [$orden] = $this->ordenConTresCosas();
        $orden->update(['estado' => 'cancelado']);
        $this->pagar($orden, 500000);
        DB::table('clientes')->insert(['id' => 2, 'nombre' => 'Carlos Esposo', 'created_at' => now(), 'updated_at' => now()]);
        $deOtro    = $this->otraOrden(1000000, 2);
        $cancelada = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'estado' => 'cancelado',
                                    'valor_total' => 1000000, 'serie' => 'FV2', 'serie_numero' => 102]);
        $jefa = $this->jefa();
        foreach (['numero_anulado', 'contacto_nombre'] as $c) {
            if (! Schema::hasColumn('ordenes', $c)) Schema::table('ordenes', fn (Blueprint $t) => $t->string($c)->nullable());
        }

        // Sin buscar salen solo las del mismo cliente; buscando, la del esposo.
        $this->actingAs($jefa)->getJson("/api/ordenes/{$orden->id}/saldo-a-favor/destinos")->assertOk()
            ->assertJsonPath('de_otros', true)->assertJsonCount(0, 'ordenes');
        $this->actingAs($jefa)->getJson("/api/ordenes/{$orden->id}/saldo-a-favor/destinos?q=esposo")->assertOk()
            ->assertJsonPath('ordenes.0.id', $deOtro->id)
            ->assertJsonPath('ordenes.0.cliente', 'Carlos Esposo')
            ->assertJsonPath('ordenes.0.mismo_cliente', false);

        $this->actingAs($jefa)->postJson("/api/ordenes/{$orden->id}/aplicar-saldo",
            ['destino_id' => $cancelada->id, 'monto' => 100000])->assertStatus(422);
        $this->actingAs($jefa)->postJson("/api/ordenes/{$orden->id}/aplicar-saldo",
            ['destino_id' => $deOtro->id, 'monto' => 100000])->assertOk();
        $this->assertEquals(900000, $deOtro->fresh()->saldoPendiente());
        // En la orden que recibe queda dicho de quién era la plata.
        $this->assertStringContainsString('Sra. Pérez',
            (string) DB::table('orden_mensajes')->where('orden_id', $deOtro->id)->value('mensaje'));
    }

    public function test_el_vendedor_pasa_el_saldo_de_lo_suyo_solo_al_mismo_cliente(): void
    {
        [$orden] = $this->ordenConTresCosas();
        $orden->update(['estado' => 'cancelado']);
        $this->pagar($orden, 500000);
        DB::table('clientes')->insert(['id' => 2, 'nombre' => 'Otro cliente', 'created_at' => now(), 'updated_at' => now()]);
        $buena  = $this->otraOrden();
        $deOtro = $this->otraOrden(1000000, 2);
        $vendedor = Usuario::create(['nombre' => 'Vendedor', 'email' => 'v3@d.com', 'password' => 'x',
                                     'rol' => 'vendedor', 'created_at' => now()]);
        $pasar = fn ($destino) => $this->actingAs($vendedor)->postJson("/api/ordenes/{$orden->id}/aplicar-saldo",
            ['destino_id' => $destino->id, 'monto' => 100000]);

        // Una orden que no es suya ni de su tienda no la toca.
        $pasar($buena)->assertStatus(403);
        $this->actingAs($vendedor)->getJson("/api/ordenes/{$orden->id}/saldo-a-favor/destinos")->assertStatus(403);

        $orden->update(['vendedor_id' => $vendedor->id]);
        $this->actingAs($vendedor)->getJson("/api/ordenes/{$orden->id}/saldo-a-favor/destinos")->assertOk()
            ->assertJsonPath('de_otros', false)->assertJsonCount(1, 'ordenes');
        $this->actingAs($vendedor)->getJson("/api/ordenes/{$orden->id}/saldo-a-favor/destinos?q=otro")->assertStatus(403);
        $pasar($deOtro)->assertStatus(403);
        $pasar($buena)->assertOk();
        $this->assertSame(2, \App\Models\Pago::where('tipo', 'traslado_saldo')->count());

        // Devolver la plata sigue siendo solo del supervisor.
        $this->actingAs($vendedor)->postJson("/api/ordenes/{$orden->id}/devolver-plata",
            ['monto' => 100000, 'metodo' => 'efectivo', 'motivo' => 'x x x'])->assertStatus(403);
    }

    // ── La caja registra todo (usuario, 2026-11-23) ─────────────────────────
    // "Se restó cosas en una caja y ni siquiera se sabe por qué": la devolución
    // salía como "Venta" con "+$-200.000", corregir o borrar un pago cambiaba
    // el saldo sin rastro y anular un egreso lo borraba de verdad.

    private function prepararCaja(): void
    {
        Schema::table('usuarios', function (Blueprint $t) {
            $t->boolean('independiente')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable();
        });
        DB::table('tiendas')->insert(['id' => 2, 'nombre' => 'Decasa El Edén']);
        Schema::table('tiendas', function (Blueprint $t) {
            $t->boolean('es_independientes')->default(false);
            $t->boolean('activa')->default(true);
        });
        // Sin la columna, SQLite toma "despacho_item_id" como texto y la caja
        // no encuentra ningún pago.
        if (! Schema::hasColumn('pagos', 'despacho_item_id')) {
            Schema::table('pagos', fn (Blueprint $t) => $t->unsignedBigInteger('despacho_item_id')->nullable());
        }
        (require database_path('migrations/2026_11_24_000001_bitacora_de_caja.php'))->up();
    }

    public function test_la_devolucion_sale_en_la_caja_como_devolucion_de_quien_la_entrego_y_de_la_caja_escogida(): void
    {
        [$orden, $cama, $mesas] = $this->ordenConTresCosas();
        $this->prepararCaja();
        $vendedora = Usuario::create(['nombre' => 'Paola', 'email' => 'p@d.com', 'password' => 'x', 'rol' => 'vendedor', 'created_at' => now()]);
        $orden->update(['vendedor_id' => $vendedora->id]);
        $mesas->update(['cantidad_entregada' => 2]);
        $this->pagar($orden, 2600000);
        DB::table('pagos')->update(['tienda_id' => 2]);   // el abono entró en El Edén
        $jefa = $this->jefa();

        $this->actingAs($jefa)->postJson("/api/devoluciones/{$this->devolver($orden, $cama)->id}/decidir", [
            'decision' => 'reembolso', 'monto' => 200000, 'caja_tienda_id' => 2,
        ])->assertOk();

        $pago = \App\Models\Pago::where('tipo', 'reembolso')->first();
        $this->assertSame($jefa->id, (int) $pago->vendedor_id, 'a nombre de quien la entregó, no de la vendedora');
        $this->assertSame(2, (int) $pago->tienda_id, 'sale de la caja que se escogió, no de la de la orden');

        $balance = $this->actingAs($jefa)->getJson('/api/caja/balance?tienda_id=2')->assertOk();
        $this->assertEquals(2600000, $balance->json('ingreso_ventas'));
        $this->assertEquals(200000, $balance->json('devoluciones'));
        $this->assertEquals(2400000, $balance->json('balance'));

        $fila = collect($this->actingAs($jefa)->getJson('/api/caja/movimientos?tienda_id=2')->json())
            ->firstWhere('tipo', 'devolucion');
        $this->assertNotNull($fila, 'sale como devolución, no como venta');
        $this->assertEquals(200000, $fila['monto']);
        $this->assertStringContainsString('Devolución de plata', $fila['concepto']);
        $this->assertSame('Manuela', $fila['usuario']);

        // La tienda de la orden (Norte) no se toca.
        $this->assertEquals(0, $this->actingAs($jefa)->getJson('/api/caja/balance?tienda_id=1')->json('balance'));
    }

    public function test_corregir_un_pago_de_efectivo_a_transferencia_queda_en_la_caja(): void
    {
        [$orden] = $this->ordenConTresCosas();
        $this->prepararCaja();
        $this->pagar($orden, 500000);
        $jefa = $this->jefa();

        $this->actingAs($jefa);
        \App\Models\Pago::first()->update(['metodo' => 'transferencia']);

        $bit = \App\Models\CajaBitacora::sole();
        $this->assertSame(1, (int) $bit->tienda_id);
        $this->assertEquals(-500000, (float) $bit->efecto);
        $this->assertSame($jefa->id, (int) $bit->usuario_id);
        $this->assertStringContainsString('transferencia', $bit->descripcion);

        // El saldo ya trae el cambio: el renglón explica, no se suma otra vez.
        $this->assertEquals(0, $this->getJson('/api/caja/balance?tienda_id=1')->json('balance'));
        $fila = collect($this->getJson('/api/caja/movimientos?tienda_id=1')->json())->firstWhere('tipo', 'correccion');
        $this->assertEquals(-500000, $fila['monto']);
        $this->assertTrue($fila['no_suma']);

        // Cambiar solo el monto también.
        \App\Models\Pago::first()->update(['metodo' => 'efectivo']);
        \App\Models\Pago::first()->update(['monto' => 450000]);
        $this->assertEquals([-500000, 500000, -50000],
            \App\Models\CajaBitacora::orderBy('id')->pluck('efecto')->map(fn ($e) => (float) $e)->all());

        // Lo que no es de caja no deja renglón.
        $this->pagar($orden, 100000, 'tarjeta');
        \App\Models\Pago::where('metodo', 'tarjeta')->first()->update(['monto' => 90000]);
        $this->assertSame(3, \App\Models\CajaBitacora::count());
    }

    public function test_borrar_los_pagos_de_una_orden_queda_en_la_caja(): void
    {
        [$orden] = $this->ordenConTresCosas();
        $this->prepararCaja();
        $this->pagar($orden, 300000);
        $this->pagar($orden, 100000, 'transferencia');

        $this->actingAs($this->jefa());
        \App\Models\Pago::borrarDeLaOrden($orden->id, 'Orden FV2-100 eliminada: subida dos veces');

        $this->assertSame(0, \App\Models\Pago::count());
        $bit = \App\Models\CajaBitacora::sole();   // la transferencia no era de caja
        $this->assertSame('borrado', $bit->motivo);
        $this->assertEquals(-300000, (float) $bit->efecto);
        $this->assertStringContainsString('subida dos veces', $bit->descripcion);
        $this->assertSame($orden->id, (int) $bit->orden_id);
    }

    public function test_anular_un_egreso_no_lo_borra(): void
    {
        $this->ordenConTresCosas();
        $this->prepararCaja();
        $jefa = $this->jefa();
        $mov = CajaMovimiento::create(['tienda_id' => 1, 'usuario_id' => $jefa->id, 'tipo' => 'egreso',
                                       'monto' => 80000, 'concepto' => 'Domicilio']);

        $this->actingAs($jefa);
        $this->assertEquals(-80000, $this->getJson('/api/caja/balance?tienda_id=1')->json('balance'));

        $this->deleteJson("/api/caja/movimiento/{$mov->id}", ['motivo' => 'Lo pagó la fábrica'])->assertNoContent();

        $mov->refresh();
        $this->assertNotNull($mov->anulado_at, 'sigue existiendo');
        $this->assertSame($jefa->id, (int) $mov->anulado_por_id);
        $this->assertEquals(0, $this->getJson('/api/caja/balance?tienda_id=1')->json('balance'), 'ya no suma');

        $fila = collect($this->getJson('/api/caja/movimientos?tienda_id=1')->json())->firstWhere('id', 'mov_' . $mov->id);
        $this->assertTrue($fila['anulado']);
        $this->assertSame('Lo pagó la fábrica', $fila['motivo_anulacion']);
        $this->assertSame('Manuela', $fila['anulado_por']);

        $this->deleteJson("/api/caja/movimiento/{$mov->id}")->assertStatus(422);
    }

    /** Caso real de producción: la #1275 restó $1 M de la caja que nunca salieron. */
    public function test_la_correccion_de_la_1275_devuelve_el_millon_a_la_caja(): void
    {
        $this->prepararCaja();
        if (! Schema::hasTable('orden_ediciones')) {
            Schema::create('orden_ediciones', function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id');
                $t->json('cambios'); $t->timestamp('created_at')->nullable();
            });
        }
        $jefa = $this->jefa();
        DB::table('tiendas')->insert(['id' => 5, 'nombre' => 'Decasa Unicentro Pereira']);
        DB::table('clientes')->insert(['id' => 9, 'nombre' => 'Jairo arcila', 'created_at' => now(), 'updated_at' => now()]);
        $orden = Orden::create(['cliente_id' => 9, 'tienda_id' => 5, 'estado' => 'cancelado',
                                'valor_total' => 0, 'numero_orden' => 1275]);
        \App\Models\Pago::create(['orden_id' => $orden->id, 'tienda_id' => 5, 'tipo' => 'anticipo',
                                  'monto' => 1000000, 'metodo' => 'transferencia']);
        $devolucion = \App\Models\Pago::create(['orden_id' => $orden->id, 'tienda_id' => 5, 'tipo' => 'reembolso',
                                  'monto' => -1000000, 'metodo' => 'efectivo', 'notas' => 'Devolución del saldo a favor']);

        $this->actingAs($jefa);
        $this->assertEquals(-1000000, $this->getJson('/api/caja/balance?tienda_id=5')->json('balance'));

        $migracion = require database_path('migrations/2026_11_24_000002_devolucion_1275_no_salio_de_la_caja.php');
        ob_start(); $migracion->up(); ob_end_clean();

        $this->assertSame('otro', $devolucion->fresh()->metodo);
        $this->assertEquals(-1000000, (float) $devolucion->fresh()->monto, 'el monto no cambia: salió hacia la #1316');
        $this->assertEquals(0, $this->getJson('/api/caja/balance?tienda_id=5')->json('balance'));

        $bit = \App\Models\CajaBitacora::sole();
        $this->assertEquals(1000000, (float) $bit->efecto);
        $this->assertSame(5, (int) $bit->tienda_id);
        $this->assertStringContainsString('#1316', $bit->descripcion);
        $this->assertSame(1, OrdenMensaje::where('orden_id', $orden->id)->count());

        // Otra vez no hace nada.
        ob_start(); $migracion->up(); ob_end_clean();
        $this->assertSame(1, \App\Models\CajaBitacora::count());
    }

    /**
     * Traen el cliente y la plata: antes le salían todas a cualquier sesión,
     * también a un conductor sin permisos (auditoría de seguridad, 2026-12-24).
     */
    public function test_cada_quien_ve_las_devoluciones_de_sus_ordenes(): void
    {
        // Se mira si alguien lleva un paso del taller: eso también deja abrir órdenes.
        Schema::create('tipos_proceso', function (Blueprint $t) { $t->id(); $t->string('clave')->nullable(); $t->string('linea')->nullable(); });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tipo_proceso_id'); $t->unsignedBigInteger('usuario_id'); $t->string('linea')->nullable();
        });
        [$orden, $cama] = $this->ordenConTresCosas();
        $quien = fn (string $rol, array $mas = []) => Usuario::create($mas + [
            'nombre' => $rol, 'email' => uniqid() . '@d.com', 'password' => 'x', 'rol' => $rol, 'created_at' => now()]);

        $duena = $quien('vendedor');
        $orden->update(['vendedor_id' => $duena->id]);
        $this->devolver($orden, $cama);
        $ve = fn (Usuario $u, string $filtro = '') => count($this->actingAs($u)->getJson('/api/devoluciones' . $filtro)->assertOk()->json());

        $this->assertSame(1, $ve($duena), 'quien la vendió');
        $this->assertSame(1, $ve($duena, "?orden_id={$orden->id}"), 'en el detalle de su orden');
        $this->assertSame(1, $ve($this->jefa()));
        $this->assertSame(1, $ve($quien('conductor', ['acceso_despacho' => true])), 'quien despacha');

        $otra = $quien('vendedor');
        $this->assertSame(0, $ve($otra));
        $this->assertSame(0, $ve($otra, "?orden_id={$orden->id}"), 'tampoco pidiéndola por su número');
        $this->assertSame(0, $ve($quien('conductor')));
    }
}
