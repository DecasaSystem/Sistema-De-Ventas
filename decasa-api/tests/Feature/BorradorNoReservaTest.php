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
 * Regla nueva: un borrador NO reserva stock. Es un boceto de venta, no una
 * venta. La reserva se hace toda junta cuando se confirma
 * (`completar-borrador`) — igual que una cotización solo toca inventario al
 * convertirse.
 *
 * Antes cada borrador apartaba su mercancía, y si se borraba o se abandonaba
 * la reserva quedaba huérfana: stock que figuraba comprometido sin ninguna
 * venta detrás.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class BorradorNoReservaTest extends TestCase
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
        Schema::create('clientes', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->timestamps(); });
        Schema::create('productos', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->string('categoria')->nullable(); });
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
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('vendedor_id')->nullable();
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

        DB::table('tiendas')->insert(['id' => 1, 'nombre' => 'Decasa Norte']);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Cliente', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('productos')->insert(['id' => 5, 'nombre' => 'Mesa', 'categoria' => 'comedores']);
        DB::table('inventario')->insert(['producto_id' => 5, 'tienda_id' => 1, 'cantidad_disponible' => 3, 'cantidad_reservada' => 0]);
    }

    private function vendedor(): Usuario
    {
        return Usuario::create([
            'nombre' => 'Vendedora', 'email' => 'v@d.com', 'password' => 'x', 'rol' => 'vendedor',
            'tienda_default_id' => 1, 'firma_url' => 'https://ejemplo/firma-v.png', 'created_at' => now(),
        ]);
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'cliente_id'     => 1,
            'tienda_id'      => 1,
            'canal'          => 'fisica',
            'anexo_foto_url' => 'https://ejemplo/anexo.png',
            'declaracion_foto_url' => 'https://ejemplo/declaracion.png',
            'anticipo_monto' => 0,
            'firma_url'      => 'https://ejemplo/firma.png',
            'items'          => [[
                'producto_id'     => 5,
                'cantidad'        => 1,
                'precio_unitario' => 100000,
                'es_personalizado' => false,
            ]],
        ], $extra);
    }

    private function reservado(): int
    {
        return (int) DB::table('inventario')->where('producto_id', 5)->where('tienda_id', 1)->value('cantidad_reservada');
    }

    public function test_un_borrador_no_reserva_stock(): void
    {
        $v = $this->vendedor();

        $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['guardar_borrador' => true]))
            ->assertCreated();

        $this->assertSame('borrador', Orden::first()->estado);
        $this->assertSame(0, $this->reservado(), 'un borrador NO debe reservar');
    }

    public function test_una_venta_normal_si_reserva(): void
    {
        $v = $this->vendedor();

        $this->actingAs($v)->postJson('/api/ordenes', $this->payload())->assertCreated();

        $this->assertSame(1, $this->reservado(), 'una venta normal sí reserva');
    }

    public function test_al_confirmar_el_borrador_se_reserva(): void
    {
        $v = $this->vendedor();

        $r = $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['guardar_borrador' => true]))->assertCreated();
        $ordenId = $r->json('id');
        $this->assertSame(0, $this->reservado());

        $this->actingAs($v)->postJson("/api/ordenes/{$ordenId}/completar-borrador", [
            'firma_url'          => 'https://ejemplo/firma-cliente.png',
            'anticipo_monto'     => 0,
            'factura_foto_url'   => 'https://ejemplo/factura.png',
            'anexo_foto_url'     => 'https://ejemplo/anexo.png',
            'declaracion_foto_url' => 'https://ejemplo/declaracion.png',
            'departamento_envio' => 'Risaralda',
            'ciudad_envio'       => 'Pereira',
            'direccion_envio'    => 'Calle 1 # 2-3',
        ])->assertOk();

        $this->assertSame('pendiente_anticipo', Orden::first()->estado);
        $this->assertSame(1, $this->reservado(), 'al confirmar el borrador SÍ se reserva');
    }

    // ── Anexo de garantías: obligatorio en la venta, opcional en restauración ─
    // Dueño, 2026-10-16: la garantía es de lo que se vende. En una venta
    // presencial se pide (firmado en el sistema o la foto del papel); en una
    // restauración (el mueble es del cliente) no.

    private function completarSinAnexo(Usuario $v, int $ordenId)
    {
        return $this->actingAs($v)->postJson("/api/ordenes/{$ordenId}/completar-borrador", [
            'firma_url'          => 'https://ejemplo/firma-cliente.png',
            'anticipo_monto'     => 0,
            'factura_foto_url'   => 'https://ejemplo/factura.png',
            'departamento_envio' => 'Risaralda',
            'ciudad_envio'       => 'Pereira',
            'direccion_envio'    => 'Calle 1 # 2-3',
        ]);
    }

    public function test_una_restauracion_presencial_se_completa_sin_anexo(): void
    {
        $v = $this->vendedor();

        $r = $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'guardar_borrador' => true,
            'tipo'  => 'restauracion',
            'items' => [[
                'nombre_custom'    => 'Sofá del cliente',
                'cantidad'         => 1,
                'precio_unitario'  => 80000,
                'es_personalizado' => true,
                'es_restauracion'  => true,
                'specs_personalizacion' => ['descripcion_trabajo' => 'Cambiar la tela y arreglar un brazo'],
            ]],
        ]))->assertCreated();

        $this->completarSinAnexo($v, $r->json('id'))->assertOk();
        $this->assertSame('pendiente_anticipo', Orden::first()->estado);
    }

    public function test_una_venta_presencial_sigue_pidiendo_el_anexo(): void
    {
        $v = $this->vendedor();

        $r = $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['guardar_borrador' => true]))->assertCreated();

        $this->completarSinAnexo($v, $r->json('id'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('anexo_foto_url');
    }

    public function test_crear_una_venta_presencial_sin_anexo_no_se_deja(): void
    {
        $v = $this->vendedor();

        $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['anexo_foto_url' => null]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('anexo_foto_url');

        $this->assertSame(0, Orden::count());
    }

    public function test_crear_una_restauracion_presencial_sin_anexo_si_se_deja(): void
    {
        $v = $this->vendedor();

        $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'anexo_foto_url' => null,
            'tipo'  => 'restauracion',
            'items' => [[
                'nombre_custom'    => 'Sofá del cliente',
                'cantidad'         => 1,
                'precio_unitario'  => 80000,
                'es_personalizado' => true,
                'es_restauracion'  => true,
                'specs_personalizacion' => ['descripcion_trabajo' => 'Cambiar la tela y arreglar un brazo'],
            ]],
        ]))->assertCreated();
    }

    public function test_guardar_el_borrador_sin_anexo_si_se_deja(): void
    {
        $v = $this->vendedor();

        // El borrador todavía no es venta: el anexo se pide al confirmarlo.
        $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['anexo_foto_url' => null, 'guardar_borrador' => true]))
            ->assertCreated();
    }

    // ── Seguir el borrador en la pantalla de Nueva orden ─────────────────────

    private function borradorCon2Items(Usuario $v): array
    {
        DB::table('productos')->insert(['id' => 6, 'nombre' => 'Silla', 'categoria' => 'sillas']);
        DB::table('inventario')->insert(['producto_id' => 6, 'tienda_id' => 1, 'cantidad_disponible' => 5, 'cantidad_reservada' => 0]);

        $r = $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'guardar_borrador' => true,
            'items' => [
                ['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false],
                ['producto_id' => 6, 'cantidad' => 2, 'precio_unitario' => 50000,  'es_personalizado' => false],
            ],
        ]))->assertCreated();

        $orden = Orden::with('items')->find($r->json('id'));
        return [$orden->id, $orden->items->firstWhere('producto_id', 5)->id, $orden->items->firstWhere('producto_id', 6)->id];
    }

    public function test_seguir_el_borrador_lo_confirma_a_el_mismo_con_los_cambios(): void
    {
        $v = $this->vendedor();
        [$ordenId, $mesaId] = $this->borradorCon2Items($v);

        // Se queda la mesa (ahora 2), se quita la silla y se agrega un personalizado.
        $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'borrador_id' => $ordenId,
            'items' => [
                ['id' => $mesaId, 'producto_id' => 5, 'cantidad' => 2, 'precio_unitario' => 90000, 'es_personalizado' => false],
                ['nombre_custom' => 'Banco', 'cantidad' => 1, 'precio_unitario' => 30000, 'es_personalizado' => true,
                 'specs_personalizacion' => ['medidas' => '1m']],
            ],
        ]))->assertCreated()->assertJsonPath('id', $ordenId);

        $this->assertSame(1, Orden::count(), 'no se crea otra orden');
        $orden = Orden::with('items')->find($ordenId);
        $this->assertSame('pendiente_anticipo', $orden->estado);
        $this->assertNotNull($orden->numero_orden, 'al confirmarse gasta el consecutivo');
        $this->assertEquals(210000, (float) $orden->valor_total);

        $this->assertCount(2, $orden->items);
        $mesa = $orden->items->firstWhere('producto_id', 5);
        $this->assertSame($mesaId, $mesa->id, 'el ítem que ya estaba se actualiza en su sitio');
        $this->assertSame(2, (int) $mesa->cantidad);
        $this->assertNull($orden->items->firstWhere('producto_id', 6), 'la silla que se quitó se va');

        $this->assertSame(2, $this->reservado(), 'se aparta lo que quedó, al confirmar');
        $this->assertSame(0, (int) DB::table('inventario')->where('producto_id', 6)->value('cantidad_reservada'));
        $this->assertSame(1, DB::table('produccion')->count(), 'el personalizado va al taller');
    }

    public function test_guardarlo_otra_vez_como_borrador_no_crea_otro_ni_reserva(): void
    {
        $v = $this->vendedor();
        [$ordenId, $mesaId] = $this->borradorCon2Items($v);

        $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'borrador_id' => $ordenId, 'guardar_borrador' => true,
            'items' => [['id' => $mesaId, 'producto_id' => 5, 'cantidad' => 3, 'precio_unitario' => 100000, 'es_personalizado' => false]],
        ]))->assertCreated()->assertJsonPath('id', $ordenId);

        $this->assertSame(1, Orden::count());
        $this->assertSame('borrador', Orden::find($ordenId)->estado);
        $this->assertNull(Orden::find($ordenId)->numero_orden);
        $this->assertSame(0, $this->reservado());
        $this->assertSame(1, OrdenItem::where('orden_id', $ordenId)->count());
    }

    /**
     * El anticipo puesto se guarda con el borrador (sin registrar ningún pago)
     * y vuelve al seguirlo. Antes volvía a $0 y en efectivo (2026-11-23).
     */
    public function test_el_borrador_guarda_el_anticipo_que_se_puso_sin_cobrarlo(): void
    {
        (require base_path('database/migrations/2026_11_23_000001_anticipo_en_borradores.php'))->up();
        $v = $this->vendedor();
        [$ordenId] = $this->borradorCon2Items($v);

        $plan = ['monto' => 100000, 'metodo' => 'transferencia', 'referencia' => 'TX-9', 'partido' => true,
                 'monto1' => 60000, 'metodo2' => 'efectivo'];
        $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'borrador_id' => $ordenId, 'guardar_borrador' => true, 'anticipo_plan' => $plan,
        ]))->assertCreated();

        $this->assertSame(0, DB::table('pagos')->count(), 'un borrador no registra pagos');
        $this->actingAs($v)->getJson("/api/ordenes/{$ordenId}/para-continuar")->assertOk()
            ->assertJsonPath('anticipo_borrador.monto', 100000)
            ->assertJsonPath('anticipo_borrador.metodo', 'transferencia')
            ->assertJsonPath('anticipo_borrador.partido', true)
            ->assertJsonPath('anticipo_borrador.monto1', 60000);

        // Al confirmarla ya no es un borrador: lo guardado se quita.
        $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['borrador_id' => $ordenId]))->assertCreated();
        $this->assertNull(Orden::find($ordenId)->anticipo_borrador);
    }

    public function test_un_borrador_ya_confirmado_no_se_confirma_dos_veces(): void
    {
        $v = $this->vendedor();
        [$ordenId, $mesaId] = $this->borradorCon2Items($v);
        $item = fn () => [['id' => $mesaId, 'producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]];

        $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['borrador_id' => $ordenId, 'items' => $item()]))->assertCreated();
        $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['borrador_id' => $ordenId, 'items' => $item()]))
            ->assertStatus(422)->assertJsonPath('orden_id', $ordenId);

        $this->assertSame(1, $this->reservado(), 'no se aparta dos veces');
    }

    public function test_no_se_cuelan_items_de_otra_orden(): void
    {
        $v = $this->vendedor();
        [$ordenId] = $this->borradorCon2Items($v);
        $otra = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'estado' => 'pendiente_anticipo', 'valor_total' => 1]);
        $ajeno = OrdenItem::create(['orden_id' => $otra->id, 'producto_id' => 5, 'cantidad' => 1, 'es_personalizado' => false]);

        $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'borrador_id' => $ordenId,
            'items' => [['id' => $ajeno->id, 'producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 1, 'es_personalizado' => false]],
        ]))->assertStatus(422);

        $this->assertSame($otra->id, (int) $ajeno->fresh()->orden_id);
    }

    public function test_al_confirmar_se_revisa_que_todavia_haya_stock(): void
    {
        $v = $this->vendedor();
        [$ordenId, $mesaId] = $this->borradorCon2Items($v);
        // Mientras el borrador esperaba, se vendieron las 3 mesas.
        DB::table('inventario')->where('producto_id', 5)->update(['cantidad_reservada' => 3]);

        $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'borrador_id' => $ordenId,
            'items' => [['id' => $mesaId, 'producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]],
        ]))->assertStatus(422);

        $this->assertSame('borrador', Orden::find($ordenId)->estado, 'sigue siendo borrador');
    }

    public function test_para_continuar_trae_el_stock_libre_de_hoy(): void
    {
        $v = $this->vendedor();
        [$ordenId] = $this->borradorCon2Items($v);

        $r = $this->actingAs($v)->getJson("/api/ordenes/{$ordenId}/para-continuar")->assertOk();
        $items = collect($r->json('items'))->keyBy('producto_id');
        $this->assertSame(3, $items[5]['stock_libre']);
        $this->assertSame(5, $items[6]['stock_libre']);
        $this->assertFalse($r->json('consulta_pendiente'));
    }

    public function test_borrar_un_borrador_no_toca_el_stock(): void
    {
        $v = $this->vendedor();

        $r = $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['guardar_borrador' => true]))->assertCreated();
        $ordenId = $r->json('id');

        $this->actingAs($v)->deleteJson("/api/ordenes/{$ordenId}")->assertOk();

        $this->assertSame(0, $this->reservado());
        $this->assertSame(0, DB::table('inventario_movimientos')->where('tipo', 'liberacion')->count());
    }

    public function test_la_migracion_suelta_lo_que_los_borradores_viejos_tenian_apartado(): void
    {
        // Simula el estado ANTES del cambio: un borrador con su reserva puesta.
        $orden = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'estado' => 'borrador', 'valor_total' => 100000]);
        OrdenItem::create(['orden_id' => $orden->id, 'producto_id' => 5, 'cantidad' => 2, 'es_personalizado' => false, 'producto_unico' => false, 'es_restauracion' => false]);
        DB::table('inventario')->where('producto_id', 5)->where('tienda_id', 1)->update(['cantidad_reservada' => 2]);

        // Y una orden normal que NO se debe tocar.
        $normal = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'estado' => 'pendiente_anticipo', 'valor_total' => 100000]);
        OrdenItem::create(['orden_id' => $normal->id, 'producto_id' => 5, 'cantidad' => 1, 'es_personalizado' => false, 'producto_unico' => false, 'es_restauracion' => false]);
        DB::table('inventario')->where('producto_id', 5)->where('tienda_id', 1)->increment('cantidad_reservada', 1); // total 3

        (require base_path('database/migrations/2026_09_20_000002_borradores_no_reservan_stock.php'))->up();

        // Bajó 2 (lo del borrador), quedó 1 (lo de la orden normal).
        $this->assertSame(1, $this->reservado());
        $this->assertSame(1, DB::table('inventario_movimientos')->where('tipo', 'liberacion')
            ->where('motivo', 'like', 'Borrador%')->count());
    }

    // ── Descuento propio de cada producto (usuario, 2026-12-03) ──────────────
    // El precio ya llegaba rebajado y el descuento no quedaba en ningún lado:
    // el detalle y el PDF no lo decían y al seguir el borrador desaparecía.

    public function test_el_borrador_guarda_el_descuento_de_cada_producto(): void
    {
        $v = $this->vendedor();
        $r = $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'guardar_borrador' => true,
            'items' => [[
                'producto_id' => 5, 'cantidad' => 2, 'precio_unitario' => 90000,
                'descuento_unitario' => 10000, 'descuento_pct' => 10, 'es_personalizado' => false,
            ]],
        ]))->assertCreated();
        $ordenId = $r->json('id');

        // No cambia lo que se cobra: el precio ya viene rebajado.
        $this->assertEquals(180000, (float) Orden::find($ordenId)->valor_total);

        $this->actingAs($v)->getJson("/api/ordenes/{$ordenId}/para-continuar")->assertOk()
            ->assertJsonPath('items.0.precio_unitario', '90000.00')
            ->assertJsonPath('items.0.descuento_unitario', '10000.00')
            ->assertJsonPath('items.0.descuento_pct', '10.00');
    }

    public function test_al_seguir_el_borrador_sin_descuento_se_suelta(): void
    {
        $v = $this->vendedor();
        [$ordenId, $mesaId] = $this->borradorCon2Items($v);
        $conDesc = ['id' => $mesaId, 'producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 95000,
                    'descuento_unitario' => 5000, 'es_personalizado' => false];
        $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'borrador_id' => $ordenId, 'guardar_borrador' => true, 'items' => [$conDesc],
        ]))->assertCreated();
        $this->assertEquals(5000, (float) OrdenItem::find($mesaId)->descuento_unitario);
        $this->assertNull(OrdenItem::find($mesaId)->descuento_pct);

        $sinDesc = ['id' => $mesaId, 'producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false];
        $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['borrador_id' => $ordenId, 'items' => [$sinDesc]]))
            ->assertCreated();
        $this->assertEquals(0, (float) OrdenItem::find($mesaId)->descuento_unitario);
    }

    public function test_un_obsequio_no_lleva_descuento(): void
    {
        $v = $this->vendedor();
        $r = $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'guardar_borrador' => true,
            'items' => [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 0, 'es_regalo' => true,
                         'descuento_unitario' => 100000, 'es_personalizado' => false]],
        ]))->assertCreated();
        $this->assertEquals(0, (float) Orden::find($r->json('id'))->items()->first()->descuento_unitario);
    }

    public function test_el_pdf_de_la_orden_muestra_el_descuento_del_producto(): void
    {
        $v = $this->vendedor();
        $orden = Orden::create(['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $v->id,
            'estado' => 'pendiente_anticipo', 'valor_total' => 180000]);
        $item = OrdenItem::create(['orden_id' => $orden->id, 'producto_id' => 5, 'cantidad' => 2,
            'precio_unitario' => 90000, 'descuento_unitario' => 10000, 'descuento_pct' => 10, 'es_personalizado' => false]);
        $orden->load(['items.producto', 'items.tiendaOrigen', 'cliente', 'tienda', 'vendedor', 'pagos']);
        $orden->total_pagado = 0; $orden->saldo_pendiente = 180000; $orden->porcentaje_pagado = 0;

        $html = view('pdf.orden', [
            'orden' => $orden, 'firmaCliente' => null, 'firmaVendedor' => null, 'logoBase64' => null,
        ])->render();

        $this->assertStringContainsString('100.000', $html, 'el precio de antes del descuento');
        $this->assertStringContainsString('Desc. - $ 20.000 (10%)', $html);
        $this->assertStringContainsString('Descuentos por producto', $html);
    }

    // ── Usar el saldo a favor como anticipo (usuario, 2026-12-30) ───────────
    // "Este cliente tiene este saldo a favor, usar en esta orden, y que eso se
    // sume a lo del anticipo". El de otra persona lo usa un supervisor.

    /** Una orden cancelada con plata pagada: todo eso está a favor del cliente. */
    private function conSaldoAFavor(float $monto, int $clienteId = 1, int $numero = 900): Orden
    {
        if (! Schema::hasTable('orden_mensajes')) Schema::create('orden_mensajes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->text('mensaje'); $t->string('imagen_url')->nullable(); $t->json('mencionados')->nullable(); $t->timestamps();
        });
        if (! Schema::hasColumn('pagos', 'tienda_id')) Schema::table('pagos', fn (Blueprint $t) => $t->unsignedBigInteger('tienda_id')->nullable());
        foreach (['numero_anulado', 'contacto_nombre'] as $c) {
            if (! Schema::hasColumn('ordenes', $c)) Schema::table('ordenes', fn (Blueprint $t) => $t->string($c)->nullable());
        }
        $o = Orden::create(['cliente_id' => $clienteId, 'tienda_id' => 1, 'estado' => 'cancelado',
                            'valor_total' => 500000, 'numero_orden' => $numero, 'grupo_secuencia' => 'armenia']);
        $o->pagos()->create(['tipo' => 'anticipo', 'monto' => $monto, 'metodo' => 'transferencia']);

        return $o;
    }

    private function otroCliente(): void
    {
        DB::table('clientes')->insert(['id' => 2, 'nombre' => 'Esposa', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function supervisora(): Usuario
    {
        return Usuario::create(['nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x', 'rol' => 'supervisor', 'firma_url' => 'https://ejemplo/f.png',
                                'tienda_default_id' => 1, 'created_at' => now()]);
    }

    public function test_el_saldo_a_favor_del_cliente_se_suma_al_anticipo_al_crear_la_orden(): void
    {
        $vieja = $this->conSaldoAFavor(70000);
        $v = $this->vendedor();

        $this->actingAs($v)->getJson('/api/saldos-a-favor/para-usar?cliente_id=1')->assertOk()
            ->assertJsonPath('de_otros', false)
            ->assertJsonPath('ordenes.0.orden_id', $vieja->id)
            ->assertJsonPath('ordenes.0.a_favor', 70000);

        $r = $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'anticipo_monto'  => 20000, 'anticipo_metodo' => 'efectivo',
            'saldos_a_favor'  => [['orden_id' => $vieja->id, 'monto' => 60000]],
        ]))->assertCreated();

        $nueva = Orden::findOrFail($r->json('id'));
        $this->assertEquals(80000, $nueva->totalPagado());
        $this->assertEquals(20000, $nueva->saldoPendiente());
        $this->assertEquals(10000, $vieja->fresh()->saldoAFavor());

        // A la caja solo entra lo que pagó hoy.
        $this->assertEquals(20000, (float) \App\Models\Pago::entraACaja()->where('orden_id', $nueva->id)->sum('monto'));

        // El número se pone después de guardar los pagos: igual queda el de verdad.
        $sale = \App\Models\Pago::where('orden_id', $vieja->id)->where('tipo', 'traslado_saldo')->first();
        $this->assertNotNull($nueva->numero_orden);
        $this->assertSame('A ' . $nueva->referencia, $sale->referencia);
        $this->assertStringContainsString($nueva->referencia, (string) DB::table('orden_mensajes')->where('orden_id', $vieja->id)->value('mensaje'));
        $this->assertSame(1, DB::table('orden_mensajes')->where('orden_id', $nueva->id)->count());
    }

    public function test_no_se_usa_mas_saldo_del_que_hay_ni_se_pasa_del_total(): void
    {
        $vieja = $this->conSaldoAFavor(70000);
        $v = $this->vendedor();

        // Más de lo que tiene a favor: no se crea nada.
        $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'saldos_a_favor' => [['orden_id' => $vieja->id, 'monto' => 80000]],
        ]))->assertStatus(422);
        // Con lo que paga hoy se pasaría de los $100.000 que vale.
        $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'anticipo_monto' => 50000, 'anticipo_metodo' => 'efectivo',
            'saldos_a_favor' => [['orden_id' => $vieja->id, 'monto' => 70000]],
        ]))->assertStatus(422);

        $this->assertSame(1, Orden::count());
        $this->assertSame(0, $this->reservado());
        $this->assertEquals(70000, $vieja->fresh()->saldoAFavor());
    }

    public function test_el_saldo_de_otra_persona_lo_usa_un_supervisor(): void
    {
        $this->otroCliente();
        $deLaEsposa = $this->conSaldoAFavor(70000, 2);
        $con = ['saldos_a_favor' => [['orden_id' => $deLaEsposa->id, 'monto' => 70000]]];

        $v = $this->vendedor();
        $this->actingAs($v)->getJson('/api/saldos-a-favor/para-usar?cliente_id=1')->assertOk()->assertJsonCount(0, 'ordenes');
        $this->actingAs($v)->getJson('/api/saldos-a-favor/para-usar?q=esposa')->assertStatus(403);
        $this->actingAs($v)->postJson('/api/ordenes', $this->payload($con))->assertStatus(403);
        $this->assertSame(1, Orden::count());

        $jefa = $this->supervisora();
        $this->actingAs($jefa)->getJson('/api/saldos-a-favor/para-usar?q=esposa')->assertOk()
            ->assertJsonPath('de_otros', true)->assertJsonPath('ordenes.0.cliente', 'Esposa');
        $r = $this->actingAs($jefa)->postJson('/api/ordenes', $this->payload($con));
        $r->assertCreated();
        $this->assertEquals(70000, Orden::find($r->json('id'))->totalPagado());
        $this->assertEquals(0, $deLaEsposa->fresh()->saldoAFavor());
    }

    public function test_un_borrador_guarda_el_saldo_escogido_pero_no_lo_mueve(): void
    {
        $vieja = $this->conSaldoAFavor(70000);
        $v = $this->vendedor();
        $saldos = [['orden_id' => $vieja->id, 'monto' => 60000, 'referencia' => $vieja->referencia, 'a_favor' => 70000]];

        $r = $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'guardar_borrador' => true,
            'anticipo_plan'    => ['monto' => 0, 'metodo' => 'efectivo', 'saldos' => $saldos],
            'saldos_a_favor'   => [['orden_id' => $vieja->id, 'monto' => 60000]],
        ]))->assertCreated();

        $this->assertEquals(70000, $vieja->fresh()->saldoAFavor());
        $this->actingAs($v)->getJson("/api/ordenes/{$r->json('id')}/para-continuar")->assertOk()
            ->assertJsonPath('anticipo_borrador.saldos.0.monto', 60000);
    }
}
