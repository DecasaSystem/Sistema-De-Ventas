<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * El precio de una venta hecho por el servidor (MotorDePrecios, 2026-12-22).
 * Es la misma cuenta que hace Nueva orden (precioEfectivo, promoParaItem,
 * rebajaDePromo, precioPieza, lineaParaEnviar, descuentoTotal,
 * descuentoCondicionado, valorTotal): cada cifra esperada sale de hacer a mano
 * lo que hace la pantalla. Si una de estas pruebas cambia, cambió una regla de
 * plata: preguntar antes.
 */
class MotorDePreciosTest extends TestCase
{
    private Usuario $vendedora;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) { $t->id(); $t->string('nombre'); });
        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->decimal('precio_base', 15, 2)->default(0);
            $t->unsignedInteger('piezas_por_juego')->nullable(); $t->decimal('precio_pieza', 15, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('producto_variante_configs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tipo_variante_id')->default(1);
            $t->unsignedBigInteger('opcion_id')->default(1); $t->decimal('precio_adicional', 15, 2)->default(0);
            $t->unsignedInteger('piezas_por_juego')->nullable(); $t->timestamps();
        });
        Schema::create('producto_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->decimal('precio_variante', 15, 2)->nullable(); $t->timestamps();
        });
        Schema::create('ordenes', function (Blueprint $t) { $t->id(); $t->string('estado')->default('pendiente_anticipo'); $t->timestamps(); });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->integer('cantidad')->default(1);
            $t->date('devuelto_en')->nullable(); $t->timestamps();
        });
        (require database_path('migrations/2026_10_23_000001_promociones_por_tienda.php'))->up();
        (require database_path('migrations/2026_11_03_000001_promociones_varios_productos.php'))->up();
        (require database_path('migrations/2026_12_10_000002_promociones_a_que_aplican.php'))->up();

        DB::table('tiendas')->insert([['id' => 1, 'nombre' => 'Unicentro'], ['id' => 2, 'nombre' => 'El Edén']]);
        DB::table('productos')->insert([
            // Cama: $1.500.000; la 1.40 vale $1.800.000, la 1.00 $1.200.000 y el baúl $300.000.
            ['id' => 10, 'nombre' => 'CAMA BALI', 'precio_base' => 1500000, 'piezas_por_juego' => null, 'precio_pieza' => null],
            ['id' => 20, 'nombre' => 'COMEDOR ROMA', 'precio_base' => 2000000, 'piezas_por_juego' => null, 'precio_pieza' => null],
            // Mesas de noche de a 2, sin precio de pieza propio: la pieza sale del juego repartido.
            ['id' => 30, 'nombre' => 'MESA NILO', 'precio_base' => 900000, 'piezas_por_juego' => 2, 'precio_pieza' => null],
            // De a 2 con precio de pieza propio.
            ['id' => 31, 'nombre' => 'SILLA ALA', 'precio_base' => 900000, 'piezas_por_juego' => 2, 'precio_pieza' => 500000],
            ['id' => 40, 'nombre' => 'SOFÁ LUNA', 'precio_base' => 3000000, 'piezas_por_juego' => null, 'precio_pieza' => null],
        ]);
        DB::table('producto_variante_configs')->insert([
            ['id' => 100, 'producto_id' => 10, 'precio_adicional' => 1800000, 'piezas_por_juego' => null],
            ['id' => 101, 'producto_id' => 10, 'precio_adicional' => 1200000, 'piezas_por_juego' => null],
            ['id' => 102, 'producto_id' => 10, 'precio_adicional' => 300000, 'piezas_por_juego' => null],
            ['id' => 103, 'producto_id' => 10, 'precio_adicional' => 0, 'piezas_por_juego' => null],
            // Unas alas que vienen de a 4 en un producto de a 2.
            ['id' => 300, 'producto_id' => 31, 'precio_adicional' => 2100000, 'piezas_por_juego' => 4],
        ]);
        DB::table('producto_variantes')->insert([
            ['id' => 50, 'producto_id' => 40, 'precio_variante' => 3200000],
            ['id' => 51, 'producto_id' => 40, 'precio_variante' => null],
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-22 15:00', 'America/Bogota'));
        // 15 % a la cama de 1.40 y $200.000 a toda la cama, en Unicentro.
        $this->promo(1, 'porcentaje', 15, [['producto_id' => 10, 'config_id' => 100]], [1]);
        $this->promo(2, 'monto', 200000, [['producto_id' => 10]], [1]);
        // Las mesas en juego quedan en $800.000, solo lo que hay en existencia.
        $this->promo(3, 'precio', 800000, [['producto_id' => 30]], [1], ['aplica_a' => 'existencia']);
        // El comedor tiene promoción solo en El Edén.
        $this->promo(4, 'porcentaje', 50, [['producto_id' => 20]], [2]);

        $this->vendedora = Usuario::forceCreate(['nombre' => 'Gladys', 'rol' => 'vendedor', 'activo' => true, 'tienda_default_id' => 1]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function promo(int $id, string $tipo, float $valor, array $objetivos, array $tiendas, array $extra = []): void
    {
        DB::table('promociones')->insert(array_merge([
            'id' => $id, 'nombre' => "Promo {$id}", 'tipo' => $tipo, 'valor' => $valor,
            'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31', 'activa' => true, 'aplica_a' => 'todo',
        ], $extra));
        foreach ($objetivos as $o) DB::table('promocion_productos')->insert(['promocion_id' => $id] + $o);
        foreach ($tiendas as $t) DB::table('promocion_tienda')->insert(['promocion_id' => $id, 'tienda_id' => $t]);
    }

    private function cotizar(array $items, array $resto = [])
    {
        return $this->actingAs($this->vendedora)->postJson('/api/precios/cotizar', ['tienda_id' => 1, 'items' => $items] + $resto)->assertOk();
    }

    public function test_precio_de_lista_por_version_tela_y_varias_opciones(): void
    {
        $r = $this->cotizar([
            ['producto_id' => 20, 'cantidad' => 1],                              // sin versiones
            ['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [101]],       // 1.00: precio completo de la versión
            ['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [103]],       // opción en $0: el del producto
            ['producto_id' => 40, 'cantidad' => 1, 'variante_id' => 50],         // tela con precio propio
            ['producto_id' => 40, 'cantidad' => 1, 'variante_id' => 51],         // tela sin precio: el del producto
        ]);
        $this->assertSame([2000000, 1200000, 1500000, 3200000, 3000000], array_map('intval', array_column($r->json('lineas'), 'lista')));

        // 1.40 + baúl suman sus precios, como en el selector de Nueva orden.
        $r = $this->cotizar([['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [102, 101], 'sin_promo' => true]]);
        $this->assertEquals(1500000, $r->json('lineas.0.lista'));
    }

    public function test_la_promocion_de_la_version_gana_sobre_la_del_producto(): void
    {
        $r = $this->cotizar([
            ['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [100]],
            ['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [101]],
            ['producto_id' => 10, 'cantidad' => 1],
        ]);
        // 1.40: la del 15 % (aunque la de $200.000 también le sirve).
        $r->assertJsonPath('lineas.0.promocion.id', 1)->assertJsonPath('lineas.0.promocion.rebaja', 270000);
        $this->assertEquals(1530000, $r->json('lineas.0.precio'));
        // 1.00: no tiene una propia, le toca la del producto entero.
        $r->assertJsonPath('lineas.1.promocion.id', 2);
        $this->assertEquals(1000000, $r->json('lineas.1.precio'));
        $this->assertEquals(1300000, $r->json('lineas.2.precio'));
        $this->assertEquals(1, $r->json('lineas.0.enviar.promocion_id'));
    }

    public function test_la_promocion_es_solo_de_la_tienda_de_la_venta(): void
    {
        $r = $this->cotizar([['producto_id' => 20, 'cantidad' => 1]]);
        $this->assertNull($r->json('lineas.0.promocion'));
        $r = $this->actingAs($this->vendedora)->postJson('/api/precios/cotizar', ['tienda_id' => 2, 'items' => [['producto_id' => 20, 'cantidad' => 1]]]);
        $this->assertEquals(1000000, $r->json('lineas.0.precio'));
    }

    public function test_lo_que_no_lleva_promocion(): void
    {
        $r = $this->cotizar([
            ['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [100], 'regalo' => true],
            ['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [100], 'cotizar_precio' => true],
            ['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [100], 'sin_promo' => true],
            ['producto_id' => 10, 'cantidad' => 1, 'personalizado' => true, 'precio' => 2500000],
            ['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [100], 'personalizado' => true, 'fabricar' => true],
        ]);
        foreach ([0, 1, 2, 3] as $i) $this->assertNull($r->json("lineas.{$i}.promocion"), "línea {$i}");
        $this->assertEquals(0, $r->json('lineas.0.precio'));
        // Lo personalizado lleva el precio que se le puso, no el del catálogo.
        $this->assertEquals(2500000, $r->json('lineas.3.precio'));
        // Mandado a fabricar igual (personalizable pero a su precio) sí la lleva.
        $this->assertEquals(1530000, $r->json('lineas.4.precio'));
    }

    public function test_juego_y_pieza_suelta(): void
    {
        $r = $this->cotizar([
            ['producto_id' => 30, 'cantidad' => 2, 'por_juego' => true],
            ['producto_id' => 30, 'cantidad' => 1, 'por_juego' => false],
            ['producto_id' => 30, 'cantidad' => 1, 'por_juego' => true, 'fabricar' => true],
            ['producto_id' => 31, 'cantidad' => 1, 'por_juego' => false],
            ['producto_id' => 31, 'cantidad' => 1, 'por_juego' => false, 'config_ids' => [300]],
        ]);
        // Juego de $900.000 a $800.000; al servidor van 4 piezas de $400.000.
        $this->assertEquals(800000, $r->json('lineas.0.precio'));
        $this->assertEquals(['cantidad' => 4, 'precio_unitario' => 400000, 'venta_juego' => 'juego', 'promocion_id' => 3], $r->json('lineas.0.enviar'));
        // Pieza suelta: $450.000 de lista; la promoción de precio se reparte: $400.000.
        $this->assertEquals(450000, $r->json('lineas.1.lista'));
        $this->assertEquals(400000, $r->json('lineas.1.precio'));
        $this->assertSame('pieza', $r->json('lineas.1.enviar.venta_juego'));
        // Lo que se manda a fabricar no la lleva (es solo existencia).
        $this->assertEquals(900000, $r->json('lineas.2.precio'));
        // Precio de pieza propio; y la opción de a 4 reparte su propio juego.
        $this->assertEquals(500000, $r->json('lineas.3.precio'));
        $this->assertEquals(525000, $r->json('lineas.4.precio'));
    }

    public function test_el_descuento_del_producto_va_sobre_la_promocion(): void
    {
        $r = $this->cotizar([
            ['producto_id' => 20, 'cantidad' => 1, 'descuento' => ['modo' => 'pct', 'valor' => 10]],
            ['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [100], 'descuento' => ['modo' => 'monto', 'valor' => 30000]],
            ['producto_id' => 30, 'cantidad' => 1, 'por_juego' => true, 'descuento' => ['modo' => 'monto', 'valor' => 50001]],
        ]);
        $this->assertEquals(1800000, $r->json('lineas.0.precio'));
        $this->assertEquals(['cantidad' => 1, 'precio_unitario' => 1800000, 'descuento_unitario' => 200000, 'descuento_pct' => 10], $r->json('lineas.0.enviar'));
        // $1.530.000 de promoción menos $30.000 del vendedor; el descuento no cuenta la promoción.
        $this->assertEquals(1500000, $r->json('lineas.1.precio'));
        $this->assertEquals(30000, $r->json('lineas.1.descuento'));
        // En juego, el descuento se guarda por pieza.
        $this->assertEquals(749999, $r->json('lineas.2.precio'));
        $this->assertEquals(374999.5, $r->json('lineas.2.enviar.precio_unitario'));
        $this->assertEquals(25000.5, $r->json('lineas.2.enviar.descuento_unitario'));
    }

    public function test_totales_descuento_general_efectivo_y_flete(): void
    {
        $items = [
            ['producto_id' => 20, 'cantidad' => 1, 'descuento' => ['modo' => 'pct', 'valor' => 10]],
            ['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [100], 'descuento' => ['modo' => 'monto', 'valor' => 30000]],
        ];
        $resto = [
            'descuento'              => ['modo' => 'monto', 'valor' => 100000],
            'descuento_condicionado' => ['modo' => 'pct', 'valor' => 5],
            'costo_envio'            => 50000,
            'anticipo'               => ['monto' => 1000000, 'medios' => ['efectivo']],
        ];
        $t = $this->cotizar($items, $resto)->json('totales');
        $this->assertEquals(3300000, $t['subtotal']);
        $this->assertEquals(100000, $t['descuento']);
        $this->assertEquals(160000, $t['descuento_condicionado']);   // 5 % de $3.200.000
        $this->assertEquals(3090000, $t['total']);                   // + flete entero
        $this->assertEquals(3800000, $t['precio_lista']);
        $this->assertEquals(270000, $t['rebaja_promociones']);
        $this->assertEquals(760000, $t['descuento_general']);
        $this->assertFalse($t['pierde_condicionado']);

        // Con una parte del anticipo con tarjeta el 5 % no se da desde el principio.
        $resto['anticipo']['medios'] = ['efectivo', 'tarjeta'];
        $t = $this->cotizar($items, $resto)->json('totales');
        $this->assertEquals(0, $t['descuento_condicionado']);
        $this->assertTrue($t['pierde_condicionado']);
        $this->assertEquals(3250000, $t['total']);

        // Guardado como borrador (firma a distancia) todavía no se pierde.
        $t = $this->cotizar($items, $resto + ['borrador' => true])->json('totales');
        $this->assertEquals(160000, $t['descuento_condicionado']);
    }

    public function test_lo_que_espera_precio_no_suma_ni_hace_perder_el_descuento(): void
    {
        $t = $this->cotizar([
            ['producto_id' => 20, 'cantidad' => 1],
            ['producto_id' => 10, 'cantidad' => 2, 'cotizar_precio' => true],
        ], [
            'descuento_condicionado' => ['modo' => 'monto', 'valor' => 100000],
            'anticipo' => ['monto' => 500000, 'medios' => ['tarjeta']],
        ])->json('totales');
        $this->assertEquals(2000000, $t['subtotal']);
        $this->assertEquals(100000, $t['descuento_condicionado']);
        $this->assertEquals(1900000, $t['total']);
    }

    public function test_los_descuentos_no_pasan_del_total(): void
    {
        $t = $this->cotizar([['producto_id' => 20, 'cantidad' => 1]], [
            'descuento'              => ['modo' => 'pct', 'valor' => 90000],   // % escrito como pesos: tope 100 %
            'descuento_condicionado' => ['modo' => 'monto', 'valor' => 5000],
            'costo_envio'            => 40000,
        ])->json('totales');
        $this->assertEquals(2000000, $t['descuento']);
        $this->assertEquals(0, $t['descuento_condicionado']);
        $this->assertEquals(40000, $t['total']);
    }

    public function test_avisa_si_el_precio_que_trae_la_pantalla_no_es_el_del_catalogo(): void
    {
        $r = $this->cotizar([
            ['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [100], 'precio' => 1500000],
            ['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [100], 'precio' => 1800000],
        ]);
        $r->assertJsonPath('lineas.0.avisos', ['precio_distinto_del_catalogo'])->assertJsonPath('lineas.1.avisos', []);
        // El motor manda: cuenta con el del catálogo.
        $this->assertEquals(1530000, $r->json('lineas.0.precio'));
    }

    public function test_lo_ya_pactado_en_un_borrador_o_cotizacion_se_respeta(): void
    {
        // La cotización se hizo a $1.400.000 con la promoción 1; hoy el catálogo dice otra cosa.
        $r = $this->cotizar([
            ['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [100], 'sin_promo' => true, 'precio' => 1400000,
             'promocion_id' => 1, 'descuento' => ['modo' => 'monto', 'valor' => 40000]],
        ]);
        $this->assertEquals(1400000, $r->json('lineas.0.lista'));
        $this->assertNull($r->json('lineas.0.promocion'));
        $this->assertEquals(1360000, $r->json('lineas.0.precio'));
        $this->assertEquals(1, $r->json('lineas.0.enviar.promocion_id'));
        $r->assertJsonPath('lineas.0.avisos', []);
    }

    public function test_la_pieza_puntual_solo_desde_su_tienda_y_con_cupo(): void
    {
        $this->promo(5, 'monto', 500000, [['producto_id' => 20]], [1], ['aplica_a' => 'pieza', 'tienda_origen_id' => 2, 'cupo' => 1]);
        $r = $this->cotizar([
            ['producto_id' => 20, 'cantidad' => 1, 'tienda_origen_id' => 2],
            ['producto_id' => 20, 'cantidad' => 1],
            ['producto_id' => 20, 'cantidad' => 2, 'tienda_origen_id' => 2],
        ]);
        $this->assertEquals(1500000, $r->json('lineas.0.precio'));
        $this->assertNull($r->json('lineas.1.promocion'));
        $this->assertNull($r->json('lineas.2.promocion'));    // pide más de lo que queda del cupo

        // Ya vendida, deja de ofrecerse.
        DB::table('ordenes')->insert(['id' => 1, 'estado' => 'pendiente_anticipo']);
        DB::table('orden_items')->insert(['orden_id' => 1, 'cantidad' => 1, 'promocion_id' => 5]);
        $this->assertNull($this->cotizar([['producto_id' => 20, 'cantidad' => 1, 'tienda_origen_id' => 2]])->json('lineas.0.promocion'));
    }

    public function test_el_testigo_anota_lo_que_no_cuadra_con_la_pantalla(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        $items = [['producto_id' => 10, 'cantidad' => 1, 'config_ids' => [100]]];

        $this->cotizar($items, ['pantalla' => ['total' => 1530000, 'precios' => [1530000], 'donde' => 'nueva-orden']])
            ->assertJsonPath('coincide', true);
        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning');

        $this->cotizar($items, ['pantalla' => ['total' => 1800000, 'precios' => [1800000], 'donde' => 'nueva-orden']])
            ->assertJsonPath('coincide', false);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->once()
            ->withArgs(fn ($msg, $ctx) => str_starts_with($msg, '[precio-testigo]')
                && $ctx['diferencias']['total'] === ['pantalla' => 1800000.0, 'motor' => 1530000.0]
                && isset($ctx['diferencias']['lineas'][0]));
    }

    public function test_solo_calcula_y_no_lo_usa_quien_no_vende(): void
    {
        $antes = DB::table('promociones')->count() + DB::table('orden_items')->count();
        $this->cotizar([['producto_id' => 20, 'cantidad' => 1]]);
        $this->assertSame($antes, DB::table('promociones')->count() + DB::table('orden_items')->count());

        $conductor = Usuario::forceCreate(['nombre' => 'Pedro', 'rol' => 'conductor', 'activo' => true]);
        $this->actingAs($conductor)->postJson('/api/precios/cotizar', ['tienda_id' => 1, 'items' => [['producto_id' => 20, 'cantidad' => 1]]])
            ->assertForbidden();
    }
}
