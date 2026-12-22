<?php

namespace Tests\Feature;

use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\Produccion;
use App\Models\TelaReserva;
use App\Models\Usuario;
use App\Services\ConsumoTelas;
use App\Services\Materiales\ConsumoMateriales;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Existencias de materias primas (auditoría ERP, Fase 2; usuario 2026-12-22): entradas, salidas y
 * conteos a mano con costo promedio, y lo automático con Producción según la receta de Costos
 * (apartar al mandar a fabricar, descontar al terminar, soltar al cancelar).
 *
 * El esquema es el de ConsumoTelasTest más las tablas de Costos.
 */
class ExistenciasDeMaterialesTest extends TestCase
{
    private const SOFA   = 9;
    private const TELA   = 'Lafayette · Chenille · Gris';
    private const MEDIDA = 31;   // config_id de "1.60"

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
            $t->id(); $t->string('nombre'); $t->string('categoria')->nullable(); $t->string('foto_url')->nullable();
            $t->decimal('precio_base', 12, 2)->default(0); $t->boolean('es_tapizado')->default(false);
            $t->boolean('activo')->default(true);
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
            // Lo que lleva una pieza para la Reserva, que no cuelga de una orden.
            $t->string('destino')->default('orden'); $t->unsignedBigInteger('producto_id')->nullable();
            $t->unsignedBigInteger('variante_id')->nullable(); $t->unsignedBigInteger('combo_config_id')->nullable();
            $t->string('variante_detalle')->nullable(); $t->unsignedInteger('cantidad')->default(1);
            $t->json('specs')->nullable(); $t->unsignedBigInteger('creado_por')->nullable();
            $t->timestamp('depositado_at')->nullable();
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

