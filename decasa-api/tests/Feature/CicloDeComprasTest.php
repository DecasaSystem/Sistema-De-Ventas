<?php

namespace Tests\Feature;

use App\Models\OrdenCompra;
use App\Models\Usuario;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * El ciclo de compras (auditoría ERP, Fase 2, paso 2; decisiones del usuario 2026-12-22):
 * solicitud → orden de compra (aprobación por tope) → recepción total o parcial que entra a las
 * existencias con costo → factura del proveedor que cuadra contra la OC y lo recibido y queda como
 * la cuenta por pagar de Finanzas → historial de precio y evaluación del proveedor.
 */
class CicloDeComprasTest extends TestCase
{
    private const MADERA = 1;   // lleva existencias
    private const GRAPAS = 2;   // no lleva existencias
    private const PROV   = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 15:00:00', 'America/Bogota'));

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('acceso_compras')->default(false); $t->boolean('acceso_costos')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) { $t->id(); $t->string('nombre'); });
        Schema::create('proveedores', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('contacto')->nullable(); $t->string('telefono')->nullable();
            $t->string('usuario_whatsapp')->nullable(); $t->string('correo')->nullable(); $t->text('productos')->nullable();
            $t->string('direccion')->nullable(); $t->text('notas')->nullable(); $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('configuracion', function (Blueprint $t) { $t->id(); $t->string('clave')->unique(); $t->text('valor')->nullable(); });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo'); $t->string('titulo');
            $t->text('mensaje'); $t->boolean('leida')->default(false); $t->boolean('urgente')->default(false);
            $t->json('datos')->nullable(); $t->timestamps();
        });
        Schema::create('fichas_tecnicas', function (Blueprint $t) {
            $t->id(); $t->string('nombre')->default('Receta'); $t->decimal('costo_total', 12, 2)->default(0); $t->timestamps();
        });
        Schema::create('ficha_tecnica_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('ficha_tecnica_id'); $t->string('descripcion');
            $t->decimal('cantidad', 12, 4)->default(0); $t->string('unidad')->nullable();
            $t->decimal('precio_unitario', 12, 2)->default(0); $t->decimal('subtotal', 12, 2)->default(0);
            $t->boolean('es_mano_obra')->default(false); $t->unsignedBigInteger('material_id')->nullable(); $t->timestamps();
        });
        Schema::create('materiales', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('descripcion')->nullable(); $t->string('unidad')->nullable();
            $t->decimal('precio_unitario', 12, 2)->default(0); $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('material_precio_historial', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('material_id')->nullable(); $t->string('material_nombre');
            $t->decimal('precio_anterior', 12, 2); $t->decimal('precio_nuevo', 12, 2);
            $t->unsignedInteger('productos_afectados')->default(0); $t->decimal('impacto_total', 14, 2)->default(0);
            $t->unsignedBigInteger('usuario_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('compras', function (Blueprint $t) {
            $t->id(); $t->string('item'); $t->string('cantidad')->nullable(); $t->text('notas')->nullable();
            $t->unsignedBigInteger('solicitado_por_id')->nullable(); $t->string('estado')->default('pendiente');
            $t->string('comprador_nombre')->nullable(); $t->decimal('precio', 12, 2)->nullable(); $t->date('fecha_compra')->nullable();
            $t->string('factura_foto_url')->nullable(); $t->unsignedBigInteger('registrado_por_id')->nullable();
            $t->unsignedBigInteger('material_id')->nullable(); $t->decimal('cantidad_material', 12, 4)->nullable();
            $t->boolean('precio_material_actualizado')->default(false); $t->timestamps();
        });
        (require database_path('migrations/2026_10_20_000001_crear_finanzas.php'))->up();
        (require database_path('migrations/2026_12_22_000001_existencias_de_materiales.php'))->up();
        (require database_path('migrations/2026_12_23_000001_ciclo_de_compras.php'))->up();

        DB::table('usuarios')->insert([
            ['id' => 1, 'nombre' => 'Jefa', 'email' => 'j@d.com', 'password' => 'x', 'rol' => 'supervisor', 'acceso_compras' => true, 'acceso_costos' => true, 'created_at' => now()],
            ['id' => 2, 'nombre' => 'Compras', 'email' => 'c@d.com', 'password' => 'x', 'rol' => 'operario', 'acceso_compras' => true, 'acceso_costos' => false, 'created_at' => now()],
        ]);
        DB::table('usuarios')->update(['acceso_finanzas' => true]);
        DB::table('proveedores')->insert(['id' => self::PROV, 'nombre' => 'Maderas del Quindío', 'activo' => true, 'dias_credito' => 30]);
        DB::table('materiales')->insert([
            ['id' => self::MADERA, 'nombre' => 'Pino 2x4', 'unidad' => 'tabla', 'precio_unitario' => 10000, 'lleva_existencias' => true,
             'existencia' => 0, 'apartado' => 0, 'activo' => true],
            ['id' => self::GRAPAS, 'nombre' => 'Grapas', 'unidad' => 'caja', 'precio_unitario' => 5000, 'lleva_existencias' => false,
             'existencia' => 0, 'apartado' => 0, 'activo' => true],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function jefa(): Usuario    { return Usuario::find(1); }
    private function compras(): Usuario { return Usuario::find(2); }

    private function mat(int $id): object
    {
        return DB::table('materiales')->find($id);
    }

    /** Una OC de 100 tablas a $10.000 y 10 cajas de grapas a $5.000 ($1.050.000: no pasa el tope). */
    private function oc(?Usuario $u = null, array $extra = []): array
    {
        return $this->actingAs($u ?? $this->compras())->postJson('/api/compras/ordenes', $extra + [
            'proveedor_id'  => self::PROV,
            'fecha_entrega' => '2026-12-15',
            'items'         => [
                ['material_id' => self::MADERA, 'cantidad' => 100, 'precio' => 10000],
                ['material_id' => self::GRAPAS, 'cantidad' => 10, 'precio' => 5000],
            ],
        ])->assertCreated()->json();
    }

    private function item(array $oc, int $materialId): int
    {
        return collect($oc['items'])->firstWhere('material_id', $materialId)['id'];
    }

    // ── Orden de compra y aprobación ──────────────────────────────────────

    public function test_bajo_el_tope_sale_aprobada_con_el_plazo_del_proveedor_y_numero(): void
    {
        $oc = $this->oc();

        $this->assertSame('OC-1', $oc['referencia']);
        $this->assertSame('aprobada', $oc['estado']);
        $this->assertEquals(1_050_000, $oc['total']);
        $this->assertSame(30, $oc['dias_credito']);
        $this->assertSame('tabla', $oc['items'][0]['unidad']);
        $this->assertSame('OC-2', $this->oc()['referencia']);
    }

    public function test_sobre_el_tope_espera_al_supervisor_que_la_aprueba_o_la_devuelve(): void
    {
        $oc = $this->oc(null, ['items' => [['material_id' => self::MADERA, 'cantidad' => 300, 'precio' => 10000]]]);
        $this->assertSame('por_aprobar', $oc['estado']);
        $this->assertSame(1, DB::table('notificaciones')->where('tipo', 'compra_por_aprobar')->where('usuario_id', 1)->count());

        // Quien no es supervisor no aprueba ni recibe lo que no está aprobado.
        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/aprobar")->assertForbidden();
        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/recibir", [
            'items' => [['orden_compra_item_id' => $oc['items'][0]['id'], 'cantidad' => 10]],
        ])->assertStatus(422);

        $this->actingAs($this->jefa())->postJson("/api/compras/ordenes/{$oc['id']}/aprobar")->assertOk()->assertJsonPath('estado', 'aprobada');
        $this->assertSame(1, DB::table('notificaciones')->where('tipo', 'compra_aprobada')->where('usuario_id', 2)->count());

        // Hecha por un supervisor sale aprobada aunque pase del tope.
        $suya = $this->oc($this->jefa(), ['items' => [['material_id' => self::MADERA, 'cantidad' => 300, 'precio' => 10000]]]);
        $this->assertSame('aprobada', $suya['estado']);

        // Devolverla: queda anulada con el motivo.
        $otra = $this->oc(null, ['items' => [['material_id' => self::MADERA, 'cantidad' => 300, 'precio' => 10000]]]);
        $this->actingAs($this->jefa())->postJson("/api/compras/ordenes/{$otra['id']}/rechazar", ['motivo' => 'Muy caro'])
            ->assertOk()->assertJsonPath('estado', 'anulada')->assertJsonPath('motivo_cierre', 'Muy caro');
    }

    public function test_el_tope_se_cambia_en_ajustes_solo_supervisor(): void
    {
        $this->actingAs($this->compras())->putJson('/api/compras/ajustes', ['tope_aprobacion' => 500_000])->assertForbidden();
        $this->actingAs($this->jefa())->putJson('/api/compras/ajustes', ['tope_aprobacion' => 500_000])->assertOk();

        $this->assertSame('por_aprobar', $this->oc()['estado']);
    }

    public function test_las_solicitudes_pasan_a_la_oc_y_se_cierran_al_recibir_todo_sin_contar_doble_en_finanzas(): void
    {
        $sol = DB::table('compras')->insertGetId(['item' => 'Pino para el comedor', 'cantidad' => '100 tablas', 'estado' => 'pendiente',
                                                  'solicitado_por_id' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $oc = $this->oc(null, ['items' => [['material_id' => self::MADERA, 'compra_id' => $sol, 'cantidad' => 100, 'precio' => 10000]]]);

        $lista = $this->actingAs($this->compras())->getJson('/api/compras?estado=pendiente')->assertOk()->json();
        $this->assertSame('OC-1', $lista[0]['orden_compra']);

        // Ya no se marca comprada suelta ni se pasa a otra OC.
        $this->actingAs($this->compras())->patchJson("/api/compras/{$sol}/comprar", [
            'comprador_nombre' => 'X', 'precio' => 1, 'fecha_compra' => '2026-12-10', 'factura_foto_url' => 'https://x/y.png',
        ])->assertStatus(422);
        $this->actingAs($this->compras())->postJson('/api/compras/ordenes', [
            'proveedor_id' => self::PROV, 'items' => [['material_id' => self::MADERA, 'compra_id' => $sol, 'cantidad' => 1, 'precio' => 1]],
        ])->assertStatus(422);

        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/recibir", [
            'items' => [['orden_compra_item_id' => $oc['items'][0]['id'], 'cantidad' => 100]],
        ])->assertOk()->assertJsonPath('estado', 'recibida');

        $s = DB::table('compras')->find($sol);
        $this->assertSame('comprado', $s->estado);
        $this->assertNull($s->precio);
        $this->assertSame('Maderas del Quindío', $s->comprador_nombre);

        // Finanzas: la solicitud no suma como "compras de taller" (la plata va por la factura).
        $gastos = \App\Services\Finanzas\FuenteGastos::porMes('2026-12', '2026-12');
        $this->assertEquals(0, $gastos['2026-12']['compras'] ?? 0);
    }

    // ── Recepción ─────────────────────────────────────────────────────────

    public function test_recepcion_parcial_deja_la_oc_abierta_y_entra_al_precio_de_la_oc(): void
    {
        $oc = $this->oc();
        $madera = $this->item($oc, self::MADERA);

        $r = $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/recibir", [
            'items' => [['orden_compra_item_id' => $madera, 'cantidad' => 60]],
        ])->assertOk()->json();

        $this->assertSame('parcial', $r['estado']);
        $this->assertEquals(40, collect($r['items'])->firstWhere('id', $madera)['falta']);
        $m = $this->mat(self::MADERA);
        $this->assertEquals(60, (float) $m->existencia);
        $this->assertEquals(10000, (float) $m->costo_promedio);
        $mov = DB::table('material_movimientos')->where('material_id', self::MADERA)->first();
        $this->assertSame('entrada', $mov->tipo);
        $this->assertNotNull($mov->recepcion_compra_id);

        // Las grapas no llevan existencias: se reciben pero no se mueve nada.
        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/recibir", [
            'items' => [['orden_compra_item_id' => $this->item($oc, self::GRAPAS), 'cantidad' => 10]],
        ])->assertOk()->assertJsonPath('estado', 'parcial');
        $this->assertEquals(0, (float) $this->mat(self::GRAPAS)->existencia);

        // Lo que falta ya no llega: se cierra con motivo; anular ya no se deja.
        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/anular", ['motivo' => 'x'])->assertStatus(422);
        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/cerrar", ['motivo' => 'No tienen más pino'])
            ->assertOk()->assertJsonPath('estado', 'cerrada');
    }

    public function test_recibir_con_la_factura_entra_al_precio_de_la_factura_y_crea_la_cuenta_por_pagar(): void
    {
        $oc = $this->oc();
        $madera = $this->item($oc, self::MADERA);

        $res = $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/recibir", [
            'items'       => [['orden_compra_item_id' => $madera, 'cantidad' => 100]],
            'con_factura' => true,
            'factura'     => ['numero_factura' => 'FE-77', 'fecha_factura' => '2026-12-10', 'precios' => [$madera => 11000]],
        ]);
        // El precio no cuadra: pide confirmar y no guarda nada.
        $res->assertStatus(409)->assertJsonPath('diferencias.0.tipo', 'precio');
        $this->assertSame(0, DB::table('cuentas_por_pagar')->count());
        $this->assertEquals(0, (float) $this->mat(self::MADERA)->existencia);

        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/recibir", [
            'items'                 => [['orden_compra_item_id' => $madera, 'cantidad' => 100]],
            'con_factura'           => true,
            'confirmar_diferencias' => true,
            'factura'               => ['numero_factura' => 'FE-77', 'fecha_factura' => '2026-12-10', 'precios' => [$madera => 11000]],
        ])->assertOk();

        $m = $this->mat(self::MADERA);
        $this->assertEquals(100, (float) $m->existencia);
        $this->assertEquals(11000, (float) $m->costo_promedio);
        // La receta no cambia sola (se pregunta en cada factura).
        $this->assertEquals(10000, (float) $m->precio_unitario);

        $cpp = DB::table('cuentas_por_pagar')->first();
        $this->assertSame($oc['id'], (int) $cpp->orden_compra_id);
        $this->assertEquals(1_100_000, (float) $cpp->monto);
        $this->assertSame('2027-01-09', Carbon::parse($cpp->fecha_vencimiento)->toDateString());   // 30 días del proveedor
        $this->assertSame('Insumos de taller', DB::table('categorias_gasto')->where('id', $cpp->categoria_gasto_id)->value('nombre'));

        // Finanzas la cuenta una vez, en el mes de la factura.
        $gastos = \App\Services\Finanzas\FuenteGastos::porMes('2026-12', '2026-12');
        $this->assertEquals(1_100_000, $gastos['2026-12']['devengado']);
        $this->assertCount(1, \App\Services\Finanzas\FuenteGastos::facturasPorPagar());
    }

    // ── Factura después de la mercancía ───────────────────────────────────

    public function test_la_factura_que_llega_despues_con_otro_precio_corrige_el_costo_promedio(): void
    {
        $oc = $this->oc();
        $madera = $this->item($oc, self::MADERA);
        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/recibir", [
            'items' => [['orden_compra_item_id' => $madera, 'cantidad' => 100]],
        ])->assertOk();
        // El taller gastó 50 antes de que llegara la factura.
        \App\Services\Materiales\MovimientoMaterial::salida(self::MADERA, 50, 'Comedor');

        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/facturas", [
            'numero_factura' => 'FE-90', 'fecha_factura' => '2026-12-12', 'confirmar_diferencias' => true,
            'items' => [['orden_compra_item_id' => $madera, 'cantidad' => 100, 'precio' => 12000]],
        ])->assertOk();

        // Solo lo que queda (50) toma la diferencia: 50 × $2.000 repartido en 50 = +$2.000.
        $m = $this->mat(self::MADERA);
        $this->assertEquals(50, (float) $m->existencia);
        $this->assertEquals(12000, (float) $m->costo_promedio);
        $aj = DB::table('material_movimientos')->where('tipo', 'ajuste_costo')->first();
        $this->assertEquals(2000, (float) $aj->costo_unitario);
        $this->assertEquals(0, (float) $aj->cantidad);

        // Anularla en Finanzas devuelve la corrección y la OC deja de tenerla por facturada.
        $cpp = DB::table('cuentas_por_pagar')->value('id');
        $this->actingAs($this->jefa())->postJson("/api/finanzas/cuentas-por-pagar/{$cpp}/anular", ['motivo' => 'Era de otro'])->assertOk();
        $this->assertEquals(10000, (float) $this->mat(self::MADERA)->costo_promedio);
        $this->assertEquals(0, (float) DB::table('orden_compra_items')->where('id', $madera)->value('cantidad_facturada'));
    }

    public function test_avisa_si_cobra_mas_de_lo_que_llego_o_de_lo_pedido(): void
    {
        $oc = $this->oc();
        $madera = $this->item($oc, self::MADERA);
        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/recibir", [
            'items' => [['orden_compra_item_id' => $madera, 'cantidad' => 60]],
        ])->assertOk();

        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/facturas", [
            'fecha_factura' => '2026-12-12', 'items' => [['orden_compra_item_id' => $madera, 'cantidad' => 80, 'precio' => 10000]],
        ])->assertStatus(409)->assertJsonPath('diferencias.0.tipo', 'cantidad')
          ->assertJsonPath('diferencias.0.texto', 'Cobra 80 tabla y han llegado 60.');

        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/facturas", [
            'fecha_factura' => '2026-12-12', 'items' => [['orden_compra_item_id' => $madera, 'cantidad' => 120, 'precio' => 10000]],
        ])->assertStatus(409)->assertJsonPath('diferencias.0.texto', 'Cobra 120 tabla y se pidieron 100.');

        // Cuadrada: pasa sin preguntar.
        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/facturas", [
            'fecha_factura' => '2026-12-12', 'items' => [['orden_compra_item_id' => $madera, 'cantidad' => 60, 'precio' => 10000]],
        ])->assertOk()->assertJsonPath('avisos', []);
    }

    public function test_de_contado_queda_pagada_y_el_precio_en_recetas_solo_con_costos(): void
    {
        $oc = $this->oc();
        $madera = $this->item($oc, self::MADERA);
        $this->actingAs($this->jefa())->postJson("/api/compras/ordenes/{$oc['id']}/recibir", [
            'items' => [['orden_compra_item_id' => $madera, 'cantidad' => 100]],
        ])->assertOk();

        $factura = [
            'fecha_factura' => '2026-12-12', 'de_contado' => true, 'metodo_pago' => 'efectivo', 'confirmar_diferencias' => true,
            'actualizar_precios' => [$madera],
            'items' => [['orden_compra_item_id' => $madera, 'cantidad' => 100, 'precio' => 10500]],
        ];
        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$oc['id']}/facturas", $factura)->assertStatus(422);

        $this->actingAs($this->jefa())->postJson("/api/compras/ordenes/{$oc['id']}/facturas", $factura)->assertOk();
        $cpp = DB::table('cuentas_por_pagar')->first();
        $this->assertSame('pagada', $cpp->estado);
        $this->assertSame('2026-12-12', Carbon::parse($cpp->fecha_vencimiento)->toDateString());
        $this->assertEquals(1_050_000, (float) DB::table('gastos')->where('cuenta_por_pagar_id', $cpp->id)->value('monto'));
        $this->assertEquals(10500, (float) $this->mat(self::MADERA)->precio_unitario);
        $this->assertSame(1, DB::table('material_precio_historial')->count());
    }

    // ── Historial y evaluación ────────────────────────────────────────────

    public function test_historial_de_precio_y_evaluacion_del_proveedor(): void
    {
        // OC-1 llega completa a tiempo a $10.000; OC-2 llega tarde y la factura sube a $11.000.
        $a = $this->oc();
        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$a['id']}/recibir", [
            'fecha' => '2026-12-14', 'con_factura' => true, 'factura' => ['fecha_factura' => '2026-12-14'],
            'items' => collect($a['items'])->map(fn ($i) => ['orden_compra_item_id' => $i['id'], 'cantidad' => $i['cantidad']])->all(),
        ])->assertOk()->assertJsonPath('estado', 'recibida');

        $b = $this->oc();
        $this->actingAs($this->compras())->postJson("/api/compras/ordenes/{$b['id']}/recibir", [
            'fecha' => '2026-12-18', 'con_factura' => true, 'confirmar_diferencias' => true,
            'factura' => ['fecha_factura' => '2026-12-18', 'precios' => [$this->item($b, self::MADERA) => 11000]],
            'items' => collect($b['items'])->map(fn ($i) => ['orden_compra_item_id' => $i['id'], 'cantidad' => $i['cantidad']])->all(),
        ])->assertOk();

        $precios = $this->actingAs($this->compras())->getJson('/api/compras/materiales/' . self::MADERA . '/precios')->assertOk()->json('compras');
        $this->assertCount(2, $precios);
        $this->assertEquals(11000, $precios[0]['precio']);
        $this->assertSame('OC-2', $precios[0]['oc']);

        $ev = $this->actingAs($this->compras())->getJson('/api/compras/proveedores/evaluacion')->assertOk()->json();
        $this->assertCount(1, $ev);
        $this->assertSame(2, $ev[0]['ordenes']);
        $this->assertSame(50, $ev[0]['pct_a_tiempo']);
        $this->assertEquals(3, $ev[0]['dias_tarde_prom']);
        $this->assertEquals(5, $ev[0]['variacion_precio']);   // pino +10 % y grapas 0 %: en promedio 5 %
    }

    public function test_sin_permiso_de_compras_no_entra(): void
    {
        DB::table('usuarios')->where('id', 2)->update(['acceso_compras' => false]);
        $this->actingAs($this->compras())->getJson('/api/compras/ordenes')->assertForbidden();
    }

    public function test_la_lista_de_compras_de_siempre_sigue_igual(): void
    {
        $id = $this->actingAs($this->compras())->postJson('/api/compras', ['item' => 'Broca de 6', 'cantidad' => '2'])->assertCreated()->json('id');
        $this->actingAs($this->compras())->patchJson("/api/compras/{$id}/comprar", [
            'comprador_nombre' => 'Don Jorge', 'precio' => 18000, 'fecha_compra' => '2026-12-10', 'factura_foto_url' => 'https://x/y.png',
        ])->assertOk()->assertJsonPath('estado', 'comprado');

        $gastos = \App\Services\Finanzas\FuenteGastos::porMes('2026-12', '2026-12');
        $this->assertEquals(18000, $gastos['2026-12']['compras']);
    }

    // ── Sugerido para comprar (Fase 2 paso 4, 2026-12-22) ─────────────────

    public function test_sugiere_lo_que_esta_bajo_el_minimo_segun_el_gasto_del_mes_y_lo_que_ya_viene(): void
    {
        // 12 libres, mínimo 20; en el último mes se gastaron 30 (y volvieron 5)
        DB::table('materiales')->where('id', self::MADERA)->update(['existencia' => 15, 'apartado' => 3, 'stock_minimo' => 20]);
        DB::table('material_movimientos')->insert([
            ['material_id' => self::MADERA, 'tipo' => 'consumo', 'cantidad' => -35, 'saldo' => 0, 'created_at' => now()->subDays(10)],
            ['material_id' => self::MADERA, 'tipo' => 'devolucion', 'cantidad' => 5, 'saldo' => 0, 'created_at' => now()->subDays(9)],
            ['material_id' => self::MADERA, 'tipo' => 'consumo', 'cantidad' => -100, 'saldo' => 0, 'created_at' => now()->subDays(60)],
        ]);

        $r = $this->actingAs($this->compras())->getJson('/api/compras/sugerido')->assertOk()->json();
        $this->assertCount(1, $r);
        $this->assertSame('bajo_minimo', $r[0]['motivo']);
        $this->assertEquals(30, $r[0]['gasto_mes']);
        // 30 del mes + 20 de mínimo − 12 libres = 38
        $this->assertEquals(38, $r[0]['sugerido']);

        // Con una OC abierta de 100 ya no hace falta pedir
        $this->oc();
        $this->assertCount(0, $this->actingAs($this->compras())->getJson('/api/compras/sugerido')->json());
    }

    public function test_sugiere_lo_que_no_alcanza_para_lo_apartado_aunque_no_tenga_minimo(): void
    {
        DB::table('materiales')->where('id', self::MADERA)->update(['existencia' => 2, 'apartado' => 9, 'stock_minimo' => null]);

        $r = $this->actingAs($this->compras())->getJson('/api/compras/sugerido')->assertOk()->json();
        $this->assertSame('no_alcanza', $r[0]['motivo']);
        $this->assertEquals(7, $r[0]['sugerido']);
    }
}
