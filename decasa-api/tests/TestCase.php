<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    /**
     * Lo que el módulo de comisiones guarda en memoria para no preguntarlo
     * varias veces por petición: los equipos, los reemplazos y qué tiendas
     * reparten.
     *
     * Son estáticos y el proceso de las pruebas es uno solo, así que sin esto
     * una prueba se queda con la foto de la anterior. Va aquí y no en cada
     * `setUp()` porque es la clase de fallo que aparece cuando a alguien se le
     * olvida, y entonces falla una prueba que no tiene nada que ver.
     *
     * Quien cambie el escenario a mitad de prueba sí tiene que volver a
     * limpiarlo a mano.
     */
    protected function setUp(): void
    {
        parent::setUp();

        \App\Support\CachesDePeticion::olvidarTodo();

        // Las zonas de numeración de Decasa para las pruebas que montan
        // `tiendas` a mano sin `grupo_secuencia` (Fase 5: en la aplicación ya
        // no hay nombres de tiendas; ver ZonasDeNumeracion). Es la lista que
        // estaba en OrdenController y la que usó la migración para llenar la
        // columna.
        config([
            'numeracion.zonas_por_nombre' => [
                'pereira' => ['Decasa Unicentro Pereira', 'Decasa Circunvalar'],
                'armenia' => ['Decasa Norte', 'Decasa Vía El Edén', 'Decasa Vía Jardines', 'Bodega Fábrica', 'Tienda Virtual', 'Independientes'],
            ],
            'numeracion.zona_por_defecto' => 'armenia',
        ]);
    }

    /**
     * Verificación del kardex con todas las pruebas (opcional).
     *
     * Con `KARDEX_VERIFICAR=<archivo>` cada prueba arranca el libro justo antes
     * de su primera petición (con el saldo de ese momento: lo que la prueba
     * sembró a mano no cuenta) y al terminar revisa que la suma del libro dé el
     * saldo de cada fila. Lo que no cuadra se escribe en el archivo, una línea
     * por prueba: así una sola corrida de la suite dice qué camino del stock no
     * quedó anotado. Sin la variable no hace nada.
     */
    private bool $kardexArrancado = false;

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        // Las pruebas del kardex traen su propio libro: no se les toca.
        if (getenv('KARDEX_VERIFICAR') && ! $this->kardexArrancado && ! \Illuminate\Support\Facades\Schema::hasTable('kardex')) {
            $this->kardexArrancado = true;
            \Illuminate\Support\Facades\Schema::dropIfExists('kardex');
            (require base_path('database/migrations/2026_12_21_000005_crear_kardex.php'))->up();
            \App\Support\RegistroKardex::olvidar();
            \App\Support\Esquema::olvidar();
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    protected function tearDown(): void
    {
        // Los PDF y algunos correos ponen set_time_limit(120). La suite completa
        // corre en un solo proceso: ese reloj seguía corriendo y mataba la
        // prueba que estuviera andando dos minutos después ("Maximum execution
        // time of 120 seconds exceeded"). Cada prueba lo deja sin límite.
        set_time_limit(0);

        if ($this->kardexArrancado && ($archivo = getenv('KARDEX_VERIFICAR'))) {
            try {
                $descuadres = (new \App\Console\Commands\ConciliarKardex)->descuadres();
                if ($descuadres) {
                    file_put_contents($archivo, json_encode([
                        'prueba' => static::class . '::' . $this->name(),
                        'descuadres' => $descuadres,
                    ], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
                }
            } catch (\Throwable $e) {
                file_put_contents($archivo, json_encode(['prueba' => static::class . '::' . $this->name(), 'error' => $e->getMessage()]) . "\n", FILE_APPEND);
            }
        }

        parent::tearDown();
    }

    /**
     * Le completa al esquema armado a mano lo que trajo "entregas por producto".
     *
     * Las pruebas montan sus tablas a mano y la mayoría lo hizo antes de que
     * existieran `entrega_lineas`, `cantidad_entregada`, `llevar_ahora` y las
     * listas de fotos de comprobante. Como crear una orden o pagarla ya
     * escribe esas columnas, sin ellas cualquier prueba vieja revienta. Esto
     * las agrega si faltan y no toca nada que ya esté.
     *
     * Se llama desde el `setUp()` de la prueba, después de crear sus tablas.
     */
    /**
     * La base como la tiene Decasa: sus textos (anexos, declaración, mensajes), sus
     * reglas del cotizador y sus listas de fabricación, que desde la Fase 5 viven en
     * la base y no en el código (migración 2026_12_28_000001). Para las pruebas que
     * revisan lo que dice el texto de Decasa (la espuma a 6 meses, Armenia…).
     */
    protected function conLosTextosDeDecasa(): void
    {
        if (! Schema::hasTable('plantillas_documento')) {
            (require base_path('database/migrations/2026_10_22_000001_crear_plantillas_documento.php'))->up();
        }
        if (! Schema::hasTable('configuracion')) {
            Schema::create('configuracion', function ($t) {
                $t->string('clave', 100)->primary(); $t->text('valor'); $t->timestamp('updated_at')->nullable();
            });
        }
        if (! Schema::hasTable('empresas')) {
            Schema::create('empresas', function ($t) {
                $t->id(); $t->string('nombre', 80); $t->string('nombre_completo', 160)->nullable();
                $t->string('slug', 60)->unique(); $t->text('descripcion')->nullable(); $t->string('logo')->nullable();
                $t->boolean('activa')->default(true); $t->timestamps();
            });
        }
        if (! DB::table('empresas')->where('slug', 'decasa')->exists()) {
            DB::table('empresas')->insert([
                'nombre' => 'Decasa', 'nombre_completo' => 'Decasa Muebles y Decoración', 'slug' => 'decasa', 'activa' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        (require base_path('database/migrations/2026_12_28_000001_textos_de_decasa_en_la_base.php'))->up();
        \App\Support\CachesDePeticion::olvidarTodo();
    }

    protected function completarEsquemaDeEntregas(): void
    {
        $agregar = function (string $tabla, string $columna, callable $def) {
            if (\Illuminate\Support\Facades\Schema::hasTable($tabla)
                && ! \Illuminate\Support\Facades\Schema::hasColumn($tabla, $columna)) {
                \Illuminate\Support\Facades\Schema::table($tabla, fn ($t) => $def($t));
            }
        };

        $agregar('ordenes',        'factura_fotos',      fn ($t) => $t->json('factura_fotos')->nullable());
        $agregar('orden_items',    'cantidad_entregada', fn ($t) => $t->unsignedInteger('cantidad_entregada')->default(0));
        $agregar('orden_items',    'llevar_ahora',       fn ($t) => $t->boolean('llevar_ahora')->default(false));
        $agregar('orden_items',    'tela_por_definir',   fn ($t) => $t->boolean('tela_por_definir')->default(false));
        $agregar('orden_items',    'devuelto_en',        fn ($t) => $t->date('devuelto_en')->nullable());
        $agregar('orden_items',    'motivo_devolucion',  fn ($t) => $t->text('motivo_devolucion')->nullable());
        $agregar('orden_items',    'cantidad_cancelada', fn ($t) => $t->unsignedInteger('cantidad_cancelada')->default(0));
        $agregar('ordenes',        'descuento_total',    fn ($t) => $t->decimal('descuento_total', 15, 2)->default(0));
        $agregar('ordenes',        'descuento_condicionado', fn ($t) => $t->decimal('descuento_condicionado', 15, 2)->default(0));
        $agregar('ordenes',        'costo_envio',        fn ($t) => $t->decimal('costo_envio', 15, 2)->default(0));
        $agregar('ordenes',        'descuento_condicionado_pct', fn ($t) => $t->decimal('descuento_condicionado_pct', 5, 2)->nullable());
        $agregar('ordenes',        'tienda_abonada_id',  fn ($t) => $t->unsignedBigInteger('tienda_abonada_id')->nullable());
        $agregar('ordenes',        'covendedor_id',      fn ($t) => $t->unsignedBigInteger('covendedor_id')->nullable());
        $agregar('orden_items',    'producto_unico',     fn ($t) => $t->boolean('producto_unico')->default(false));
        $agregar('pagos',          'comprobante_url',    fn ($t) => $t->string('comprobante_url')->nullable());
        $agregar('pagos',          'comprobante_fotos',  fn ($t) => $t->json('comprobante_fotos')->nullable());
        $agregar('pagos',          'despacho_item_id',   fn ($t) => $t->unsignedBigInteger('despacho_item_id')->nullable());
        // La clave por formulario (2026_12_31_000001).
        $agregar('pagos',          'clave_envio',        fn ($t) => $t->string('clave_envio', 64)->nullable()->unique());
        $agregar('despacho_items', 'fotos_pago',         fn ($t) => $t->json('fotos_pago')->nullable());
        $agregar('devoluciones',   'preferencia_cliente', fn ($t) => $t->string('preferencia_cliente')->nullable());
        $agregar('despacho_items', 'firma_omitida_motivo', fn ($t) => $t->string('firma_omitida_motivo')->nullable());
        $agregar('despacho_items', 'fotos_producto',     fn ($t) => $t->json('fotos_producto')->nullable());
        // Flete de cada viaje extra (2026_12_10_000003).
        $agregar('despacho_items', 'flete',              fn ($t) => $t->decimal('flete', 15, 2)->default(0));
        $agregar('despacho_items', 'flete_cobrado',      fn ($t) => $t->decimal('flete_cobrado', 15, 2)->default(0));
        // La nota de Despacho por parada (2026_12_26_000001).
        $agregar('despacho_items', 'nota',               fn ($t) => $t->string('nota', 500)->nullable());
        $agregar('orden_items',    'retapizar',          fn ($t) => $t->boolean('retapizar')->default(false));
        // Declaración de diseños especiales (2026_10_25_000001).
        $agregar('orden_items',    'ficha_especial',     fn ($t) => $t->json('ficha_especial')->nullable());
        $agregar('ordenes',        'declaracion_foto_url', fn ($t) => $t->string('declaracion_foto_url', 500)->nullable());
        $agregar('ordenes',        'anticipo_borrador',  fn ($t) => $t->json('anticipo_borrador')->nullable());
        // "Lo recoge en la tienda" (2026_11_28_000001).
        $agregar('ordenes',        'recoge_en_tienda',   fn ($t) => $t->boolean('recoge_en_tienda')->default(false));
        // Separado: pagada sin fecha de entrega todavía (2026_12_11_000001).
        $agregar('ordenes',        'es_separado',        fn ($t) => $t->boolean('es_separado')->default(false));
        // El descuento propio de cada producto (2026_12_04_000001).
        $agregar('orden_items',    'descuento_unitario', fn ($t) => $t->decimal('descuento_unitario', 12, 2)->default(0));
        $agregar('orden_items',    'descuento_pct',      fn ($t) => $t->decimal('descuento_pct', 5, 2)->nullable());
        // El costo de fabricación congelado el día de la venta (2026_12_05_000001).
        $agregar('orden_items',    'costo_unitario',            fn ($t) => $t->decimal('costo_unitario', 12, 2)->nullable());
        $agregar('orden_items',    'costo_materiales_unitario', fn ($t) => $t->decimal('costo_materiales_unitario', 12, 2)->nullable());
        $agregar('orden_items',    'costo_ficha_id',            fn ($t) => $t->unsignedBigInteger('costo_ficha_id')->nullable());
        $agregar('orden_items',    'costo_congelado_at',        fn ($t) => $t->timestamp('costo_congelado_at')->nullable());

        // Vender con "se lo lleva ahora" abre una entrega de mostrador, así
        // que hasta una prueba que solo crea órdenes necesita dónde escribirla.
        if (! \Illuminate\Support\Facades\Schema::hasTable('despachos')) {
            \Illuminate\Support\Facades\Schema::create('despachos', function ($t) {
                $t->id(); $t->unsignedBigInteger('camion_id')->nullable(); $t->unsignedBigInteger('conductor_id')->nullable();
                $t->unsignedBigInteger('entregado_por_id')->nullable(); $t->unsignedBigInteger('supervisor_id')->nullable();
                $t->date('fecha_despacho')->nullable(); $t->string('estado')->default('en_ruta');
                $t->string('tipo')->default('ruta'); $t->text('notas')->nullable();
                $t->string('nombre_ruta')->nullable(); $t->text('instrucciones')->nullable(); $t->timestamps();
            });
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('despacho_items')) {
            \Illuminate\Support\Facades\Schema::create('despacho_items', function ($t) {
                $t->id(); $t->unsignedBigInteger('despacho_id'); $t->unsignedBigInteger('orden_id');
                $t->unsignedInteger('posicion')->default(1); $t->string('estado')->default('pendiente');
                $t->string('foto_producto')->nullable(); $t->json('fotos_producto')->nullable(); $t->string('foto_pago')->nullable(); $t->json('fotos_pago')->nullable();
                $t->string('firma_recibido_url')->nullable(); $t->string('recibido_por_nombre')->nullable();
                $t->string('recibido_por_cedula')->nullable(); $t->boolean('conforme')->nullable();
                $t->string('observaciones_entrega')->nullable(); $t->string('foto_novedad_url')->nullable();
                $t->string('firma_omitida_motivo')->nullable(); $t->timestamp('entregado_at')->nullable();
                $t->decimal('flete', 15, 2)->default(0); $t->decimal('flete_cobrado', 15, 2)->default(0);
                $t->string('nota', 500)->nullable();
            });
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('inventario_movimientos')) {
            \Illuminate\Support\Facades\Schema::create('inventario_movimientos', function ($t) {
                $t->id(); $t->unsignedBigInteger('producto_id')->nullable(); $t->unsignedBigInteger('tienda_id')->nullable();
                $t->string('tipo'); $t->integer('cantidad')->default(0); $t->unsignedBigInteger('variante_id')->nullable(); $t->string('motivo')->nullable();
                $t->unsignedBigInteger('usuario_id')->nullable(); $t->timestamps();
            });
        }
        // Al bajar stock se cuadran las variantes (StockVariantes): mira estas
        // tablas aunque el producto no tenga ninguna.
        $tablasVariantes = [
            'producto_variantes' => function ($t) {
                $t->id(); $t->unsignedBigInteger('producto_id'); $t->string('marca')->nullable();
                $t->string('marca_tela')->nullable(); $t->string('nombre_color')->nullable(); $t->string('medida')->nullable();
            },
            'inventario_variantes' => function ($t) {
                $t->id(); $t->unsignedBigInteger('variante_id'); $t->unsignedBigInteger('tienda_id');
                $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            },
            'producto_variante_configs' => function ($t) {
                $t->id(); $t->unsignedBigInteger('producto_id'); $t->unsignedBigInteger('tipo_id')->nullable();
                $t->unsignedBigInteger('opcion_id')->nullable();
            },
            'inventario_variante_configs' => function ($t) {
                $t->id(); $t->unsignedBigInteger('config_id'); $t->unsignedBigInteger('tienda_id');
                $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            },
            'inventario_variante_combinaciones' => function ($t) {
                $t->id(); $t->unsignedBigInteger('variante_id'); $t->unsignedBigInteger('config_id');
                $t->unsignedBigInteger('tienda_id');
                $t->integer('cantidad_disponible')->default(0); $t->integer('cantidad_reservada')->default(0);
            },
        ];
        foreach ($tablasVariantes as $tabla => $def) {
            if (! \Illuminate\Support\Facades\Schema::hasTable($tabla)) {
                \Illuminate\Support\Facades\Schema::create($tabla, $def);
            }
        }

        // Cambiar un producto recalcula la comisión de la orden: mira estas dos.
        if (! \Illuminate\Support\Facades\Schema::hasTable('comisiones')) {
            \Illuminate\Support\Facades\Schema::create('comisiones', function ($t) { $t->string('clave_unica')->nullable()->unique(); $t->unsignedInteger('complemento')->default(0); $t->unique(['orden_id', 'vendedor_id', 'complemento']); $t->string('forma_pago_pagada')->nullable();
                $t->id(); $t->unsignedBigInteger('orden_id')->nullable(); $t->unsignedBigInteger('vendedor_id');
                $t->unsignedBigInteger('tienda_id')->nullable(); $t->string('origen')->default('venta'); $t->char('mes_venta', 7);
                $t->decimal('valor_orden', 15, 2)->default(0); $t->date('fecha_venta')->nullable();
                $t->date('fecha_disponible')->nullable(); $t->string('estado')->default('pendiente');
                $t->decimal('monto_comision', 15, 2)->nullable(); $t->timestamp('fecha_pago')->nullable();
                $t->unsignedBigInteger('pagada_por')->nullable(); $t->boolean('notificado_lista')->default(false);
                $t->timestamps();
            });
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('pagos')) {
            \Illuminate\Support\Facades\Schema::create('pagos', function ($t) {
                $t->unsignedBigInteger('despacho_item_id')->nullable(); $t->string('clave_envio', 64)->nullable()->unique();
                $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('vendedor_id')->nullable();
                $t->unsignedBigInteger('tienda_id')->nullable(); $t->string('tipo')->nullable();
                $t->decimal('monto', 15, 2)->default(0); $t->string('metodo')->nullable();
                $t->string('referencia')->nullable(); $t->text('notas')->nullable();
                $t->string('comprobante_url')->nullable(); $t->json('comprobante_fotos')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('entrega_lineas')) {
            \Illuminate\Support\Facades\Schema::create('entrega_lineas', function ($t) {
                $t->id(); $t->unsignedBigInteger('despacho_item_id'); $t->unsignedBigInteger('orden_item_id');
                $t->unsignedInteger('cantidad'); $t->string('resultado')->default('entregado');
                $t->timestamp('created_at')->nullable();
            });
        }
        // Garantías: lo arreglado que vuelve a la casa no mueve inventario.
        $agregar('orden_items',    'cantidad_en_garantia', fn ($t) => $t->unsignedInteger('cantidad_en_garantia')->default(0));
        $agregar('entrega_lineas', 'unidades_garantia',    fn ($t) => $t->unsignedInteger('unidades_garantia')->default(0));

        if (! \Illuminate\Support\Facades\Schema::hasTable('produccion')) {
            \Illuminate\Support\Facades\Schema::create('produccion', function ($t) {
                $t->id(); $t->unsignedBigInteger('orden_item_id')->nullable(); $t->string('estado')->default('pendiente');
                $t->date('fecha_inicio')->nullable(); $t->date('fecha_compromiso')->nullable(); $t->date('fecha_real')->nullable();
                $t->text('motivo_retraso')->nullable(); $t->unsignedBigInteger('despachado_por')->nullable();
                $t->timestamp('updated_at')->nullable();
            });
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('devoluciones')) {
            \Illuminate\Support\Facades\Schema::create('devoluciones', function ($t) {
                $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('orden_item_id');
                $t->unsignedBigInteger('despacho_item_id')->nullable(); $t->unsignedInteger('cantidad')->default(1);
                $t->text('motivo'); $t->string('foto_url')->nullable(); $t->date('fecha');
                $t->unsignedBigInteger('reportado_por_id')->nullable(); $t->string('estado')->default('pendiente');
                $t->unsignedBigInteger('decidido_por_id')->nullable(); $t->timestamp('decidido_at')->nullable();
                $t->text('notas_decision')->nullable(); $t->decimal('monto_devuelto', 12, 2)->nullable();
                $t->unsignedBigInteger('caja_movimiento_id')->nullable(); $t->timestamps();
            });
        }
        // Cambio de producto: a dónde va lo devuelto y cuándo se recoge.
        $agregar('devoluciones',   'destino',            fn ($t) => $t->string('destino', 20)->nullable());
        $agregar('devoluciones',   'tienda_destino_id',  fn ($t) => $t->unsignedBigInteger('tienda_destino_id')->nullable());
        $agregar('devoluciones',   'recoger_el',         fn ($t) => $t->date('recoger_el')->nullable());
        $agregar('devoluciones',   'recoger_con_entrega', fn ($t) => $t->boolean('recoger_con_entrega')->default(false));
        $agregar('devoluciones',   'recibido_at',        fn ($t) => $t->timestamp('recibido_at')->nullable());
        $agregar('devoluciones',   'recibido_por_id',    fn ($t) => $t->unsignedBigInteger('recibido_por_id')->nullable());

        // Cancelar una orden por cualquier camino (CancelacionDeOrden): cierra
        // los pasos del taller y las consultas de costo pendientes.
        if (! \Illuminate\Support\Facades\Schema::hasTable('produccion_pasos')) {
            \Illuminate\Support\Facades\Schema::create('produccion_pasos', function ($t) {
                $t->id(); $t->unsignedBigInteger('produccion_id'); $t->string('estado')->default('pendiente');
                $t->string('nombre')->nullable(); $t->timestamps();
            });
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('consultas_costo')) {
            \Illuminate\Support\Facades\Schema::create('consultas_costo', function ($t) {
                $t->id(); $t->unsignedBigInteger('orden_id')->nullable(); $t->string('estado')->nullable();
                $t->unsignedBigInteger('asignado_a_id')->nullable(); $t->timestamp('respondido_at')->nullable();
                $t->timestamps();
            });
        }
    }

    /**
     * Le presta a SQLite las funciones de fecha de MySQL.
     *
     * Varias consultas del módulo de comisiones agrupan por mes con
     * CONVERT_TZ y DATE_FORMAT —lo que un independiente le abona a un almacén,
     * por ejemplo—, y SQLite no las tiene. Sin esto no se puede probar nada
     * que toque la meta de una tienda.
     *
     * Se registran en la conexión en vez de esquivar la consulta: lo que se
     * quiere comprobar es la cuenta de verdad, no una parecida.
     *
     * Se llama desde el `setUp()` de la prueba que lo necesite, después de
     * montar el esquema.
     */
    protected function prestarleASqliteLoQueEsDeMysql(): void
    {
        $pdo = DB::connection()->getPdo();

        $pdo->sqliteCreateFunction('CONVERT_TZ', function ($fecha, $desde, $hasta) {
            if ($fecha === null) return null;
            $horas = (int) substr($hasta, 0, 3) - (int) substr($desde, 0, 3);

            return \Carbon\Carbon::parse($fecha)->addHours($horas)->format('Y-m-d H:i:s');
        }, 3);

        $pdo->sqliteCreateFunction('DATE_FORMAT', function ($fecha, $formato) {
            if ($fecha === null) return null;

            return \Carbon\Carbon::parse($fecha)->format(
                str_replace(['%Y', '%m', '%d'], ['Y', 'm', 'd'], $formato)
            );
        }, 2);

        // FIELD(valor, a, b, c…): la posición de `valor` en la lista (1, 2, 3…)
        // o 0 si no está. Lo usan los listados que ordenan por estado
        // (pendiente → tomada → terminada en Redes).
        $pdo->sqliteCreateFunction('FIELD', function ($valor, ...$lista) {
            $pos = array_search($valor, $lista, false);

            return $pos === false ? 0 : $pos + 1;
        }, -1);
    }
}
