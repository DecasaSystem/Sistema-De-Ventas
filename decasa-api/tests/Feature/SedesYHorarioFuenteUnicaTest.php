<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\RangoFechas;
use App\Support\SedesYHorario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Sedes y horario de atención con una sola fuente (usuario, 2026-12-09).
 *
 * Lo que importa:
 *  - la migración marca como sedes públicas solo las que el cliente puede
 *    visitar, siembra el horario y apaga las filas repetidas de Herramientas;
 *  - las sedes públicas nunca traen fábrica, virtual, feria, independientes ni
 *    cerradas, y no llevan el teléfono (es interno);
 *  - el horario se valida (cierre después de abrir, última cita adentro);
 *  - Herramientas arma Sedes y Horario solas, con los días especiales.
 *
 * El esquema de `tiendas` se monta como estaba antes y se le corre la
 * migración de verdad encima.
 */
class SedesYHorarioFuenteUnicaTest extends TestCase
{
    private const MIGRACION = 'database/migrations/2026_12_10_000001_sedes_y_horario_fuente_unica.php';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('no_usa_programa')->default(false);
            $t->unsignedBigInteger('tienda_default_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('tiendas', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('ciudad')->nullable(); $t->string('direccion')->nullable();
            $t->string('telefono')->nullable(); $t->boolean('activa')->default(true); $t->date('cerrada_en')->nullable();
            $t->boolean('es_fabrica')->default(false); $t->boolean('es_independientes')->default(false);
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('configuracion', function (Blueprint $t) {
            $t->string('clave')->primary(); $t->text('valor');
        });
        Schema::create('herramientas', function (Blueprint $t) {
            $t->id(); $t->string('clave')->nullable(); $t->string('seccion', 60)->default('General');
            $t->string('titulo', 120); $t->string('tipo', 20)->default('texto'); $t->text('contenido');
            $t->string('subtitulo', 200)->nullable(); $t->string('icono', 60)->nullable();
            $t->boolean('activo')->default(true); $t->unsignedSmallInteger('orden')->default(0); $t->timestamps();
        });

        // Como están en producción (2026-12-09).
        DB::table('tiendas')->insert([
            ['id' => 1, 'nombre' => 'Decasa Norte', 'ciudad' => 'Armenia', 'direccion' => 'Avenida Bolívar # 16 N 26', 'telefono' => '3001111111', 'activa' => true, 'es_fabrica' => false, 'es_independientes' => false],
            ['id' => 2, 'nombre' => 'Decasa El Edén', 'ciudad' => 'Armenia', 'direccion' => 'Km 2 vía El Edén', 'telefono' => '3002222222', 'activa' => true, 'es_fabrica' => false, 'es_independientes' => false],
            ['id' => 3, 'nombre' => 'Decasa Jardines', 'ciudad' => 'Armenia', 'direccion' => 'Km 1 vía Jardines', 'telefono' => null, 'activa' => true, 'es_fabrica' => false, 'es_independientes' => false],
            ['id' => 4, 'nombre' => 'Decasa Unicentro Pereira', 'ciudad' => 'Pereira', 'direccion' => 'CC Unicentro, Cra. 14 #11-93', 'telefono' => null, 'activa' => true, 'es_fabrica' => false, 'es_independientes' => false],
            ['id' => 5, 'nombre' => 'Decasa Circunvalar', 'ciudad' => 'Pereira', 'direccion' => 'Cra. 14 #11-93', 'telefono' => null, 'activa' => false, 'es_fabrica' => false, 'es_independientes' => false],
            ['id' => 6, 'nombre' => 'Bodega Fábrica', 'ciudad' => 'Armenia', 'direccion' => 'Zona industrial', 'telefono' => null, 'activa' => true, 'es_fabrica' => true, 'es_independientes' => false],
            ['id' => 7, 'nombre' => 'Tienda Virtual', 'ciudad' => null, 'direccion' => null, 'telefono' => null, 'activa' => true, 'es_fabrica' => false, 'es_independientes' => false],
            ['id' => 8, 'nombre' => 'Independientes', 'ciudad' => 'Armenia', 'direccion' => 'Varias', 'telefono' => null, 'activa' => true, 'es_fabrica' => false, 'es_independientes' => true],
            ['id' => 10, 'nombre' => 'Feria', 'ciudad' => 'Armenia', 'direccion' => 'Centro de convenciones', 'telefono' => null, 'activa' => true, 'es_fabrica' => false, 'es_independientes' => false],
        ]);

        $h = fn ($seccion, $titulo, $tipo, $contenido, $orden) => [
            'seccion' => $seccion, 'titulo' => $titulo, 'tipo' => $tipo, 'contenido' => $contenido,
            'activo' => true, 'orden' => $orden, 'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('herramientas')->insert([
            $h('Sedes', 'Av. Bolívar', 'direccion', 'Avenida Bolívar # 16 N 26, Armenia, Quindío', 10),
            $h('Sedes', 'Unicentro Pereira', 'direccion', 'C.C. Unicentro, Pereira, Risaralda', 20),
            $h('Textos rápidos', 'Horario de atención', 'texto', "Lunes a Viernes: 8:00 am – 5:00 pm", 10),
            $h('Textos rápidos', 'Formas de pago', 'texto', 'Efectivo, transferencia, tarjeta y ADDI', 20),
        ]);

