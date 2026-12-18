<?php

namespace Tests\Feature;

use App\Models\Orden;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Una venta compartida tiene que salirle a todos los que cobran por ella.
 *
 * Dos formas de compartir, y ninguna de las dos se veía:
 *
 *  - Entre vendedores (`covendedor_id`): el que ayudó comisiona la mitad, pero
 *    la orden no le aparecía en ninguna parte.
 *  - Un independiente que le abona la venta a una tienda
 *    (`tienda_abonada_id`): la mitad de esa comisión se reparte entre TODA la
 *    gente de la tienda, y ninguno de ellos la veía.
 *
 * La lista filtraba solo por `vendedor_id`, así que quien no la vendió no la
 * veía aunque le tocara parte.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class VerOrdenesCompartidasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('ve_todas_ordenes')->default(false); $t->boolean('independiente')->default(false);
            $t->boolean('facturacion')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->boolean('comisiones_compartidas')->default(false); });
        Schema::create('clientes', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->timestamps(); });
        Schema::create('productos', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->string('categoria')->nullable(); });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('cliente_id')->nullable(); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->unsignedBigInteger('vendedor_id')->nullable(); $t->unsignedBigInteger('covendedor_id')->nullable();
            $t->unsignedBigInteger('tienda_abonada_id')->nullable(); $t->boolean('es_compartida')->default(false);
            $t->string('estado')->default('pendiente_anticipo'); $t->string('tipo')->default('venta');
            $t->decimal('valor_total', 15, 2)->default(0); $t->decimal('descuento_total', 15, 2)->default(0);
            $t->decimal('descuento_condicionado', 15, 2)->default(0);
            $t->timestamp('descuento_condicionado_revertido_at')->nullable();
            $t->unsignedInteger('numero_orden')->nullable(); $t->string('serie')->nullable();
            $t->unsignedInteger('serie_numero')->nullable(); $t->unsignedInteger('cotizacion_numero')->nullable();
            $t->timestamp('confirmada_en')->nullable(); $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('producto_id')->nullable();
            $t->string('nombre_custom')->nullable(); $t->integer('cantidad')->default(1);
            $t->decimal('precio_unitario', 15, 2)->default(0);
            $t->boolean('es_personalizado')->default(false); $t->boolean('es_restauracion')->default(false);
            $t->date('fecha_entrega_prom')->nullable(); $t->date('devuelto_en')->nullable();
            $t->timestamps();
        });
        Schema::create('produccion', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_item_id'); $t->string('estado')->default('pendiente');
            $t->date('fecha_inicio')->nullable(); $t->date('fecha_compromiso')->nullable();
            $t->date('fecha_real')->nullable(); $t->text('motivo_retraso')->nullable();
            $t->unsignedBigInteger('despachado_por')->nullable();
        });
        Schema::create('pagos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('vendedor_id')->nullable();
            $t->decimal('monto', 15, 2)->default(0); $t->string('tipo')->nullable();
            $t->string('metodo')->nullable(); $t->string('referencia')->nullable();
            $t->string('comprobante_url')->nullable(); $t->text('notas')->nullable();
            $t->unsignedBigInteger('tienda_id')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('orden_fijadas', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id');
        });
        // El abono a un almacén se reparte entre el equipo registrado y mira
        // los reemplazos para saber quién de verdad estaba: sin estas tablas,
        // sincronizarAbonoAlmacen() no arranca.
        Schema::create('tienda_asesores_comision', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->char('mes', 7);
            $t->unsignedBigInteger('vendedor_id'); $t->timestamps();
        });
        Schema::create('tienda_reemplazos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->string('tipo')->default('reemplazo');
            $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('reemplaza_a_id')->nullable();
            $t->date('desde'); $t->date('hasta')->nullable();
            $t->string('nota')->nullable(); $t->timestamps();
        });
        // Registrar un pago recalcula las comisiones de la orden.
        Schema::create('comisiones', function (Blueprint $t) { $t->string('clave_unica')->nullable()->unique(); $t->unsignedInteger('complemento')->default(0); $t->unique(['orden_id', 'vendedor_id', 'complemento']); $t->string('forma_pago_pagada')->nullable();
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('vendedor_id');
            $t->unsignedBigInteger('tienda_id')->nullable(); $t->char('mes_venta', 7);
            $t->decimal('valor_orden', 15, 2)->default(0); $t->date('fecha_venta')->nullable();
            $t->date('fecha_disponible')->nullable(); $t->string('estado')->default('pendiente');
            $t->decimal('monto_comision', 15, 2)->nullable(); $t->timestamp('fecha_pago')->nullable();
            $t->unsignedBigInteger('pagada_por')->nullable(); $t->boolean('notificado_lista')->default(false);
            $t->boolean('es_covendedor')->default(false); $t->string('origen')->nullable();
            $t->timestamps();
        });
        // El detalle la carga siempre, aunque la orden no tenga ediciones.
        Schema::create('orden_ediciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->json('cambios')->nullable(); $t->timestamps();
        });

        $this->completarEsquemaDeEntregas();

        DB::table('tiendas')->insert([
            ['id' => 1, 'nombre' => 'Decasa Norte'],
            ['id' => 2, 'nombre' => 'Independientes'],
        ]);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Cliente', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function vendedor(string $nombre, ?int $tienda, bool $independiente = false): Usuario
    {
        return Usuario::create([
            'nombre' => $nombre, 'email' => "$nombre@d.com", 'password' => 'x', 'rol' => 'vendedor',
            've_todas_ordenes' => false, 'independiente' => $independiente,
            'tienda_default_id' => $tienda, 'created_at' => now(),
        ]);
    }

    /** Los ids que le salen a alguien en su lista de órdenes. */
    private function loQueVe(Usuario $u): array
    {
        return collect($this->actingAs($u)->getJson('/api/ordenes')->assertOk()->json('data'))
            ->pluck('id')->all();
    }

    public function test_la_venta_que_un_independiente_abona_a_una_tienda_le_sale_a_esa_tienda(): void
    {
        $henry = $this->vendedor('Henry', 2, independiente: true);
        $marta = $this->vendedor('Marta', 1);
        $ajena = $this->vendedor('Ajena', null);

        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 2, 'vendedor_id' => $henry->id,
            'tienda_abonada_id' => 1, 'estado' => 'en_produccion', 'valor_total' => 2000000,
        ]);

        $this->assertContains($orden->id, $this->loQueVe($marta), 'la tienda abonada tiene que verla');
        $this->assertContains($orden->id, $this->loQueVe($henry), 'quien la vendió la sigue viendo');
        $this->assertNotContains($orden->id, $this->loQueVe($ajena), 'quien no tiene parte, no');
    }

    public function test_la_orden_compartida_con_otro_vendedor_le_sale_al_covendedor(): void
    {
        $genesis = $this->vendedor('Genesis', 1);
        $juan    = $this->vendedor('Juan', 1);

        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $genesis->id,
            'covendedor_id' => $juan->id, 'es_compartida' => true,
            'estado' => 'en_produccion', 'valor_total' => 1000000,
        ]);

        $this->assertContains($orden->id, $this->loQueVe($juan));
    }

    public function test_el_borrador_de_un_independiente_todavia_no_se_comparte(): void
    {
        $henry = $this->vendedor('Henry', 2, independiente: true);
        $marta = $this->vendedor('Marta', 1);

        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 2, 'vendedor_id' => $henry->id,
            'tienda_abonada_id' => 1, 'estado' => 'borrador', 'valor_total' => 500000,
        ]);

        // Todavía se está armando: aparecería a medio hacer en la lista de una
        // tienda que aún no sabe que existe.
        $this->assertNotContains($orden->id, $this->loQueVe($marta));
    }

    public function test_si_le_sale_en_la_lista_la_puede_abrir(): void
    {
        $henry = $this->vendedor('Henry', 2, independiente: true);
        $marta = $this->vendedor('Marta', 1);
        $ajena = $this->vendedor('Ajena', null);

        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 2, 'vendedor_id' => $henry->id,
            'tienda_abonada_id' => 1, 'estado' => 'en_produccion', 'valor_total' => 2000000,
        ]);

        $this->actingAs($marta)->getJson("/api/ordenes/{$orden->id}")->assertOk();
        $this->actingAs($ajena)->getJson("/api/ordenes/{$orden->id}")->assertStatus(403);
    }

    public function test_la_tienda_con_la_que_se_comparte_tambien_puede_cobrar(): void
    {
        $henry = $this->vendedor('Henry', 2, independiente: true);
        $marta = $this->vendedor('Marta', 1);
        $ajena = $this->vendedor('Ajena', null);

        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 2, 'vendedor_id' => $henry->id,
            'tienda_abonada_id' => 1, 'estado' => 'en_produccion', 'valor_total' => 1000000,
        ]);

        // El cliente llega a la tienda con la que se compartió y abona ahí.
        $this->actingAs($marta)
            ->postJson("/api/ordenes/{$orden->id}/pagos", [
                'monto' => 300000, 'tipo' => 'abono', 'metodo' => 'efectivo',
                'comprobante_url' => 'https://ejemplo/recibo.jpg',
            ])
            ->assertCreated();

        $this->assertSame(300000.0, (float) DB::table('pagos')->where('orden_id', $orden->id)->sum('monto'));

        $this->actingAs($ajena)
            ->postJson("/api/ordenes/{$orden->id}/pagos", [
                'monto' => 100000, 'tipo' => 'abono', 'metodo' => 'efectivo',
                'comprobante_url' => 'https://ejemplo/recibo.jpg',
            ])
            ->assertStatus(403);
    }

    /** Lo que editar toca y las demás pruebas no: las columnas que se corrigen y la tabla de avisos. */
    private function paraEditar(): void
    {
        Schema::table('ordenes', function (Blueprint $t) {
            $t->text('notas')->nullable(); $t->string('direccion_envio')->nullable();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo'); $t->string('titulo');
            $t->text('mensaje'); $t->boolean('leida')->default(false); $t->boolean('urgente')->default(false);
            $t->json('datos')->nullable(); $t->timestamps();
        });
    }

    public function test_el_covendedor_y_la_tienda_con_la_que_se_comparte_tambien_la_editan(): void
    {
        $this->paraEditar();
        $henry = $this->vendedor('Henry', 2, independiente: true);
        $marta = $this->vendedor('Marta', 1);
        $ana   = $this->vendedor('Ana', null);
        $ajena = $this->vendedor('Ajena', null);

        // Un independiente abona la mitad a Norte, y además comparte con Ana.
        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 2, 'vendedor_id' => $henry->id,
            'es_compartida' => true, 'covendedor_id' => $ana->id,
            'tienda_abonada_id' => 1, 'estado' => 'en_produccion', 'valor_total' => 1000000,
        ]);

        // La venta es de todos ellos: cualquiera corrige la dirección.
        $this->actingAs($ana)
            ->patchJson("/api/ordenes/{$orden->id}", ['direccion_envio' => 'Calle 10 # 5-20'])
            ->assertOk();
        $this->actingAs($marta)
            ->patchJson("/api/ordenes/{$orden->id}", ['notas' => 'Cliente pasa el sábado'])
            ->assertOk();

        $orden->refresh();
        $this->assertSame('Calle 10 # 5-20', $orden->direccion_envio);
        $this->assertSame('Cliente pasa el sábado', $orden->notas);

        // Quien no vendió, no comparte ni es de la tienda abonada, sigue fuera.
        $this->actingAs($ajena)
            ->patchJson("/api/ordenes/{$orden->id}", ['notas' => 'x'])
            ->assertStatus(403);
    }

    public function test_una_orden_de_otra_tienda_sigue_sin_verse(): void
    {
        DB::table('tiendas')->insert(['id' => 3, 'nombre' => 'Decasa Unicentro']);
        $marta = $this->vendedor('Marta', 1);
        $otra  = $this->vendedor('Otra', 3);

        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 3, 'vendedor_id' => $otra->id,
            'estado' => 'en_produccion', 'valor_total' => 800000,
        ]);

        $this->assertNotContains($orden->id, $this->loQueVe($marta));
        $this->actingAs($marta)->getJson("/api/ordenes/{$orden->id}")->assertStatus(403);
    }

    // ── Las ventas de la tienda son de la tienda ─────────────────────────────

    public function test_las_ventas_de_la_tienda_le_salen_a_todo_el_que_trabaja_ahi(): void
    {
        $yo    = $this->vendedor('Yo', 1);
        $marta = $this->vendedor('Marta', 1);

        $mia   = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $yo->id,    'estado' => 'en_produccion', 'valor_total' => 800000]);
        $deElla = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $marta->id, 'estado' => 'pendiente_anticipo', 'valor_total' => 500000]);

        $this->assertContains($mia->id, $this->loQueVe($marta), 'mis ventas le salen a ella');
        $this->assertContains($deElla->id, $this->loQueVe($yo), 'y las de ella a mí');

        // Y la puede atender: abrirla y recibirle un abono.
        $this->actingAs($marta)->getJson("/api/ordenes/{$mia->id}")->assertOk();
        $this->assertTrue($mia->fresh()->laPuedeCobrar($marta));
    }

    /**
     * El detalle le dice a la pantalla si puede cobrarla y editarla.
     *
     * Usuario, 2026-11-27: "a algunas órdenes no dejan registrar abonos a los
     * vendedores que no son supervisores". Eran las de un compañero de la
     * tienda: el servidor lo dejaba, pero la pantalla tenía la regla vieja y
     * escondía "Registrar pago" y "Editar". Ahora la pantalla lee esto.
     */
    public function test_el_detalle_dice_que_la_companera_de_tienda_puede_cobrar_y_editar(): void
    {
        $yo    = $this->vendedor('Yo', 1);
        $marta = $this->vendedor('Marta', 1);
        $mia   = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $yo->id, 'estado' => 'en_produccion', 'valor_total' => 800000]);

        $this->actingAs($marta)->getJson("/api/ordenes/{$mia->id}")
            ->assertOk()
            ->assertJsonPath('puede_cobrar', true)
            ->assertJsonPath('puede_editar', true);
    }

    /** Y a quien solo la puede ver (el facturador de otra tienda) le dice que no. */
    public function test_el_detalle_dice_que_el_facturador_de_otra_tienda_no_cobra_ni_edita(): void
    {
        $otra  = $this->vendedor('Otra', 2);
        $orden = Orden::create(['cliente_id' => 1, 'tienda_id' => 2, 'vendedor_id' => $otra->id, 'estado' => 'en_produccion', 'valor_total' => 800000]);

        $facturadora = $this->vendedor('Facturadora', 1);
        $facturadora->update(['facturacion' => true]);

        $this->actingAs($facturadora->fresh())->getJson("/api/ordenes/{$orden->id}")
            ->assertOk()
            ->assertJsonPath('puede_cobrar', false)
            ->assertJsonPath('puede_editar', false);
    }

    // ── Filtro "Vendedor" de la lista ─────────────────────────────────────────

    private function ids(Usuario $u, array $params): array
    {
        return collect($this->actingAs($u)->getJson('/api/ordenes?' . http_build_query($params))->assertOk()->json('data'))
            ->pluck('id')->sort()->values()->all();
    }

    public function test_el_filtro_por_vendedor_trae_lo_que_vendio_y_lo_que_le_compartieron(): void
    {
        $yo    = $this->vendedor('Yo', 1);
        $marta = $this->vendedor('Marta', 1);

        $deMarta    = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $marta->id, 'estado' => 'en_produccion', 'valor_total' => 500000]);
        $compartida = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $yo->id, 'covendedor_id' => $marta->id, 'es_compartida' => true, 'estado' => 'en_produccion', 'valor_total' => 600000]);
        $mia        = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $yo->id, 'estado' => 'en_produccion', 'valor_total' => 700000]);

        $this->assertSame([$deMarta->id, $compartida->id], $this->ids($yo, ['vendedor_id' => $marta->id]));
        $this->assertSame([$compartida->id, $mia->id], $this->ids($yo, ['vendedor_id' => $yo->id]));
        $this->assertCount(3, $this->ids($yo, []), 'sin filtro, todas las de la tienda');
    }

    public function test_el_filtro_por_vendedor_no_abre_ordenes_de_otra_tienda(): void
    {
        $yo   = $this->vendedor('Yo', 1);
        $otro = $this->vendedor('Otro', 3);

        Orden::create(['cliente_id' => 1, 'tienda_id' => 3, 'vendedor_id' => $otro->id, 'estado' => 'en_produccion', 'valor_total' => 500000]);

        $this->assertSame([], $this->ids($yo, ['vendedor_id' => $otro->id]));
    }

    public function test_la_lista_de_vendedores_del_filtro_sale_de_lo_que_uno_ve(): void
    {
        $yo     = $this->vendedor('Yo', 1);
        $marta  = $this->vendedor('Marta', 1);
        $ayuda  = $this->vendedor('Ayudante', null);
        $otro   = $this->vendedor('Otro', 3);
        $jefe   = Usuario::create(['nombre' => 'Jefe', 'email' => 'jefe@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now()]);

        Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $marta->id, 'covendedor_id' => $ayuda->id, 'estado' => 'en_produccion', 'valor_total' => 500000]);
        Orden::create(['cliente_id' => 1, 'tienda_id' => 3, 'vendedor_id' => $otro->id, 'estado' => 'en_produccion', 'valor_total' => 500000]);
        // Una cotización no es orden: su vendedor no entra por ella.
        Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $yo->id, 'estado' => 'cotizacion', 'valor_total' => 100000]);

        $nombres = fn (Usuario $u) => collect($this->actingAs($u)->getJson('/api/ordenes/vendedores')->assertOk()->json())
            ->pluck('nombre')->sort()->values()->all();

        $this->assertSame(['Ayudante', 'Marta'], $nombres($yo), 'los de su tienda y con quien compartieron, no los de otra');
        $this->assertSame(['Ayudante', 'Marta', 'Otro'], $nombres($jefe), 'el supervisor ve a todos los que han vendido');
    }

    public function test_si_me_cambio_de_tienda_lo_que_vendi_alla_sigue_siendo_de_esa_tienda_y_mio(): void
    {
        DB::table('tiendas')->insert(['id' => 3, 'nombre' => 'Decasa Unicentro']);
        $yo    = $this->vendedor('Yo', 1);
        $marta = $this->vendedor('Marta', 1);

        $enElNorte = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $yo->id, 'estado' => 'en_produccion', 'valor_total' => 800000]);
        $deMarta   = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $marta->id, 'estado' => 'en_produccion', 'valor_total' => 600000]);

        // Me paso a Unicentro y vendo allá.
        $yo->update(['tienda_default_id' => 3]);
        $enUnicentro = Orden::create(['cliente_id' => 1, 'tienda_id' => 3, 'vendedor_id' => $yo->id, 'estado' => 'en_produccion', 'valor_total' => 900000]);

        $veMarta = $this->loQueVe($marta);
        $this->assertContains($enElNorte->id, $veMarta, 'lo que vendí en el Norte le sigue saliendo a ella');
        $this->assertNotContains($enUnicentro->id, $veMarta, 'lo que vendo ahora en Unicentro, no');

        $veoYo = $this->loQueVe($yo->fresh());
        $this->assertContains($enElNorte->id, $veoYo, 'y a mí me sigue saliendo, porque es mía');
        $this->assertContains($enUnicentro->id, $veoYo);
        $this->assertNotContains($deMarta->id, $veoYo, 'lo de Marta en el Norte ya no me sale');
    }

    public function test_la_cotizacion_y_el_borrador_de_un_companero_todavia_no_son_de_la_tienda(): void
    {
        $yo    = $this->vendedor('Yo', 1);
        $marta = $this->vendedor('Marta', 1);

        $cotizacion = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $marta->id, 'estado' => 'cotizacion', 'valor_total' => 500000]);
        $borrador   = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $marta->id, 'estado' => 'borrador', 'valor_total' => 500000]);

        $veo = $this->loQueVe($yo);
        $this->assertNotContains($cotizacion->id, $veo);
        $this->assertNotContains($borrador->id, $veo);
    }

    public function test_un_independiente_no_ve_las_ventas_de_otro_independiente(): void
    {
        $henry  = $this->vendedor('Henry', 2, independiente: true);
        $flabio = $this->vendedor('Flabio', 2, independiente: true);

        $deFlabio = Orden::create(['cliente_id' => 1, 'tienda_id' => 2, 'vendedor_id' => $flabio->id, 'estado' => 'en_produccion', 'valor_total' => 700000]);

        $this->assertNotContains($deFlabio->id, $this->loQueVe($henry), 'las ventas del independiente son solo suyas');
    }

    // ── El facturador ────────────────────────────────────────────────────────

    private function facturador(): Usuario
    {
        $u = $this->vendedor('Facturadora', 1);
        $u->update(['facturacion' => true]);
        return $u->fresh();
    }

    /**
     * El facturador tiene que revisar lo que factura, venga de donde venga.
     *
     * El sistema ya le avisa de cada abono de CUALQUIER tienda y le deja
     * tomar su facturación (PagoController::tomarFacturacion no mira tienda ni
     * estado). Lo que faltaba era poder abrir la orden: le llegaba el aviso,
     * entraba, y le salía "No autorizado" con un 403.
     */
    public function test_el_facturador_puede_abrir_una_orden_de_otra_tienda(): void
    {
        $otra  = $this->vendedor('Otra', 2);
        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 2, 'vendedor_id' => $otra->id,
            'estado' => 'en_produccion', 'valor_total' => 800000,
        ]);

        $this->actingAs($this->facturador())
            ->getJson("/api/ordenes/{$orden->id}")->assertOk();
    }

    /** Y también las que todavía no se han entregado. */
    public function test_el_facturador_ve_las_que_no_estan_entregadas(): void
    {
        $otra = $this->vendedor('Otra', 1);
        foreach (['pendiente_anticipo', 'en_produccion', 'entregado'] as $estado) {
            Orden::create([
                'cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $otra->id,
                'estado' => $estado, 'valor_total' => 100000,
            ]);
        }

        $this->assertCount(3, $this->loQueVe($this->facturador()));
    }

    /**
     * Ver no es tocar: se le abrió la lectura, no el resto. Recibir plata de
     * una orden que no es suya ni de su tienda sigue cerrado, igual que antes.
     */
    public function test_ver_todas_no_le_da_permiso_de_cobrar_ni_de_editar(): void
    {
        $otra  = $this->vendedor('Otra', 2);
        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 2, 'vendedor_id' => $otra->id,
            'estado' => 'en_produccion', 'valor_total' => 800000,
        ]);

        $facturadora = $this->facturador();

        $this->assertFalse($orden->laPuedeCobrar($facturadora));
        $this->assertFalse($orden->laPuedeEditar($facturadora));

        $this->actingAs($facturadora)
            ->patchJson("/api/ordenes/{$orden->id}", ['notas' => 'x'])
            ->assertStatus(403);
    }

    /** Lo que ya podía: cobrar las entregadas de su propia tienda. */
    public function test_el_facturador_sigue_pudiendo_cobrar_las_entregadas_de_su_tienda(): void
    {
        $otra  = $this->vendedor('Otra', 1);
        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $otra->id,
            'estado' => 'entregado', 'valor_total' => 800000,
        ]);

        $this->assertTrue($orden->laPuedeCobrar($this->facturador()));
    }

    /** Y quien no es facturador sigue sin ver lo ajeno. */
    public function test_sin_la_marca_de_facturacion_no_cambia_nada(): void
    {
        $otra  = $this->vendedor('Otra', 2);
        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 2, 'vendedor_id' => $otra->id,
            'estado' => 'en_produccion', 'valor_total' => 800000,
        ]);

        $this->actingAs($this->vendedor('Marta', 1))
            ->getJson("/api/ordenes/{$orden->id}")->assertStatus(403);
    }

    // ── Una orden que no existe ──────────────────────────────────────────────

    public function test_una_orden_que_no_existe_se_dice_en_palabras(): void
    {
        $r = $this->actingAs($this->vendedor('Marta', 1))->getJson('/api/ordenes/939');

        $r->assertStatus(404)->assertJson(['no_existe' => true]);
        $this->assertStringNotContainsString('No query results', $r->json('message'));
        $this->assertStringContainsString('ya no existe', $r->json('message'));
    }

    public function test_si_se_elimino_dice_cuando_quien_y_por_que(): void
    {
        Schema::create('ordenes_eliminadas', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->string('referencia')->nullable();
            $t->string('cliente_nombre')->nullable(); $t->string('motivo'); $t->unsignedBigInteger('eliminada_por_id');
            $t->timestamps();
        });
        $jefe = $this->vendedor('Jefa', 1);
        DB::table('ordenes_eliminadas')->insert([
            'orden_id' => 939, 'referencia' => '#4311', 'cliente_nombre' => 'Jorge Adkins',
            'motivo' => 'Duplicada', 'eliminada_por_id' => $jefe->id,
            'created_at' => '2026-10-02 15:00:00', 'updated_at' => '2026-10-02 15:00:00',
        ]);

        $r = $this->actingAs($this->vendedor('Marta', 1))->getJson('/api/ordenes/939');

        $r->assertStatus(404)->assertJson(['no_existe' => true, 'eliminada' => true]);
        $this->assertSame('La orden #4311 (de Jorge Adkins) se eliminó el 02/10/2026 por Jefa. Motivo: Duplicada', $r->json('message'));
    }

    // ── Quien no es vendedor ni supervisor (2026-12-18) ─────────────────────
    // Las reglas decían "si no es vendedor, puede todo": alguien del taller con
    // el módulo Órdenes cobraba y cancelaba ventas de cualquier tienda.

    private function persona(string $nombre, string $rol, array $extra = []): Usuario
    {
        foreach (['acceso_ordenes', 'acceso_despacho', 'acceso_costos'] as $c) {
            if (! Schema::hasColumn('usuarios', $c)) {
                Schema::table('usuarios', fn (Blueprint $t) => $t->boolean($c)->default(false));
            }
        }
        if (! Schema::hasTable('tipos_proceso')) {
            Schema::create('tipos_proceso', function (Blueprint $t) { $t->id(); $t->string('clave'); $t->boolean('activo')->default(true); });
            Schema::create('proceso_trabajadores', function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('tipo_proceso_id'); $t->unsignedBigInteger('usuario_id'); $t->string('linea')->nullable();
            });
        }
        $u = Usuario::create([
            'nombre' => $nombre, 'email' => "$nombre@d.com", 'password' => 'x', 'rol' => $rol, 'created_at' => now(),
        ]);
        $u->forceFill($extra)->save();

        return $u->fresh();
    }

    private function ventaDe(Usuario $quien, array $extra = []): Orden
    {
        return Orden::create($extra + [
            'cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $quien->id,
            'estado' => 'pendiente_anticipo', 'valor_total' => 1000000,
        ]);
    }

    private const PAGO = ['monto' => 100000, 'metodo' => 'efectivo', 'tipo' => 'abono',
        'comprobante_url' => 'https://res.cloudinary.com/x/a.jpg'];

    public function test_un_operario_con_ordenes_las_ve_pero_no_las_toca(): void
    {
        $orden    = $this->ventaDe($this->vendedor('Marta', 1));
        // Con sede en la tienda de la venta: tampoco por eso es del equipo.
        $operario = $this->persona('Operario', 'operario', ['acceso_ordenes' => true, 'tienda_default_id' => 1]);

        $this->assertContains($orden->id, $this->loQueVe($operario));
        $this->getJson("/api/ordenes/{$orden->id}")->assertOk()
            ->assertJsonPath('puede_cobrar', false)->assertJsonPath('puede_editar', false);

        $this->postJson("/api/ordenes/{$orden->id}/pagos", self::PAGO)->assertForbidden();
        $this->patchJson("/api/ordenes/{$orden->id}", ['anticipo_pct' => 10])->assertForbidden();
        $this->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])->assertForbidden();

        $this->assertSame('pendiente_anticipo', $orden->fresh()->estado);
        $this->assertSame(0, DB::table('pagos')->count());
    }

    public function test_sin_ningun_modulo_no_abre_una_orden_por_su_numero(): void
    {
        $orden = $this->ventaDe($this->vendedor('Marta', 1));

        foreach (['operario', 'conductor'] as $rol) {
            $this->actingAs($this->persona($rol, $rol));
            $this->getJson("/api/ordenes/{$orden->id}")->assertForbidden();
            $this->getJson("/api/ordenes/{$orden->id}/pagos")->assertForbidden();
            $this->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])->assertForbidden();
        }
    }

    public function test_el_conductor_abre_la_orden_que_lleva(): void
    {
        $orden     = $this->ventaDe($this->vendedor('Marta', 1));
        $conductor = $this->persona('Conductor', 'conductor');
        $despacho  = \App\Models\Despacho::create(['conductor_id' => $conductor->id, 'fecha' => '2026-12-18', 'estado' => 'asignado']);
        DB::table('despacho_items')->insert(['despacho_id' => $despacho->id, 'orden_id' => $orden->id, 'estado' => 'pendiente']);

        $this->assertTrue($orden->laPuedeVer($conductor));
        $this->assertFalse($orden->laPuedeCobrar($conductor));
        $this->assertFalse($orden->laPuedeEditar($conductor));
    }

    public function test_con_solo_las_suyas_en_ordenes_le_salen_las_que_vendio_trabajo_o_entrega(): void
    {
        (require database_path('migrations/2026_12_18_000002_ordenes_solo_suyas_en_usuarios.php'))->up();
        if (! Schema::hasTable('paso_trabajadores')) {
            Schema::create('paso_trabajadores', function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('paso_id'); $t->unsignedBigInteger('usuario_id');
            });
        }
        if (! Schema::hasTable('produccion_pasos')) {
            Schema::create('produccion_pasos', function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('produccion_id'); $t->string('tipo_proceso')->nullable(); $t->string('estado')->nullable(); $t->integer('orden')->default(1);
            });
        }
        \App\Support\CachesDePeticion::olvidarTodo();

        $marta    = $this->vendedor('Marta', 1);
        $operario = $this->persona('Operario', 'operario', ['acceso_ordenes' => true, 'ordenes_solo_suyas' => true]);
        $ajena    = $this->ventaDe($marta);
        $vendida  = $this->ventaDe($operario);
        $compartida = $this->ventaDe($marta, ['covendedor_id' => $operario->id]);
        $trabajada  = $this->ventaDe($marta);
        $item = DB::table('orden_items')->insertGetId(['orden_id' => $trabajada->id, 'producto_id' => 1, 'cantidad' => 1, 'precio_unitario' => 1]);
        $pieza = DB::table('produccion')->insertGetId(['orden_item_id' => $item]);
        $paso = DB::table('produccion_pasos')->insertGetId(['produccion_id' => $pieza]);
        DB::table('paso_trabajadores')->insert(['paso_id' => $paso, 'usuario_id' => $operario->id]);
        $llevada  = $this->ventaDe($marta);
        $despacho = \App\Models\Despacho::create(['conductor_id' => $operario->id, 'fecha' => '2026-12-18', 'estado' => 'asignado']);
        DB::table('despacho_items')->insert(['despacho_id' => $despacho->id, 'orden_id' => $llevada->id, 'estado' => 'pendiente']);

        $suyas = [$vendida->id, $compartida->id, $trabajada->id, $llevada->id];
        $this->assertEqualsCanonicalizing($suyas, array_map('intval', [...$this->loQueVe($operario)]));
        $this->assertFalse($ajena->laPuedeVer($operario));
        foreach ([$vendida, $compartida, $trabajada, $llevada] as $o) {
            $this->assertTrue($o->laPuedeVer($operario));
        }
        // Haber trabajado en ella no deja cobrarla.
        $this->assertFalse($trabajada->laPuedeCobrar($operario));

        // Con Despacho abre cualquiera desde allá, pero en Órdenes sigue con las suyas.
        $operario->forceFill(['acceso_despacho' => true])->save();
        $this->assertTrue($ajena->laPuedeVer($operario));
        $this->assertEqualsCanonicalizing($suyas, array_map('intval', [...$this->loQueVe($operario)]));

        // A un vendedor no le aplica: su mínimo sigue siendo lo de su tienda.
        $pedro = $this->persona('Pedro', 'vendedor', ['acceso_ordenes' => true, 'ordenes_solo_suyas' => true, 'tienda_default_id' => 1]);
        $this->assertContains($ajena->id, $this->loQueVe($pedro));
    }

    public function test_quien_no_es_vendedor_sigue_manejando_lo_que_vendio(): void
    {
        $henry = $this->persona('Henry', 'ebanista', ['independiente' => true]);
        $orden = $this->ventaDe($henry, ['tienda_id' => 2]);

        $this->assertTrue($orden->laPuedeVer($henry));
        $this->actingAs($henry)->postJson("/api/ordenes/{$orden->id}/pagos", self::PAGO)->assertCreated();
        $this->assertTrue($orden->laPuedeEditar($henry));
        // Como a cualquier vendedor: la plata la aprueba un supervisor.
        $this->assertTrue(\App\Services\CambiosDePlata::requiereAprobacion($henry, $orden));
        $this->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])->assertForbidden();
    }

    public function test_el_vendedor_que_ve_todas_solo_toca_las_de_su_tienda(): void
    {
        $marta = $this->vendedor('Marta', 1);
        $orden = $this->ventaDe($marta);
        $deSuTienda = $this->ventaDe($marta, ['tienda_id' => 2]);
        $sup   = $this->persona('Sup', 'supervisor');
        $todas = $this->persona('Todas', 'vendedor', ['ve_todas_ordenes' => true, 'acceso_ordenes' => true, 'tienda_default_id' => 2]);

        $this->assertTrue($orden->laPuedeVer($sup) && $orden->laPuedeCobrar($sup) && $orden->laPuedeEditar($sup));
        $this->assertContains($orden->id, $this->loQueVe($todas));
        $this->assertTrue($orden->laPuedeVer($todas));
        $this->assertFalse($orden->laPuedeCobrar($todas));
        $this->assertFalse($orden->laPuedeEditar($todas));
        $this->assertTrue($deSuTienda->laPuedeCobrar($todas) && $deSuTienda->laPuedeEditar($todas));
        $this->assertFalse(\App\Services\CambiosDePlata::requiereAprobacion($sup, $orden));
        $this->assertTrue(\App\Services\CambiosDePlata::requiereAprobacion($todas, $orden));
    }

    public function test_el_excel_de_vendedores_es_solo_de_supervisores(): void
    {
        foreach (['operario', 'vendedor'] as $rol) {
            $this->actingAs($this->persona($rol, $rol))
                ->getJson('/api/reportes/exportar?tipo=vendedores')->assertForbidden();
        }
    }
}
