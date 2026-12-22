<?php

namespace Tests\Feature;

use App\Http\Controllers\OrdenController;
use App\Models\Orden;
use App\Models\Usuario;
use App\Support\FechaPrometida;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * La fecha prometida al cliente no se pone en un día que ya pasó (usuario,
 * 2026-12-02: "a veces por equivocación ponen un día anterior, entonces la
 * orden ya se queda como atrasada"). Solo se frena una fecha nueva o cambiada:
 * una orden vieja con su fecha ya pasada se sigue editando por otra cosa.
 *
 * El esquema se monta a mano (copiado de NoSeDuplicaLaOrdenTest): el historial
 * de migraciones no corre en SQLite.
 */
class FechaPrometidaNoEnElPasadoTest extends TestCase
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

        // Lo que las órdenes tienen hoy y la base de la prueba vieja no.
        Schema::table('ordenes', function (Blueprint $t) {
            $t->string('clave_envio', 64)->nullable()->unique();
            $t->unsignedBigInteger('tienda_vendedor_id')->nullable();
        });
        // `retapizar` ya lo pone completarEsquemaDeEntregas().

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
            'anticipo_monto' => 0,
            'firma_url'      => 'https://ejemplo/firma.png',
            'items'          => [[
                'producto_id'      => 5,
                'cantidad'         => 1,
                'precio_unitario'  => 100000,
                'es_personalizado' => false,
            ]],
        ], $extra);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** 10 a. m. del 2 de diciembre en Bogotá. */
    private function esLaMananaDel2(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 15:00:00', 'UTC'));
    }

    public function test_crear_con_un_dia_que_ya_paso_se_frena(): void
    {
        $this->esLaMananaDel2();

        $this->actingAs($this->vendedor())
            ->postJson('/api/ordenes', $this->payload(['fecha_sugerida_vendedor' => '2026-12-01']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('fecha_sugerida_vendedor')
            ->assertJsonPath('errors.fecha_sugerida_vendedor.0', FechaPrometida::MENSAJE);

        $this->assertSame(0, Orden::count());
    }

    public function test_crear_para_hoy_o_despues_si_se_puede(): void
    {
        $this->esLaMananaDel2();
        $v = $this->vendedor();

        $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['fecha_sugerida_vendedor' => '2026-12-02']))
            ->assertCreated();
        $this->travel(1)->minutes();
        $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['fecha_sugerida_vendedor' => '2026-12-20']))
            ->assertCreated();

        $this->assertSame(2, Orden::count());
    }

    public function test_hoy_es_el_de_bogota_despues_de_las_7_pm(): void
    {
        // 8 p. m. del 2 en Bogotá = 1 a. m. del 3 en UTC. Prometer para el 2
        // todavía es "hoy".
        $this->travelTo(Carbon::parse('2026-12-03 01:00:00', 'UTC'));

        $this->actingAs($this->vendedor())
            ->postJson('/api/ordenes', $this->payload(['fecha_sugerida_vendedor' => '2026-12-02']))
            ->assertCreated();
    }

    public function test_la_orden_que_se_crea_sola_al_firmar_no_se_frena(): void
    {
        // El vendedor mandó el enlace con fecha del 1 y el cliente firmó el 2:
        // OrdenDelAnexo llama a store con la marca y la orden se crea igual.
        $this->esLaMananaDel2();
        $v = $this->vendedor();

        $req = Request::create('/api/ordenes', 'POST', $this->payload(['fecha_sugerida_vendedor' => '2026-12-01']));
        $req->headers->set('Accept', 'application/json');
        $req->setUserResolver(fn () => $v);
        $req->attributes->set('orden_del_anexo', true);
        // Al registrar la petición, Laravel le vuelve a poner el usuario de la
        // sesión (AuthServiceProvider): el vendedor tiene que ser ese.
        $this->actingAs($v);
        $this->app->instance('request', $req);

        $respuesta = $this->app->make(OrdenController::class)->store($req);

        $this->assertSame(201, $respuesta->getStatusCode());
        $this->assertSame('2026-12-01', Orden::first()->fecha_sugerida_vendedor->toDateString());
    }

    public function test_esa_marca_no_se_puede_mandar_desde_afuera(): void
    {
        $this->esLaMananaDel2();

        $this->actingAs($this->vendedor())
            ->postJson('/api/ordenes', $this->payload([
                'fecha_sugerida_vendedor' => '2026-12-01',
                'orden_del_anexo'         => true,
            ]))
            ->assertStatus(422);
    }

    public function test_editar_una_orden_vieja_sin_tocar_la_fecha_no_se_frena(): void
    {
        $this->esLaMananaDel2();
        $v = $this->vendedor();
        $id = $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['fecha_sugerida_vendedor' => '2026-12-05']))
            ->assertCreated()->json('id');
        // Una orden de antes, con la fecha prometida ya pasada.
        DB::table('ordenes')->where('id', $id)->update(['fecha_sugerida_vendedor' => '2026-11-20']);

        $this->actingAs($v)->patchJson("/api/ordenes/{$id}", [
            'notas'                   => 'El cliente pide que llamen antes',
            'fecha_sugerida_vendedor' => '2026-11-20',
        ])->assertOk();

        $this->assertSame('El cliente pide que llamen antes', Orden::find($id)->notas);
    }

    public function test_editar_y_cambiar_la_fecha_a_un_dia_pasado_se_frena(): void
    {
        $this->esLaMananaDel2();
        $v = $this->vendedor();
        $id = $this->actingAs($v)->postJson('/api/ordenes', $this->payload(['fecha_sugerida_vendedor' => '2026-12-05']))
            ->assertCreated()->json('id');

        $this->actingAs($v)->patchJson("/api/ordenes/{$id}", ['fecha_sugerida_vendedor' => '2026-11-30'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('fecha_sugerida_vendedor');
        $this->assertSame('2026-12-05', Orden::find($id)->fecha_sugerida_vendedor->toDateString());

        $this->actingAs($v)->patchJson("/api/ordenes/{$id}", ['fecha_sugerida_vendedor' => '2026-12-12'])
            ->assertOk();
        $this->assertSame('2026-12-12', Orden::find($id)->fecha_sugerida_vendedor->toDateString());
    }

    public function test_la_regla_sola(): void
    {
        $this->esLaMananaDel2();

        FechaPrometida::frenarSiYaPaso(null, [], 'f');
        FechaPrometida::frenarSiYaPaso('2026-12-02', [], 'f');
        FechaPrometida::frenarSiYaPaso('2026-11-01', ['2026-11-01 00:00:00'], 'f');

        $this->expectException(ValidationException::class);
        FechaPrometida::frenarSiYaPaso('2026-11-01', ['2026-11-02'], 'f');
    }

    /**
     * Capacidad del taller (Fase 2 paso 5, 2026-12-22): si el vendedor promete antes de lo que
     * alcanza el taller y lo confirma, la orden lo guarda y lo dice en su chat.
     */
    public function test_prometer_antes_de_lo_que_alcanza_el_taller_queda_anotado(): void
    {
        $this->esLaMananaDel2();
        Schema::table('ordenes', fn (Blueprint $t) => $t->date('fecha_taller_sugerida')->nullable());
        Schema::create('orden_mensajes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->text('mensaje'); $t->string('imagen_url')->nullable(); $t->json('mencionados')->nullable(); $t->timestamps();
        });
        $v = $this->vendedor();

        $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'fecha_sugerida_vendedor' => '2026-12-05', 'fecha_taller_sugerida' => '2026-12-12',
        ]))->assertCreated();
        $orden = Orden::latest('id')->first();
        $this->assertSame('2026-12-12', substr((string) DB::table('ordenes')->where('id', $orden->id)->value('fecha_taller_sugerida'), 0, 10));
        $msg = DB::table('orden_mensajes')->where('orden_id', $orden->id)->value('mensaje');
        $this->assertStringContainsString('5 de diciembre', $msg);
        $this->assertStringContainsString('12 de diciembre', $msg);

        // Si la fecha prometida no es antes (o no vino nada), no se anota.
        $this->travel(1)->minutes();
        $this->actingAs($v)->postJson('/api/ordenes', $this->payload([
            'fecha_sugerida_vendedor' => '2026-12-20', 'fecha_taller_sugerida' => '2026-12-12',
        ]))->assertCreated();
        $otra = Orden::latest('id')->first();
        $this->assertNull(DB::table('ordenes')->where('id', $otra->id)->value('fecha_taller_sugerida'));
        $this->assertSame(0, DB::table('orden_mensajes')->where('orden_id', $otra->id)->count());
    }
}
