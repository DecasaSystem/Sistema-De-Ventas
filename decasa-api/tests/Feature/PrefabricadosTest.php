<?php

namespace Tests\Feature;

use App\Models\Prefabricado;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Prefabricados (usuario, 2026-12-11): el inventario interno de la fábrica.
 * Esqueletos y asientos sin tapizar que no se venden: solo se cuentan.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class PrefabricadosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('acceso_reserva')->default(false); $t->boolean('acceso_produccion')->default(false);
            $t->boolean('gestiona_produccion')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('categoria')->nullable();
            $t->string('foto_url')->nullable(); $t->boolean('activo')->default(true);
        });
        Schema::create('tipos_proceso', function (Blueprint $t) {
            $t->id(); $t->string('clave'); $t->string('nombre'); $t->boolean('activo')->default(true);
            $t->unsignedTinyInteger('orden')->default(1);
        });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('tipo_proceso_id');
            $t->string('linea')->default('ambas');
        });
        self::crearTablasPrefabricados();
        if (! Schema::hasTable('configuracion')) {
            Schema::create('configuracion', function (Blueprint $t) { $t->id(); $t->string('clave')->unique(); $t->text('valor')->nullable(); });
        }

        DB::table('productos')->insert([
            ['id' => 1, 'nombre' => 'Silla Bali'],
            ['id' => 2, 'nombre' => 'Silla Milán'],
        ]);
        DB::table('tipos_proceso')->insert([
            ['clave' => 'ebanisteria',  'nombre' => 'Ebanistería',  'orden' => 1],
            ['clave' => 'esqueleteria', 'nombre' => 'Esqueletería', 'orden' => 2],
            ['clave' => 'tapizado',     'nombre' => 'Tapizado',     'orden' => 3],
            ['clave' => 'despacho',     'nombre' => 'Despacho',     'orden' => 4],
        ]);
    }

    /** Las mismas tablas de la migración 2026_12_11_000001 (sin llaves). */
    public static function crearTablasPrefabricados(): void
    {
        Schema::create('prefabricados', function (Blueprint $t) {
            $t->id(); $t->string('nombre', 150); $t->string('etapa', 40)->nullable(); $t->string('medida', 50)->nullable();
            $t->string('foto_url', 500)->nullable(); $t->text('notas')->nullable();
            $t->unsignedInteger('cantidad')->default(0); $t->unsignedInteger('stock_minimo')->default(0);
            $t->boolean('activo')->default(true); $t->unsignedBigInteger('creado_por')->nullable(); $t->timestamps();
        });
        Schema::create('prefabricado_producto', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('prefabricado_id'); $t->unsignedBigInteger('producto_id');
        });
        Schema::create('prefabricado_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('prefabricado_id'); $t->string('tipo', 20); $t->integer('cantidad');
            $t->unsignedInteger('saldo'); $t->string('motivo', 200)->nullable();
            $t->unsignedBigInteger('produccion_id')->nullable(); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    private function usuario(array $extra = []): Usuario
    {
        return Usuario::create(array_merge([
            'nombre' => 'Persona', 'email' => uniqid() . '@d.com', 'password' => 'x', 'rol' => 'vendedor', 'created_at' => now(),
        ], $extra));
    }

    private function crear(Usuario $u, array $datos = [])
    {
        return $this->actingAs($u)->postJson('/api/prefabricados', array_merge([
            'nombre' => 'Esqueleto silla', 'etapa' => 'esqueleteria', 'producto_ids' => [1, 2], 'cantidad_inicial' => 5,
        ], $datos));
    }

    public function test_lo_ven_quienes_tienen_reserva_o_produccion_y_nadie_mas(): void
    {
        $this->actingAs($this->usuario())->getJson('/api/prefabricados')->assertStatus(403);

        $this->actingAs($this->usuario(['acceso_reserva' => true]))->getJson('/api/prefabricados')->assertOk();
        $this->actingAs($this->usuario(['acceso_produccion' => true]))->getJson('/api/prefabricados')->assertOk();
        $this->actingAs($this->usuario(['rol' => 'supervisor']))->getJson('/api/prefabricados')->assertOk();

        // Quien solo trabaja un paso del taller también ve Producción.
        $tapicero = $this->usuario(['rol' => 'trabajador']);
        DB::table('proceso_trabajadores')->insert(['usuario_id' => $tapicero->id, 'tipo_proceso_id' => 3]);
        $this->actingAs($tapicero)->getJson('/api/prefabricados')->assertOk();
    }

    public function test_crear_con_varios_productos_medida_opcional_y_conteo_inicial(): void
    {
        $u = $this->usuario(['acceso_reserva' => true]);

        $resp = $this->crear($u)->assertCreated()->json();

        $this->assertSame(5, $resp['cantidad']);
        $this->assertNull($resp['medida']);
        $this->assertCount(2, $resp['productos']);

        $mov = DB::table('prefabricado_movimientos')->where('prefabricado_id', $resp['id'])->first();
        $this->assertSame('entrada', $mov->tipo);
        $this->assertSame(5, (int) $mov->cantidad);
        $this->assertSame(5, (int) $mov->saldo);
        $this->assertSame('Conteo inicial', $mov->motivo);
        $this->assertSame($u->id, (int) $mov->usuario_id);

        // Con medida y sin productos también se puede.
        $otro = $this->crear($u, ['nombre' => 'Base cama', 'medida' => '1.40', 'producto_ids' => [], 'cantidad_inicial' => 0])
            ->assertCreated()->json();
        $this->assertSame('1.40', $otro['medida']);
        $this->assertSame(0, DB::table('prefabricado_movimientos')->where('prefabricado_id', $otro['id'])->count());
    }

    public function test_un_paso_que_no_existe_no_se_deja_como_etapa(): void
    {
        $this->crear($this->usuario(['acceso_reserva' => true]), ['etapa' => 'volar'])->assertStatus(422);
    }

    public function test_entradas_salidas_y_conteo_dejan_su_renglon_y_nunca_queda_en_negativo(): void
    {
        $u  = $this->usuario(['acceso_produccion' => true]);
        $id = $this->crear($u)->json('id');

        $this->actingAs($u)->postJson("/api/prefabricados/{$id}/movimiento", ['tipo' => 'entrada', 'cantidad' => 3])
            ->assertOk()->assertJsonPath('cantidad', 8);

        // La salida pide motivo.
        $this->actingAs($u)->postJson("/api/prefabricados/{$id}/movimiento", ['tipo' => 'salida', 'cantidad' => 2])
            ->assertStatus(422);
        $this->actingAs($u)->postJson("/api/prefabricados/{$id}/movimiento", ['tipo' => 'salida', 'cantidad' => 2, 'motivo' => 'Se dañaron'])
            ->assertOk()->assertJsonPath('cantidad', 6);

        // No se saca más de lo que hay.
        $this->actingAs($u)->postJson("/api/prefabricados/{$id}/movimiento", ['tipo' => 'salida', 'cantidad' => 7, 'motivo' => 'x'])
            ->assertStatus(422);
        $this->assertSame(6, Prefabricado::find($id)->cantidad);

        // Conteo físico: queda lo que se contó y dice cuánto había.
        $this->actingAs($u)->postJson("/api/prefabricados/{$id}/movimiento", ['tipo' => 'ajuste', 'cantidad' => 4, 'motivo' => 'Conteo del sábado'])
            ->assertOk()->assertJsonPath('cantidad', 4);

        $movs = $this->actingAs($u)->getJson("/api/prefabricados/{$id}/movimientos")->assertOk()->json();
        $this->assertSame(['ajuste', 'salida', 'entrada', 'entrada'], array_column($movs, 'tipo'));
        $this->assertSame(-2, $movs[0]['cantidad']);
        $this->assertSame(4, $movs[0]['saldo']);
        $this->assertStringContainsString('había 6, hay 4', $movs[0]['motivo']);
    }

    public function test_con_unidades_no_se_archiva_y_archivado_no_sale_en_la_lista(): void
    {
        $u  = $this->usuario(['acceso_reserva' => true]);
        $id = $this->crear($u)->json('id');

        $this->actingAs($u)->patchJson("/api/prefabricados/{$id}/activo", ['activo' => false])->assertStatus(422);

        $this->actingAs($u)->postJson("/api/prefabricados/{$id}/movimiento", ['tipo' => 'ajuste', 'cantidad' => 0, 'motivo' => 'Ya no hay'])->assertOk();
        $this->actingAs($u)->patchJson("/api/prefabricados/{$id}/activo", ['activo' => false])->assertOk();

        $this->assertCount(0, $this->actingAs($u)->getJson('/api/prefabricados')->json('data'));
        $this->assertCount(1, $this->actingAs($u)->getJson('/api/prefabricados?archivados=1')->json('data'));
        // Nunca se borra: el historial sigue.
        $this->assertSame(2, DB::table('prefabricado_movimientos')->where('prefabricado_id', $id)->count());
    }

    public function test_filtra_por_producto_y_por_poco_y_resume_lo_activo(): void
    {
        $u = $this->usuario(['acceso_reserva' => true]);
        $this->crear($u, ['nombre' => 'Esqueleto Bali', 'producto_ids' => [1], 'cantidad_inicial' => 2, 'stock_minimo' => 4]);
        $this->crear($u, ['nombre' => 'Asiento Milán', 'producto_ids' => [2], 'cantidad_inicial' => 6]);

        $r = $this->actingAs($u)->getJson('/api/prefabricados?producto_id=1')->assertOk()->json();
        $this->assertSame(['Esqueleto Bali'], array_column($r['data'], 'nombre'));
        $this->assertTrue($r['data'][0]['bajo_minimo']);
        $this->assertSame(['piezas' => 2, 'unidades' => 8, 'bajo_minimo' => 1], $r['resumen']);
        // Los pasos para escoger la etapa, sin despacho.
        $this->assertNotContains('despacho', array_column($r['etapas'], 'clave'));

        $poco = $this->actingAs($u)->getJson('/api/prefabricados?existencia=bajo_minimo')->json('data');
        $this->assertSame(['Esqueleto Bali'], array_column($poco, 'nombre'));

        // Se busca también por el producto para el que sirve.
        $this->assertSame(['Asiento Milán'], array_column(
            $this->actingAs($u)->getJson('/api/prefabricados?search=milán')->json('data'), 'nombre'));
    }

    // ── Por producto: la pantalla es la lista de productos, como la Reserva ──

    /** Usuario, 2026-12-22: de más a menos stock en cada categoría y en Todos, como la Reserva. */
    public function test_se_acomodan_de_mas_a_menos_prefabricados_en_cada_categoria_y_en_todos(): void
    {
        $u = $this->usuario(['acceso_reserva' => true]);
        DB::table('productos')->where('id', 1)->update(['categoria' => 'Sillas']);
        DB::table('productos')->where('id', 2)->update(['categoria' => 'Sillas']);
        DB::table('productos')->insert([
            ['id' => 3, 'nombre' => 'Cama Toscana', 'categoria' => 'Camas'],
            ['id' => 4, 'nombre' => 'Cama Alba',    'categoria' => 'Camas'],
            ['id' => 5, 'nombre' => 'Cama Bruma',   'categoria' => 'Camas'],
        ]);
        foreach ([2 => 3, 3 => 7, 5 => 1] as $id => $n) {
            $this->actingAs($u)->postJson("/api/prefabricados/productos/{$id}/stock", ['tipo' => 'entrada', 'cantidad' => $n])->assertOk();
        }

        $ids = fn (string $q) => array_column($this->actingAs($u)->getJson('/api/prefabricados/productos' . $q)->json('lista.data'), 'id');
        $this->assertSame([3, 2, 5, 4, 1], $ids(''));                  // los de 0, por nombre
        $this->assertSame([3, 5, 4], $ids('?categoria=Camas'));
        $this->assertSame([2, 1], $ids('?categoria=Sillas'));
    }

    public function test_lista_todos_los_productos_y_el_stock_se_carga_en_cada_uno_por_medida(): void
    {
        $u = $this->usuario(['acceso_reserva' => true]);

        // Al principio salen todos, en 0.
        $lista = $this->actingAs($u)->getJson('/api/prefabricados/productos')->assertOk()->json('lista.data');
        $this->assertSame([0, 0], array_column($lista, 'prefabricados'));

        // Entrada sin medida y con medida: se crean sus filas solas.
        $this->actingAs($u)->postJson('/api/prefabricados/productos/1/stock', ['tipo' => 'entrada', 'cantidad' => 4, 'etapa' => 'esqueleteria'])->assertOk();
        $this->actingAs($u)->postJson('/api/prefabricados/productos/1/stock', ['tipo' => 'entrada', 'cantidad' => 2, 'medida' => '1.40'])->assertOk();
        // "1,40 m" es la misma medida: se suma a esa fila.
        $this->actingAs($u)->postJson('/api/prefabricados/productos/1/stock', ['tipo' => 'entrada', 'cantidad' => 1, 'medida' => '1,40 m'])->assertOk();
        $this->assertSame(2, DB::table('prefabricados')->count());

        $res  = $this->actingAs($u)->getJson('/api/prefabricados/productos')->json();
        $bali = $res['lista']['data'][0];
        $this->assertSame('Silla Bali', $bali['nombre']); // primero el que tiene
        $this->assertSame(7, $bali['prefabricados']);
        $this->assertEqualsCanonicalizing([[null, 4, 'esqueleteria'], ['1.40', 3, null]],
            array_map(fn ($f) => [$f['medida'], $f['cantidad'], $f['etapa']], $bali['filas']));
        $this->assertSame(['productos' => 1, 'unidades' => 7, 'bajo_minimo' => 0], $res['resumen']);

        // Filtro: solo los que tienen / los que no.
        $this->assertSame(['Silla Milán'], array_column(
            $this->actingAs($u)->getJson('/api/prefabricados/productos?existencia=sin')->json('lista.data'), 'nombre'));

        // Salida pide motivo y no deja en negativo; el conteo anota la diferencia.
        $this->actingAs($u)->postJson('/api/prefabricados/productos/1/stock', ['tipo' => 'salida', 'cantidad' => 1])->assertStatus(422);
        $this->actingAs($u)->postJson('/api/prefabricados/productos/1/stock', ['tipo' => 'salida', 'cantidad' => 9, 'motivo' => 'x'])->assertStatus(422);
        $this->actingAs($u)->postJson('/api/prefabricados/productos/1/stock', ['tipo' => 'ajuste', 'cantidad' => 6, 'motivo' => 'sábado'])->assertOk();
        $this->assertSame(6, (int) DB::table('prefabricados')->whereNull('medida')->value('cantidad'));
        // Salida de una medida que no tiene: 422, no crea nada.
        $this->actingAs($u)->postJson('/api/prefabricados/productos/2/stock', ['tipo' => 'salida', 'cantidad' => 1, 'motivo' => 'x'])->assertStatus(422);
        $this->assertSame(2, DB::table('prefabricados')->count());

        $hist = $this->actingAs($u)->getJson('/api/prefabricados/productos/1/movimientos')->assertOk()->json();
        $this->assertCount(4, $hist);
        $this->assertStringStartsWith('Conteo: había 4, hay 6', $hist[0]['motivo']);

        // Quien no ve Reserva ni Producción, nada.
        $this->actingAs($this->usuario())->getJson('/api/prefabricados/productos')->assertForbidden();
    }

    public function test_pasar_a_terminados_saca_de_prefabricados_y_suma_a_la_reserva(): void
    {
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('es_fabrica')->default(false); $t->timestamp('created_at')->nullable();
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0); $t->integer('stock_minimo')->default(0);
        });
        Schema::create('inventario_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id'); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->string('tipo'); $t->integer('cantidad'); $t->string('motivo')->nullable(); $t->timestamp('created_at')->nullable();
        });
        $fabrica = DB::table('tiendas')->insertGetId(['nombre' => 'Fábrica', 'es_fabrica' => true]);

        $reserva = $this->usuario(['acceso_reserva' => true]);
        $this->actingAs($reserva)->postJson('/api/prefabricados/productos/1/stock', ['tipo' => 'entrada', 'cantidad' => 5, 'medida' => '1.40'])->assertOk();

        // Quien solo tiene Producción la ve, pero no mueve la Reserva.
        $taller = $this->usuario(['acceso_produccion' => true, 'gestiona_produccion' => true]);
        $this->actingAs($taller)->postJson('/api/prefabricados/productos/1/terminar', ['cantidad' => 1, 'medida' => '1.40'])->assertForbidden();

        // Más de las que hay, o una medida que no tiene: 422 y nada cambia.
        $this->actingAs($reserva)->postJson('/api/prefabricados/productos/1/terminar', ['cantidad' => 9, 'medida' => '1.40'])->assertStatus(422);
        $this->actingAs($reserva)->postJson('/api/prefabricados/productos/1/terminar', ['cantidad' => 1])->assertStatus(422);
        $this->assertSame(0, DB::table('inventario')->count());

        $this->actingAs($reserva)->postJson('/api/prefabricados/productos/1/terminar', ['cantidad' => 2, 'medida' => '1,40'])->assertOk();

        $this->assertSame(3, (int) DB::table('prefabricados')->value('cantidad'));
        $this->assertSame(2, (int) DB::table('inventario')->where(['producto_id' => 1, 'tienda_id' => $fabrica])->value('cantidad_disponible'));
        $mov = DB::table('inventario_movimientos')->first();
        $this->assertSame('entrada', $mov->tipo);
        $this->assertSame('Terminado desde Prefabricados (1.40)', $mov->motivo);
        $this->assertSame('terminado', DB::table('prefabricado_movimientos')->orderByDesc('id')->value('tipo'));
    }

    public function test_un_prefabricado_que_no_esta_en_el_inventario_crea_su_producto_por_completar_al_terminarse(): void
    {
        Schema::table('productos', function (Blueprint $t) {
            $t->decimal('precio_base', 12, 2)->default(0); $t->boolean('es_tapizado')->default(false);
            $t->boolean('tiene_tallas')->default(false); $t->boolean('personalizable')->default(false);
            $t->text('descripcion')->nullable(); $t->string('medidas')->nullable(); $t->string('material')->nullable();
            $t->boolean('por_completar')->default(false); $t->timestamps();
        });
        Schema::table('usuarios', fn (Blueprint $t) => $t->boolean('edita_catalogo')->default(false));
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('es_fabrica')->default(false); $t->timestamp('created_at')->nullable();
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0); $t->integer('stock_minimo')->default(0);
        });
        Schema::create('inventario_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id'); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->string('tipo'); $t->integer('cantidad'); $t->string('motivo')->nullable(); $t->timestamp('created_at')->nullable();
        });
        $fabrica = DB::table('tiendas')->insertGetId(['nombre' => 'Fábrica', 'es_fabrica' => true]);
        $tienda  = DB::table('tiendas')->insertGetId(['nombre' => 'El Edén']);

        // Un modelo viejo que no está en el catálogo: se crea aquí, sin producto.
        $reserva = $this->usuario(['acceso_reserva' => true]);
        $id = $this->crear($reserva, ['nombre' => 'Silla Toscana vieja', 'producto_ids' => [], 'medida' => '45x50', 'cantidad_inicial' => 4])
            ->assertCreated()->json('id');

        $lista = $this->actingAs($reserva)->getJson('/api/prefabricados/productos')->assertOk();
        $this->assertSame('Silla Toscana vieja', $lista->json('sueltos.0.nombre'));
        $this->assertSame(4, $lista->json('sueltos.0.cantidad'));
        $antes = DB::table('productos')->count();

        // Pasa a Terminados: el sistema crea el producto apagado y por completar.
        $this->actingAs($reserva)->postJson("/api/prefabricados/{$id}/terminar", ['cantidad' => 9])->assertStatus(422);
        $this->assertSame($antes, DB::table('productos')->count());
        $prodId = $this->actingAs($reserva)->postJson("/api/prefabricados/{$id}/terminar", ['cantidad' => 3])
            ->assertOk()->assertJsonPath('por_completar', true)->json('producto_id');

        $prod = DB::table('productos')->find($prodId);
        $this->assertSame('Silla Toscana vieja', $prod->nombre);
        $this->assertSame('45x50', $prod->medidas);
        $this->assertSame(0, (int) $prod->activo);            // Elena y el catálogo no lo ven
        $this->assertSame(1, (int) $prod->por_completar);
        $this->assertSame(3, (int) DB::table('inventario')->where(['producto_id' => $prodId, 'tienda_id' => $fabrica])->value('cantidad_disponible'));
        $this->assertSame(1, (int) DB::table('prefabricados')->where('id', $id)->value('cantidad'));

        // Ya tiene producto: deja de ser suelto y sale como tarjeta del producto.
        $lista = $this->actingAs($reserva)->getJson('/api/prefabricados/productos?search=Toscana')->assertOk();
        $this->assertSame([], $lista->json('sueltos'));
        $this->assertTrue($lista->json('lista.data.0.por_completar'));
        $this->assertSame(1, $lista->json('lista.data.0.prefabricados'));

        // Y en Terminados de la Reserva, marcado por completar.
        $inv = $this->actingAs($reserva)->getJson('/api/reserva/inventario?search=Toscana')->assertOk();
        $this->assertTrue($inv->json('data.0.producto.por_completar'));
        $this->assertSame(3, (int) $inv->json('data.0.cantidad_disponible'));

        // Pasar otra vez no crea otro producto.
        $this->actingAs($reserva)->postJson("/api/prefabricados/{$id}/terminar", ['cantidad' => 1])->assertOk()->assertJsonPath('producto_id', $prodId);
        $this->assertSame($antes + 1, DB::table('productos')->count());

        // Completar: lo de Inventario. Quien no edita el catálogo, no; sin precio, no.
        $datos = ['nombre' => 'Silla Toscana', 'categoria' => 'sillas', 'precio_base' => 850000, 'material' => 'Roble', 'tiendas' => [$tienda]];
        $this->actingAs($reserva)->postJson("/api/prefabricados/productos/{$prodId}/completar", $datos)->assertForbidden();
        $sup = $this->usuario(['rol' => 'supervisor']);
        $this->actingAs($sup)->postJson("/api/prefabricados/productos/{$prodId}/completar", ['precio_base' => 0] + $datos)->assertStatus(422);
        $this->actingAs($sup)->postJson("/api/prefabricados/productos/{$prodId}/completar", $datos)->assertOk();

        $prod = DB::table('productos')->find($prodId);
        $this->assertSame([1, 0, 'Silla Toscana', 'Roble'], [(int) $prod->activo, (int) $prod->por_completar, $prod->nombre, $prod->material]);
        $this->assertTrue(DB::table('inventario')->where(['producto_id' => $prodId, 'tienda_id' => $tienda])->exists());
        // Una vez completo, se cambia en Inventario.
        $this->actingAs($sup)->postJson("/api/prefabricados/productos/{$prodId}/completar", $datos)->assertStatus(422);
    }

    public function test_mandar_a_produccion_un_suelto_le_crea_el_producto_para_el_taller(): void
    {
        Schema::table('productos', function (Blueprint $t) {
            $t->decimal('precio_base', 12, 2)->default(0); $t->text('descripcion')->nullable(); $t->string('medidas')->nullable();
            $t->boolean('por_completar')->default(false); $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('es_fabrica')->default(false); $t->timestamp('created_at')->nullable();
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0); $t->integer('stock_minimo')->default(0);
        });
        DB::table('tiendas')->insert(['nombre' => 'Fábrica', 'es_fabrica' => true]);

        $taller = $this->usuario(['acceso_produccion' => true, 'gestiona_produccion' => true]);
        $id = $this->crear($taller, ['nombre' => 'Butaco Kioto', 'producto_ids' => [], 'cantidad_inicial' => 2])->json('id');

        $r = $this->actingAs($taller)->postJson("/api/prefabricados/{$id}/producto")->assertOk();
        $prodId = $r->json('producto.id');
        $this->assertSame('Butaco Kioto', $r->json('producto.nombre'));
        // El prefabricado ya sale al arrancar la pieza de ese producto.
        $this->actingAs($taller)->getJson("/api/prefabricados/para-producto?producto_id={$prodId}")
            ->assertOk()->assertJsonPath('data.0.id', $id);
        // Pedirlo otra vez devuelve el mismo.
        $this->actingAs($taller)->postJson("/api/prefabricados/{$id}/producto")->assertJsonPath('producto.id', $prodId);
        $this->assertSame(1, DB::table('productos')->where('nombre', 'Butaco Kioto')->count());
    }

    // ── Mínimo y Reponer (2026-12-14) ───────────────────────────────────

    private function tablaAvisos(): void
    {
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo'); $t->string('titulo');
            $t->text('mensaje'); $t->boolean('leida')->default(false); $t->boolean('urgente')->default(false);
            $t->json('datos')->nullable(); $t->timestamps();
        });
        \Illuminate\Support\Facades\Event::fake([\App\Events\NuevaNotificacion::class]);
        \Illuminate\Support\Facades\Queue::fake();
    }

    public function test_el_minimo_se_pone_por_medida_y_avisa_solo_al_cruzarlo(): void
    {
        $this->tablaAvisos();
        $sup    = $this->usuario(['rol' => 'supervisor']);
        $taller = $this->usuario(['acceso_produccion' => true, 'gestiona_produccion' => true]);

        $this->actingAs($sup)->postJson('/api/prefabricados/productos/1/stock', ['tipo' => 'entrada', 'cantidad' => 12, 'medida' => '1,40'])->assertOk();
        $this->actingAs($sup)->postJson('/api/prefabricados/productos/1/minimo', ['medida' => '1.40', 'minimo' => 10])
            ->assertOk()->assertJsonPath('bajo_minimo', false);

        // 12 → 9: cruza la línea y avisa a los supervisores y a Producción.
        $this->actingAs($sup)->postJson('/api/prefabricados/productos/1/stock', ['tipo' => 'salida', 'cantidad' => 3, 'medida' => '1.40', 'motivo' => 'dañados'])->assertOk();
        $avisos = DB::table('notificaciones')->where('tipo', 'prefabricado_bajo_minimo')->pluck('usuario_id')->all();
        $this->assertEqualsCanonicalizing([$sup->id, $taller->id], $avisos);

        // 9 → 8: sigue abajo, no avisa otra vez.
        $this->actingAs($sup)->postJson('/api/prefabricados/productos/1/stock', ['tipo' => 'salida', 'cantidad' => 1, 'medida' => '1.40', 'motivo' => 'x'])->assertOk();
        $this->assertSame(2, DB::table('notificaciones')->where('tipo', 'prefabricado_bajo_minimo')->count());

        // La lista lo marca y el filtro "bajo" lo encuentra.
        $this->actingAs($sup)->getJson('/api/prefabricados/productos?existencia=bajo')
            ->assertOk()
            ->assertJsonPath('lista.data.0.id', 1)
            ->assertJsonPath('lista.data.0.filas.0.stock_minimo', 10)
            ->assertJsonPath('lista.data.0.filas.0.bajo_minimo', true)
            ->assertJsonPath('resumen.bajo_minimo', 1);
    }

    public function test_el_minimo_crea_la_fila_si_no_hay_y_avisa_si_ya_queda_abajo(): void
    {
        $this->tablaAvisos();
        $sup = $this->usuario(['rol' => 'supervisor']);

        $this->actingAs($sup)->postJson('/api/prefabricados/productos/2/minimo', ['minimo' => 4])
            ->assertOk()->assertJsonPath('bajo_minimo', true);
        $this->assertSame(1, Prefabricado::whereHas('productos', fn ($p) => $p->where('productos.id', 2))->count());
        $this->assertSame(1, DB::table('notificaciones')->where('tipo', 'prefabricado_bajo_minimo')->count());

        // 0 = sin mínimo.
        $this->actingAs($sup)->postJson('/api/prefabricados/productos/2/minimo', ['minimo' => 0])->assertJsonPath('bajo_minimo', false);
    }

    public function test_sin_movimiento_en_90_dias_muestra_solo_lo_olvidado(): void
    {
        $sup = $this->usuario(['rol' => 'supervisor']);
        $this->actingAs($sup)->postJson('/api/prefabricados/productos/1/stock', ['tipo' => 'entrada', 'cantidad' => 3])->assertOk();
        $this->actingAs($sup)->postJson('/api/prefabricados/productos/2/stock', ['tipo' => 'entrada', 'cantidad' => 2])->assertOk();

        // Lo de la silla Bali se movió hace 4 meses.
        $bali = Prefabricado::whereHas('productos', fn ($p) => $p->where('productos.id', 1))->value('id');
        DB::table('prefabricado_movimientos')->where('prefabricado_id', $bali)->update(['created_at' => now()->subDays(120)]);

        $r = $this->actingAs($sup)->getJson('/api/prefabricados/productos?existencia=quieto')->assertOk()->json('lista.data');
        $this->assertSame([1], array_column($r, 'id'));
        $this->assertTrue($r[0]['filas'][0]['quieta']);

        $todos = $this->actingAs($sup)->getJson('/api/prefabricados/productos')->json('lista.data');
        $milan = collect($todos)->firstWhere('id', 2);
        $this->assertFalse($milan['filas'][0]['quieta']);
    }

    // ── "Nuevo" crea el producto como Inventario (usuario, 2026-12-21) ───────

    /** Lo que hace falta para crear productos de verdad. Devuelve [fábrica, tienda]. */
    private function esquemaProductoCompleto(): array
    {
        Schema::table('productos', function (Blueprint $t) {
            $t->decimal('precio_base', 12, 2)->default(0); $t->boolean('es_tapizado')->default(false);
            $t->boolean('tiene_tallas')->default(false); $t->boolean('personalizable')->default(false);
            $t->text('descripcion')->nullable(); $t->string('medidas')->nullable(); $t->string('material')->nullable();
            $t->boolean('por_completar')->default(false); $t->timestamps();
        });
        Schema::table('usuarios', fn (Blueprint $t) => $t->boolean('edita_catalogo')->default(false));
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('es_fabrica')->default(false); $t->timestamp('created_at')->nullable();
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0); $t->integer('stock_minimo')->default(0);
        });
        $this->tablaAvisos();

        return [
            DB::table('tiendas')->insertGetId(['nombre' => 'Fábrica', 'es_fabrica' => true]),
            DB::table('tiendas')->insertGetId(['nombre' => 'El Edén']),
        ];
    }

    private function datosNuevo(array $extra = []): array
    {
        return array_merge([
            'nombre' => 'Silla Toscana', 'categoria' => 'Sillas',
            'medidas' => '45x50x90', 'material' => 'Roble', 'descripcion' => 'Patas torneadas',
            'es_tapizado' => true, 'personalizable' => false, 'foto_url' => 'https://res.cloudinary.com/x/silla.jpg',
            'medida' => '1.40', 'etapa' => 'esqueleteria', 'cantidad_inicial' => 6,
        ], $extra);
    }

    public function test_nuevo_crea_el_producto_con_sus_datos_sin_precio_ni_tiendas_y_su_stock_prefabricado(): void
    {
        [$fabrica, $tienda] = $this->esquemaProductoCompleto();
        $reserva = $this->usuario(['acceso_reserva' => true]);

        // Aunque llegue precio o tiendas (una app vieja), no se usan: no está listo para vender.
        $id = $this->actingAs($reserva)->postJson('/api/prefabricados/producto-nuevo',
            $this->datosNuevo(['precio_base' => 450000, 'tiendas' => [$tienda]]))
            ->assertCreated()->assertJsonPath('por_completar', true)->json('id');

        $p = DB::table('productos')->find($id);
        $this->assertSame('Sillas', $p->categoria);
        $this->assertSame('Roble', $p->material);
        $this->assertSame('Patas torneadas', $p->descripcion);
        $this->assertSame('45x50x90', $p->medidas);
        $this->assertSame(1, (int) $p->es_tapizado);
        $this->assertSame(0.0, (float) $p->precio_base);
        $this->assertSame(0, (int) $p->activo);            // Elena y el catálogo no lo ven
        $this->assertSame(1, (int) $p->por_completar);
        // Solo en la fábrica (Terminados de la Reserva), no en tiendas.
        $this->assertTrue(DB::table('inventario')->where(['producto_id' => $id, 'tienda_id' => $fabrica])->exists());
        $this->assertFalse(DB::table('inventario')->where(['producto_id' => $id, 'tienda_id' => $tienda])->exists());
        // Crearlo no avisa: todavía no hay nada que vender.
        $this->assertSame(0, DB::table('notificaciones')->count());

        // El stock prefabricado queda en su tarjeta, no como suelto.
        $lista = $this->actingAs($reserva)->getJson('/api/prefabricados/productos')->assertOk();
        $this->assertSame([], $lista->json('sueltos'));
        $fila = collect($lista->json('lista.data'))->firstWhere('id', $id)['filas'][0];
        $this->assertSame(6, $fila['cantidad']);
        $this->assertSame('1.40', $fila['medida']);
        $this->assertSame('esqueleteria', $fila['etapa']);

        // Quien no ve Prefabricados no crea nada.
        $this->actingAs($this->usuario())->postJson('/api/prefabricados/producto-nuevo', $this->datosNuevo())->assertStatus(403);
    }

    public function test_al_pasar_a_terminados_un_producto_por_completar_avisa_que_le_falta_el_precio(): void
    {
        $this->esquemaProductoCompleto();
        Schema::create('inventario_movimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id'); $t->unsignedBigInteger('usuario_id')->nullable();
            $t->string('tipo'); $t->integer('cantidad'); $t->string('motivo')->nullable(); $t->timestamp('created_at')->nullable();
        });
        $reserva = $this->usuario(['acceso_reserva' => true]);
        $id = $this->actingAs($reserva)->postJson('/api/prefabricados/producto-nuevo', $this->datosNuevo())->json('id');

        $this->actingAs($reserva)->postJson("/api/prefabricados/productos/{$id}/terminar", ['cantidad' => 2, 'medida' => '1.40'])->assertOk();

        $this->assertSame(1, DB::table('notificaciones')->where('tipo', 'producto_por_completar')->count());
    }

    public function test_los_datos_se_cambian_despues_de_crearlo(): void
    {
        $this->esquemaProductoCompleto();
        $reserva = $this->usuario(['acceso_reserva' => true]);
        $id = $this->actingAs($reserva)->postJson('/api/prefabricados/producto-nuevo', $this->datosNuevo())->json('id');

        $this->actingAs($reserva)->getJson("/api/prefabricados/productos/{$id}/datos")
            ->assertOk()->assertJsonPath('categoria', 'Sillas')->assertJsonPath('material', 'Roble');

        $this->actingAs($reserva)->patchJson("/api/prefabricados/productos/{$id}/datos", [
            'nombre' => 'Silla Toscana Alta', 'categoria' => 'Comedores', 'material' => '', 'es_tapizado' => false,
        ])->assertOk()->assertJsonPath('nombre', 'Silla Toscana Alta');

        $p = DB::table('productos')->find($id);
        $this->assertSame('Comedores', $p->categoria);
        $this->assertNull($p->material);
        $this->assertSame(0, (int) $p->es_tapizado);
        $this->assertSame('Patas torneadas', $p->descripcion, 'Lo que no se mandó no se toca.');
        // Las filas de prefabricados siguen el nombre nuevo.
        $this->assertSame('Silla Toscana Alta', DB::table('prefabricados')->value('nombre'));
        $this->actingAs($reserva)->patchJson("/api/prefabricados/productos/{$id}/datos", ['nombre' => ''])->assertStatus(422);
    }

    public function test_uno_creado_por_error_pasa_su_stock_al_producto_correcto(): void
    {
        $this->esquemaProductoCompleto();
        Schema::table('usuarios', fn (Blueprint $t) => $t->boolean('edita_prefabricados')->default(false));
        $u    = $this->usuario(['acceso_reserva' => true, 'edita_prefabricados' => true])->fresh();
        $mira = $this->usuario(['acceso_reserva' => true])->fresh();
        $this->actingAs($u)->postJson('/api/prefabricados/productos/1/stock', ['tipo' => 'entrada', 'cantidad' => 2, 'medida' => '1,40', 'etapa' => 'ebanisteria'])->assertOk();
        $nuevo = fn ($mas = []) => $this->actingAs($u)->postJson('/api/prefabricados/producto-nuevo', $this->datosNuevo($mas))->assertCreated()->json('id');

        // Eliminar: se suma a la misma medida y el creado desaparece.
        $id = $nuevo();
        Prefabricado::filaDe($id, '1.40')->update(['stock_minimo' => 3]);
        $this->actingAs($mira)->postJson("/api/prefabricados/productos/{$id}/pasar", ['destino_id' => 1, 'que_pasa' => 'eliminar'])->assertStatus(403);
        $this->actingAs($u)->postJson("/api/prefabricados/productos/{$id}/pasar", ['destino_id' => 1])->assertStatus(422);
        $this->postJson("/api/prefabricados/productos/{$id}/pasar", ['destino_id' => $id, 'que_pasa' => 'eliminar'])->assertStatus(422);
        $this->postJson("/api/prefabricados/productos/{$id}/pasar", ['destino_id' => 1, 'que_pasa' => 'eliminar'])
            ->assertOk()->assertJsonPath('pasados', 6)->assertJsonPath('borrado', true);
        $va = Prefabricado::filaDe(1, '1.40');
        $this->assertSame([8, 'ebanisteria', 3], [$va->cantidad, $va->etapa, $va->stock_minimo]);
        $this->assertDatabaseMissing('productos', ['id' => $id]);
        $this->assertDatabaseHas('prefabricado_movimientos', ['prefabricado_id' => $va->id, 'tipo' => 'pasado', 'cantidad' => 6, 'saldo' => 8]);
        $this->assertDatabaseCount('notificaciones', 0);
        $this->postJson("/api/prefabricados/productos/{$id}/pasar", ['destino_id' => 1, 'que_pasa' => 'eliminar'])->assertStatus(404);

        // Dejar: queda en 0, y se puede cambiar la medida al pasar.
        $id   = $nuevo(['medida' => null]);
        $fila = Prefabricado::filaDe($id, null);
        $this->postJson("/api/prefabricados/productos/{$id}/pasar", ['destino_id' => 2, 'que_pasa' => 'dejar', 'medidas' => [$fila->id => '1.60']])->assertOk();
        $this->assertSame(0, $fila->fresh()->cantidad);
        $this->assertSame([6, 'esqueleteria'], [Prefabricado::filaDe(2, '1.60')->cantidad, Prefabricado::filaDe(2, '1.60')->etapa]);
        $this->assertDatabaseHas('productos', ['id' => $id, 'por_completar' => true]);
        $this->postJson("/api/prefabricados/productos/{$id}/pasar", ['destino_id' => 2, 'que_pasa' => 'dejar'])->assertStatus(422);

        // Con terminados en la Reserva no se elimina: se perderían de vista.
        DB::table('inventario')->where('producto_id', $id)->update(['cantidad_disponible' => 1]);
        $this->postJson("/api/prefabricados/productos/{$id}/pasar", ['destino_id' => 2, 'que_pasa' => 'eliminar'])->assertStatus(422);

        // Un suelto de antes también; uno a la venta no se pasa.
        $s = $this->crear($u, ['producto_ids' => [], 'cantidad_inicial' => 4])->json('id');
        $this->postJson("/api/prefabricados/{$s}/pasar", ['destino_id' => 2, 'que_pasa' => 'eliminar'])->assertOk()->assertJsonPath('pasados', 4);
        $this->assertDatabaseMissing('prefabricados', ['id' => $s]);
        $this->postJson('/api/prefabricados/productos/1/pasar', ['destino_id' => 2, 'que_pasa' => 'dejar'])->assertStatus(422);
    }

    public function test_desde_la_reserva_se_edita_uno_a_la_venta_con_su_permiso(): void
    {
        $this->esquemaProductoCompleto();
        Schema::table('usuarios', function (Blueprint $t) {
            $t->boolean('edita_reserva')->default(false);
        });
        $edita = $this->usuario(['acceso_reserva' => true, 'edita_reserva' => true])->fresh();
        $mira  = $this->usuario(['acceso_reserva' => true])->fresh();

        $this->actingAs($mira)->patchJson('/api/productos/1', ['precio_base' => 5000])->assertStatus(403);
        $this->actingAs($edita)->patchJson('/api/productos/1', ['precio_base' => 5000])->assertOk();
        $this->assertEquals(5000, \App\Models\Producto::find(1)->precio_base);
        $this->actingAs($edita)->patchJson('/api/prefabricados/productos/1/datos', ['categoria' => 'Otra'])->assertOk();

        // Quien no tiene tienda escoge en cuáles queda (antes quedaba creado, sin tienda y con error).
        $nuevo = ['nombre' => 'Banca nueva', 'precio_base' => 1000];
        $this->actingAs($edita)->postJson('/api/productos', $nuevo)->assertStatus(422);
        $this->assertDatabaseMissing('productos', ['nombre' => 'Banca nueva']);
        $tienda = \App\Models\Tienda::value('id');
        $id = $this->actingAs($edita)->postJson('/api/productos', $nuevo + ['tiendas' => [$tienda]])->assertCreated()->json('id');
        $this->assertDatabaseHas('inventario', ['producto_id' => $id, 'tienda_id' => $tienda]);
    }

    public function test_editar_los_productos_es_un_permiso_aparte_de_verlos_y_moverlos(): void
    {
        $this->esquemaProductoCompleto();
        Schema::table('usuarios', fn (Blueprint $t) => $t->boolean('edita_prefabricados')->default(false));
        $edita = $this->usuario(['acceso_reserva' => true, 'edita_prefabricados' => true])->fresh();
        $mira  = $this->usuario(['acceso_reserva' => true])->fresh();
        $id    = $this->actingAs($edita)->postJson('/api/prefabricados/producto-nuevo', $this->datosNuevo())->assertCreated()->json('id');
        $suelto = $this->crear($edita, ['producto_ids' => []])->assertCreated()->json('id');

        $this->actingAs($mira);
        $this->postJson('/api/prefabricados/producto-nuevo', $this->datosNuevo())->assertStatus(403);
        $this->postJson('/api/prefabricados', ['nombre' => 'Otro'])->assertStatus(403);
        $this->patchJson("/api/prefabricados/productos/{$id}/datos", ['nombre' => 'Otra'])->assertStatus(403);
        $this->deleteJson("/api/prefabricados/productos/{$id}")->assertStatus(403);
        $this->patchJson("/api/prefabricados/{$suelto}", ['nombre' => 'Otro'])->assertStatus(403);
        $this->patchJson("/api/prefabricados/{$suelto}/activo", ['activo' => false])->assertStatus(403);
        $this->postJson("/api/prefabricados/{$suelto}/editar", ['nombre' => 'Otro'])->assertStatus(403);
        $this->deleteJson("/api/prefabricados/{$suelto}")->assertStatus(403);
        // Ver y mover cantidades sigue igual.
        $this->getJson('/api/prefabricados/productos')->assertOk();
        $this->postJson("/api/prefabricados/productos/{$id}/stock", ['tipo' => 'entrada', 'cantidad' => 1, 'medida' => '1.40'])->assertSuccessful();

        // El permiso no alcanza para uno a la venta, ni sirve sin entrar a Prefabricados.
        $this->actingAs($edita)->patchJson('/api/prefabricados/productos/1/datos', ['categoria' => 'Otra'])->assertStatus(403);
        $this->actingAs($edita)->deleteJson("/api/prefabricados/productos/{$id}")->assertOk();
        $this->actingAs($this->usuario(['edita_prefabricados' => true])->fresh())
            ->postJson('/api/prefabricados/producto-nuevo', $this->datosNuevo())->assertStatus(403);
    }

    public function test_uno_que_ya_esta_a_la_venta_solo_lo_cambia_supervisor_o_quien_edita_el_catalogo(): void
    {
        $this->esquemaProductoCompleto();
        // El producto 1 (Silla Bali) es del catálogo y está a la venta.
        $this->actingAs($this->usuario(['acceso_reserva' => true]))
            ->patchJson('/api/prefabricados/productos/1/datos', ['categoria' => 'Otra'])->assertStatus(403);
        $this->actingAs($this->usuario(['acceso_reserva' => true, 'edita_catalogo' => true]))
            ->patchJson('/api/prefabricados/productos/1/datos', ['categoria' => 'Sillas'])->assertOk();
        $this->actingAs($this->usuario(['rol' => 'supervisor']))
            ->patchJson('/api/prefabricados/productos/1/datos', ['nombre' => 'Silla Bali 2'])->assertOk();
        $this->assertSame('Silla Bali 2', DB::table('productos')->where('id', 1)->value('nombre'));
    }

    public function test_en_prefabricados_se_escogen_categorias_completas_o_pasos_sueltos(): void
    {
        $sup = $this->usuario(['rol' => 'supervisor']);
        // Sin escoger nada: todos los pasos menos despacho, como siempre.
        $claves = fn () => collect($this->actingAs($sup)->getJson('/api/prefabricados/productos')->json('etapas'))->pluck('clave')->all();
        $this->assertSame(['ebanisteria', 'esqueleteria', 'tapizado'], $claves());

        $grupos = $this->actingAs($sup)->patchJson('/api/tipos-proceso/grupos', ['grupos' => [
            ['nombre' => 'Producción',  'pasos' => ['ebanisteria', 'esqueleteria'], 'usos' => ['nuevo']],
            ['nombre' => 'Restauración', 'pasos' => ['tapizado'], 'usos' => ['restauracion']],
        ]])->assertOk()->json('grupos');
        // Las categorías no cambian Prefabricados: es su propio ajuste.
        $this->assertSame(['ebanisteria', 'esqueleteria', 'tapizado'], $claves());
        $this->assertSame(['tapizado'], \App\Models\TipoProceso::pasosPara('restauracion'));
        // "Prefabricados" ya no es un uso de una categoría.
        $this->actingAs($sup)->patchJson('/api/tipos-proceso/grupos', ['grupos' => [
            ['nombre' => 'X', 'pasos' => [], 'usos' => ['prefabricado']],
        ]])->assertStatus(422);

        // Una categoría completa.
        $this->actingAs($sup)->patchJson('/api/tipos-proceso/prefabricados', ['grupos' => [$grupos[1]['id']], 'pasos' => []])->assertOk();
        $this->assertSame(['tapizado'], $claves());
        // Categoría + un paso suelto, en el orden del taller.
        $this->actingAs($sup)->patchJson('/api/tipos-proceso/prefabricados', ['grupos' => [$grupos[1]['id']], 'pasos' => ['ebanisteria']])->assertOk();
        $this->assertSame(['ebanisteria', 'tapizado'], $claves());

        // Sigue a la categoría: un paso que se le agrega después también sale.
        $this->actingAs($sup)->patchJson('/api/tipos-proceso/grupos', ['grupos' => [
            $grupos[0],
            ['id' => $grupos[1]['id'], 'nombre' => 'Restauración', 'pasos' => ['tapizado', 'esqueleteria'], 'usos' => ['restauracion']],
        ]])->assertOk();
        $this->assertSame(['ebanisteria', 'esqueleteria', 'tapizado'], $claves());

        // Borrar la categoría la saca de Prefabricados; queda el paso suelto.
        $this->actingAs($sup)->patchJson('/api/tipos-proceso/grupos', ['grupos' => [$grupos[0]]])->assertOk();
        $this->assertSame(['ebanisteria'], $claves());
        $this->actingAs($sup)->getJson('/api/tipos-proceso')->assertOk()
            ->assertJsonPath('prefabricados.grupos', [])->assertJsonPath('prefabricados.pasos', ['ebanisteria'])
            ->assertJsonPath('puede_ajustar_prefabricados', true);

        // Quien no es supervisor (ni super admin) no lo cambia.
        $this->actingAs($this->usuario(['acceso_produccion' => true]))
            ->patchJson('/api/tipos-proceso/prefabricados', ['grupos' => [], 'pasos' => []])->assertStatus(403);
    }

    public function test_con_un_super_admin_solo_el_ajusta_los_pasos_de_prefabricados(): void
    {
        Schema::table('usuarios', fn (Blueprint $t) => $t->boolean('es_super_admin')->default(false));
        $sup   = $this->usuario(['rol' => 'supervisor']);
        $super = $this->usuario(['rol' => 'supervisor', 'es_super_admin' => true]);

        $this->actingAs($sup)->patchJson('/api/tipos-proceso/prefabricados', ['grupos' => [], 'pasos' => ['tapizado']])->assertStatus(403);
        $this->actingAs($sup)->getJson('/api/tipos-proceso')->assertJsonPath('puede_ajustar_prefabricados', false);
        \App\Support\RangoDeUsuarios::olvidar();
        $this->actingAs($super)->patchJson('/api/tipos-proceso/prefabricados', ['grupos' => [], 'pasos' => ['tapizado']])->assertOk();
        $this->assertSame(['tapizado'], \App\Models\TipoProceso::pasosPara('prefabricado'));
    }


    public function test_solo_un_supervisor_cambia_las_categorias_y_no_se_repiten_ni_usan_pasos_que_no_existen(): void
    {
        $this->actingAs($this->usuario(['acceso_produccion' => true]))
            ->patchJson('/api/tipos-proceso/grupos', ['grupos' => []])->assertStatus(403);
        $sup = $this->usuario(['rol' => 'supervisor']);
        $this->actingAs($sup)->patchJson('/api/tipos-proceso/grupos', ['grupos' => [
            ['nombre' => 'Fabricar', 'pasos' => ['no_existe'], 'usos' => []],
        ]])->assertStatus(422);
        $this->actingAs($sup)->patchJson('/api/tipos-proceso/grupos', ['grupos' => [
            ['nombre' => 'Fabricar', 'pasos' => [], 'usos' => []],
            ['nombre' => 'fabricar', 'pasos' => [], 'usos' => []],
        ]])->assertStatus(422);
        // Borrarlas todas deja todo como antes.
        $this->actingAs($sup)->patchJson('/api/tipos-proceso/grupos', ['grupos' => []])->assertOk();
        $this->assertNull(\App\Models\TipoProceso::pasosPara('prefabricado'));
    }

    public function test_eliminar_un_producto_creado_en_prefabricados_que_no_se_uso_lo_borra_con_sus_filas(): void
    {
        [$fabrica] = $this->esquemaProductoCompleto();
        $reserva = $this->usuario(['acceso_reserva' => true]);
        $id = $this->actingAs($reserva)->postJson('/api/prefabricados/producto-nuevo', $this->datosNuevo())->json('id');

        $this->actingAs($this->usuario())->deleteJson("/api/prefabricados/productos/{$id}")->assertStatus(403);
        $this->actingAs($reserva)->deleteJson("/api/prefabricados/productos/{$id}")->assertOk()->assertJsonPath('borrado', true);

        $this->assertFalse(DB::table('productos')->where('id', $id)->exists());
        $this->assertFalse(DB::table('inventario')->where('producto_id', $id)->exists());
        $this->assertSame(0, DB::table('prefabricado_producto')->where('producto_id', $id)->count());
        $this->assertSame(0, DB::table('prefabricados')->where('nombre', 'Silla Toscana')->count());
        $this->assertSame(0, DB::table('prefabricado_movimientos')->count());
    }

    public function test_eliminar_uno_que_ya_se_uso_lo_archiva_y_uno_a_la_venta_no_se_elimina_aqui(): void
    {
        $this->esquemaProductoCompleto();
        Schema::create('orden_items', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('producto_id')->nullable(); });
        $reserva = $this->usuario(['acceso_reserva' => true]);
        $id = $this->actingAs($reserva)->postJson('/api/prefabricados/producto-nuevo', $this->datosNuevo())->json('id');
        DB::table('orden_items')->insert(['producto_id' => $id]);

        $this->actingAs($reserva)->deleteJson("/api/prefabricados/productos/{$id}")->assertOk()->assertJsonPath('borrado', false);
        $p = DB::table('productos')->find($id);
        $this->assertSame(0, (int) $p->activo);
        $this->assertSame(0, (int) $p->por_completar);
        $this->assertSame(0, (int) DB::table('prefabricados')->where('nombre', 'Silla Toscana')->value('activo'));
        // Ya no sale en la lista.
        $lista = $this->actingAs($reserva)->getJson('/api/prefabricados/productos')->json('lista.data');
        $this->assertNull(collect($lista)->firstWhere('id', $id));

        // El producto 1 está a la venta: se elimina en Inventario.
        $this->actingAs($this->usuario(['rol' => 'supervisor']))->deleteJson('/api/prefabricados/productos/1')->assertStatus(422);
    }

    public function test_un_suelto_de_antes_se_edita_y_queda_con_su_producto_por_completar_sin_avisar(): void
    {
        $this->esquemaProductoCompleto();
        $reserva = $this->usuario(['acceso_reserva' => true]);
        $id = $this->crear($reserva, ['nombre' => 'Silla barrotes', 'producto_ids' => [], 'medida' => '45x50', 'cantidad_inicial' => 11])
            ->assertCreated()->json('id');

        $this->actingAs($this->usuario())->postJson("/api/prefabricados/{$id}/editar", ['nombre' => 'X'])->assertStatus(403);
        $pid = $this->actingAs($reserva)->postJson("/api/prefabricados/{$id}/editar", [
            'nombre' => 'Silla comedor espaldar barrotes', 'categoria' => 'Sillas', 'material' => 'Roble',
        ])->assertOk()->json('producto_id');

        $p = DB::table('productos')->find($pid);
        $this->assertSame('Silla comedor espaldar barrotes', $p->nombre);
        $this->assertSame('Sillas', $p->categoria);
        $this->assertSame('Roble', $p->material);
        $this->assertSame(0, (int) $p->activo);
        $this->assertSame(1, (int) $p->por_completar);
        $this->assertSame('Silla comedor espaldar barrotes', DB::table('prefabricados')->where('id', $id)->value('nombre'));
        $this->assertSame(11, (int) DB::table('prefabricados')->where('id', $id)->value('cantidad'));
        // Todavía no hay nada que vender: sin aviso.
        $this->assertSame(0, DB::table('notificaciones')->count());

        // Ya no es suelto: sale como tarjeta del producto, con su Editar normal.
        $lista = $this->actingAs($reserva)->getJson('/api/prefabricados/productos')->assertOk();
        $this->assertSame([], $lista->json('sueltos'));
        $this->actingAs($reserva)->postJson("/api/prefabricados/{$id}/editar", ['nombre' => 'Otra'])->assertStatus(422);
    }

    public function test_un_suelto_que_no_se_uso_se_borra_y_uno_que_uso_el_taller_se_archiva(): void
    {
        $this->esquemaProductoCompleto();
        $reserva = $this->usuario(['acceso_reserva' => true]);
        $a = $this->crear($reserva, ['nombre' => 'Silla A', 'producto_ids' => [], 'cantidad_inicial' => 3])->json('id');
        $b = $this->crear($reserva, ['nombre' => 'Silla B', 'producto_ids' => [], 'cantidad_inicial' => 2])->json('id');
        Schema::create('produccion', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('prefabricado_id')->nullable(); });
        DB::table('produccion')->insert(['prefabricado_id' => $b]);

        $this->actingAs($reserva)->deleteJson("/api/prefabricados/{$a}")->assertOk()->assertJsonPath('borrado', true);
        $this->assertFalse(DB::table('prefabricados')->where('id', $a)->exists());
        $this->assertSame(0, DB::table('prefabricado_movimientos')->where('prefabricado_id', $a)->count());

        $this->actingAs($reserva)->deleteJson("/api/prefabricados/{$b}")->assertOk()->assertJsonPath('borrado', false);
        $this->assertSame(0, (int) DB::table('prefabricados')->where('id', $b)->value('activo'));
        $this->assertSame([], $this->actingAs($reserva)->getJson('/api/prefabricados/productos')->json('sueltos'));
    }
}
