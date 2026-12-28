<?php

namespace Tests\Feature;

use App\Models\DespachoItem;
use App\Models\EntregaLinea;
use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\Produccion;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Se entregan productos, no órdenes.
 *
 * El caso: el cliente compra un reloj que está en la tienda y un mueble que
 * hay que fabricar. El reloj se lo lleva hoy; el mueble sale cuando el taller
 * lo termine. Antes eso no se podía decir: la entrega era de la orden entera
 * —o todo o nada— y "se lo lleva de una" rechazaba la venta si había algo
 * para fabricar.
 *
 * Se comprueba el camino completo: la venta con "se lo lleva ahora" por
 * producto, la entrega directa de lo que falta cuando el taller termina, el
 * pago que solo se exige en la última entrega, lo que pasa con el stock y con
 * la producción, y que se pueda deshacer.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class EntregaPorProductoTest extends TestCase
{
    private const RELOJ = 5;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('ve_todas_ordenes')->default(true); $t->boolean('independiente')->default(false);
            $t->boolean('acceso_entregas')->default(false); $t->boolean('facturacion')->default(false);
            $t->boolean('acceso_despacho')->default(false);
            $t->boolean('notif_stock')->default(false);
            $t->string('firma_url')->nullable();
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('es_fabrica')->default(false);
            $t->boolean('comisiones_compartidas')->default(false);
        });
        Schema::create('clientes', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('telefono')->nullable(); $t->string('direccion')->nullable();
            $t->string('cedula')->nullable(); $t->timestamps();
        });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('categoria')->nullable(); $t->string('foto_url')->nullable();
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
            $t->boolean('retapizar')->default(false); $t->unsignedSmallInteger('piezas_juego')->nullable(); $t->boolean('es_pieza_suelta')->default(false);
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
            $t->string('tipo'); $t->integer('cantidad'); $t->string('motivo')->nullable();
            $t->unsignedBigInteger('usuario_id')->nullable(); $t->timestamps();
        });
        Schema::create('comisiones', function (Blueprint $t) { $t->string('clave_unica')->nullable()->unique(); $t->unsignedInteger('complemento')->default(0); $t->unique(['orden_id', 'vendedor_id', 'complemento']); $t->string('forma_pago_pagada')->nullable();
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('vendedor_id');
            $t->unsignedBigInteger('tienda_id')->nullable(); $t->string('origen')->default('venta'); $t->char('mes_venta', 7);
            $t->decimal('valor_orden', 15, 2)->default(0); $t->date('fecha_venta')->nullable();
            $t->date('fecha_disponible')->nullable(); $t->string('estado')->default('pendiente');
            $t->decimal('monto_comision', 15, 2)->nullable(); $t->timestamp('fecha_pago')->nullable();
            $t->unsignedBigInteger('pagada_por')->nullable(); $t->boolean('notificado_lista')->default(false);
            $t->timestamps();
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
            $t->unsignedBigInteger('tienda_id')->nullable();
            $t->string('tipo'); $t->decimal('monto', 15, 2); $t->string('metodo')->nullable();
            $t->string('referencia')->nullable(); $t->text('notas')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('orden_ediciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->json('cambios')->nullable(); $t->timestamps();
        });

        $this->completarEsquemaDeEntregas();

        DB::table('tiendas')->insert(['id' => 1, 'nombre' => 'Decasa Norte']);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Cliente', 'cedula' => '123', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('productos')->insert(['id' => self::RELOJ, 'nombre' => 'Reloj de pared']);
        DB::table('inventario')->insert(['producto_id' => self::RELOJ, 'tienda_id' => 1, 'cantidad_disponible' => 3, 'cantidad_reservada' => 0]);

        // Las fotos de la entrega se suben a Cloudinary: acá no.
        Http::fake(['api.cloudinary.com/*' => Http::response(['secure_url' => 'https://foto/x.jpg'])]);
    }

    private function vendedora(): Usuario
    {
        return Usuario::create([
            'nombre' => 'Vendedora', 'email' => 'v' . rand() . '@d.com', 'password' => 'x', 'rol' => 'vendedor',
            'tienda_default_id' => 1, 'firma_url' => 'https://ejemplo/firma.png', 'acceso_entregas' => true,
            'created_at' => now(),
        ]);
    }

    private function supervisora(): Usuario
    {
        return Usuario::create([
            'nombre' => 'Jefa', 'email' => 'j' . rand() . '@d.com', 'password' => 'x', 'rol' => 'supervisor',
            'firma_url' => 'https://ejemplo/firma.png', 'acceso_entregas' => true, 'created_at' => now(),
        ]);
    }

    /** Vende un reloj (catálogo) y un comedor (a fabricar). */
    private function venderRelojYMueble(Usuario $v, bool $relojSeLoLleva): Orden
    {
        $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'anexo_foto_url' => 'https://ejemplo/anexo.png', 'declaracion_foto_url' => 'https://ejemplo/declaracion.png', 'anticipo_monto' => 0,
            'firma_url' => 'https://ejemplo/firma.png',
            'items' => [
                ['producto_id' => self::RELOJ, 'cantidad' => 1, 'precio_unitario' => 200000, 'llevar_ahora' => $relojSeLoLleva],
                ['nombre_custom' => 'Comedor a la medida', 'cantidad' => 1, 'precio_unitario' => 3000000],
            ],
        ])->assertCreated();

        return Orden::latest('id')->first();
    }

    private function reloj(Orden $orden): OrdenItem
    {
        return $orden->items()->where('producto_id', self::RELOJ)->first();
    }

    private function mueble(Orden $orden): OrdenItem
    {
        return $orden->items()->whereNull('producto_id')->first();
    }

    private function stockReloj(): array
    {
        $i = DB::table('inventario')->where('producto_id', self::RELOJ)->first();
        return [(int) $i->cantidad_disponible, (int) $i->cantidad_reservada];
    }

    /** Abre y cierra una entrega directa con lo que se le diga, con acta y (si hace falta) pago. */
    private function entregar(Usuario $quien, Orden $orden, ?array $lineas, array $pago = [])
    {
        $abrir = $this->actingAs($quien)->postJson('/api/despacho/entrega-directa', ['orden_id' => $orden->id]);
        $abrir->assertStatus(201);
        $entregaId = $abrir->json('despacho_item_id');

        $campos = array_merge([
            'firma_omitida_motivo' => 'prueba',
            'monto' => 0,
        ], $pago);
        if ($lineas !== null) $campos['lineas'] = json_encode($lineas);

        $archivos = ['foto_producto' => UploadedFile::fake()->image('p.jpg')];
        if (($campos['monto'] ?? 0) > 0 || isset($campos['pagos'])) $archivos['foto_pago'] = UploadedFile::fake()->image('c.jpg');

        $pagoResp = $this->actingAs($quien)->post("/api/despacho/mis-entregas/{$entregaId}/pago", $campos + $archivos, ['Accept' => 'application/json']);
        if ($pagoResp->status() !== 200) return $pagoResp;

        return $this->actingAs($quien)->patchJson("/api/despacho/mis-entregas/{$entregaId}/entregar");
    }

    // ── "Se lo lleva ahora" al vender ────────────────────────────────────────

    public function test_el_reloj_se_lo_lleva_hoy_y_el_mueble_se_fabrica(): void
    {
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: true);

        // La venta no se rechazó y la orden sigue viva: el comedor está en el taller.
        $this->assertSame('en_produccion', $orden->estado);
        $this->assertSame(1, Produccion::count());

        // El reloj ya salió: entregado, fuera del inventario, con su entrega escrita.
        $this->assertSame(1, (int) $this->reloj($orden)->cantidad_entregada);
        $this->assertSame([2, 0], $this->stockReloj());
        $this->assertSame(1, DespachoItem::where('orden_id', $orden->id)->where('estado', 'entregado')->count());
        $this->assertSame(1, EntregaLinea::where('orden_item_id', $this->reloj($orden)->id)->count());

        // Y la orden dice que va por la mitad.
        $entrega = $orden->fresh()->resumenEntrega();
        $this->assertTrue($entrega['parcial']);
        $this->assertSame(1, $entrega['entregados']);
        $this->assertSame(2, $entrega['total']);
    }

    public function test_sin_la_marca_el_reloj_se_queda_apartado(): void
    {
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: false);

        $this->assertSame(0, (int) $this->reloj($orden)->cantidad_entregada);
        $this->assertSame([3, 1], $this->stockReloj(), 'apartado, no vendido');
        $this->assertSame(0, DespachoItem::count());
    }

    public function test_si_todo_se_lo_lleva_la_orden_nace_entregada(): void
    {
        $v = $this->vendedora();
        $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'anexo_foto_url' => 'https://ejemplo/anexo.png', 'declaracion_foto_url' => 'https://ejemplo/declaracion.png', 'anticipo_monto' => 0,
            'firma_url' => 'https://ejemplo/firma.png',
            'items' => [['producto_id' => self::RELOJ, 'cantidad' => 2, 'precio_unitario' => 200000, 'llevar_ahora' => true]],
        ])->assertCreated();

        $orden = Orden::first();
        $this->assertSame('entregado', $orden->estado);
        $this->assertSame([1, 0], $this->stockReloj());
        $this->assertTrue($orden->resumenEntrega()['completa']);
    }

    // ── La entrega directa, por producto ─────────────────────────────────────

    public function test_el_reloj_se_entrega_aunque_el_mueble_siga_en_el_taller(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);

        // Solo el reloj está listo: es lo que la pantalla ofrece.
        $this->assertTrue($orden->fresh()->laPuedeEntregarDirecto($v));
        $this->assertSame([$this->reloj($orden)->id], $orden->itemsEntregables()->pluck('id')->all());

        $r = $this->entregar($v, $orden, [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]]);
        $r->assertOk();

        $orden->refresh();
        $this->assertSame(1, (int) $this->reloj($orden)->cantidad_entregada);
        $this->assertSame(0, (int) $this->mueble($orden)->cantidad_entregada);
        $this->assertSame([2, 0], $this->stockReloj());
        // El comedor sigue en el taller y la orden lo dice.
        $this->assertSame('en_produccion', $orden->estado);
        $this->assertSame('pendiente', Produccion::first()->estado);
    }

    public function test_el_mueble_no_se_puede_marcar_hasta_que_el_taller_lo_de_por_listo(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);

        // Hay algo que entregar (el reloj), pero el comedor no se puede marcar.
        $r = $this->entregar($v, $orden, [['orden_item_id' => $this->mueble($orden)->id, 'cantidad' => 1]]);
        $r->assertStatus(422);
        $this->assertStringContainsString('taller', $r->json('message'));

        // Y con el reloj ya entregado, no queda nada que abrir.
        $this->entregar($v, $orden, [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]])->assertOk();
        $this->actingAs($v)->postJson('/api/despacho/entrega-directa', ['orden_id' => $orden->id])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Todavía no hay nada que entregar: lo de catálogo ya se entregó y lo demás sigue en el taller.']);
    }

    public function test_el_acta_sale_con_el_texto_vigente_el_dia_de_la_entrega(): void
    {
        (require base_path('database/migrations/2026_10_22_000001_crear_plantillas_documento.php'))->up();
        $acta = fn (string $declaracion) => [
            'titulo' => 'CONSTANCIA DE RECIBIDO', 'declaracion' => $declaracion,
            'texto_parcial' => 'Lo demás llega después.', 'texto_conforme' => 'Todo llegó bien.',
            'texto_novedad' => 'Hubo una novedad.', 'firma_recibe' => 'Firma de quien recibe',
        ];
        \App\Support\PlantillasDocumento::guardar('empresa', [
            'nombre' => 'Muebles Norte', 'nombre_completo' => 'Muebles Norte S.A.S.', 'nit' => '900123456-7',
        ], null);
        \App\Support\PlantillasDocumento::guardar('acta_entrega', $acta('Recibí lo de la orden {referencia}.'), null);

        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);
        $this->travel(5)->minutes();
        $this->entregar($v, $orden, [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]])->assertOk();
        // El acta sale de una entrega firmada. Una dirección que no es de
        // Cloudinary: el PDF no la descarga (no sale a internet en la prueba).
        DB::table('despacho_items')->where('orden_id', $orden->id)->update(['firma_recibido_url' => 'https://ejemplo.test/firma.png']);

        // Después de la entrega cambian el texto: el acta no cambia.
        $this->travel(5)->minutes();
        \App\Support\PlantillasDocumento::guardar('acta_entrega', $acta('Texto nuevo de después.'), null);
        \App\Support\CachesDePeticion::olvidarTodo();

        $datos = null;
        \Illuminate\Support\Facades\View::composer('pdf.acta_entrega', function ($vista) use (&$datos) { $datos = $vista->getData(); });
        $this->actingAs($v)->get("/api/ordenes/{$orden->id}/acta-entrega")->assertOk();
        $html = view('pdf.acta_entrega', $datos)->render();

        $this->assertStringContainsString('CONSTANCIA DE RECIBIDO', $html);
        $this->assertStringContainsString('Recibí lo de la orden ' . e($orden->fresh()->referencia) . '.', $html);
        $this->assertStringNotContainsString('Texto nuevo de después', $html);
        $this->assertStringContainsString('Lo demás llega después.', $html, 'es parcial: el comedor sigue en el taller');
        $conforme = (bool) DB::table('despacho_items')->where('orden_id', $orden->id)->value('conforme');
        $this->assertStringContainsString($conforme ? 'Todo llegó bien.' : 'Hubo una novedad.', $html);
        // Y el nombre de la empresa, no "SODEGE".
        $this->assertStringContainsString('Muebles Norte S.A.S. · NIT 900123456-7', $html);
        $this->assertStringNotContainsString('SODEGE', $html);
    }

    public function test_en_una_entrega_parcial_no_se_exige_el_saldo(): void
    {
        // El cliente todavía va a recibir el comedor: no se le cobra todo hoy.
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);
        $this->assertGreaterThan(0, $orden->saldoPendiente());

        $this->entregar($v, $orden, [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]])->assertOk();

        $this->assertSame(0, $orden->pagos()->count());
    }

    public function test_en_la_ultima_entrega_si_se_cobra_el_saldo(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: true);

        // El taller terminó el comedor.
        Produccion::query()->update(['estado' => 'listo']);
        $orden->update(['estado' => 'listo_entrega']);

        // Sin pago, no se puede cerrar: es la última y debe todo.
        $this->entregar($v, $orden, null)->assertStatus(422);

        // Con el saldo, sí: y la orden queda entregada.
        $this->entregar($v, $orden, null, ['monto' => 3200000, 'metodo' => 'efectivo'])->assertOk();

        $orden->refresh();
        $this->assertSame('entregado', $orden->estado);
        $this->assertSame('saldo_final', $orden->pagos()->first()->tipo);
        $this->assertSame('entregado', Produccion::first()->estado);
        $this->assertTrue($orden->resumenEntrega()['completa']);
    }

    public function test_el_efectivo_cobrado_al_entregar_no_entra_a_la_caja(): void
    {
        Schema::create('caja_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->string('tipo'); $t->decimal('monto', 15, 2); $t->string('concepto')->nullable();
            $t->text('descripcion')->nullable(); $t->string('comprobante_url')->nullable(); $t->timestamps();
        });

        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);

        // En la tienda: un abono en efectivo. Ese sí va al cajón.
        $this->actingAs($v)->postJson("/api/ordenes/{$orden->id}/pagos", [
            'monto' => 100000, 'metodo' => 'efectivo', 'comprobante_url' => 'https://foto/abono.jpg',
        ])->assertStatus(201);

        // Al entregar el reloj: otro abono en efectivo. Ese no.
        $this->entregar($v, $orden, [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]],
            ['monto' => 200000, 'metodo' => 'efectivo'])->assertOk();

        $deEntrega = $orden->pagos()->whereNotNull('despacho_item_id')->first();
        $this->assertNotNull($deEntrega, 'el cobro de la entrega queda atado a la entrega');
        $this->assertEquals(200000, $deEntrega->monto);
        $this->assertNull($orden->pagos()->where('monto', 100000)->value('despacho_item_id'));

        // Los dos cuentan como pagado en la orden…
        $this->assertEquals(300000, $orden->fresh()->totalPagado());

        // …pero a la caja solo entra lo de la tienda
        $caja = $this->actingAs($v)->getJson('/api/caja/balance')->assertOk();
        $this->assertEquals(100000, $caja->json('ingreso_ventas'));
        $movs = $this->actingAs($v)->getJson('/api/caja/movimientos')->assertOk()->json();
        $this->assertSame([100000.0], array_map(fn ($m) => (float) $m['monto'], $movs));
    }

    public function test_el_comando_marca_los_cobros_de_entrega_viejos_por_la_foto(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);
        $this->entregar($v, $orden, [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]],
            ['monto' => 200000, 'metodo' => 'efectivo'])->assertOk();

        // Como quedaban antes de este cambio: sin la entrega en el pago
        DB::table('pagos')->update(['despacho_item_id' => null]);
        // Un abono de tienda con otra foto no se toca
        DB::table('pagos')->insert(['orden_id' => $orden->id, 'tipo' => 'abono', 'monto' => 50000, 'metodo' => 'efectivo',
            'comprobante_url' => 'https://foto/tienda.jpg', 'created_at' => now()]);

        $this->artisan('caja:cobros-de-entrega')->assertSuccessful();
        $this->assertSame(0, DB::table('pagos')->whereNotNull('despacho_item_id')->count(), 'sin --aplicar no cambia nada');

        $this->artisan('caja:cobros-de-entrega', ['--aplicar' => true])->assertSuccessful();
        $this->assertSame([200000.0], DB::table('pagos')->whereNotNull('despacho_item_id')->pluck('monto')->map(fn ($m) => (float) $m)->all());
    }

    public function test_un_abono_en_una_parcial_queda_como_abono(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);

        $this->entregar($v, $orden, [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]],
            ['monto' => 200000, 'metodo' => 'transferencia'])->assertOk();

        $pago = $orden->pagos()->first();
        $this->assertSame('abono', $pago->tipo);
        $this->assertSame(['https://foto/x.jpg'], $pago->comprobante_fotos);
    }

    // ── Varias formas de pago al entregar ────────────────────────────────────

    /** La orden del reloj y el comedor con el comedor ya terminado: la próxima es la última. */
    private function ordenLista(Usuario $v): Orden
    {
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: true);
        Produccion::query()->update(['estado' => 'listo']);
        $orden->update(['estado' => 'listo_entrega']);
        return $orden;
    }

    public function test_el_saldo_se_paga_mitad_con_tarjeta_y_mitad_en_efectivo(): void
    {
        $v     = $this->vendedora();
        $orden = $this->ordenLista($v);

        $this->entregar($v, $orden, null, ['pagos' => json_encode([
            ['monto' => 1600000, 'metodo' => 'tarjeta', 'referencia' => 'voucher 123'],
            ['monto' => 1600000, 'metodo' => 'efectivo'],
        ])])->assertOk();

        $orden->refresh();
        $this->assertSame('entregado', $orden->estado);
        $pagos = $orden->pagos()->orderBy('id')->get();
        $this->assertSame(['tarjeta', 'efectivo'], $pagos->pluck('metodo')->all());
        $this->assertSame(['saldo_final', 'saldo_final'], $pagos->pluck('tipo')->all());
        $this->assertSame('voucher 123', $pagos[0]->referencia);
        $this->assertTrue($pagos->every(fn ($p) => $p->despacho_item_id !== null), 'los dos quedan atados a la entrega');
        $this->assertEqualsWithDelta(0, $orden->saldoPendiente(), 0.01);

        // Comisiones le resta la franquicia solo a lo de tarjeta.
        $this->assertEquals(1600000, $orden->pagadoConTarjeta());
    }

    /** Entrega con un pago partido y los comprobantes que se le digan, sin agregar nada más. */
    private function entregarConComprobantes(Usuario $v, Orden $orden, array $pagos, array $comprobantes)
    {
        $entregaId = $this->actingAs($v)->postJson('/api/despacho/entrega-directa', ['orden_id' => $orden->id])
            ->assertStatus(201)->json('despacho_item_id');

        return $this->actingAs($v)->post("/api/despacho/mis-entregas/{$entregaId}/pago", [
            'firma_omitida_motivo' => 'prueba',
            'pagos'  => json_encode($pagos),
            'monto'  => array_sum(array_column($pagos, 'monto')),
            'metodo' => 'varios',
            'foto_producto' => UploadedFile::fake()->image('p.jpg'),
            'fotos_pago_por_pago' => $comprobantes,
        ], ['Accept' => 'application/json']);
    }

    public function test_cada_pago_lleva_su_propio_comprobante(): void
    {
        $v     = $this->vendedora();
        $orden = $this->ordenLista($v);
        $pagos = [['monto' => 1600000, 'metodo' => 'tarjeta'], ['monto' => 1600000, 'metodo' => 'transferencia']];

        // Solo el voucher de la tarjeta: falta el de la transferencia.
        $this->entregarConComprobantes($v, $orden, $pagos, [0 => [UploadedFile::fake()->image('voucher.jpg')]])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Falta el comprobante de: transferencia $1.600.000.']);
        $this->assertSame(0, $orden->pagos()->count());

        $this->entregarConComprobantes($v, $orden, $pagos, [
            0 => [UploadedFile::fake()->image('voucher.jpg')],
            1 => [UploadedFile::fake()->image('pantallazo1.jpg'), UploadedFile::fake()->image('pantallazo2.jpg')],
        ])->assertOk();

        $pagosGuardados = $orden->pagos()->orderBy('id')->get();
        $this->assertCount(1, $pagosGuardados[0]->comprobante_fotos);
        $this->assertCount(2, $pagosGuardados[1]->comprobante_fotos);
        $this->assertNotNull($pagosGuardados[1]->comprobante_url);
    }

    public function test_varios_pagos_no_pueden_pasar_del_saldo(): void
    {
        $v     = $this->vendedora();
        $orden = $this->ordenLista($v);

        $this->entregar($v, $orden, null, ['pagos' => json_encode([
            ['monto' => 3000000, 'metodo' => 'tarjeta'],
            ['monto' => 1000000, 'metodo' => 'efectivo'],
        ])])->assertStatus(422);

        $this->assertSame(0, $orden->pagos()->count());
    }

    public function test_en_la_ultima_entrega_la_lista_vacia_no_sirve(): void
    {
        $v     = $this->vendedora();
        $orden = $this->ordenLista($v);

        $this->entregar($v, $orden, null, ['pagos' => json_encode([
            ['monto' => 0, 'metodo' => 'efectivo'],
        ])])->assertStatus(422);
    }

    public function test_una_parte_con_tarjeta_quita_el_descuento_y_exige_el_total_sin_el(): void
    {
        $v     = $this->vendedora();
        $orden = $this->ordenLista($v);
        // 5 % por pagar en efectivo o transferencia: $3.200.000 → $3.040.000.
        $orden->update(['valor_total' => 3040000, 'descuento_condicionado' => 160000, 'descuento_condicionado_pct' => 5]);

        // Con la mitad en tarjeta el descuento se cae: cobrar $3.040.000 no alcanza.
        $this->entregar($v, $orden, null, ['pagos' => json_encode([
            ['monto' => 1520000, 'metodo' => 'tarjeta'],
            ['monto' => 1520000, 'metodo' => 'efectivo'],
        ])])->assertStatus(422)->assertJsonPath('descuento_condicionado.saldo_sin_descuento', 3200000);

        $this->entregar($v, $orden, null, ['pagos' => json_encode([
            ['monto' => 1600000, 'metodo' => 'tarjeta'],
            ['monto' => 1600000, 'metodo' => 'efectivo'],
        ])])->assertOk();

        $orden->refresh();
        $this->assertEquals(3200000, (float) $orden->valor_total);
        $this->assertSame('entregado', $orden->estado);
    }

    public function test_todo_en_efectivo_y_transferencia_conserva_el_descuento(): void
    {
        $v     = $this->vendedora();
        $orden = $this->ordenLista($v);
        $orden->update(['valor_total' => 3040000, 'descuento_condicionado' => 160000, 'descuento_condicionado_pct' => 5]);

        $this->entregar($v, $orden, null, ['pagos' => json_encode([
            ['monto' => 1040000, 'metodo' => 'transferencia'],
            ['monto' => 2000000, 'metodo' => 'efectivo'],
        ])])->assertOk();

        $this->assertEquals(3040000, (float) $orden->fresh()->valor_total);
    }

    public function test_de_dos_relojes_se_puede_llevar_uno(): void
    {
        $v = $this->vendedora();
        $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'anexo_foto_url' => 'https://ejemplo/anexo.png', 'declaracion_foto_url' => 'https://ejemplo/declaracion.png', 'anticipo_monto' => 0,
            'firma_url' => 'https://ejemplo/firma.png',
            'items' => [['producto_id' => self::RELOJ, 'cantidad' => 2, 'precio_unitario' => 200000]],
        ])->assertCreated();
        $orden = Orden::first();
        $item  = $orden->items()->first();

        $this->entregar($v, $orden, [['orden_item_id' => $item->id, 'cantidad' => 1]])->assertOk();

        $this->assertSame(1, (int) $item->fresh()->cantidad_entregada);
        $this->assertSame([2, 1], $this->stockReloj(), 'uno salió, el otro sigue apartado');
        $this->assertNotSame('entregado', $orden->fresh()->estado);

        // No se puede entregar más de lo que falta.
        $this->entregar($v, $orden, [['orden_item_id' => $item->id, 'cantidad' => 2]])->assertStatus(422);
    }

    // ── El supervisor desde la orden ─────────────────────────────────────────

    public function test_el_supervisor_no_puede_marcar_entregada_una_orden_con_algo_en_el_taller(): void
    {
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: true);

        $this->actingAs($this->supervisora())
            ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'entregado'])
            ->assertStatus(422);
    }

    public function test_el_supervisor_marca_entregada_y_queda_como_entrega_de_mostrador(): void
    {
        $v = $this->vendedora();
        $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'anexo_foto_url' => 'https://ejemplo/anexo.png', 'declaracion_foto_url' => 'https://ejemplo/declaracion.png', 'anticipo_monto' => 0,
            'firma_url' => 'https://ejemplo/firma.png',
            'items' => [['producto_id' => self::RELOJ, 'cantidad' => 1, 'precio_unitario' => 200000]],
        ])->assertCreated();
        $orden = Orden::first();

        $this->actingAs($this->supervisora())
            ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'entregado'])
            ->assertOk();

        $this->assertSame('entregado', $orden->fresh()->estado);
        $this->assertSame([2, 0], $this->stockReloj());
        // Quedó escrito quién y cómo, no solo el estado.
        $entrega = DespachoItem::first();
        $this->assertSame('entregado', $entrega->estado);
        $this->assertStringContainsString('Jefa', $entrega->firma_omitida_motivo);
    }

    // ── Deshacer ─────────────────────────────────────────────────────────────

    public function test_revertir_devuelve_al_inventario_solo_lo_que_salio(): void
    {
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: true);
        $this->assertSame([2, 0], $this->stockReloj());

        // La orden no está entregada (falta el comedor), así que primero se
        // termina: el taller lo da por listo y se entrega todo.
        Produccion::query()->update(['estado' => 'listo']);
        $orden->update(['estado' => 'listo_entrega']);
        $v = Usuario::first();
        $this->entregar($v, $orden, null, ['monto' => 3200000, 'metodo' => 'efectivo'])->assertOk();
        $this->assertSame('entregado', $orden->fresh()->estado);

        $this->actingAs($this->supervisora())
            ->patchJson("/api/ordenes/{$orden->id}/revertir-entrega", ['motivo' => 'se marcó por error'])
            ->assertOk();

        $orden->refresh();
        $this->assertSame('pendiente_anticipo', $orden->estado);
        $this->assertSame(0, (int) $this->reloj($orden)->cantidad_entregada);
        $this->assertSame(0, (int) $this->mueble($orden)->cantidad_entregada);
        $this->assertSame([3, 1], $this->stockReloj(), 'vuelve, y vuelve apartado');
        $this->assertSame('listo', Produccion::first()->estado);
        $this->assertSame(0, EntregaLinea::count());
    }

    // ── Pagar no es entregar ─────────────────────────────────────────────────

    public function test_pagar_todo_no_marca_la_orden_como_entregada(): void
    {
        $v = $this->vendedora();
        $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'anexo_foto_url' => 'https://ejemplo/anexo.png', 'declaracion_foto_url' => 'https://ejemplo/declaracion.png', 'anticipo_monto' => 0,
            'firma_url' => 'https://ejemplo/firma.png',
            'items' => [['producto_id' => self::RELOJ, 'cantidad' => 1, 'precio_unitario' => 200000]],
        ])->assertCreated();
        $orden = Orden::first();
        $orden->update(['estado' => 'listo_entrega']);

        $this->actingAs($v)->postJson("/api/ordenes/{$orden->id}/pagos", [
            'monto' => 200000, 'metodo' => 'efectivo', 'comprobante_url' => 'https://foto/c.jpg',
        ])->assertStatus(201);

        $this->assertSame('listo_entrega', $orden->fresh()->estado, 'nadie la ha entregado');
        $this->assertSame([3, 1], $this->stockReloj());
    }

    // ── Rutas de conductor por producto (fase D) ─────────────────────────────

    private function despachadora(): Usuario
    {
        return Usuario::create([
            'nombre' => 'Despacha', 'email' => 'd' . rand() . '@d.com', 'password' => 'x', 'rol' => 'supervisor',
            'acceso_despacho' => true, 'acceso_entregas' => true, 'firma_url' => 'x', 'created_at' => now(),
        ]);
    }

    public function test_la_cola_muestra_la_orden_del_taller_que_ya_tiene_algo_listo(): void
    {
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: false);
        $this->assertNotSame('listo_entrega', $orden->estado, 'el comedor sigue en el taller');

        $jefa = $this->despachadora();
        $cola = $this->actingAs($jefa)->getJson('/api/despacho/cola')->assertOk()->json();

        $this->assertCount(1, $cola);
        $this->assertSame($orden->id, $cola[0]['id']);
        // El número del menú cuenta lo mismo que la lista.
        $this->actingAs($jefa)->getJson('/api/despacho/cola/conteo')->assertOk()->assertExactJson(['total' => 1]);
        // Y dice qué se puede subir al camión y qué no.
        $items = collect($cola[0]['items'])->keyBy('id');
        $this->assertTrue($items[$this->reloj($orden)->id]['entregable']);
        $this->assertFalse($items[$this->mueble($orden)->id]['entregable']);
    }

    public function test_una_orden_del_taller_sin_nada_listo_no_sale_en_la_cola(): void
    {
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: true);
        $this->assertSame('en_produccion', $orden->fresh()->estado);

        $jefa = $this->despachadora();
        $this->actingAs($jefa)->getJson('/api/despacho/cola')->assertOk()->assertJsonCount(0);
        $this->actingAs($jefa)->getJson('/api/despacho/cola/conteo')->assertOk()->assertExactJson(['total' => 0]);
    }

    public function test_la_ruta_lleva_solo_lo_que_se_marco_y_el_conductor_entrega_eso(): void
    {
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: false);
        $jefa  = $this->despachadora();

        $ruta = $this->actingAs($jefa)->postJson('/api/despacho/rutas', [
            'nombre_ruta' => 'Norte', 'fecha_despacho' => now()->toDateString(), 'aunque_este_cerrado' => true,
        ])->assertStatus(201)->json();

        // El comedor no se puede subir: sigue en el taller.
        $this->actingAs($jefa)->postJson("/api/despacho/rutas/{$ruta['id']}/ordenes", [
            'orden_id' => $orden->id,
            'lineas'   => [['orden_item_id' => $this->mueble($orden)->id, 'cantidad' => 1]],
        ])->assertStatus(422);

        // El reloj sí.
        $agregada = $this->actingAs($jefa)->postJson("/api/despacho/rutas/{$ruta['id']}/ordenes", [
            'orden_id' => $orden->id,
            'lineas'   => [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]],
        ])->assertStatus(201)->json();
        $this->assertCount(1, $agregada['lineas']);
        $this->assertSame($this->reloj($orden)->id, $agregada['lineas'][0]['orden_item_id']);

        // La ruta sale con un conductor (se simula el envío: no hay camiones en la prueba).
        $conductor = Usuario::create(['nombre' => 'Conduce', 'email' => 'c@d.com', 'password' => 'x',
                                      'rol' => 'conductor', 'created_at' => now()]);
        DB::table('despachos')->where('id', $ruta['id'])->update(['estado' => 'en_ruta', 'conductor_id' => $conductor->id]);
        $entregaId = $agregada['id'];

        // El conductor no marca nada en particular: se entrega lo que se cargó.
        $this->actingAs($conductor)->post("/api/despacho/mis-entregas/{$entregaId}/pago", [
            'firma_omitida_motivo' => 'prueba', 'monto' => 0,
            'foto_producto' => UploadedFile::fake()->image('p.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($conductor)->patchJson("/api/despacho/mis-entregas/{$entregaId}/entregar")->assertOk();

        $orden->refresh();
        $this->assertSame(1, (int) $this->reloj($orden)->cantidad_entregada);
        $this->assertSame(0, (int) $this->mueble($orden)->cantidad_entregada);
        $this->assertSame('en_produccion', $orden->estado, 'el comedor sigue en el taller');
        $this->assertSame('completado', DB::table('despachos')->where('id', $ruta['id'])->value('estado'));

        // Y el saldo no se le exigió: le falta recibir el comedor.
        $this->assertSame(0, $orden->pagos()->count());
    }

    public function test_al_terminar_el_taller_la_orden_vuelve_a_la_cola_con_lo_que_falta(): void
    {
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: true);
        Produccion::query()->update(['estado' => 'listo']);
        $orden->update(['estado' => 'listo_entrega']);

        $jefa = $this->despachadora();
        $cola = $this->actingAs($jefa)->getJson('/api/despacho/cola')->assertOk()->json();
        $this->assertCount(1, $cola);
        $this->assertTrue($cola[0]['entrega']['parcial']);
        $this->actingAs($jefa)->getJson('/api/despacho/cola/conteo')->assertOk()->assertExactJson(['total' => 1]);
        $items = collect($cola[0]['items'])->keyBy('id');
        $this->assertSame(0, $items[$this->reloj($orden)->id]['pendiente_entregar']);
        $this->assertSame(1, $items[$this->mueble($orden)->id]['pendiente_entregar']);
    }

    // ── El vendedor da la orden por lista cuando le llega la mercancía ───────

    public function test_el_vendedor_con_permiso_marca_lista_su_orden_y_lo_fabricado_queda_entregable(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: true);
        $this->assertSame('pendiente', Produccion::first()->estado);

        // Le llegó el comedor del almacén: lo da por listo él mismo.
        $this->actingAs($v)->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'listo_entrega'])->assertOk();

        $orden->refresh();
        $this->assertSame('listo_entrega', $orden->estado);
        $this->assertSame('listo', Produccion::first()->estado, 'lo del taller se da por terminado');
        $this->assertTrue($this->mueble($orden)->fresh()->estaListoParaEntregar());
        $this->assertTrue($orden->laPuedeEntregarDirecto($v));
    }

    public function test_el_vendedor_no_puede_cambiar_otros_estados_ni_ordenes_ajenas(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);

        $this->actingAs($v)->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'cancelado'])->assertStatus(403);

        $otra = $this->vendedora();
        $this->actingAs($otra)->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'listo_entrega'])->assertStatus(403);
    }

    // ── Los papeles para imprimir ────────────────────────────────────────────

    public function test_la_orden_de_entrega_se_imprime_con_lo_que_falta(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: true);

        $r = $this->actingAs($v)->get("/api/ordenes/{$orden->id}/orden-entrega");
        $r->assertOk();
        $this->assertStringContainsString('application/pdf', $r->headers->get('content-type'));
    }

    public function test_la_orden_de_entrega_sale_con_el_texto_de_gestion(): void
    {
        (require base_path('database/migrations/2026_10_22_000001_crear_plantillas_documento.php'))->up();
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: true);

        // Lo que se guarda en Gestión → Documentos, con un dato de la orden.
        \App\Support\PlantillasDocumento::guardar('orden_entrega', [
            'titulo'             => 'REMISIÓN DE ENTREGA',
            'etiqueta_saldo'     => 'VALOR A PAGAR AL CONDUCTOR',
            'condiciones'        => "Revise el mueble antes de firmar.\nPedido {referencia} de {tienda}.",
            'firma_recibe'       => 'RECIBIDO',
            'firma_recibe_ayuda' => '',
            'firma_entrega'      => 'ENTREGÓ',
            'pie'                => 'Decasa Muebles',
            'renglones_blanco'   => 2,
        ], null);

        $datos = null;
        \Illuminate\Support\Facades\View::composer('pdf.orden_entrega', function ($vista) use (&$datos) { $datos = $vista->getData(); });
        $this->actingAs($v)->get("/api/ordenes/{$orden->id}/orden-entrega")->assertOk();

        $html = view('pdf.orden_entrega', $datos)->render();
        $this->assertStringContainsString('REMISIÓN DE ENTREGA', $html);
        $this->assertStringNotContainsString('ORDEN DE ENTREGA</h2>', $html);
        $this->assertStringContainsString('VALOR A PAGAR AL CONDUCTOR', $html);
        $this->assertStringContainsString('Pedido ' . e($orden->fresh()->referencia) . ' de ', $html);
        $this->assertStringContainsString('Decasa Muebles — ', $html);
        $this->assertStringNotContainsString('{referencia}', $html);
        // Los datos siguen saliendo de la orden.
        $this->assertStringContainsString(e(mb_strtoupper('Reloj')), mb_strtoupper($html));

        // Un texto que deja la hoja sin decir qué es no se guarda.
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        \App\Support\PlantillasDocumento::guardar('orden_entrega', ['titulo' => '', 'etiqueta_saldo' => 'x', 'firma_recibe' => 'x', 'firma_entrega' => 'x'], null);
    }

    public function test_la_hoja_de_ruta_se_imprime(): void
    {
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: false);
        $jefa  = $this->despachadora();

        $ruta = $this->actingAs($jefa)->postJson('/api/despacho/rutas', [
            'nombre_ruta' => 'Norte', 'fecha_despacho' => now()->toDateString(), 'aunque_este_cerrado' => true,
        ])->json();
        $this->actingAs($jefa)->postJson("/api/despacho/rutas/{$ruta['id']}/ordenes", [
            'orden_id' => $orden->id,
            'lineas'   => [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]],
        ])->assertStatus(201);

        $r = $this->actingAs($jefa)->get("/api/despacho/{$ruta['id']}/hoja-ruta");
        $r->assertOk();
        $this->assertStringContainsString('application/pdf', $r->headers->get('content-type'));

        // El vendedor, que no despacha, no la ve.
        $this->actingAs($this->vendedora())->get("/api/despacho/{$ruta['id']}/hoja-ruta")->assertStatus(403);
    }

    // ── Orden de entrega desde Despacho: solo lo listo (usuario, 2026-12-07) ──

    public function test_la_orden_de_entrega_sin_entrega_lleva_solo_lo_listo_y_lo_del_taller_queda_pendiente(): void
    {
        // Reloj de catálogo listo y comedor en el taller: antes la hoja decía los dos.
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: false);
        $jefa  = $this->despachadora();

        $h = $this->actingAs($jefa)->getJson("/api/ordenes/{$orden->id}/orden-entrega?formato=json")->assertOk()->json();

        $this->assertSame([$this->reloj($orden)->id], array_column($h['lineas'], 'id'));
        $this->assertTrue($h['parcial']);
        $this->assertFalse($h['sin_nada_listo']);
        $this->assertSame(200000.0, (float) $h['valor_entrega']);
        $this->assertCount(1, $h['pendientes']);
        $this->assertSame('en el taller', $h['pendientes'][0]['motivo']);
        $this->assertStringEndsWith('.pdf', $h['archivo']);

        // El descuento de la orden sale en la hoja: explica por qué los
        // renglones no suman el total del pedido.
        $orden->forceFill(['descuento_total' => 10000])->save();
        $datos = null;
        \Illuminate\Support\Facades\View::composer('pdf.orden_entrega', function ($vista) use (&$datos) { $datos = $vista->getData(); });
        $this->actingAs($jefa)->get("/api/ordenes/{$orden->id}/orden-entrega")->assertOk();
        $html = view('pdf.orden_entrega', $datos)->render();
        $this->assertStringContainsString('DESCUENTO DEL PEDIDO', $html);
        $this->assertStringContainsString('Queda pendiente para otra entrega', $html);
    }

    public function test_la_orden_de_entrega_con_lo_marcado_en_la_cola_y_no_deja_meter_lo_del_taller(): void
    {
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: false);
        $jefa  = $this->despachadora();
        $url   = "/api/ordenes/{$orden->id}/orden-entrega?formato=json&lineas=";

        $bien = json_encode([['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]]);
        $h = $this->actingAs($jefa)->getJson($url . urlencode($bien))->assertOk()->json();
        $this->assertSame([$this->reloj($orden)->id], array_column($h['lineas'], 'id'));

        // El comedor sigue en el taller: no se imprime como si fuera.
        $mal = json_encode([['orden_item_id' => $this->mueble($orden)->id, 'cantidad' => 1]]);
        $this->actingAs($jefa)->getJson($url . urlencode($mal))->assertStatus(422);

        // Y el PDF sale con lo mismo.
        $r = $this->actingAs($jefa)->get("/api/ordenes/{$orden->id}/orden-entrega?lineas=" . urlencode($bien));
        $r->assertOk();
        $this->assertStringContainsString('application/pdf', $r->headers->get('content-type'));
    }

    public function test_la_orden_de_entrega_de_una_ruta_lleva_lo_cargado_y_el_pdf_de_toda_la_ruta_sale(): void
    {
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: false);
        $jefa  = $this->despachadora();

        $ruta = $this->actingAs($jefa)->postJson('/api/despacho/rutas', [
            'nombre_ruta' => 'Norte', 'fecha_despacho' => '2026-12-24',
        ])->json();
        $parada = $this->actingAs($jefa)->postJson("/api/despacho/rutas/{$ruta['id']}/ordenes", [
            'orden_id' => $orden->id,
            'lineas'   => [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]],
        ])->assertStatus(201)->json();

        $h = $this->actingAs($jefa)->getJson("/api/ordenes/{$orden->id}/orden-entrega?formato=json&entrega={$parada['id']}")->assertOk()->json();
        $this->assertSame([$this->reloj($orden)->id], array_column($h['lineas'], 'id'));
        // La fecha es la del viaje, no la de hoy.
        $this->assertStringContainsString('24 de diciembre de 2026', $h['fecha']);

        $r = $this->actingAs($jefa)->get("/api/despacho/{$ruta['id']}/ordenes-entrega");
        $r->assertOk();
        $this->assertStringContainsString('application/pdf', $r->headers->get('content-type'));

        $this->actingAs($this->vendedora())->get("/api/despacho/{$ruta['id']}/ordenes-entrega")->assertStatus(403);
    }

    public function test_la_orden_de_entrega_avisa_cuando_nada_esta_listo(): void
    {
        $v = $this->vendedora();
        $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'anexo_foto_url' => 'https://ejemplo/anexo.png', 'declaracion_foto_url' => 'https://ejemplo/declaracion.png', 'anticipo_monto' => 0,
            'firma_url' => 'https://ejemplo/firma.png',
            'items' => [['nombre_custom' => 'Comedor a la medida', 'cantidad' => 1, 'precio_unitario' => 3000000]],
        ])->assertCreated();
        $orden = Orden::latest('id')->first();

        $h = $this->actingAs($v)->getJson("/api/ordenes/{$orden->id}/orden-entrega?formato=json")->assertOk()->json();
        $this->assertTrue($h['sin_nada_listo']);
        $this->assertCount(1, $h['lineas']);
    }

    // ── Fotos de lo entregado, una o más por producto ────────────────────────

    private const LAMPARA = 6;

    /** Vende un reloj y una lámpara (los dos de catálogo, listos hoy) y abre la entrega. */
    private function relojYLamparaParaEntregar(Usuario $v): array
    {
        DB::table('productos')->insert(['id' => self::LAMPARA, 'nombre' => 'Lámpara de pie']);
        DB::table('inventario')->insert(['producto_id' => self::LAMPARA, 'tienda_id' => 1, 'cantidad_disponible' => 2, 'cantidad_reservada' => 0]);

        $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'anexo_foto_url' => 'https://ejemplo/anexo.png', 'declaracion_foto_url' => 'https://ejemplo/declaracion.png', 'anticipo_monto' => 0,
            'firma_url' => 'https://ejemplo/firma.png',
            'items' => [
                ['producto_id' => self::RELOJ,   'cantidad' => 1, 'precio_unitario' => 100000],
                ['producto_id' => self::LAMPARA, 'cantidad' => 2, 'precio_unitario' => 100000],
            ],
        ])->assertCreated();
        $orden = Orden::latest('id')->first();
        // Pagada: así la entrega no pide cobro y la prueba mira solo las fotos.
        DB::table('pagos')->insert(['orden_id' => $orden->id, 'monto' => 300000, 'metodo' => 'efectivo', 'tipo' => 'anticipo', 'created_at' => now()]);

        $abrir = $this->actingAs($v)->postJson('/api/despacho/entrega-directa', ['orden_id' => $orden->id])->assertStatus(201);

        $reloj   = $orden->items()->where('producto_id', self::RELOJ)->first();
        $lampara = $orden->items()->where('producto_id', self::LAMPARA)->first();

        return [$orden, (int) $abrir->json('despacho_item_id'), $reloj, $lampara];
    }

    public function test_cada_producto_que_se_entrega_necesita_su_foto(): void
    {
        $v = $this->vendedora();
        [, $entregaId, $reloj] = $this->relojYLamparaParaEntregar($v);

        // Solo la del reloj: falta la de la lámpara, y lo dice por nombre.
        $r = $this->actingAs($v)->post("/api/despacho/mis-entregas/{$entregaId}/pago", [
            'firma_omitida_motivo' => 'prueba', 'monto' => 0,
            'fotos_producto' => [$reloj->id => [UploadedFile::fake()->image('r.jpg')]],
        ], ['Accept' => 'application/json']);

        $r->assertStatus(422);
        $this->assertStringContainsString('Lámpara de pie', $r->json('message'));
    }

    public function test_varias_fotos_por_producto_quedan_guardadas_con_su_producto(): void
    {
        $v = $this->vendedora();
        [$orden, $entregaId, $reloj, $lampara] = $this->relojYLamparaParaEntregar($v);

        $this->actingAs($v)->post("/api/despacho/mis-entregas/{$entregaId}/pago", [
            'firma_omitida_motivo' => 'prueba', 'monto' => 0,
            'fotos_producto' => [
                $reloj->id   => [UploadedFile::fake()->image('r.jpg')],
                $lampara->id => [UploadedFile::fake()->image('l1.jpg'), UploadedFile::fake()->image('l2.jpg')],
            ],
        ], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($v)->patchJson("/api/despacho/mis-entregas/{$entregaId}/entregar")->assertOk();

        $item = DespachoItem::find($entregaId);
        $this->assertCount(3, $item->fotos_producto);
        $this->assertSame([$reloj->id, $lampara->id, $lampara->id], array_column($item->fotos_producto, 'orden_item_id'));
        // La primera queda como "la" foto, para lo que ya la usaba.
        $this->assertSame($item->fotos_producto[0]['url'], $item->foto_producto);
        $this->assertSame('entregado', $item->estado);
    }

    // ── Videos cortos (usuario, 2026-12-03) ─────────────────────────────────
    // El celular sube el video directo a Cloudinary y manda el enlace: vale
    // como la foto del producto o el comprobante del pago.

    private const VIDEO = 'https://res.cloudinary.com/decasa/video/upload/v1/decasa/entregas/abc.mp4';

    public function test_un_video_vale_como_la_foto_del_producto(): void
    {
        $v = $this->vendedora();
        [, $entregaId, $reloj, $lampara] = $this->relojYLamparaParaEntregar($v);
        config(['services.cloudinary.cloud_name' => 'decasa']);

        $this->actingAs($v)->post("/api/despacho/mis-entregas/{$entregaId}/pago", [
            'firma_omitida_motivo' => 'prueba', 'monto' => 0,
            'fotos_producto'  => [$reloj->id => [UploadedFile::fake()->image('r.jpg')]],
            'videos_producto' => [$lampara->id => [self::VIDEO]],
        ], ['Accept' => 'application/json'])->assertOk();

        $item = DespachoItem::find($entregaId);
        $this->assertSame(
            [['orden_item_id' => $lampara->id, 'url' => self::VIDEO]],
            array_values(array_filter($item->fotos_producto, fn ($f) => $f['orden_item_id'] === $lampara->id)),
        );
    }

    public function test_un_enlace_que_no_es_un_video_nuestro_no_cuenta(): void
    {
        $v = $this->vendedora();
        [, $entregaId, $reloj, $lampara] = $this->relojYLamparaParaEntregar($v);
        config(['services.cloudinary.cloud_name' => 'decasa']);

        foreach (['https://otro-sitio.com/video.mp4', 'https://res.cloudinary.com/otra-cuenta/video/upload/v1/x.mp4',
                  'https://res.cloudinary.com/decasa/image/upload/v1/x.jpg'] as $enlace) {
            $r = $this->actingAs($v)->post("/api/despacho/mis-entregas/{$entregaId}/pago", [
                'firma_omitida_motivo' => 'prueba', 'monto' => 0,
                'fotos_producto'  => [$reloj->id => [UploadedFile::fake()->image('r.jpg')]],
                'videos_producto' => [$lampara->id => [$enlace]],
            ], ['Accept' => 'application/json']);
            $r->assertStatus(422);
            $this->assertStringContainsString('Lámpara de pie', $r->json('message'));
        }
    }

    public function test_un_video_vale_como_comprobante_de_su_pago(): void
    {
        $v     = $this->vendedora();
        $orden = $this->ordenLista($v);
        $entregaId = $this->actingAs($v)->postJson('/api/despacho/entrega-directa', ['orden_id' => $orden->id])
            ->assertStatus(201)->json('despacho_item_id');
        config(['services.cloudinary.cloud_name' => 'decasa']);

        $this->actingAs($v)->post("/api/despacho/mis-entregas/{$entregaId}/pago", [
            'firma_omitida_motivo' => 'prueba',
            'pagos'  => json_encode([['monto' => 1600000, 'metodo' => 'tarjeta'], ['monto' => 1600000, 'metodo' => 'transferencia']]),
            'monto'  => 3200000,
            'metodo' => 'varios',
            'foto_producto' => UploadedFile::fake()->image('p.jpg'),
            'fotos_pago_por_pago'  => [0 => [UploadedFile::fake()->image('voucher.jpg')]],
            'videos_pago_por_pago' => [1 => [self::VIDEO]],
        ], ['Accept' => 'application/json'])->assertOk();

        $pagos = $orden->pagos()->orderBy('id')->get();
        $this->assertSame([self::VIDEO], $pagos[1]->comprobante_fotos);
        $this->assertSame(self::VIDEO, $pagos[1]->comprobante_url);
    }

    public function test_en_una_entrega_parcial_solo_se_piden_las_fotos_de_lo_que_va_hoy(): void
    {
        $v = $this->vendedora();
        [, $entregaId, $reloj] = $this->relojYLamparaParaEntregar($v);

        // Hoy solo va el reloj: con su foto basta.
        $this->actingAs($v)->post("/api/despacho/mis-entregas/{$entregaId}/pago", [
            'firma_omitida_motivo' => 'prueba', 'monto' => 0,
            'lineas' => json_encode([['orden_item_id' => $reloj->id, 'cantidad' => 1]]),
            'fotos_producto' => [$reloj->id => [UploadedFile::fake()->image('r.jpg')]],
        ], ['Accept' => 'application/json'])->assertOk();
    }

    public function test_no_se_aceptan_fotos_de_un_producto_que_no_va_en_la_entrega(): void
    {
        $v = $this->vendedora();
        [, $entregaId, $reloj, $lampara] = $this->relojYLamparaParaEntregar($v);

        $this->actingAs($v)->post("/api/despacho/mis-entregas/{$entregaId}/pago", [
            'firma_omitida_motivo' => 'prueba', 'monto' => 0,
            'lineas' => json_encode([['orden_item_id' => $reloj->id, 'cantidad' => 1]]),
            'fotos_producto' => [
                $reloj->id   => [UploadedFile::fake()->image('r.jpg')],
                $lampara->id => [UploadedFile::fake()->image('l.jpg')],
            ],
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }

    // ── Deshacer una entrega hecha por error ─────────────────────────────────

    private function deshacer(Usuario $quien, int $entregaId, string $motivo = 'Entregué la orden que no era')
    {
        return $this->actingAs($quien)->postJson("/api/despacho/entregas/{$entregaId}/deshacer", ['motivo' => $motivo]);
    }

    public function test_quien_hizo_una_entrega_parcial_la_puede_deshacer(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);
        $this->entregar($v, $orden, [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]])->assertOk();
        $entregaId = DespachoItem::where('orden_id', $orden->id)->value('id');
        $this->assertSame([2, 0], $this->stockReloj(), 'el reloj salió');

        $this->deshacer($v, $entregaId)->assertOk();

        $orden->refresh();
        $this->assertSame([3, 1], $this->stockReloj(), 'volvió y quedó apartado otra vez para la orden');
        $this->assertSame(0, (int) $this->reloj($orden)->cantidad_entregada);
        $this->assertSame('en_produccion', $orden->estado, 'el comedor sigue en el taller');
        $this->assertSame(0, DespachoItem::where('orden_id', $orden->id)->count());
        // Y queda escrito por qué.
        $this->assertTrue(\App\Models\OrdenEdicion::where('orden_id', $orden->id)->get()
            ->contains(fn ($e) => collect($e->cambios)->contains('label', 'Entrega deshecha')));
    }

    public function test_una_entrega_completa_deshecha_deja_la_orden_lista_para_entregar(): void
    {
        $v = $this->vendedora();
        $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'anexo_foto_url' => 'https://ejemplo/anexo.png', 'declaracion_foto_url' => 'https://ejemplo/declaracion.png', 'anticipo_monto' => 0,
            'firma_url' => 'https://ejemplo/firma.png',
            'items' => [['producto_id' => self::RELOJ, 'cantidad' => 2, 'precio_unitario' => 200000, 'llevar_ahora' => true]],
        ])->assertCreated();
        $orden = Orden::latest('id')->first();
        $this->assertSame('entregado', $orden->estado);
        $this->assertSame([1, 0], $this->stockReloj());

        $this->deshacer($this->supervisora(), DespachoItem::where('orden_id', $orden->id)->value('id'))->assertOk();

        $this->assertSame('listo_entrega', $orden->fresh()->estado, 'no "pendiente de anticipo": ya estaba lista');
        $this->assertSame([3, 2], $this->stockReloj());
    }

    public function test_otro_vendedor_no_la_puede_deshacer(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);
        $this->entregar($v, $orden, [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]])->assertOk();

        $this->deshacer($this->vendedora(), DespachoItem::where('orden_id', $orden->id)->value('id'))->assertStatus(403);
        $this->assertSame([2, 0], $this->stockReloj(), 'nada cambió');
    }

    public function test_pasado_un_dia_solo_el_supervisor_la_deshace(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);
        $this->entregar($v, $orden, [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]])->assertOk();
        $entregaId = DespachoItem::where('orden_id', $orden->id)->value('id');

        $this->travel(25)->hours();
        $this->deshacer($v, $entregaId)->assertStatus(403);
        $this->deshacer($this->supervisora(), $entregaId)->assertOk();
    }

    public function test_en_una_ruta_se_deshace_solo_esa_parada(): void
    {
        $jefa = $this->despachadora();
        $una  = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: false);
        $otra = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: false);

        $ruta = $this->actingAs($jefa)->postJson('/api/despacho/rutas', [
            'nombre_ruta' => 'Norte', 'fecha_despacho' => now()->toDateString(), 'aunque_este_cerrado' => true,
        ])->assertStatus(201)->json();
        $paradas = [];
        foreach ([$una, $otra] as $o) {
            $paradas[] = $this->actingAs($jefa)->postJson("/api/despacho/rutas/{$ruta['id']}/ordenes", [
                'orden_id' => $o->id,
                'lineas'   => [['orden_item_id' => $this->reloj($o)->id, 'cantidad' => 1]],
            ])->assertStatus(201)->json('id');
        }
        $conductor = Usuario::create(['nombre' => 'Conduce', 'email' => 'c@d.com', 'password' => 'x', 'rol' => 'conductor', 'created_at' => now()]);
        DB::table('despachos')->where('id', $ruta['id'])->update(['estado' => 'en_ruta', 'conductor_id' => $conductor->id]);
        foreach ($paradas as $p) {
            $this->actingAs($conductor)->post("/api/despacho/mis-entregas/{$p}/pago", [
                'firma_omitida_motivo' => 'prueba', 'monto' => 0, 'foto_producto' => UploadedFile::fake()->image('p.jpg'),
            ], ['Accept' => 'application/json'])->assertOk();
            $this->actingAs($conductor)->patchJson("/api/despacho/mis-entregas/{$p}/entregar")->assertOk();
        }

        // El conductor se equivocó en la primera: él mismo la deshace.
        $this->deshacer($conductor, $paradas[0])->assertOk();

        $this->assertNotNull(DB::table('despachos')->where('id', $ruta['id'])->first(), 'la ruta sigue: tiene la otra parada');
        $this->assertSame(1, DespachoItem::where('despacho_id', $ruta['id'])->count());
        $this->assertSame(0, (int) $this->reloj($una->fresh())->cantidad_entregada);
        $this->assertSame(1, (int) $this->reloj($otra->fresh())->cantidad_entregada, 'la otra entrega no se toca');
    }

    /**
     * Orden #4348: la modular salió en la ruta #128 y la mesa seguía en el
     * taller. El conductor entregó la modular, pero la ruta siguió en curso
     * por otra parada; cuando la mesa quedó lista, la orden no salía ni en la
     * cola ni con "Entregar ahora": la parada ya entregada la tenía tomada.
     */
    public function test_la_parada_ya_entregada_no_retiene_la_orden_mientras_la_ruta_sigue(): void
    {
        $jefa  = $this->despachadora();
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: false);
        $otra  = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: false);

        $ruta = $this->actingAs($jefa)->postJson('/api/despacho/rutas', [
            'nombre_ruta' => 'Norte', 'fecha_despacho' => now()->toDateString(), 'aunque_este_cerrado' => true,
        ])->assertStatus(201)->json();
        $paradas = [];
        foreach ([$orden, $otra] as $o) {
            $paradas[] = $this->actingAs($jefa)->postJson("/api/despacho/rutas/{$ruta['id']}/ordenes", [
                'orden_id' => $o->id,
                'lineas'   => [['orden_item_id' => $this->reloj($o)->id, 'cantidad' => 1]],
            ])->assertStatus(201)->json('id');
        }
        $conductor = Usuario::create(['nombre' => 'Conduce', 'email' => 'c@d.com', 'password' => 'x', 'rol' => 'conductor', 'created_at' => now()]);
        DB::table('despachos')->where('id', $ruta['id'])->update(['estado' => 'en_ruta', 'conductor_id' => $conductor->id]);

        // Solo la primera parada: la otra sigue pendiente y la ruta, en curso.
        $this->actingAs($conductor)->post("/api/despacho/mis-entregas/{$paradas[0]}/pago", [
            'firma_omitida_motivo' => 'prueba', 'monto' => 0, 'foto_producto' => UploadedFile::fake()->image('p.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($conductor)->patchJson("/api/despacho/mis-entregas/{$paradas[0]}/entregar")->assertOk();
        $this->assertSame('en_ruta', DB::table('despachos')->where('id', $ruta['id'])->value('estado'));

        // El taller termina el mueble.
        Produccion::whereIn('orden_item_id', [$this->mueble($orden)->id])->update(['estado' => 'listo']);
        $orden->update(['estado' => 'listo_entrega']);

        // Vuelve a la cola con lo que falta (la otra orden sigue en el camión).
        $cola = $this->actingAs($jefa)->getJson('/api/despacho/cola')->assertOk()->json();
        $this->assertSame([$orden->id], array_column($cola, 'id'));
        $this->actingAs($jefa)->getJson('/api/despacho/cola/conteo')->assertOk()->assertExactJson(['total' => 1]);
        $this->assertFalse($orden->fresh()->tieneDespachoActivo());
        $this->assertTrue($otra->fresh()->tieneDespachoActivo(), 'la parada pendiente sí la retiene');

        // Y se puede entregar directo, o subir a otra ruta.
        $this->actingAs($jefa)->postJson('/api/despacho/entrega-directa', ['orden_id' => $orden->id])->assertSuccessful();
    }

    public function test_la_orden_con_parada_entregada_se_puede_subir_a_otra_ruta(): void
    {
        $jefa  = $this->despachadora();
        $orden = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: false);
        $otra  = $this->venderRelojYMueble($this->vendedora(), relojSeLoLleva: false);

        $ruta = $this->actingAs($jefa)->postJson('/api/despacho/rutas', [
            'nombre_ruta' => 'Norte', 'fecha_despacho' => now()->toDateString(), 'aunque_este_cerrado' => true,
        ])->assertStatus(201)->json();
        $paradas = [];
        foreach ([$orden, $otra] as $o) {
            $paradas[] = $this->actingAs($jefa)->postJson("/api/despacho/rutas/{$ruta['id']}/ordenes", [
                'orden_id' => $o->id,
                'lineas'   => [['orden_item_id' => $this->reloj($o)->id, 'cantidad' => 1]],
            ])->assertStatus(201)->json('id');
        }
        $conductor = Usuario::create(['nombre' => 'Conduce', 'email' => 'c@d.com', 'password' => 'x', 'rol' => 'conductor', 'created_at' => now()]);
        DB::table('despachos')->where('id', $ruta['id'])->update(['estado' => 'en_ruta', 'conductor_id' => $conductor->id]);
        $this->actingAs($conductor)->post("/api/despacho/mis-entregas/{$paradas[0]}/pago", [
            'firma_omitida_motivo' => 'prueba', 'monto' => 0, 'foto_producto' => UploadedFile::fake()->image('p.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($conductor)->patchJson("/api/despacho/mis-entregas/{$paradas[0]}/entregar")->assertOk();

        Produccion::whereIn('orden_item_id', [$this->mueble($orden)->id])->update(['estado' => 'listo']);
        $orden->update(['estado' => 'listo_entrega']);

        $nueva = $this->actingAs($jefa)->postJson('/api/despacho/rutas', [
            'nombre_ruta' => 'Sur', 'fecha_despacho' => now()->toDateString(), 'aunque_este_cerrado' => true,
        ])->assertStatus(201)->json();
        $this->actingAs($jefa)->postJson("/api/despacho/rutas/{$nueva['id']}/ordenes", [
            'orden_id' => $orden->id,
        ])->assertStatus(201);
        // La que sigue pendiente en el camión no se puede repetir.
        $this->actingAs($jefa)->postJson("/api/despacho/rutas/{$nueva['id']}/ordenes", [
            'orden_id' => $otra->id,
        ])->assertStatus(422);
    }

    public function test_el_historial_dice_a_quien_le_sale_el_boton(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);
        $this->entregar($v, $orden, [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]])->assertOk();

        $this->assertTrue($this->actingAs($v)->getJson("/api/despacho/entregas-de/{$orden->id}")->json('0.puede_deshacer'));
        $this->assertTrue($this->actingAs($this->supervisora())->getJson("/api/despacho/entregas-de/{$orden->id}")->json('0.puede_deshacer'));
    }

    // ── "Lo recoge en la tienda" (usuario, 2026-11-28) ───────────────────────

    /** Vende un reloj que el cliente queda de ir a recoger. */
    private function venderRelojQueRecoge(Usuario $v, bool $recoge = true): Orden
    {
        $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'anexo_foto_url' => 'https://ejemplo/anexo.png', 'anticipo_monto' => 0,
            'firma_url' => 'https://ejemplo/firma.png', 'recoge_en_tienda' => $recoge,
            'items' => [['producto_id' => self::RELOJ, 'cantidad' => 1, 'precio_unitario' => 200000]],
        ])->assertCreated();

        return Orden::latest('id')->first();
    }

    public function test_lo_que_recoge_en_la_tienda_no_entra_a_la_cola_del_camion(): void
    {
        $orden = $this->venderRelojQueRecoge($this->vendedora());
        $this->assertTrue($orden->recoge_en_tienda);
        // No se entregó al vender: queda apartado hasta que vaya por él.
        $this->assertSame([3, 1], $this->stockReloj());

        $orden->update(['estado' => 'listo_entrega']);
        $jefa = $this->despachadora();
        $this->actingAs($jefa)->getJson('/api/despacho/cola')->assertOk()->assertJsonCount(0);
        $this->actingAs($jefa)->getJson('/api/despacho/cola/conteo')->assertOk()->assertExactJson(['total' => 0]);
    }

    public function test_cuando_llega_el_cliente_se_entrega_desde_la_tienda(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojQueRecoge($v);

        $this->entregar($v, $orden, null, ['monto' => 200000, 'metodo' => 'efectivo'])->assertOk();

        $this->assertSame('entregado', $orden->fresh()->estado);
        $this->assertSame([2, 0], $this->stockReloj());
    }

    public function test_con_algo_para_fabricar_la_marca_no_se_guarda(): void
    {
        $v = $this->vendedora();
        $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'anexo_foto_url' => 'https://ejemplo/anexo.png', 'declaracion_foto_url' => 'https://ejemplo/declaracion.png', 'anticipo_monto' => 0,
            'firma_url' => 'https://ejemplo/firma.png', 'recoge_en_tienda' => true,
            'items' => [
                ['producto_id' => self::RELOJ, 'cantidad' => 1, 'precio_unitario' => 200000],
                ['nombre_custom' => 'Comedor a la medida', 'cantidad' => 1, 'precio_unitario' => 3000000],
            ],
        ])->assertCreated();

        $this->assertFalse(Orden::latest('id')->first()->recoge_en_tienda);
    }

    public function test_desde_el_detalle_se_marca_y_se_desmarca(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojQueRecoge($v, recoge: false);
        $orden->update(['estado' => 'listo_entrega']);
        $jefa  = $this->despachadora();
        $this->actingAs($jefa)->getJson('/api/despacho/cola')->assertOk()->assertJsonCount(1);

        $this->actingAs($v)->getJson("/api/ordenes/{$orden->id}")->assertOk()
            ->assertJsonPath('recoge_en_tienda', false)
            ->assertJsonPath('recoge_en_tienda_no_se_puede', null);

        $this->actingAs($v)->patchJson("/api/ordenes/{$orden->id}/recoge-en-tienda", ['recoge' => true])
            ->assertOk()->assertJsonPath('recoge_en_tienda', true);
        $this->actingAs($jefa)->getJson('/api/despacho/cola')->assertOk()->assertJsonCount(0);

        $this->actingAs($v)->patchJson("/api/ordenes/{$orden->id}/recoge-en-tienda", ['recoge' => false])
            ->assertOk()->assertJsonPath('recoge_en_tienda', false);
        $this->actingAs($jefa)->getJson('/api/despacho/cola')->assertOk()->assertJsonCount(1);
    }

    public function test_no_se_marca_si_algo_pasa_por_el_taller_o_ya_va_en_ruta(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);
        $this->actingAs($v)->patchJson("/api/ordenes/{$orden->id}/recoge-en-tienda", ['recoge' => true])
            ->assertStatus(422)->assertJsonFragment(['message' => '"Comedor a la medida" pasa por el taller: lo que se fabrica sale de allá y lo lleva el camión.']);

        $otra = $this->venderRelojQueRecoge($v, recoge: false);
        $this->actingAs($v)->postJson('/api/despacho/entrega-directa', ['orden_id' => $otra->id])->assertStatus(201);
        $this->actingAs($v)->patchJson("/api/ordenes/{$otra->id}/recoge-en-tienda", ['recoge' => true])->assertStatus(422);
    }

    public function test_quien_no_puede_editar_la_orden_no_la_marca(): void
    {
        $orden = $this->venderRelojQueRecoge($this->vendedora(), recoge: false);
        $ajena = Usuario::create([
            'nombre' => 'Otra', 'email' => 'o' . rand() . '@d.com', 'password' => 'x', 'rol' => 'vendedor',
            'tienda_default_id' => 99, 've_todas_ordenes' => false, 'created_at' => now(),
        ]);
        $this->actingAs($ajena)->patchJson("/api/ordenes/{$orden->id}/recoge-en-tienda", ['recoge' => true])->assertStatus(403);
    }

    // ── Flete por viaje (usuario, 2026-12-10) ────────────────────────────────
    // El flete de Nueva orden cubre el primer viaje; desde el segundo, cada
    // viaje en camión cobra el suyo. Lo escribe Despacho, se suma al entregar
    // y no es venta.

    /** Vende reloj + comedor con flete de $100.000. Total: $3.300.000. */
    private function venderConFlete(Usuario $v, bool $relojSeLoLleva): Orden
    {
        $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'anexo_foto_url' => 'https://ejemplo/anexo.png', 'declaracion_foto_url' => 'https://ejemplo/declaracion.png', 'anticipo_monto' => 0,
            'firma_url' => 'https://ejemplo/firma.png',
            'costo_envio' => 100000,
            'items' => [
                ['producto_id' => self::RELOJ, 'cantidad' => 1, 'precio_unitario' => 200000, 'llevar_ahora' => $relojSeLoLleva],
                ['nombre_custom' => 'Comedor a la medida', 'cantidad' => 1, 'precio_unitario' => 3000000],
            ],
        ])->assertCreated();

        return Orden::latest('id')->first();
    }

    /** Una ruta con la orden, ya en camino con su conductor. Devuelve la parada. */
    private function rutaConLaOrden(Usuario $jefa, Usuario $conductor, Orden $orden, array $extra = []): array
    {
        $ruta = $this->actingAs($jefa)->postJson('/api/despacho/rutas', [
            'nombre_ruta' => 'Norte', 'fecha_despacho' => now()->toDateString(), 'aunque_este_cerrado' => true,
        ])->assertStatus(201)->json();

        $parada = $this->actingAs($jefa)->postJson("/api/despacho/rutas/{$ruta['id']}/ordenes", ['orden_id' => $orden->id] + $extra)
            ->assertStatus(201)->json();

        DB::table('despachos')->where('id', $ruta['id'])->update(['estado' => 'en_ruta', 'conductor_id' => $conductor->id]);

        return $parada;
    }

    private function conductor(): Usuario
    {
        return Usuario::create(['nombre' => 'Conduce', 'email' => 'c' . rand() . '@d.com', 'password' => 'x',
                                'rol' => 'conductor', 'created_at' => now()]);
    }

    public function test_el_segundo_viaje_cobra_su_flete_y_deshacerlo_lo_quita(): void
    {
        $orden     = $this->venderConFlete($this->vendedora(), relojSeLoLleva: false);
        $jefa      = $this->despachadora();
        $conductor = $this->conductor();
        $this->assertEquals(3300000, (float) $orden->valor_total);

        // Primer viaje: el reloj. Lo cubre el flete de Nueva orden, aunque
        // Despacho escriba otro.
        $primera = $this->rutaConLaOrden($jefa, $conductor, $orden, [
            'lineas' => [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]],
            'flete'  => 50000,
        ]);
        $this->assertEquals(0, (float) DespachoItem::find($primera['id'])->flete);
        $this->actingAs($conductor)->post("/api/despacho/mis-entregas/{$primera['id']}/pago", [
            'firma_omitida_motivo' => 'prueba', 'monto' => 0,
            'foto_producto' => UploadedFile::fake()->image('p.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($conductor)->patchJson("/api/despacho/mis-entregas/{$primera['id']}/entregar")->assertOk();
        $this->assertEquals(100000, (float) $orden->fresh()->costo_envio);

        // El taller termina el comedor: la cola sugiere el flete de la orden.
        Produccion::query()->update(['estado' => 'listo']);
        $orden->update(['estado' => 'listo_entrega']);
        $cola = $this->actingAs($jefa)->getJson('/api/despacho/cola')->assertOk()->json();
        $this->assertEquals(100000, $cola[0]['flete_sugerido']);

        // Segundo viaje: sin escribir nada arranca con el de la orden, y
        // Despacho lo cambia a $70.000.
        $segunda = $this->rutaConLaOrden($jefa, $conductor, $orden);
        $this->assertEquals(100000, (float) DespachoItem::find($segunda['id'])->flete);
        $this->actingAs($jefa)->patchJson("/api/despacho/entregas/{$segunda['id']}/flete", ['flete' => 70000])->assertOk();

        // El conductor ve el saldo con el flete del viaje; la orden todavía no lo tiene.
        $vista = $this->actingAs($conductor)->getJson("/api/despacho/mis-entregas/{$segunda['id']}")->assertOk()->json();
        $this->assertEquals(70000, $vista['flete_sin_cobrar']);
        $this->assertEquals(3370000, $vista['orden']['saldo_pendiente']);
        $this->assertEquals(3300000, (float) $orden->fresh()->valor_total);

        // Es la última: sin el flete del viaje, no alcanza.
        $cobrar = fn ($monto) => $this->actingAs($conductor)->post("/api/despacho/mis-entregas/{$segunda['id']}/pago", [
            'firma_omitida_motivo' => 'prueba', 'monto' => $monto, 'metodo' => 'efectivo',
            'foto_producto' => UploadedFile::fake()->image('p.jpg'), 'foto_pago' => UploadedFile::fake()->image('c.jpg'),
        ], ['Accept' => 'application/json']);
        $this->assertGreaterThanOrEqual(400, $cobrar(3400000)->status(), 'no se cobra más del saldo');
        $cobrar(3370000)->assertOk();
        $this->actingAs($conductor)->patchJson("/api/despacho/mis-entregas/{$segunda['id']}/entregar")->assertOk();

        // Quedó en la orden como flete: se cobra, pero no es venta.
        $orden->refresh();
        $this->assertEquals(170000, (float) $orden->costo_envio);
        $this->assertEquals(3370000, (float) $orden->valor_total);
        $this->assertEquals(3200000, $orden->valorSinEnvio());
        $this->assertEqualsWithDelta(0, $orden->saldoPendiente(), 0.01);
        $this->assertSame('entregado', $orden->estado);

        // Ya entregada, su flete no se cambia.
        $this->actingAs($jefa)->patchJson("/api/despacho/entregas/{$segunda['id']}/flete", ['flete' => 0])->assertStatus(422);

        // Deshacer el viaje le quita a la orden su flete.
        $this->actingAs($this->supervisora())->postJson("/api/despacho/entregas/{$segunda['id']}/deshacer", ['motivo' => 'Se marcó la orden que no era'])->assertOk();
        $orden->refresh();
        $this->assertEquals(100000, (float) $orden->costo_envio);
        $this->assertEquals(3300000, (float) $orden->valor_total);
    }

    public function test_lo_que_se_llevo_de_la_tienda_no_cuenta_como_viaje(): void
    {
        // El reloj salió del mostrador al vender: el comedor es el primer
        // viaje en camión, y ese lo cubre el flete de Nueva orden.
        $orden = $this->venderConFlete($this->vendedora(), relojSeLoLleva: true);
        Produccion::query()->update(['estado' => 'listo']);
        $orden->update(['estado' => 'listo_entrega']);

        $jefa = $this->despachadora();
        $cola = $this->actingAs($jefa)->getJson('/api/despacho/cola')->assertOk()->json();
        $this->assertEquals(0, $cola[0]['flete_sugerido']);

        $parada = $this->rutaConLaOrden($jefa, $this->conductor(), $orden);
        $this->assertEquals(0, (float) DespachoItem::find($parada['id'])->flete);
    }

    public function test_el_primer_viaje_no_acepta_flete_aparte(): void
    {
        $orden  = $this->venderConFlete($this->vendedora(), relojSeLoLleva: false);
        $jefa   = $this->despachadora();
        $parada = $this->rutaConLaOrden($jefa, $this->conductor(), $orden, [
            'lineas' => [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]],
        ]);

        $this->actingAs($jefa)->patchJson("/api/despacho/entregas/{$parada['id']}/flete", ['flete' => 50000])->assertStatus(422);
    }

    // ── La nota de cada parada ───────────────────────────────────────────────

    public function test_la_nota_viaja_con_su_parada_y_el_conductor_la_lee(): void
    {
        $orden     = $this->venderConFlete($this->vendedora(), relojSeLoLleva: false);
        $jefa      = $this->despachadora();
        $conductor = $this->conductor();

        $parada = $this->rutaConLaOrden($jefa, $conductor, $orden, [
            'lineas' => [['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]],
            'nota'   => 'Llegar después de las 11',
        ]);
        $this->assertSame('Llegar después de las 11', DespachoItem::find($parada['id'])->nota);

        $mias = $this->actingAs($conductor)->getJson('/api/despacho/mis-entregas')->assertOk()->json();
        $this->assertSame('Llegar después de las 11', $mias[0]['nota']);
        // El comedor sigue en el taller: hoy no se le cobra el saldo.
        $this->assertTrue($mias[0]['es_parcial']);

        $this->actingAs($conductor)->getJson("/api/despacho/mis-entregas/{$parada['id']}")
            ->assertOk()->assertJsonPath('nota', 'Llegar después de las 11');

        // Y sale en la hoja de ruta que se lleva impresa.
        $despachoId = DespachoItem::find($parada['id'])->despacho_id;
        $this->actingAs($conductor)->get("/api/despacho/{$despachoId}/hoja-ruta")->assertOk();
        set_time_limit(0);
    }

    public function test_al_asignar_directo_cada_orden_se_va_con_su_nota(): void
    {
        Schema::create('camiones', function (Blueprint $t) {
            $t->id(); $t->string('nombre')->nullable(); $t->string('placa')->nullable();
            $t->unsignedBigInteger('conductor_id')->nullable(); $t->boolean('activo')->default(true);
        });
        $orden     = $this->venderConFlete($this->vendedora(), relojSeLoLleva: false);
        $conductor = $this->conductor();
        $conductor->forceFill(['activo' => true])->save();
        $camion    = DB::table('camiones')->insertGetId(['nombre' => 'Turbo', 'conductor_id' => $conductor->id]);

        $this->actingAs($this->despachadora())->postJson('/api/despacho/asignar', [
            'camion_id' => $camion, 'fecha_despacho' => now()->toDateString(), 'aunque_este_cerrado' => true,
            'ordenes' => [['orden_id' => $orden->id, 'posicion' => 1, 'nota' => 'Pagó con tarjeta, no cobrar']],
        ])->assertStatus(201);

        $this->assertSame('Pagó con tarjeta, no cobrar', DespachoItem::where('orden_id', $orden->id)->value('nota'));
    }

    public function test_cambiar_la_nota_con_la_ruta_enviada_le_avisa_al_conductor(): void
    {
        $orden     = $this->venderConFlete($this->vendedora(), relojSeLoLleva: false);
        $jefa      = $this->despachadora();
        $conductor = $this->conductor();
        $parada    = $this->rutaConLaOrden($jefa, $conductor, $orden);
        $url       = "/api/despacho/entregas/{$parada['id']}/nota";
        $avisos    = fn () => DB::table('notificaciones')->where('usuario_id', $conductor->id)->where('titulo', 'like', '%nota%')->count();

        $this->actingAs($jefa)->patchJson($url, ['nota' => '  La señora llega a las 11  '])
            ->assertOk()->assertJsonPath('nota', 'La señora llega a las 11');
        $this->assertSame(1, $avisos());

        // Guardar lo mismo no vuelve a avisar.
        $this->actingAs($jefa)->patchJson($url, ['nota' => 'La señora llega a las 11'])->assertOk();
        $this->assertSame(1, $avisos());

        // Vacía = quitarla, y también se avisa: si no, sigue esperando hasta las 11.
        $this->actingAs($jefa)->patchJson($url, ['nota' => ''])->assertOk()->assertJsonPath('nota', null);
        $this->assertNull(DespachoItem::find($parada['id'])->nota);
        $this->assertSame(2, $avisos());

        $this->actingAs($jefa)->patchJson($url, ['nota' => str_repeat('a', 501)])->assertStatus(422);
        // Solo quien maneja Despacho.
        $this->actingAs($conductor)->patchJson($url, ['nota' => 'x'])->assertStatus(403);
    }

    public function test_en_borrador_la_nota_no_avisa_y_entregada_ya_no_se_cambia(): void
    {
        $orden = $this->venderConFlete($this->vendedora(), relojSeLoLleva: false);
        $jefa  = $this->despachadora();
        $ruta  = $this->actingAs($jefa)->postJson('/api/despacho/rutas', [
            'nombre_ruta' => 'Norte', 'fecha_despacho' => now()->toDateString(), 'aunque_este_cerrado' => true,
        ])->assertStatus(201)->json();
        $parada = $this->actingAs($jefa)->postJson("/api/despacho/rutas/{$ruta['id']}/ordenes", ['orden_id' => $orden->id])
            ->assertStatus(201)->json();
        $url = "/api/despacho/entregas/{$parada['id']}/nota";

        $antes = DB::table('notificaciones')->count();
        $this->actingAs($jefa)->patchJson($url, ['nota' => 'Timbrar en la portería'])->assertOk();
        $this->assertSame($antes, DB::table('notificaciones')->count());

        DespachoItem::whereKey($parada['id'])->update(['estado' => 'entregado']);
        $this->actingAs($jefa)->patchJson($url, ['nota' => 'Tarde'])->assertStatus(422);
    }

    // ── El mismo cobro dos veces, y dos a la vez ─────────────────────────────

    public function test_tocar_otra_vez_despues_de_que_se_cayo_la_senal_no_cobra_doble(): void
    {
        $v     = $this->vendedora();
        $orden = $this->venderRelojYMueble($v, relojSeLoLleva: false);
        $id    = $this->actingAs($v)->postJson('/api/despacho/entrega-directa', ['orden_id' => $orden->id])
            ->assertStatus(201)->json('despacho_item_id');
        $mandar = fn (int $monto, string $clave) => $this->actingAs($v)->post("/api/despacho/mis-entregas/{$id}/pago", [
            'firma_omitida_motivo' => 'prueba', 'monto' => $monto, 'metodo' => 'efectivo', 'clave_envio' => $clave,
            'lineas' => json_encode([['orden_item_id' => $this->reloj($orden)->id, 'cantidad' => 1]]),
            'foto_producto' => UploadedFile::fake()->image('p.jpg'), 'foto_pago' => UploadedFile::fake()->image('c.jpg'),
        ], ['Accept' => 'application/json']);

        // Entrega parcial: el abono cabe dos veces en el saldo, así que el tope no lo frenaba.
        $mandar(200000, 'k1')->assertOk();
        $mandar(200000, 'k1')->assertOk();
        $this->assertSame(1, $orden->pagos()->count());

        // Con otra cifra no es el mismo: se avisa.
        $mandar(500000, 'k1')->assertStatus(422);
        $this->assertEquals(200000, $orden->pagos()->sum('monto'));

        $this->patchJson("/api/despacho/mis-entregas/{$id}/entregar")->assertOk();
    }

    public function test_si_alguien_cobra_mientras_se_suben_las_fotos_la_entrega_no_cobra_de_mas(): void
    {
        $v     = $this->vendedora();
        $orden = $this->ordenLista($v);
        $id    = $this->actingAs($v)->postJson('/api/despacho/entrega-directa', ['orden_id' => $orden->id])
            ->assertStatus(201)->json('despacho_item_id');

        $ya = false;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$ya, $orden) {
            if ($ya) return;
            $ya = true;
            DB::table('pagos')->insert(['orden_id' => $orden->id, 'tipo' => 'abono', 'monto' => 1000000, 'metodo' => 'efectivo']);
        });

        $this->actingAs($v)->post("/api/despacho/mis-entregas/{$id}/pago", [
            'firma_omitida_motivo' => 'prueba', 'monto' => 3200000, 'metodo' => 'efectivo',
            'foto_producto' => UploadedFile::fake()->image('p.jpg'), 'foto_pago' => UploadedFile::fake()->image('c.jpg'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame(0, $orden->pagos()->whereNotNull('despacho_item_id')->count());
    }
}
