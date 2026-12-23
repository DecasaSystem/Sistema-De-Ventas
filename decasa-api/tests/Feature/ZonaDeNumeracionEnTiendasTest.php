<?php

namespace Tests\Feature;

use App\Http\Controllers\OrdenController;
use App\Models\Orden;
use App\Models\Usuario;
use App\Support\CachesDePeticion;
use App\Support\ZonasDeNumeracion;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * La zona de numeración es un dato de la tienda (Fase 5, 2026-12-23).
 *
 * Antes OrdenController buscaba la tienda por su nombre en una lista escrita
 * en el código. Lo que no puede pasar al cambiarlo: que una orden de Decasa
 * tome un número de otra cuenta. Estas pruebas quitan la lista de prueba de
 * TestCase para comportarse como producción (solo manda la columna).
 */
class ZonaDeNumeracionEnTiendasTest extends TestCase
{
    private const MIGRACION = 'database/migrations/2026_12_27_000002_zona_de_numeracion_en_tiendas.php';

    /** Las tiendas de Decasa el 2026-12-23 (las de la lista y otras que no estaban). */
    private const TIENDAS = [
        1 => 'Decasa Norte', 2 => 'Decasa Vía El Edén', 3 => 'Decasa Vía Jardines', 4 => 'Bodega Fábrica',
        5 => 'Tienda Virtual', 6 => 'Independientes', 7 => 'Decasa Unicentro Pereira', 8 => 'Decasa Circunvalar',
        9 => 'Feria', 10 => 'decasa norte',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true); $t->timestamps();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('activa')->default(true); $t->date('cerrada_en')->nullable();
            $t->boolean('es_fabrica')->default(false); $t->boolean('es_independientes')->default(false); $t->timestamps();
        });
        Schema::create('configuracion', function (Blueprint $t) {
            $t->string('clave', 100)->primary(); $t->text('valor'); $t->timestamp('updated_at')->nullable();
        });
        Schema::create('orden_secuencias', function (Blueprint $t) {
            $t->string('grupo', 50)->primary(); $t->unsignedInteger('ultimo_numero')->default(0);
        });
        Schema::create('ordenes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tienda_id')->nullable(); $t->string('estado')->default('pendiente_anticipo');
            $t->decimal('valor_total', 12, 2)->default(0); $t->string('tipo')->default('venta');
            $t->unsignedInteger('numero_orden')->nullable(); $t->string('grupo_secuencia', 50)->nullable();
            $t->string('serie')->nullable(); $t->unsignedInteger('serie_numero')->nullable(); $t->timestamps();
        });
        Schema::create('orden_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->boolean('es_restauracion')->default(false); $t->timestamps();
        });

        foreach (self::TIENDAS as $id => $nombre) {
            DB::table('tiendas')->insert(['id' => $id, 'nombre' => $nombre]);
        }
        DB::table('orden_secuencias')->insert([
            ['grupo' => 'armenia', 'ultimo_numero' => 4500], ['grupo' => 'pereira', 'ultimo_numero' => 1330],
        ]);

        // Como en producción: sin la lista de nombres de las pruebas viejas.
        config(['numeracion.zonas_por_nombre' => [], 'numeracion.zona_por_defecto' => null]);
    }

    private function migrar(): void
    {
        (require base_path(self::MIGRACION))->up();
        CachesDePeticion::olvidarTodo();
    }

    private function numerar(int $tiendaId): Orden
    {
        $orden = Orden::create(['tienda_id' => $tiendaId, 'valor_total' => 1000000]);
        DB::table('orden_items')->insert(['orden_id' => $orden->id, 'created_at' => now(), 'updated_at' => now()]);
        OrdenController::asignarNumeroOrden($orden);

        return $orden->fresh();
    }

    public function test_la_migracion_deja_a_cada_tienda_en_el_consecutivo_que_tenia(): void
    {
        $this->migrar();

        $zonas = DB::table('tiendas')->orderBy('id')->pluck('grupo_secuencia', 'id')->all();
        $this->assertSame([
            1 => 'armenia', 2 => 'armenia', 3 => 'armenia', 4 => 'armenia', 5 => 'armenia', 6 => 'armenia',
            7 => 'pereira', 8 => 'pereira',
            9 => null,  // no estaba en la lista: numeraba con Armenia por la puerta de "sin grupo"
            10 => null, // el código comparaba el nombre exacto
        ], $zonas);
        $this->assertSame('armenia', DB::table('configuracion')->where('clave', 'numeracion_zona_por_defecto')->value('valor'));

        // Correrla otra vez no cambia nada ni repite la fila.
        $this->migrar();
        $this->assertSame(1, DB::table('configuracion')->where('clave', 'numeracion_zona_por_defecto')->count());
    }

    public function test_los_numeros_salen_igual_que_antes(): void
    {
        $this->migrar();

        $norte = $this->numerar(1);
        $this->assertSame([4501, 'armenia'], [$norte->numero_orden, $norte->grupo_secuencia]);
        $this->assertSame(1331, $this->numerar(7)->numero_orden);
        $this->assertSame(4502, $this->numerar(6)->numero_orden);   // Independientes
        $this->assertSame(1332, $this->numerar(8)->numero_orden);   // Circunvalar

        // Feria no estaba en la lista: sigue con Armenia, como antes.
        $feria = $this->numerar(9);
        $this->assertSame([4503, 'armenia'], [$feria->numero_orden, $feria->grupo_secuencia]);

        $this->assertSame(4503, (int) DB::table('orden_secuencias')->where('grupo', 'armenia')->value('ultimo_numero'));
        $this->assertSame(1332, (int) DB::table('orden_secuencias')->where('grupo', 'pereira')->value('ultimo_numero'));
    }

    public function test_renombrar_una_tienda_ya_no_la_saca_de_su_consecutivo(): void
    {
        $this->migrar();
        DB::table('tiendas')->where('id', 7)->update(['nombre' => 'Unicentro']);

        $orden = $this->numerar(7);

        $this->assertSame([1331, 'pereira'], [$orden->numero_orden, $orden->grupo_secuencia]);
    }

    public function test_un_consecutivo_nuevo_empieza_su_propia_cuenta(): void
    {
        $this->migrar();
        DB::table('tiendas')->insert(['id' => 20, 'nombre' => 'Manizales Centro', 'grupo_secuencia' => 'manizales']);

        $this->assertSame(1, $this->numerar(20)->numero_orden);
        $this->assertSame(2, $this->numerar(20)->numero_orden);
        $this->assertSame(4500, (int) DB::table('orden_secuencias')->where('grupo', 'armenia')->value('ultimo_numero'));
    }

    public function test_una_base_nueva_sin_armenia_no_recibe_zona_por_defecto_de_decasa(): void
    {
        DB::table('orden_secuencias')->delete();
        DB::table('tiendas')->delete();

        $this->migrar();

        $this->assertFalse(DB::table('configuracion')->where('clave', 'numeracion_zona_por_defecto')->exists());
        $this->assertSame(ZonasDeNumeracion::SIN_CONFIGURAR, ZonasDeNumeracion::porDefecto());
    }

    public function test_el_nombre_del_consecutivo_se_limpia_y_no_choca_con_las_series(): void
    {
        $this->assertSame('eje_cafetero', ZonasDeNumeracion::normalizar('  Eje Cafetero '));
        $this->assertSame('medellin', ZonasDeNumeracion::normalizar('Medellín'));
        $this->assertNull(ZonasDeNumeracion::normalizar(''));

        foreach (['FV2', 'r', 'cot_armenia', '¡¡'] as $malo) {
            try {
                ZonasDeNumeracion::normalizar($malo);
                $this->fail("Dejó pasar «{$malo}»");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_gestion_guarda_el_consecutivo_de_la_tienda(): void
    {
        $this->migrar();
        $sup = Usuario::create(['nombre' => 'Sup', 'email' => 's@d.com', 'password' => 'x', 'rol' => 'supervisor']);

        $this->actingAs($sup, 'sanctum')
            ->patchJson('/api/tiendas/9', ['grupo_secuencia' => 'Eje Cafetero'])
            ->assertOk()->assertJsonPath('grupo_secuencia', 'eje_cafetero');

        $this->actingAs($sup, 'sanctum')
            ->patchJson('/api/tiendas/9', ['grupo_secuencia' => 'FV2'])
            ->assertStatus(422);

        // Mandar el formulario sin el campo (app vieja) no se lo quita.
        $this->actingAs($sup, 'sanctum')
            ->patchJson('/api/tiendas/9', ['nombre' => 'Feria Navidad'])->assertOk();
        $this->assertSame('eje_cafetero', DB::table('tiendas')->where('id', 9)->value('grupo_secuencia'));

        $this->actingAs($sup, 'sanctum')
            ->patchJson('/api/tiendas/9', ['grupo_secuencia' => null])->assertOk();
        $this->assertNull(DB::table('tiendas')->where('id', 9)->value('grupo_secuencia'));
    }
}