        // Lo propio de esta función.
        Schema::create('configuracion', function (Blueprint $t) {
            $t->string('clave')->primary(); $t->text('valor');
        });
        Schema::create('catalogo_telas', function (Blueprint $t) {
            $t->id(); $t->string('marca'); $t->string('tipo'); $t->string('color');
            $t->string('referencia')->nullable(); $t->string('textura')->nullable(); $t->string('foto_url')->nullable();
            $t->boolean('activo')->default(true);
            $t->decimal('metros_disponibles', 8, 2)->default(0); $t->decimal('metros_reservados', 8, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('tipos_variante', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('afecta_precio')->default(true); $t->boolean('activo')->default(true);
        });
        Schema::create('tipo_variante_opciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tipo_variante_id'); $t->string('nombre'); $t->boolean('activo')->default(true);
        });
        Schema::create('producto_variante_configs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tipo_variante_id');
            $t->unsignedBigInteger('opcion_id'); $t->decimal('precio_adicional', 12, 2)->default(0); $t->timestamps();
        });
        Schema::create('producto_consumo_telas', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('config_id')->nullable();
            $t->decimal('metros', 8, 2); $t->timestamps();
        });
        Schema::create('tela_reservas', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_item_id')->nullable(); $t->unsignedBigInteger('produccion_id')->nullable();
            $t->unsignedBigInteger('catalogo_tela_id');
            $t->decimal('metros', 8, 2); $t->string('estado', 20)->default('reservada');
            $t->string('detalle', 200)->nullable(); $t->timestamps();
        });

        // Lo propio de las existencias de materiales.
        Schema::table('usuarios', function (Blueprint $t) {
            $t->boolean('acceso_costos')->default(false); $t->boolean('acceso_compras')->default(false);
        });
        Schema::create('fichas_tecnicas', function (Blueprint $t) {
            $t->id(); $t->string('nombre')->default('Receta'); $t->string('categoria')->default('sofas');
            $t->unsignedBigInteger('producto_id')->nullable(); $t->unsignedBigInteger('variante_config_id')->nullable();
            $t->decimal('costo_materiales', 12, 2)->default(0); $t->decimal('costo_mano_obra', 12, 2)->default(0);
            $t->decimal('costo_total', 12, 2)->default(0); $t->timestamps();
        });
        Schema::create('ficha_tecnica_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('ficha_tecnica_id'); $t->string('descripcion');
            $t->decimal('cantidad', 12, 4)->default(0); $t->string('unidad')->nullable();
            $t->decimal('precio_unitario', 12, 2)->default(0); $t->decimal('subtotal', 12, 2)->default(0);
            $t->boolean('es_mano_obra')->default(false); $t->unsignedBigInteger('material_id')->nullable(); $t->timestamps();
        });
        Schema::create('materiales', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('descripcion')->nullable(); $t->string('unidad')->nullable();
            $t->decimal('precio_unitario', 12, 2)->default(0); $t->string('color')->nullable(); $t->timestamps();
        });
        Schema::create('compras', function (Blueprint $t) {
            $t->id(); $t->string('item'); $t->string('cantidad')->nullable(); $t->text('notas')->nullable();
            $t->unsignedBigInteger('solicitado_por_id')->nullable(); $t->string('estado')->default('pendiente');
            $t->string('comprador_nombre')->nullable(); $t->decimal('precio', 12, 2)->nullable(); $t->date('fecha_compra')->nullable();
            $t->string('factura_foto_url')->nullable(); $t->unsignedBigInteger('registrado_por_id')->nullable();
            $t->unsignedBigInteger('material_id')->nullable(); $t->decimal('cantidad_material', 12, 4)->nullable();
            $t->boolean('precio_material_actualizado')->default(false); $t->timestamps();
        });
        (include base_path('database/migrations/2026_12_22_000001_existencias_de_materiales.php'))->up();
        (include base_path('database/migrations/2026_12_24_000001_orden_de_produccion_y_costo_real.php'))->up();

        $this->completarEsquemaDeEntregas();

        DB::table('tiendas')->insert(['id' => 1, 'nombre' => 'Decasa Norte']);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Cliente', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('productos')->insert([
            ['id' => self::SOFA, 'nombre' => 'SOFA ROMA', 'categoria' => 'sofas', 'precio_base' => 2000000, 'es_tapizado' => true],
            ['id' => 10,        'nombre' => 'MESA CENTRO', 'categoria' => 'mesas', 'precio_base' => 400000, 'es_tapizado' => false],
        ]);
        DB::table('catalogo_telas')->insert([
            'id' => 1, 'marca' => 'Lafayette', 'tipo' => 'Chenille', 'color' => 'Gris',
            'metros_disponibles' => 20, 'metros_reservados' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // El sofá viene en dos medidas; la de 1.60 gasta más tela.
        DB::table('tipos_variante')->insert(['id' => 3, 'nombre' => 'Medidas']);
        DB::table('tipo_variante_opciones')->insert([
            ['id' => 5, 'tipo_variante_id' => 3, 'nombre' => '1.40'],
            ['id' => 6, 'tipo_variante_id' => 3, 'nombre' => '1.60'],
        ]);
        DB::table('producto_variante_configs')->insert([
            ['id' => 30,           'producto_id' => self::SOFA, 'tipo_variante_id' => 3, 'opcion_id' => 5],
            ['id' => self::MEDIDA, 'producto_id' => self::SOFA, 'tipo_variante_id' => 3, 'opcion_id' => 6],
        ]);
        DB::table('configuracion')->insert(['clave' => ConsumoTelas::CLAVE, 'valor' => '0']);
    }

    private function vendedor(): Usuario
    {
        return Usuario::create([
            'nombre' => 'Vendedora', 'email' => 'v@d.com', 'password' => 'x', 'rol' => 'vendedor',
            'tienda_default_id' => 1, 'firma_url' => 'https://ejemplo/firma.png', 'created_at' => now(),
        ]);
    }

    private function jefe(): Usuario
    {
        return Usuario::create([
            'nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x', 'rol' => 'supervisor',
            'gestiona_produccion' => true, 'acceso_produccion' => true, 'created_at' => now(),
        ]);
    }

    private function encender(): void
    {
        ConsumoTelas::definir(true);
    }

    private function consumo(float $metros, ?int $configId = null): void
    {
        DB::table('producto_consumo_telas')->insert([
            'producto_id' => self::SOFA, 'config_id' => $configId, 'metros' => $metros,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Un sofá del catálogo mandado a fabricar con la tela elegida. */
    private function itemAFabricar(int $cantidad = 1, string $tela = self::TELA, array $extra = []): array
    {
        return array_merge([
            'producto_id'           => self::SOFA,
            'cantidad'              => $cantidad,
            'precio_unitario'       => 2000000,
            'es_personalizado'      => true,
            'fabricar_pedido'       => true,
            'specs_personalizacion' => ['tela' => $tela],
        ], $extra);
    }

    private function vender(array $items, array $extra = [])
    {
        return $this->actingAs($this->vendedor())->postJson('/api/ordenes', array_merge([
            'cliente_id'     => 1,
            'tienda_id'      => 1,
            'canal'          => 'fisica',
            'anexo_foto_url' => 'https://ejemplo/anexo.png',
            'declaracion_foto_url' => 'https://ejemplo/declaracion.png',
            'anticipo_monto' => 0,
            'firma_url'      => 'https://ejemplo/firma.png',
            'items'          => $items,
        ], $extra));
    }

    private function tela(): object
    {
        return DB::table('catalogo_telas')->find(1);
    }

    private function varianteGris(): int
    {
        DB::table('producto_variantes')->insert([
            'id' => 40, 'producto_id' => self::SOFA, 'marca' => 'Lafayette', 'marca_tela' => 'Chenille', 'nombre_color' => 'Gris',
        ]);
        return 40;
    }

    private function producir(int $cantidad, array $extra = [])
    {
        return $this->actingAs($this->jefe())->postJson('/api/produccion/producir', array_merge([
            'modo'        => 'catalogo',
            'producto_id' => self::SOFA,
            'cantidad'    => $cantidad,
            'variante_id' => $this->varianteGris(),
        ], $extra));
    }

    // ── Lo propio de los materiales ──────────────────────────────────────────

    private const MADERA = 1;
    private const ESPUMA = 2;
    private const PEGANTE = 3;

    /** Madera y espuma llevan existencias; el pegante no. Receta general del sofá y otra para la 1.60. */
    private function recetas(): void
    {
        DB::table('materiales')->insert([
            ['id' => self::MADERA,  'nombre' => 'MADERA PINO', 'unidad' => 'pulgada', 'precio_unitario' => 1000, 'lleva_existencias' => true,  'existencia' => 100],
            ['id' => self::ESPUMA,  'nombre' => 'ESPUMA 26',   'unidad' => 'lamina',  'precio_unitario' => 50000, 'lleva_existencias' => true, 'existencia' => 10],
            ['id' => self::PEGANTE, 'nombre' => 'PEGANTE',     'unidad' => 'galon',   'precio_unitario' => 30000, 'lleva_existencias' => false, 'existencia' => 0],
        ]);
        DB::table('fichas_tecnicas')->insert([
            ['id' => 1, 'producto_id' => self::SOFA, 'variante_config_id' => null,         'costo_total' => 500000],
            ['id' => 2, 'producto_id' => self::SOFA, 'variante_config_id' => self::MEDIDA, 'costo_total' => 600000],
        ]);
        DB::table('ficha_tecnica_items')->insert([
            ['ficha_tecnica_id' => 1, 'descripcion' => 'Madera', 'cantidad' => 10, 'material_id' => self::MADERA,  'es_mano_obra' => false],
            ['ficha_tecnica_id' => 1, 'descripcion' => 'Espuma', 'cantidad' => 2,  'material_id' => self::ESPUMA,  'es_mano_obra' => false],
            ['ficha_tecnica_id' => 1, 'descripcion' => 'Pegante','cantidad' => 1,  'material_id' => self::PEGANTE, 'es_mano_obra' => false],
            ['ficha_tecnica_id' => 1, 'descripcion' => 'Tapicero','cantidad' => 1, 'material_id' => null,          'es_mano_obra' => true],
            ['ficha_tecnica_id' => 2, 'descripcion' => 'Madera', 'cantidad' => 12, 'material_id' => self::MADERA,  'es_mano_obra' => false],
        ]);
    }

    private function automatico(): void
    {
        ConsumoMateriales::definir(true);
    }

    private function mat(int $id): object
    {
        return DB::table('materiales')->find($id);
    }

    private function costos(): Usuario
    {
        return Usuario::create([
            'nombre' => 'Costos', 'email' => 'c@d.com', 'password' => 'x', 'rol' => 'supervisor',
            'acceso_costos' => true, 'acceso_compras' => true, 'created_at' => now(),
        ]);
    }

    public function test_entradas_con_costo_dan_el_promedio_y_las_salidas_no_lo_mueven(): void
    {
        $this->recetas();
        DB::table('materiales')->where('id', self::MADERA)->update(['existencia' => 0]);
        $u = $this->costos();

        $this->actingAs($u)->postJson('/api/materiales/' . self::MADERA . '/movimientos', ['tipo' => 'entrada', 'cantidad' => 100, 'costo_unitario' => 1000])->assertOk();
        $this->actingAs($u)->postJson('/api/materiales/' . self::MADERA . '/movimientos', ['tipo' => 'entrada', 'cantidad' => 50, 'costo_unitario' => 1300])->assertOk();
        $this->assertEquals(1100, (float) $this->mat(self::MADERA)->costo_promedio);

        // Una salida pide para qué
        $this->actingAs($u)->postJson('/api/materiales/' . self::MADERA . '/movimientos', ['tipo' => 'salida', 'cantidad' => 30])->assertStatus(422);
        $this->actingAs($u)->postJson('/api/materiales/' . self::MADERA . '/movimientos', ['tipo' => 'salida', 'cantidad' => 30, 'motivo' => 'Se dañó'])->assertOk();
        $m = $this->mat(self::MADERA);
        $this->assertEquals(120, (float) $m->existencia);
        $this->assertEquals(1100, (float) $m->costo_promedio);

        // Se contó y había 118: la diferencia queda como movimiento
        $this->actingAs($u)->postJson('/api/materiales/' . self::MADERA . '/movimientos', ['tipo' => 'conteo', 'cantidad' => 118, 'motivo' => 'Conteo de fin de mes'])
            ->assertOk()->assertJsonPath('movimiento.cantidad', -2);
        $this->assertEquals(118, (float) $this->mat(self::MADERA)->existencia);

        $libro = $this->actingAs($u)->getJson('/api/materiales/' . self::MADERA . '/movimientos')->assertOk();
        $this->assertCount(4, $libro->json('movimientos'));
        $this->assertEquals(118, $libro->json('movimientos.0.saldo'));

        // Lo que no lleva existencias no se mueve
        $this->actingAs($u)->postJson('/api/materiales/' . self::PEGANTE . '/movimientos', ['tipo' => 'entrada', 'cantidad' => 1])->assertStatus(422);

        $lista = $this->actingAs($u)->getJson('/api/materiales/existencias')->assertOk();
        $this->assertCount(2, $lista->json('materiales'));
        $this->assertFalse($lista->json('automatico'));
    }

    public function test_quien_no_maneja_costos_no_ve_ni_mueve_existencias(): void
    {
        $this->recetas();
        $this->actingAs($this->vendedor())->getJson('/api/materiales/existencias')->assertForbidden();
        $this->actingAs($this->vendedor())->postJson('/api/materiales/1/movimientos', ['tipo' => 'entrada', 'cantidad' => 1])->assertForbidden();
    }

    public function test_apagado_vender_no_toca_los_materiales(): void
    {
        $this->recetas();
        $this->vender([$this->itemAFabricar(2)])->assertCreated();
        Produccion::first()->update(['estado' => 'listo', 'fecha_real' => now()->toDateString()]);

        $this->assertSame(0, DB::table('material_reservas')->count());
        $this->assertEquals(100, (float) $this->mat(self::MADERA)->existencia);
    }

    public function test_mandar_a_fabricar_aparta_la_receta_y_terminar_la_descuenta(): void
    {
        $this->recetas();
        $this->automatico();

        $this->vender([$this->itemAFabricar(2)])->assertCreated();

        // 2 sofás × receta general: 20 de madera, 4 de espuma; el pegante no lleva existencias
        $this->assertEquals(20, (float) $this->mat(self::MADERA)->apartado);
        $this->assertEquals(4, (float) $this->mat(self::ESPUMA)->apartado);
        $this->assertEquals(100, (float) $this->mat(self::MADERA)->existencia);
        $this->assertSame(0, DB::table('material_reservas')->where('material_id', self::PEGANTE)->count());

        Produccion::first()->update(['estado' => 'listo', 'fecha_real' => now()->toDateString()]);

        $m = $this->mat(self::MADERA);
        $this->assertEquals(80, (float) $m->existencia);
        $this->assertEquals(0, (float) $m->apartado);
        $this->assertEquals(6, (float) $this->mat(self::ESPUMA)->existencia);
        $mov = DB::table('material_movimientos')->where('material_id', self::MADERA)->first();
        $this->assertSame('consumo', $mov->tipo);
        $this->assertEquals(Orden::first()->id, (int) $mov->orden_id);

        // Entregarla después no descuenta otra vez
        Produccion::first()->update(['estado' => 'entregado']);
        $this->assertEquals(80, (float) $this->mat(self::MADERA)->existencia);
    }

    public function test_la_medida_vendida_usa_su_receta(): void
    {
        $this->recetas();
        $this->automatico();

        $this->vender([$this->itemAFabricar(1, self::TELA, ['combo_config_id' => self::MEDIDA])])->assertCreated();

        $this->assertEquals(12, (float) $this->mat(self::MADERA)->apartado);
        $this->assertEquals(0, (float) $this->mat(self::ESPUMA)->apartado);
    }

    public function test_cancelar_la_orden_suelta_los_materiales(): void
    {
        $this->recetas();
        $this->automatico();
        $this->vender([$this->itemAFabricar(2)])->assertCreated();

        $this->actingAs($this->jefe())
            ->patchJson('/api/ordenes/' . Orden::first()->id . '/estado', ['estado' => 'cancelado'])
            ->assertOk();

        $this->assertEquals(0, (float) $this->mat(self::MADERA)->apartado);
        $this->assertEquals(100, (float) $this->mat(self::MADERA)->existencia);
        $this->assertSame(['liberada'], DB::table('material_reservas')->distinct()->pluck('estado')->all());
    }

    public function test_apagar_lo_automatico_suelta_lo_apartado_y_solo_lo_hace_un_supervisor(): void
    {
        $this->recetas();
        $this->automatico();
        $this->vender([$this->itemAFabricar(1)])->assertCreated();
        $this->assertEquals(10, (float) $this->mat(self::MADERA)->apartado);

        $this->actingAs($this->costos())->putJson('/api/materiales/consumo-automatico', ['activo' => false])
            ->assertOk()->assertJsonPath('soltadas', 2);
        $this->assertEquals(0, (float) $this->mat(self::MADERA)->apartado);

        Produccion::first()->update(['estado' => 'listo', 'fecha_real' => now()->toDateString()]);
        $this->assertEquals(100, (float) $this->mat(self::MADERA)->existencia);
    }

    public function test_producir_para_la_reserva_aparta_y_al_terminar_descuenta(): void
    {
        $this->recetas();
        $this->automatico();

        $this->producir(2)->assertCreated();
        $this->assertEquals(20, (float) $this->mat(self::MADERA)->apartado);
        $this->assertStringContainsString('(Reserva)', DB::table('material_reservas')->value('detalle'));

        Produccion::first()->update(['estado' => 'listo', 'fecha_real' => now()->toDateString()]);
        $this->assertEquals(80, (float) $this->mat(self::MADERA)->existencia);
        $this->assertEquals(0, (float) $this->mat(self::MADERA)->apartado);
    }

    public function test_no_se_deja_de_llevar_existencias_con_material_apartado(): void
    {
        $this->recetas();
        $this->automatico();
        $this->vender([$this->itemAFabricar(1)])->assertCreated();

        $this->actingAs($this->costos())->patchJson('/api/materiales/' . self::MADERA . '/existencias', ['lleva_existencias' => false])
            ->assertStatus(422);
        $this->actingAs($this->costos())->patchJson('/api/materiales/' . self::PEGANTE . '/existencias', ['lleva_existencias' => true, 'stock_minimo' => 2])
            ->assertOk()->assertJsonPath('bajo_minimo', true);
    }

    public function test_una_compra_enlazada_entra_con_su_costo(): void
    {
        $this->recetas();
        $u = $this->costos();
        $compra = DB::table('compras')->insertGetId(['item' => 'Madera pino', 'estado' => 'pendiente', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($u)->patchJson("/api/compras/{$compra}/comprar", [
            'comprador_nombre' => 'Don Jorge', 'precio' => 60000, 'fecha_compra' => now()->toDateString(),
            'factura_foto_url' => 'https://ejemplo/factura.png', 'material_id' => self::MADERA, 'cantidad_material' => 50,
        ])->assertOk();

        $m = $this->mat(self::MADERA);
        $this->assertEquals(150, (float) $m->existencia);
        $this->assertEquals(1200, (float) $m->costo_promedio);
        $this->assertEquals($compra, (int) DB::table('material_movimientos')->value('compra_id'));
        // El precio de las recetas no se cambió (no se pidió actualizar_precio)
        $this->assertEquals(1000, (float) $m->precio_unitario);
    }

    // ── Orden de producción, consumo real y costo real (Fase 2 paso 3, 2026-12-22) ──────────

    private function taller(): Usuario
    {
        return Usuario::create([
            'nombre' => 'Tapicero', 'email' => 't@d.com', 'password' => 'x', 'rol' => 'operario',
            'acceso_produccion' => true, 'created_at' => now(),
        ]);
    }

    /** Dos sofás vendidos, con la mano de obra en la receta general (100.000 por sofá). */
    private function dosSofas(): Produccion
    {
        $this->recetas();
        DB::table('fichas_tecnicas')->where('id', 1)->update(['costo_mano_obra' => 100000]);
        $this->automatico();
        $this->vender([$this->itemAFabricar(2)])->assertCreated();

        return Produccion::first();
    }

    private function gastado(array $lineas, ?Usuario $u = null)
    {
        return $this->actingAs($u ?? $this->taller())->postJson('/api/produccion/' . Produccion::first()->id . '/consumo', ['lineas' => $lineas]);
    }

    public function test_la_orden_de_produccion_trae_la_receta_y_la_plata_solo_a_costos(): void
    {
        $p = $this->dosSofas();

        $r = $this->actingAs($this->taller())->getJson("/api/produccion/{$p->id}/orden-produccion")->assertOk()
            ->assertJsonPath('referencia', 'OP-' . $p->id)
            ->assertJsonPath('puede_confirmar', false);
        $plan = collect($r->json('planeado'))->keyBy('descripcion');
        $this->assertEquals(20, $plan['MADERA PINO']['cantidad']);
        $this->assertEquals(4, $plan['ESPUMA 26']['cantidad']);
        $this->assertEquals(2, $plan['PEGANTE']['cantidad']);
        $this->assertArrayNotHasKey('costos', $r->json());
        $this->assertArrayNotHasKey('precio_receta', $r->json('planeado.0'));

        $this->actingAs($this->costos())->getJson("/api/produccion/{$p->id}/orden-produccion")->assertOk()
            ->assertJsonPath('costos.estimado', 1000000);
    }

    public function test_antes_de_terminar_no_se_dice_lo_gastado_y_el_vendedor_no_puede(): void
    {
        $this->dosSofas();
        $this->gastado([['material_id' => self::MADERA, 'cantidad' => 20]])->assertStatus(422);
        Produccion::first()->update(['estado' => 'pendiente_despachador']);
        $this->gastado([['material_id' => self::MADERA, 'cantidad' => 20]], $this->vendedor())->assertForbidden();
    }

    public function test_lo_gastado_antes_de_salir_cambia_lo_apartado_y_eso_es_lo_que_se_descuenta(): void
    {
        $this->dosSofas();
        Produccion::first()->update(['estado' => 'pendiente_despachador']);

        // Se gastaron 4 tablas más; la espuma igual; el pegante igual
        $this->gastado([
            ['material_id' => self::MADERA, 'cantidad' => 24],
            ['material_id' => self::ESPUMA, 'cantidad' => 4],
            ['material_id' => self::PEGANTE, 'cantidad' => 2],
        ])->assertOk()->assertJsonPath('consumo_confirmado', true);

        $this->assertEquals(24, (float) $this->mat(self::MADERA)->apartado);
        $this->assertEquals(100, (float) $this->mat(self::MADERA)->existencia);

        // Editar la orden no lo devuelve a la receta
        ConsumoMateriales::sincronizarOrden(Orden::first());
        $this->assertEquals(24, (float) $this->mat(self::MADERA)->apartado);

        Produccion::first()->update(['estado' => 'listo', 'fecha_real' => now()->toDateString()]);
        $this->assertEquals(76, (float) $this->mat(self::MADERA)->existencia);
        $this->assertEquals(0, (float) $this->mat(self::MADERA)->apartado);

        // Costo real: 24 × 1.000 + 4 × 50.000 + 2 × 30.000 de materiales + 200.000 de mano de obra
        $p = Produccion::first();
        $this->assertEquals(284000, (float) $p->costo_materiales_real);
        $this->assertEquals(200000, (float) $p->costo_mano_obra);
        $this->assertEquals(484000, (float) $p->costo_real);
        $this->assertEquals(1000000, (float) $p->costo_estimado);
        $this->assertSame(0, DB::table('notificaciones')->where('tipo', 'costo_real_alto')->count());
    }

    public function test_despues_de_descontar_se_mueve_la_diferencia_y_avisa_si_sale_caro(): void
    {
        $this->dosSofas();
        // El estimado es el costo congelado el día de la venta: 100.000 por sofá (200.000 los dos)
        DB::table('orden_items')->update(['costo_unitario' => 100000]);
        $jefa = $this->jefe();
        Produccion::first()->update(['estado' => 'listo', 'fecha_real' => now()->toDateString()]);
        $this->assertEquals(80, (float) $this->mat(self::MADERA)->existencia);
        $this->assertEquals(6, (float) $this->mat(self::ESPUMA)->existencia);

        // Sobraron 2 de madera y se gastaron 2 espumas más; el pegante no vino en la lista (0)
        $this->gastado([
            ['material_id' => self::MADERA, 'cantidad' => 18],
            ['material_id' => self::ESPUMA, 'cantidad' => 6],
        ])->assertOk();

        $this->assertEquals(82, (float) $this->mat(self::MADERA)->existencia);
        $this->assertEquals(4, (float) $this->mat(self::ESPUMA)->existencia);
        $this->assertSame('devolucion', DB::table('material_movimientos')->where('material_id', self::MADERA)->orderByDesc('id')->value('tipo'));
        $this->assertEquals(0, (float) DB::table('produccion_consumos')->where('material_id', self::PEGANTE)->value('cantidad'));

        // 18.000 + 300.000 + 200.000 de mano de obra = 518.000 contra 200.000: aviso a la supervisora
        $this->assertEquals(518000, (float) Produccion::first()->costo_real);
        $this->assertSame(1, DB::table('notificaciones')->where('tipo', 'costo_real_alto')->where('usuario_id', $jefa->id)->count());

        // Corregir otra vez: se mueve solo la diferencia y no se vuelve a avisar
        $this->gastado([
            ['material_id' => self::MADERA, 'cantidad' => 20],
            ['material_id' => self::ESPUMA, 'cantidad' => 6],
        ])->assertOk();
        $this->assertEquals(80, (float) $this->mat(self::MADERA)->existencia);
        $this->assertSame(1, DB::table('notificaciones')->where('tipo', 'costo_real_alto')->where('usuario_id', $jefa->id)->count());
    }

    public function test_apagado_lo_gastado_solo_queda_para_el_costo(): void
    {
        $this->recetas();
        $this->vender([$this->itemAFabricar(1)])->assertCreated();
        Produccion::first()->update(['estado' => 'listo', 'fecha_real' => now()->toDateString()]);

        $this->gastado([['material_id' => self::MADERA, 'cantidad' => 15]])->assertOk();
        $this->assertEquals(100, (float) $this->mat(self::MADERA)->existencia);
        $this->assertSame(0, DB::table('material_movimientos')->count());
        $this->assertEquals(15000, (float) Produccion::first()->costo_materiales_real);
    }

    public function test_el_informe_compara_lo_real_con_lo_estimado_y_solo_lo_ve_costos(): void
    {
        $this->dosSofas();
        Produccion::first()->update(['estado' => 'pendiente_despachador']);
        $this->gastado([['material_id' => self::MADERA, 'cantidad' => 20], ['material_id' => self::ESPUMA, 'cantidad' => 4]])->assertOk();

        $r = $this->actingAs($this->costos())->getJson('/api/costos/costo-real')->assertOk()
            ->assertJsonPath('total.piezas', 1)
            ->assertJsonPath('ordenes.0.referencia', 'OP-' . Produccion::first()->id)
            ->assertJsonPath('por_producto.0.producto', 'SOFA ROMA');
        // 20.000 + 200.000 + 200.000 = 420.000 contra 1.000.000: −58 %
        $this->assertEquals(-58, $r->json('total.variacion_pct'));

        $this->actingAs($this->taller())->getJson('/api/costos/costo-real')->assertForbidden();
    }
}
