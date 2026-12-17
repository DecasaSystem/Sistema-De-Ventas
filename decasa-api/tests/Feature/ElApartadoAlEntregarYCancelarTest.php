<?php

namespace Tests\Feature;

use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\Usuario;
use App\Services\EntregaService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * El ciclo de vida del "Apartado", de punta a punta.
 *
 * La regla, en una línea: **En tienda = Apartado + Disponible**, siempre.
 *
 *   - Al vender      -> sube Apartado. "En tienda" no se mueve: la unidad
 *                       sigue ahí, solo que ya tiene dueño.
 *   - Al ENTREGAR    -> bajan los DOS. Ya no está apartada porque ya no está:
 *                       se vendió y salió de la tienda.
 *   - Al cancelar    -> baja Apartado y "En tienda" se queda: la unidad nunca
 *                       salió, vuelve a estar libre para vender.
 *   - Al revertir    -> suben los dos: la unidad volvió y sigue siendo de esa
 *                       orden.
 *
 * Y lo que NO tiene apartado no se suelta nunca: un mueble único, un producto
 * suelto sin ficha y lo ya devuelto para cambiarlo. Restarles dejaba el
 * contador en negativo, y un Apartado negativo infla el Disponible — la
 * tienda cree tener para vender una unidad que no tiene.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class ElApartadoAlEntregarYCancelarTest extends TestCase
{
    private const TIENDA = 1, MESA = 5;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('acceso_entregas')->default(true);
            $t->string('firma_url')->nullable();
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('activa')->default(true);
        });
        Schema::create('clientes', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->timestamps(); });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('activo')->default(true);
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('cliente_id')->nullable(); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->unsignedBigInteger('vendedor_id')->nullable(); $t->unsignedBigInteger('covendedor_id')->nullable();
            $t->string('canal')->nullable();
            $t->string('estado')->default('pendiente_anticipo'); $t->decimal('valor_total', 12, 2)->default(0);
            $t->string('serie')->nullable(); $t->unsignedInteger('serie_numero')->nullable();
            $t->unsignedInteger('numero_orden')->nullable(); $t->unsignedInteger('cotizacion_numero')->nullable();
            $t->timestamp('listo_entrega_at')->nullable();
            $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('producto_id')->nullable();
            $t->unsignedBigInteger('variante_id')->nullable(); $t->unsignedBigInteger('combo_config_id')->nullable();
            $t->unsignedBigInteger('tienda_origen_id')->nullable();
            $t->integer('cantidad')->default(1); $t->integer('cantidad_entregada')->default(0);
            $t->decimal('precio_unitario', 12, 2)->default(0);
            $t->boolean('es_personalizado')->default(false); $t->boolean('producto_unico')->default(false);
            $t->boolean('es_restauracion')->default(false); $t->boolean('fabricar_pedido')->default(false);
            $t->date('devuelto_en')->nullable();
            $t->timestamps();
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            $t->integer('stock_minimo')->default(0);
        });
        // El reparto por tela/medida: al bajar el stock base hay que cuadrarlo.
        Schema::create('producto_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id');
            $t->string('marca')->nullable(); $t->string('marca_tela')->nullable();
            $t->string('nombre_color')->nullable(); $t->string('medida')->nullable();
        });
        Schema::create('inventario_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('variante_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
        });
        Schema::create('producto_variante_configs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tipo_variante_id')->nullable();
            $t->unsignedBigInteger('opcion_id')->nullable(); $t->decimal('precio_adicional', 12, 2)->nullable();
        });
        Schema::create('inventario_variante_configs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('config_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
        });
        Schema::create('inventario_variante_combinaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('variante_id'); $t->unsignedBigInteger('config_id');
            $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
        });
        Schema::create('inventario_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->unsignedBigInteger('variante_id')->nullable();
            $t->string('tipo'); $t->integer('cantidad'); $t->string('motivo')->nullable();
            $t->unsignedBigInteger('usuario_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('despachos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('conductor_id')->nullable(); $t->string('estado')->default('borrador');
            $t->string('nombre_ruta')->nullable(); $t->date('fecha_despacho')->nullable();
            $t->string('tipo')->nullable(); $t->unsignedBigInteger('entregado_por_id')->nullable();
            $t->unsignedBigInteger('supervisor_id')->nullable();
            $t->boolean('es_directa')->default(false); $t->timestamps();
        });
        Schema::create('despacho_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('despacho_id'); $t->unsignedBigInteger('orden_id');
            $t->string('estado')->default('pendiente'); $t->integer('posicion')->default(1);
            $t->string('firma_omitida_motivo')->nullable(); $t->timestamp('entregado_at')->nullable();
            $t->unsignedBigInteger('entregado_por')->nullable(); $t->timestamps();
        });
        Schema::create('entrega_lineas', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('despacho_item_id'); $t->unsignedBigInteger('orden_item_id');
            $t->integer('cantidad')->default(1); $t->string('resultado')->default('entregado');
            $t->timestamps();
        });
        Schema::create('devoluciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id')->nullable(); $t->unsignedBigInteger('orden_item_id')->nullable();
            $t->unsignedBigInteger('despacho_item_id')->nullable(); $t->integer('cantidad')->default(1);
            $t->string('estado')->nullable(); $t->timestamps();
        });
        Schema::create('produccion', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_item_id'); $t->string('estado')->default('pendiente');
            $t->date('fecha_inicio')->nullable(); $t->date('fecha_compromiso')->nullable();
            $t->date('fecha_real')->nullable(); $t->timestamps();
        });
        Schema::create('consultas_costo', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id')->nullable(); $t->string('estado')->nullable();
            $t->timestamps();
        });
        Schema::create('comisiones', function (Blueprint $t) { $t->string('clave_unica')->nullable()->unique(); $t->unsignedInteger('complemento')->default(0); $t->unique(['orden_id', 'vendedor_id', 'complemento']); $t->string('forma_pago_pagada')->nullable();
            $t->id(); $t->unsignedBigInteger('orden_id')->nullable(); $t->unsignedBigInteger('vendedor_id');
            $t->unsignedBigInteger('tienda_id')->nullable(); $t->string('origen')->default('venta');
            $t->char('mes_venta', 7); $t->decimal('valor_orden', 15, 2)->default(0);
            $t->date('fecha_venta')->nullable(); $t->date('fecha_disponible')->nullable();
            $t->string('estado')->default('pendiente'); $t->decimal('monto_comision', 15, 2)->nullable();
            $t->timestamp('fecha_pago')->nullable(); $t->unsignedBigInteger('pagada_por')->nullable();
            $t->boolean('notificado_lista')->default(false); $t->timestamps();
        });
        Schema::create('pagos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->decimal('monto', 15, 2)->default(0); $t->string('metodo')->nullable();
            $t->string('tipo')->nullable(); $t->timestamps();
        });
        Schema::create('produccion_pasos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('produccion_id'); $t->string('estado')->default('pendiente');
            $t->string('nombre')->nullable(); $t->timestamps();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo')->nullable();
            $t->string('titulo')->nullable(); $t->text('mensaje')->nullable();
            $t->boolean('urgente')->default(false); $t->json('datos')->nullable();
            $t->timestamp('leida_at')->nullable(); $t->timestamps();
        });

        DB::table('tiendas')->insert(['id' => self::TIENDA, 'nombre' => 'Decasa Norte']);
        DB::table('productos')->insert(['id' => self::MESA, 'nombre' => 'Mesa']);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Cliente', 'created_at' => now(), 'updated_at' => now()]);

        // Tres mesas en tienda, una ya apartada por la orden que se arma abajo.
        DB::table('inventario')->insert([
            'producto_id' => self::MESA, 'tienda_id' => self::TIENDA,
            'cantidad_disponible' => 3, 'cantidad_reservada' => 1,
        ]);
    }

    private function usuario(array $extra = []): Usuario
    {
        return Usuario::create(array_merge([
            'nombre' => 'Sup', 'email' => 'sup' . rand() . '@d.com', 'password' => 'x',
            'rol' => 'supervisor', 'firma_url' => 'f.png',
            'tienda_default_id' => self::TIENDA, 'created_at' => now(),
        ], $extra));
    }

    private function orden(array $extra = [], array $itemExtra = []): Orden
    {
        $orden = Orden::create(array_merge([
            'cliente_id' => 1, 'tienda_id' => self::TIENDA, 'vendedor_id' => 1,
            'estado' => 'pendiente_anticipo', 'valor_total' => 100000, 'canal' => 'fisica',
        ], $extra));

        OrdenItem::create(array_merge([
            'orden_id' => $orden->id, 'producto_id' => self::MESA, 'cantidad' => 1,
            'precio_unitario' => 100000, 'es_personalizado' => false, 'producto_unico' => false,
        ], $itemExtra));

        return $orden->fresh();
    }

    /** [en_tienda, apartado, disponible] — como se lee en la tarjeta. */
    private function tarjeta(): array
    {
        $i = DB::table('inventario')->where('producto_id', self::MESA)->where('tienda_id', self::TIENDA)->first();
        return [(int) $i->cantidad_disponible, (int) $i->cantidad_reservada,
                (int) $i->cantidad_disponible - (int) $i->cantidad_reservada];
    }

    // ── Entregar ─────────────────────────────────────────────────────────────

    public function test_al_entregar_bajan_los_dos_apartado_y_en_tienda(): void
    {
        $orden = $this->orden();
        $this->assertSame([3, 1, 2], $this->tarjeta(), 'antes: 3 en tienda, 1 apartada, 2 libres');

        EntregaService::entregarEnMostrador(
            $orden, [$orden->items->first()->id => 1], $this->usuario(), 'se la llevó',
        );

        // La mesa se vendió y salió: ya no está apartada porque ya no está.
        $this->assertSame([2, 0, 2], $this->tarjeta(), 'después: 2 en tienda, 0 apartadas, 2 libres');
    }

    public function test_la_entrega_deja_su_movimiento_de_salida(): void
    {
        $orden = $this->orden();

        EntregaService::entregarEnMostrador(
            $orden, [$orden->items->first()->id => 1], $this->usuario(), 'se la llevó',
        );

        $mov = DB::table('inventario_movimientos')->where('tipo', 'salida')->first();
        $this->assertNotNull($mov, 'sin este movimiento la auditoría no sabe que ya descontó');
        $this->assertStringStartsWith("Entrega orden #{$orden->id}", $mov->motivo);
    }

    public function test_entregada_ya_no_aparece_como_apartada_en_la_lista(): void
    {
        $orden = $this->orden();
        EntregaService::entregarEnMostrador(
            $orden, [$orden->items->first()->id => 1], $this->usuario(), 'se la llevó',
        );

        $r = $this->actingAs($this->usuario())
            ->getJson('/api/inventario/' . self::MESA . '/reservas?tienda_id=' . self::TIENDA)->assertOk();

        $this->assertCount(0, $r->json('ordenes'));
        $this->assertSame(0, $r->json('reservado_actual'), 'el número y la lista dicen lo mismo');
    }

    public function test_revertir_la_entrega_devuelve_los_dos(): void
    {
        $orden = $this->orden();
        $quien = $this->usuario();

        $entrega = EntregaService::entregarEnMostrador($orden, [$orden->items->first()->id => 1], $quien, 'se la llevó');
        $this->assertSame([2, 0, 2], $this->tarjeta());

        EntregaService::revertir($entrega->fresh(), $quien, 'se marcó por error');

        $this->assertSame([3, 1, 2], $this->tarjeta(), 'vuelve a estar, y sigue siendo de esa orden');
    }

    // ── Cancelar ─────────────────────────────────────────────────────────────

    public function test_al_cancelar_se_suelta_el_apartado_y_la_unidad_se_queda(): void
    {
        $orden = $this->orden();

        $this->actingAs($this->usuario())
            ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])->assertOk();

        $this->assertSame([3, 0, 3], $this->tarjeta(), 'la mesa nunca salió: queda libre para vender');
    }

    /**
     * Un mueble único no aparta nada al venderse (no está en catálogo), así
     * que cancelarlo no puede soltar nada. Antes le restaba igual y el
     * contador se iba a negativo.
     */
    public function test_cancelar_un_mueble_unico_no_toca_el_apartado(): void
    {
        $orden = $this->orden(['estado' => 'pendiente_anticipo'], ['producto_unico' => true]);

        $this->actingAs($this->usuario())
            ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])->assertOk();

        $this->assertSame([3, 1, 2], $this->tarjeta(), 'el apartado de la otra orden sigue intacto');
    }

    /**
     * Lo devuelto para cambiarlo por otro producto ya soltó su apartado al
     * entregarse. Restarlo otra vez al cancelar se comía el apartado de la
     * orden de otro cliente.
     */
    public function test_cancelar_con_un_item_devuelto_no_lo_suelta_dos_veces(): void
    {
        $orden = $this->orden([], ['devuelto_en' => now()->toDateString()]);

        $this->actingAs($this->usuario())
            ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])->assertOk();

        $this->assertSame([3, 1, 2], $this->tarjeta());
    }

    /** Una cotización todavía no aparta nada: cancelarla no suelta nada. */
    public function test_cancelar_una_cotizacion_no_toca_el_apartado(): void
    {
        $orden = $this->orden(['estado' => 'cotizacion']);

        $this->actingAs($this->usuario())
            ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])->assertOk();

        $this->assertSame([3, 1, 2], $this->tarjeta());
    }

    /** Y un borrador tampoco, que ya estaba cubierto: se comprueba que siga así. */
    public function test_cancelar_un_borrador_no_toca_el_apartado(): void
    {
        $orden = $this->orden(['estado' => 'borrador']);

        $this->actingAs($this->usuario())
            ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])->assertOk();

        $this->assertSame([3, 1, 2], $this->tarjeta());
    }

    /** El apartado nunca puede quedar en negativo: eso infla el Disponible. */
    public function test_el_apartado_nunca_queda_en_negativo(): void
    {
        foreach ([['producto_unico' => true], ['devuelto_en' => now()->toDateString()]] as $extra) {
            $orden = $this->orden([], $extra);
            $this->actingAs($this->usuario())
                ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])->assertOk();
        }

        [, $apartado, $disponible] = $this->tarjeta();
        $this->assertGreaterThanOrEqual(0, $apartado);
        $this->assertSame(2, $disponible, 'y el Disponible sigue diciendo la verdad');
    }
    // ── Orden abierta con todo ya en la casa (caso #1231) ────────────────────

    public function test_se_cierra_como_entregada_si_ya_tiene_todo_sin_tocar_el_stock(): void
    {
        // Le quitaron lo que faltaba (o se cambió y no se agregó otro): la orden
        // quedó abierta con todo lo demás ya entregado. Antes decía "No queda
        // nada por entregar" y no se podía cerrar nunca.
        $orden = $this->orden([], ['cantidad_entregada' => 1]);
        $antes = $this->tarjeta();

        $this->actingAs($this->usuario())
            ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'entregado'])->assertOk();

        $this->assertSame('entregado', $orden->fresh()->estado);
        $this->assertSame($antes, $this->tarjeta(), 'ya había salido: no se descuenta otra vez');
    }

    // ── Cancelar con algo ya entregado ──────────────────────────────────────

    private function tablasDelRastro(): void
    {
        // El total se recalcula con lo que queda (Orden::recalcularTotal).
        Schema::table('ordenes', function (Blueprint $t) {
            $t->decimal('descuento_total', 12, 2)->default(0); $t->decimal('descuento_condicionado', 12, 2)->default(0);
        });
        Schema::create('orden_ediciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->json('cambios')->nullable(); $t->timestamps();
        });
        Schema::create('orden_mensajes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->text('mensaje'); $t->string('imagen_url')->nullable(); $t->json('mencionados')->nullable(); $t->timestamps();
        });
    }

    /**
     * 2 mesas apartadas, se entrega 1 y el cliente cancela lo demás. Antes se
     * cancelaba toda la orden y se soltaban las 2 (la entregada ya había
     * soltado su apartado): la tarjeta quedaba con apartadas −1, y la venta
     * de la mesa que el cliente sí tiene dejaba de contar (usuario,
     * 2026-11-17: "cancelar lo que falta").
     */
    public function test_cancelar_con_algo_entregado_cancela_solo_lo_que_falta(): void
    {
        $this->tablasDelRastro();
        DB::table('inventario')->update(['cantidad_disponible' => 3, 'cantidad_reservada' => 2]);
        $orden = $this->orden(['valor_total' => 200000], ['cantidad' => 2]);
        $quien = $this->usuario();
        DB::table('comisiones')->insert(['orden_id' => $orden->id, 'vendedor_id' => 1, 'tienda_id' => self::TIENDA,
            'mes_venta' => '2026-11', 'valor_orden' => 200000, 'estado' => 'pendiente']);

        EntregaService::entregarEnMostrador($orden, [$orden->items->first()->id => 1], $quien, 'se llevó una');
        $this->assertSame([2, 1, 1], $this->tarjeta());

        $this->actingAs($quien)->getJson("/api/ordenes/{$orden->id}/anulacion")->assertOk()
            ->assertJsonPath('lo_que_falta.sale.0.cantidad', 1)
            ->assertJsonPath('lo_que_falta.se_queda.0.cantidad', 1);

        $this->actingAs($quien)->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])
            ->assertOk()->assertJsonPath('cancelado_lo_que_faltaba', true);

        $o = $orden->fresh();
        $this->assertSame([2, 0, 2], $this->tarjeta(), 'solo se suelta la mesa que no salió');
        $this->assertSame('entregado', $o->estado, 'queda entregada con lo que el cliente tiene');
        $this->assertEquals(100000, (float) $o->valor_total);
        $this->assertSame(1, (int) $o->items->first()->cantidad);
        $this->assertEquals(100000, (float) DB::table('comisiones')->where('orden_id', $orden->id)->value('valor_orden'),
            'la comisión sigue con lo que sí se vendió');
    }

    /**
     * Se entregó una mesa y la otra está en la tienda: la orden queda "lista
     * para entregar". Antes había que devolverla a espera para poder
     * cancelarla; ahora se cancela lo que falta desde ahí (usuario, 2026-11-17).
     */
    public function test_una_orden_lista_para_entregar_se_cancela_lo_que_falta(): void
    {
        $this->tablasDelRastro();
        DB::table('inventario')->update(['cantidad_disponible' => 3, 'cantidad_reservada' => 2]);
        $orden = $this->orden(['valor_total' => 200000], ['cantidad' => 2]);
        $quien = $this->usuario();

        EntregaService::entregarEnMostrador($orden, [$orden->items->first()->id => 1], $quien, 'se llevó una');
        $orden->update(['estado' => 'listo_entrega']);

        $this->actingAs($quien)->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])
            ->assertOk()->assertJsonPath('cancelado_lo_que_faltaba', true);

        $this->assertSame('entregado', $orden->fresh()->estado);
        $this->assertSame([2, 0, 2], $this->tarjeta());
    }

    /** Lista y sin nada entregado: se cancela entera, sin pasar por la espera. */
    public function test_una_orden_lista_para_entregar_se_cancela_entera(): void
    {
        $orden = $this->orden(['estado' => 'listo_entrega']);

        $this->actingAs($this->usuario())
            ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])->assertOk();

        $this->assertSame('cancelado', $orden->fresh()->estado);
        $this->assertSame([3, 0, 3], $this->tarjeta());
    }

    /** Si ya va en una ruta, primero se saca de ahí en Despacho. */
    public function test_una_orden_lista_en_una_ruta_no_se_cancela(): void
    {
        $orden = $this->orden(['estado' => 'listo_entrega']);
        $despacho = DB::table('despachos')->insertGetId(['estado' => 'asignado', 'tipo' => 'ruta']);
        DB::table('despacho_items')->insert(['despacho_id' => $despacho, 'orden_id' => $orden->id, 'estado' => 'pendiente']);

        $this->actingAs($this->usuario())
            ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])->assertStatus(422);

        $this->assertSame('listo_entrega', $orden->fresh()->estado);
        $this->assertSame([3, 1, 2], $this->tarjeta());
    }

    public function test_una_orden_sin_productos_no_se_marca_entregada(): void
    {
        $orden = $this->orden([], ['devuelto_en' => '2026-09-23']);

        $this->actingAs($this->usuario())
            ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'entregado'])->assertStatus(422);
    }
}
