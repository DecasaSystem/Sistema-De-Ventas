<?php

namespace Tests\Feature;

use App\Http\Controllers\ComisionController;
use App\Models\Comision;
use App\Models\Orden;
use App\Services\ComisionIndependientes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Cada caso de comisión, con su cuenta hecha.
 *
 * No prueba un arreglo: fija CÓMO se paga cada situación. Son las preguntas
 * que uno se hace mirando la pantalla —¿por qué este cobra más que aquel?,
 * ¿qué pasa si el cliente paga con tarjeta?— contestadas con números que salen
 * del código, no de la memoria de nadie.
 *
 * Si mañana cambia una regla, aquí se ve cuál y cuánto.
 *
 * El escenario: dos tiendas con meta (Norte con 3, El Edén con 2), una sin
 * meta (Tienda Virtual) y dos que trabajan por su cuenta.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class ComoSeCalculaCadaComisionTest extends TestCase
{
    private const MES = '2026-08';

    /** Ids: tiendas */
    private const NORTE = 1, EDEN = 2, VIRTUAL = 3;

    /** Ids: gente */
    private const PAOLA = 1, MARTA = 2, NN = 3,       // Norte, meta
                  GLADYS = 4, SEBASTIAN = 5,          // El Edén, meta
                  MANUELA = 6,                        // Tienda Virtual, sin meta
                  HENRY = 9;                          // por su cuenta

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('rol')->nullable();
            $t->boolean('activo')->default(true); $t->boolean('independiente')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('activa')->default(true);
            // La tabla real la tiene: de ella sale si la comision es del
            // equipo o de cada quien.
            $t->boolean('comisiones_compartidas')->default(false);
        });
        Schema::create('metas_tienda', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->char('mes', 7);
            $t->decimal('meta', 15, 2)->default(0); $t->unsignedInteger('divisor_asesores')->default(1);
            $t->timestamps();
        });
        Schema::create('tienda_asesores_comision', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->char('mes', 7);
            $t->unsignedBigInteger('vendedor_id'); $t->timestamps();
        });
        Schema::create('tienda_reemplazos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->string('tipo')->default('reemplazo');
            $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('reemplaza_a_id')->nullable();
            $t->date('desde'); $t->date('hasta')->nullable();
            $t->string('nota')->nullable(); $t->timestamps();
        });
        Schema::create('comisiones', function (Blueprint $t) { $t->string('clave_unica')->nullable()->unique(); $t->unsignedInteger('complemento')->default(0); $t->unique(['orden_id', 'vendedor_id', 'complemento']); $t->string('forma_pago_pagada')->nullable();
            $t->id(); $t->unsignedBigInteger('orden_id')->nullable(); $t->unsignedBigInteger('vendedor_id');
            $t->unsignedBigInteger('tienda_id')->nullable(); $t->string('origen')->default('venta');
            $t->char('mes_venta', 7); $t->decimal('valor_orden', 15, 2)->default(0);
            $t->date('fecha_venta')->nullable(); $t->date('fecha_disponible')->nullable();
            $t->string('estado')->default('pendiente'); $t->decimal('monto_comision', 15, 2)->nullable();
            $t->timestamp('fecha_pago')->nullable(); $t->unsignedBigInteger('pagada_por')->nullable();
            $t->boolean('notificado_lista')->default(false); $t->timestamps();
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id')->nullable(); $t->unsignedBigInteger('vendedor_id')->nullable();
            $t->string('canal')->nullable(); $t->unsignedBigInteger('tienda_vendedor_id')->nullable();
            $t->unsignedBigInteger('tienda_abonada_id')->nullable(); $t->unsignedBigInteger('covendedor_id')->nullable();
            $t->unsignedBigInteger('cliente_id')->nullable();
            $t->boolean('es_compartida')->default(false);
            $t->string('estado')->default('entregado'); $t->decimal('valor_total', 15, 2)->default(0);
            $t->decimal('descuento_total', 15, 2)->default(0);
            $t->decimal('descuento_condicionado', 15, 2)->default(0);
            $t->timestamp('descuento_condicionado_revertido_at')->nullable();
            $t->unsignedInteger('numero_orden')->nullable(); $t->string('serie')->nullable();
            $t->unsignedInteger('serie_numero')->nullable(); $t->boolean('sin_descontar_iva')->default(false);
            $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->boolean('es_restauracion')->default(false);
            $t->decimal('precio_unitario', 15, 2)->default(0); $t->integer('cantidad')->default(1);
        });
        Schema::create('pagos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->decimal('monto', 15, 2)->default(0);
            $t->string('metodo')->nullable(); $t->string('tipo')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('clientes', function (Blueprint $t) { $t->id(); $t->string('nombre'); });

        // Ninguna tienda de este escenario es trimestral, pero el cálculo lee
        // la tabla siempre para saber si hay déficit arrastrado.
        Schema::create('tienda_trimestres', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->char('trimestre', 7);
            $t->decimal('deficit_inicial', 15, 2)->default(0);
            $t->decimal('pool_bruto', 15, 2)->default(0);
            $t->decimal('pool_pagado', 15, 2)->default(0);
            $t->decimal('deficit_final', 15, 2)->default(0);
            $t->timestamps();
        });

        // Norte y El Edén reparten entre su equipo; Tienda Virtual no: ahí
        // cada uno cobra lo suyo.
        DB::table('tiendas')->insert([
            ['id' => self::NORTE,   'nombre' => 'Decasa Norte',       'activa' => true, 'comisiones_compartidas' => true],
            ['id' => self::EDEN,    'nombre' => 'Decasa Vía El Edén', 'activa' => true, 'comisiones_compartidas' => true],
            ['id' => self::VIRTUAL, 'nombre' => 'Tienda Virtual',     'activa' => true, 'comisiones_compartidas' => false],
        ]);

        // Norte y El Edén tienen meta; Tienda Virtual no.
        DB::table('metas_tienda')->insert([
            ['tienda_id' => self::NORTE, 'mes' => self::MES, 'meta' => 40_000_000,
             'divisor_asesores' => 3, 'created_at' => now(), 'updated_at' => now()],
            ['tienda_id' => self::EDEN,  'mes' => self::MES, 'meta' => 20_000_000,
             'divisor_asesores' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);

        foreach ([[self::PAOLA, 'Paola', self::NORTE], [self::MARTA, 'Marta', self::NORTE],
                  [self::NN, 'NN', self::NORTE], [self::GLADYS, 'Gladys', self::EDEN],
                  [self::SEBASTIAN, 'Sebastián', self::EDEN],
                  [self::MANUELA, 'Manuela', self::VIRTUAL]] as [$id, $nombre, $tienda]) {
            DB::table('usuarios')->insert([
                'id' => $id, 'nombre' => $nombre, 'rol' => 'vendedor',
                'tienda_default_id' => $tienda, 'created_at' => now(),
            ]);
        }
        DB::table('usuarios')->insert([
            'id' => self::HENRY, 'nombre' => 'Henry', 'rol' => 'vendedor',
            'independiente' => true, 'tienda_default_id' => null, 'created_at' => now(),
        ]);

        foreach ([[self::NORTE, self::PAOLA], [self::NORTE, self::MARTA], [self::NORTE, self::NN],
                  [self::EDEN, self::GLADYS], [self::EDEN, self::SEBASTIAN]] as [$tienda, $quien]) {
            DB::table('tienda_asesores_comision')->insert([
                'tienda_id' => $tienda, 'mes' => self::MES, 'vendedor_id' => $quien,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        \App\Models\TiendaAsesor::olvidarCache();
        \App\Models\TiendaReemplazo::olvidarCache();

        $this->prestarleASqliteLoQueEsDeMysql();
    }

    /**
     * Una orden ya cobrada, con sus comisiones creadas.
     *
     * @param  string $comoPago  'efectivo' | 'tarjeta' | 'addi' | 'mitad' (mitad y mitad)
     */
    private function orden(
        int $vendedor, ?int $tienda, float $valor,
        bool $restauracion = false, string $comoPago = 'efectivo',
        ?int $covendedor = null, ?int $abonaA = null,
    ): Orden {
        $orden = Orden::create([
            'tienda_id' => $tienda, 'vendedor_id' => $vendedor, 'estado' => 'entregado',
            'valor_total' => $valor,
            'es_compartida' => $covendedor !== null, 'covendedor_id' => $covendedor,
            'tienda_abonada_id' => $abonaA,
        ]);

        DB::table('ordenes')->where('id', $orden->id)
            ->update(['created_at' => self::MES . '-15 15:00:00']);

        DB::table('orden_items')->insert([
            'orden_id' => $orden->id, 'es_restauracion' => $restauracion, 'precio_unitario' => $valor,
        ]);

        // El cliente paga todo, que es lo que habilita el cobro.
        $pagos = match ($comoPago) {
            'tarjeta'  => [['tarjeta', $valor]],
            'addi'     => [['addi', $valor]],
            'mitad'    => [['tarjeta', $valor / 2], ['efectivo', $valor / 2]],
            default    => [['efectivo', $valor]],
        };
        foreach ($pagos as [$metodo, $monto]) {
            DB::table('pagos')->insert([
                'orden_id' => $orden->id, 'monto' => $monto,
                'metodo' => $metodo, 'created_at' => now(),
            ]);
        }

        ComisionController::crearParaOrden($orden->fresh());
        ComisionController::sincronizarValorOrden($orden->fresh());

        return $orden->fresh();
    }

    /** Lo que cobra cada quien ese mes, ya calculado. [nombre => monto] */
    private function loQueCobraCadaUno(): array
    {
        $ctrl = app(ComisionController::class);

        $cargar = new \ReflectionMethod($ctrl, 'cargarTotales');
        $cargar->setAccessible(true);
        [$metas, $totTienda, $totVendedor] = $cargar->invoke($ctrl);

        $pools = new \ReflectionMethod($ctrl, 'cargarPoolsTrimestrales');
        $pools->setAccessible(true);
        $poolsTrim = $pools->invoke($ctrl, $metas, $totTienda, false);

        $enriquecer = new \ReflectionMethod($ctrl, 'enriquecer');
        $enriquecer->setAccessible(true);

        $nombres = DB::table('usuarios')->pluck('nombre', 'id')->all();
        $out = [];

        foreach (Comision::with('orden.pagos', 'tienda')->get() as $c) {
            $f = $enriquecer->invoke($ctrl, $c, $metas, $totTienda, $totVendedor,
                $poolsTrim, \Carbon\Carbon::parse('2026-09-25'));

            $quien = $nombres[$c->vendedor_id];
            $out[$quien] = ($out[$quien] ?? 0) + (float) $f['monto_comision'];
        }

        return $out;
    }

    // ─────────── Tienda CON meta ───────────

    public function test_venta_en_tienda_con_meta_va_por_el_pool(): void
    {
        // Norte vende $60.000.000 contra una meta de $40.000.000, todo Paola.
        $this->orden(self::PAOLA, self::NORTE, 60_000_000);

        // Pool = (60.000.000 − 40.000.000) ÷ 1,19 × 5% = $840.336
        // Partido entre los 3 del equipo = $280.112 a cada uno.
        $cobra = $this->loQueCobraCadaUno();

        $this->assertEqualsWithDelta(280_112, $cobra['Paola'], 2);
        $this->assertArrayNotHasKey('Marta', $cobra, 'sin renglón propio todavía');
    }

    public function test_con_tarjeta_el_pool_baja_porque_la_franquicia_se_lleva_su_parte(): void
    {
        $this->orden(self::PAOLA, self::NORTE, 60_000_000, comoPago: 'tarjeta');

        // Base = 60.000.000 − 5,5% = 56.700.000
        // Pool = (56.700.000 − 40.000.000) ÷ 1,19 × 5% = $701.680
        // ÷ 3 = $233.893
        $cobra = $this->loQueCobraCadaUno();

        $this->assertEqualsWithDelta(233_893, $cobra['Paola'], 2);
    }

    /**
     * La #4308: Manuela vendió por Instagram en Tienda Virtual y después pasó
     * al Norte. Su venta sigue siendo de Tienda Virtual aunque se vuelva a
     * sincronizar (un pago, un cambio de canal, "Recalcular").
     */
    public function test_una_venta_digital_se_queda_en_la_tienda_que_tenia_el_vendedor_al_vender(): void
    {
        $orden = $this->orden(self::MANUELA, self::VIRTUAL, 6_000_000);
        DB::table('ordenes')->where('id', $orden->id)->update(['canal' => 'instagram']);
        $this->assertEquals(self::VIRTUAL, $orden->fresh()->tienda_vendedor_id, 'se guarda al crear la orden');

        // Pasa al Norte, y después algo vuelve a sincronizar la venta vieja.
        DB::table('usuarios')->where('id', self::MANUELA)->update(['tienda_default_id' => self::NORTE]);
        ComisionController::sincronizarValorOrden($orden->fresh());

        $this->assertEquals(self::VIRTUAL, (int) Comision::where('orden_id', $orden->id)->value('tienda_id'));

        // Una venta nueva, ya estando en el Norte, sí es del Norte.
        $nueva = $this->orden(self::MANUELA, self::VIRTUAL, 1_000_000);
        DB::table('ordenes')->where('id', $nueva->id)->update(['canal' => 'instagram']);
        ComisionController::sincronizarValorOrden($nueva->fresh());

        $this->assertEquals(self::NORTE, (int) Comision::where('orden_id', $nueva->id)->value('tienda_id'));
    }

    /**
     * La #1215: Génesis la vendió por WhatsApp en julio, cuando era de
     * Circunvalar. La migración de `tienda_vendedor_id` le puso la tienda donde
     * estaba la comisión ese día (Unicentro, adonde ella ya se había pasado) y
     * terminó cobrando $134.454 en Unicentro. La corrección la devuelve a
     * Circunvalar, que no llegó a la meta: ahí no cobra nada.
     */
    public function test_la_1215_de_genesis_vuelve_a_contar_para_circunvalar(): void
    {
        $circunvalar = 5; $genesis = 14;
        DB::table('tiendas')->insert(['id' => $circunvalar, 'nombre' => 'Decasa Circunvalar',
            'activa' => false, 'comisiones_compartidas' => true]);
        DB::table('metas_tienda')->insert(['tienda_id' => $circunvalar, 'mes' => self::MES,
            'meta' => 40_000_000, 'divisor_asesores' => 1, 'created_at' => now(), 'updated_at' => now()]);
        // Hoy está en el Norte (aquí hace de Unicentro); ese mes era de Circunvalar.
        DB::table('usuarios')->insert(['id' => $genesis, 'nombre' => 'Genesis', 'rol' => 'vendedor',
            'tienda_default_id' => self::NORTE, 'created_at' => now()]);
        DB::table('tienda_asesores_comision')->insert(['tienda_id' => $circunvalar, 'mes' => self::MES,
            'vendedor_id' => $genesis, 'created_at' => now(), 'updated_at' => now()]);
        \App\Models\TiendaAsesor::olvidarCache();

        // Como quedó en producción: orden de Circunvalar, digital, contada al Norte.
        $orden = $this->orden($genesis, $circunvalar, 3_200_000);
        DB::table('ordenes')->where('id', $orden->id)->update([
            'canal' => 'whatsapp', 'numero_orden' => 1215, 'tienda_vendedor_id' => self::NORTE,
        ]);
        ComisionController::sincronizarTienda($orden->fresh());
        $this->assertEquals(self::NORTE, (int) Comision::where('orden_id', $orden->id)->value('tienda_id'));

        // Otra digital de otra persona, con su tienda bien puesta: no se toca.
        $otra = $this->orden(self::MANUELA, self::VIRTUAL, 1_000_000);
        DB::table('ordenes')->where('id', $otra->id)->update(['canal' => 'instagram', 'numero_orden' => 1216]);

        (require database_path('migrations/2026_11_01_000001_venta_1215_cuenta_para_circunvalar.php'))->up();

        $this->assertEquals($circunvalar, (int) $orden->fresh()->tienda_vendedor_id);
        $this->assertEquals($circunvalar, (int) Comision::where('orden_id', $orden->id)->value('tienda_id'));
        $this->assertEquals(self::VIRTUAL, (int) Comision::where('orden_id', $otra->id)->value('tienda_id'));

        // Circunvalar vendió $3,2 M contra una meta de $40 M: no hay pool.
        $this->assertEqualsWithDelta(0, $this->loQueCobraCadaUno()['Genesis'] ?? 0, 1);

        // Correrla otra vez no hace nada.
        (require database_path('migrations/2026_11_01_000001_venta_1215_cuenta_para_circunvalar.php'))->up();
        $this->assertEquals($circunvalar, (int) Comision::where('orden_id', $orden->id)->value('tienda_id'));
    }

    /**
     * Dos restauraciones de Norte de agosto se subieron a finales de octubre
     * (2026-10-28): R-1134 pasa a R-1090 del 15 de agosto y R-1133 al 31 de
     * agosto. Sus comisiones tienen que irse a agosto con ellas.
     */
    public function test_las_restauraciones_de_norte_vuelven_a_agosto(): void
    {
        Schema::create('orden_secuencias', function (Blueprint $t) {
            $t->id(); $t->string('grupo'); $t->unsignedInteger('ultimo_numero');
        });
        Schema::create('orden_ediciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id');
            $t->json('cambios'); $t->timestamps();
        });
        DB::table('orden_secuencias')->insert(['grupo' => 'r', 'ultimo_numero' => 1134]);
        DB::table('clientes')->insert([['id' => 1, 'nombre' => 'CLAUDIA VALENCIA'], ['id' => 2, 'nombre' => 'ALBA LUCIA OVALLE M']]);

        // Como están en producción: restauraciones de Paola en Norte, de octubre.
        $subir = function (int $numero, int $cliente, string $cuando, float $valor) {
            $orden = $this->orden(self::PAOLA, self::NORTE, $valor, restauracion: true);
            DB::table('ordenes')->where('id', $orden->id)->update([
                'serie' => 'R', 'serie_numero' => $numero, 'cliente_id' => $cliente, 'created_at' => $cuando,
            ]);
            ComisionController::sincronizarValorOrden($orden->fresh());

            return $orden;
        };
        $claudia = $subir(1134, 1, '2026-10-28 21:13:30', 1_100_000);
        $alba    = $subir(1133, 2, '2026-10-27 23:46:10', 6_000_000);
        $this->assertEquals(['2026-10'], Comision::where('orden_id', $alba->id)->pluck('mes_venta')->unique()->values()->all());

        $migracion = database_path('migrations/2026_11_05_000001_restauraciones_norte_agosto_r1090_r1133.php');
        (require $migracion)->up();

        $claudia = $claudia->fresh();
        $this->assertEquals(1090, $claudia->serie_numero);
        $this->assertEquals('R-1090', $claudia->referencia);
        $this->assertEquals('2026-08-15', $claudia->created_at->copy()->setTimezone('America/Bogota')->toDateString());
        $this->assertEquals('2026-08-31', $alba->fresh()->created_at->copy()->setTimezone('America/Bogota')->toDateString());
        $this->assertEquals(1133, DB::table('orden_secuencias')->where('grupo', 'r')->value('ultimo_numero'));

        // Las comisiones se van a agosto, partidas entre los tres de Norte.
        foreach ([[$claudia, '2026-08-15'], [$alba, '2026-08-31']] as [$orden, $dia]) {
            $filas = Comision::where('orden_id', $orden->id)->get();
            $this->assertCount(3, $filas);
            $this->assertEquals(['2026-08'], $filas->pluck('mes_venta')->unique()->values()->all());
            $this->assertEquals($dia, substr((string) $filas->first()->fecha_venta, 0, 10));
        }
        $this->assertEquals(2, DB::table('orden_ediciones')->count());

        // Correrla otra vez no hace nada.
        (require $migracion)->up();
        $this->assertEquals(1090, $claudia->fresh()->serie_numero);
        $this->assertEquals(2, DB::table('orden_ediciones')->count());
    }

    /**
     * La #4423 (Lina María Otálvaro) es del 31 de octubre y se subió en
     * noviembre (2026-11-03): su comisión tiene que irse a octubre con ella.
     */
    public function test_la_4423_vuelve_al_31_de_octubre(): void
    {
        Schema::create('orden_ediciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('usuario_id');
            $t->json('cambios'); $t->timestamps();
        });
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'LINA MARIA OTALVARO']);

        $orden = $this->orden(self::GLADYS, self::EDEN, 2_000_000);
        DB::table('ordenes')->where('id', $orden->id)->update([
            'numero_orden' => 4423, 'cliente_id' => 1, 'created_at' => '2026-11-03 15:20:00',
        ]);
        // Como está en producción: la comisión nació en noviembre.
        Comision::where('orden_id', $orden->id)->update([
            'mes_venta' => '2026-11', 'fecha_venta' => '2026-11-03', 'fecha_disponible' => '2026-11-20',
        ]);

        $migracion = database_path('migrations/2026_11_07_000001_orden_4423_es_de_octubre.php');
        (require $migracion)->up();

        $this->assertEquals('2026-10-31', $orden->fresh()->created_at->copy()->setTimezone('America/Bogota')->toDateString());
        $filas = Comision::where('orden_id', $orden->id)->get();
        $this->assertEquals(['2026-10'], $filas->pluck('mes_venta')->unique()->values()->all());
        $this->assertEquals('2026-10-31', substr((string) $filas->first()->fecha_venta, 0, 10));
        // Lo de octubre se paga el día de pago de octubre (en noviembre).
        $this->assertEquals(
            ComisionController::diaDePagoDe('2026-10', self::EDEN)->toDateString(),
            substr((string) $filas->first()->fecha_disponible, 0, 10)
        );
        $this->assertEquals(1, DB::table('orden_ediciones')->count());

        // Correrla otra vez no hace nada.
        (require $migracion)->up();
        $this->assertEquals(1, DB::table('orden_ediciones')->count());
    }

    public function test_addi_cuenta_igual_que_la_tarjeta(): void
    {
        // Addi también se queda el 5,5%: la misma cuenta que con tarjeta.
        $this->orden(self::PAOLA, self::NORTE, 60_000_000, comoPago: 'addi');

        $cobra = $this->loQueCobraCadaUno();

        $this->assertEqualsWithDelta(233_893, $cobra['Paola'], 2);
    }

    public function test_restauracion_en_tienda_con_meta_se_parte_entre_los_companeros(): void
    {
        // El Edén: Gladys y Sebastián. Restauración de $1.000.000.
        $this->orden(self::GLADYS, self::EDEN, 1_000_000, restauracion: true);

        // 5% de 1.000.000 = 50.000, partido en 2 = 25.000 cada uno.
        // (Es el 2,5% del valor para cada uno.)
        $cobra = $this->loQueCobraCadaUno();

        $this->assertEquals(25_000, $cobra['Gladys']);
        $this->assertEquals(25_000, $cobra['Sebastián']);
    }

    public function test_a_la_restauracion_no_se_le_quita_el_iva_pero_si_el_datafono(): void
    {
        $this->orden(self::GLADYS, self::EDEN, 1_000_000, restauracion: true, comoPago: 'tarjeta');

        // Base = 1.000.000 − 5,5% = 945.000. El IVA no se toca.
        // 5% de 945.000 = 47.250, ÷ 2 = 23.625 cada uno.
        $cobra = $this->loQueCobraCadaUno();

        $this->assertEquals(23_625, $cobra['Gladys']);
        $this->assertEquals(23_625, $cobra['Sebastián']);
    }

    public function test_una_restauracion_no_le_suma_a_la_meta_de_la_tienda(): void
    {
        // Justo por debajo de la meta, y una restauración grande encima.
        $this->orden(self::GLADYS, self::EDEN, 19_000_000);
        $this->orden(self::SEBASTIAN, self::EDEN, 5_000_000, restauracion: true);

        $cobra = $this->loQueCobraCadaUno();

        // La venta sola no alcanza los $20.000.000: no hay pool.
        // Lo único que se paga es el 5% de la restauración, partido en dos.
        $this->assertEquals(125_000, $cobra['Gladys']);     // 5.000.000 × 5% ÷ 2
        $this->assertEquals(125_000, $cobra['Sebastián']);
    }

    // ─────────── El pool se mira a nivel de tienda ───────────

    /** Llama un método privado del controlador. */
    private function llamar(string $metodo, ...$args)
    {
        $ctrl = app(ComisionController::class);
        $r = new \ReflectionMethod($ctrl, $metodo);
        $r->setAccessible(true);

        return $r->invoke($ctrl, ...$args);
    }

    /** Lo que ya se le puede pagar a cada quien (estado "lista"), con la pantalla abierta. [nombre => monto] */
    private function loQueEstaListo(): array
    {
        [$metas, $totTienda, $totVendedor] = $this->llamar('cargarTotales');
        // Lo que corre al abrir la pantalla: abre el renglón a quien le haga falta.
        $this->llamar('asegurarPartesDePool', self::MES);
        [$metas, $totTienda, $totVendedor] = $this->llamar('cargarTotales');
        $pools   = $this->llamar('cargarPoolsTrimestrales', $metas, $totTienda, false);
        $nombres = DB::table('usuarios')->pluck('nombre', 'id')->all();
        $out = [];

        foreach (Comision::with('orden.pagos', 'tienda')->get() as $c) {
            $f = $this->llamar('enriquecer', $c, $metas, $totTienda, $totVendedor, $pools, \Carbon\Carbon::parse('2026-09-25'));
            if ($f['estado_calculado'] !== 'lista') continue;
            $quien = $nombres[$c->vendedor_id];
            $out[$quien] = ($out[$quien] ?? 0) + (float) $f['monto_comision'];
        }

        return $out;
    }

    /** El cliente de esa orden solo ha abonado esto. */
    private function clienteAbono(Orden $orden, float $monto): void
    {
        DB::table('pagos')->where('orden_id', $orden->id)->delete();
        DB::table('pagos')->insert(['orden_id' => $orden->id, 'monto' => $monto, 'metodo' => 'efectivo', 'created_at' => now()]);
    }

    /**
     * El caso de Norte en agosto: a Marta le falta que un cliente pague la
     * mitad, y eso frena a los TRES por igual, no solo a ella. NN no vendió
     * y cobra lo mismo que las otras dos.
     */
    public function test_una_venta_sin_la_mitad_pagada_frena_a_toda_la_tienda_por_igual(): void
    {
        $this->orden(self::PAOLA, self::NORTE, 50_000_000);
        $deMarta = $this->orden(self::MARTA, self::NORTE, 10_000_000);
        $this->clienteAbono($deMarta, 1_000_000); // 10%: todavía no cuenta

        $listo = $this->loQueEstaListo();

        // Cuenta lo que tiene la mitad pagada: 50.000.000.
        // Pool = (50.000.000 − 40.000.000) ÷ 1,19 × 5% = $420.168, ÷ 3 = $140.056
        foreach (['Paola', 'Marta', 'NN'] as $quien) {
            $this->assertEqualsWithDelta(140_056, $listo[$quien] ?? 0, 2, "{$quien} cobra igual que las demás");
        }
    }

    public function test_cuando_el_cliente_paga_la_mitad_los_tres_reciben_la_diferencia(): void
    {
        $this->orden(self::PAOLA, self::NORTE, 50_000_000);
        $deMarta = $this->orden(self::MARTA, self::NORTE, 10_000_000);
        $this->clienteAbono($deMarta, 1_000_000);

        // Se les paga lo que había: $140.056 a cada una.
        $this->loQueEstaListo();
        foreach (Comision::with('orden.pagos', 'tienda')->get() as $c) {
            [$metas, $totTienda, $totVendedor] = $this->llamar('cargarTotales');
            $pools = $this->llamar('cargarPoolsTrimestrales', $metas, $totTienda, false);
            $f = $this->llamar('enriquecer', $c, $metas, $totTienda, $totVendedor, $pools, \Carbon\Carbon::parse('2026-09-25'));
            if ($f['estado_calculado'] === 'lista') {
                $c->update(['estado' => 'pagada', 'monto_comision' => $f['monto_comision']]);
            }
        }

        // Después el cliente de Marta paga la mitad: entra su venta.
        $this->clienteAbono($deMarta, 5_000_000);

        // Pool completo = (60.000.000 − 40.000.000) ÷ 1,19 × 5% = $840.336,
        // ÷ 3 = $280.112. Ya se pagaron $140.056: falta la otra mitad.
        $listo = $this->loQueEstaListo();
        foreach (['Paola', 'Marta', 'NN'] as $quien) {
            $this->assertEqualsWithDelta(140_056, $listo[$quien] ?? 0, 3, "{$quien} recibe solo la diferencia");
        }
    }

    public function test_si_lo_que_tiene_la_mitad_pagada_no_llega_a_la_meta_no_hay_pool(): void
    {
        $this->orden(self::PAOLA, self::NORTE, 30_000_000);
        $deMarta = $this->orden(self::MARTA, self::NORTE, 20_000_000);
        $this->clienteAbono($deMarta, 1_000_000);

        // Se vendieron 50.000.000, pero con la mitad pagada solo 30.000.000:
        // no llega a los 40.000.000 de la meta.
        $this->assertSame([], $this->loQueEstaListo());
    }

    // ─────────── Tienda SIN meta ───────────

    public function test_venta_sin_meta_es_el_cinco_por_ciento_sin_iva_y_sin_dividir(): void
    {
        $this->orden(self::MANUELA, self::VIRTUAL, 10_000_000);

        // 10.000.000 ÷ 1,19 × 5% = $420.168. Entera para ella.
        $cobra = $this->loQueCobraCadaUno();

        $this->assertEqualsWithDelta(420_168, $cobra['Manuela'], 2);
    }

    public function test_venta_sin_meta_con_tarjeta(): void
    {
        $this->orden(self::MANUELA, self::VIRTUAL, 10_000_000, comoPago: 'tarjeta');

        // (10.000.000 − 5,5%) ÷ 1,19 × 5% = 9.450.000 ÷ 1,19 × 5% = $397.059
        $cobra = $this->loQueCobraCadaUno();

        $this->assertEqualsWithDelta(397_059, $cobra['Manuela'], 2);
    }

    public function test_una_restauracion_sin_meta_no_se_parte_con_nadie(): void
    {
        // En Tienda Virtual hay más gente —Nicolás y Juan David—, pero esa
        // tienda no tiene meta: ahí no hay pool ni se parten las
        // restauraciones. Cada uno cobra lo suyo.
        DB::table('usuarios')->insert([
            ['id' => 7, 'nombre' => 'Nicolás',    'rol' => 'supervisor',
             'tienda_default_id' => self::VIRTUAL, 'created_at' => now()],
            ['id' => 8, 'nombre' => 'Juan David', 'rol' => 'supervisor',
             'tienda_default_id' => self::VIRTUAL, 'created_at' => now()],
        ]);
        foreach ([self::MANUELA, 7, 8] as $quien) {
            DB::table('tienda_asesores_comision')->insert([
                'tienda_id' => self::VIRTUAL, 'mes' => self::MES, 'vendedor_id' => $quien,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        \App\Models\TiendaAsesor::olvidarCache();

        $this->orden(self::MANUELA, self::VIRTUAL, 1_000_000, restauracion: true);

        $cobra = $this->loQueCobraCadaUno();

        // El 5% completo para ella, aunque estén los tres registrados.
        $this->assertEquals(50_000, $cobra['Manuela']);
        $this->assertArrayNotHasKey('Nicolás', $cobra);
        $this->assertArrayNotHasKey('Juan David', $cobra);
    }

    public function test_pago_mitad_efectivo_mitad_tarjeta_solo_descuenta_lo_de_la_tarjeta(): void
    {
        $this->orden(self::MANUELA, self::VIRTUAL, 10_000_000, comoPago: 'mitad');

        // Solo los 5.000.000 de tarjeta pagan el 5,5%: −275.000.
        // (10.000.000 − 275.000) ÷ 1,19 × 5% = $408.613
        $cobra = $this->loQueCobraCadaUno();

        $this->assertEqualsWithDelta(408_613, $cobra['Manuela'], 2);
    }

    // ─────────── Venta compartida entre dos vendedores ───────────

    public function test_dos_vendedores_de_tiendas_distintas_parten_la_venta_por_la_mitad(): void
    {
        // Gladys (El Edén) vende con Manuela (Tienda Virtual, sin meta).
        $this->orden(self::GLADYS, self::EDEN, 40_000_000, covendedor: self::MANUELA);

        $bases = Comision::pluck('valor_orden', 'vendedor_id')->map(fn ($v) => (float) $v);

        // A cada uno se le apunta la mitad: $20.000.000.
        $this->assertEquals(20_000_000.0, $bases[self::GLADYS]);
        $this->assertEquals(20_000_000.0, $bases[self::MANUELA]);

        $cobra = $this->loQueCobraCadaUno();

        // Manuela no tiene meta: 20.000.000 ÷ 1,19 × 5% = $840.336, suya entera.
        $this->assertEqualsWithDelta(840_336, $cobra['Manuela'], 2);

        // El Edén sí: esos 20.000.000 son justo la meta, así que pool = $0.
        $this->assertEquals(0, $cobra['Gladys'] ?? 0);
    }

    public function test_la_mitad_de_una_venta_compartida_es_lo_que_empuja_la_meta(): void
    {
        $this->orden(self::GLADYS, self::EDEN, 60_000_000, covendedor: self::MANUELA);

        // A la meta de El Edén le entran 30.000.000, no 60.000.000.
        // Pool = (30.000.000 − 20.000.000) ÷ 1,19 × 5% = $420.168, ÷ 2 = $210.084
        $cobra = $this->loQueCobraCadaUno();

        $this->assertEqualsWithDelta(210_084, $cobra['Gladys'], 2);
    }

    // ─────────── Independientes ───────────

    public function test_venta_de_un_independiente(): void
    {
        $this->orden(self::HENRY, null, 10_000_000);

        $r = ComisionIndependientes::delMes(self::MES);
        $suyo = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY);

        // 10.000.000 ÷ 1,19 × 5% = $420.168. La venta es de quien la hizo.
        $this->assertEqualsWithDelta(420_168, $suyo['comision'], 2);
        $this->assertEquals(0, $suyo['comision_restauraciones']);
    }

    public function test_restauracion_de_un_independiente_no_le_quita_el_iva(): void
    {
        $this->orden(self::HENRY, null, 10_000_000, restauracion: true);

        $r = ComisionIndependientes::delMes(self::MES);
        $suyo = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY);

        // 10.000.000 × 5% = $500.000, sin dividir por 1,19.
        $this->assertEquals(500_000, $suyo['comision']);
        $this->assertEquals(500_000, $suyo['comision_restauraciones']);
    }

    public function test_independiente_comparte_una_venta_con_una_tienda(): void
    {
        // Henry vende $10.000.000 con un contacto de El Edén.
        $this->orden(self::HENRY, null, 10_000_000, abonaA: self::EDEN);

        $r = ComisionIndependientes::delMes(self::MES);
        $suyo    = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY);
        $almacen = collect($r['almacenes'])->firstWhere('tienda_id', self::EDEN);

        // Henry cobra sobre el valor ENTERO: 10.000.000 ÷ 1,19 × 5% = $420.168.
        $this->assertEqualsWithDelta(420_168, $suyo['comision'], 2);

        // Y el almacén cobra su propio 5%, también sobre el valor entero.
        $this->assertEqualsWithDelta(420_168, $almacen['comision'], 2);

        // Pero a la META de El Edén solo le entra la mitad.
        $this->assertEquals(5_000_000, $almacen['suma_a_meta']);

        // Ese 5% del almacén se parte entre los dos que trabajan ahí. La base
        // de cada uno es la mitad del valor, y de ahí sale su 5%.
        $bases = Comision::where('origen', ComisionController::ORIGEN_ABONO)
            ->pluck('valor_orden', 'vendedor_id')->map(fn ($v) => (float) $v);

        $this->assertEquals(5_000_000.0, $bases[self::GLADYS]);
        $this->assertEquals(5_000_000.0, $bases[self::SEBASTIAN]);

        $cobra = $this->loQueCobraCadaUno();
        // 5.000.000 ÷ 1,19 × 5% = $210.084 para cada uno.
        $this->assertEqualsWithDelta(210_084, $cobra['Gladys'], 2);
        $this->assertEqualsWithDelta(210_084, $cobra['Sebastián'], 2);
    }

    public function test_independiente_comparte_una_restauracion_con_una_tienda(): void
    {
        $this->orden(self::HENRY, null, 10_000_000, restauracion: true, abonaA: self::EDEN);

        $r = ComisionIndependientes::delMes(self::MES);
        $suyo    = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY);
        $almacen = collect($r['almacenes'])->firstWhere('tienda_id', self::EDEN);

        // Henry: 10.000.000 × 5% = $500.000, sin IVA de por medio.
        $this->assertEquals(500_000, $suyo['comision']);

        // El almacén cobra igual el 5% del valor entero: $500.000.
        $this->assertEquals(500_000, $almacen['comision']);

        // Pero una restauración NO le suma nada a la meta.
        $this->assertEquals(0, $almacen['suma_a_meta']);

        // Y ese 5% se parte entre los dos de la tienda, sin quitar IVA:
        // base 5.000.000 × 5% = $250.000 cada uno.
        $cobra = $this->loQueCobraCadaUno();
        $this->assertEquals(250_000, $cobra['Gladys']);
        $this->assertEquals(250_000, $cobra['Sebastián']);
    }

    public function test_al_independiente_tambien_se_le_descuenta_el_datafono(): void
    {
        $this->orden(self::HENRY, null, 10_000_000, comoPago: 'tarjeta');

        $r = ComisionIndependientes::delMes(self::MES);
        $suyo = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY);

        // (10.000.000 − 5,5%) ÷ 1,19 × 5% = 9.450.000 ÷ 1,19 × 5% = $397.059,
        // exactamente lo mismo que cobraría alguien de una tienda sin meta.
        $this->assertEqualsWithDelta(397_059, $suyo['comision'], 2);
    }

    public function test_a_la_restauracion_de_un_independiente_tambien(): void
    {
        $this->orden(self::HENRY, null, 10_000_000, restauracion: true, comoPago: 'tarjeta');

        $r = ComisionIndependientes::delMes(self::MES);
        $suyo = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY);

        // 9.450.000 × 5% = $472.500. El datáfono sí se quita; el IVA no.
        $this->assertEquals(472_500, $suyo['comision']);
    }

    public function test_pago_mixto_de_un_independiente(): void
    {
        $this->orden(self::HENRY, null, 10_000_000, comoPago: 'mitad');

        $r = ComisionIndependientes::delMes(self::MES);
        $suyo = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY);

        // Solo los 5.000.000 de tarjeta pagan el 5,5%: −275.000.
        // (10.000.000 − 275.000) ÷ 1,19 × 5% = $408.613
        $this->assertEqualsWithDelta(408_613, $suyo['comision'], 2);
    }

    public function test_el_almacen_que_ayudo_tambien_comisiona_sobre_lo_que_entro(): void
    {
        $this->orden(self::HENRY, null, 10_000_000, comoPago: 'tarjeta', abonaA: self::EDEN);

        $r = ComisionIndependientes::delMes(self::MES);
        $almacen = collect($r['almacenes'])->firstWhere('tienda_id', self::EDEN);

        // El almacén cobra sobre la misma base neta: $397.059.
        $this->assertEqualsWithDelta(397_059, $almacen['comision'], 2);

        // Y a su meta le entra la mitad de lo neto: 9.450.000 ÷ 2.
        $this->assertEquals(4_725_000, $almacen['suma_a_meta']);
    }

    // ─────────── FV2 sin restar el IVA ───────────

    /** Marca la orden como FV2 especial, como la deja el switch al crearla. */
    private function fv2SinIva(Orden $orden, int $numero = 9): Orden
    {
        DB::table('ordenes')->where('id', $orden->id)->update([
            'serie' => 'FV2', 'serie_numero' => $numero, 'sin_descontar_iva' => true,
        ]);

        return $orden->fresh();
    }

    public function test_fv2_de_henry_sin_restar_el_iva(): void
    {
        $this->fv2SinIva($this->orden(self::HENRY, null, 10_000_000));

        $r = ComisionIndependientes::delMes(self::MES);
        $suyo = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY);

        // 10.000.000 × 5% = $500.000, en vez de los $420.168 de siempre.
        $this->assertEquals(500_000, $suyo['comision']);
        $this->assertTrue($r['ordenes'][0]['sin_descontar_iva']);
        $this->assertEquals(500_000, $r['ordenes'][0]['paga']);
    }

    public function test_solo_la_fv2_marcada_no_resta_el_iva(): void
    {
        $this->fv2SinIva($this->orden(self::HENRY, null, 10_000_000));
        $this->orden(self::HENRY, null, 10_000_000); // otra venta, normal

        $r = ComisionIndependientes::delMes(self::MES);
        $suyo = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY);

        // $500.000 de la especial + $420.168 de la normal.
        $this->assertEqualsWithDelta(920_168, $suyo['comision'], 2);
    }

    public function test_el_almacen_que_ayudo_en_la_fv2_cobra_con_la_regla_de_siempre(): void
    {
        $this->fv2SinIva($this->orden(self::HENRY, null, 10_000_000, abonaA: self::EDEN));

        $r = ComisionIndependientes::delMes(self::MES);
        $suyo    = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY);
        $almacen = collect($r['almacenes'])->firstWhere('tienda_id', self::EDEN);

        $this->assertEquals(500_000, $suyo['comision'], 'a Henry no se le resta');
        $this->assertEqualsWithDelta(420_168, $almacen['comision'], 2, 'al almacén sí');
    }

    public function test_fv2_sin_restar_iva_de_alguien_de_tienda_sin_meta(): void
    {
        $this->fv2SinIva($this->orden(self::MANUELA, self::VIRTUAL, 10_000_000));

        $cobra = $this->loQueCobraCadaUno();

        $this->assertEquals(500_000, $cobra['Manuela']);
    }

    // ─────────── A ninguna FV2 se le quita el IVA (usuario, 2026-11-25) ───────────

    /** Una FV2 de las de siempre, sin la marca a mano. */
    private function fv2(Orden $orden, int $numero = 30): Orden
    {
        DB::table('ordenes')->where('id', $orden->id)->update(['serie' => 'FV2', 'serie_numero' => $numero]);
        ComisionController::sincronizarValorOrden($orden->fresh());

        return $orden->fresh();
    }

    /** La regla de la migración 2026_11_26_000002: ninguna FV2 resta el IVA. */
    private function ningunaFv2RestaIva(): void
    {
        if (! Schema::hasTable('comision_reglas')) {
            Schema::create('comision_reglas', function (Blueprint $t) {
                $t->id(); $t->string('clave', 50); $t->string('alcance', 10); $t->unsignedBigInteger('alcance_id')->nullable();
                $t->json('valor')->nullable(); $t->char('desde_mes', 7); $t->string('nota', 200)->nullable();
                $t->unsignedBigInteger('creado_por')->nullable(); $t->timestamps();
            });
        }
        $this->ponerRegla('iva_en_fv2', false);
    }

    public function test_en_el_pool_la_fv2_entra_sin_quitarle_el_iva(): void
    {
        $this->ningunaFv2RestaIva();
        $this->orden(self::PAOLA, self::NORTE, 38_000_000);
        $this->fv2($this->orden(self::PAOLA, self::NORTE, 4_000_000));

        // (38.000.000 + 4.000.000 × 1,19 − 40.000.000) ÷ 1,19 × 5% = $115.966
        // ÷ 3 = $38.655. Antes: (42.000.000 − 40.000.000) ÷ 1,19 × 5% ÷ 3 = $28.011.
        $this->assertEqualsWithDelta(38_655, $this->loQueCobraCadaUno()['Paola'], 2);
    }

    public function test_sin_la_regla_la_fv2_del_pool_sigue_como_antes(): void
    {
        $this->orden(self::PAOLA, self::NORTE, 38_000_000);
        $this->fv2($this->orden(self::PAOLA, self::NORTE, 4_000_000));

        $this->assertEqualsWithDelta(28_011, $this->loQueCobraCadaUno()['Paola'], 2);
    }

    public function test_la_meta_se_mide_con_lo_que_vale_la_fv2(): void
    {
        // 36.000.000 + 3.500.000 = 39.500.000: no llega a los 40 M. Sin IVA
        // la FV2 "valdría" 4.165.000 y pasaría, pero la meta es de ventas.
        $this->ningunaFv2RestaIva();
        $this->orden(self::PAOLA, self::NORTE, 36_000_000);
        $this->fv2($this->orden(self::PAOLA, self::NORTE, 3_500_000));

        $this->assertEquals(0, $this->loQueCobraCadaUno()['Paola'] ?? 0);
    }

    public function test_fv2_sin_marcar_de_alguien_de_tienda_sin_meta_va_entera(): void
    {
        $this->ningunaFv2RestaIva();
        $this->fv2($this->orden(self::MANUELA, self::VIRTUAL, 10_000_000));

        $this->assertEquals(500_000, $this->loQueCobraCadaUno()['Manuela']);
    }

    public function test_con_la_regla_el_almacen_tampoco_le_quita_el_iva_a_la_fv2(): void
    {
        $this->ningunaFv2RestaIva();
        $this->fv2($this->orden(self::HENRY, null, 10_000_000, abonaA: self::EDEN));

        $r = ComisionIndependientes::delMes(self::MES);
        $this->assertEquals(500_000, collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY)['comision']);
        $this->assertEqualsWithDelta(500_000, collect($r['almacenes'])->firstWhere('tienda_id', self::EDEN)['comision'], 2);
        $this->assertTrue($r['ordenes'][0]['sin_descontar_iva']);
    }

    public function test_la_migracion_apaga_el_iva_de_las_fv2_desde_octubre(): void
    {
        $this->ningunaFv2RestaIva();
        DB::table('comision_reglas')->delete();

        $m = require base_path('database/migrations/2026_11_26_000002_fv2_sin_quitar_el_iva.php');
        ob_start(); $m->up(); $m->up(); ob_end_clean();

        $this->assertSame(1, DB::table('comision_reglas')->where('clave', 'iva_en_fv2')->count(), 'dos veces no la repite');
        \App\Support\ReglasComision::olvidarCache();
        $this->assertTrue(\App\Support\ReglasComision::si('iva_en_fv2', '2026-09'), 'lo pagado no se mueve');
        $this->assertFalse(\App\Support\ReglasComision::si('iva_en_fv2', '2026-10'));
    }

    // ─────────── Restauración que sube un almacén ───────────

    /** Flabio: el otro independiente, para ver que el bolsón es de los dos. */
    private function conFlabio(): int
    {
        DB::table('usuarios')->insert([
            'id' => 20, 'nombre' => 'Flabio', 'rol' => 'vendedor',
            'independiente' => true, 'tienda_default_id' => null, 'created_at' => now(),
        ]);

        return 20;
    }

    public function test_la_restauracion_de_un_almacen_le_suma_a_los_independientes(): void
    {
        $flabio = $this->conFlabio();

        // Gladys, de El Edén, sube una restauración de $1.000.000.
        $this->orden(self::GLADYS, self::EDEN, 1_000_000, restauracion: true);

        $r = ComisionIndependientes::delMes(self::MES);

        // Entra al bolsón entera, y cada independiente cobra su 5%: $50.000.
        $this->assertEquals(1_000_000, $r['bolson_restauraciones']);
        $this->assertEquals(1_000_000, $r['base_restauracion_almacenes']);
        foreach ([self::HENRY, $flabio] as $quien) {
            $suyo = collect($r['independientes'])->firstWhere('vendedor_id', $quien);
            $this->assertEquals(50_000, $suyo['comision']);
            $this->assertEquals(50_000, $suyo['comision_restauraciones']);
            $this->assertEquals(0, $suyo['vendio'], 'no es venta de ninguno de ellos');
        }

        $this->assertCount(1, $r['restauraciones_almacenes']);
        $this->assertSame('Decasa Vía El Edén', $r['restauraciones_almacenes'][0]['almacen']);

        // La tienda sigue cobrando lo suyo como siempre: 5% partido en dos.
        $cobra = $this->loQueCobraCadaUno();
        $this->assertEquals(25_000, $cobra['Gladys']);
        $this->assertEquals(25_000, $cobra['Sebastián']);
    }

    public function test_es_la_misma_cuenta_que_si_henry_la_compartiera_con_el_almacen(): void
    {
        // La sube El Edén...
        $this->orden(self::GLADYS, self::EDEN, 1_000_000, restauracion: true);
        $r = ComisionIndependientes::delMes(self::MES);
        $deAlmacen = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY)['comision'];
        $tienda    = $this->loQueCobraCadaUno();

        // ...o la sube Henry compartida con El Edén.
        Comision::query()->delete();
        DB::table('pagos')->delete(); DB::table('orden_items')->delete(); DB::table('ordenes')->delete();
        $this->orden(self::HENRY, null, 1_000_000, restauracion: true, abonaA: self::EDEN);
        $r = ComisionIndependientes::delMes(self::MES);
        $deHenry     = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY)['comision'];
        $tiendaHenry = $this->loQueCobraCadaUno();

        $this->assertEquals($deHenry, $deAlmacen);
        $this->assertEquals($tiendaHenry['Gladys'], $tienda['Gladys']);
        $this->assertEquals($tiendaHenry['Sebastián'], $tienda['Sebastián']);
    }

    public function test_al_bolson_le_entra_sin_lo_del_datafono(): void
    {
        $this->orden(self::PAOLA, self::NORTE, 1_000_000, restauracion: true, comoPago: 'tarjeta');

        $r = ComisionIndependientes::delMes(self::MES);
        $suyo = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY);

        // 945.000 × 5% = $47.250, igual que si la hubiera subido él.
        $this->assertEquals(47_250, $suyo['comision_restauraciones']);
    }

    public function test_una_venta_de_almacen_no_entra_al_bolson(): void
    {
        $this->orden(self::MANUELA, self::VIRTUAL, 10_000_000);

        $r = ComisionIndependientes::delMes(self::MES);
        $suyo = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY);

        $this->assertEquals(0, $suyo['comision']);
        $this->assertEquals(0, $r['bolson_restauraciones']);
        $this->assertSame([], $r['restauraciones_almacenes']);
    }

    // La restauración también espera la mitad pagada (dueño, 2026-10-23).
    // Antes se cobraba con solo llegar la fecha.

    public function test_la_restauracion_de_almacen_espera_que_el_cliente_pague_la_mitad(): void
    {
        $orden = $this->orden(self::GLADYS, self::EDEN, 1_000_000, restauracion: true);
        $this->clienteAbono($orden, 400_000);

        $r = ComisionIndependientes::delMes(self::MES);
        $suyo = collect($r['independientes'])->firstWhere('vendedor_id', self::HENRY);
        $this->assertEquals(50_000, $suyo['comision']);
        $this->assertEquals(0, $suyo['comision_lista'], 'con el 40 % pagado todavía no se cobra');
        $this->assertEquals(50_000, $suyo['comision_pendiente']);

        // Con la mitad pagada ya entra al bolsón listo.
        $this->clienteAbono($orden, 500_000);
        $suyo = collect(ComisionIndependientes::delMes(self::MES)['independientes'])->firstWhere('vendedor_id', self::HENRY);
        $this->assertEquals(50_000, $suyo['comision_lista']);
        $this->assertEquals(0, $suyo['comision_pendiente']);
    }

    public function test_la_restauracion_de_una_tienda_espera_que_el_cliente_pague_la_mitad(): void
    {
        // El Edén: 5.000.000 × 5% ÷ 2 = 125.000 a cada uno, pero con el 10 %
        // pagado todavía no se puede cobrar.
        $orden = $this->orden(self::GLADYS, self::EDEN, 5_000_000, restauracion: true);
        $this->clienteAbono($orden, 500_000);
        ComisionController::sincronizarValorOrden($orden->fresh());

        $listo = $this->loQueEstaListo();
        $this->assertArrayNotHasKey('Gladys', $listo);
        $this->assertArrayNotHasKey('Sebastián', $listo);

        $this->clienteAbono($orden, 2_500_000);
        $listo = $this->loQueEstaListo();
        $this->assertEquals(125_000, $listo['Gladys'] ?? 0);
        $this->assertEquals(125_000, $listo['Sebastián'] ?? 0);
    }

    public function test_una_venta_sin_la_mitad_sigue_sin_estar_lista(): void
    {
        // La regla de la mitad, igual para ventas y restauraciones.
        $orden = $this->orden(self::MANUELA, self::VIRTUAL, 10_000_000);
        $this->clienteAbono($orden, 1_000_000);
        ComisionController::sincronizarValorOrden($orden->fresh());

        $this->assertArrayNotHasKey('Manuela', $this->loQueEstaListo());
    }

    // ─────────── Las cuentas de toda la tienda ───────────

    /**
     * Lo que se ve en "Toda la tienda": la suma del equipo sin repetir, con
     * el datáfono restado y solo lo que tiene la mitad pagada para la meta.
     */
    public function test_la_tienda_suma_lo_de_todos_con_el_valor_real(): void
    {
        $this->orden(self::PAOLA, self::NORTE, 40_000_000);
        $this->orden(self::MARTA, self::NORTE, 20_000_000, comoPago: 'tarjeta');
        $sinMitad = $this->orden(self::MARTA, self::NORTE, 10_000_000);
        $this->clienteAbono($sinMitad, 2_000_000);
        ComisionController::sincronizarValorOrden($sinMitad->fresh());

        $this->llamar('cargarTotales');
        $this->llamar('asegurarPartesDePool', self::MES);
        [$metas, $totTienda, $totVendedor] = $this->llamar('cargarTotales');
        $pools = $this->llamar('cargarPoolsTrimestrales', $metas, $totTienda, false);

        $items = Comision::with('orden.pagos', 'tienda')->where('tienda_id', self::NORTE)->get()
            ->map(fn ($c) => $this->llamar('enriquecer', $c, $metas, $totTienda, $totVendedor, $pools, \Carbon\Carbon::parse('2026-09-25')));

        $t = $this->llamar('resumirTienda', $items);

        $this->assertEquals(70_000_000, $t['vendido']);
        $this->assertEquals(20_000_000, $t['tarjeta']);
        $this->assertEquals(1_100_000, $t['datafono']);          // 20.000.000 × 5,5%
        $this->assertEquals(68_900_000, $t['valor_real']);
        $this->assertEquals(3, $t['ordenes']);

        // A la meta solo va lo que tiene la mitad pagada, ya sin datáfono.
        $this->assertEquals(58_900_000, $t['pool']['ventas_cuentan']);
        $this->assertEquals(10_000_000, $t['pool']['sin_mitad']);
        $this->assertEquals(40_000_000, $t['pool']['meta']);
        // (58.900.000 − 40.000.000) ÷ 1,19 × 5%
        $this->assertEqualsWithDelta(794_118, $t['pool']['pool'], 1);
        $this->assertEquals(3, $t['pool']['integrantes']);
        // Entre los tres se llevan el pool entero, ni más ni menos.
        $this->assertEqualsWithDelta(794_118, $t['comision'], 3);

        // Orden por orden, para cuadrar contra el módulo de Órdenes.
        $this->assertCount(3, $t['detalle']);
        $noCuenta = collect($t['detalle'])->where('cuenta', false)->values();
        $this->assertCount(1, $noCuenta);
        $this->assertEquals($sinMitad->id, $noCuenta[0]['orden_id']);
        $this->assertEquals(20, $noCuenta[0]['pct_pagado']);
        $conTarjeta = collect($t['detalle'])->firstWhere('valor_orden', 20_000_000);
        $this->assertEquals(18_900_000, $conTarjeta['valor_real']);
        $this->assertEquals('venta_tienda', $conTarjeta['por_que']);
    }

    // ─────────── Restauración de un independiente compartida con una persona ───────────
    //
    // Usuario, 2026-11-24: "se hace una restauración de 2 millones y la sube
    // Henry, le toca a Henry 5%, a Flavio 5%, y si la comparte con un vendedor
    // sin tienda, ese vendedor también se lleva el 5%".

    private const FERIA = 4, FLABIO = 10, DANIELA = 11;

    /** Flabio (independiente), Daniela (supervisora sin tienda), la sede de independientes y, si se pide, la regla. */
    private function conRestauracionCompartida(?string $regla = 'cinco_cada_uno'): void
    {
        DB::table('tiendas')->insert(['id' => self::FERIA, 'nombre' => 'Feria', 'activa' => true, 'comisiones_compartidas' => false]);
        DB::table('usuarios')->insert([
            ['id' => self::FLABIO, 'nombre' => 'Flabio', 'rol' => 'vendedor', 'independiente' => true, 'tienda_default_id' => self::FERIA, 'created_at' => now()],
            ['id' => self::DANIELA, 'nombre' => 'Daniela', 'rol' => 'supervisor', 'independiente' => false, 'tienda_default_id' => null, 'created_at' => now()],
        ]);
        DB::table('usuarios')->where('id', self::HENRY)->update(['tienda_default_id' => self::FERIA]);
        ComisionIndependientes::olvidarCache();

        if (! Schema::hasTable('comision_reglas')) {
            Schema::create('comision_reglas', function (Blueprint $t) {
                $t->id(); $t->string('clave', 50); $t->string('alcance', 10); $t->unsignedBigInteger('alcance_id')->nullable();
                $t->json('valor')->nullable(); $t->char('desde_mes', 7); $t->string('nota', 200)->nullable();
                $t->unsignedBigInteger('creado_por')->nullable(); $t->timestamps();
            });
        }
        if ($regla) $this->ponerRegla('restauracion_compartida_persona', $regla);
    }

    private function ponerRegla(string $clave, mixed $valor, string $alcance = 'general', ?int $id = null): void
    {
        DB::table('comision_reglas')->insert([
            'clave' => $clave, 'alcance' => $alcance, 'alcance_id' => $id, 'valor' => json_encode($valor),
            'desde_mes' => self::MES, 'created_at' => now(), 'updated_at' => now(),
        ]);
        \App\Support\ReglasComision::olvidarCache();
        ComisionController::olvidarRestauracionesCompartidas();
    }

    /** [nombre => lo que cobra] de los independientes ese mes. */
    private function independientes(): array
    {
        return collect(ComisionIndependientes::delMes(self::MES)['independientes'])
            ->mapWithKeys(fn ($i) => [$i['nombre'] => $i['comision']])->all();
    }

    public function test_restauracion_compartida_con_una_supervisora_sin_tienda_es_5_para_cada_uno(): void
    {
        $this->conRestauracionCompartida();
        $this->orden(self::HENRY, self::FERIA, 2_000_000, restauracion: true, covendedor: self::DANIELA);

        // El bolsón la recibe entera: 2.000.000 × 5% para Henry y para Flabio.
        $this->assertEquals(['Henry' => 100_000, 'Flabio' => 100_000], $this->independientes());

        // Y Daniela, que antes no cobraba nada (no tiene tienda), su 5% de la entera.
        $fila = Comision::where('vendedor_id', self::DANIELA)->sole();
        $this->assertSame(ComisionController::ORIGEN_RESTAURACION_COMPARTIDA, $fila->origen);
        $this->assertEquals(2_000_000, (float) $fila->valor_orden);
        $this->assertEquals(self::FERIA, (int) $fila->tienda_id, 'sin tienda, queda con la de la orden');
        $this->assertEquals(100_000, $this->loQueCobraCadaUno()['Daniela']);
    }

    public function test_compartida_con_alguien_de_tienda_el_5_es_solo_suyo_y_no_le_suma_a_la_meta(): void
    {
        $this->conRestauracionCompartida();
        // El Edén vende justo la meta: sin la restauración no hay pool.
        $this->orden(self::SEBASTIAN, self::EDEN, 20_000_000);
        $this->orden(self::HENRY, self::FERIA, 2_000_000, restauracion: true, covendedor: self::GLADYS);

        $this->assertEquals(['Henry' => 100_000, 'Flabio' => 100_000], $this->independientes());

        $cobra = $this->loQueCobraCadaUno();
        // Gladys: 5% de la restauración entera, para ella sola (no se parte con Sebastián).
        $this->assertEquals(100_000, $cobra['Gladys']);
        // Y no empuja la meta de El Edén: sigue sin pool.
        $this->assertEquals(0, $cobra['Sebastián'] ?? 0);
    }

    public function test_compartida_con_flabio_no_se_le_paga_dos_veces(): void
    {
        $this->conRestauracionCompartida();
        $this->orden(self::HENRY, self::FERIA, 2_000_000, restauracion: true, covendedor: self::FLABIO);

        // Flabio ya cobra del bolsón entero: nada aparte.
        $this->assertEquals(['Henry' => 100_000, 'Flabio' => 100_000], $this->independientes());
        $this->assertFalse(Comision::where('origen', ComisionController::ORIGEN_RESTAURACION_COMPARTIDA)->exists());
    }

    public function test_el_porcentaje_del_companero_se_cambia_en_reglas(): void
    {
        $this->conRestauracionCompartida();
        $this->ponerRegla('pct_restauracion_compartida_persona', 0.03, 'usuario', self::DANIELA);
        $this->orden(self::HENRY, self::FERIA, 2_000_000, restauracion: true, covendedor: self::DANIELA);

        $this->assertEquals(60_000, $this->loQueCobraCadaUno()['Daniela']);
    }

    public function test_con_la_regla_de_antes_se_parte_por_la_mitad(): void
    {
        $this->conRestauracionCompartida(null);
        $this->orden(self::HENRY, self::FERIA, 2_000_000, restauracion: true, covendedor: self::GLADYS);

        // Lo de siempre: al bolsón la mitad y Gladys el 5% de la otra mitad.
        $this->assertEquals(['Henry' => 50_000, 'Flabio' => 50_000], $this->independientes());
        $this->assertEquals(50_000, $this->loQueCobraCadaUno()['Gladys']);
        $this->assertFalse(Comision::where('origen', ComisionController::ORIGEN_RESTAURACION_COMPARTIDA)->exists());
    }

    public function test_al_prender_y_apagar_la_regla_el_renglon_se_pone_al_dia(): void
    {
        $this->conRestauracionCompartida(null);
        $orden = $this->orden(self::HENRY, self::FERIA, 2_000_000, restauracion: true, covendedor: self::GLADYS);

        $this->ponerRegla('restauracion_compartida_persona', 'cinco_cada_uno');
        ComisionController::sincronizarValorOrden($orden->fresh());
        $fila = Comision::where('vendedor_id', self::GLADYS)->sole();
        $this->assertSame(ComisionController::ORIGEN_RESTAURACION_COMPARTIDA, $fila->origen);
        $this->assertEquals(2_000_000, (float) $fila->valor_orden);

        DB::table('comision_reglas')->update(['valor' => json_encode('mitad')]);
        \App\Support\ReglasComision::olvidarCache();
        ComisionController::sincronizarValorOrden($orden->fresh());
        $fila = Comision::where('vendedor_id', self::GLADYS)->sole();
        $this->assertSame('venta', $fila->origen);
        $this->assertEquals(1_000_000, (float) $fila->valor_orden);
    }

    public function test_lo_ya_pagado_no_se_mueve(): void
    {
        $this->conRestauracionCompartida(null);
        $orden = $this->orden(self::HENRY, self::FERIA, 2_000_000, restauracion: true, covendedor: self::GLADYS);
        Comision::where('vendedor_id', self::GLADYS)->update(['estado' => 'pagada', 'monto_comision' => 50_000]);

        $this->ponerRegla('restauracion_compartida_persona', 'cinco_cada_uno');
        ComisionController::sincronizarValorOrden($orden->fresh());

        // Lo pagado se queda como se pagó (la mitad)...
        $pagada = Comision::where('vendedor_id', self::GLADYS)->where('estado', 'pagada')->sole();
        $this->assertSame('venta', $pagada->origen);
        $this->assertEquals(1_000_000, (float) $pagada->valor_orden);
        $this->assertEquals(50_000, (float) $pagada->monto_comision);
        // ...y lo que falta para la restauración entera va en un renglón de
        // restauración compartida (solo suyo, sin meta), no como venta de su tienda.
        $falta = Comision::where('vendedor_id', self::GLADYS)->where('estado', '!=', 'pagada')->sole();
        $this->assertSame(ComisionController::ORIGEN_RESTAURACION_COMPARTIDA, $falta->origen);
        $this->assertEquals(1_000_000, (float) $falta->valor_orden);

        // Volver a sincronizar no abre otra diferencia encima.
        ComisionController::sincronizarValorOrden($orden->fresh());
        $this->assertSame(2, Comision::where('vendedor_id', self::GLADYS)->count());

        // Entre lo pagado y lo que falta: su 5% de la restauración entera.
        $this->assertEquals(100_000, $this->loQueCobraCadaUno()['Gladys']);
    }

    public function test_la_segunda_migracion_la_lleva_a_agosto_y_pone_al_dia_lo_pagado(): void
    {
        $this->conRestauracionCompartida(null);
        $orden = $this->orden(self::HENRY, self::FERIA, 2_000_000, restauracion: true, covendedor: self::DANIELA);
        // Agosto ya se pagó con la regla de antes: Henry su parte del bolsón y Daniela nada (sin tienda).
        Comision::where('orden_id', $orden->id)->update(['estado' => 'pagada', 'monto_comision' => 0]);
        $this->assertFalse(Comision::where('vendedor_id', self::DANIELA)->exists());

        foreach (['2026_11_25_000001_restauracion_compartida_con_persona', '2026_11_25_000002_restauracion_compartida_desde_agosto'] as $m) {
            $mig = require base_path("database/migrations/{$m}.php");
            ob_start(); $mig->up(); ob_end_clean();
        }

        $this->assertSame('2026-08', DB::table('comision_reglas')->where('clave', 'restauracion_compartida_persona')->value('desde_mes'));
        $this->assertSame(1, DB::table('comision_reglas')->where('clave', 'restauracion_compartida_persona')->count());
        // El bolsón de agosto recibe la entera y Daniela tiene su 5% por cobrar.
        $this->assertEquals(['Henry' => 100_000, 'Flabio' => 100_000], $this->independientes());
        $this->assertEquals(100_000, $this->loQueCobraCadaUno()['Daniela']);
        // Lo pagado de Henry no se movió.
        $this->assertSame('pagada', Comision::where('vendedor_id', self::HENRY)->value('estado'));
    }

    public function test_la_migracion_prende_la_regla_desde_noviembre_una_sola_vez(): void
    {
        $this->conRestauracionCompartida(null);
        $m = require base_path('database/migrations/2026_11_25_000001_restauracion_compartida_con_persona.php');
        ob_start(); $m->up(); $m->up(); $salida = ob_get_clean();

        $this->assertSame(1, DB::table('comision_reglas')->where('clave', 'restauracion_compartida_persona')->count());
        $this->assertSame('cinco_cada_uno', \App\Support\ReglasComision::valor('restauracion_compartida_persona', '2026-11'));
        $this->assertSame('mitad', \App\Support\ReglasComision::valor('restauracion_compartida_persona', '2026-10'));
        $this->assertStringContainsString('Ya había', $salida);
    }

    // ─────────── Lo del equipo que todavía no cuenta ───────────

    /*
     * Cada persona ve lo del equipo que todavía no cuenta y cuánto le va a
     * sumar. La #4440 de Gladys, sin la mitad pagada, no le salía a Sebastián
     * aunque les sube la bonificación a los dos (2026-12-26).
     */

    private function venta(int $vendedor, float $valor, float $pagado, ?int $abonaA = null, ?int $tienda = self::EDEN): int
    {
        $orden = \App\Models\Orden::create([
            'tienda_id' => $tienda, 'vendedor_id' => $vendedor, 'estado' => 'pendiente_anticipo',
            'valor_total' => $valor, 'tienda_abonada_id' => $abonaA,
        ]);
        DB::table('ordenes')->where('id', $orden->id)->update(['created_at' => self::MES . '-15 15:00:00']);
        DB::table('orden_items')->insert(['orden_id' => $orden->id, 'es_restauracion' => false, 'precio_unitario' => $valor]);
        if ($pagado > 0) {
            DB::table('pagos')->insert(['orden_id' => $orden->id, 'monto' => $pagado, 'metodo' => 'efectivo', 'created_at' => now()]);
        }
        ComisionController::crearParaOrden($orden->fresh());
        ComisionController::sincronizarValorOrden($orden->fresh());

        return $orden->id;
    }

    private function tarjeta(int $vendedor, int $tienda = self::EDEN): array
    {
        return app(ComisionController::class)->resumenDelMes(self::MES)
            ->first(fn ($t) => $t['vendedor_id'] === $vendedor && $t['tienda_id'] === $tienda);
    }

    public function test_el_companero_ve_la_venta_que_todavia_no_cuenta_y_cuanto_le_suma(): void
    {
        $this->venta(self::SEBASTIAN, 30_000_000, 30_000_000);
        // Le faltan $60.000 para la mitad.
        $falta = $this->venta(self::GLADYS, 3_280_000, 1_580_000);

        $sebastian = $this->tarjeta(self::SEBASTIAN);
        $this->assertCount(1, $sebastian['ordenes_equipo']);
        $this->assertSame($falta, (int) $sebastian['ordenes_equipo'][0]['orden_id']);
        $this->assertSame('Gladys', $sebastian['ordenes_equipo'][0]['vendedor_nombre']);
        // 3.280.000 ÷ 1,19 × 5 % entre los dos.
        $this->assertSame(68_908, $sebastian['ordenes_equipo'][0]['le_suma']);
        $this->assertSame(68_908, $sebastian['falta_por_entrar']['le_suma']);

        // A Gladys le sale como suya, con la misma cifra y sin repetirse.
        $gladys = $this->tarjeta(self::GLADYS);
        $this->assertSame([], $gladys['ordenes_equipo']);
        $this->assertSame(68_908, collect($gladys['ordenes'])->firstWhere('orden_id', $falta)['le_suma']);
    }

    public function test_lo_que_dice_que_suma_es_lo_que_suma_cuando_paga_la_mitad(): void
    {
        $this->venta(self::SEBASTIAN, 30_000_000, 30_000_000);
        $falta = $this->venta(self::GLADYS, 3_280_000, 1_580_000);

        $total = fn () => collect($this->tarjeta(self::SEBASTIAN)['ordenes'])->sum('monto_comision');
        $antes   = $total();
        $anuncia = $this->tarjeta(self::SEBASTIAN)['falta_por_entrar']['le_suma'];

        DB::table('pagos')->insert(['orden_id' => $falta, 'monto' => 60_000, 'metodo' => 'efectivo', 'created_at' => now()]);

        $this->assertEqualsWithDelta($antes + $anuncia, $total(), 2);
        $this->assertArrayNotHasKey('ordenes_equipo', $this->tarjeta(self::SEBASTIAN));
    }

    public function test_sin_llegar_a_la_meta_dos_juntas_si_alcanzan(): void
    {
        $this->venta(self::SEBASTIAN, 18_000_000, 18_000_000);
        $this->venta(self::GLADYS, 1_500_000, 0);
        $this->venta(self::GLADYS, 1_500_000, 0);

        $sebastian = $this->tarjeta(self::SEBASTIAN);
        // Ninguna sola llega a los $20 M; con las dos, el pool es de $1 M.
        $this->assertSame([0, 0], array_column($sebastian['ordenes_equipo'], 'le_suma'));
        $this->assertSame((int) round(1_000_000 / 1.19 * 0.05 / 2), $sebastian['falta_por_entrar']['le_suma']);
        $this->assertSame(0, $sebastian['falta_por_entrar']['falta_meta']);
    }

    public function test_tambien_sale_lo_que_compartieron_con_la_tienda(): void
    {
        $this->venta(self::SEBASTIAN, 30_000_000, 30_000_000);
        $compartida = $this->venta(self::PAOLA, 4_000_000, 0, self::EDEN, self::NORTE);

        $sebastian = $this->tarjeta(self::SEBASTIAN);
        $fila = collect($sebastian['ordenes_equipo'])->firstWhere('orden_id', $compartida);
        $this->assertTrue($fila['compartida']);
        $this->assertEquals(2_000_000, $fila['suma_a_ventas']);
        $this->assertSame((int) round(2_000_000 / 1.19 * 0.05 / 2), $fila['le_suma']);
    }

    // ─────────── Las órdenes de toda la tienda en cada persona ───────────

    /*
     * En Listas cada uno veía solo sus ventas, con su parte de la tienda entera
     * repartida entre ellas: sumándolas no daba nada reconocible (usuario,
     * 2026-12-30). Ahora cada uno ve las de la tienda y suman lo que gana.
     */

    private function bloqueDeListas(int $vendedor, int $tienda = self::EDEN): array
    {
        $datos = app(ComisionController::class)->loQueHayPorPagar(self::MES, true);

        return collect(collect($datos['personas'])->firstWhere('vendedor_id', $vendedor)['bloques'])
            ->firstWhere('tienda_id', $tienda);
    }

    /** Las órdenes suman la parte, y la parte más lo que va aparte da lo del mes. */
    private function assertLaCuentaCierra(array $b): array
    {
        $c      = $b['cuentas_tienda'][0];
        $aparte = collect($b['ordenes_listas'])->whereNotIn('forma_pago', ['pool', 'parte_pool'])->sum('monto_comision');

        $this->assertEquals($c['parte'], array_sum(array_column($c['ordenes'], 'aporte')));
        $this->assertEquals($c['ventas'], round(array_sum(array_column($c['ordenes'], 'valor'))));
        $this->assertEquals($c['por_pagar'], $c['parte'] - $c['ya_pagado'] - $c['espera']);
        $this->assertEquals($b['lista'], $c['por_pagar'] + $aparte);

        return $c;
    }

    public function test_cada_uno_ve_todas_las_de_la_tienda_y_suman_lo_que_gana(): void
    {
        // Gladys vendió tres, Sebastián una sola, y los dos ganan lo mismo.
        $deGladys = [$this->venta(self::GLADYS, 9_000_000, 9_000_000), $this->venta(self::GLADYS, 7_000_000, 7_000_000), $this->venta(self::GLADYS, 5_000_000, 5_000_000)];
        $deSebas  = $this->venta(self::SEBASTIAN, 4_000_001, 4_000_001);
        $sinMitad = $this->venta(self::GLADYS, 3_000_000, 100_000);

        $sebas  = $this->bloqueDeListas(self::SEBASTIAN);
        $gladys = $this->bloqueDeListas(self::GLADYS);
        $cs = $this->assertLaCuentaCierra($sebas);
        $cg = $this->assertLaCuentaCierra($gladys);

        // (25.000.001 − 20.000.000 de meta) ÷ 1,19 × 5 % entre los dos.
        $this->assertEquals(105_042, $sebas['lista']);
        $this->assertEquals($sebas['lista'], $gladys['lista']);

        // Las mismas cuatro, con el mismo aporte; la que no tiene la mitad no está.
        $this->assertSame(array_column($cs['ordenes'], 'orden_id'), array_column($cg['ordenes'], 'orden_id'));
        $this->assertSame(array_column($cs['ordenes'], 'aporte'), array_column($cg['ordenes'], 'aporte'));
        $this->assertEqualsCanonicalizing([...$deGladys, $deSebas], array_column($cs['ordenes'], 'orden_id'));
        $this->assertNotContains($sinMitad, array_column($cs['ordenes'], 'orden_id'));

        // Cada una dice si es suya o de quién.
        $por = collect($cs['ordenes'])->keyBy('orden_id');
        $this->assertTrue($por[$deSebas]['es_suya']);
        $this->assertSame([], $por[$deSebas]['de']);
        $this->assertFalse($por[$deGladys[0]]['es_suya']);
        $this->assertSame(['Gladys'], $por[$deGladys[0]]['de']);
        $this->assertTrue(collect($cg['ordenes'])->firstWhere('orden_id', $deGladys[0])['es_suya']);
    }

    public function test_quien_no_vendio_tambien_ve_las_de_sus_companeros(): void
    {
        $this->venta(self::GLADYS, 30_000_000, 30_000_000);

        $c = $this->assertLaCuentaCierra($this->bloqueDeListas(self::SEBASTIAN));
        $this->assertCount(1, $c['ordenes']);
        $this->assertSame(['Gladys'], $c['ordenes'][0]['de']);
    }

    public function test_entran_la_compartida_con_la_tienda_y_la_compartida_entre_los_dos_una_vez(): void
    {
        $this->venta(self::GLADYS, 20_000_000, 20_000_000);
        $deFuera = $this->venta(self::PAOLA, 4_000_000, 4_000_000, self::EDEN, self::NORTE);
        $entre   = $this->orden(self::GLADYS, self::EDEN, 6_000_000, covendedor: self::SEBASTIAN);
        $resta   = $this->orden(self::GLADYS, self::EDEN, 1_000_000, restauracion: true);

        $b = $this->bloqueDeListas(self::SEBASTIAN);
        $c = $this->assertLaCuentaCierra($b);
        $por = collect($c['ordenes'])->keyBy('orden_id');

        $this->assertTrue($por[$deFuera]['con_la_tienda']);
        $this->assertSame(['Paola'], $por[$deFuera]['de']);
        $this->assertEquals(2_000_000, $por[$deFuera]['valor']);

        $this->assertCount(1, collect($c['ordenes'])->where('orden_id', $entre->id));
        $this->assertTrue($por[$entre->id]['es_suya']);
        $this->assertSame(['Gladys'], $por[$entre->id]['de']);
        $this->assertEquals(6_000_000, $por[$entre->id]['valor']);

        // La restauración va aparte, y dice que la vendió Gladys.
        $this->assertFalse($por->has($resta->id));
        $aparte = collect($b['ordenes_listas'])->firstWhere('orden_id', $resta->id);
        $this->assertSame('Gladys', $aparte['vendio'][0]['nombre']);
    }
}
