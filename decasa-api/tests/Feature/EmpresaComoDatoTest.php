<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Tienda;
use App\Models\Usuario;
use App\Support\AnexoGarantiaTexto;
use App\Support\CachesDePeticion;
use App\Support\EmpresaActual;
use App\Support\PlantillasDocumento;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Fase 5, primer paso (usuario, 2026-12-23): SODEGE es el programa y Decasa la
 * primera empresa que lo usa. "No tiene que haber datos predeterminados en el
 * código de una empresa en particular": el nombre y el logo salen de la tabla
 * `empresas`, y a Decasa no le cambia nada.
 *
 * El esquema se monta a mano (el historial de migraciones no corre en SQLite),
 * pero la tabla `empresas` sale de su migración de verdad.
 */
class EmpresaComoDatoTest extends TestCase
{
    private const MIGRACION = 'database/migrations/2026_12_27_000001_empresas.php';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('ciudad')->nullable(); $t->boolean('activa')->default(true);
            $t->timestamp('created_at')->nullable();
        });
        (require base_path('database/migrations/2026_10_22_000001_crear_plantillas_documento.php'))->up();
    }

    private function migrar(): void
    {
        (require base_path(self::MIGRACION))->up();
        CachesDePeticion::olvidarTodo();
    }

    private function usuario(string $rol, array $mas = []): Usuario
    {
        return Usuario::create(['nombre' => ucfirst($rol), 'email' => "$rol@d.com", 'password' => 'x', 'rol' => $rol, 'created_at' => now(), ...$mas]);
    }

    public function test_la_migracion_deja_a_decasa_como_empresa_1_y_le_pone_su_empresa_a_todos(): void
    {
        $antes = $this->usuario('vendedor');
        $norte = Tienda::create(['nombre' => 'Decasa Norte']);

        $this->migrar();

        $decasa = Empresa::find(1);
        $this->assertSame('Decasa', $decasa->nombre);
        $this->assertSame('Decasa Muebles y Decoración', $decasa->nombre_completo);
        $this->assertSame('img/logo.avif', $decasa->logo);
        $this->assertSame(1, (int) DB::table('usuarios')->where('id', $antes->id)->value('empresa_id'));
        $this->assertSame(1, (int) DB::table('tiendas')->where('id', $norte->id)->value('empresa_id'));

        // Lo que se crea después también queda en su empresa, sin que nadie lo diga.
        $nuevo = $this->usuario('supervisor');
        $this->assertSame(1, (int) $nuevo->fresh()->empresa_id);

        // Correrla otra vez no crea otra empresa.
        $this->migrar();
        $this->assertSame(1, Empresa::count());
    }

    public function test_si_ya_habian_guardado_los_datos_de_la_empresa_el_nombre_sale_de_ahi(): void
    {
        DB::table('plantillas_documento')->insert([
            'clave' => 'empresa', 'version' => '2026-11-01',
            'contenido' => json_encode(['nombre' => 'Decasa SAS', 'nombre_completo' => 'Decasa Muebles SAS']),
            'created_at' => now(),
        ]);

        $this->migrar();

        $this->assertSame('Decasa SAS', Empresa::find(1)->nombre);
        $this->assertSame('Decasa Muebles SAS', Empresa::find(1)->nombre_completo);
    }

    public function test_a_decasa_le_salen_los_mismos_textos_de_siempre(): void
    {
        $this->migrar();
        $vendedor = $this->usuario('vendedor');

        $this->actingAs($vendedor)->getJson('/api/textos-del-negocio')->assertOk()
            ->assertJsonPath('empresa.nombre', 'Decasa')
            ->assertJsonPath('empresa.nombre_completo', 'Decasa Muebles y Decoración');

        $this->assertSame(
            'Garantías e instructivo de uso de los productos adquiridos en Decasa Muebles y Decoración',
            AnexoGarantiaTexto::titulo(),
        );
        $this->assertSame('Decasa', PlantillasDocumento::deFabrica('orden_entrega')['contenido']['pie']);
        $this->assertSame('Norte', EmpresaActual::sinNombreDeEmpresa('Decasa Norte'));
        $this->assertSame('Tienda Virtual', EmpresaActual::sinNombreDeEmpresa('Tienda Virtual'));
        $this->assertSame('Decasa', EmpresaActual::sinNombreDeEmpresa('Decasa'));
    }

    public function test_sin_empresas_el_codigo_no_trae_el_nombre_de_ninguna(): void
    {
        $this->assertSame(EmpresaActual::SIN_NOMBRE, EmpresaActual::nombre());
        $this->assertNull(EmpresaActual::id());
        $this->assertStringNotContainsString('Decasa', AnexoGarantiaTexto::titulo());
        $this->assertSame(EmpresaActual::SIN_NOMBRE, PlantillasDocumento::empresa()['nombre']);
    }

    public function test_cambiar_los_datos_de_la_empresa_en_gestion_cambia_tambien_su_nombre(): void
    {
        $this->migrar();
        $jefa = $this->usuario('supervisor');

        $datos = PlantillasDocumento::empresa();
        $datos['nombre'] = 'Casa Linda';
        $datos['nombre_completo'] = 'Casa Linda Hogar';

        $this->actingAs($jefa)->putJson('/api/plantillas-documento/empresa', ['contenido' => $datos])
            ->assertOk()->assertJsonPath('cambio', true);

        $this->assertSame('Casa Linda', Empresa::find(1)->nombre);
        $this->assertSame('Casa Linda Hogar', Empresa::find(1)->nombre_completo);
    }

    public function test_cada_persona_ve_su_propia_empresa(): void
    {
        $this->migrar();
        $otra = Empresa::create(['nombre' => 'Cerrajería Llave', 'slug' => 'llave', 'nombre_completo' => 'Cerrajería La Llave']);

        $deDecasa = $this->usuario('vendedor');
        // La empresa no se escoge desde afuera (no está en $fillable): la pone el sistema.
        $deLaOtra = $this->usuario('supervisor', ['empresa_id' => $otra->id]);
        $this->assertSame(1, (int) $deLaOtra->fresh()->empresa_id);
        $deLaOtra->forceFill(['empresa_id' => $otra->id])->save();
        $this->assertSame($otra->id, (int) $deLaOtra->fresh()->empresa_id);

        $this->actingAs($deLaOtra)->getJson('/api/textos-del-negocio')->assertOk()
            ->assertJsonPath('empresa.nombre', 'Cerrajería Llave');

        CachesDePeticion::olvidarTodo();
        $this->actingAs($deDecasa)->getJson('/api/textos-del-negocio')->assertOk()
            ->assertJsonPath('empresa.nombre', 'Decasa');

        // Al entrar todavía no hay sesión: se le pasa la empresa de quien entra.
        $this->assertSame('Cerrajería La Llave', EmpresaActual::paraLaApp($otra->id)['nombre_completo']);
    }
}
