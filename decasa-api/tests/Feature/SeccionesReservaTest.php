<?php

namespace Tests\Feature;

use App\Models\Inventario;
use App\Models\Usuario;
use App\Services\MovimientoPrefabricado;
use App\Services\SeccionesReserva;
use App\Support\RegistroKardex;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Los apartados de la Reserva (usuario, 2026-12-24): salas o bodegas con nombre
 * propio para saber dónde está cada cosa, en Terminados y en Prefabricados. No
 * tienen stock propio: lo ubicado nunca pasa del total.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class SeccionesReservaTest extends TestCase
{
    private Usuario $jefa;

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
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('activa')->default(true); $t->boolean('es_fabrica')->default(false);
        });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('categoria')->nullable(); $t->decimal('precio_base', 12, 2)->default(0);
            $t->string('foto_url')->nullable();
            $t->boolean('es_tapizado')->default(false); $t->boolean('tiene_tallas')->default(false);
            $t->boolean('activo')->default(true);
            // Lo que escribe "Nuevo" de Prefabricados.
            $t->boolean('por_completar')->default(false); $t->boolean('personalizable')->default(false);
            $t->string('medidas')->nullable(); $t->string('material')->nullable(); $t->text('descripcion')->nullable();
            $t->timestamps();
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            $t->integer('stock_minimo')->default(0); $t->timestamp('updated_at')->nullable();
        });
        Schema::create('tipos_proceso', function (Blueprint $t) {
            $t->id(); $t->string('clave'); $t->string('nombre'); $t->boolean('activo')->default(true);
            $t->unsignedTinyInteger('orden')->default(1);
        });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('tipo_proceso_id');
            $t->string('linea')->default('ambas');
        });
        if (! Schema::hasTable('configuracion')) {
            Schema::create('configuracion', function (Blueprint $t) { $t->id(); $t->string('clave')->unique(); $t->text('valor')->nullable(); });
        }
        PrefabricadosTest::crearTablasPrefabricados();
        $this->completarEsquemaDeEntregas();
        // El aviso de que salió stock llega por el kardex.
        if (! Schema::hasTable('kardex')) {
            (require base_path('database/migrations/2026_12_21_000005_crear_kardex.php'))->up();
        }
        (require base_path('database/migrations/2026_12_29_000001_crear_secciones_de_la_reserva.php'))->up();
        RegistroKardex::olvidar();
        SeccionesReserva::olvidarCache();
        \App\Support\Esquema::olvidar();

        DB::table('tiendas')->insert([
            ['id' => 1, 'nombre' => 'Centro', 'es_fabrica' => false],
            ['id' => 9, 'nombre' => 'Fábrica', 'es_fabrica' => true],
        ]);
        DB::table('productos')->insert([
            ['id' => 1, 'nombre' => 'Sofá Roma'],
            ['id' => 2, 'nombre' => 'Silla Bali'],
        ]);
        DB::table('inventario')->insert([
            ['producto_id' => 1, 'tienda_id' => 9, 'cantidad_disponible' => 5],
            ['producto_id' => 2, 'tienda_id' => 9, 'cantidad_disponible' => 3],
            ['producto_id' => 1, 'tienda_id' => 1, 'cantidad_disponible' => 4],
        ]);
        $this->jefa = $this->usuario(['rol' => 'supervisor', 'acceso_reserva' => true]);
    }

    private function usuario(array $extra = []): Usuario
    {
        return Usuario::create(array_merge([
            'nombre' => 'Persona', 'email' => uniqid() . '@d.com', 'password' => 'x', 'rol' => 'vendedor', 'created_at' => now(),
        ], $extra));
    }

    private function crear(string $nombre): int
    {
        return $this->actingAs($this->jefa)->postJson('/api/reserva/secciones', ['nombre' => $nombre])
            ->assertCreated()->json('id');
    }

    private function repartir(int $productoId, array $reparto)
    {
        $filas = [];
        foreach ($reparto as $seccion => $n) $filas[] = ['seccion_id' => $seccion, 'cantidad' => $n];

        return $this->actingAs($this->jefa)->putJson("/api/reserva/secciones/producto/{$productoId}", ['reparto' => $filas]);
    }

    /** [seccion_id => cantidad] de un producto. */
    private function donde(int $productoId): array
    {
        return collect(SeccionesReserva::de(SeccionesReserva::PRODUCTO, [$productoId])[$productoId] ?? [])
            ->pluck('cantidad', 'seccion_id')->all();
    }

    private function disponible(int $productoId = 1): int
    {
        return (int) DB::table('inventario')->where('producto_id', $productoId)->where('tienda_id', 9)->value('cantidad_disponible');
    }

    private function salida(int $cantidad, ?int $seccion = null)
    {
        return $this->actingAs($this->jefa)->postJson('/api/reserva/salida', array_filter([
            'producto_id' => 1, 'cantidad' => $cantidad, 'seccion_id' => $seccion,
        ], fn ($v) => $v !== null));
    }

    public function test_crear_renombrar_y_quien_puede(): void
    {
        $sala = $this->crear('Sala principal');
        $this->actingAs($this->jefa)->postJson('/api/reserva/secciones', ['nombre' => ' sala PRINCIPAL '])->assertStatus(422);
        $this->actingAs($this->jefa)->patchJson("/api/reserva/secciones/{$sala}", ['nombre' => 'Sala de arriba'])
            ->assertOk()->assertJson(['nombre' => 'Sala de arriba']);
        // Cambiarle solo las mayúsculas a sí mismo no es repetido.
        $this->actingAs($this->jefa)->patchJson("/api/reserva/secciones/{$sala}", ['nombre' => 'SALA de arriba'])->assertOk();

        $this->actingAs($this->usuario())->getJson('/api/reserva/secciones')->assertForbidden();
        $this->actingAs($this->usuario())->postJson('/api/reserva/secciones', ['nombre' => 'X'])->assertForbidden();
        // Quien solo tiene Producción ve y crea apartados (son los de sus
        // prefabricados), pero no ubica terminados.
        $taller = $this->usuario(['acceso_produccion' => true]);
        $this->actingAs($taller)->getJson('/api/reserva/secciones')->assertOk();
        $this->actingAs($taller)->putJson('/api/reserva/secciones/producto/1', ['reparto' => []])->assertForbidden();
    }

    public function test_repartir_filtrar_y_contar(): void
    {
        $sala  = $this->crear('Sala');
        $atras = $this->crear('Atrás');

        $this->repartir(1, [$sala => 2, $atras => 1])->assertOk();
        $this->assertSame([$sala => 2, $atras => 1], $this->donde(1));
        $this->repartir(1, [$sala => 4, $atras => 2])->assertStatus(422); // hay 5
        $this->assertSame([$sala => 2, $atras => 1], $this->donde(1));
        $this->repartir(2, [999 => 1])->assertStatus(422); // no existe

        $nombres = fn (string $q) => collect($this->actingAs($this->jefa)->getJson("/api/reserva/inventario{$q}")->assertOk()->json('data'))
            ->pluck('producto.nombre')->all();
        $this->assertSame(['Sofá Roma'], $nombres("?seccion={$atras}"));
        // Sin apartado: quedan 2 sofás y las 3 sillas, de más a menos.
        $this->assertSame(['Silla Bali', 'Sofá Roma'], $nombres('?seccion=sin'));
        $lista = $this->actingAs($this->jefa)->getJson('/api/reserva/inventario')->json('data');
        $this->assertSame([['seccion_id' => $sala, 'cantidad' => 2], ['seccion_id' => $atras, 'cantidad' => 1]], $lista[0]['secciones']);

        $r = $this->actingAs($this->jefa)->getJson('/api/reserva/secciones')->assertOk()->json();
        $this->assertSame([2, 1], array_column($r['secciones'], 'terminados'));
        $this->assertSame(5, $r['sin']['terminados']); // 8 en fábrica − 3 ubicadas

        // Quitar el apartado no quita unidades.
        $this->actingAs($this->jefa)->deleteJson("/api/reserva/secciones/{$atras}")->assertOk();
        $this->assertSame([$sala => 2], $this->donde(1));
        $this->assertSame(5, $this->disponible());
    }

    public function test_al_salir_se_descuenta_primero_lo_sin_apartado(): void
    {
        $sala  = $this->crear('Sala');
        $atras = $this->crear('Atrás');
        $this->repartir(1, [$sala => 3, $atras => 1])->assertOk(); // 1 sin apartado

        $this->salida(1)->assertOk();
        $this->assertSame([$sala => 3, $atras => 1], $this->donde(1));

        // Ya no hay sin apartado: sale del que más tiene.
        $this->salida(1)->assertOk();
        $this->assertSame([$sala => 2, $atras => 1], $this->donde(1));
    }

    public function test_salida_diciendo_de_cual_apartado(): void
    {
        $sala  = $this->crear('Sala');
        $atras = $this->crear('Atrás');
        $this->repartir(1, [$sala => 3, $atras => 1])->assertOk();

        $this->salida(2, $atras)->assertStatus(422);
        $this->salida(2, 0)->assertStatus(422); // sin apartado solo hay 1
        $this->assertSame(5, $this->disponible());

        $this->salida(1, $atras)->assertOk();
        $this->assertSame([$sala => 3], $this->donde(1));
        $this->salida(1, 0)->assertOk();
        $this->assertSame([$sala => 3], $this->donde(1));
        $this->assertSame(3, $this->disponible());
    }

    /** Surtidos, traslados y entregas bajan el stock sin pasar por la Reserva. */
    public function test_cualquier_salida_de_la_fabrica_cuadra_los_apartados(): void
    {
        $sala = $this->crear('Sala');
        $this->repartir(1, [$sala => 5])->assertOk();

        // Otra tienda no toca nada.
        Inventario::where('producto_id', 1)->where('tienda_id', 1)->decrement('cantidad_disponible', 2);
        $this->assertSame([$sala => 5], $this->donde(1));

        DB::transaction(fn () => Inventario::where('producto_id', 1)->where('tienda_id', 9)->decrement('cantidad_disponible', 2));
        $this->assertSame([$sala => 3], $this->donde(1));

        Inventario::where('producto_id', 1)->where('tienda_id', 9)->first()->update(['cantidad_disponible' => 0]);
        $this->assertSame([], $this->donde(1));
    }

    public function test_entrada_al_apartado(): void
    {
        $sala = $this->crear('Sala');
        $this->actingAs($this->jefa)->postJson('/api/reserva/entrada', ['producto_id' => 2, 'cantidad' => 2, 'seccion_id' => $sala])->assertOk();
        $this->assertSame([$sala => 2], $this->donde(2));
        $this->assertSame(5, $this->disponible(2));
    }

    public function test_prefabricados_por_apartado(): void
    {
        $sala  = $this->crear('Sala');
        $atras = $this->crear('Atrás');
        $mover = fn (array $d) => $this->actingAs($this->jefa)->postJson('/api/prefabricados/productos/2/stock', $d);

        $id = $mover(['tipo' => 'entrada', 'cantidad' => 4, 'seccion_id' => $atras])->assertOk()->json('id');
        $mover(['tipo' => 'entrada', 'cantidad' => 2])->assertOk(); // sin apartado
        $mover(['tipo' => 'salida', 'cantidad' => 1, 'motivo' => 'Dañado', 'seccion_id' => $sala])->assertStatus(422);
        $mover(['tipo' => 'salida', 'cantidad' => 1, 'motivo' => 'Dañado', 'seccion_id' => $atras])->assertOk();

        $p = $this->actingAs($this->jefa)->getJson("/api/prefabricados/productos?seccion={$atras}")->assertOk()->json('lista.data');
        $this->assertSame([2], array_column($p, 'id'));
        $this->assertSame([['seccion_id' => $atras, 'cantidad' => 3]], $p[0]['filas'][0]['secciones']);
        $this->assertSame([], $this->actingAs($this->jefa)->getJson("/api/prefabricados/productos?seccion={$sala}")->json('lista.data'));
        $this->assertSame([2], array_column($this->actingAs($this->jefa)->getJson('/api/prefabricados/productos?seccion=sin')->json('lista.data'), 'id'));

        // Al taller: primero las 2 sin apartado, después las de atrás.
        MovimientoPrefabricado::mover($id, 'produccion', -3, 'Fabricación', $this->jefa->id);
        $this->assertSame(2, SeccionesReserva::de(SeccionesReserva::PREFABRICADO, [$id])[$id][0]['cantidad']);

        // Pasarlas a la sala: el reparto se reemplaza completo.
        $this->actingAs($this->jefa)->putJson("/api/reserva/secciones/prefabricado/{$id}", ['reparto' => [['seccion_id' => $sala, 'cantidad' => 2]]])
            ->assertOk()->assertJson(['apartados' => [['seccion_id' => $sala, 'cantidad' => 2]]]);
        $r = $this->actingAs($this->jefa)->getJson('/api/reserva/secciones')->json();
        $this->assertSame([2, 0], array_column($r['secciones'], 'prefabricados'));
        $this->assertSame(0, $r['sin']['prefabricados']);
    }

    public function test_prefabricado_nuevo_queda_en_el_apartado(): void
    {
        $sala = $this->crear('Sala');
        $this->actingAs($this->jefa)->postJson('/api/prefabricados/producto-nuevo', [
            'nombre' => 'Butaco viejo', 'cantidad_inicial' => 3, 'seccion_id' => $sala,
        ])->assertSuccessful();

        $fila = (int) DB::table('prefabricados')->orderByDesc('id')->value('id');
        $this->assertSame([['seccion_id' => $sala, 'cantidad' => 3]],
            SeccionesReserva::de(SeccionesReserva::PREFABRICADO, [$fila])[$fila]);

        // Era otro producto: se pasan y siguen en el mismo apartado.
        $creado = (int) DB::table('prefabricado_producto')->where('prefabricado_id', $fila)->value('producto_id');
        $this->actingAs($this->jefa)->postJson("/api/prefabricados/productos/{$creado}/pasar", ['destino_id' => 1, 'que_pasa' => 'eliminar'])->assertOk();
        $va = \App\Models\Prefabricado::filaDe(1, null)->id;
        $this->assertSame([['seccion_id' => $sala, 'cantidad' => 3]], SeccionesReserva::de(SeccionesReserva::PREFABRICADO, [$va])[$va]);
        $this->assertSame([], SeccionesReserva::de(SeccionesReserva::PREFABRICADO, [$fila]));
    }

    public function test_prefabricado_suelto_por_apartado(): void
    {
        $sala = $this->crear('Sala');
        $id = $this->actingAs($this->jefa)->postJson('/api/prefabricados', ['nombre' => 'Modelo viejo', 'cantidad_inicial' => 2])
            ->assertCreated()->json('id');
        $this->actingAs($this->jefa)->postJson("/api/prefabricados/{$id}/movimiento", ['tipo' => 'entrada', 'cantidad' => 1, 'seccion_id' => $sala])->assertOk();

        $r = $this->actingAs($this->jefa)->getJson("/api/prefabricados/productos?seccion={$sala}")->assertOk()->json();
        $this->assertSame([['seccion_id' => $sala, 'cantidad' => 1]], $r['sueltos'][0]['secciones']);
        $this->assertSame([], $r['lista']['data']);
    }
}
