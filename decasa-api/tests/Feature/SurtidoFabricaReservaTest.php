<?php

namespace Tests\Feature;

use App\Models\Inventario;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Un surtido "desde fábrica" reserva stock en la fábrica al crearse (para que
 * nadie más se lo lleve mientras el vendedor de destino valida). Esa reserva
 * tiene que soltarse sea lo que decida el vendedor: si acepta, se convierte en
 * salida real; si rechaza, se libera sin más.
 *
 * `Surtido::fuente_fabrica` no estaba en el `$fillable` del modelo: `crear()`
 * SÍ reservaba (usa la variable local del request, no el modelo), pero
 * `aceptar()` y `rechazar()` leen `$surtido->fuente_fabrica` de la fila
 * guardada — que, al no persistirse, siempre volvía `false`. Resultado: la
 * reserva de fábrica se hacía siempre, y no se soltaba nunca, sin importar
 * qué respondiera el vendedor.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class SurtidoFabricaReservaTest extends TestCase
{
    private const FABRICA = 1;
    private const NORTE   = 2;
    private const PRODUCTO = 5;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('es_fabrica')->default(false);
        });
        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('rol')->default('vendedor');
            $t->unsignedBigInteger('tienda_default_id')->nullable();
            $t->boolean('activo')->default(true);
            $t->boolean('acceso_surtir')->default(false);
            $t->boolean('acceso_reserva')->default(false);
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('activo')->default(true);
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            $t->integer('stock_minimo')->default(0);
        });
        Schema::create('inventario_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->unsignedBigInteger('variante_id')->nullable();
            $t->string('tipo'); $t->integer('cantidad'); $t->string('motivo')->nullable();
            $t->unsignedBigInteger('usuario_id')->nullable(); $t->timestamps();
        });
        Schema::create('surtidos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('supervisor_id')->nullable();
            $t->string('notas')->nullable(); $t->string('estado')->default('enviado');
            $t->timestamp('programado_para')->nullable();
            $t->boolean('fuente_fabrica')->default(false);
            $t->timestamp('cancelado_at')->nullable();
            $t->unsignedBigInteger('cancelado_por_id')->nullable();
            $t->string('motivo_cancelacion')->nullable();
            $t->timestamps();
        });
        Schema::create('surtido_tiendas', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('surtido_id'); $t->unsignedBigInteger('tienda_id');
            $t->unsignedBigInteger('vendedor_validador_id');
            $t->string('estado')->default('pendiente');
            $t->string('notas_vendedor')->nullable(); $t->timestamp('respondido_at')->nullable();
        });
        Schema::create('surtido_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('surtido_tienda_id'); $t->unsignedBigInteger('producto_id');
            $t->unsignedBigInteger('variante_id')->nullable(); $t->unsignedBigInteger('combo_config_id')->nullable();
            $t->integer('cantidad'); $t->integer('cantidad_aceptada')->nullable();
            $t->text('especificaciones')->nullable();
            $t->boolean('variante_apartada')->default(false);
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->string('tipo', 50); $t->string('titulo'); $t->text('mensaje');
            $t->boolean('leida')->default(false); $t->boolean('urgente')->default(false);
            $t->text('datos')->nullable(); $t->timestamps();
        });

        // Lo que mira StockVariantes::cuadrar al aceptar desde la fábrica.
        Schema::create('producto_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->string('nombre_color')->nullable();
            $t->string('medida')->nullable(); $t->boolean('activo')->default(true);
        });
        Schema::create('inventario_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('variante_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            $t->integer('stock_minimo')->default(0);
        });
        Schema::create('producto_variante_configs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id');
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

        DB::table('tiendas')->insert([
            ['id' => self::FABRICA, 'nombre' => 'Bodega Fábrica', 'es_fabrica' => true],
            ['id' => self::NORTE,   'nombre' => 'Decasa Norte',   'es_fabrica' => false],
        ]);
        DB::table('productos')->insert(['id' => self::PRODUCTO, 'nombre' => 'Base 2K']);
        Inventario::create(['producto_id' => self::PRODUCTO, 'tienda_id' => self::FABRICA, 'cantidad_disponible' => 10, 'cantidad_reservada' => 0]);

        Queue::fake(); // el push de la notificación sale por cola; aquí no se manda a ningún lado
    }

    private function supervisor(): Usuario
    {
        return Usuario::create(['nombre' => 'Sup', 'rol' => 'supervisor', 'acceso_surtir' => true, 'created_at' => now()]);
    }

    private function validador(): Usuario
    {
        return Usuario::create(['nombre' => 'Validador Norte', 'rol' => 'vendedor', 'tienda_default_id' => self::NORTE, 'created_at' => now()]);
    }

    private function crearSurtido(Usuario $supervisor, Usuario $validador): int
    {
        $r = $this->actingAs($supervisor)->postJson('/api/inventario/surtir', [
            'fuente_fabrica' => true,
            'tiendas' => [[
                'tienda_id'              => self::NORTE,
                'vendedor_validador_id'  => $validador->id,
                'items'                  => [['producto_id' => self::PRODUCTO, 'cantidad' => 3]],
            ]],
        ])->assertCreated();

        return $r->json('tiendas.0.id');
    }

    private function inventarioFabrica(): Inventario
    {
        return Inventario::where('producto_id', self::PRODUCTO)->where('tienda_id', self::FABRICA)->first();
    }

    public function test_crear_reserva_en_fabrica(): void
    {
        $this->crearSurtido($this->supervisor(), $this->validador());

        $this->assertSame(3, $this->inventarioFabrica()->cantidad_reservada);
        $this->assertSame(10, $this->inventarioFabrica()->cantidad_disponible);
    }

    public function test_aceptar_libera_la_reserva_de_fabrica_y_descuenta_lo_aceptado(): void
    {
        $validador = $this->validador();
        $stId = $this->crearSurtido($this->supervisor(), $validador);

        $this->actingAs($validador)
            ->patchJson("/api/inventario/surtido-tiendas/{$stId}/aceptar", ['notas_vendedor' => 'Todo llegó bien'])
            ->assertOk();

        $fab = $this->inventarioFabrica();
        $this->assertSame(0, $fab->cantidad_reservada, 'la reserva de fábrica debía soltarse al aceptar');
        $this->assertSame(7, $fab->cantidad_disponible, 'lo aceptado sí debe salir de disponible');

        $destino = Inventario::where('producto_id', self::PRODUCTO)->where('tienda_id', self::NORTE)->first();
        $this->assertSame(3, $destino->cantidad_disponible);
    }

    public function test_rechazar_libera_la_reserva_de_fabrica_sin_tocar_disponible(): void
    {
        $validador = $this->validador();
        $stId = $this->crearSurtido($this->supervisor(), $validador);

        $this->actingAs($validador)
            ->patchJson("/api/inventario/surtido-tiendas/{$stId}/rechazar", ['notas_vendedor' => 'No era lo pedido'])
            ->assertOk();

        $fab = $this->inventarioFabrica();
        $this->assertSame(0, $fab->cantidad_reservada, 'la reserva de fábrica debía soltarse al rechazar');
        $this->assertSame(10, $fab->cantidad_disponible, 'nada salió: no se aceptó nada');
    }

    /**
     * La variante es opcional al surtir (usuario, 2026-12-04). Un producto con
     * unidades marcadas de una tela se puede mandar sin escoger tela; lo que
     * sale baja el total y lo marcado se recorta hasta que quepa, como al
     * vender o trasladar sin variante.
     */
    public function test_se_surte_sin_variante_aunque_el_producto_tenga_variantes(): void
    {
        DB::table('producto_variantes')->insert(['id' => 30, 'producto_id' => self::PRODUCTO, 'nombre_color' => 'Gris']);
        // 10 en la fábrica, las 10 marcadas Gris.
        DB::table('inventario_variantes')->insert(['variante_id' => 30, 'tienda_id' => self::FABRICA, 'cantidad_disponible' => 10]);

        $validador = $this->validador();
        $stId = $this->crearSurtido($this->supervisor(), $validador); // 3, sin variante

        $this->actingAs($validador)
            ->patchJson("/api/inventario/surtido-tiendas/{$stId}/aceptar", ['notas_vendedor' => 'Llegó'])
            ->assertOk();

        $this->assertSame(7, $this->inventarioFabrica()->cantidad_disponible);
        $this->assertSame(7, (int) DB::table('inventario_variantes')
            ->where('variante_id', 30)->where('tienda_id', self::FABRICA)->value('cantidad_disponible'),
            'lo marcado Gris no puede quedar por encima del total de la fábrica');

        // En la tienda llega sin variante: suma al total, sin marcar tela.
        $destino = Inventario::where('producto_id', self::PRODUCTO)->where('tienda_id', self::NORTE)->first();
        $this->assertSame(3, $destino->cantidad_disponible);
        $this->assertFalse(DB::table('inventario_variantes')->where('tienda_id', self::NORTE)->exists());
    }

    public function test_sin_stock_suficiente_el_mensaje_dice_el_producto(): void
    {
        $this->actingAs($this->supervisor())->postJson('/api/inventario/surtir', [
            'fuente_fabrica' => true,
            'tiendas' => [[
                'tienda_id'             => self::NORTE,
                'vendedor_validador_id' => $this->validador()->id,
                'items'                 => [['producto_id' => self::PRODUCTO, 'cantidad' => 11]],
            ]],
        ])->assertStatus(422)->assertJsonPath('message', 'No hay suficiente Base 2K libre en la Reserva: hay 10 y se piden 11.');
    }

    /**
     * Quitar stock de la Reserva no se puede llevar lo apartado por un surtido
     * que la tienda todavía no recibe: al aceptarlo, la fábrica quedaba en negativo.
     */
    public function test_la_salida_de_la_reserva_no_toca_lo_apartado_por_un_surtido(): void
    {
        $sup = $this->supervisor();
        $sup->forceFill(['acceso_reserva' => true])->save();
        $this->crearSurtido($sup, $this->validador()); // aparta 3 de 10

        $this->actingAs($sup)->postJson('/api/reserva/salida', ['producto_id' => self::PRODUCTO, 'cantidad' => 8])
            ->assertStatus(422);
        $this->assertSame(10, $this->inventarioFabrica()->cantidad_disponible);

        $this->actingAs($sup)->postJson('/api/reserva/salida', ['producto_id' => self::PRODUCTO, 'cantidad' => 7])
            ->assertOk();
        $this->assertSame(3, $this->inventarioFabrica()->cantidad_disponible);
    }

    private function surtirVariante(Usuario $sup, Usuario $validador, int $cantidad, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($sup)->postJson('/api/inventario/surtir', $extra + [
            'fuente_fabrica' => true,
            'tiendas' => [[
                'tienda_id'             => self::NORTE,
                'vendedor_validador_id' => $validador->id,
                'items'                 => [['producto_id' => self::PRODUCTO, 'variante_id' => 30, 'cantidad' => $cantidad]],
            ]],
        ]);
    }

    private function varianteFabrica(): object
    {
        return DB::table('inventario_variantes')->where('variante_id', 30)->where('tienda_id', self::FABRICA)->first();
    }

    /** La tela se aparta al crear: dos surtidos no pueden prometer la misma unidad. */
    public function test_la_variante_se_aparta_al_crear_y_se_suelta_al_aceptar(): void
    {
        DB::table('producto_variantes')->insert(['id' => 30, 'producto_id' => self::PRODUCTO, 'nombre_color' => 'Gris']);
        DB::table('inventario_variantes')->insert(['variante_id' => 30, 'tienda_id' => self::FABRICA, 'cantidad_disponible' => 4]);

        $sup = $this->supervisor();
        $validador = $this->validador();
        $stId = $this->surtirVariante($sup, $validador, 3)->assertCreated()->json('tiendas.0.id');
        $this->assertSame(3, (int) $this->varianteFabrica()->cantidad_reservada);

        // Queda 1 Gris libre: un segundo surtido de 2 Gris ya no cabe.
        $this->surtirVariante($sup, $validador, 2)->assertStatus(422);

        $this->actingAs($validador)
            ->patchJson("/api/inventario/surtido-tiendas/{$stId}/aceptar", ['notas_vendedor' => 'Llegó'])
            ->assertOk();

        $v = $this->varianteFabrica();
        $this->assertSame(0, (int) $v->cantidad_reservada);
        $this->assertSame(1, (int) $v->cantidad_disponible);
    }

    /** Cancelar suelta lo apartado (total y tela) y avisa al validador. */
    public function test_cancelar_un_surtido_suelta_lo_apartado(): void
    {
        DB::table('producto_variantes')->insert(['id' => 30, 'producto_id' => self::PRODUCTO, 'nombre_color' => 'Gris']);
        DB::table('inventario_variantes')->insert(['variante_id' => 30, 'tienda_id' => self::FABRICA, 'cantidad_disponible' => 4]);

        $sup = $this->supervisor();
        $validador = $this->validador();
        $surtidoId = $this->surtirVariante($sup, $validador, 3)->assertCreated()->json('id');

        $this->actingAs($sup)->postJson("/api/inventario/surtidos/{$surtidoId}/cancelar", ['motivo' => 'Se mandó por otro lado'])
            ->assertOk()
            ->assertJsonPath('estado', 'cancelado')
            ->assertJsonPath('tiendas.0.estado', 'cancelado');

        $this->assertSame(0, $this->inventarioFabrica()->cantidad_reservada);
        $this->assertSame(10, $this->inventarioFabrica()->cantidad_disponible);
        $this->assertSame(0, (int) $this->varianteFabrica()->cantidad_reservada);
        $this->assertTrue(DB::table('notificaciones')->where('tipo', 'surtido_cancelado')->where('usuario_id', $validador->id)->exists());

        // Ya cancelado: ni otra cancelación ni aceptarlo.
        $this->actingAs($sup)->postJson("/api/inventario/surtidos/{$surtidoId}/cancelar", ['motivo' => 'otra vez'])->assertStatus(422);
    }

    /** Lo que una tienda ya aceptó no se toca; se cancela solo lo pendiente. */
    public function test_cancelar_deja_lo_que_otra_tienda_ya_acepto(): void
    {
        DB::table('tiendas')->insert(['id' => 3, 'nombre' => 'El Edén', 'es_fabrica' => false]);
        $sup = $this->supervisor();
        $v1 = $this->validador();
        $v2 = Usuario::create(['nombre' => 'Validador Edén', 'rol' => 'vendedor', 'tienda_default_id' => 3, 'created_at' => now()]);

        $r = $this->actingAs($sup)->postJson('/api/inventario/surtir', [
            'fuente_fabrica' => true,
            'tiendas' => [
                ['tienda_id' => self::NORTE, 'vendedor_validador_id' => $v1->id, 'items' => [['producto_id' => self::PRODUCTO, 'cantidad' => 2]]],
                ['tienda_id' => 3,           'vendedor_validador_id' => $v2->id, 'items' => [['producto_id' => self::PRODUCTO, 'cantidad' => 3]]],
            ],
        ])->assertCreated();

        $this->actingAs($v1)->patchJson('/api/inventario/surtido-tiendas/' . $r->json('tiendas.0.id') . '/aceptar', ['notas_vendedor' => 'ok'])->assertOk();
        $this->actingAs($sup)->postJson('/api/inventario/surtidos/' . $r->json('id') . '/cancelar', ['motivo' => 'El Edén cerró'])
            ->assertOk()->assertJsonPath('estado', 'completado');

        $fab = $this->inventarioFabrica();
        $this->assertSame(8, $fab->cantidad_disponible);
        $this->assertSame(0, $fab->cantidad_reservada);
    }

    /** Un surtido programado no le sale a la tienda antes de su fecha. */
    public function test_un_surtido_programado_no_se_ve_ni_se_acepta_antes_de_su_fecha(): void
    {
        $validador = $this->validador();
        $r = $this->actingAs($this->supervisor())->postJson('/api/inventario/surtir', [
            'fuente_fabrica'  => true,
            'programado_para' => now()->addDay()->toDateTimeString(),
            'tiendas' => [[
                'tienda_id' => self::NORTE, 'vendedor_validador_id' => $validador->id,
                'items' => [['producto_id' => self::PRODUCTO, 'cantidad' => 3]],
            ]],
        ])->assertCreated();

        $this->actingAs($validador)->getJson('/api/inventario/surtidos/pendientes')->assertOk()->assertJsonCount(0);
        $this->actingAs($validador)
            ->patchJson('/api/inventario/surtido-tiendas/' . $r->json('tiendas.0.id') . '/aceptar', ['notas_vendedor' => 'x'])
            ->assertStatus(422);

        DB::table('surtidos')->update(['estado' => 'enviado']);
        $this->actingAs($validador)->getJson('/api/inventario/surtidos/pendientes')->assertOk()->assertJsonCount(1);
    }

    /**
     * Quien tiene la Reserva mueve las variantes de la fábrica (antes solo el
     * supervisor), pero no las de una tienda que no es suya.
     */
    public function test_quien_tiene_la_reserva_mueve_variantes_de_la_fabrica_y_no_de_otra_tienda(): void
    {
        DB::table('producto_variantes')->insert(['id' => 30, 'producto_id' => self::PRODUCTO, 'nombre_color' => 'Gris']);
        DB::table('inventario_variantes')->insert([
            ['variante_id' => 30, 'tienda_id' => self::FABRICA, 'cantidad_disponible' => 4],
            ['variante_id' => 30, 'tienda_id' => self::NORTE,   'cantidad_disponible' => 4],
        ]);
        $bodega = Usuario::create(['nombre' => 'Bodeguero', 'rol' => 'ebanista', 'acceso_reserva' => true, 'created_at' => now()]);
        $vendedor = $this->validador();

        $this->actingAs($bodega)->postJson('/api/inventario/variantes/salida', ['variante_id' => 30, 'tienda_id' => self::FABRICA, 'cantidad' => 1])
            ->assertCreated();
        $this->actingAs($bodega)->postJson('/api/inventario/variantes/salida', ['variante_id' => 30, 'tienda_id' => self::NORTE, 'cantidad' => 1])
            ->assertForbidden();
        // El vendedor sin Reserva no toca la fábrica.
        $this->actingAs($vendedor)->postJson('/api/inventario/variantes/salida', ['variante_id' => 30, 'tienda_id' => self::FABRICA, 'cantidad' => 1])
            ->assertForbidden();
    }

    // ── Recomendaciones de surtido con lo que hay en la Reserva (Fase 2 paso 4, 2026-12-22) ──

    public function test_las_recomendaciones_dicen_cuanto_hay_en_la_reserva_y_no_recomiendan_la_fabrica(): void
    {
        Schema::table('tiendas', fn (Blueprint $t) => $t->boolean('activa')->default(true));
        Schema::table('productos', function (Blueprint $t) { $t->string('categoria')->nullable(); $t->string('foto_url')->nullable(); });
        Schema::create('ordenes', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('tienda_id'); $t->string('estado'); $t->timestamps(); });
        Schema::create('orden_items', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('producto_id')->nullable(); $t->integer('cantidad'); });

        // Norte vendió 9 en 90 días (3 al mes), tiene 0; la Reserva tiene 10 libres (y un mínimo propio)
        $o = DB::table('ordenes')->insertGetId(['tienda_id' => self::NORTE, 'estado' => 'entregado', 'created_at' => now()->subDays(20)]);
        DB::table('orden_items')->insert(['orden_id' => $o, 'producto_id' => self::PRODUCTO, 'cantidad' => 9]);
        Inventario::create(['producto_id' => self::PRODUCTO, 'tienda_id' => self::NORTE, 'cantidad_disponible' => 0, 'cantidad_reservada' => 0]);
        DB::table('inventario')->where('tienda_id', self::FABRICA)->update(['stock_minimo' => 50]);

        $r = $this->actingAs($this->supervisor())->getJson('/api/inventario/recomendaciones')->assertOk()->json();

        $this->assertCount(1, $r['tiendas']);
        $norte = $r['tiendas'][0];
        $this->assertSame(self::NORTE, $norte['tienda_id']);
        $this->assertSame(3, $norte['productos'][0]['faltante']);
        $this->assertSame(10, $norte['productos'][0]['en_reserva']);
        $this->assertSame(3, $norte['para_surtir'][0]['cantidad']);
    }
}
