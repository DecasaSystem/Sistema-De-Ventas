<?php

namespace Tests\Feature;

use App\Models\Orden;
use App\Models\TiendaReemplazo;
use App\Models\Usuario;
use App\Support\QuienMueveStock;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Quien va a cubrir a otra tienda trabaja con esa tienda mientras dura
 * (usuario, 2026-12-22): ve sus órdenes y las suyas de siempre, mueve su
 * inventario, traslada desde allá y acepta lo que le mandaron a quien cubre.
 * Al día siguiente del regreso, todo vuelve solo. Un apoyo cambia lo mismo,
 * pero no toca la bonificación.
 *
 * Sebastián es de El Edén. Del 10 al 20 de diciembre cubre a Paola en el Norte.
 * Gladys es su compañera en El Edén; Martha trabaja en el Norte.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class ReemplazoEnTodoElSistemaTest extends TestCase
{
    private const EDEN = 1;
    private const NORTE = 2;

    private Usuario $sebastian;
    private Usuario $gladys;
    private Usuario $paola;
    private Usuario $martha;
    private Usuario $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('ve_todas_ordenes')->default(false); $t->boolean('independiente')->default(false);
            $t->boolean('facturacion')->default(false); $t->boolean('acceso_reserva')->default(false);
            $t->boolean('es_super_admin')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('activa')->default(true);
            $t->boolean('es_fabrica')->default(false); $t->boolean('es_independientes')->default(false);
            $t->boolean('comisiones_compartidas')->default(false);
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id')->nullable();
            $t->unsignedBigInteger('vendedor_id')->nullable(); $t->unsignedBigInteger('covendedor_id')->nullable();
            $t->unsignedBigInteger('tienda_abonada_id')->nullable(); $t->unsignedBigInteger('tienda_vendedor_id')->nullable();
            $t->string('estado')->default('pendiente_anticipo'); $t->string('tipo')->default('venta');
            $t->decimal('valor_total', 15, 2)->default(0); $t->timestamps();
        });
        Schema::create('tienda_reemplazos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->string('tipo')->default('reemplazo');
            $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('reemplaza_a_id')->nullable();
            $t->date('desde'); $t->date('hasta')->nullable();
            $t->string('nota')->nullable(); $t->timestamps();
        });
        Schema::create('tienda_asesores_comision', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->char('mes', 7);
            $t->unsignedBigInteger('vendedor_id'); $t->timestamps();
        });
        Schema::create('metas_tienda', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id'); $t->char('mes', 7);
            $t->decimal('meta', 15, 2)->default(0); $t->unsignedInteger('divisor_asesores')->default(1);
            $t->timestamps();
        });
        Schema::create('comisiones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id')->nullable(); $t->unsignedBigInteger('vendedor_id');
            $t->unsignedBigInteger('tienda_id')->nullable(); $t->string('origen')->default('venta');
            $t->unsignedInteger('complemento')->default(0); $t->string('clave_unica')->nullable();
            $t->char('mes_venta', 7); $t->decimal('valor_orden', 15, 2)->default(0);
            $t->date('fecha_venta')->nullable(); $t->date('fecha_disponible')->nullable();
            $t->string('estado')->default('pendiente'); $t->decimal('monto_comision', 15, 2)->nullable();
            $t->timestamp('fecha_pago')->nullable(); $t->timestamps();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo');
            $t->string('titulo'); $t->text('mensaje')->nullable(); $t->json('datos')->nullable();
            $t->boolean('leida')->default(false); $t->boolean('urgente')->default(false); $t->timestamps();
        });

        DB::table('tiendas')->insert([
            ['id' => self::EDEN, 'nombre' => 'El Edén'],
            ['id' => self::NORTE, 'nombre' => 'Norte'],
        ]);

        $this->sebastian  = Usuario::create(['nombre' => 'Sebastián', 'rol' => 'vendedor', 'tienda_default_id' => self::EDEN]);
        $this->gladys     = Usuario::create(['nombre' => 'Gladys', 'rol' => 'vendedor', 'tienda_default_id' => self::EDEN]);
        $this->paola      = Usuario::create(['nombre' => 'Paola', 'rol' => 'vendedor', 'tienda_default_id' => self::NORTE]);
        $this->martha     = Usuario::create(['nombre' => 'Martha', 'rol' => 'vendedor', 'tienda_default_id' => self::NORTE]);
        $this->supervisor = Usuario::create(['nombre' => 'Daniela', 'rol' => 'supervisor']);

        Carbon::setTestNow(Carbon::parse('2026-12-15 15:00:00', 'America/Bogota'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cubre(string $tipo = TiendaReemplazo::REEMPLAZO, string $desde = '2026-12-10', string $hasta = '2026-12-20'): TiendaReemplazo
    {
        $r = TiendaReemplazo::create([
            'tienda_id' => self::NORTE, 'tipo' => $tipo, 'usuario_id' => $this->sebastian->id,
            'reemplaza_a_id' => $tipo === TiendaReemplazo::REEMPLAZO ? $this->paola->id : null,
            'desde' => $desde, 'hasta' => $hasta,
        ]);
        TiendaReemplazo::olvidarCache();

        return $r;
    }

    private function orden(int $tienda, Usuario $vendedor): Orden
    {
        return Orden::create(['tienda_id' => $tienda, 'vendedor_id' => $vendedor->id, 'estado' => 'pendiente_anticipo']);
    }

    // ── La tienda donde trabaja ──────────────────────────────────────────────

    public function test_sin_reemplazo_trabaja_en_la_tienda_de_su_ficha(): void
    {
        $this->assertSame(self::EDEN, $this->sebastian->tiendaDeTrabajo());
    }

    public function test_mientras_cubre_trabaja_en_la_otra_tienda_y_al_volver_regresa_sola(): void
    {
        $this->cubre();
        $this->assertSame(self::NORTE, $this->sebastian->fresh()->tiendaDeTrabajo());

        // El 21 ya volvió: no hay nada que devolver a mano.
        Carbon::setTestNow(Carbon::parse('2026-12-21 09:00:00', 'America/Bogota'));
        TiendaReemplazo::olvidarCache();
        $this->assertSame(self::EDEN, $this->sebastian->fresh()->tiendaDeTrabajo());

        // La ficha nunca se tocó.
        $this->assertSame(self::EDEN, (int) $this->sebastian->fresh()->tienda_default_id);
    }

    public function test_un_reemplazo_que_todavia_no_empieza_no_cambia_nada(): void
    {
        $this->cubre(desde: '2026-12-18');
        $this->assertSame(self::EDEN, $this->sebastian->fresh()->tiendaDeTrabajo());
    }

    // ── Órdenes ─────────────────────────────────────────────────────────────

    public function test_ve_las_de_la_tienda_que_cubre_y_las_suyas_pero_no_las_de_sus_companeros_de_siempre(): void
    {
        $suyaDelEden   = $this->orden(self::EDEN, $this->sebastian);
        $deGladys      = $this->orden(self::EDEN, $this->gladys);
        $delNorte      = $this->orden(self::NORTE, $this->martha);

        $this->cubre();
        $yo = $this->sebastian->fresh();

        $ve = Orden::visiblesPara($yo)->pluck('id')->all();
        $this->assertContains($suyaDelEden->id, $ve, 'sus ventas de siempre las sigue viendo');
        $this->assertContains($delNorte->id, $ve, 'las de la tienda que cubre le salen');
        $this->assertNotContains($deGladys->id, $ve, 'las de sus compañeros de El Edén no, mientras está afuera');

        $this->assertTrue($suyaDelEden->laPuedeCobrar($yo));
        $this->assertTrue($delNorte->laPuedeCobrar($yo));
        $this->assertTrue($delNorte->laPuedeEditar($yo));
        $this->assertFalse($deGladys->laPuedeCobrar($yo));
    }

    public function test_sus_companeros_de_siempre_ya_no_ven_lo_que_vende_en_la_tienda_que_cubre(): void
    {
        $this->cubre();
        $enElNorte = $this->orden(self::NORTE, $this->sebastian);

        $this->assertNotContains($enElNorte->id, Orden::visiblesPara($this->gladys->fresh())->pluck('id')->all());
        $this->assertContains($enElNorte->id, Orden::visiblesPara($this->martha->fresh())->pluck('id')->all());
    }

    public function test_una_venta_digital_mientras_cubre_cuenta_para_la_tienda_que_cubre(): void
    {
        $this->cubre();
        $orden = $this->orden(self::NORTE, $this->sebastian);

        $this->assertSame(self::NORTE, (int) $orden->fresh()->tienda_vendedor_id);
    }

    public function test_al_pasarle_una_venta_vieja_cuenta_donde_estaba_el_dia_de_la_venta(): void
    {
        $vieja = $this->orden(self::EDEN, $this->gladys);
        $vieja->forceFill(['created_at' => '2026-11-05 15:00:00'])->saveQuietly();

        $this->cubre();
        $vieja->fresh()->update(['vendedor_id' => $this->sebastian->id]);

        // En noviembre Sebastián estaba en El Edén, aunque hoy cubra en el Norte.
        $this->assertSame(self::EDEN, (int) $vieja->fresh()->tienda_vendedor_id);
    }

    // ── Inventario, Surtir y Traslado ──────────────────────────────────────

    public function test_mueve_el_stock_de_la_tienda_que_cubre_y_no_el_de_la_suya(): void
    {
        $this->cubre();
        $yo = $this->sebastian->fresh();

        $this->assertTrue(QuienMueveStock::puede($yo, self::NORTE));
        $this->assertFalse(QuienMueveStock::puede($yo, self::EDEN));
    }

    public function test_quienes_trabajan_hoy_en_cada_tienda(): void
    {
        $this->cubre();

        $norte = Usuario::trabajanHoyEn(self::NORTE)->pluck('id')->all();
        $eden  = Usuario::trabajanHoyEn(self::EDEN)->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$this->paola->id, $this->martha->id, $this->sebastian->id], $norte);
        $this->assertEqualsCanonicalizing([$this->gladys->id], $eden);
    }

    public function test_acepta_lo_que_le_mandaron_a_quien_cubre_solo_en_esa_tienda(): void
    {
        $this->cubre();
        $sebas = (int) $this->sebastian->id;

        $this->assertTrue(TiendaReemplazo::puedeValidar($sebas, $this->paola->id, self::NORTE));
        $this->assertFalse(TiendaReemplazo::puedeValidar($sebas, $this->paola->id, self::EDEN));
        $this->assertFalse(TiendaReemplazo::puedeValidar($sebas, $this->martha->id, self::NORTE));
        $this->assertTrue(TiendaReemplazo::puedeValidar($sebas, $sebas, self::EDEN), 'lo suyo, siempre');

        // Al volver, lo pendiente es otra vez solo de Paola.
        Carbon::setTestNow(Carbon::parse('2026-12-21 09:00:00', 'America/Bogota'));
        TiendaReemplazo::olvidarCache();
        $this->assertFalse(TiendaReemplazo::puedeValidar($sebas, $this->paola->id, self::NORTE));
    }

    // ── Apoyo ─────────────────────────────────────────────────────────────────

    public function test_un_apoyo_cambia_la_tienda_pero_no_la_bonificacion(): void
    {
        $this->cubre(TiendaReemplazo::APOYO);

        $this->assertSame(self::NORTE, $this->sebastian->fresh()->tiendaDeTrabajo());
        $this->assertFalse(TiendaReemplazo::puedeValidar((int) $this->sebastian->id, $this->paola->id, self::NORTE),
            'un apoyo no cubre a nadie');

        // El reparto del Norte sigue entre las mismas, con el mes entero.
        $pesos = TiendaReemplazo::pesosDelMes(self::NORTE, '2026-12', [$this->paola->id, $this->martha->id]);
        $this->assertSame([$this->paola->id => 31, $this->martha->id => 31], $pesos);

        // Y El Edén no le resta días.
        $eden = TiendaReemplazo::pesosDelMes(self::EDEN, '2026-12', [$this->sebastian->id, $this->gladys->id]);
        $this->assertSame([$this->sebastian->id => 31, $this->gladys->id => 31], $eden);
    }

    // ── Trabajadores ─────────────────────────────────────────────────────────

    public function test_desde_trabajadores_se_registra_un_apoyo_con_fecha_de_regreso(): void
    {
        $this->actingAs($this->supervisor)->postJson("/api/usuarios/{$this->sebastian->id}/reemplazos", [
            'tipo' => 'apoyo', 'tienda_id' => self::NORTE, 'desde' => '2026-12-15',
        ])->assertStatus(422)->assertJsonValidationErrors('hasta');

        $this->actingAs($this->supervisor)->postJson("/api/usuarios/{$this->sebastian->id}/reemplazos", [
            'tipo' => 'apoyo', 'tienda_id' => self::NORTE, 'desde' => '2026-12-15', 'hasta' => '2026-12-17',
        ])->assertCreated()->assertJsonPath('en_curso', true);

        $this->assertSame(self::NORTE, $this->sebastian->fresh()->tiendaDeTrabajo());
    }

    public function test_desde_trabajadores_un_reemplazo_pide_alguien_del_equipo_de_esa_tienda(): void
    {
        $this->actingAs($this->supervisor)->postJson("/api/usuarios/{$this->sebastian->id}/reemplazos", [
            'tipo' => 'reemplazo', 'tienda_id' => self::NORTE, 'reemplaza_a_id' => $this->paola->id,
            'desde' => '2026-12-15', 'hasta' => '2026-12-17',
        ])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Va a apoyar'));

        DB::table('tienda_asesores_comision')->insert([
            ['tienda_id' => self::NORTE, 'mes' => '2026-12', 'vendedor_id' => $this->paola->id],
            ['tienda_id' => self::NORTE, 'mes' => '2026-12', 'vendedor_id' => $this->martha->id],
        ]);
        \App\Models\TiendaAsesor::olvidarCache();

        $this->actingAs($this->supervisor)->getJson('/api/usuarios/reemplazos/equipo?tienda_id=' . self::NORTE . '&desde=2026-12-15')
            ->assertOk()->assertJsonCount(2);
    }

    public function test_ya_volvio_lo_cierra_ayer_y_desde_hoy_trabaja_en_su_tienda(): void
    {
        $r = $this->cubre();

        $this->actingAs($this->supervisor)->postJson("/api/usuarios/{$this->sebastian->id}/reemplazos/{$r->id}/ya-volvio")
            ->assertOk()->assertJsonPath('quitado', false);

        $this->assertSame('2026-12-14', $r->fresh()->hasta->toDateString());
        TiendaReemplazo::olvidarCache();
        $this->assertSame(self::EDEN, $this->sebastian->fresh()->tiendaDeTrabajo());
    }

    public function test_un_vendedor_no_registra_reemplazos(): void
    {
        $this->actingAs($this->gladys)->postJson("/api/usuarios/{$this->sebastian->id}/reemplazos", [
            'tipo' => 'apoyo', 'tienda_id' => self::NORTE, 'desde' => '2026-12-15', 'hasta' => '2026-12-17',
        ])->assertForbidden();
    }
}
