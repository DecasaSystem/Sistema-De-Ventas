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
        Schema::create('comisiones', function (Blueprint $t) { $t->string('clave_unica')->nullable()->unique(); $t->string('forma_pago_pagada')->nullable();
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

    // ── Los demás roles van como un vendedor (revisión de seguridad H2) ──────
    //
    // Antes solo se restringía al rol que se llama exactamente 'vendedor': un
    // conductor, alguien del taller o un rol creado en Gestión veía, editaba y
    // cobraba todas las órdenes. El dueño decidió (2026-12-10) que van como un
    // vendedor: lo suyo y lo de su tienda.

    /** Lo que necesita veProduccion() para preguntar por los pasos del taller. */
    private function conTaller(): void
    {
        Schema::table('usuarios', function (Blueprint $t) {
            $t->boolean('acceso_despacho')->default(false);
            $t->boolean('acceso_produccion')->default(false);
        });
        Schema::create('tipos_proceso', function (Blueprint $t) {
            $t->id(); $t->string('clave'); $t->string('nombre'); $t->boolean('activo')->default(true);
        });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('tipo_proceso_id');
            $t->string('linea')->default('ambas');
        });
    }

    private function conRol(string $nombre, string $rol, ?int $tienda, array $extra = []): Usuario
    {
        return Usuario::create(array_merge([
            'nombre' => $nombre, 'email' => "$nombre@d.com", 'password' => 'x', 'rol' => $rol,
            'tienda_default_id' => $tienda, 'created_at' => now(),
        ], $extra));
    }

    public function test_un_conductor_o_un_rol_de_gestion_no_ve_edita_ni_cobra_lo_de_otra_tienda(): void
    {
        $this->conTaller();
        DB::table('tiendas')->insert(['id' => 3, 'nombre' => 'Decasa Unicentro']);
        $otra  = $this->vendedor('Otra', 3);
        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 3, 'vendedor_id' => $otra->id,
            'estado' => 'en_produccion', 'valor_total' => 800000,
        ]);

        foreach ([$this->conRol('Conductor', 'conductor', 1), $this->conRol('Asesora', 'asesora_comercial', 1)] as $u) {
            $this->assertNotContains($orden->id, $this->loQueVe($u), $u->rol);
            $this->actingAs($u)->getJson("/api/ordenes/{$orden->id}")->assertStatus(403);
            $this->assertFalse($orden->laPuedeCobrar($u), $u->rol);
            $this->assertFalse($orden->laPuedeEditar($u), $u->rol);
        }

        // El supervisor sigue viendo todo.
        $jefa = $this->conRol('Jefa', 'supervisor', 1);
        $this->assertContains($orden->id, $this->loQueVe($jefa));
    }

    public function test_un_rol_de_gestion_trabaja_las_ventas_de_su_tienda_como_un_vendedor(): void
    {
        $this->conTaller();
        $marta = $this->vendedor('Marta', 1);
        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $marta->id,
            'estado' => 'en_produccion', 'valor_total' => 500000,
        ]);
        $asesora = $this->conRol('Asesora', 'asesora_comercial', 1);

        $this->assertContains($orden->id, $this->loQueVe($asesora));
        $this->assertTrue($orden->laPuedeCobrar($asesora));
        $this->assertTrue($orden->laPuedeEditar($asesora));
    }

    public function test_el_taller_y_despacho_leen_la_orden_pero_no_la_cobran(): void
    {
        $this->conTaller();
        DB::table('tiendas')->insert(['id' => 3, 'nombre' => 'Decasa Unicentro']);
        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 3, 'vendedor_id' => 99,
            'estado' => 'en_produccion', 'valor_total' => 800000,
        ]);

        // Un ebanista con un paso del taller la abre desde "Mis pasos".
        $ebanista = $this->conRol('Ebanista', 'ebanista', null);
        $paso = DB::table('tipos_proceso')->insertGetId(['clave' => 'ebanisteria', 'nombre' => 'Ebanistería']);
        DB::table('proceso_trabajadores')->insert(['usuario_id' => $ebanista->id, 'tipo_proceso_id' => $paso]);
        // Y quien despacha, desde la cola de Despacho.
        $despacho = $this->conRol('Despacho', 'despachador', 1, ['acceso_despacho' => true]);

        foreach ([$ebanista, $despacho] as $u) {
            $this->assertTrue($orden->laPuedeVer($u), $u->rol);
            $this->assertFalse($orden->laPuedeCobrar($u), $u->rol);
            $this->assertFalse($orden->laPuedeEditar($u), $u->rol);
        }

        // A un vendedor con acceso a despacho no se le abre más de lo suyo.
        $vendedor = $this->conRol('Vende', 'vendedor', 1, ['acceso_despacho' => true]);
        $this->assertFalse($orden->laPuedeVer($vendedor));
    }

    public function test_los_cambios_de_plata_los_aprueba_un_supervisor_para_todos_los_demas(): void
    {
        $orden = new Orden(['estado' => 'en_produccion']);
        $orden->created_at = now()->subDays(30);

        foreach (['vendedor', 'conductor', 'ebanista', 'asesora_comercial'] as $rol) {
            $u = new Usuario(['rol' => $rol]);
            $this->assertTrue(\App\Services\CambiosDePlata::requiereAprobacion($u, $orden), $rol);
            $this->assertTrue(\App\Services\CambiosDePlata::edicionVencida($u, $orden), $rol);
        }

        $jefa = new Usuario(['rol' => 'supervisor']);
        $this->assertFalse(\App\Services\CambiosDePlata::requiereAprobacion($jefa, $orden));
        $this->assertFalse(\App\Services\CambiosDePlata::edicionVencida($jefa, $orden));
    }
    // ── Segundo grupo de la revisión de seguridad (H8–H12, H17) ──────────────

    public function test_solo_el_supervisor_corrige_fechas_de_entrega(): void
    {
        $marta = $this->vendedor('Marta', 1);
        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $marta->id,
            'estado' => 'en_produccion', 'valor_total' => 500000,
        ]);

        foreach ([$marta, $this->conRol('Conductor', 'conductor', 1)] as $u) {
            $this->actingAs($u)
                ->patchJson("/api/ordenes/{$orden->id}/fechas-entrega", ['items' => [['id' => 1, 'fecha' => '2027-01-10']]])
                ->assertStatus(403);
        }
    }

    public function test_las_ordenes_de_un_cliente_salen_solo_las_que_uno_puede_ver(): void
    {
        DB::table('tiendas')->insert(['id' => 3, 'nombre' => 'Decasa Unicentro']);
        $marta = $this->vendedor('Marta', 1);
        $otra  = $this->vendedor('Otra', 3);
        $suya  = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $marta->id, 'estado' => 'en_produccion', 'valor_total' => 500000]);
        $ajena = Orden::create(['cliente_id' => 1, 'tienda_id' => 3, 'vendedor_id' => $otra->id,  'estado' => 'en_produccion', 'valor_total' => 800000]);

        $ids = collect($this->actingAs($marta)->getJson('/api/clientes/1/ordenes')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($suya->id, $ids);
        $this->assertNotContains($ajena->id, $ids);

        // Y el resumen del cliente cuenta solo esa.
        $this->assertSame(1, $this->actingAs($marta)->getJson('/api/clientes/1')->assertOk()->json('total_ordenes'));
    }

    public function test_sacar_la_base_de_clientes_es_solo_del_supervisor(): void
    {
        $this->actingAs($this->vendedor('Marta', 1))->getJson('/api/clientes/exportar')->assertStatus(403);
        $this->actingAs($this->conRol('Conductor', 'conductor', 1))->getJson('/api/clientes/exportar')->assertStatus(403);
    }

    public function test_el_ranking_de_vendedores_no_se_exporta_sin_ser_supervisor(): void
    {
        $this->actingAs($this->vendedor('Marta', 1))
            ->getJson('/api/reportes/exportar?tipo=vendedores')
            ->assertStatus(403);
    }

    public function test_la_bandeja_de_redes_pide_el_permiso_de_redes(): void
    {
        Schema::table('usuarios', fn (Blueprint $t) => $t->boolean('acceso_redes')->default(false));
        $conductor = $this->conRol('Conductor', 'conductor', 1);

        $this->actingAs($conductor)->getJson('/api/redes/conversaciones')->assertStatus(403);
        $this->actingAs($conductor)->postJson('/api/redes/conversaciones/1/tomar')->assertStatus(403);
    }

    public function test_el_despacho_de_una_orden_ajena_no_se_ve(): void
    {
        $this->conTaller();
        DB::table('tiendas')->insert(['id' => 3, 'nombre' => 'Decasa Unicentro']);
        $orden = Orden::create(['cliente_id' => 1, 'tienda_id' => 3, 'vendedor_id' => 99, 'estado' => 'listo_entrega', 'valor_total' => 800000]);

        $this->actingAs($this->vendedor('Marta', 1))
            ->getJson("/api/despacho/por-orden/{$orden->id}")
            ->assertStatus(403);
    }
}
