<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * El Tablero de Reportes (TableroDireccion). Nació como los números del Inicio
 * (2026-12-22); el 2026-12-23 el usuario los pasó a Reportes: solo quien ve
 * Reportes, y cada número dice lo mismo que su módulo (vendido como
 * Estadísticas, cobrado como Reportes, atrasadas como Órdenes, meta como
 * Bonificaciones).
 */
class TableroDireccionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 22 de diciembre, 3 p. m. en Bogotá.
        Carbon::setTestNow(Carbon::parse('2026-12-22 15:00', 'America/Bogota'));

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true); $t->boolean('independiente')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->boolean('gestiona_produccion')->default(false);
            $t->boolean('acceso_produccion')->default(false); $t->boolean('acceso_despacho')->default(false);
            $t->boolean('acceso_nueva_orden')->default(true); $t->boolean('acceso_cotizaciones')->default(true);
            $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->date('cerrada_at')->nullable(); });
        Schema::create('clientes', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->string('telefono')->nullable(); $t->timestamps(); });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->string('estado')->default('pendiente_anticipo'); $t->unsignedBigInteger('cliente_id')->nullable();
            $t->unsignedBigInteger('tienda_id')->nullable(); $t->unsignedBigInteger('vendedor_id')->nullable();
            $t->unsignedBigInteger('covendedor_id')->nullable(); $t->unsignedBigInteger('tienda_abonada_id')->nullable();
            $t->decimal('valor_total', 15, 2)->default(0); $t->decimal('costo_envio', 15, 2)->default(0);
            $t->string('serie')->nullable(); $t->unsignedInteger('serie_numero')->nullable();
            $t->unsignedInteger('numero_orden')->nullable(); $t->unsignedInteger('numero_anulado')->nullable();
            $t->unsignedInteger('cotizacion_numero')->nullable(); $t->string('cotizacion_estado')->nullable();
            $t->date('cotizacion_valida_hasta')->nullable(); $t->boolean('recoge_en_tienda')->default(false);
            $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('producto_id')->nullable();
            $t->integer('cantidad')->default(1); $t->integer('cantidad_entregada')->default(0);
            $t->decimal('precio_unitario', 15, 2)->default(0); $t->boolean('es_restauracion')->default(false);
            $t->date('devuelto_en')->nullable(); $t->date('fecha_entrega_prom')->nullable(); $t->timestamps();
        });
        Schema::create('pagos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->decimal('monto', 15, 2); $t->string('tipo')->default('abono');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('metas_tienda', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->char('mes', 7); $t->decimal('meta', 15, 2);
            $t->unsignedInteger('divisor_asesores')->nullable(); $t->timestamps();
        });
        Schema::create('produccion', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_item_id')->nullable(); $t->date('fecha_compromiso')->nullable();
            $t->string('estado')->default('pendiente');
        });
        Schema::create('produccion_pasos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('produccion_id'); $t->string('tipo_proceso'); $t->string('estado')->default('pendiente');
        });
        Schema::create('tipos_proceso', function (Blueprint $t) { $t->id(); $t->string('clave'); $t->string('nombre'); });
        Schema::create('proceso_trabajadores', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tipo_proceso_id'); $t->unsignedBigInteger('usuario_id'); $t->string('linea')->nullable();
        });
        Schema::create('despachos', function (Blueprint $t) {
            $t->id(); $t->date('fecha_despacho'); $t->string('estado')->default('asignado'); $t->timestamps();
        });
        Schema::create('devoluciones', function (Blueprint $t) { $t->id(); $t->string('estado')->default('pendiente'); $t->timestamps(); });
        $this->completarEsquemaDeEntregas();

        DB::table('tiendas')->insert([['id' => 1, 'nombre' => 'El Edén'], ['id' => 2, 'nombre' => 'Norte']]);
        DB::table('clientes')->insert(['id' => 1, 'nombre' => 'Cliente']);
        DB::table('metas_tienda')->insert([
            ['tienda_id' => 1, 'mes' => '2026-12', 'meta' => 40000000],
            ['tienda_id' => 2, 'mes' => '2026-12', 'meta' => 30000000],
        ]);
        // El avance de las metas es la cuenta de Bonificaciones: aquí se pone a mano.
        Cache::put('inicio:avance-metas:2026-12', [
            '1_2026-12' => ['cuenta' => 10000000, 'vendido' => 12000000],
            '2_2026-12' => ['cuenta' => 31000000, 'vendido' => 31000000],
        ], 300);

        // El Edén: venta de hoy $5.000.000 + flete $100.000, pagó $2.000.000 hoy.
        $this->orden(1, 1, 5100000, '2026-12-22 10:00', costoEnvio: 100000, pagos: [[2000000, '2026-12-22 11:00']]);
        // El Edén: del 5, $3.000.000, pagada, con un producto prometido para el 20 que no ha salido (atrasada).
        $this->orden(2, 1, 3000000, '2026-12-05 10:00', pagos: [[3000000, '2026-12-05 10:00']], prometido: '2026-12-20');
        // Norte: del 10, $4.000.000, debe $1.000.000; prometida para el 26 (esta semana).
        $this->orden(3, 2, 4000000, '2026-12-10 10:00', pagos: [[3000000, '2026-12-10 10:00']], prometido: '2026-12-26');
        // Cancelada hoy en El Edén: no es venta, pero su anticipo sí entró.
        $this->orden(4, 1, 2000000, '2026-12-22 09:00', estado: 'cancelado', pagos: [[500000, '2026-12-22 09:00']]);
        // Del mes pasado: no cuenta en este mes.
        $this->orden(5, 2, 9000000, '2026-11-28 10:00', estado: 'entregado', pagos: [[9000000, '2026-11-28 10:00']]);
        // Lista para entregar y en camino.
        $this->orden(6, 2, 1000000, '2026-12-01 10:00', estado: 'listo_entrega', pagos: [[1000000, '2026-12-01 10:00']]);
        DB::table('ordenes')->where('id', 3)->update(['estado' => 'en_camino']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function orden(int $id, int $tienda, float $valor, string $creada, string $estado = 'pendiente_anticipo',
        float $costoEnvio = 0, array $pagos = [], ?string $prometido = null, ?int $vendedor = null): void
    {
        $utc = Carbon::parse($creada, 'America/Bogota')->utc();
        DB::table('ordenes')->insert([
            'id' => $id, 'estado' => $estado, 'cliente_id' => 1, 'tienda_id' => $tienda, 'vendedor_id' => $vendedor,
            'valor_total' => $valor, 'costo_envio' => $costoEnvio, 'numero_orden' => 4000 + $id,
            'created_at' => $utc, 'updated_at' => $utc,
        ]);
        DB::table('orden_items')->insert([
            'orden_id' => $id, 'producto_id' => 1, 'cantidad' => 1, 'precio_unitario' => $valor - $costoEnvio,
            'cantidad_entregada' => $estado === 'entregado' ? 1 : 0, 'fecha_entrega_prom' => $prometido,
        ]);
        foreach ($pagos as [$monto, $cuando]) {
            DB::table('pagos')->insert(['orden_id' => $id, 'monto' => $monto, 'created_at' => Carbon::parse($cuando, 'America/Bogota')->utc()]);
        }
    }

    private function usuario(string $rol, array $extra = []): Usuario
    {
        // Como en la base: el supervisor trae Despacho; quien no vende no trae los módulos de venta.
        $base = match ($rol) {
            'supervisor' => ['acceso_despacho' => true, 'acceso_produccion' => true],
            'vendedor'   => [],
            default      => ['acceso_nueva_orden' => false, 'acceso_cotizaciones' => false],
        };
        return Usuario::forceCreate(['nombre' => ucfirst($rol), 'rol' => $rol, 'activo' => true] + $extra + $base);
    }

    private function indicadores(Usuario $u): array
    {
        return $this->actingAs($u)->getJson('/api/reportes/tablero')->assertOk()->json();
    }

    /** [clave_seccion => [clave_tarjeta => tarjeta]] */
    private function porClave(array $r): array
    {
        $out = [];
        foreach ($r['secciones'] as $s) {
            foreach ($s['tarjetas'] as $t) $out[$s['clave']][$t['clave']] = $t;
        }
        return $out;
    }

    public function test_la_supervisora_ve_el_negocio_con_las_cuentas_de_cada_modulo(): void
    {
        $c = $this->porClave($this->indicadores($this->usuario('supervisor')));

        // Vendido: hoy la #1 sin el flete; el mes además la #2, #3 y #6. Ni la cancelada ni la de noviembre.
        $this->assertEquals(5000000 + 3000000 + 4000000 + 1000000, $c['negocio']['vendido']['valor']);
        $this->assertStringContainsString('Hoy $5.000.000', $c['negocio']['vendido']['detalle']);
        // Cobrado: por fecha del pago; el anticipo de la cancelada entró hoy.
        $this->assertEquals(2000000 + 3000000 + 3000000 + 500000 + 1000000, $c['negocio']['cobrado']['valor']);
        $this->assertStringContainsString('Hoy $2.500.000', $c['negocio']['cobrado']['detalle']);
        // Por cobrar: #1 debe $3.100.000 y #3 $1.000.000 (Cartera).
        $this->assertEquals(4100000, $c['negocio']['por_cobrar']['valor']);
        // Atrasadas: solo la #2.
        $this->assertSame(1, $c['negocio']['atrasadas']['valor']);
        $this->assertSame('peligro', $c['negocio']['atrasadas']['tono']);

        // Metas: lo que cuenta (50 % pagado) contra la meta, como Bonificaciones.
        $this->assertEquals(10000000, $c['metas']['meta_1']['valor']);
        $this->assertEquals(25.0, $c['metas']['meta_1']['pct']);
        $this->assertStringContainsString('$2.000.000 sin la mitad pagada', $c['metas']['meta_1']['detalle']);
        $this->assertSame('bien', $c['metas']['meta_2']['tono']);

        // Despacho y taller también los ve.
        $this->assertSame(1, $c['despacho']['listas']['valor']);
        $this->assertArrayHasKey('taller', $c);
    }

    public function test_el_inicio_ya_no_trae_numeros_y_el_vendedor_no_ve_el_tablero(): void
    {
        $gladys = $this->usuario('vendedor', ['tienda_default_id' => 1]);
        $this->actingAs($gladys)->getJson('/api/inicio/indicadores')->assertOk()->assertJsonPath('secciones', []);
        $this->actingAs($gladys)->getJson('/api/reportes/tablero')->assertForbidden();
        $this->actingAs($this->usuario('supervisor'))->getJson('/api/inicio/indicadores')->assertOk()->assertJsonPath('secciones', []);
    }

    public function test_el_taller_ve_sus_piezas_y_el_paso_mas_cargado(): void
    {
        DB::table('tipos_proceso')->insert([['clave' => 'tapiceria', 'nombre' => 'Tapicería'], ['clave' => 'lijado', 'nombre' => 'Lijado']]);
        $p = fn (string $estado, ?string $fecha) => DB::table('produccion')->insertGetId(['estado' => $estado, 'fecha_compromiso' => $fecha]);
        $a = $p('en_proceso', '2026-12-18');   // atrasada por fecha
        $b = $p('retrasado', null);            // marcada retrasada
        $c = $p('pendiente', '2026-12-24');    // sin arrancar, pronto
        $d = $p('en_proceso', '2027-01-10');
        $p('listo', '2026-12-01');             // ya salió del taller: no cuenta
        foreach ([[$a, 'tapiceria'], [$b, 'tapiceria'], [$d, 'lijado']] as [$id, $paso]) {
            DB::table('produccion_pasos')->insert(['produccion_id' => $id, 'tipo_proceso' => $paso, 'estado' => 'en_proceso']);
        }

        $s = $this->porClave($this->indicadores($this->usuario('supervisor')));

        $this->assertSame(2, $s['taller']['piezas_atrasadas']['valor']);
        $this->assertStringContainsString('De 4 en el taller', $s['taller']['piezas_atrasadas']['detalle']);
        $this->assertSame(1, $s['taller']['sin_arrancar']['valor']);
        $this->assertSame(2, $s['taller']['cuello']['valor']);
        $this->assertStringStartsWith('Tapicería', $s['taller']['cuello']['detalle']);
    }

    public function test_quien_no_ve_reportes_no_entra_al_tablero(): void
    {
        $this->actingAs($this->usuario('conductor'))->getJson('/api/reportes/tablero')->assertForbidden();
        $jefe = $this->usuario('operario', ['gestiona_produccion' => true, 'acceso_produccion' => true]);
        $this->actingAs($jefe)->getJson('/api/reportes/tablero')->assertForbidden();
    }

    public function test_cada_tarjeta_dice_como_se_calcula(): void
    {
        foreach ($this->indicadores($this->usuario('supervisor'))['secciones'] as $s) {
            foreach ($s['tarjetas'] as $t) {
                $this->assertNotEmpty($t['ayuda'], "La tarjeta {$t['clave']} no tiene ayuda en el diccionario");
            }
        }
    }

    // ── Embudo comercial (Fase 4, usuario 2026-12-23) ────────────────────────

    private function conEmbudo(): void
    {
        Schema::table('ordenes', fn (Blueprint $t) => $t->string('motivo_perdida', 300)->nullable());
        (require base_path('database/migrations/2026_12_26_000001_embudo_comercial.php'))->up();
        Schema::create('configuracion', function (Blueprint $t) { $t->id(); $t->string('clave')->unique(); $t->text('valor')->nullable(); $t->timestamps(); });
        Schema::create('conversaciones_wa', function (Blueprint $t) { $t->id(); $t->string('telefono')->nullable(); });
        \App\Support\Esquema::olvidar();
        \App\Support\Configuracion::olvidar();
    }

    public function test_el_tablero_dice_como_van_las_cotizaciones_de_donde_llegan_y_lo_de_elena(): void
    {
        $this->conEmbudo();
        $hoy = Carbon::parse('2026-12-10 10:00', 'America/Bogota')->utc();
        $cot = fn (string $estado, array $extra = []) => DB::table('ordenes')->insert(array_merge([
            'estado' => $estado === 'convertida' ? 'entregado' : 'cotizacion', 'cotizacion_estado' => $estado,
            'cotizacion_valida_hasta' => '2026-12-30', 'valor_total' => 1000000, 'tienda_id' => 1,
            'created_at' => $hoy, 'updated_at' => $hoy,
        ], $extra));
        $cot('convertida');
        $cot('perdida', ['motivo_perdida_lista' => 'Precio']);
        $cot('perdida', ['motivo_perdida_lista' => 'Precio']);
        $cot('abierta');
        $cot('abierta', ['cotizacion_valida_hasta' => '2026-12-15']);   // venció sin respuesta
        DB::table('clientes')->insert([
            ['nombre' => 'A', 'origen' => 'Instagram', 'created_at' => $hoy], ['nombre' => 'B', 'origen' => 'Instagram', 'created_at' => $hoy],
            ['nombre' => 'C', 'origen' => 'Referido', 'created_at' => $hoy],
        ]);
        $chat = DB::table('conversaciones_wa')->insertGetId(['telefono' => '300']);
        DB::table('ordenes')->where('id', 1)->update(['conversacion_wa_id' => $chat]);

        $c = $this->porClave($this->indicadores($this->usuario('supervisor')));

        $this->assertSame(5, (int) explode(' ', $c['embudo']['cotizado']['detalle'])[0]);
        $this->assertStringContainsString('1 ganadas · 2 perdidas · 1 abiertas', $c['embudo']['cotizado']['detalle']);
        // 1 ganada de 4 decididas (2 perdidas + 1 vencida).
        $this->assertEquals(25.0, $c['embudo']['cierre']['valor']);
        $this->assertStringStartsWith('Precio: 2', $c['embudo']['motivos']['detalle']);
        $this->assertSame(3, $c['embudo']['origen']['valor']);
        $this->assertStringStartsWith('Instagram 2', $c['embudo']['origen']['detalle']);
        $this->assertEquals(5000000, $c['embudo']['elena']['valor'], 'la #1 sin el flete');
    }

    public function test_perder_una_cotizacion_pide_el_motivo_de_la_lista(): void
    {
        $this->conEmbudo();
        $sup = $this->usuario('supervisor');
        $id = DB::table('ordenes')->insertGetId(['estado' => 'cotizacion', 'cotizacion_estado' => 'abierta', 'vendedor_id' => $sup->id, 'tienda_id' => 1]);

        $this->actingAs($sup)->patchJson("/api/cotizaciones/{$id}/estado", ['cotizacion_estado' => 'perdida', 'motivo_lista' => ''])
            ->assertStatus(422);
        $this->actingAs($sup)->patchJson("/api/cotizaciones/{$id}/estado", ['cotizacion_estado' => 'perdida', 'motivo_lista' => 'Tiempo de entrega', 'motivo_perdida' => 'Lo necesitaba en una semana'])
            ->assertOk();

        $o = DB::table('ordenes')->find($id);
        $this->assertSame('Tiempo de entrega', $o->motivo_perdida_lista);
        $this->assertSame('Lo necesitaba en una semana', $o->motivo_perdida);
        $this->assertNotNull($o->perdida_at);
    }

    public function test_las_listas_del_embudo_se_cambian_en_ajustes(): void
    {
        $this->conEmbudo();
        $sup = $this->usuario('supervisor');
        $r = $this->actingAs($sup)->getJson('/api/ajustes-sistema')->assertOk();
        $this->assertContains('Referido', $r->json('origenes_cliente'));
        $this->assertContains('Precio', $r->json('motivos_perdida'));

        $this->actingAs($sup)->patchJson('/api/ajustes-sistema', ['origenes_cliente' => ['Feria', ' feria ', 'TikTok']])->assertOk()
            ->assertJsonPath('origenes_cliente', ['Feria', 'TikTok']);
        $this->actingAs($sup)->patchJson('/api/ajustes-sistema', ['motivos_perdida' => []])->assertStatus(422);
    }

    public function test_el_resumen_por_correo_va_a_quien_se_escogio_y_ve_reportes(): void
    {
        $this->conEmbudo();
        \Illuminate\Support\Facades\Mail::fake();
        $sup = $this->usuario('supervisor', ['email' => 'jefe@decasa.test']);
        $vend = $this->usuario('vendedor', ['email' => 'vende@decasa.test']);

        // Solo un supervisor escoge, y solo entre quienes ven Reportes.
        $this->actingAs($sup)->getJson('/api/reportes/tablero/correo')->assertOk()
            ->assertJsonPath('personas.0.email', 'jefe@decasa.test')->assertJsonCount(1, 'personas');
        $this->actingAs($sup)->putJson('/api/reportes/tablero/correo', ['usuarios' => [$sup->id, $vend->id]])->assertOk();

        $this->artisan('reportes:resumen-correo', ['tipo' => 'semana'])->assertSuccessful();

        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\ResumenNegocioMail::class, 1);
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\ResumenNegocioMail::class, function ($m) {
            // Semana pasada: lunes 14 al domingo 20 de diciembre.
            return $m->hasTo('jefe@decasa.test') && $m->datos['rango'] === '14 de diciembre al 20 de diciembre';
        });
    }

    public function test_el_cliente_nuevo_guarda_como_nos_conocio(): void
    {
        $this->conEmbudo();
        Schema::table('clientes', function (Blueprint $t) {
            foreach (['cedula', 'email', 'direccion', 'canal_pref', 'tipo', 'categorias_interes', 'notas_interes', 'tipo_documento', 'dv', 'tipo_persona', 'regimen', 'ciudad'] as $c) $t->string($c)->nullable();
            $t->unsignedBigInteger('tienda_id')->nullable();
        });
        \App\Support\Esquema::olvidar();
        $this->actingAs($this->usuario('vendedor'))->postJson('/api/clientes', ['nombre' => 'Laura', 'origen' => 'Referido'])
            ->assertCreated()->assertJsonPath('origen', 'Referido');
    }
}
