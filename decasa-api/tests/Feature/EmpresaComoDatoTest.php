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

    // ── El logo desde Gestión (Fase 5, usuario 2026-12-23) ─────────────────────

    public function test_el_logo_se_cambia_en_datos_de_la_empresa(): void
    {
        $this->migrar();
        $jefa = $this->usuario('supervisor');

        // De entrada trae el de hoy (el archivo del servidor), así guardar sin
        // tocarlo no lo cambia.
        $datos = PlantillasDocumento::empresa();
        $this->assertSame('img/logo.avif', $datos['logo']);
        $datos['nit'] = '900.123.456-7';
        $this->actingAs($jefa)->putJson('/api/plantillas-documento/empresa', ['contenido' => $datos])->assertOk();
        $this->assertSame('img/logo.avif', Empresa::find(1)->logo);

        // Uno subido desde la pantalla (Cloudinary) queda como el de la empresa.
        $nuevo = 'https://res.cloudinary.com/demo/image/upload/v1/decasa/empresa/logo.png';
        $datos['logo'] = $nuevo;
        $this->actingAs($jefa)->putJson('/api/plantillas-documento/empresa', ['contenido' => $datos])
            ->assertOk()->assertJsonPath('cambio', true);
        $this->assertSame($nuevo, Empresa::find(1)->logo);
        CachesDePeticion::olvidarTodo();
        $this->assertSame($nuevo, EmpresaActual::paraLaApp()['logo_url']);

        // Y se puede quitar: los PDF salen sin logo.
        $datos['logo'] = '';
        $this->actingAs($jefa)->putJson('/api/plantillas-documento/empresa', ['contenido' => $datos])->assertOk();
        $this->assertNull(Empresa::find(1)->logo);
        CachesDePeticion::olvidarTodo();
        $this->assertNull(EmpresaActual::paraLaApp()['logo_url']);
        $this->assertNull(EmpresaActual::logoParaPdf());
    }

    public function test_el_logo_solo_puede_ser_una_imagen_subida_desde_aqui(): void
    {
        $this->migrar();
        $jefa = $this->usuario('supervisor');
        $datos = PlantillasDocumento::empresa();

        // El servidor la descarga para los PDF: nada de enlaces de otros sitios
        // ni de direcciones internas.
        foreach (['https://otro-sitio.com/logo.png', 'http://res.cloudinary.com/demo/image/upload/logo.png', 'img/otro.png'] as $malo) {
            $datos['logo'] = $malo;
            $this->actingAs($jefa)->putJson('/api/plantillas-documento/empresa', ['contenido' => $datos])
                ->assertStatus(422)->assertJsonValidationErrors('logo');
        }
        $this->assertSame('img/logo.avif', Empresa::find(1)->logo);

        // Un vendedor no cambia los datos de la empresa.
        $datos['logo'] = 'https://res.cloudinary.com/demo/image/upload/logo.png';
        $this->actingAs($this->usuario('vendedor'))->putJson('/api/plantillas-documento/empresa', ['contenido' => $datos])
            ->assertForbidden();
    }

    public function test_el_logo_del_servidor_sale_con_la_direccion_de_la_api_y_el_de_cloudinary_en_png(): void
    {
        $this->migrar();
        config(['app.url' => 'https://api.ejemplo.com']);

        // En Render la petición llega sin el https del proxy: la dirección sale de APP_URL.
        $this->assertSame('https://api.ejemplo.com/img/logo.avif', EmpresaActual::paraLaApp()['logo_url']);

        // Los PDF piden el de Cloudinary en PNG (DomPDF no pinta WEBP ni HEIC) y sin pesar de más.
        $this->assertSame(
            'https://res.cloudinary.com/demo/image/upload/f_png,w_600,c_limit/v1/decasa/empresa/logo.webp',
            EmpresaActual::comoPng('https://res.cloudinary.com/demo/image/upload/v1/decasa/empresa/logo.webp')
        );
        $this->assertSame('https://bucket.s3.amazonaws.com/logo.png', EmpresaActual::comoPng('https://bucket.s3.amazonaws.com/logo.png'));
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
