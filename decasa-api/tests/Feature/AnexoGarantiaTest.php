<?php

namespace Tests\Feature;

use App\Models\AnexoGarantia;
use App\Models\Orden;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * El anexo de garantías firmado dentro del sistema: en la tienda o a distancia
 * con un enlace. Se firma por la ruta pública con el token y se pega a la
 * orden al crearla, cuidando que sea la misma orden que el cliente vio.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class AnexoGarantiaTest extends TestCase
{

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['api.cloudinary.com/*' => Http::response(['secure_url' => 'https://res.cloudinary.com/x/firma.png'])]);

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
            $t->id(); $t->string('nombre'); $t->string('cedula')->nullable(); $t->string('email')->nullable();
            $t->string('telefono')->nullable(); $t->string('direccion')->nullable(); $t->timestamps();
        });
        Schema::create('productos', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->string('categoria')->nullable(); $t->string('foto_url')->nullable(); });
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
            $t->date('fecha_compromiso')->nullable(); $t->string('estado')->default('pendiente');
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
        Schema::create('orden_mensajes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->text('mensaje'); $t->string('imagen_url')->nullable(); $t->json('mencionados')->nullable(); $t->timestamps();
        });
        // El detalle de la orden carga su historial de ediciones.
        Schema::create('orden_ediciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id');
            $t->json('cambios')->nullable(); $t->timestamp('created_at')->nullable();
        });
        $this->completarEsquemaDeEntregas();

        (require base_path('database/migrations/2026_10_12_000001_anexos_de_garantia.php'))->up();
        (require base_path('database/migrations/2026_11_04_000001_crear_orden_al_firmar.php'))->up();

        DB::table('tiendas')->insert(['id' => 1, 'nombre' => 'Decasa Norte']);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Ana Ruiz', 'cedula' => '123', 'email' => 'ana@x.com', 'telefono' => '3001112233', 'direccion' => 'Cra 14 # 5-20', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('clientes')->insert(['id' => 2, 'nombre' => 'Otro', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('productos')->insert(['id' => 5, 'nombre' => 'Mesa', 'categoria' => 'comedores', 'foto_url' => 'https://res.cloudinary.com/x/mesa.jpg']);
        DB::table('inventario')->insert(['producto_id' => 5, 'tienda_id' => 1, 'cantidad_disponible' => 3, 'cantidad_reservada' => 0]);
    }

    private function vendedor(): Usuario
    {
        return Usuario::create([
            'nombre' => 'Vendedora', 'email' => 'v@d.com', 'password' => 'x', 'rol' => 'vendedor',
            'tienda_default_id' => 1, 'firma_url' => 'https://ejemplo/firma-v.png', 'created_at' => now(),
        ]);
    }

    private function lineas(int $cantidad = 1, float $precio = 100000): array
    {
        return [['producto_id' => 5, 'cantidad' => $cantidad, 'precio_unitario' => $precio]];
    }

    /** Crea un anexo remoto con el resumen de la orden; devuelve [id, token]. */
    private function anexoRemoto(Usuario $v, int $cantidad = 1): array
    {
        $r = $this->actingAs($v)->postJson('/api/anexos', [
            'cliente_id' => 1, 'modo' => 'remoto',
            'resumen' => [
                'total'  => 100000 * $cantidad,
                'items'  => [['nombre' => 'Mesa', 'cantidad' => $cantidad, 'precio' => 100000]],
                'lineas' => $this->lineas($cantidad),
            ],
        ])->assertCreated();

        return [$r->json('id'), $r->json('token')];
    }

    /** Las preguntas del check list de fábrica: la primera con "no", las demás con "sí". */
    private function checklistConUnNo(): array
    {
        $ids = array_column(\App\Support\AnexoGarantiaTexto::checklist(), 'id');

        return array_combine($ids, array_map(fn ($i) => $i === 0 ? 'no' : 'si', array_keys($ids)));
    }

    private function respuestas(array $extra = []): array
    {
        return array_merge([
            'secciones' => array_column(\App\Support\AnexoGarantiaTexto::secciones(), 'id'),
            // Todas sí menos la primera (Fase 5: las preguntas son las del texto de fábrica,
            // que ya no es el de Decasa).
            'checklist' => $this->checklistConUnNo(),
            'nombre'    => 'Ana Ruiz',
            'documento' => '123',
            // Una firma de verdad pesa varios KB; esta solo tiene que parecer un PNG.
            'firma'     => 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\n" . str_repeat('x', 400)),
            // Revisó el pedido que se le mostró y dijo que está bien.
            'orden_revisada' => true,
        ], $extra);
    }

    public function test_el_cliente_lo_ve_y_lo_firma_por_el_enlace(): void
    {
        $v = $this->vendedor();
        [$id, $token] = $this->anexoRemoto($v);

        $this->getJson("/api/public/anexos/{$token}")->assertOk()
            ->assertJsonPath('estado', 'pendiente')
            ->assertJsonPath('cliente.nombre', 'Ana Ruiz')
            ->assertJsonPath('resumen.total', 100000)
            ->assertJsonMissingPath('resumen.lineas');

        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertOk();

        $a = AnexoGarantia::find($id);
        $this->assertSame('firmado', $a->estado);
        $this->assertSame('https://res.cloudinary.com/x/firma.png', $a->firma_url);
        $this->assertSame('no', $a->respuestas['checklist'][\App\Support\AnexoGarantiaTexto::checklist()[0]['id']]);
        $this->assertSame(1, DB::table('notificaciones')->where('usuario_id', $v->id)->where('tipo', 'anexo_firmado')->count());

        // Darle dos veces no es un error ni cambia nada.
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas(['nombre' => 'Otro']))
            ->assertOk()->assertJsonPath('ya_firmado', true);
        $this->assertSame('Ana Ruiz', $a->fresh()->nombre_firmante);
    }

    public function test_no_se_firma_sin_leer_todo_ni_responder_el_check_list(): void
    {
        [, $token] = $this->anexoRemoto($this->vendedor());

        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas(['secciones' => ['garantia']]))->assertStatus(422);
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas(['checklist' => array_slice($this->checklistConUnNo(), 0, 1)]))->assertStatus(422);
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas(['firma' => 'data:image/png;base64,AAAA']))->assertStatus(422);
        $this->getJson('/api/public/anexos/' . str_repeat('x', 48))->assertNotFound();
    }

    public function test_un_enlace_vencido_no_se_firma(): void
    {
        [$id, $token] = $this->anexoRemoto($this->vendedor());
        AnexoGarantia::whereKey($id)->update(['vence_at' => now()->subDay()]);

        $this->getJson("/api/public/anexos/{$token}")->assertStatus(410);
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertStatus(410);
    }

    public function test_la_orden_se_crea_con_la_firma_del_anexo_y_queda_pegado(): void
    {
        $v = $this->vendedor();
        [$id, $token] = $this->anexoRemoto($v);
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertOk();

        $r = $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'whatsapp', 'anticipo_monto' => 0,
            'anexo_id' => $id,
            'items' => [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]],
        ])->assertCreated();

        $orden = Orden::find($r->json('id'));
        $this->assertSame('https://res.cloudinary.com/x/firma.png', $orden->firma_url, 'sin firmar dos veces');
        $this->assertSame($orden->id, (int) AnexoGarantia::find($id)->orden_id);

        // Como lo carga el detalle de la orden. Con lista de columnas el join
        // de ofMany dejaba `orden_id` ambiguo y tumbaba el detalle.
        $cargada = Orden::with('anexoGarantia')->find($orden->id);
        $this->assertSame($id, $cargada->anexoGarantia->id);
        $this->assertArrayNotHasKey('token', $cargada->anexoGarantia->toArray());
    }

    public function test_si_la_orden_cambio_despues_de_firmar_no_se_crea(): void
    {
        $v = $this->vendedor();
        [$id, $token] = $this->anexoRemoto($v);
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertOk();

        $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'whatsapp', 'anticipo_monto' => 0,
            'anexo_id' => $id,
            'items' => [['producto_id' => 5, 'cantidad' => 2, 'precio_unitario' => 100000, 'es_personalizado' => false]],
        ])->assertStatus(422)->assertJsonPath('codigo', 'anexo_desactualizado');

        $this->assertSame(0, Orden::count());
    }

    /**
     * Bucle visto el 2026-11-23: con el 5 % de efectivo y el anticipo con
     * tarjeta, la pantalla le mostraba al cliente el total con descuento y el
     * servidor se lo quitaba al crear la orden. La huella nunca cuadraba:
     * "la orden cambió", se mandaba otra vez, firmaba y volvía a decir lo mismo.
     */
    public function test_descuento_de_efectivo_con_anticipo_en_tarjeta_no_deja_la_firma_en_bucle(): void
    {
        // Con anticipo se guarda el pago (el esquema de arriba no lo necesitaba).
        Schema::table('pagos', fn (Blueprint $t) => $t->unsignedBigInteger('tienda_id')->nullable());
        $v = $this->vendedor();
        $orden = [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'whatsapp',
            'anticipo_monto' => 50000, 'anticipo_metodo' => 'tarjeta',
            'descuento_condicionado_monto' => 5000,
            'items' => [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]],
        ];
        $enlace = fn (array $orden, int $descuentos) => $this->actingAs($v)->postJson('/api/anexos', [
            'cliente_id' => 1, 'modo' => 'remoto',
            'resumen' => [
                'total' => 100000 - $descuentos, 'descuentos' => $descuentos,
                'items' => [['nombre' => 'Mesa', 'cantidad' => 1, 'precio' => 100000]],
                'lineas' => $this->lineas(),
            ],
            'orden' => $orden,
        ]);

        // Una pantalla vieja todavía lo manda con el descuento: no se envía un
        // enlace que nunca va a servir.
        $enlace($orden, 5000)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'tarjeta'));
        $this->assertSame(0, AnexoGarantia::count());

        // La pantalla de ahora ya no lo da (como el servidor): firma y se crea.
        unset($orden['descuento_condicionado_monto']);
        $r = $enlace($orden, 0)->assertCreated();
        $this->postJson("/api/public/anexos/{$r->json('token')}/firmar", $this->respuestas())->assertOk();

        $this->actingAs($v)->postJson('/api/ordenes', [...$orden, 'anexo_id' => $r->json('id')])->assertCreated();
    }

    public function test_no_se_usa_un_anexo_sin_firmar_ni_el_de_otro_cliente(): void
    {
        $v = $this->vendedor();
        [$id, $token] = $this->anexoRemoto($v);
        $base = [
            'tienda_id' => 1, 'canal' => 'whatsapp', 'anticipo_monto' => 0, 'anexo_id' => $id,
            'firma_url' => 'https://ejemplo/f.png',
            'items' => [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]],
        ];

        $this->actingAs($v)->postJson('/api/ordenes', $base + ['cliente_id' => 1])->assertStatus(422);

        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertOk();
        $this->actingAs($v)->postJson('/api/ordenes', $base + ['cliente_id' => 2])->assertStatus(422);
    }

    public function test_enviar_de_nuevo_deja_sin_servir_el_enlace_anterior(): void
    {
        $v = $this->vendedor();
        [$viejoId, $viejoToken] = $this->anexoRemoto($v);
        [$nuevoId, $nuevoToken] = $this->anexoRemoto($v, 2);

        // El cliente abre el WhatsApp viejo: ya no sirve, no firma la versión anterior.
        $this->getJson("/api/public/anexos/{$viejoToken}")->assertNotFound();
        $this->postJson("/api/public/anexos/{$viejoToken}/firmar", $this->respuestas())->assertNotFound();
        $this->assertSame('anulado', AnexoGarantia::find($viejoId)->estado);
        $this->getJson("/api/public/anexos/{$nuevoToken}")->assertOk();

        // "Cancelar envío" también lo apaga.
        $this->actingAs($v)->postJson("/api/anexos/{$nuevoId}/anular")->assertOk()->assertJsonPath('estado', 'anulado');
        $this->getJson("/api/public/anexos/{$nuevoToken}")->assertNotFound();
    }

    public function test_nueva_orden_retoma_el_enlace_que_espera_firma_despues_de_recargar(): void
    {
        $v = $this->vendedor();
        $otro = Usuario::create([
            'nombre' => 'Otro', 'email' => 'o@d.com', 'password' => 'x', 'rol' => 'vendedor', 'created_at' => now(),
        ]);
        $this->actingAs($v)->getJson('/api/anexos/en-curso?cliente_id=1')->assertOk()->assertExactJson([]);

        // Mandó el enlace y la página se recargó: al escoger el cliente, sigue esperando.
        [$id, $token] = $this->anexoRemoto($v);
        $this->actingAs($v)->getJson('/api/anexos/en-curso?cliente_id=1')->assertOk()
            ->assertJsonPath('id', $id)->assertJsonPath('estado', 'pendiente')->assertJsonPath('token', $token);
        // Es de quien lo mandó y de ese cliente.
        $this->actingAs($otro)->getJson('/api/anexos/en-curso?cliente_id=1')->assertOk()->assertExactJson([]);
        $this->actingAs($v)->getJson('/api/anexos/en-curso?cliente_id=2')->assertOk()->assertExactJson([]);

        // El cliente firmó mientras la app estaba cerrada: vuelve firmado.
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertOk();
        $this->actingAs($v)->getJson('/api/anexos/en-curso?cliente_id=1')->assertOk()
            ->assertJsonPath('id', $id)->assertJsonPath('estado', 'firmado');

        // Firmado hace más de un mes es de otra venta que no se cerró: no se retoma.
        AnexoGarantia::whereKey($id)->update(['firmado_at' => now()->subDays(5)]);
        $this->actingAs($v)->getJson('/api/anexos/en-curso?cliente_id=1')->assertOk()->assertJsonPath('id', $id);
        AnexoGarantia::whereKey($id)->update(['firmado_at' => now()->subDays(31)]);
        $this->actingAs($v)->getJson('/api/anexos/en-curso?cliente_id=1')->assertOk()->assertExactJson([]);

        // Ni el cancelado ni el vencido.
        [$id2] = $this->anexoRemoto($v);
        $this->actingAs($v)->postJson("/api/anexos/{$id2}/anular")->assertOk();
        $this->actingAs($v)->getJson('/api/anexos/en-curso?cliente_id=1')->assertOk()->assertExactJson([]);
        [$id3] = $this->anexoRemoto($v);
        AnexoGarantia::whereKey($id3)->update(['vence_at' => now()->subMinute()]);
        $this->actingAs($v)->getJson('/api/anexos/en-curso?cliente_id=1')->assertOk()->assertExactJson([]);
    }

    public function test_al_vendedor_le_dice_lo_que_el_cliente_respondio_que_no(): void
    {
        $v = $this->vendedor();
        [$id, $token] = $this->anexoRemoto($v);
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertOk();

        $preguntas = $this->actingAs($v)->getJson("/api/anexos/{$id}")->assertOk()->json('respuestas_no');
        $this->assertCount(1, $preguntas);
        $this->assertSame(\App\Support\AnexoGarantiaTexto::checklist()[0]['pregunta'], $preguntas[0]);
    }

    public function test_la_huella_ve_el_cambio_de_tela_pero_no_los_centavos_del_descuento(): void
    {
        $linea = ['producto_id' => 5, 'variante_id' => 3, 'cantidad' => 1, 'precio_unitario' => 1500000];

        // Otra tela al mismo precio: ya no es lo que el cliente vio.
        $this->assertNotSame(
            AnexoGarantia::huella([$linea], 0),
            AnexoGarantia::huella([['variante_id' => 4] + $linea], 0),
        );
        // La pantalla manda el descuento redondeado; la orden, con centavos.
        $this->assertSame(
            AnexoGarantia::huella([$linea], 75000),
            AnexoGarantia::huella([$linea], 74999.6),
        );

        // Un anexo firmado con la huella de antes de este cambio sigue sirviendo.
        $viejo = new AnexoGarantia(['resumen_hash' => AnexoGarantia::huella([$linea], 75000, formatoViejo: true)]);
        $this->assertTrue($viejo->coincideCon([$linea], 75000));
        $this->assertFalse($viejo->coincideCon([['cantidad' => 2] + $linea], 75000));
    }

    // ── Firmar a distancia la orden completa ─────────────────────────────────

    public function test_el_cliente_ve_su_pedido_completo_y_sus_datos(): void
    {
        $v = $this->vendedor();
        $r = $this->actingAs($v)->postJson('/api/anexos', [
            'cliente_id' => 1, 'modo' => 'remoto',
            'resumen' => [
                'total' => 1500000, 'subtotal' => 1500000, 'anticipo' => 750000, 'saldo' => 750000,
                'envio' => ['ciudad' => 'Armenia', 'direccion' => 'Cra 14 # 5-20'],
                'items' => [[
                    'nombre' => 'Sofá Milán', 'detalle' => 'Lino gris', 'cantidad' => 1, 'precio' => 1500000,
                    'tipo' => 'Personalizado: se fabrica con tus especificaciones', 'precio_lista' => 1700000,
                    'fecha_entrega' => '2026-11-20', 'obsequio' => false,
                    'foto' => 'https://res.cloudinary.com/x/sofa.jpg',
                    'bocetos' => ['https://res.cloudinary.com/x/boceto.jpg'],
                    'specs' => [['label' => 'Largo', 'value' => '220']],
                ]],
                'lineas' => [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 1500000]],
            ],
        ])->assertCreated();

        $this->getJson('/api/public/anexos/' . $r->json('token'))->assertOk()
            ->assertJsonPath('resumen.items.0.bocetos.0', 'https://res.cloudinary.com/x/boceto.jpg')
            ->assertJsonPath('resumen.items.0.specs.0.label', 'Largo')
            ->assertJsonPath('resumen.items.0.tipo', 'Personalizado: se fabrica con tus especificaciones')
            ->assertJsonPath('resumen.items.0.precio_lista', 1700000)
            ->assertJsonPath('resumen.saldo', 750000)
            ->assertJsonPath('cliente.telefono', '3001112233')
            ->assertJsonPath('cliente.direccion', 'Cra 14 # 5-20');

        // Las notas largas de un personalizado también se mandan a firmar.
        $this->actingAs($v)->postJson('/api/anexos', [
            'cliente_id' => 1, 'modo' => 'remoto',
            'resumen' => ['items' => [['nombre' => 'Sofá a la medida', 'specs' => [
                ['label' => 'Notas', 'value' => str_repeat('Brazo recto, patas en madera. ', 40)],
            ]]]],
        ])->assertCreated();

        // Solo imágenes por https: nada de otra cosa en la página del cliente.
        $this->actingAs($v)->postJson('/api/anexos', [
            'cliente_id' => 1, 'modo' => 'remoto',
            'resumen' => ['items' => [['nombre' => 'X', 'foto' => 'javascript:alert(1)']]],
        ])->assertStatus(422);
    }

    /** Una orden ya creada que quedó sin firma (esperaba el precio del taller). */
    private function ordenSinFirma(array $extra = []): Orden
    {
        $orden = Orden::create($extra + ['cliente_id' => 1, 'tienda_id' => 1, 'vendedor_id' => 1, 'canal' => 'whatsapp',
            'estado' => 'pendiente_anticipo', 'valor_total' => 200000, 'numero_orden' => 777]);
        DB::table('orden_items')->insert(['orden_id' => $orden->id, 'producto_id' => 5, 'cantidad' => 2,
            'precio_unitario' => 100000, 'created_at' => now(), 'updated_at' => now()]);

        return $orden;
    }

    private function resumenDeOrden(): array
    {
        return ['resumen' => ['total' => 200000, 'items' => [['nombre' => 'Mesa', 'cantidad' => 2, 'precio' => 100000]]]];
    }

    public function test_una_orden_creada_sin_firma_se_manda_y_queda_firmada(): void
    {
        $v = $this->vendedor();
        $orden = $this->ordenSinFirma();

        $r = $this->actingAs($v)->postJson("/api/ordenes/{$orden->id}/firma-remota", $this->resumenDeOrden())->assertCreated();
        $this->actingAs($v)->getJson("/api/ordenes/{$orden->id}/firma-remota")->assertOk()->assertJsonPath('estado', 'pendiente');

        $this->getJson('/api/public/anexos/' . $r->json('token'))->assertOk()
            ->assertJsonPath('resumen.orden_existente', true)
            // La foto del producto la pone el servidor desde el catálogo.
            ->assertJsonPath('resumen.items.0.foto', 'https://res.cloudinary.com/x/mesa.jpg')
            ->assertJsonPath('resumen.referencia', $orden->fresh()->referencia);

        $this->postJson('/api/public/anexos/' . $r->json('token') . '/firmar', $this->respuestas())->assertOk();

        // La firma quedó en la orden, y el anexo pegado a ella.
        $this->assertSame('https://res.cloudinary.com/x/firma.png', $orden->fresh()->firma_url);
        $this->assertSame('firmado', AnexoGarantia::find($r->json('id'))->estado);
        $this->assertSame(1, DB::table('orden_mensajes')->where('orden_id', $orden->id)->count());

        // Ya firmada no se vuelve a mandar.
        $this->actingAs($v)->postJson("/api/ordenes/{$orden->id}/firma-remota", $this->resumenDeOrden())->assertStatus(422);
    }

    public function test_si_editan_la_orden_despues_de_mandarla_no_se_firma(): void
    {
        $v = $this->vendedor();
        $orden = $this->ordenSinFirma();
        $r = $this->actingAs($v)->postJson("/api/ordenes/{$orden->id}/firma-remota", $this->resumenDeOrden())->assertCreated();

        DB::table('orden_items')->where('orden_id', $orden->id)->update(['precio_unitario' => 90000]);

        $this->postJson('/api/public/anexos/' . $r->json('token') . '/firmar', $this->respuestas())->assertStatus(409);
        $this->assertNull($orden->fresh()->firma_url);
    }

    public function test_no_se_manda_a_firmar_con_productos_sin_precio(): void
    {
        $orden = $this->ordenSinFirma(['estado' => 'pendiente_cotizacion']);
        DB::table('orden_items')->insert(['orden_id' => $orden->id, 'nombre_custom' => 'Sofá a la medida', 'cantidad' => 1,
            'precio_unitario' => 0, 'es_personalizado' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->vendedor())->postJson("/api/ordenes/{$orden->id}/firma-remota", $this->resumenDeOrden())
            ->assertStatus(422);
    }

    public function test_solo_quien_lo_creo_ve_el_estado(): void
    {
        [$id] = $this->anexoRemoto($this->vendedor());
        $otro = Usuario::create(['nombre' => 'Otro', 'email' => 'o@d.com', 'password' => 'x', 'rol' => 'vendedor', 'created_at' => now()]);

        $this->actingAs($otro)->getJson("/api/anexos/{$id}")->assertForbidden();
    }

    // ── El texto editable desde Gestión → Documentos ─────────────────────────

    private function supervisor(): Usuario
    {
        return Usuario::create(['nombre' => 'Jefa', 'email' => 's@d.com', 'password' => 'x', 'rol' => 'supervisor', 'created_at' => now()]);
    }

    private function conTablaDePlantillas(): void
    {
        (require base_path('database/migrations/2026_10_22_000001_crear_plantillas_documento.php'))->up();
    }

    /** Un anexo cortico: una sección y una pregunta. */
    private function textoNuevo(): array
    {
        return [
            'titulo'    => 'Garantías Decasa 2027',
            'secciones' => [['titulo' => 'Garantía nueva', 'parrafos' => "Diez años en madera.\n\nSeis meses en telas."]],
            'checklist' => [['pregunta' => '¿Le explicaron la garantía nueva?'], ['pregunta' => '   ']],
        ];
    }

    public function test_el_texto_editado_en_gestion_es_el_que_lee_y_firma_el_cliente(): void
    {
        $this->conTablaDePlantillas();

        $r = $this->actingAs($this->supervisor())
            ->putJson('/api/plantillas-documento/anexo_garantia', ['contenido' => $this->textoNuevo(), 'nota' => 'Lo pidió el abogado'])
            ->assertOk()->assertJsonPath('cambio', true);
        $version = $r->json('vigente.version');
        $this->assertSame(now('America/Bogota')->format('Y-m-d'), $version);
        // Los renglones vacíos no son párrafos y la pregunta en blanco se quita.
        $this->assertSame(['Diez años en madera.', 'Seis meses en telas.'], $r->json('vigente.contenido.secciones.0.parrafos'));
        $this->assertCount(1, $r->json('vigente.contenido.checklist'));
        $this->assertSame('Jefa', $r->json('vigente.autor'));

        [$id, $token] = $this->anexoRemoto($this->vendedor());
        $this->assertSame($version, AnexoGarantia::find($id)->version);

        $contenido = $this->getJson("/api/public/anexos/{$token}")->assertOk()->json('contenido');
        $this->assertSame('Garantías Decasa 2027', $contenido['titulo']);
        $this->assertCount(1, $contenido['secciones']);

        // Se firma con las secciones y preguntas de ESTE texto.
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas([
            'secciones' => [$contenido['secciones'][0]['id']],
            'checklist' => [$contenido['checklist'][0]['id'] => 'no'],
        ]))->assertOk();

        $this->assertSame(['¿Le explicaron la garantía nueva?'], $this->getJson("/api/anexos/{$id}")->json('respuestas_no'));
    }

    public function test_un_enlace_mandado_antes_del_cambio_se_firma_y_se_imprime_con_su_texto(): void
    {
        $this->conTablaDePlantillas();
        $v = $this->vendedor();
        [$id, $token] = $this->anexoRemoto($v);
        $this->assertSame(\App\Support\AnexoGarantiaTexto::VERSION, AnexoGarantia::find($id)->version);

        $this->actingAs($this->supervisor())
            ->putJson('/api/plantillas-documento/anexo_garantia', ['contenido' => $this->textoNuevo()])->assertOk();

        // El cliente sigue viendo lo que se le mandó, y lo firma con eso.
        $this->getJson("/api/public/anexos/{$token}")->assertOk()
            ->assertJsonPath('contenido.titulo', \App\Support\AnexoGarantiaTexto::titulo());
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertOk();

        // El PDF de ese anexo sale con el texto que firmó, no con el de hoy.
        $texto = null;
        \Illuminate\Support\Facades\View::composer('pdf.anexo_garantia', function ($vista) use (&$texto) { $texto = $vista->getData()['texto']; });
        $this->actingAs($v)->get("/api/anexos/{$id}/pdf")->assertOk();
        // El PDF pone set_time_limit(120): en la suite completa (un solo
        // proceso) cortaba las pruebas que vienen después.
        set_time_limit(0);
        $this->assertSame(\App\Support\AnexoGarantiaTexto::titulo(), $texto['titulo']);
        $this->assertCount(count(\App\Support\AnexoGarantiaTexto::secciones()), $texto['secciones']);

        // El historial dice cuántos firmaron con cada versión.
        $historial = $this->actingAs($this->supervisor())->getJson('/api/plantillas-documento/anexo_garantia')->json('historial');
        $this->assertCount(2, $historial);
        $this->assertTrue(end($historial)['fabrica']);
        $this->assertSame(1, end($historial)['firmados']);
    }

    public function test_solo_supervisor_edita_y_guardar_sin_cambios_no_crea_version(): void
    {
        $this->conTablaDePlantillas();

        $this->actingAs($this->vendedor())
            ->putJson('/api/plantillas-documento/anexo_garantia', ['contenido' => $this->textoNuevo()])->assertForbidden();

        $jefa = $this->supervisor();
        $fabrica = $this->actingAs($jefa)->getJson('/api/plantillas-documento/anexo_garantia')->assertOk()->json('vigente.contenido');
        $this->actingAs($jefa)->putJson('/api/plantillas-documento/anexo_garantia', ['contenido' => $fabrica])
            ->assertOk()->assertJsonPath('cambio', false);
        $this->assertSame(0, DB::table('plantillas_documento')->count());

        // Sin secciones o con una sección vacía no se guarda.
        $this->actingAs($jefa)->putJson('/api/plantillas-documento/anexo_garantia', ['contenido' => ['titulo' => 'X', 'secciones' => []]])
            ->assertStatus(422);
        $this->actingAs($jefa)->putJson('/api/plantillas-documento/anexo_garantia', ['contenido' => [
            'titulo' => 'X', 'secciones' => [['titulo' => 'Vacía', 'parrafos' => "\n  \n"]],
        ]])->assertStatus(422);
        $this->actingAs($jefa)->getJson('/api/plantillas-documento/no_existe')->assertNotFound();

        // Dos cambios el mismo día: versiones distintas.
        $this->actingAs($jefa)->putJson('/api/plantillas-documento/anexo_garantia', ['contenido' => $this->textoNuevo()])->assertOk();
        $otro = $this->textoNuevo(); $otro['titulo'] = 'Otra vez';
        $r = $this->actingAs($jefa)->putJson('/api/plantillas-documento/anexo_garantia', ['contenido' => $otro])->assertOk();
        $this->assertSame(now('America/Bogota')->format('Y-m-d') . '.2', $r->json('vigente.version'));
    }

    public function test_sin_la_tabla_sale_el_texto_de_fabrica(): void
    {
        [$id, $token] = $this->anexoRemoto($this->vendedor());

        $this->assertSame(\App\Support\AnexoGarantiaTexto::VERSION, AnexoGarantia::find($id)->version);
        $this->getJson("/api/public/anexos/{$token}")->assertOk()
            ->assertJsonPath('contenido.titulo', \App\Support\AnexoGarantiaTexto::titulo());
    }

    // ── La orden viaja con el enlace (2026-10-28) ────────────────────────────

    /** La orden como la manda Nueva orden a POST /ordenes. */
    private function ordenCompleta(int $cantidad = 1, array $extra = []): array
    {
        return $extra + [
            'clave_envio' => 'clave-de-prueba', 'tienda_id' => 1, 'canal' => 'whatsapp', 'tipo' => 'venta',
            'anticipo_monto' => 0, 'cliente_id' => 1,
            'items' => [['producto_id' => 5, 'cantidad' => $cantidad, 'precio_unitario' => 100000, 'es_personalizado' => false]],
        ];
    }

    /** Manda el enlace con la orden guardada; devuelve [id, token]. */
    private function anexoConOrden(Usuario $v, bool $crearSola, int $cantidad = 1, array $resumenExtra = []): array
    {
        $r = $this->actingAs($v)->postJson('/api/anexos', [
            'cliente_id' => 1, 'modo' => 'remoto', 'crear_al_firmar' => $crearSola,
            'resumen' => $resumenExtra + [
                'total'  => 100000 * $cantidad,
                'items'  => [['nombre' => 'Mesa', 'cantidad' => $cantidad, 'precio' => 100000]],
                'lineas' => $this->lineas($cantidad),
            ],
            'orden' => $this->ordenCompleta($cantidad),
        ])->assertCreated()
            ->assertJsonPath('orden_guardada', true)
            ->assertJsonPath('crear_al_firmar', $crearSola);

        return [$r->json('id'), $r->json('token')];
    }

    public function test_el_cliente_tiene_que_marcar_que_reviso_su_pedido(): void
    {
        $v = $this->vendedor();
        [$id, $token] = $this->anexoRemoto($v);

        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas(['orden_revisada' => false]))
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'revisaste tu pedido'));
        $this->assertSame('pendiente', AnexoGarantia::find($id)->estado);

        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertOk();
        $this->assertTrue(AnexoGarantia::find($id)->respuestas['orden_revisada']);
        $this->actingAs($v)->getJson("/api/anexos/{$id}")->assertJsonPath('orden_revisada', true);
    }

    public function test_el_enlace_dura_un_mes(): void
    {
        [$id] = $this->anexoRemoto($this->vendedor());

        $vence = AnexoGarantia::find($id)->vence_at;
        $this->assertTrue($vence->greaterThan(now()->addDays(29)) && $vence->lessThanOrEqualTo(now()->addDays(30)));
    }

    public function test_la_orden_se_crea_sola_apenas_el_cliente_firma(): void
    {
        $v = $this->vendedor();
        [$id, $token] = $this->anexoConOrden($v, crearSola: true);
        $this->assertSame(0, Orden::count(), 'antes de firmar no hay orden');

        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertOk();

        $this->assertNull(AnexoGarantia::find($id)->orden_auto_error);
        $orden = Orden::sole();
        $anexo = AnexoGarantia::find($id);
        $this->assertSame($orden->id, (int) $anexo->orden_id);
        $this->assertSame('creada', $anexo->orden_auto_estado);
        $this->assertSame((int) $v->id, (int) $orden->vendedor_id, 'a nombre de quien mandó el enlace');
        $this->assertSame('https://res.cloudinary.com/x/firma.png', $orden->firma_url);
        $this->assertSame(1, (int) DB::table('inventario')->where('producto_id', 5)->value('cantidad_reservada'));

        // Un solo aviso, el de la orden creada (no el de "ya puedes crearla").
        $avisos = DB::table('notificaciones')->where('usuario_id', $v->id)->where('tipo', 'anexo_firmado')->get();
        $this->assertCount(1, $avisos);
        $this->assertSame($orden->id, json_decode($avisos[0]->datos, true)['orden_id']);

        // El vendedor, que seguía en Nueva orden, le da "Crear orden": no sale otra.
        $this->actingAs($v)->postJson('/api/ordenes', $this->ordenCompleta() + ['anexo_id' => $id])->assertStatus(422);
        $this->actingAs($v)->postJson("/api/anexos/{$id}/crear-orden")->assertCreated()->assertJsonPath('orden_id', $orden->id);
        $this->assertSame(1, Orden::count());

        // Ya tiene orden: no sale en la lista de Nueva orden.
        $this->actingAs($v)->getJson('/api/anexos/sin-orden')->assertOk()->assertExactJson([]);
    }

    public function test_esperando_la_firma_el_vendedor_crea_la_orden_cuando_quiera(): void
    {
        $v = $this->vendedor();
        [$id, $token] = $this->anexoConOrden($v, crearSola: false);

        // Sale en Nueva orden aunque el formulario ya no esté.
        $this->actingAs($v)->getJson('/api/anexos/sin-orden')->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.id', $id)->assertJsonPath('0.estado', 'pendiente')
            ->assertJsonPath('0.cliente_nombre', 'Ana Ruiz');
        // Sin firma no se crea.
        $this->actingAs($v)->postJson("/api/anexos/{$id}/crear-orden")->assertStatus(422);

        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertOk();
        $this->assertSame(0, Orden::count(), 'esperó: no se creó sola');
        $this->assertSame(1, DB::table('notificaciones')->where('usuario_id', $v->id)->where('tipo', 'anexo_firmado')->count());

        // Tres semanas después sigue ahí y se crea.
        $this->travel(21)->days();
        $this->actingAs($v)->getJson('/api/anexos/sin-orden')->assertOk()->assertJsonPath('0.estado', 'firmado');
        $r = $this->actingAs($v)->postJson("/api/anexos/{$id}/crear-orden")->assertCreated();
        $this->assertSame((int) $r->json('orden_id'), (int) AnexoGarantia::find($id)->orden_id);
        $this->assertSame(1, Orden::count());

        // Otro vendedor no puede crear la de otro.
        $otro = Usuario::create(['nombre' => 'Otro', 'email' => 'o@d.com', 'password' => 'x', 'rol' => 'vendedor', 'created_at' => now()]);
        $this->actingAs($otro)->postJson("/api/anexos/{$id}/crear-orden")->assertForbidden();
    }

    public function test_si_no_se_puede_crear_sola_queda_el_motivo_y_se_crea_a_mano(): void
    {
        $v = $this->vendedor();
        [$id, $token] = $this->anexoConOrden($v, crearSola: true);
        // Mientras el cliente se demoraba, se vendió lo que había.
        DB::table('inventario')->where('producto_id', 5)->update(['cantidad_disponible' => 0]);

        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertOk();

        $this->assertSame(0, Orden::count());
        $anexo = AnexoGarantia::find($id);
        $this->assertSame('firmado', $anexo->estado, 'la firma queda aunque la orden no se cree');
        $this->assertSame('fallo', $anexo->orden_auto_estado);
        $this->assertNotEmpty($anexo->orden_auto_error);
        $aviso = DB::table('notificaciones')->where('usuario_id', $v->id)->where('tipo', 'anexo_firmado')->sole();
        $this->assertStringContainsString('no se pudo crear sola', $aviso->mensaje);

        $this->actingAs($v)->getJson('/api/anexos/sin-orden')->assertOk()
            ->assertJsonPath('0.orden_auto_estado', 'fallo');

        // Llegó mercancía: el vendedor la crea desde Nueva orden.
        DB::table('inventario')->where('producto_id', 5)->update(['cantidad_disponible' => 3]);
        $this->actingAs($v)->postJson("/api/anexos/{$id}/crear-orden")->assertCreated();
        $this->assertSame('creada', AnexoGarantia::find($id)->orden_auto_estado);

        // Un firmado que no se va a crear se quita de la lista; el documento queda.
        [$id2, $token2] = $this->anexoConOrden($v, crearSola: false);
        $this->postJson("/api/public/anexos/{$token2}/firmar", $this->respuestas())->assertOk();
        $this->actingAs($v)->postJson("/api/anexos/{$id2}/anular")->assertOk();
        $this->assertSame('firmado', AnexoGarantia::find($id2)->estado);
        $this->actingAs($v)->getJson('/api/anexos/sin-orden')->assertOk()->assertExactJson([]);
    }

    public function test_la_orden_guardada_tiene_que_ser_la_que_ve_el_cliente(): void
    {
        $v = $this->vendedor();
        $base = [
            'cliente_id' => 1, 'modo' => 'remoto',
            'resumen' => ['total' => 100000, 'items' => [['nombre' => 'Mesa', 'cantidad' => 1, 'precio' => 100000]], 'lineas' => $this->lineas(1)],
        ];

        // Se guarda una orden de 2 mesas y el cliente ve 1: no.
        $this->actingAs($v)->postJson('/api/anexos', $base + ['orden' => $this->ordenCompleta(2), 'crear_al_firmar' => true])
            ->assertStatus(422);
        // Crearla sola sin la orden: no hay con qué.
        $this->actingAs($v)->postJson('/api/anexos', $base + ['crear_al_firmar' => true])->assertStatus(422);
        // Con precio por consultar se crea a mano (hay que pedir la consulta de costo).
        $conPendiente = $base;
        $conPendiente['resumen']['precio_pendiente'] = true;
        $this->actingAs($v)->postJson('/api/anexos', $conPendiente + ['orden' => $this->ordenCompleta(1), 'crear_al_firmar' => true])
            ->assertStatus(422);
        $this->actingAs($v)->postJson('/api/anexos', $conPendiente + ['orden' => $this->ordenCompleta(1), 'crear_al_firmar' => false])
            ->assertCreated();

        // La orden guardada no sale en el detalle de la orden ni a quien no la mandó.
        [$id] = $this->anexoConOrden($v, crearSola: false);
        $this->assertArrayNotHasKey('orden_pendiente', AnexoGarantia::find($id)->toArray());
    }

    public function test_mientras_espera_puede_cambiar_de_idea(): void
    {
        $v = $this->vendedor();
        [$id, $token] = $this->anexoConOrden($v, crearSola: false);

        $this->actingAs($v)->patchJson("/api/anexos/{$id}/crear-al-firmar", ['crear_al_firmar' => true])
            ->assertOk()->assertJsonPath('crear_al_firmar', true);
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertOk();
        $this->assertSame(1, Orden::count());

        // Ya firmado no se cambia.
        $this->actingAs($v)->patchJson("/api/anexos/{$id}/crear-al-firmar", ['crear_al_firmar' => false])->assertStatus(422);
    }

    // ── Anexo de restauraciones (2026-11-17) ─────────────────────────────────

    private function conColumnaDePlantilla(): void
    {
        (require base_path('database/migrations/2026_11_17_000001_anexo_de_restauraciones.php'))->up();
    }

    /** Un anexo de la tienda: [id, token]. */
    private function anexoEnTienda(Usuario $v, bool $restauracion): array
    {
        $r = $this->actingAs($v)->postJson('/api/anexos', ['cliente_id' => 1, 'modo' => 'presencial', 'restauracion' => $restauracion])
            ->assertCreated();

        return [$r->json('id'), $r->json('token')];
    }

    public function test_una_restauracion_firma_el_anexo_de_restauraciones_con_la_espuma_a_6_meses(): void
    {
        $this->conColumnaDePlantilla();
        // El anexo de restauraciones de Decasa (espuma a 6 meses) está en su base desde la Fase 5.
        $this->conLosTextosDeDecasa();
        $titulo = 'Anexo informativo orden de pedido — Refacciones';
        $v = $this->vendedor();
        [$id, $token] = $this->anexoEnTienda($v, restauracion: true);

        $a = AnexoGarantia::find($id);
        $this->assertSame('anexo_restauracion', $a->plantilla);
        $this->assertSame('restauracion-2026-12', $a->version);

        $pub = $this->getJson("/api/public/anexos/{$token}")->assertOk()->assertJsonPath('restauracion', true);
        $contenido = $pub->json('contenido');
        $this->assertSame($titulo, $contenido['titulo']);
        $espuma = collect($contenido['secciones'])->firstWhere('id', 'garantia_espuma');
        $this->assertStringContainsString('6 meses', $espuma['parrafos'][0]);
        $this->assertStringNotContainsString('1 año', json_encode($contenido, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $contenido['checklist']);

        // Sin check list: se firma leyendo las secciones, sin preguntas.
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas([
            'secciones' => array_column($contenido['secciones'], 'id'),
            'checklist' => [],
        ]))->assertOk();
        $this->assertSame('firmado', $a->fresh()->estado);

        // El PDF sale con el texto de restauraciones.
        $texto = null;
        \Illuminate\Support\Facades\View::composer('pdf.anexo_garantia', function ($vista) use (&$texto) { $texto = $vista->getData()['texto']; });
        $this->actingAs($v)->get("/api/anexos/{$id}/pdf")->assertOk();
        set_time_limit(0);
        $this->assertSame($titulo, $texto['titulo']);
    }

    public function test_una_venta_sigue_con_el_anexo_de_garantias(): void
    {
        $this->conColumnaDePlantilla();
        [$id, $token] = $this->anexoEnTienda($this->vendedor(), restauracion: false);

        $this->assertNull(AnexoGarantia::find($id)->plantilla);
        $this->getJson("/api/public/anexos/{$token}")->assertOk()
            ->assertJsonPath('restauracion', false)
            ->assertJsonPath('contenido.titulo', \App\Support\AnexoGarantiaTexto::titulo());
    }

    public function test_si_la_restauracion_pasa_a_llevar_productos_el_anexo_ya_no_sirve(): void
    {
        $this->conColumnaDePlantilla();
        $v = $this->vendedor();
        [$id, $token] = $this->anexoEnTienda($v, restauracion: true);
        $secciones = array_column(\App\Support\AnexoRestauracionTexto::secciones(), 'id');
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas(['secciones' => $secciones, 'checklist' => []]))->assertOk();

        $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'fisica', 'anticipo_monto' => 0,
            'anexo_id' => $id,
            'items' => [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]],
        ])->assertStatus(422)->assertJsonPath('codigo', 'anexo_desactualizado');
        $this->assertSame(0, Orden::count());
    }

    public function test_gestion_edita_el_de_restauraciones_sin_tocar_el_de_ventas(): void
    {
        $this->conTablaDePlantillas();
        $this->conColumnaDePlantilla();
        $jefa = $this->supervisor();

        $lista = $this->actingAs($jefa)->getJson('/api/plantillas-documento')->assertOk()->json();
        $this->assertContains('anexo_restauracion', array_column($lista, 'clave'));

        $this->actingAs($jefa)->putJson('/api/plantillas-documento/anexo_restauracion', ['contenido' => [
            'titulo'    => 'Refacciones Decasa',
            'secciones' => [['titulo' => 'Garantía de la espuma', 'parrafos' => 'Seis meses.']],
            'checklist' => [],
        ]])->assertOk()->assertJsonPath('cambio', true);
        \App\Support\CachesDePeticion::olvidarTodo();

        $v = $this->vendedor();
        // (Uno a la vez: abrir otro al mismo cliente anula el anterior.)
        [, $tokenR] = $this->anexoEnTienda($v, restauracion: true);
        $this->getJson("/api/public/anexos/{$tokenR}")->assertJsonPath('contenido.titulo', 'Refacciones Decasa');
        [, $tokenV] = $this->anexoEnTienda($v, restauracion: false);
        $this->getJson("/api/public/anexos/{$tokenV}")->assertJsonPath('contenido.titulo', \App\Support\AnexoGarantiaTexto::titulo());
    }

    // ── Mandarle al cliente la orden, el anexo o los dos (2026-12-04) ───────

    /** Una orden con su anexo firmado a distancia; devuelve [orden, anexoId]. */
    private function ordenConAnexoFirmado(Usuario $v): array
    {
        [$id, $token] = $this->anexoRemoto($v);
        $this->postJson("/api/public/anexos/{$token}/firmar", $this->respuestas())->assertOk();
        $r = $this->actingAs($v)->postJson('/api/ordenes', [
            'cliente_id' => 1, 'tienda_id' => 1, 'canal' => 'whatsapp', 'anticipo_monto' => 0,
            'anexo_id' => $id,
            'items' => [['producto_id' => 5, 'cantidad' => 1, 'precio_unitario' => 100000, 'es_personalizado' => false]],
        ])->assertCreated();

        return [Orden::find($r->json('id')), $id];
    }

    public function test_desde_el_detalle_se_escoge_si_va_la_orden_el_anexo_o_los_dos(): void
    {
        $v = $this->vendedor();
        [$orden, $anexoId] = $this->ordenConAnexoFirmado($v);
        \Illuminate\Support\Facades\Mail::fake();

        // Sin decir nada: solo la orden, como siempre.
        $this->actingAs($v)->postJson("/api/ordenes/{$orden->id}/reenviar-cotizacion")->assertOk()
            ->assertJsonPath('message', 'Cotización enviada a ana@x.com.');
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\CotizacionMail::class,
            fn ($m) => $m->conOrden && $m->anexoId === null && $m->queLleva() === 'orden');

        $this->actingAs($v)->postJson("/api/ordenes/{$orden->id}/reenviar-cotizacion", ['documentos' => 'anexo'])->assertOk()
            ->assertJsonPath('message', 'Anexo firmado enviado a ana@x.com.');
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\CotizacionMail::class,
            fn ($m) => ! $m->conOrden && $m->anexoId === $anexoId && $m->queLleva() === 'anexo');

        // Los dos en un solo correo, y a otro correo si se escribe.
        $this->actingAs($v)->postJson("/api/ordenes/{$orden->id}/reenviar-cotizacion", ['documentos' => 'ambos', 'email' => 'otro@x.com'])->assertOk();
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\CotizacionMail::class,
            fn ($m) => $m->hasTo('otro@x.com') && $m->conOrden && $m->anexoId === $anexoId && $m->queLleva() === 'ambos');
        \Illuminate\Support\Facades\Mail::assertSentCount(3);
    }

    public function test_sin_anexo_firmado_en_el_sistema_no_se_manda_el_anexo(): void
    {
        $v = $this->vendedor();
        $orden = $this->ordenSinFirma();
        \Illuminate\Support\Facades\Mail::fake();

        $this->actingAs($v)->postJson("/api/ordenes/{$orden->id}/reenviar-cotizacion", ['documentos' => 'anexo'])->assertStatus(422);
        $this->actingAs($v)->postJson("/api/ordenes/{$orden->id}/reenviar-cotizacion", ['documentos' => 'ambos'])->assertStatus(422);
        $this->actingAs($v)->postJson("/api/ordenes/{$orden->id}/reenviar-cotizacion", ['documentos' => 'otra'])->assertStatus(422);
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_por_whatsapp_el_detalle_trae_el_enlace_del_anexo_firmado(): void
    {
        $v = $this->vendedor();
        [$orden] = $this->ordenConAnexoFirmado($v);

        $enlace = $this->actingAs($v)->getJson("/api/ordenes/{$orden->id}")->assertOk()->json('anexo_enlaces.anexo');
        $this->assertNotNull($enlace);
        $this->assertStringEndsWith('/pdf/anexo', $enlace);
        $this->assertStringNotContainsString('onrender.com', $enlace, 'el cliente abre la app, no la API');

        // El cliente lo abre sin sesión y le llega el PDF.
        $ruta = parse_url($enlace, PHP_URL_PATH);
        $this->app['auth']->forgetGuards();
        $this->get($ruta)->assertOk();
        set_time_limit(0);

        // Un vendedor de otra tienda no ve la orden ni, con ella, el enlace.
        DB::table('tiendas')->insert(['id' => 2, 'nombre' => 'El Edén']);
        $otro = Usuario::create(['nombre' => 'Otro', 'email' => 'o@d.com', 'password' => 'x', 'rol' => 'vendedor',
            'tienda_default_id' => 2, 've_todas_ordenes' => false, 'created_at' => now()]);
        $r = $this->actingAs($otro)->getJson("/api/ordenes/{$orden->id}");
        $this->assertContains($r->status(), [403, 404]);
        $this->assertStringNotContainsString('/api/public/anexos/', $r->getContent());
    }

    public function test_el_correo_del_anexo_lleva_el_mismo_pdf_que_se_descarga(): void
    {
        $v = $this->vendedor();
        [$orden, $anexoId] = $this->ordenConAnexoFirmado($v);

        $mail = new \App\Mail\CotizacionMail($orden->id, false, $anexoId);
        $adjuntos = $mail->attachments();
        set_time_limit(0); // el PDF pone un límite de tiempo: no matar las pruebas siguientes

        $this->assertCount(1, $adjuntos, 'solo el anexo: la orden no va');
        $this->assertSame('anexo-garantias-' . \Illuminate\Support\Str::slug($orden->fresh()->referencia) . '.pdf', $adjuntos[0]->as);
        $this->assertStringContainsString('Anexo firmado', $mail->envelope()->subject);
        $this->assertStringContainsString('el anexo que firmaste', $mail->render());
    }
}
