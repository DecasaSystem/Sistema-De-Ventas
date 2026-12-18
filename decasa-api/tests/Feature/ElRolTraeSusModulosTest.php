<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\Usuario;
use App\Support\ModulosDeVenta;
use App\Support\RangoDeUsuarios;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Cualquier módulo a cualquier trabajador, y cada rol con los suyos de entrada
 * (usuario, 2026-12-18: "intenté crear un trabajador como operario y solo me
 * deja asignarle alguno que otro"). Ver docs/analisis-modulos-por-trabajador.md.
 */
class ElRolTraeSusModulosTest extends TestCase
{
    private const DEL_OPERARIO = [
        'acceso_produccion', 'recarga_telas', 'acceso_telas', 'acceso_reserva', 'acceso_surtir',
        'acceso_compras', 'acceso_proveedores', 'acceso_encargos',
    ];

    private const VENTA = ['acceso_nueva_orden', 'acceso_ordenes', 'acceso_clientes', 'acceso_cotizaciones',
        'acceso_caja', 'acceso_consultas_costo', 'acceso_estadisticas'];

    private Rol $vendedor;
    private Rol $supervisor;
    private Rol $operario;
    private Usuario $jefe;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('roles', function (Blueprint $t) {
            $t->id(); $t->string('clave'); $t->string('nombre'); $t->string('arquetipo');
            $t->boolean('activo')->default(true); $t->integer('orden')->default(0); $t->json('modulos_venta')->nullable();
            $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('ciudad')->nullable(); $t->boolean('activa')->default(true);
            $t->boolean('es_independientes')->default(false); $t->timestamps();
        });
        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('cedula')->nullable(); $t->string('periodicidad')->nullable();
            $t->unsignedBigInteger('nomina_sueldo_id')->nullable(); $t->integer('encargo_revision_dias')->nullable();
            $t->string('rol')->default('vendedor'); $t->unsignedBigInteger('rol_id')->nullable();
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->boolean('activo')->default(true);
            foreach (array_unique(array_merge(RangoDeUsuarios::PERMISOS, array_keys(ModulosDeVenta::TODOS), [
                'no_usa_programa', 'apto_comisiones', 'apto_compartir_ventas', 'apto_produccion',
                'notif_asignar_fecha', 'notif_stock',
            ])) as $c) {
                if ($c !== 'rol_id') $t->boolean($c)->default(false);
            }
            $t->json('modulos_ajustados')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo'); $t->string('titulo');
            $t->text('mensaje')->nullable(); $t->json('datos')->nullable(); $t->boolean('leida')->default(false);
            $t->boolean('urgente')->default(false); $t->timestamps();
        });

        $this->vendedor   = Rol::create(['clave' => 'vendedor', 'nombre' => 'Vendedor', 'arquetipo' => 'vendedor']);
        $this->supervisor = Rol::create(['clave' => 'supervisor', 'nombre' => 'Supervisor', 'arquetipo' => 'supervisor']);
        $this->operario   = Rol::create(['clave' => 'operario', 'nombre' => 'Operario', 'arquetipo' => 'taller']);

        $this->jefe = Usuario::create(['nombre' => 'Jefe', 'email' => 'jefe@x.co', 'rol_id' => $this->supervisor->id, 'es_super_admin' => true]);
        RangoDeUsuarios::olvidar();
    }

    private function migrar(): void
    {
        (require database_path('migrations/2026_12_18_000001_el_rol_trae_mas_modulos.php'))->up();
    }

    private function prendidos(Usuario $u): array
    {
        return array_values(array_filter(array_keys(ModulosDeVenta::TODOS), fn ($c) => (bool) $u->fresh()->getAttribute($c)));
    }

    /** La de "el rol puede traer todo", que corre después de la del Operario. */
    private function migrarTodo(): void
    {
        (require database_path('migrations/2026_12_18_000003_el_rol_puede_traer_todo.php'))->up();
    }

    private function crear(array $mas): Usuario
    {
        $r = $this->actingAs($this->jefe)->postJson('/api/usuarios', $mas + [
            'nombre' => 'Nuevo', 'email' => uniqid() . '@x.co', 'password' => '12345678', 'password_confirmation' => '12345678',
        ])->assertCreated();

        return Usuario::find($r->json('id'));
    }

    public function test_un_operario_nuevo_arranca_con_sus_modulos(): void
    {
        $this->migrar();
        $u = $this->crear(['rol_id' => $this->operario->id]);

        $this->assertEqualsCanonicalizing(self::DEL_OPERARIO, $this->prendidos($u));
        $this->assertNull($u->fresh()->modulos_ajustados);
        $this->assertSame('operario', $u->fresh()->rol);
    }

    public function test_a_un_operario_se_le_da_cualquier_modulo_y_se_le_quita_lo_que_trae(): void
    {
        $this->migrar();
        $u = $this->crear(['rol_id' => $this->operario->id, 'acceso_ordenes' => true, 'acceso_compras' => false,
            'acceso_nomina' => true, 'acceso_despacho' => true, 'acceso_costos' => true]);

        $u = $u->fresh();
        // Órdenes sin Nueva orden: cada módulo por su lado.
        $this->assertTrue($u->acceso_ordenes);
        $this->assertFalse($u->acceso_nueva_orden);
        $this->assertFalse($u->acceso_compras);
        $this->assertEquals(['acceso_ordenes' => true, 'acceso_compras' => false, 'acceso_nomina' => true,
            'acceso_despacho' => true, 'acceso_costos' => true], $u->modulos_ajustados);
        $this->assertTrue($u->acceso_nomina && $u->acceso_despacho && $u->acceso_costos);
    }

    public function test_descontar_telas_se_guarda_al_crear(): void
    {
        // Antes se validaba pero no se guardaba: había que volver a entrar a editar.
        $u = $this->crear(['rol_id' => $this->operario->id, 'acceso_telas' => true]);

        $this->assertTrue($u->fresh()->acceso_telas);
    }

    public function test_quien_no_usa_el_programa_no_lleva_modulos_hasta_que_entra(): void
    {
        $this->migrar();
        $u = $this->crear(['rol_id' => $this->operario->id, 'no_usa_programa' => true, 'acceso_reserva' => true]);
        $this->assertSame([], $this->prendidos($u));

        // Cambiar el rol tampoco se los prende.
        ModulosDeVenta::aplicar($u->fresh());
        $this->assertSame([], $this->prendidos($u));

        $this->actingAs($this->jefe)->putJson("/api/usuarios/{$u->id}", [
            'no_usa_programa' => false, 'email' => 'ya@x.co', 'password' => '12345678', 'password_confirmation' => '12345678',
        ])->assertOk();
        $this->assertEqualsCanonicalizing(self::DEL_OPERARIO, $this->prendidos($u));
    }

    public function test_cambiar_los_modulos_del_rol_le_llega_a_quien_no_lo_ajusto(): void
    {
        $this->migrar();
        $sigue = $this->crear(['rol_id' => $this->operario->id]);
        $suyo  = $this->crear(['rol_id' => $this->operario->id, 'acceso_surtir' => false]);

        $this->actingAs($this->jefe)->patchJson("/api/roles/{$this->operario->id}", [
            'modulos_venta' => ['acceso_produccion', 'acceso_surtir', 'acceso_ordenes'],
        ])->assertOk();

        $this->assertEqualsCanonicalizing(['acceso_produccion', 'acceso_surtir', 'acceso_ordenes'], $this->prendidos($sigue));
        $this->assertEqualsCanonicalizing(['acceso_produccion', 'acceso_ordenes'], $this->prendidos($suyo));
    }

    public function test_un_rol_propio_se_crea_con_lo_que_uno_quiera_y_la_persona_sale_tal_cual(): void
    {
        // Usuario, 2026-12-18: "que yo cree otro rol, le ponga los módulos que yo
        // quiera y lo configure, y luego lo elija y se me cree tal cual".
        $trae = ['acceso_ordenes', 'ordenes_solo_suyas', 'acceso_finanzas', 'acceso_reportes', 'acceso_comisiones',
            'paga_comisiones', 'acceso_produccion', 'gestiona_produccion', 'facturacion', 'acceso_redes'];
        $id = $this->actingAs($this->jefe)->postJson('/api/roles', [
            'nombre' => 'Administrador de planta', 'arquetipo' => 'taller', 'modulos_venta' => $trae,
        ])->assertCreated()->json('id');

        $u = $this->crear(['rol_id' => $id]);
        $this->assertEqualsCanonicalizing($trae, $this->prendidos($u));
        $this->assertNull($u->fresh()->modulos_ajustados);

        // Quitarle algo al rol le llega, menos lo que a la persona se le dio aparte.
        $this->putJson("/api/usuarios/{$u->id}", ['acceso_nomina' => true, 'acceso_redes' => false])->assertOk();
        $this->patchJson("/api/roles/{$id}", ['modulos_venta' => ['acceso_ordenes', 'acceso_redes']])->assertOk();
        $this->assertEqualsCanonicalizing(['acceso_ordenes', 'acceso_nomina'], $this->prendidos($u));
        $this->assertSame(1, collect($this->getJson('/api/roles')->json())->firstWhere('id', $id)['usuarios_count']);
    }

    public function test_un_rol_no_da_las_reglas_de_bonificacion_ni_super_admin(): void
    {
        foreach (['acceso_reglas_comision', 'es_super_admin', 'cualquier_cosa'] as $c) {
            $this->actingAs($this->jefe)->patchJson("/api/roles/{$this->operario->id}", ['modulos_venta' => [$c]])->assertStatus(422);
        }
    }

    public function test_lo_prendido_por_otro_camino_no_se_pierde_al_cambiar_el_rol(): void
    {
        $u = $this->crear(['rol_id' => $this->operario->id]);
        // Encargos → quién revisa escribe las columnas directo.
        Usuario::whereKey($u->id)->update(['revisa_encargos' => true, 'acceso_encargos' => true]);

        $this->actingAs($this->jefe)->patchJson("/api/roles/{$this->operario->id}", ['modulos_venta' => ['acceso_compras']])->assertOk();

        $this->assertEqualsCanonicalizing(['acceso_compras', 'revisa_encargos', 'acceso_encargos'], $this->prendidos($u));
    }

    public function test_finanzas_reportes_y_pagar_bonificaciones_van_con_su_permiso(): void
    {
        $sin = Usuario::create(['nombre' => 'Sin', 'rol_id' => $this->operario->id]);
        $con = Usuario::create(['nombre' => 'Con', 'rol_id' => $this->operario->id,
            'acceso_finanzas' => true, 'acceso_reportes' => true, 'acceso_comisiones' => true, 'paga_comisiones' => true]);
        $mira = Usuario::create(['nombre' => 'Mira', 'rol_id' => $this->operario->id, 'acceso_comisiones' => true]);

        $codigo = fn (Usuario $u, string $metodo, string $url) => $this->actingAs($u->fresh())->json($metodo, $url)->status();
        foreach ([['GET', '/api/finanzas/ajustes'], ['GET', '/api/stats/vendedores'], ['GET', '/api/reportes/ventas'],
            ['POST', '/api/comisiones/pagar-meses'], ['POST', '/api/comisiones/metas']] as [$m, $url]) {
            $this->assertSame(403, $codigo($sin, $m, $url), "sin: $url");
            // Pasa el permiso (que después falle por las tablas que faltan aquí da igual).
            $this->assertNotSame(403, $codigo($con, $m, $url), "con: $url");
        }
        $this->assertSame(403, $codigo($mira, 'POST', '/api/comisiones/pagar-meses'));
        // Cambiar las reglas y la gente sigue siendo de supervisores.
        $this->assertSame(403, $codigo($con, 'POST', '/api/comisiones/reglas'));
        $this->assertSame(403, $codigo($con, 'GET', '/api/usuarios'));
    }

    public function test_quien_revisa_encargos_siempre_puede_abrir_el_modulo(): void
    {
        $u = $this->crear(['rol_id' => $this->vendedor->id, 'revisa_encargos' => true, 'acceso_encargos' => false,
            'independiente' => true]);
        $this->assertTrue($u->fresh()->acceso_encargos);

        $this->actingAs($this->jefe)->putJson("/api/usuarios/{$u->id}", ['acceso_encargos' => false])->assertOk();
        $this->assertTrue($u->fresh()->acceso_encargos);

        $this->actingAs($this->jefe)->putJson("/api/usuarios/{$u->id}", ['acceso_encargos' => false, 'revisa_encargos' => false])->assertOk();
        $this->assertFalse($u->fresh()->acceso_encargos);
        $this->assertFalse((bool) $u->fresh()->revisa_encargos);
    }

    public function test_la_migracion_no_le_cambia_nada_a_nadie_mas(): void
    {
        // Un vendedor sin Reserva y con Caja; un conductor con Compras; un
        // supervisor con Producción; un rol al que ya se le escogieron módulos.
        $asesor = Rol::create(['clave' => 'asesor', 'nombre' => 'Asesor', 'arquetipo' => 'vendedor', 'modulos_venta' => ['acceso_ordenes']]);
        $conductor = Rol::create(['clave' => 'conductor', 'nombre' => 'Conductor', 'arquetipo' => 'conductor']);
        $gente = [];
        foreach ([
            [$this->vendedor, ['acceso_nueva_orden', 'acceso_ordenes', 'acceso_caja', 'acceso_traslado', 'acceso_compras']],
            [$conductor, ['acceso_compras', 'acceso_reserva']],
            [$this->supervisor, array_merge(self::VENTA, ['acceso_produccion', 'acceso_surtir'])],
            [$asesor, ['acceso_ordenes', 'acceso_proveedores']],
            [$asesor, []],
        ] as [$rol, $tiene]) {
            // Y lo que se da por persona, que ningún rol traía.
            $tiene = array_merge($tiene, ['acceso_nomina', 'acceso_costos', 'acceso_redes', 've_todas_ordenes']);
            $u = Usuario::create(['nombre' => 'X', 'rol_id' => $rol->id] + array_fill_keys($tiene, true));
            $gente[] = [$u, $tiene];
        }
        // Finanzas sin ser supervisor no servía de nada: se apaga, no se abre.
        $dormida = Usuario::create(['nombre' => 'D', 'rol_id' => $this->vendedor->id, 'acceso_finanzas' => true]);

        $this->migrar();
        $this->migrarTodo();
        $this->assertFalse($dormida->fresh()->acceso_finanzas);

        foreach ($gente as [$u, $tiene]) {
            $this->assertEqualsCanonicalizing($tiene, $this->prendidos($u));
            // Y vuelto a calcular desde el rol y los ajustes da lo mismo.
            ModulosDeVenta::aplicar($u->fresh());
            $this->assertEqualsCanonicalizing($tiene, $this->prendidos($u));
        }
        $this->assertContains('acceso_traslado', $asesor->fresh()->modulos_venta);
    }

    public function test_la_migracion_le_da_lo_suyo_al_operario_sin_quitarle_nada(): void
    {
        $usa = Usuario::create(['nombre' => 'Usa', 'rol_id' => $this->operario->id] + array_fill_keys(self::VENTA, true));
        $no  = Usuario::create(['nombre' => 'No', 'rol_id' => $this->operario->id, 'no_usa_programa' => true] + array_fill_keys(self::VENTA, true));

        $this->migrar();

        $this->assertEqualsCanonicalizing(array_merge(self::VENTA, self::DEL_OPERARIO), $this->prendidos($usa));
        $this->assertEqualsCanonicalizing(array_fill_keys(self::VENTA, true), $usa->fresh()->modulos_ajustados);
        $this->assertSame([], $this->prendidos($no));
        $this->assertNull(DB::table('usuarios')->where('id', $no->id)->value('modulos_ajustados'));
    }
}