        (require base_path(self::MIGRACION))->up();
    }

    private function usuario(string $rol): Usuario
    {
        return Usuario::create(['nombre' => $rol, 'email' => "$rol@d.com", 'password' => 'x', 'rol' => $rol, 'created_at' => now()]);
    }

    // ── La migración ─────────────────────────────────────────────────────────

    public function test_la_migracion_marca_solo_las_sedes_que_el_cliente_puede_visitar(): void
    {
        $visibles = DB::table('tiendas')->where('visible_publico', true)->orderBy('id')->pluck('id')->all();
        // Circunvalar (5) tiene dirección: queda marcada, pero está cerrada.
        $this->assertSame([1, 2, 3, 4, 5], array_map('intval', $visibles));

        $nombres = DB::table('tiendas')->whereNotNull('nombre_publico')->pluck('nombre_publico', 'id')->all();
        $this->assertEquals([1 => 'Av. Bolívar', 2 => 'Vía El Edén', 3 => 'Vía Jardines', 4 => 'Unicentro'], $nombres);
    }

    public function test_la_migracion_siembra_el_horario_y_apaga_las_herramientas_repetidas(): void
    {
        $this->assertSame([
            'lunes_a_viernes'     => ['abre' => '08:00', 'cierra' => '17:00', 'ultima_cita' => '16:00'],
            'sabado'              => ['abre' => '08:00', 'cierra' => '12:00', 'ultima_cita' => '11:00'],
            'domingo'             => null,
            'cerrado_en_festivos' => true,
        ], SedesYHorario::horario());

        $activas = DB::table('herramientas')->where('activo', true)->pluck('titulo')->all();
        $this->assertSame(['Formas de pago'], $activas);
        $this->assertSame(4, DB::table('herramientas')->count(), 'No se borra nada');
    }

    public function test_correr_la_migracion_otra_vez_no_pisa_el_horario(): void
    {
        DB::table('configuracion')->where('clave', 'horario_atencion')->update(['valor' => json_encode([
            'lunes_a_viernes' => ['abre' => '09:00', 'cierra' => '18:00'], 'sabado' => null, 'domingo' => null,
        ])]);
        (require base_path(self::MIGRACION))->up();

        $this->assertSame('09:00', SedesYHorario::horario()['lunes_a_viernes']['abre']);
    }

    // ── Las sedes públicas ───────────────────────────────────────────────────

    public function test_las_sedes_publicas_no_traen_fabrica_virtual_feria_independientes_ni_cerradas(): void
    {
        // Aunque alguien marque la fábrica y la de independientes, no salen.
        DB::table('tiendas')->whereIn('id', [6, 8])->update(['visible_publico' => true]);

        $sedes = SedesYHorario::sedesPublicas();

        $this->assertSame([1, 2, 3, 4], array_column($sedes, 'id'));
        $this->assertSame('Av. Bolívar', $sedes[0]['nombre']);
        $this->assertSame('Avenida Bolívar # 16 N 26, Armenia', $sedes[0]['texto']);
        $this->assertStringStartsWith('https://www.google.com/maps/search/', $sedes[0]['maps_url']);
        // El teléfono es interno (usuario, 2026-12-09).
        $this->assertArrayNotHasKey('telefono', $sedes[0]);
    }

    public function test_sin_las_columnas_nuevas_no_hay_sedes_publicas_y_nada_revienta(): void
    {
        Schema::table('tiendas', fn (Blueprint $t) => $t->dropColumn(['visible_publico', 'nombre_publico', 'maps_url', 'horario']));

        $this->assertSame([], SedesYHorario::sedesPublicas());
    }

    // ── Herramientas ─────────────────────────────────────────────────────────

    public function test_herramientas_arma_sedes_y_horario_solas(): void
    {
        $data = $this->actingAs($this->usuario('vendedor'))->getJson('/api/herramientas')->assertOk()->json();

        $ids = array_column($data, 'id');
        $this->assertSame(['sede-1', 'sede-2', 'sede-3', 'sede-4'], array_values(array_filter($ids, fn ($i) => is_string($i) && str_starts_with($i, 'sede-'))));

        $horario = collect($data)->firstWhere('id', 'horario');
        $this->assertStringContainsString('Lunes a viernes: 8:00 am – 5:00 pm', $horario['contenido']);
        $this->assertStringContainsString('Sábados: 8:00 am – 12:00 pm', $horario['contenido']);
        $this->assertStringContainsString('Domingos y festivos: cerrado', $horario['contenido']);

        // La fila escrita a mano que quedó apagada no sale; la que no se repite, sí.
        $titulos = array_column($data, 'titulo');
        $this->assertSame(1, count(array_keys($titulos, 'Horario de atención')));
        $this->assertContains('Formas de pago', $titulos);

        // El horario va primero en su sección.
        $textos = array_values(array_filter($data, fn ($h) => $h['seccion'] === 'Textos rápidos'));
        $this->assertSame('horario', $textos[0]['id']);
    }

    public function test_gestion_de_herramientas_solo_ve_las_filas_editables(): void
    {
        $data = $this->actingAs($this->usuario('supervisor'))->getJson('/api/herramientas?todas=1')->assertOk()->json();

        $this->assertCount(4, $data);
        $this->assertFalse(collect($data)->contains(fn ($h) => is_string($h['id'])));
    }

    // ── El horario ───────────────────────────────────────────────────────────

    public function test_el_horario_se_valida(): void
    {
        $jefe = $this->usuario('supervisor');
        $base = [
            'lunes_a_viernes' => ['abre' => '8:00', 'cierra' => '16:35', 'ultima_cita' => '16:00'],
            'sabado'          => ['abre' => '08:00', 'cierra' => '12:00', 'ultima_cita' => null],
            'domingo'         => null,
            'cerrado_en_festivos' => true,
        ];

        $mal = $base; $mal['lunes_a_viernes']['cierra'] = '07:00';
        $this->actingAs($jefe)->patchJson('/api/ajustes-sistema', ['horario_atencion' => $mal])
            ->assertStatus(422)->assertJsonValidationErrors('horario_atencion.lunes_a_viernes.cierra');

        $mal = $base; $mal['sabado']['ultima_cita'] = '12:30';
        $this->actingAs($jefe)->patchJson('/api/ajustes-sistema', ['horario_atencion' => $mal])
            ->assertStatus(422)->assertJsonValidationErrors('horario_atencion.sabado.ultima_cita');

        $mal = $base; $mal['lunes_a_viernes']['abre'] = '25:00';
        $this->actingAs($jefe)->patchJson('/api/ajustes-sistema', ['horario_atencion' => $mal])
            ->assertStatus(422)->assertJsonValidationErrors('horario_atencion.lunes_a_viernes.abre');

        $mal = $base; unset($mal['domingo']);
        $this->actingAs($jefe)->patchJson('/api/ajustes-sistema', ['horario_atencion' => $mal])
            ->assertStatus(422)->assertJsonValidationErrors('horario_atencion.domingo');

        // Nada de lo malo quedó guardado.
        $this->assertSame('17:00', SedesYHorario::horario()['lunes_a_viernes']['cierra']);

        $this->actingAs($jefe)->patchJson('/api/ajustes-sistema', ['horario_atencion' => $base])
            ->assertOk()
            ->assertJsonPath('horario_atencion.lunes_a_viernes', ['abre' => '08:00', 'cierra' => '16:35', 'ultima_cita' => '16:00']);

        // Guardado en la forma exacta que leen los agentes.
        $this->assertSame(
            '{"lunes_a_viernes":{"abre":"08:00","cierra":"16:35","ultima_cita":"16:00"},"sabado":{"abre":"08:00","cierra":"12:00","ultima_cita":null},"domingo":null,"cerrado_en_festivos":true}',
            DB::table('configuracion')->where('clave', 'horario_atencion')->value('valor'),
        );
    }

    public function test_solo_un_supervisor_cambia_el_horario(): void
    {
        $this->actingAs($this->usuario('vendedor'))
            ->patchJson('/api/ajustes-sistema', ['horario_atencion' => SedesYHorario::horario()])
            ->assertForbidden();
    }

    // ── Gestión → Tiendas ────────────────────────────────────────────────────

    public function test_la_tienda_guarda_lo_que_se_le_dice_al_cliente(): void
    {
        $jefe = $this->usuario('supervisor');

        $this->actingAs($jefe)->patchJson('/api/tiendas/4', ['maps_url' => 'http://maps.app.goo.gl/x'])
            ->assertStatus(422)->assertJsonValidationErrors('maps_url');

        $this->actingAs($jefe)->patchJson('/api/tiendas/4', ['horario' => [
            'lunes_a_viernes' => ['abre' => '10:00', 'cierra' => '09:00'], 'sabado' => null, 'domingo' => null,
        ]])->assertStatus(422)->assertJsonValidationErrors('horario.lunes_a_viernes.cierra');

        $this->actingAs($jefe)->patchJson('/api/tiendas/4', [
            'nombre_publico' => 'Unicentro Pereira',
            'maps_url'       => 'https://maps.app.goo.gl/abc',
            'horario'        => [
                'lunes_a_viernes' => ['abre' => '10:00', 'cierra' => '20:00'],
                'sabado'          => ['abre' => '10:00', 'cierra' => '20:00'],
                'domingo'         => ['abre' => '11:00', 'cierra' => '19:00'],
                'cerrado_en_festivos' => false,
            ],
        ])->assertOk()->assertJsonPath('horario.domingo.abre', '11:00');

        $data = $this->actingAs($this->usuario('vendedor'))->getJson('/api/herramientas')->json();
        $sede = collect($data)->firstWhere('id', 'sede-4');
        $this->assertSame('Unicentro Pereira', $sede['titulo']);
        $this->assertSame('https://maps.app.goo.gl/abc', $sede['enlace']);
        $this->assertStringContainsString('Horario propio', $sede['subtitulo']);

        // Quitarla de lo público la saca de Herramientas.
        $this->actingAs($jefe)->patchJson('/api/tiendas/4', ['visible_publico' => false])->assertOk();
        $this->assertSame([1, 2, 3], array_column(SedesYHorario::sedesPublicas(), 'id'));
    }

    // ── Días especiales ──────────────────────────────────────────────────────

    public function test_los_dias_especiales_se_validan_y_salen_en_herramientas(): void
    {
        $jefe   = $this->usuario('supervisor');
        $pronto = RangoFechas::hoy()->addDays(3)->toDateString();
        $lejos  = RangoFechas::hoy()->addDays(40)->toDateString();

        $this->actingAs($jefe)->postJson('/api/dias-especiales', ['fecha' => $pronto, 'cerrado' => false, 'abre' => '12:00', 'cierra' => '08:00'])
            ->assertStatus(422)->assertJsonValidationErrors('cierra');
        $this->actingAs($jefe)->postJson('/api/dias-especiales', ['fecha' => $pronto, 'cerrado' => false])
            ->assertStatus(422)->assertJsonValidationErrors(['abre', 'cierra']);

        // Todas las sedes: abre medio día.
        $this->actingAs($jefe)->postJson('/api/dias-especiales', [
            'fecha' => $pronto, 'cerrado' => false, 'abre' => '8:00', 'cierra' => '12:00', 'nota' => 'Nochebuena',
        ])->assertCreated()->assertJsonPath('abre', '08:00');
        // Uno por día para todas.
        $this->actingAs($jefe)->postJson('/api/dias-especiales', ['fecha' => $pronto, 'cerrado' => true])
            ->assertStatus(422)->assertJsonValidationErrors('fecha');
        // Una sede cerrada ese mismo día (por inventario) sí se puede.
        $this->actingAs($jefe)->postJson('/api/dias-especiales', ['fecha' => $pronto, 'tienda_id' => 2, 'cerrado' => true, 'nota' => 'Inventario'])
            ->assertCreated();
        // Uno lejano no se avisa todavía.
        $this->actingAs($jefe)->postJson('/api/dias-especiales', ['fecha' => $lejos, 'cerrado' => true])->assertCreated();

        $this->actingAs($this->usuario('vendedor'))->postJson('/api/dias-especiales', ['fecha' => $pronto, 'cerrado' => true])
            ->assertForbidden();

        $data    = $this->actingAs($jefe)->getJson('/api/herramientas')->json();
        $horario = collect($data)->firstWhere('id', 'horario')['contenido'];
        $this->assertStringContainsString('8:00 am – 12:00 pm (Nochebuena)', $horario);
        // El de una sede va en su tarjeta, no en el horario general; el lejano, en ninguno.
        $this->assertStringNotContainsString('Inventario', $horario);
        $this->assertSame(1, substr_count($horario, ': 8:00 am – 12:00 pm (Nochebuena)'));

        $eden = collect($data)->firstWhere('id', 'sede-2');
        $this->assertStringContainsString('cerrado (Inventario)', $eden['subtitulo']);

        $this->assertCount(3, $this->actingAs($jefe)->getJson('/api/dias-especiales')->json());
    }
}
