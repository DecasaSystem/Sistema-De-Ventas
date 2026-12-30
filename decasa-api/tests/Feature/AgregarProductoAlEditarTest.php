<?php

namespace Tests\Feature;

use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\Produccion;
use App\Models\SolicitudCambio;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * "Agregar producto" en Editar orden con todo lo que deja Nueva orden
 * (usuario, 2026-12-01: "es como si estuviera agregando un producto desde
 * cero"). Antes el servidor descartaba el mueble único, el juego, la ficha de
 * la declaración, la tela por definir y la promoción, y lo que se fabricaba
 * entraba al taller sin la fecha prometida.
 *
 * El esquema se monta a mano (como en DevolverAEsperaTest).
 */
class AgregarProductoAlEditarTest extends TestCase
{
    private const ESCRITORIO = 7;
    private const FABRICA    = 2;
    private const MESAS      = 8;   // mesas de noche, juego de 2


    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('ve_todas_ordenes')->default(true); $t->boolean('independiente')->default(false);
            $t->boolean('gestiona_produccion')->default(false); $t->boolean('acceso_produccion')->default(false);
            $t->boolean('facturacion')->default(false); $t->boolean('acceso_entregas')->default(false);
            $t->boolean('notif_asignar_fecha')->default(false);
            $t->string('firma_url')->nullable();
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('es_fabrica')->default(false);
            $t->boolean('comisiones_compartidas')->default(false);
        });
        Schema::create('clientes', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->timestamps(); });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('categoria')->nullable();
            $t->decimal('precio_base', 12, 2)->default(0); $t->boolean('activo')->default(true);
            $t->unsignedInteger('piezas_por_juego')->nullable(); $t->decimal('precio_pieza', 12, 2)->nullable();
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('cliente_id')->nullable(); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->unsignedBigInteger('vendedor_id')->nullable(); $t->string('canal')->nullable();
            $t->string('tipo')->default('venta'); $t->string('estado')->default('pendiente_anticipo');
            $t->timestamp('listo_entrega_at')->nullable(); $t->boolean('entrega_inmediata')->default(false);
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
            $t->string('grupo_secuencia')->nullable(); $t->string('numero_anulado', 30)->nullable();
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
            $t->boolean('retapizar')->default(false);
            $t->unsignedInteger('piezas_juego')->nullable(); $t->boolean('es_pieza_suelta')->default(false);
            $t->boolean('es_regalo')->default(false); $t->boolean('usa_stock_tienda')->default(false);
            $t->json('specs_personalizacion')->nullable(); $t->string('boceto_url')->nullable();
            $t->json('boceto_fotos')->nullable(); $t->date('fecha_entrega_prom')->nullable();
            $t->date('devuelto_en')->nullable(); $t->text('motivo_devolucion')->nullable();
            $t->timestamps();
        });
        Schema::create('produccion', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_item_id')->nullable(); $t->date('fecha_inicio')->nullable();
            $t->date('fecha_compromiso')->nullable(); $t->date('fecha_real')->nullable();
            $t->string('estado')->default('pendiente'); $t->text('motivo_retraso')->nullable();
            $t->unsignedBigInteger('despachado_por')->nullable();
        });
        Schema::create('produccion_pasos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('produccion_id'); $t->string('tipo_proceso');
            $t->string('linea')->default('normal'); $t->unsignedTinyInteger('orden')->default(1);
            $t->string('estado')->default('pendiente'); $t->timestamp('iniciado_at')->nullable();
            $t->timestamp('completado_at')->nullable(); $t->unsignedBigInteger('completado_por')->nullable();
            $t->decimal('horas', 8, 2)->nullable(); $t->unsignedTinyInteger('calidad')->nullable();
            $t->text('notas')->nullable(); $t->timestamps();
        });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('tipo_proceso_id');
            $t->string('linea')->default('ambas');
        });
        Schema::create('tipos_proceso', function (Blueprint $t) {
            $t->id(); $t->string('clave'); $t->string('nombre'); $t->boolean('activo')->default(true);
            $t->unsignedTinyInteger('orden')->default(1); $t->string('descripcion')->nullable();
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            $t->integer('stock_minimo')->default(1);
        });
        Schema::create('comisiones', function (Blueprint $t) { $t->string('clave_unica')->nullable()->unique(); $t->unsignedInteger('complemento')->default(0); $t->unique(['orden_id', 'vendedor_id', 'complemento']); $t->string('forma_pago_pagada')->nullable();
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('vendedor_id');
            $t->unsignedBigInteger('tienda_id')->nullable(); $t->string('origen')->default('venta'); $t->char('mes_venta', 7);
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
        Schema::create('consultas_costo', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id')->nullable(); $t->unsignedBigInteger('asignado_a_id')->nullable();
            $t->string('estado')->default('pendiente'); $t->timestamp('respondido_at')->nullable(); $t->timestamps();
        });
        Schema::create('orden_secuencias', function (Blueprint $t) {
            $t->string('grupo', 50)->primary(); $t->unsignedInteger('ultimo_numero')->default(0);
        });
        Schema::create('orden_ediciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->json('cambios')->nullable(); $t->timestamps();
        });
        Schema::create('pagos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('vendedor_id')->nullable();
            $t->unsignedBigInteger('tienda_id')->nullable();
            $t->string('tipo'); $t->decimal('monto', 15, 2); $t->string('metodo')->nullable();
            $t->string('referencia')->nullable(); $t->text('notas')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        $this->completarEsquemaDeEntregas();

        DB::table('tiendas')->insert([
            ['id' => 1,             'nombre' => 'Decasa Norte', 'es_fabrica' => false],
            ['id' => self::FABRICA, 'nombre' => 'Fábrica',      'es_fabrica' => true],
        ]);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Cliente', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('productos')->insert(['id' => self::ESCRITORIO, 'nombre' => 'ESCRITORIO OSLO', 'categoria' => 'escritorios', 'precio_base' => 900000]);
        // El escritorio está en la fábrica y la orden lo tiene apartado.
        DB::table('inventario')->insert(['producto_id' => self::ESCRITORIO, 'tienda_id' => self::FABRICA, 'cantidad_disponible' => 1, 'cantidad_reservada' => 1]);
        // Reservar algo de stock al editar anota la variante en el movimiento.
        if (! Schema::hasColumn('inventario_movimientos', 'variante_id')) {
            Schema::table('inventario_movimientos', fn (Blueprint $t) => $t->unsignedBigInteger('variante_id')->nullable());
        }
        // Mesas de noche que se venden de a 2: 4 piezas en la tienda.
        DB::table('productos')->insert(['id' => self::MESAS, 'nombre' => 'MESA DE NOCHE NILO', 'categoria' => 'mesas', 'precio_base' => 900000, 'piezas_por_juego' => 2]);
        DB::table('inventario')->insert(['producto_id' => self::MESAS, 'tienda_id' => 1, 'cantidad_disponible' => 4, 'cantidad_reservada' => 0]);
    }

    private function jefe(): Usuario
    {
        return Usuario::create(['nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now()]);
    }

    private function orden(): Orden
    {
        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => 99, 'canal' => 'fisica',
            'estado' => 'pendiente_anticipo', 'valor_total' => 900000, 'numero_orden' => 4300,
        ]);
        OrdenItem::create([
            'orden_id' => $orden->id, 'producto_id' => self::ESCRITORIO, 'tienda_origen_id' => self::FABRICA,
            'cantidad' => 1, 'precio_unitario' => 900000, 'es_personalizado' => false,
        ]);
        return $orden;
    }

    private function agregar(Orden $orden, array $nuevo)
    {
        return $this->actingAs($this->jefe())
            ->patchJson("/api/ordenes/{$orden->id}", ['items_nuevos' => [$nuevo]]);
    }

    public function test_el_mueble_unico_no_va_al_taller_ni_toca_inventario(): void
    {
        $orden = $this->orden();
        $this->agregar($orden, [
            'nombre_custom' => 'Consola de roble (única)', 'categoria_custom' => 'consolas',
            'producto_unico' => true, 'es_personalizado' => true,
            'cantidad' => 1, 'precio_unitario' => 700000,
        ])->assertOk();

        $item = OrdenItem::where('nombre_custom', 'Consola de roble (única)')->first();
        $this->assertTrue((bool) $item->producto_unico);
        $this->assertSame(0, Produccion::where('orden_item_id', $item->id)->count());
        $this->assertEquals(1600000, (float) $orden->fresh()->valor_total);
    }

    public function test_un_juego_se_guarda_en_piezas_y_aparta_las_piezas(): void
    {
        $orden = $this->orden();
        // 1 juego de $900.000 = 2 piezas de $450.000 (así lo manda la pantalla).
        $this->agregar($orden, [
            'producto_id' => self::MESAS, 'venta_juego' => 'juego',
            'cantidad' => 2, 'precio_unitario' => 450000,
        ])->assertOk();

        $item = OrdenItem::where('producto_id', self::MESAS)->first();
        $this->assertSame(2, (int) $item->piezas_juego);
        $this->assertFalse((bool) $item->es_pieza_suelta);
        $this->assertSame(2, (int) DB::table('inventario')->where('producto_id', self::MESAS)->where('tienda_id', 1)->value('cantidad_reservada'));
        $this->assertEquals(1800000, (float) $orden->fresh()->valor_total);
    }

    public function test_un_juego_incompleto_no_se_deja(): void
    {
        $orden = $this->orden();
        $this->agregar($orden, [
            'producto_id' => self::MESAS, 'venta_juego' => 'juego',
            'cantidad' => 3, 'precio_unitario' => 450000,
        ])->assertStatus(422);
        $this->assertSame(0, OrdenItem::where('producto_id', self::MESAS)->count());
    }

    public function test_lo_que_se_fabrica_entra_al_taller_con_la_fecha_prometida_y_la_ficha(): void
    {
        $orden = $this->orden();
        $this->agregar($orden, [
            'nombre_custom' => 'Biblioteca empotrada', 'categoria_custom' => 'bibliotecas',
            'es_personalizado' => true, 'cantidad' => 1, 'precio_unitario' => 2500000,
            'fecha_entrega_prom' => '2027-01-20',
            'ficha_especial' => ['tipo_mueble' => 'Biblioteca', 'madera' => 'Cedro', 'ancho' => '240 cm', 'alto' => '210 cm'],
        ])->assertOk();

        $item = OrdenItem::where('nombre_custom', 'Biblioteca empotrada')->first();
        $this->assertSame('2027-01-20', substr((string) $item->fecha_entrega_prom, 0, 10));
        $this->assertSame('Cedro', $item->ficha_especial['madera'] ?? null);
        $prod = Produccion::where('orden_item_id', $item->id)->first();
        $this->assertSame('2027-01-20', substr((string) $prod->fecha_compromiso, 0, 10));
    }

    // ── Quitar un producto suelta TODO lo que tenía apartado (2026-12-05) ──
    // Antes se soltaba solo el producto: la variante (tela) y la combinación
    // tela × medida quedaban apartadas para siempre en el inventario.

    /** Mesa con tela 5 y medida 9, 2 unidades apartadas en la tienda 1. */
    private function mesaConTelaYMedida(Orden $orden, int $entregadas = 0): OrdenItem
    {
        if (! Schema::hasColumn('orden_items', 'cantidad_entregada')) {
            Schema::table('orden_items', fn (Blueprint $t) => $t->integer('cantidad_entregada')->default(0));
        }
        foreach (['inventario_variantes', 'inventario_variante_combinaciones'] as $tabla) {
            if (! Schema::hasColumn($tabla, 'updated_at')) Schema::table($tabla, fn (Blueprint $t) => $t->timestamps());
        }
        DB::table('inventario')->where('producto_id', self::MESAS)->update(['cantidad_reservada' => 2 - $entregadas]);
        DB::table('inventario_variantes')->insert(['variante_id' => 5, 'tienda_id' => 1, 'cantidad_disponible' => 4, 'cantidad_reservada' => 2 - $entregadas]);
        DB::table('inventario_variante_combinaciones')->insert(['variante_id' => 5, 'config_id' => 9, 'tienda_id' => 1, 'cantidad_disponible' => 4, 'cantidad_reservada' => 2 - $entregadas]);

        return OrdenItem::create([
            'orden_id' => $orden->id, 'producto_id' => self::MESAS, 'tienda_origen_id' => 1,
            'variante_id' => 5, 'combo_config_id' => 9, 'cantidad' => 2, 'precio_unitario' => 450000,
            'cantidad_entregada' => $entregadas,
        ]);
    }

    public function test_quitar_un_producto_suelta_su_tela_y_su_combinacion(): void
    {
        $orden = $this->orden();
        $mesa  = $this->mesaConTelaYMedida($orden);

        $this->actingAs($this->jefe())
            ->patchJson("/api/ordenes/{$orden->id}", ['items_eliminar' => [$mesa->id]])
            ->assertOk();

        $this->assertSame(0, (int) DB::table('inventario')->where('producto_id', self::MESAS)->value('cantidad_reservada'));
        $this->assertSame(0, (int) DB::table('inventario_variantes')->where('variante_id', 5)->value('cantidad_reservada'));
        $this->assertSame(0, (int) DB::table('inventario_variante_combinaciones')->where('variante_id', 5)->value('cantidad_reservada'));
        // El escritorio que se quedó en la orden sigue apartado.
        $this->assertSame(1, (int) DB::table('inventario')->where('producto_id', self::ESCRITORIO)->value('cantidad_reservada'));
    }

    public function test_quitar_un_producto_ya_entregado_no_suelta_de_mas(): void
    {
        // Las 2 mesas ya se entregaron: la entrega bajó lo apartado en su momento.
        $orden = $this->orden();
        $mesa  = $this->mesaConTelaYMedida($orden, entregadas: 2);
        DB::table('inventario')->where('producto_id', self::MESAS)->update(['cantidad_reservada' => 1]); // de otra orden

        $this->actingAs($this->jefe())
            ->patchJson("/api/ordenes/{$orden->id}", ['items_eliminar' => [$mesa->id]])
            ->assertOk();

        // Antes bajaba 2 y le quitaba el apartado a la otra orden.
        $this->assertSame(1, (int) DB::table('inventario')->where('producto_id', self::MESAS)->value('cantidad_reservada'));
    }

    // ── "Agregar producto" en el detalle: el vendedor lo pide (2026-12-28) ──
    // Lo arma, sale como solicitud al supervisor que escoja y, al aprobarla,
    // entra a la orden. También pasados los días para editar y con la orden
    // lista para entregar.

    private ?Usuario $jefa = null;
    private ?Usuario $paola = null;

    private function conQuienPide(): void
    {
        if ($this->jefa) return;

        Schema::create('solicitudes_cambio', function ($t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('solicitante_id'); $t->unsignedBigInteger('supervisor_id')->nullable();
            $t->string('estado', 15)->default('pendiente'); $t->json('cambios_orden')->nullable();
            $t->json('cambio_pago')->nullable(); $t->json('resumen'); $t->text('motivo'); $t->json('soportes');
            $t->unsignedBigInteger('revisado_por_id')->nullable(); $t->timestamp('revisado_at')->nullable();
            $t->text('respuesta')->nullable(); $t->timestamps();
        });
        $this->jefa  = Usuario::create(['nombre' => 'Carmen', 'email' => 'c@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now()]);
        $this->paola = Usuario::create(['nombre' => 'Paola', 'email' => 'p@d.com', 'password' => 'x', 'rol' => 'vendedor', 'tienda_default_id' => 1, 'created_at' => now()]);
    }

    /** Una venta de Paola de hace 20 días: ya no la puede editar. */
    private function venta(string $estado = 'en_produccion'): Orden
    {
        $this->conQuienPide();
        $orden = Orden::create([
            'cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => $this->paola->id, 'canal' => 'fisica',
            'estado' => $estado, 'valor_total' => 900000, 'numero_orden' => 4300,
        ]);
        OrdenItem::create(['orden_id' => $orden->id, 'producto_id' => 7, 'tienda_origen_id' => 2, 'cantidad' => 1, 'precio_unitario' => 900000]);
        DB::table('ordenes')->where('id', $orden->id)->update(['created_at' => now()->subDays(20)]);

        return $orden->fresh();
    }

    private const PIDE_MESAS = ['producto_id' => 8, 'venta_juego' => 'juego', 'cantidad' => 2, 'precio_unitario' => 400000,
        'descuento_unitario' => 50000];
    private const PIDE_REPISA = ['nombre_custom' => 'Repisa a medida', 'es_personalizado' => true, 'cantidad' => 1, 'precio_unitario' => 300000,
        'specs_personalizacion' => ['notas' => 'En cedro']];

    private function pedir(Orden $orden, array $items, array $extra = [])
    {
        return $this->actingAs($this->paola)->postJson("/api/ordenes/{$orden->id}/solicitudes-cambio", array_merge([
            'cambios_orden' => ['items_nuevos' => $items],
            'motivo' => 'El cliente quiere otras mesas.', 'soportes' => ['https://x.example/chat.jpg'],
            'supervisor_id' => $this->jefa->id,
        ], $extra));
    }

    private function aprobar(int $id)
    {
        return $this->actingAs($this->jefa)->postJson("/api/solicitudes-cambio/{$id}/aprobar");
    }

    private function mesasApartadas(): int
    {
        return (int) DB::table('inventario')->where('producto_id', 8)->value('cantidad_reservada');
    }

    public function test_pide_con_la_orden_vencida_y_no_se_agrega_hasta_que_la_aprueben(): void
    {
        $orden = $this->venta();
        // Editar directo no puede, ni por los días ni por ser plata.
        $this->actingAs($this->paola)->patchJson("/api/ordenes/{$orden->id}", ['items_nuevos' => [self::PIDE_MESAS]])->assertStatus(403);

        $r = $this->pedir($orden, [self::PIDE_MESAS])->assertCreated();
        $this->assertSame(1, $orden->items()->count());
        $this->assertSame(0, $this->mesasApartadas());

        // Quien aprueba ve el producto completo y en cuánto queda la orden.
        $producto = $r->json('resumen.0.producto');
        $this->assertSame('MESA DE NOCHE NILO', $producto['nombre']);
        $this->assertSame('Del catálogo', $producto['como_va']);
        $this->assertSame('Decasa Norte', $producto['sale_de']);
        $this->assertEquals(50000, $producto['descuento']);
        $this->assertEquals(1700000, $r->json('resumen.1.despues'));

        // Solo le llega a quien escogió.
        $avisos = DB::table('notificaciones')->where('tipo', 'solicitud_cambio')->get();
        $this->assertCount(1, $avisos);
        $this->assertSame($this->jefa->id, (int) $avisos[0]->usuario_id);
        $this->assertStringContainsString('producto nuevo', $avisos[0]->titulo);
        $this->assertStringContainsString('MESA DE NOCHE NILO', $avisos[0]->mensaje);

        $this->aprobar($r->json('id'))->assertOk();
        $this->assertSame(2, $orden->items()->count());
        $this->assertSame(2, $this->mesasApartadas());
        $this->assertEquals(1700000, (float) $orden->fresh()->valor_total);
        $this->assertSame('en_produccion', $orden->fresh()->estado);
    }

    public function test_rechazarla_no_agrega_nada(): void
    {
        $orden = $this->venta();
        $id = $this->pedir($orden, [self::PIDE_MESAS])->json('id');
        $this->actingAs($this->jefa)->postJson("/api/solicitudes-cambio/{$id}/rechazar", ['respuesta' => 'Sin descuento'])->assertOk();

        $this->assertSame(1, $orden->items()->count());
        $this->assertEquals(900000, (float) $orden->fresh()->valor_total);
        $this->assertSame(0, $this->mesasApartadas());
    }

    public function test_un_obsequio_entra_sin_subir_el_total(): void
    {
        $orden = $this->venta();
        $r = $this->pedir($orden, [['es_regalo' => true, 'precio_unitario' => 0] + self::PIDE_REPISA])->assertCreated();
        $this->assertTrue($r->json('resumen.0.producto.obsequio'));

        $this->aprobar($r->json('id'))->assertOk();
        $item = OrdenItem::where('nombre_custom', 'Repisa a medida')->first();
        $this->assertTrue((bool) $item->es_regalo);
        $this->assertEquals(900000, (float) $orden->fresh()->valor_total);
    }

    public function test_lista_para_entregar_sigue_lista_si_lo_nuevo_ya_esta_hecho(): void
    {
        $orden = $this->venta('listo_entrega');
        $this->aprobar($this->pedir($orden, [self::PIDE_MESAS])->assertCreated()->json('id'))->assertOk();

        $this->assertSame('listo_entrega', $orden->fresh()->estado);
        $this->assertSame(2, $this->mesasApartadas());
    }

    public function test_lista_para_entregar_vuelve_a_produccion_si_hay_que_fabricarlo(): void
    {
        $orden = $this->venta('listo_entrega');
        $this->aprobar($this->pedir($orden, [self::PIDE_REPISA])->assertCreated()->json('id'))->assertOk();

        $this->assertSame('en_produccion', $orden->fresh()->estado);
        $item = OrdenItem::where('nombre_custom', 'Repisa a medida')->first();
        $this->assertSame(1, Produccion::where('orden_item_id', $item->id)->count());
    }

    public function test_editar_una_orden_lista_sigue_sin_dejar_agregar_productos(): void
    {
        $orden = $this->venta('listo_entrega');
        // La marca no se puede mandar desde afuera.
        $this->actingAs($this->jefa)->patchJson("/api/ordenes/{$orden->id}", [
            'items_nuevos' => [self::PIDE_MESAS], 'productos_nuevos_aprobados' => true,
        ])->assertStatus(422);
        $this->assertSame(1, $orden->items()->count());
    }

    public function test_donde_no_se_puede_se_dice_al_pedirlo(): void
    {
        foreach (['entregado', 'en_camino', 'cancelado', 'pendiente_cotizacion', 'borrador'] as $estado) {
            $orden = $this->venta($estado);
            $this->pedir($orden, [self::PIDE_MESAS])->assertStatus(422);
        }
        $orden = $this->venta();
        $this->pedir($orden, [['es_restauracion' => true] + self::PIDE_REPISA])->assertStatus(422);          // va en orden aparte
        $this->pedir($orden, [['precio_unitario' => 0] + self::PIDE_REPISA])->assertStatus(422);             // quedaría esperando cotización
        $this->pedir($orden, [['fecha_entrega_prom' => '2020-01-01'] + self::PIDE_REPISA])->assertStatus(422);
        $this->pedir($orden, [['producto_id' => 8, 'cantidad' => 0, 'precio_unitario' => 1]])->assertStatus(422);
        $this->pedir($orden, [self::PIDE_MESAS], ['supervisor_id' => null])->assertStatus(422);
        $this->assertSame(0, SolicitudCambio::count());
    }

    public function test_si_la_entregan_mientras_espera_ya_no_se_aplica(): void
    {
        $orden = $this->venta('listo_entrega');
        $id = $this->pedir($orden, [self::PIDE_MESAS])->json('id');
        $orden->update(['estado' => 'entregado']);

        $this->aprobar($id)->assertStatus(422);
        $this->assertSame('pendiente', SolicitudCambio::find($id)->estado);
        $this->assertSame(1, $orden->items()->count());
        $this->assertSame(0, $this->mesasApartadas());
    }

    public function test_a_quien_se_le_ofrece_el_boton(): void
    {
        $puede = fn (Usuario $u, Orden $o) => \App\Services\PedirProductosNuevos::puede($u, $o);
        $ajeno = Usuario::create(['nombre' => 'Otro', 'email' => 'o@d.com', 'password' => 'x', 'rol' => 'vendedor', 'tienda_default_id' => 2, 'created_at' => now()]);
        $orden = $this->venta();

        $this->assertTrue($puede($this->paola, $orden));
        $this->assertFalse($puede($this->jefa, $orden), 'el supervisor los agrega en Editar orden');
        $this->assertFalse($puede($ajeno, $orden));
        $this->assertFalse($puede($this->paola, $this->venta('entregado')));
        $this->actingAs($ajeno)->postJson("/api/ordenes/{$orden->id}/solicitudes-cambio", ['cambios_orden' => ['items_nuevos' => [self::PIDE_MESAS]]])->assertStatus(403);
    }

    // ── Cambiar la cantidad de un producto que ya está (2026-12-30) ──
    // "Hicieron la orden con 3 sillas y en realidad eran 4 o 5": en lo que va al
    // taller el servidor botaba la cantidad sin decir nada, y en lo de inventario
    // no apartaba la tela ni la combinación ni miraba lo ya entregado.

    private function cambiarA(Orden $orden, OrdenItem $item, int $cantidad, ?Usuario $quien = null)
    {
        return $this->actingAs($quien ?? $this->jefe())
            ->patchJson("/api/ordenes/{$orden->id}", ['items' => [['id' => $item->id, 'cantidad' => $cantidad]]]);
    }

    /** Orden en el taller con 3 sillas a la medida de $300.000 (tenían $20.000 de descuento cada una). */
    private function sillas(string $estado = 'pendiente', array $pasos = [], array $extra = []): array
    {
        $orden = $this->orden();
        OrdenItem::where('orden_id', $orden->id)->delete();
        $orden->update(['estado' => 'en_produccion', 'valor_total' => 900000]);
        $item = OrdenItem::create($extra + [
            'orden_id' => $orden->id, 'nombre_custom' => 'Silla Luna', 'categoria_custom' => 'sillas',
            'es_personalizado' => true, 'cantidad' => 3, 'precio_unitario' => 300000, 'descuento_unitario' => 20000,
            'specs_personalizacion' => ['madera' => 'Cedro'], 'fecha_entrega_prom' => '2027-02-10',
        ]);
        $pieza = Produccion::create(['orden_item_id' => $item->id, 'estado' => $estado]);
        foreach ($pasos as $n => $p) {
            DB::table('produccion_pasos')->insert(['produccion_id' => $pieza->id, 'tipo_proceso' => "paso{$n}", 'orden' => $n + 1, 'estado' => $p]);
        }

        return [$orden->fresh(), $item, $pieza];
    }

    /** Reservado de las mesas en: el producto, su tela y la combinación tela × medida. */
    private function apartadoDeMesas(): array
    {
        return [$this->mesasApartadas(),
            (int) DB::table('inventario_variantes')->where('variante_id', 5)->value('cantidad_reservada'),
            (int) DB::table('inventario_variante_combinaciones')->where('variante_id', 5)->value('cantidad_reservada')];
    }

    private function historial(Orden $orden): array
    {
        return collect(DB::table('orden_ediciones')->where('orden_id', $orden->id)->pluck('cambios'))
            ->flatMap(fn ($c) => json_decode($c, true))->keyBy('campo')->all();
    }

    public function test_sube_y_baja_lo_del_taller_en_el_mismo_renglon(): void
    {
        [$orden, $item] = $this->sillas();
        DB::table('comisiones')->insert(['orden_id' => $orden->id, 'vendedor_id' => 99, 'tienda_id' => 1, 'mes_venta' => now()->format('Y-m'),
            'valor_orden' => 900000, 'estado' => 'pendiente', 'created_at' => now(), 'updated_at' => now()]);

        $this->cambiarA($orden, $item, 5)->assertOk();
        $item->refresh();
        $this->assertSame(5, $item->cantidad);
        $this->assertEquals(300000, $item->precio_unitario);
        $this->assertEquals(20000, $item->descuento_unitario);
        $this->assertSame(1, $orden->items()->count());
        $this->assertSame(1, Produccion::count());
        $this->assertEquals(1500000, (float) $orden->fresh()->valor_total);
        $this->assertEquals(1500000, (float) DB::table('comisiones')->where('orden_id', $orden->id)->value('valor_orden'));

        $cambio = $this->historial($orden)["item_{$item->id}_cantidad"];
        $this->assertSame(['Silla Luna — cantidad', 3, 5], [$cambio['label'], $cambio['antes'], $cambio['despues']]);

        $this->cambiarA($orden, $item, 2)->assertOk();
        $this->assertSame(2, $item->fresh()->cantidad);
        $this->assertEquals(600000, (float) $orden->fresh()->valor_total);
    }

    public function test_sube_y_baja_lo_de_inventario_con_su_tela_y_su_medida(): void
    {
        $orden = $this->orden();
        $mesa  = $this->mesaConTelaYMedida($orden);

        $this->cambiarA($orden, $mesa, 4)->assertOk();
        $this->assertSame([4, 4, 4], $this->apartadoDeMesas());
        $this->assertEquals(900000 + 4 * 450000, (float) $orden->fresh()->valor_total);

        $this->cambiarA($orden, $mesa, 1)->assertOk();
        $this->assertSame([1, 1, 1], $this->apartadoDeMesas());
        $this->assertEquals(900000 + 450000, (float) $orden->fresh()->valor_total);
        // El escritorio de la misma orden ni se toca.
        $this->assertSame(1, (int) DB::table('inventario')->where('producto_id', self::ESCRITORIO)->value('cantidad_reservada'));
    }

    public function test_sin_stock_no_sube_y_no_aparta_nada(): void
    {
        $orden = $this->orden();
        $mesa  = $this->mesaConTelaYMedida($orden);

        // Hay 4 y ya tiene 2: 5 no alcanza.
        $r = $this->cambiarA($orden, $mesa, 5)->assertStatus(422);
        $this->assertStringContainsString('MESA DE NOCHE NILO', $r->json('message'));
        $this->assertStringContainsString('Decasa Norte', $r->json('message'));

        // Del producto sí hay, pero de esa tela no queda.
        DB::table('inventario_variantes')->where('variante_id', 5)->update(['cantidad_disponible' => 2]);
        $this->cambiarA($orden, $mesa, 3)->assertStatus(422);

        $this->assertSame([2, 2, 2], $this->apartadoDeMesas());
        $this->assertSame(2, $mesa->fresh()->cantidad);
        $this->assertEquals(900000, (float) $orden->fresh()->valor_total);
    }

    public function test_no_baja_de_lo_entregado_y_si_queda_todo_entregado_la_orden_se_cierra(): void
    {
        [$orden, $item] = $this->sillas('listo');
        $item->update(['cantidad_entregada' => 2]);

        $r = $this->cambiarA($orden, $item, 1)->assertStatus(422);
        $this->assertStringContainsString('ya se entregaron 2', $r->json('message'));
        $this->assertSame(3, $item->fresh()->cantidad);

        $this->cambiarA($orden, $item, 2)->assertOk();
        $this->assertSame('entregado', $orden->fresh()->estado);
        $this->assertEquals(600000, (float) $orden->fresh()->valor_total);
    }

    public function test_no_baja_de_lo_que_ya_va_en_el_camion(): void
    {
        [$orden, $item] = $this->sillas('listo');
        $ruta   = DB::table('despachos')->insertGetId(['estado' => 'asignado', 'created_at' => now()]);
        $parada = DB::table('despacho_items')->insertGetId(['despacho_id' => $ruta, 'orden_id' => $orden->id, 'estado' => 'pendiente']);
        DB::table('entrega_lineas')->insert(['despacho_item_id' => $parada, 'orden_item_id' => $item->id, 'cantidad' => 2, 'resultado' => 'entregado']);

        $r = $this->cambiarA($orden, $item, 1)->assertStatus(422);
        $this->assertStringContainsString('entrega programada', $r->json('message'));
        $this->cambiarA($orden, $item, 2)->assertOk();
    }

    public function test_un_juego_sube_por_juegos_completos_y_un_obsequio_no_cobra(): void
    {
        $orden = $this->orden();
        $this->agregar($orden, ['producto_id' => self::MESAS, 'venta_juego' => 'juego', 'cantidad' => 2, 'precio_unitario' => 450000])->assertOk();
        $mesa = OrdenItem::where('producto_id', self::MESAS)->first();

        $this->cambiarA($orden, $mesa, 3)->assertStatus(422);
        $this->cambiarA($orden, $mesa, 4)->assertOk();
        $this->assertSame(4, $this->mesasApartadas());
        $this->assertEquals(2700000, (float) $orden->fresh()->valor_total);

        [$orden, $silla] = $this->sillas('pendiente', [], ['es_regalo' => true, 'precio_unitario' => 0]);
        $this->cambiarA($orden, $silla, 4)->assertOk();
        $this->assertTrue((bool) $silla->fresh()->es_regalo);
        $this->assertEquals(0, (float) $orden->fresh()->valor_total);
    }

    public function test_si_el_taller_ya_empezo_la_que_falta_va_en_otro_renglon(): void
    {
        [$orden, $item, $pieza] = $this->sillas('en_proceso', ['completado', 'en_proceso']);

        $this->cambiarA($orden, $item, 4)->assertOk();

        // Las 3 siguen como iban.
        $this->assertSame(3, $item->fresh()->cantidad);
        $this->assertSame('en_proceso', $pieza->fresh()->estado);
        // Y la cuarta es la misma silla, al mismo precio, con su pieza sin empezar.
        $nueva = OrdenItem::where('orden_id', $orden->id)->where('id', '!=', $item->id)->sole();
        $this->assertSame(['Silla Luna', 1], [$nueva->nombre_custom, $nueva->cantidad]);
        $this->assertEquals([300000, 20000], [$nueva->precio_unitario, $nueva->descuento_unitario]);
        $this->assertSame('Cedro', $nueva->specs_personalizacion['madera']);
        $this->assertSame('2027-02-10', substr((string) $nueva->fecha_entrega_prom, 0, 10));
        $this->assertSame('pendiente', Produccion::where('orden_item_id', $nueva->id)->sole()->estado);
        $this->assertEquals(1200000, (float) $orden->fresh()->valor_total);
        $this->assertStringContainsString('una más', collect($this->historial($orden))->pluck('label')->implode(' '));
    }

    public function test_bajar_lo_que_el_taller_ya_empezo_avisa_que_sobra(): void
    {
        if (! Schema::hasTable('orden_mensajes')) {
            Schema::create('orden_mensajes', function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id')->nullable();
                $t->text('mensaje')->nullable(); $t->string('imagen_url')->nullable(); $t->json('imagenes')->nullable();
                $t->json('menciones')->nullable(); $t->boolean('es_sistema')->default(false); $t->timestamps();
            });
        }
        $this->conQuienPide();
        [$orden, $item, $pieza] = $this->sillas('en_proceso', ['completado', 'pendiente']);

        $this->cambiarA($orden, $item, 2)->assertOk();

        $this->assertSame(2, $item->fresh()->cantidad);
        $this->assertSame('en_proceso', $pieza->fresh()->estado);
        $this->assertStringContainsString('sobra 1', (string) DB::table('orden_mensajes')->where('orden_id', $orden->id)->value('mensaje'));
        $this->assertTrue(DB::table('notificaciones')->where('usuario_id', $this->jefa->id)->where('mensaje', 'like', '%sobra 1%')->exists());
    }

    public function test_el_vendedor_lo_pide_y_se_aplica_al_aprobarlo(): void
    {
        $orden = $this->venta();
        DB::table('ordenes')->where('id', $orden->id)->update(['created_at' => now()]);
        $mesa = OrdenItem::create(['orden_id' => $orden->id, 'producto_id' => 8, 'tienda_origen_id' => 1, 'cantidad' => 2, 'precio_unitario' => 400000]);
        $orden->update(['valor_total' => 1700000]);
        DB::table('inventario')->where('producto_id', 8)->update(['cantidad_reservada' => 2]);
        $pedir = fn (int $n) => $this->actingAs($this->paola)->postJson("/api/ordenes/{$orden->id}/solicitudes-cambio", [
            'cambios_orden' => ['items' => [['id' => $mesa->id, 'cantidad' => $n]]],
            'motivo' => 'Eran más mesas.', 'soportes' => ['https://x.example/chat.jpg'], 'supervisor_id' => $this->jefa->id,
        ]);

        $this->cambiarA($orden, $mesa, 3, $this->paola)->assertStatus(403);
        // Lo que no hay se le dice a ella, no al supervisor al aprobar.
        $this->assertStringContainsString('no alcanza', $pedir(9)->assertStatus(422)->json('message'));

        $r = $pedir(3)->assertCreated();
        $fila = collect($r->json('resumen'))->first(fn ($f) => str_contains($f['label'], 'antidad'));
        $this->assertEquals([2, 3], [$fila['antes'], $fila['despues']]);
        $this->assertSame([2, 2], [$mesa->fresh()->cantidad, $this->mesasApartadas()]);

        $this->aprobar($r->json('id'))->assertOk();
        $this->assertSame([3, 3], [$mesa->fresh()->cantidad, $this->mesasApartadas()]);
        $this->assertEquals(2100000, (float) $orden->fresh()->valor_total);
    }

    public function test_en_una_orden_que_ya_salio_la_cantidad_no_se_cambia(): void
    {
        $orden = $this->venta('listo_entrega');
        $item  = $orden->items()->first();
        $this->cambiarA($orden, $item, 2, $this->jefa)->assertStatus(422);
        $this->assertSame(1, $item->fresh()->cantidad);
    }
}
