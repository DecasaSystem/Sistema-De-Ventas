<?php

namespace Tests\Feature;

use App\Models\Inventario;
use App\Models\Produccion;
use App\Models\ProduccionPaso;
use App\Models\Producto;
use App\Models\ProductoVariante;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Producir contra stock: fabricar para la Reserva de Fábrica, sin cliente ni
 * orden. Usa el mismo flujo de pasos que cualquier producción; al completar
 * el último, las unidades entran al inventario de fábrica en vez de a
 * "listo para entrega".
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class ProducirParaReservaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('gestiona_produccion')->default(false); $t->boolean('acceso_produccion')->default(false);
            $t->boolean('ve_todas_ordenes')->default(true); $t->boolean('apto_produccion')->default(false);
            $t->boolean('no_usa_programa')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('comisiones_compartidas')->default(false);
            $t->boolean('es_fabrica')->default(false);
        });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('categoria')->nullable();
            $t->decimal('precio_base', 12, 2)->default(0);
            $t->boolean('es_tapizado')->default(false); $t->boolean('tiene_tallas')->default(false);
            $t->boolean('activo')->default(true); $t->timestamp('created_at')->nullable();
        });
        Schema::create('producto_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->string('marca', 100)->nullable();
            $t->string('marca_tela', 100)->nullable(); $t->string('nombre_color', 100)->nullable();
            $t->string('medida', 50)->nullable(); $t->decimal('precio_variante', 12, 2)->nullable();
            $t->string('foto_url', 500)->nullable(); $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('catalogo_telas', function (Blueprint $t) {
            $t->id(); $t->string('marca', 100); $t->string('tipo', 100); $t->string('color', 100);
            $t->boolean('activo')->default(true); $t->decimal('metros_disponibles', 10, 2)->default(0);
            $t->decimal('metros_reservados', 10, 2)->default(0); $t->timestamps();
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            $t->integer('stock_minimo')->default(0);
        });
        Schema::create('inventario_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('variante_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            $t->integer('stock_minimo')->default(0);
        });
        Schema::create('inventario_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->unsignedBigInteger('variante_id')->nullable();
            $t->string('tipo'); $t->integer('cantidad'); $t->string('motivo')->nullable();
            $t->unsignedBigInteger('usuario_id')->nullable(); $t->timestamps();
        });
        Schema::create('produccion', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_item_id')->nullable();
            $t->string('destino')->default('orden');
            $t->unsignedBigInteger('producto_id')->nullable(); $t->unsignedBigInteger('variante_id')->nullable();
            $t->unsignedBigInteger('combo_config_id')->nullable(); $t->string('variante_detalle')->nullable();
            $t->unsignedInteger('cantidad')->default(1); $t->json('specs')->nullable();
            $t->unsignedBigInteger('creado_por')->nullable(); $t->timestamp('depositado_at')->nullable();
            $t->date('fecha_inicio')->nullable(); $t->date('fecha_compromiso')->nullable();
            $t->date('fecha_real')->nullable();
            $t->string('estado')->default('pendiente'); $t->text('motivo_retraso')->nullable();
            $t->unsignedBigInteger('despachado_por')->nullable();
        });
        Schema::create('produccion_pasos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('produccion_id'); $t->string('tipo_proceso');
            $t->string('linea')->default('normal');
            $t->unsignedTinyInteger('orden')->default(1); $t->string('estado')->default('pendiente');
            $t->timestamp('iniciado_at')->nullable(); $t->timestamp('completado_at')->nullable();
            $t->unsignedBigInteger('completado_por')->nullable(); $t->json('trabajadores')->nullable();
            $t->unsignedTinyInteger('rechazos')->default(0); $t->text('ultimo_rechazo')->nullable();
            $t->unsignedBigInteger('rechazado_por_id')->nullable(); $t->timestamp('rechazado_at')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('tipo_proceso_id');
            $t->string('linea')->default('ambas');
        });
        Schema::create('configuracion', function (Blueprint $t) {
            $t->string('clave')->primary(); $t->text('valor');
        });
        Schema::create('tipos_proceso', function (Blueprint $t) {
            $t->id(); $t->string('clave'); $t->string('nombre'); $t->boolean('activo')->default(true);
            $t->unsignedTinyInteger('orden')->default(1); $t->string('descripcion')->nullable();
        });
        Schema::create('paso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('paso_id'); $t->unsignedBigInteger('usuario_id');
            $t->unsignedBigInteger('asignado_por')->nullable(); $t->timestamp('asignado_at')->nullable();
            $t->decimal('horas', 8, 2)->nullable(); $t->unsignedTinyInteger('calidad')->nullable();
            $t->string('comentario', 300)->nullable();
            $t->unsignedBigInteger('calificado_por')->nullable(); $t->timestamp('calificado_at')->nullable();
            $t->timestamps();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo'); $t->string('titulo');
            $t->text('mensaje'); $t->boolean('leida')->default(false); $t->boolean('urgente')->default(false);
            $t->json('datos')->nullable(); $t->timestamps();
        });
        Schema::create('orden_fijadas', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id');
        });

        DB::table('tiendas')->insert(['id' => 1, 'nombre' => 'Fábrica', 'es_fabrica' => true]);
        DB::table('tipos_proceso')->insert([
            ['id' => 1, 'clave' => 'ebanisteria', 'nombre' => 'Ebanistería', 'activo' => true, 'orden' => 1],
            ['id' => 2, 'clave' => 'tapizado',    'nombre' => 'Tapizado',    'activo' => true, 'orden' => 2],
            ['id' => 3, 'clave' => 'despacho',    'nombre' => 'Despacho',    'activo' => true, 'orden' => 3],
        ]);
    }

    private function jefe(): Usuario
    {
        return Usuario::create(['nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x', 'rol' => 'supervisor',
                                'gestiona_produccion' => true, 'acceso_produccion' => true, 'created_at' => now()]);
    }

    private function trabajador(array $procesos): Usuario
    {
        $u = Usuario::create(['nombre' => 'Adrián', 'email' => uniqid() . '@d.com', 'password' => 'x', 'rol' => 'trabajador',
                              'apto_produccion' => true, 'created_at' => now()]);
        foreach ($procesos as $tipoProcesoId) {
            DB::table('proceso_trabajadores')->insert(['usuario_id' => $u->id, 'tipo_proceso_id' => $tipoProcesoId]);
        }
        return $u;
    }

    public function test_solo_quien_gestiona_produccion_puede_producir(): void
    {
        $vendedor = Usuario::create(['nombre' => 'V', 'email' => 'v@d.com', 'password' => 'x', 'rol' => 'vendedor', 'created_at' => now()]);

        $this->actingAs($vendedor)->postJson('/api/produccion/producir', [
            'modo' => 'catalogo', 'producto_id' => 1, 'cantidad' => 1,
            'pasos' => [['tipo_proceso' => 'ebanisteria', 'orden' => 1]],
        ])->assertStatus(403);
    }

    public function test_producir_crea_la_produccion_sin_orden_y_arranca_el_primer_paso(): void
    {
        $producto = Producto::create(['nombre' => 'Consola alistonada', 'categoria' => 'consolas', 'precio_base' => 500000]);

        $resp = $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
            'modo' => 'catalogo',
            'producto_id' => $producto->id,
            'cantidad' => 3,
            'pasos' => [
                ['tipo_proceso' => 'ebanisteria', 'orden' => 1],
                ['tipo_proceso' => 'tapizado', 'orden' => 2],
            ],
        ])->assertStatus(201)->json();

        $this->assertSame('reserva', $resp['destino']);
        $this->assertNull($resp['orden_item_id']);
        $this->assertSame('en_proceso', $resp['estado']);
        $this->assertSame(3, $resp['cantidad']);

        $prod = Produccion::find($resp['id']);
        // Sin paso de despacho: para la Reserva no hay entrega.
        $this->assertSame(2, ProduccionPaso::where('produccion_id', $prod->id)->count());
        $this->assertSame(0, ProduccionPaso::where('produccion_id', $prod->id)->where('tipo_proceso', 'despacho')->count());
        $this->assertSame('en_proceso', ProduccionPaso::where('produccion_id', $prod->id)->where('orden', 1)->value('estado'));
    }

    public function test_al_completar_todos_los_pasos_las_unidades_entran_a_la_reserva(): void
    {
        $producto = Producto::create(['nombre' => 'Consola alistonada', 'categoria' => 'consolas', 'precio_base' => 500000]);
        $ebanista = $this->trabajador([1]);
        $tapicero = $this->trabajador([2]);

        $prodId = $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
            'modo' => 'catalogo', 'producto_id' => $producto->id, 'cantidad' => 4,
            'pasos' => [
                ['tipo_proceso' => 'ebanisteria', 'orden' => 1],
                ['tipo_proceso' => 'tapizado', 'orden' => 2],
            ],
        ])->json('id');

        $pasoEbanisteria = ProduccionPaso::where('produccion_id', $prodId)->where('orden', 1)->first();
        $pasoTapizado     = ProduccionPaso::where('produccion_id', $prodId)->where('orden', 2)->first();

        $this->actingAs($ebanista)->patchJson("/api/produccion/pasos/{$pasoEbanisteria->id}/completar", [
            'trabajadores' => [['usuario_id' => $ebanista->id, 'horas' => 4]],
        ])->assertOk();

        // A media producción no hay nada en la Reserva todavía.
        $this->assertNull(Inventario::where('producto_id', $producto->id)->where('tienda_id', 1)->first());
        $this->assertSame('en_proceso', $pasoTapizado->fresh()->estado);

        $this->actingAs($tapicero)->patchJson("/api/produccion/pasos/{$pasoTapizado->id}/completar", [
            'trabajadores' => [['usuario_id' => $tapicero->id, 'horas' => 3]],
        ])->assertOk();

        $prod = Produccion::find($prodId);
        $this->assertSame('en_reserva', $prod->estado);
        $this->assertNotNull($prod->depositado_at);

        $inv = Inventario::where('producto_id', $producto->id)->where('tienda_id', 1)->first();
        $this->assertNotNull($inv);
        $this->assertSame(4, $inv->cantidad_disponible);

        $this->assertSame(1, DB::table('inventario_movimientos')
            ->where('producto_id', $producto->id)->where('tipo', 'entrada')
            ->where('motivo', "Producción interna #{$prodId}")->count());
    }

    public function test_producir_con_tela_nueva_crea_la_variante_y_deposita_el_desglose(): void
    {
        $producto = Producto::create(['nombre' => 'Sofá Mónaco', 'categoria' => 'sofas', 'precio_base' => 1500000, 'es_tapizado' => true]);
        $ebanista = $this->trabajador([1]);

        $resp = $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
            'modo' => 'catalogo', 'producto_id' => $producto->id, 'cantidad' => 2,
            'variante_nueva' => ['marca' => 'Doytex', 'marca_tela' => 'Lino', 'nombre_color' => 'Gris'],
            'pasos' => [['tipo_proceso' => 'ebanisteria', 'orden' => 1]],
        ])->assertStatus(201)->json();

        $this->assertNotNull($resp['variante_id']);
        $variante = ProductoVariante::find($resp['variante_id']);
        $this->assertSame('Lino', $variante->marca_tela);
        $this->assertSame('Gris', $variante->nombre_color);

        $paso = ProduccionPaso::where('produccion_id', $resp['id'])->first();
        $this->actingAs($ebanista)->patchJson("/api/produccion/pasos/{$paso->id}/completar", [
            'trabajadores' => [['usuario_id' => $ebanista->id, 'horas' => 2]],
        ])->assertOk();

        $this->assertSame(2, Inventario::where('producto_id', $producto->id)->where('tienda_id', 1)->value('cantidad_disponible'));
        $this->assertSame(2, DB::table('inventario_variantes')
            ->where('variante_id', $variante->id)->where('tienda_id', 1)->value('cantidad_disponible'));

        // La tela nueva queda además en el catálogo de telas.
        $this->assertSame(1, DB::table('catalogo_telas')
            ->where('marca', 'Doytex')->where('tipo', 'Lino')->where('color', 'Gris')->count());
    }

    public function test_producir_un_producto_nuevo_lo_crea_en_el_catalogo(): void
    {
        $resp = $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
            'modo' => 'nuevo',
            'nuevo' => ['nombre' => 'Butaca Roma', 'categoria' => 'sillas', 'precio_base' => 300000],
            'cantidad' => 1,
            'pasos' => [['tipo_proceso' => 'ebanisteria', 'orden' => 1]],
        ])->assertStatus(201)->json();

        $producto = Producto::find($resp['producto_id']);
        $this->assertNotNull($producto);
        $this->assertSame('Butaca Roma', $producto->nombre);
        $this->assertTrue((bool) $producto->activo);

        // El inventario base de fábrica ya existe, aunque siga en 0 hasta que
        // se depositen las unidades.
        $this->assertNotNull(Inventario::where('producto_id', $producto->id)->where('tienda_id', 1)->first());
    }

    public function test_no_se_puede_producir_solo_con_el_paso_de_despacho(): void
    {
        $producto = Producto::create(['nombre' => 'Consola', 'categoria' => 'consolas', 'precio_base' => 500000]);

        $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
            'modo' => 'catalogo', 'producto_id' => $producto->id, 'cantidad' => 1,
            'pasos' => [['tipo_proceso' => 'despacho', 'orden' => 1]],
        ])->assertStatus(422);
    }

    public function test_producir_sin_pasos_queda_pendiente_y_se_arranca_despues(): void
    {
        $producto = Producto::create(['nombre' => 'Consola', 'categoria' => 'consolas', 'precio_base' => 500000]);
        $jefe     = $this->jefe();

        $res = $this->actingAs($jefe)->postJson('/api/produccion/producir', [
            'modo' => 'catalogo', 'producto_id' => $producto->id, 'cantidad' => 2,
        ])->assertCreated();

        $prodId = $res->json('id');
        $this->assertSame('pendiente', $res->json('estado'));
        $this->assertSame(0, ProduccionPaso::where('produccion_id', $prodId)->count());

        // Los pasos se arman después desde el tablero, como con una pieza de orden.
        $this->actingAs($jefe)->patchJson("/api/produccion/{$prodId}", [
            'estado' => 'en_proceso',
            'pasos'  => [['tipo_proceso' => 'ebanisteria', 'orden' => 1]],
        ])->assertOk();

        $this->assertSame('en_proceso', Produccion::find($prodId)->estado);
        $pasos = ProduccionPaso::where('produccion_id', $prodId)->orderBy('orden')->get();
        $this->assertCount(1, $pasos);
        $this->assertSame('ebanisteria', $pasos[0]->tipo_proceso);
        $this->assertSame('en_proceso', $pasos[0]->estado);
    }

    public function test_al_terminar_el_ultimo_paso_se_puede_mandar_a_despacho_en_vez_de_la_reserva(): void
    {
        $producto    = Producto::create(['nombre' => 'Consola', 'categoria' => 'consolas', 'precio_base' => 500000]);
        $ebanista    = $this->trabajador([1]);
        $despachador = $this->trabajador([3]);

        $prodId = $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
            'modo' => 'catalogo', 'producto_id' => $producto->id, 'cantidad' => 3,
            'pasos' => [['tipo_proceso' => 'ebanisteria', 'orden' => 1]],
        ])->json('id');

        $pasoEbanisteria = ProduccionPaso::where('produccion_id', $prodId)->where('orden', 1)->first();

        $this->actingAs($ebanista)->patchJson("/api/produccion/pasos/{$pasoEbanisteria->id}/completar", [
            'trabajadores'  => [['usuario_id' => $ebanista->id, 'horas' => 4]],
            'destino_final' => 'despacho',
        ])->assertOk();

        // No entró a la Reserva: se le enganchó el paso de despacho.
        $prod = Produccion::find($prodId);
        $this->assertSame('pendiente_despachador', $prod->estado);
        $this->assertNull($prod->depositado_at);
        $this->assertNull(Inventario::where('producto_id', $producto->id)->where('tienda_id', 1)->first());

        $despacho = ProduccionPaso::where('produccion_id', $prodId)->where('tipo_proceso', 'despacho')->first();
        $this->assertNotNull($despacho);
        $this->assertSame('en_proceso', $despacho->estado);
        $this->assertSame(2, (int) $despacho->orden);

        // Al cerrar el despacho queda lista para entrega, sin tocar el stock.
        $this->actingAs($despachador)->patchJson("/api/produccion/pasos/{$despacho->id}/completar", [
            'trabajadores' => [['usuario_id' => $despachador->id, 'horas' => 1]],
        ])->assertOk();

        $prod = Produccion::find($prodId);
        $this->assertSame('listo', $prod->estado);
        $this->assertSame($despachador->id, (int) $prod->despachado_por);
        $this->assertNull($prod->depositado_at);
        $this->assertNull(Inventario::where('producto_id', $producto->id)->where('tienda_id', 1)->first());
    }

    // ── Prefabricados (2026-12-11) ───────────────────────────────────────

    private function prepararPrefabricados(): int
    {
        Schema::table('produccion', fn (Blueprint $t) => $t->unsignedBigInteger('prefabricado_id')->nullable());
        PrefabricadosTest::crearTablasPrefabricados();
        if (! Schema::hasColumn('productos', 'foto_url')) {
            Schema::table('productos', fn (Blueprint $t) => $t->string('foto_url')->nullable());
        }

        return DB::table('prefabricados')->insertGetId(['nombre' => 'Esqueleto consola', 'etapa' => 'ebanisteria', 'cantidad' => 2]);
    }

    public function test_al_terminar_el_taller_puede_entrar_a_prefabricados_sin_tocar_el_inventario(): void
    {
        $preId    = $this->prepararPrefabricados();
        $producto = Producto::create(['nombre' => 'Consola alistonada', 'categoria' => 'consolas', 'precio_base' => 500000]);
        $ebanista = $this->trabajador([1]);

        $prodId = $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
            'modo' => 'catalogo', 'producto_id' => $producto->id, 'cantidad' => 3,
            'pasos' => [['tipo_proceso' => 'ebanisteria', 'orden' => 1]],
        ])->json('id');
        $paso = ProduccionPaso::where('produccion_id', $prodId)->first();

        $this->actingAs($ebanista)->patchJson("/api/produccion/pasos/{$paso->id}/completar", [
            'trabajadores' => [], 'destino_final' => 'prefabricado', 'prefabricado_id' => $preId,
        ])->assertOk();

        $prod = Produccion::find($prodId);
        $this->assertSame('en_reserva', $prod->estado);
        $this->assertSame($preId, (int) $prod->prefabricado_id);
        $this->assertSame(5, (int) DB::table('prefabricados')->where('id', $preId)->value('cantidad'));

        $mov = DB::table('prefabricado_movimientos')->where('prefabricado_id', $preId)->first();
        $this->assertSame('taller', $mov->tipo);
        $this->assertSame(3, (int) $mov->cantidad);
        $this->assertSame($prodId, (int) $mov->produccion_id);

        // No es stock para vender: la Reserva no recibe nada.
        $this->assertNull(Inventario::where('producto_id', $producto->id)->where('tienda_id', 1)->first());
        $this->assertSame(0, DB::table('inventario_movimientos')->count());
    }

    public function test_con_un_prefabricado_archivado_el_paso_no_se_cierra(): void
    {
        $preId = $this->prepararPrefabricados();
        DB::table('prefabricados')->where('id', $preId)->update(['activo' => false]);
        $producto = Producto::create(['nombre' => 'Consola', 'categoria' => 'consolas', 'precio_base' => 1]);

        $prodId = $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
            'modo' => 'catalogo', 'producto_id' => $producto->id, 'cantidad' => 1,
            'pasos' => [['tipo_proceso' => 'ebanisteria', 'orden' => 1]],
        ])->json('id');
        $paso = ProduccionPaso::where('produccion_id', $prodId)->first();

        $this->actingAs($this->trabajador([1]))->patchJson("/api/produccion/pasos/{$paso->id}/completar", [
            'trabajadores' => [], 'destino_final' => 'prefabricado', 'prefabricado_id' => $preId,
        ])->assertStatus(422);

        $this->assertSame('en_proceso', $paso->fresh()->estado);
        $this->assertSame('en_proceso', Produccion::find($prodId)->estado);
    }

    /** 2026-12-14: sin escoger, entra a la fila de su producto (la crea) y anota el paso. */
    public function test_sin_escoger_entra_sola_a_la_fila_de_su_producto_con_el_paso_al_que_llego(): void
    {
        $this->prepararPrefabricados();
        $producto = Producto::create(['nombre' => 'Silla Bali', 'categoria' => 'sillas', 'precio_base' => 1]);

        $hacer = function () use ($producto) {
            $prodId = $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
                'modo' => 'catalogo', 'producto_id' => $producto->id, 'cantidad' => 2,
                'pasos' => [['tipo_proceso' => 'ebanisteria', 'orden' => 1]],
            ])->json('id');
            $paso = ProduccionPaso::where('produccion_id', $prodId)->first();
            $this->actingAs($this->trabajador([1]))->patchJson("/api/produccion/pasos/{$paso->id}/completar", [
                'trabajadores' => [], 'destino_final' => 'prefabricado',
            ])->assertOk();
            return $prodId;
        };

        $primera = $hacer();
        $fila = DB::table('prefabricados')->where('nombre', 'Silla Bali')->first();
        $this->assertNotNull($fila);
        $this->assertSame(2, (int) $fila->cantidad);
        $this->assertSame('ebanisteria', $fila->etapa);
        $this->assertTrue(DB::table('prefabricado_producto')->where('prefabricado_id', $fila->id)->where('producto_id', $producto->id)->exists());
        $this->assertSame($fila->id, Produccion::find($primera)->prefabricado_id);

        // La segunda suma a la misma fila, no crea otra.
        $hacer();
        $this->assertSame(1, DB::table('prefabricados')->where('nombre', 'Silla Bali')->count());
        $this->assertSame(4, (int) DB::table('prefabricados')->where('id', $fila->id)->value('cantidad'));
    }

    /** "Reponer" (2026-12-14): la fabricación vuelve a la fila de donde se pidió. */
    public function test_reponer_vuelve_a_la_fila_que_se_pidio(): void
    {
        $preId = $this->prepararPrefabricados();
        Schema::table('produccion', fn (Blueprint $t) => $t->unsignedBigInteger('para_prefabricado_id')->nullable());
        $producto = Producto::create(['nombre' => 'Consola', 'categoria' => 'consolas', 'precio_base' => 1]);
        // Otra fila del mismo producto en otra medida: no debe recibir nada.
        $otra = DB::table('prefabricados')->insertGetId(['nombre' => 'Consola', 'medida' => '2.00', 'cantidad' => 0]);
        DB::table('prefabricado_producto')->insert([
            ['prefabricado_id' => $preId, 'producto_id' => $producto->id],
            ['prefabricado_id' => $otra, 'producto_id' => $producto->id],
        ]);

        $prodId = $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
            'modo' => 'catalogo', 'producto_id' => $producto->id, 'cantidad' => 3,
            'pasos' => [['tipo_proceso' => 'ebanisteria', 'orden' => 1]],
            'para_prefabricado_id' => $preId,
        ])->json('id');
        $this->assertSame($preId, (int) Produccion::find($prodId)->para_prefabricado_id);

        $paso = ProduccionPaso::where('produccion_id', $prodId)->first();
        $this->actingAs($this->trabajador([1]))->patchJson("/api/produccion/pasos/{$paso->id}/completar", [
            'trabajadores' => [], 'destino_final' => 'prefabricado',
        ])->assertOk();

        $this->assertSame(5, (int) DB::table('prefabricados')->where('id', $preId)->value('cantidad'));
        $this->assertSame(0, (int) DB::table('prefabricados')->where('id', $otra)->value('cantidad'));
    }

    // ── Prefabricados, fase 2: usarlos al arrancar ───────────────────────

    public function test_mandar_a_produccion_un_prefabricado_lo_descuenta_y_anota_los_pasos_saltados(): void
    {
        $preId    = $this->prepararPrefabricados();
        $producto = Producto::create(['nombre' => 'Consola', 'categoria' => 'consolas', 'precio_base' => 1]);
        DB::table('prefabricado_producto')->insert(['prefabricado_id' => $preId, 'producto_id' => $producto->id]);

        // Qué se ofrece al arrancar: el que sirve, con los pasos hasta su etapa.
        $ofrecidos = $this->actingAs($this->jefe())->getJson("/api/prefabricados/para-producto?producto_id={$producto->id}")
            ->assertOk()->json('data');
        $this->assertSame([$preId], array_column($ofrecidos, 'id'));
        $this->assertSame(['ebanisteria'], $ofrecidos[0]['salta_sugeridos']);

        $prodId = $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
            'modo' => 'catalogo', 'producto_id' => $producto->id, 'cantidad' => 2,
            'pasos' => [['tipo_proceso' => 'tapizado', 'orden' => 1]],
            'prefabricado_id' => $preId, 'prefabricado_cantidad' => 2, 'prefabricado_salta' => ['ebanisteria'],
        ])->assertCreated()->json('id');

        $this->assertSame(0, (int) DB::table('prefabricados')->where('id', $preId)->value('cantidad'));
        $mov = DB::table('prefabricado_movimientos')->where('produccion_id', $prodId)->first();
        $this->assertSame('produccion', $mov->tipo);
        $this->assertSame(-2, (int) $mov->cantidad);
        $this->assertStringContainsString('se saltó: Ebanistería', $mov->motivo);
        // Solo el paso que falta.
        $this->assertSame(['tapizado'], ProduccionPaso::where('produccion_id', $prodId)->pluck('tipo_proceso')->all());

        // Con 0 ya no se ofrece.
        $this->assertSame([], $this->actingAs($this->jefe())
            ->getJson("/api/prefabricados/para-producto?producto_id={$producto->id}")->json('data'));
    }

    public function test_si_no_alcanzan_los_prefabricados_no_se_crea_la_fabricacion(): void
    {
        $preId    = $this->prepararPrefabricados(); // hay 2
        $producto = Producto::create(['nombre' => 'Consola', 'categoria' => 'consolas', 'precio_base' => 1]);

        $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
            'modo' => 'catalogo', 'producto_id' => $producto->id, 'cantidad' => 5,
            'pasos' => [['tipo_proceso' => 'tapizado', 'orden' => 1]],
            'prefabricado_id' => $preId, 'prefabricado_cantidad' => 3,
        ])->assertStatus(422);

        $this->assertSame(0, Produccion::count());
        $this->assertSame(2, (int) DB::table('prefabricados')->where('id', $preId)->value('cantidad'));
    }

    public function test_al_arrancar_una_pieza_pendiente_se_usa_y_si_se_cancela_vuelve(): void
    {
        $preId    = $this->prepararPrefabricados(); // hay 2
        $producto = Producto::create(['nombre' => 'Consola', 'categoria' => 'consolas', 'precio_base' => 1]);

        // Creada sin pasos: queda pendiente y se arranca después.
        $prodId = $this->actingAs($this->jefe())->postJson('/api/produccion/producir', [
            'modo' => 'catalogo', 'producto_id' => $producto->id, 'cantidad' => 1,
        ])->assertCreated()->json('id');

        $this->actingAs($this->jefe())->patchJson("/api/produccion/{$prodId}", [
            'estado' => 'en_proceso', 'pasos' => [['tipo_proceso' => 'tapizado', 'orden' => 1]],
            'prefabricado_id' => $preId, 'prefabricado_cantidad' => 1, 'prefabricado_salta' => ['ebanisteria'],
        ])->assertOk();
        $this->assertSame(1, (int) DB::table('prefabricados')->where('id', $preId)->value('cantidad'));

        // No se usa otro encima.
        $this->actingAs($this->jefe())->patchJson("/api/produccion/{$prodId}", [
            'estado' => 'en_proceso', 'pasos' => [['tipo_proceso' => 'tapizado', 'orden' => 1]],
            'prefabricado_id' => $preId, 'prefabricado_cantidad' => 1,
        ])->assertStatus(422);

        $this->actingAs($this->jefe())->patchJson("/api/produccion/{$prodId}", ['estado' => 'cancelado'])->assertOk();

        $this->assertSame(2, (int) DB::table('prefabricados')->where('id', $preId)->value('cantidad'));
        $devuelto = DB::table('prefabricado_movimientos')->where('tipo', 'devuelto')->first();
        $this->assertSame(1, (int) $devuelto->cantidad);
        $this->assertSame($prodId, (int) $devuelto->produccion_id);

        // Cancelarla otra vez no devuelve dos veces.
        \App\Services\MovimientoPrefabricado::devolverDe([$prodId], null);
        $this->assertSame(2, (int) DB::table('prefabricados')->where('id', $preId)->value('cantidad'));
    }
}
