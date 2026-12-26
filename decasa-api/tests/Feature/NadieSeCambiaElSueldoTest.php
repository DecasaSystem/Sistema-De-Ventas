<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\Usuario;
use App\Support\QuienCambiaElSueldo;
use App\Support\RangoDeUsuarios;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\EsquemaNomina;
use Tests\TestCase;

/**
 * El sueldo lo pone quien tiene Nómina, y nadie el suyo (auditoría de
 * seguridad, 2026-12-24: un supervisor sin Nómina se cambiaba el sueldo desde
 * la ficha de Trabajadores).
 */
class NadieSeCambiaElSueldoTest extends TestCase
{
    use EsquemaNomina;

    protected function setUp(): void
    {
        parent::setUp();
        $this->montarEsquemaNomina();

        Schema::table('roles', function (Blueprint $t) {
            $t->boolean('activo')->default(true); $t->integer('orden')->default(0); $t->timestamps();
        });
        Schema::table('usuarios', function (Blueprint $t) {
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->string('google_id')->nullable();
            foreach (['facturacion', 'independiente', 'acceso_costos', 'acceso_finanzas', 'acceso_compras'] as $c) {
                $t->boolean($c)->default(false);
            }
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('ciudad')->nullable(); $t->boolean('activa')->default(true);
            $t->boolean('es_independientes')->default(false); $t->boolean('comisiones_compartidas')->default(false); $t->timestamps();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo'); $t->string('titulo');
            $t->text('mensaje')->nullable(); $t->json('datos')->nullable(); $t->boolean('leida')->default(false);
            $t->boolean('urgente')->default(false); $t->timestamps();
        });
        (require database_path('migrations/2026_11_20_000002_modulos_de_venta_en_usuarios.php'))->up();
        (require database_path('migrations/2026_11_20_000003_super_admin_y_modulos_por_rol.php'))->up();

        Rol::create(['clave' => 'supervisor', 'nombre' => 'Supervisor', 'arquetipo' => 'supervisor']);
        Rol::create(['clave' => 'vendedor', 'nombre' => 'Vendedor', 'arquetipo' => 'vendedor']);
        DB::table('nomina_sueldos')->insert([
            ['id' => 1, 'nombre' => 'Normal', 'valor' => 60000],
            ['id' => 2, 'nombre' => 'Alto', 'valor' => 200000],
        ]);
    }

    private function supervisor(array $mas = []): Usuario
    {
        $u = Usuario::create($mas + ['nombre' => 'S' . uniqid(), 'email' => uniqid() . '@x.co', 'password' => 'x',
            'rol_id' => Rol::where('clave', 'supervisor')->value('id'), 'nomina_sueldo_id' => 1, 'nomina_desde' => '2026-01-01']);
        RangoDeUsuarios::olvidar();

        return $u->fresh();
    }

    public function test_un_supervisor_sin_nomina_no_toca_el_sueldo_de_nadie(): void
    {
        $ana  = $this->supervisor();
        $luis = $this->supervisor();

        $this->actingAs($ana)->putJson("/api/usuarios/{$ana->id}", ['nomina_sueldo_id' => 2])->assertForbidden();
        $this->actingAs($ana)->putJson("/api/usuarios/{$luis->id}", ['nomina_sueldo_id' => 2])->assertForbidden();
        $this->actingAs($ana)->putJson("/api/usuarios/{$luis->id}", ['periodicidad' => 'semanal'])->assertForbidden();
        $this->assertSame([1, 1], [$ana->fresh()->nomina_sueldo_id, $luis->fresh()->nomina_sueldo_id]);

        // Con el mismo sueldo de antes, guardar la ficha sigue funcionando.
        $this->actingAs($ana)->putJson("/api/usuarios/{$luis->id}", ['nombre' => 'Luis', 'nomina_sueldo_id' => 1, 'periodicidad' => 'quincenal'])
            ->assertOk();
        $this->assertSame('Luis', $luis->fresh()->nombre);
    }

    public function test_quien_tiene_nomina_cambia_a_los_demas_pero_no_lo_suyo(): void
    {
        $nomina = $this->supervisor(['acceso_nomina' => true]);
        $this->supervisor(['acceso_nomina' => true]);   // otra persona que sí se lo puede cambiar
        $luis   = $this->supervisor();
        $this->actingAs($nomina);

        $this->patchJson("/api/nomina/empleados/{$luis->id}", ['nomina_sueldo_id' => 2])->assertOk();
        $this->assertSame(2, $luis->fresh()->nomina_sueldo_id);

        foreach ([['nomina_sueldo_id' => 2], ['periodicidad' => 'diario'], ['nomina_desde' => '2025-01-01'], ['nomina_seguridad_social' => false]] as $cambio) {
            $this->patchJson("/api/nomina/empleados/{$nomina->id}", $cambio)->assertForbidden();
        }
        $this->putJson("/api/usuarios/{$nomina->id}", ['nomina_sueldo_id' => 2])->assertForbidden();

        // Metiéndose en un grupo tampoco, y no se cambia a nadie a medias.
        $this->patchJson('/api/nomina/empleados/lote', ['usuarios' => [$luis->id, $nomina->id], 'nomina_sueldo_id' => 2])->assertForbidden();
        $this->assertSame(1, $nomina->fresh()->nomina_sueldo_id);
        $this->patchJson('/api/nomina/empleados/lote', ['usuarios' => [$luis->id], 'nomina_sueldo_id' => 1])->assertOk();
    }

    public function test_guardar_la_ficha_propia_sin_mover_el_sueldo_si_deja(): void
    {
        $nomina = $this->supervisor(['acceso_nomina' => true]);
        $this->supervisor(['acceso_nomina' => true]);

        // La pantalla de Nómina manda siempre todos los campos.
        $this->assertNull(QuienCambiaElSueldo::porQueNo($nomina, $nomina, [
            'nomina_sueldo_id' => '1', 'nomina_bonificacion_id' => null, 'periodicidad' => 'quincenal',
            'nomina_desde' => '2026-01-01', 'nomina_auxilio' => true, 'nomina_seguridad_social' => true, 'nomina_eps' => 'Otra',
        ]));
    }

    public function test_si_nadie_mas_tiene_nomina_no_queda_trabado(): void
    {
        $sola = $this->supervisor(['acceso_nomina' => true]);

        $this->actingAs($sola)->patchJson("/api/nomina/empleados/{$sola->id}", ['nomina_sueldo_id' => 2])->assertOk();
    }
}
