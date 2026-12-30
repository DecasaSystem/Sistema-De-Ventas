<?php

namespace Tests\Feature;

use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Crear una cotización y pasarla a orden sin perder nada (revisión del
 * 2026-12-03). Antes la cotización no guardaba si un producto era
 * restauración, obsequio, con promoción o con la tela por definir, ni el
 * descuento por efectivo; y la conversión no recibía el comprobante del
 * anticipo. Una restauración cotizada salía como venta: número de venta,
 * suma a la meta y anexo de ventas.
 *
 * El esquema se monta a mano (igual que BorradorNoReservaTest).
 */
class CotizacionCrearYConvertirTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('ve_todas_ordenes')->default(true); $t->boolean('independiente')->default(false);
            $t->string('firma_url')->nullable();
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('es_fabrica')->default(false);
            $t->boolean('comisiones_compartidas')->default(false);
        });
        Schema::create('clientes', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('telefono')->nullable();
            $t->string('cedula')->nullable(); $t->string('direccion')->nullable(); $t->timestamps();
        });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('categoria')->nullable();
            $t->decimal('precio_base', 15, 2)->nullable(); $t->decimal('precio_pieza', 15, 2)->nullable();
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('cliente_id')->nullable(); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->unsignedBigInteger('vendedor_id')->nullable(); $t->string('canal')->nullable();
            $t->string('tipo')->default('venta'); $t->string('estado')->default('pendiente_anticipo');
            $t->timestamp('listo_entrega_at')->nullable(); $t->boolean('entrega_inmediata')->default(false);
            $t->timestamp('confirmada_en')->nullable();
            $t->decimal('valor_total', 15, 2)->default(0); $t->decimal('descuento_total', 15, 2)->default(0);
            $t->decimal('descuento_condicionado', 15, 2)->default(0);
            $t->decimal('descuento_condicionado_pct', 5, 2)->nullable();
            $t->timestamp('descuento_condicionado_revertido_at')->nullable();
            $t->decimal('anticipo_pct', 5, 2)->default(0); $t->text('notas')->nullable();
            $t->date('fecha_sugerida_vendedor')->nullable();
            $t->boolean('es_compartida')->default(false); $t->unsignedBigInteger('covendedor_id')->nullable();
            $t->string('factura_foto_url')->nullable(); $t->string('firma_url')->nullable();
            $t->string('anexo_foto_url')->nullable();
            $t->string('departamento_envio')->nullable(); $t->string('ciudad_envio')->nullable();
            $t->string('direccion_envio')->nullable();
            $t->unsignedBigInteger('tienda_abonada_id')->nullable();
            $t->string('serie')->nullable(); $t->string('motivo_serie')->nullable();
            $t->unsignedInteger('serie_numero')->nullable(); $t->unsignedInteger('numero_orden')->nullable();
            $t->string('grupo_secuencia')->nullable();
            $t->unsignedInteger('cotizacion_numero')->nullable();
            $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('producto_id')->nullable();
            $t->string('nombre_custom')->nullable(); $t->string('categoria_custom')->nullable();
            $t->unsignedBigInteger('variante_id')->nullable(); $t->unsignedBigInteger('combo_config_id')->nullable();
            $t->string('variante_detalle')->nullable(); $t->unsignedBigInteger('tienda_origen_id')->nullable();
            $t->integer('cantidad')->default(1); $t->decimal('precio_unitario', 15, 2)->default(0);
            $t->boolean('es_personalizado')->default(false); $t->boolean('fabricar_pedido')->default(false);
            $t->boolean('es_restauracion')->default(false); $t->boolean('producto_unico')->default(false);
            $t->boolean('es_regalo')->default(false); $t->boolean('usa_stock_tienda')->default(false);
            $t->json('specs_personalizacion')->nullable(); $t->string('boceto_url')->nullable();
            $t->json('boceto_fotos')->nullable(); $t->date('fecha_entrega_prom')->nullable();
            $t->date('devuelto_en')->nullable(); $t->text('motivo_devolucion')->nullable();
            $t->timestamps();
        });
        Schema::create('produccion', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_item_id'); $t->date('fecha_inicio')->nullable();
            $t->date('fecha_compromiso')->nullable(); $t->date('fecha_real')->nullable();
            $t->string('estado')->default('pendiente'); $t->text('motivo_retraso')->nullable();
            $t->unsignedBigInteger('despachado_por')->nullable();
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            $t->integer('stock_minimo')->default(1);
        });
        Schema::create('inventario_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->unsignedBigInteger('variante_id')->nullable();
            $t->string('tipo'); $t->integer('cantidad'); $t->string('motivo')->nullable();
            $t->unsignedBigInteger('usuario_id')->nullable(); $t->timestamps();
        });
        Schema::create('comisiones', function (Blueprint $t) { $t->string('clave_unica')->nullable()->unique(); $t->unsignedInteger('complemento')->default(0); $t->unique(['orden_id', 'vendedor_id', 'complemento']); $t->string('forma_pago_pagada')->nullable();
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('vendedor_id');
            $t->unsignedBigInteger('tienda_id')->nullable(); $t->char('mes_venta', 7);
            $t->decimal('valor_orden', 15, 2)->default(0); $t->date('fecha_venta')->nullable();
            $t->date('fecha_disponible')->nullable(); $t->string('estado')->default('pendiente');
            $t->decimal('monto_comision', 15, 2)->nullable(); $t->timestamp('fecha_pago')->nullable();
            $t->unsignedBigInteger('pagada_por')->nullable(); $t->boolean('notificado_lista')->default(false);
            $t->boolean('es_covendedor')->default(false); $t->timestamps();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo'); $t->string('titulo');
            $t->text('mensaje'); $t->boolean('leida')->default(false); $t->boolean('urgente')->default(false);
            $t->json('datos')->nullable(); $t->timestamps();
        });
        Schema::create('orden_secuencias', function (Blueprint $t) {
            $t->string('grupo', 50)->primary(); $t->unsignedInteger('ultimo_numero')->default(0);
        });
        Schema::create('pagos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('vendedor_id')->nullable(); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->string('tipo'); $t->decimal('monto', 15, 2); $t->string('metodo')->nullable();
            $t->string('referencia')->nullable(); $t->text('notas')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('orden_ediciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id');
            $t->json('cambios')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('consultas_costo', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->timestamps();
        });

        $this->completarEsquemaDeEntregas();
        // Lo propio de la cotización.
        Schema::table('ordenes', function (Blueprint $t) {
            $t->string('contacto_nombre')->nullable(); $t->string('contacto_telefono')->nullable();
            $t->string('contacto_email')->nullable(); $t->string('cotizacion_estado')->nullable();
            $t->date('cotizacion_valida_hasta')->nullable(); $t->string('motivo_perdida')->nullable();
            $t->boolean('sin_descontar_iva')->default(false);
        });

        DB::table('tiendas')->insert(['id' => 1, 'nombre' => 'Decasa Norte']);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Cliente', 'telefono' => '3001234567', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('productos')->insert(['id' => 5, 'nombre' => 'Mesa', 'categoria' => 'comedores', 'precio_base' => 100000]);
        DB::table('inventario')->insert(['producto_id' => 5, 'tienda_id' => 1, 'cantidad_disponible' => 3, 'cantidad_reservada' => 0]);
    }

    private function vendedor(): Usuario
    {
        return Usuario::create([
            'nombre' => 'Vendedora', 'email' => 'v@d.com', 'password' => 'x', 'rol' => 'vendedor',
            'tienda_default_id' => 1, 'firma_url' => 'https://ejemplo/firma-v.png', 'created_at' => now(),
        ]);
    }

    private function cotizar(Usuario $v, array $items, array $extra = []): Orden
    {
        $r = $this->actingAs($v)->postJson('/api/cotizaciones', array_merge([
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'items' => $items,
        ], $extra))->assertCreated();

        return Orden::with('items')->find($r->json('id'));
    }

    private function convertir(Usuario $v, Orden $cot, array $extra = [])
    {
        return $this->actingAs($v)->postJson("/api/cotizaciones/{$cot->id}/convertir", array_merge([
            'cliente_id'     => 1,
            'firma_url'      => 'https://ejemplo/firma-cliente.png',
            'anexo_foto_url' => 'https://ejemplo/anexo.png',
            'anticipo_monto' => 0,
            'aceptar_cambios_precio' => true,
        ], $extra));
    }

    private function restauracion(array $extra = []): array
    {
        return array_merge([
            'nombre_custom' => 'Sofá de la clienta', 'categoria_custom' => 'Restauración', 'cantidad' => 1,
            'precio_unitario' => 800000, 'es_personalizado' => true, 'es_restauracion' => true,
            'specs_personalizacion' => ['descripcion_trabajo' => 'Tapizado ×1'],
        ], $extra);
    }

    public function test_la_cotizacion_guarda_restauracion_obsequio_descuentos_y_tela_por_definir(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [
            ['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 90000, 'descuento_unitario' => 10000,
             'tela_por_definir' => true, 'es_personalizado' => false],
            ['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 0, 'es_regalo' => true, 'es_personalizado' => false],
        ], ['descuento_condicionado_monto' => 4500]);

        $venta  = $cot->items->firstWhere('es_regalo', false);
        $regalo = $cot->items->firstWhere('es_regalo', true);
        $this->assertTrue((bool) $venta->tela_por_definir);
        $this->assertEquals(10000, (float) $venta->descuento_unitario);
        $this->assertTrue((bool) $regalo->es_regalo);
        $this->assertEquals(4500, (float) $cot->descuento_condicionado);
        $this->assertEquals(85500, (float) $cot->valor_total, 'el total guardado es el que se vio: 90.000 − 4.500');
        $this->assertSame('venta', $cot->tipo);
    }

    public function test_una_restauracion_cotizada_se_convierte_como_restauracion(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [$this->restauracion()]);
        $this->assertSame('restauracion', $cot->tipo);
        $this->assertTrue((bool) $cot->items->first()->es_restauracion);

        // Sin anexo: en una restauración es opcional.
        $this->convertir($v, $cot, ['anexo_foto_url' => null])->assertOk();

        $orden = $cot->fresh();
        $this->assertSame(Orden::SERIE_RESTAURACION, $orden->serie, 'lleva su serie R, no el consecutivo de venta');
        $this->assertNull($orden->numero_orden);
    }

    public function test_no_se_mezcla_venta_y_restauracion(): void
    {
        $v = $this->vendedor();
        $this->actingAs($v)->postJson('/api/cotizaciones', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica',
            'items' => [
                $this->restauracion(),
                ['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false],
            ],
        ])->assertStatus(422);
    }

    public function test_con_obsequio_no_queda_esperando_precio(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [
            ['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false],
            ['nombre_custom' => 'Cojín', 'cantidad' => 1, 'precio_unitario' => 0, 'es_regalo' => true, 'es_personalizado' => true, 'producto_unico' => true],
        ]);

        $this->convertir($v, $cot)->assertOk();
        $this->assertSame('pendiente_anticipo', $cot->fresh()->estado);
    }

    public function test_al_convertir_guarda_comprobante_y_direccion(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]]);

        $this->convertir($v, $cot, [
            'anticipo_monto' => 50000, 'anticipo_metodo' => 'transferencia',
            'factura_fotos' => ['https://ejemplo/comp1.png', 'https://ejemplo/comp2.png'],
            'departamento_envio' => 'Quindío', 'ciudad_envio' => 'Armenia', 'direccion_envio' => 'Cra 14 # 1-2',
        ])->assertOk();

        $orden = $cot->fresh();
        $this->assertSame('https://ejemplo/comp1.png', $orden->factura_foto_url);
        $this->assertCount(2, $orden->factura_fotos);
        $this->assertSame('Cra 14 # 1-2', $orden->direccion_envio);
        $this->assertSame(1, (int) DB::table('pagos')->where('orden_id', $orden->id)->count());
    }

    public function test_el_descuento_por_efectivo_se_quita_si_el_anticipo_es_con_tarjeta(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]],
            ['descuento_condicionado_monto' => 5000]);
        $this->assertEquals(95000, (float) $cot->valor_total);

        $this->convertir($v, $cot, ['anticipo_monto' => 50000, 'anticipo_metodo' => 'tarjeta'])->assertOk();

        $orden = $cot->fresh();
        $this->assertEquals(0, (float) $orden->descuento_condicionado);
        $this->assertEquals(100000, (float) $orden->valor_total);
    }

    public function test_el_descuento_por_efectivo_se_queda_si_paga_en_efectivo(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]],
            ['descuento_condicionado_monto' => 5000]);

        $this->convertir($v, $cot, ['anticipo_monto' => 50000, 'anticipo_metodo' => 'efectivo'])->assertOk();

        $this->assertEquals(95000, (float) $cot->fresh()->valor_total);
    }

    public function test_un_descuento_del_producto_no_sale_como_precio_cambiado(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 90000,
            'descuento_unitario' => 10000, 'es_personalizado' => false]]);

        $this->actingAs($v)->postJson("/api/cotizaciones/{$cot->id}/verificar")->assertOk()
            ->assertJsonPath('precios_cambiados', []);

        // Si el de lista sí cambió, se avisa con el de lista cotizado.
        DB::table('productos')->where('id', 5)->update(['precio_base' => 120000]);
        $this->actingAs($v)->postJson("/api/cotizaciones/{$cot->id}/verificar")->assertOk()
            ->assertJsonPath('precios_cambiados.0.precio_cotizado', 100000)
            ->assertJsonPath('precios_cambiados.0.diferencia', 20000);
    }

    public function test_la_vigencia_cuenta_desde_hoy_en_colombia(): void
    {
        // 9 p. m. del 3 de diciembre en Bogotá = 2 a. m. del 4 en UTC.
        $this->travelTo(\Carbon\Carbon::parse('2026-12-04 02:00:00', 'UTC'));
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]],
            ['dias_vigencia' => 15]);

        $this->assertSame('2026-12-18', $cot->cotizacion_valida_hasta->toDateString());
    }

    // ── Pasar a orden desde Nueva orden (usuario, 2026-12-03) ────────────────
    // La cotización se carga en Nueva orden (para-continuar) y se crea por
    // POST /ordenes con cotizacion_id: la misma fila, sin duplicar.

    private function pedidoDeOrden(Orden $cot, array $extra = []): array
    {
        $item = $cot->items->first();
        return array_merge([
            'cotizacion_id'  => $cot->id,
            'cliente_id'     => 1, 'tienda_id' => 1, 'canal' => 'fisica',
            'anexo_foto_url' => 'https://ejemplo/anexo.png',
            'firma_url'      => 'https://ejemplo/firma.png',
            'anticipo_monto' => 0,
            'items' => [[
                'id' => $item->id, 'producto_id' => 5, 'cantidad' => 1,
                'precio_unitario' => 90000, 'descuento_unitario' => 10000, 'es_personalizado' => false,
            ]],
        ], $extra);
    }

    public function test_nueva_orden_carga_la_cotizacion_para_pasarla_a_orden(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 90000,
            'descuento_unitario' => 10000, 'es_personalizado' => false]]);

        $this->actingAs($v)->getJson("/api/ordenes/{$cot->id}/para-continuar")->assertOk()
            ->assertJsonPath('es_cotizacion', true)
            ->assertJsonPath('items.0.descuento_unitario', '10000.00');
    }

    public function test_crear_la_orden_desde_la_cotizacion_la_convierte_en_su_sitio(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 90000,
            'descuento_unitario' => 10000, 'es_personalizado' => false]]);
        $itemId = $cot->items->first()->id;

        $r = $this->actingAs($v)->postJson('/api/ordenes', $this->pedidoDeOrden($cot, [
            'anticipo_monto' => 50000, 'anticipo_pagos' => [
                ['monto' => 30000, 'metodo' => 'efectivo'], ['monto' => 20000, 'metodo' => 'transferencia'],
            ],
            'direccion_envio' => 'Cra 14 # 1-2',
        ]))->assertCreated();

        $this->assertSame($cot->id, $r->json('id'), 'la cotización se vuelve la orden: no se duplica');
        $this->assertSame(1, Orden::count());
        $orden = Orden::find($cot->id);
        $this->assertSame('pendiente_anticipo', $orden->estado);
        $this->assertSame('convertida', $orden->cotizacion_estado);
        $this->assertNotNull($orden->numero_orden);
        $this->assertSame('Cra 14 # 1-2', $orden->direccion_envio);
        $this->assertSame([$itemId], OrdenItem::where('orden_id', $cot->id)->pluck('id')->all(), 'el mismo producto, no otro');
        $this->assertEquals(10000, (float) OrdenItem::find($itemId)->descuento_unitario);
        $this->assertSame(2, (int) DB::table('pagos')->where('orden_id', $cot->id)->count(), 'anticipo en dos medios');
        $this->assertSame(1, (int) DB::table('inventario')->where('producto_id', 5)->value('cantidad_reservada'));

        // Ya es orden: no se convierte dos veces.
        $this->actingAs($v)->postJson('/api/ordenes', $this->pedidoDeOrden($cot))->assertStatus(422);
    }

    public function test_una_cotizacion_perdida_no_se_pasa_a_orden(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 90000, 'es_personalizado' => false]]);
        $cot->update(['cotizacion_estado' => 'perdida']);

        $this->actingAs($v)->postJson('/api/ordenes', $this->pedidoDeOrden($cot))->assertStatus(422);
        $this->actingAs($v)->getJson("/api/ordenes/{$cot->id}/para-continuar")->assertStatus(422);
    }

    public function test_otro_vendedor_no_convierte_la_cotizacion_ajena(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 90000, 'es_personalizado' => false]]);
        $otro = Usuario::create(['nombre' => 'Otro', 'email' => 'o@d.com', 'password' => 'x', 'rol' => 'vendedor',
            'tienda_default_id' => 1, 'firma_url' => 'https://ejemplo/f.png', 'created_at' => now()]);

        $this->actingAs($otro)->postJson('/api/ordenes', $this->pedidoDeOrden($cot))->assertStatus(403);
    }

    public function test_guardada_como_borrador_se_sigue_como_borrador(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 90000, 'es_personalizado' => false]]);

        // La venta a distancia esperando la firma: se guarda como borrador.
        $this->actingAs($v)->postJson('/api/ordenes', $this->pedidoDeOrden($cot, ['guardar_borrador' => true]))->assertCreated();
        $this->assertSame('borrador', Orden::find($cot->id)->estado);
        $this->assertSame(0, (int) DB::table('inventario')->where('producto_id', 5)->value('cantidad_reservada'));

        // Con el mismo cotizacion_id (la orden que se crea sola al firmar) se confirma.
        $this->actingAs($v)->postJson('/api/ordenes', $this->pedidoDeOrden($cot))->assertCreated();
        $this->assertSame('pendiente_anticipo', Orden::find($cot->id)->estado);
        $this->assertSame(1, Orden::count());
    }

    // ── Flete (costo de envío), usuario 2026-12-04 ───────────────────────────
    // Se cobra al cliente (suma al total), ningún descuento lo rebaja y no es
    // venta: no entra a la base de la bonificación ni a la meta.

    public function test_la_cotizacion_guarda_el_flete_encima_de_los_descuentos(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]],
            ['descuento_total' => 10000, 'descuento_condicionado_pct' => 10, 'costo_envio' => 30000]);

        $this->assertEquals(30000, (float) $cot->costo_envio);
        $this->assertEquals(9000, (float) $cot->descuento_condicionado, 'el 10 % es de los productos (90.000), no del flete');
        $this->assertEquals(111000, (float) $cot->valor_total, '100.000 − 10.000 − 9.000 + 30.000');
        $this->assertEquals(81000, $cot->valorSinEnvio());
    }

    public function test_el_flete_pasa_a_la_orden_y_no_cuenta_para_la_bonificacion(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 90000,
            'descuento_unitario' => 10000, 'es_personalizado' => false]], ['costo_envio' => 25000]);

        $this->actingAs($v)->postJson('/api/ordenes', $this->pedidoDeOrden($cot, ['costo_envio' => 25000]))->assertCreated();

        $orden = Orden::find($cot->id);
        $this->assertEquals(25000, (float) $orden->costo_envio);
        $this->assertEquals(115000, (float) $orden->valor_total, 'el cliente paga el flete');
        $this->assertEquals(115000, $orden->saldoPendiente());
        $this->assertEquals(90000, \App\Http\Controllers\ComisionController::valorComisionable($orden), 'la bonificación es sin el flete');

        $valores = DB::table('comisiones')->where('orden_id', $orden->id)->pluck('valor_orden')->map(fn ($x) => (float) $x)->all();
        foreach ($valores as $valor) {
            $this->assertEquals(90000, $valor, 'la meta y el pool tampoco cuentan el flete');
        }
    }

    public function test_el_borrador_conserva_el_flete_al_seguirlo(): void
    {
        $v = $this->vendedor();
        $r = $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'guardar_borrador' => true,
            'anticipo_monto' => 0, 'costo_envio' => 40000,
            'items' => [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]],
        ])->assertCreated();

        $this->actingAs($v)->getJson('/api/ordenes/' . $r->json('id') . '/para-continuar')->assertOk()
            ->assertJsonPath('costo_envio', '40000.00')
            ->assertJsonPath('valor_total', '140000.00');
    }

    public function test_editar_la_orden_cambia_el_flete_y_lo_deja_en_el_historial(): void
    {
        $v = $this->vendedor();
        $sup = Usuario::create(['nombre' => 'Sup', 'email' => 's@d.com', 'password' => 'x', 'rol' => 'supervisor',
            'tienda_default_id' => 1, 'created_at' => now()]);
        $r = $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'anticipo_monto' => 0,
            'firma_url' => 'https://ejemplo/firma.png', 'anexo_foto_url' => 'https://ejemplo/anexo.png',
            'descuento_total' => 20000, 'costo_envio' => 30000,
            'items' => [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]],
        ])->assertCreated();
        $id = $r->json('id');
        $this->assertEquals(110000, (float) Orden::find($id)->valor_total);

        // Una edición que no toca el flete lo deja quieto.
        $this->actingAs($sup)->patchJson("/api/ordenes/{$id}", ['notas' => 'Llamar antes'])->assertOk();
        $this->assertEquals(110000, (float) Orden::find($id)->valor_total);

        $this->actingAs($sup)->patchJson("/api/ordenes/{$id}", ['costo_envio' => 50000])->assertOk();
        $orden = Orden::find($id);
        $this->assertEquals(50000, (float) $orden->costo_envio);
        $this->assertEquals(130000, (float) $orden->valor_total);
        $this->assertTrue(DB::table('orden_ediciones')->where('orden_id', $id)->get()
            ->contains(fn ($e) => str_contains((string) $e->cambios, 'costo_envio')));
    }

    // ── Buscar en Cotizaciones (usuario, 2026-12-30) ────────────────────────

    public function test_buscar_una_cotizacion_la_encuentra_aunque_sea_vieja(): void
    {
        $v = $this->vendedor();
        $item = [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]];
        $vieja = $this->cotizar($v, $item, ['cliente_id' => null, 'contacto_nombre' => 'María Elena Gómez']);
        DB::table('ordenes')->where('id', $vieja->id)->update(['created_at' => now()->subYear()]);
        for ($i = 0; $i < 21; $i++) {
            DB::table('ordenes')->insert(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $v->id, 'estado' => 'cotizacion',
                'cotizacion_estado' => 'abierta', 'created_at' => now(), 'updated_at' => now()]);
        }

        // Entre las 20 más recientes no está; buscada por palabras salteadas, sí.
        $r = $this->actingAs($v)->getJson('/api/cotizaciones?cotizacion_estado=abierta,enviada')->assertOk();
        $this->assertNotContains($vieja->id, collect($r->json('data'))->pluck('id'));
        $this->assertSame(22, $r->json('activas'));
        $this->getJson('/api/cotizaciones?cotizacion_estado=abierta,enviada&search=gómez+maría')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $vieja->id);

        $this->assertContains('María Elena Gómez', array_column($this->getJson('/api/buscador/cotizaciones')->assertOk()->json(), 0));
    }

    public function test_la_pestana_convertidas_trae_las_que_ya_son_orden(): void
    {
        $v = $this->vendedor();
        $cot = $this->cotizar($v, [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]]);
        $this->convertir($v, $cot)->assertOk();

        $this->actingAs($v)->getJson('/api/cotizaciones?cotizacion_estado=convertida')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $cot->id);
        $this->getJson('/api/cotizaciones?cotizacion_estado=abierta,enviada')->assertOk()->assertJsonPath('total', 0)->assertJsonPath('activas', 0);

        // Las de otra persona no se ven ni se recomiendan.
        $otra = Usuario::create(['nombre' => 'Otra', 'email' => 'o@d.com', 'password' => 'x', 'rol' => 'vendedor', 'tienda_default_id' => 1, 'created_at' => now()]);
        $this->actingAs($otra)->getJson('/api/cotizaciones?cotizacion_estado=abierta,enviada,convertida,perdida')->assertOk()->assertJsonPath('total', 0);
        $this->assertNotContains('Cliente', array_column($this->getJson('/api/buscador/cotizaciones')->assertOk()->json(), 0));
    }
}
