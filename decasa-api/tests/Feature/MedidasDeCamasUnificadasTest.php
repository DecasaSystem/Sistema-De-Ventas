<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * La migración que junta las medidas de camas y colchones en una sola variante
 * (usuario, 2026-12-30): cada producto conserva sus medidas, su precio y su stock.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class MedidasDeCamasUnificadasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('productos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('categoria')->nullable(); $t->decimal('precio_base', 12, 2)->default(0);
            $t->boolean('tiene_tallas')->default(false); $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('tipos_variante', function (Blueprint $t) {
            $t->id(); $t->string('nombre', 100)->unique(); $t->boolean('afecta_precio')->default(false);
            $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('tipo_variante_opciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tipo_variante_id'); $t->string('nombre', 100);
            $t->boolean('activo')->default(true); $t->timestamps();
            $t->unique(['tipo_variante_id', 'nombre']);
        });
        Schema::create('producto_variante_configs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tipo_variante_id');
            $t->unsignedBigInteger('opcion_id'); $t->decimal('precio_adicional', 12, 2)->default(0);
            $t->unsignedInteger('piezas_por_juego')->nullable(); $t->timestamps();
            $t->unique(['producto_id', 'tipo_variante_id', 'opcion_id']);
        });
        Schema::create('inventario', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
        });
        Schema::create('inventario_variante_configs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('config_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0); $t->timestamps();
            $t->unique(['config_id', 'tienda_id']);
        });
        Schema::create('producto_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->string('marca')->nullable(); $t->string('marca_tela')->nullable();
            $t->string('nombre_color')->nullable(); $t->string('medida')->nullable(); $t->decimal('precio_variante', 12, 2)->nullable();
            $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('inventario_variantes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('variante_id'); $t->unsignedBigInteger('tienda_id');
            $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0); $t->integer('stock_minimo')->default(0);
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('variante_id')->nullable();
            $t->unsignedBigInteger('combo_config_id')->nullable(); $t->string('variante_detalle')->nullable();
        });
        Schema::create('traslados', function (Blueprint $t) { $t->id(); $t->string('estado'); });
        Schema::create('traslado_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('traslado_id'); $t->unsignedBigInteger('variante_id')->nullable();
        });
    }

    private function producto(string $nombre, string $categoria): int
    {
        return DB::table('productos')->insertGetId(['nombre' => $nombre, 'categoria' => $categoria, 'precio_base' => 2880000]);
    }

    /** Un tipo propio del producto con sus opciones y precios. Devuelve [opción => config_id]. */
    private function conTipo(int $producto, string $tipo, array $precios): array
    {
        $tipoId = DB::table('tipos_variante')->insertGetId(['nombre' => $tipo, 'afecta_precio' => true]);
        $r = [];
        foreach ($precios as $op => $precio) {
            $opId = DB::table('tipo_variante_opciones')->insertGetId(['tipo_variante_id' => $tipoId, 'nombre' => (string) $op]);
            $r[$op] = DB::table('producto_variante_configs')->insertGetId([
                'producto_id' => $producto, 'tipo_variante_id' => $tipoId, 'opcion_id' => $opId, 'precio_adicional' => $precio]);
        }
        return $r;
    }

    private function correr(): void
    {
        (require database_path('migrations/2026_12_31_000006_medidas_de_camas_y_colchones_unificadas.php'))->up();
    }

    /** [medida => precio] del producto, solo del tipo dado. */
    private function medidas(int $producto, string $tipo): array
    {
        return DB::table('producto_variante_configs as c')
            ->join('tipos_variante as t', 't.id', '=', 'c.tipo_variante_id')
            ->join('tipo_variante_opciones as o', 'o.id', '=', 'c.opcion_id')
            ->where('c.producto_id', $producto)->where('t.nombre', $tipo)->where('t.activo', true)->where('o.activo', true)
            ->orderBy('o.nombre')->pluck('c.precio_adicional', 'o.nombre')->map(fn ($p) => (int) $p)->all();
    }

    public function test_cada_cama_pasa_a_la_misma_variante_con_su_precio_y_su_stock(): void
    {
        $miami  = $this->producto('CAMA MIAMI', 'camas');
        $macana = $this->producto('CAMA MACANA', 'camas');
        $bethel = $this->producto('CAMA BETHEL', 'camas');
        $sinMedida = $this->producto('CAMA OSLO', 'camas');
        $m = $this->conTipo($miami, 'Cama Miami medidas', ['1.60' => 2980000, '1,00' => 2480000]);
        $this->conTipo($macana, 'Cama macana medidas', ['160' => 3980000]);
        $this->conTipo($bethel, 'Cama bethel medidas', ['160 x 190' => 3780000, '1.40x1.90' => 3480000, 'baul 1.40' => 4280000]);
        DB::table('inventario_variante_configs')->insert(['config_id' => $m['1.60'], 'tienda_id' => 5, 'cantidad_disponible' => 1]);

        // "Medidas camas" ya estaba creado, sin usar y con una medida que no va.
        $tipo = DB::table('tipos_variante')->insertGetId(['nombre' => 'Medidas camas', 'afecta_precio' => true]);
        foreach (['1.00', '1.40', '1.80', '2.00'] as $n) DB::table('tipo_variante_opciones')->insert(['tipo_variante_id' => $tipo, 'nombre' => $n]);

        $this->correr();

        $this->assertSame(['1.00 x 1.90' => 2480000, '1.60 x 1.90' => 2980000], $this->medidas($miami, 'Medidas camas'));
        $this->assertSame(['1.60 x 1.90' => 3980000], $this->medidas($macana, 'Medidas camas'));
        $this->assertSame(['1.40 x 1.90' => 3480000, '1.40 x 1.90 con baúl' => 4280000, '1.60 x 1.90' => 3780000],
            $this->medidas($bethel, 'Medidas camas'));
        $this->assertSame([], $this->medidas($sinMedida, 'Medidas camas'));

        // La misma fila: el stock y las órdenes que la nombran siguen con ella.
        $this->assertSame(1, (int) DB::table('inventario_variante_configs')->where('config_id', $m['1.60'])->value('cantidad_disponible'));

        // En la lista están las cinco para agregarlas desde Gestionar; la 1.80 ya no.
        $this->assertSame(['1.00 x 1.90', '1.20 x 1.90', '1.40 x 1.90', '1.40 x 1.90 con baúl', '1.60 x 1.90', '2.00 x 2.00'],
            DB::table('tipo_variante_opciones')->where('tipo_variante_id', $tipo)->where('activo', true)->orderBy('nombre')->pluck('nombre')->all());
        $this->assertSame(['Medidas camas'], DB::table('tipos_variante')->where('activo', true)->pluck('nombre')->all());
    }

    public function test_el_colchon_con_talla_pasa_con_precio_stock_y_ordenes(): void
    {
        $sophia = $this->producto('COLCHON SOPHIA', 'colchones');
        DB::table('productos')->where('id', $sophia)->update(['tiene_tallas' => true]);
        $corta = DB::table('producto_variantes')->insertGetId(['producto_id' => $sophia, 'medida' => '1.00 x 1.80', 'precio_variante' => 760000]);
        $doble = DB::table('producto_variantes')->insertGetId(['producto_id' => $sophia, 'medida' => '1.40 x 1.90', 'precio_variante' => 960000]);
        DB::table('inventario')->insert([['producto_id' => $sophia, 'tienda_id' => 1, 'cantidad_disponible' => 3], ['producto_id' => $sophia, 'tienda_id' => 2, 'cantidad_disponible' => 3]]);
        DB::table('inventario_variantes')->insert([
            ['variante_id' => $corta, 'tienda_id' => 2, 'cantidad_disponible' => 1, 'cantidad_reservada' => 1],
            ['variante_id' => $doble, 'tienda_id' => 1, 'cantidad_disponible' => 2, 'cantidad_reservada' => 0]]);
        DB::table('orden_items')->insert([
            ['orden_id' => 1, 'variante_id' => $corta, 'variante_detalle' => '1.00 x 1.80'],
            ['orden_id' => 2, 'variante_id' => $doble, 'variante_detalle' => null]]);

        $this->correr();

        $this->assertSame(['1.00 x 1.80' => 760000, '1.40 x 1.90' => 960000], $this->medidas($sophia, 'Medidas colchones'));
        $config = DB::table('producto_variante_configs')->orderBy('id')->pluck('id');
        $stock  = fn ($c, $t) => (int) DB::table('inventario_variante_configs')->where('config_id', $c)->where('tienda_id', $t)->value('cantidad_disponible');
        $this->assertSame([0, 1, 2, 0], [$stock($config[0], 1), $stock($config[0], 2), $stock($config[1], 1), $stock($config[1], 2)]);
        // No queda contado dos veces.
        $this->assertSame(0, (int) DB::table('inventario_variantes')->sum(DB::raw('cantidad_disponible + cantidad_reservada')));
        $this->assertSame(0, DB::table('producto_variantes')->where('activo', true)->count());
        $this->assertSame(0, (int) DB::table('productos')->where('id', $sophia)->value('tiene_tallas'));

        $items = DB::table('orden_items')->orderBy('id')->get();
        $this->assertSame([$config[0], $config[1]], $items->pluck('combo_config_id')->map(fn ($x) => (int) $x)->all());
        $this->assertSame([null, null], $items->pluck('variante_id')->all());
        $this->assertSame(['1.00 x 1.80', '1.40 x 1.90'], $items->pluck('variante_detalle')->all());
    }

    public function test_lo_que_no_se_entiende_se_deja_como_estaba(): void
    {
        $rara  = $this->producto('CAMA RARA', 'camas');
        $this->conTipo($rara, 'Cama rara', ['1.40' => 100, 'Con luces' => 200]);
        $sofa = $this->producto('SOFA CAMA ROMA', 'sofa_camas');
        $this->conTipo($sofa, 'Roma medidas', ['1.60' => 300]);
        // Con telas de verdad y su medida aparte: las telas no se tocan.
        $sienna = $this->producto('CAMA SIENNA', 'camas');
        $this->conTipo($sienna, 'Cama Sienna medidas', ['140' => 4280000]);
        $tela = DB::table('producto_variantes')->insertGetId(['producto_id' => $sienna, 'marca_tela' => 'Natura', 'nombre_color' => 'Beige']);
        // Un colchón con un traslado sin recibir.
        $atenas = $this->producto('COLCHON ATENAS', 'colchones');
        $talla = DB::table('producto_variantes')->insertGetId(['producto_id' => $atenas, 'medida' => '1.60 x 1.90', 'precio_variante' => 2420000]);
        DB::table('traslado_items')->insert(['traslado_id' => DB::table('traslados')->insertGetId(['estado' => 'pendiente']), 'variante_id' => $talla]);

        $this->correr();

        $this->assertSame(['1.40' => 100, 'Con luces' => 200], $this->medidas($rara, 'Cama rara'));
        $this->assertSame([], $this->medidas($rara, 'Medidas camas'));
        $this->assertSame(['1.60' => 300], $this->medidas($sofa, 'Roma medidas'));
        $this->assertSame(['1.40 x 1.90' => 4280000], $this->medidas($sienna, 'Medidas camas'));
        $this->assertSame(1, (int) DB::table('producto_variantes')->where('id', $tela)->value('activo'));
        $this->assertSame(1, (int) DB::table('producto_variantes')->where('id', $talla)->value('activo'));
        $this->assertSame([], $this->medidas($atenas, 'Medidas colchones'));
    }

    public function test_correrla_dos_veces_no_cambia_nada(): void
    {
        $miami = $this->producto('CAMA MIAMI', 'camas');
        $this->conTipo($miami, 'Cama Miami medidas', ['1.60' => 2980000]);

        $this->correr();
        $antes = [DB::table('producto_variante_configs')->get()->toJson(), DB::table('tipo_variante_opciones')->count()];
        $this->correr();

        $this->assertSame($antes, [DB::table('producto_variante_configs')->get()->toJson(), DB::table('tipo_variante_opciones')->count()]);
    }
}
