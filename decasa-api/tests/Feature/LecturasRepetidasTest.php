<?php

namespace Tests\Feature;

use App\Http\Middleware\RecordarLecturas;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Lo que se hizo para que cada carga vaya menos veces a la base (2026-12-23):
 * la misma pregunta se hace una vez por consulta (RecuerdaLecturas) y la sesión
 * se revisa en un solo viaje (PersonalAccessToken::findToken). Lo que cuidan
 * estas pruebas es que nunca salga un dato viejo ni entre quien no debe.
 */
class LecturasRepetidasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('cosas', function (Blueprint $t) { $t->id(); $t->string('nombre'); $t->integer('cantidad'); });
        DB::table('cosas')->insert(['nombre' => 'Sofá', 'cantidad' => 3]);
    }

    /** Corre $hacer dentro de una petición y dice cuántos SELECT llegaron a la base. */
    private function lecturas(callable $hacer, string $metodo = 'GET'): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        (new RecordarLecturas)->handle(Request::create('/x', $metodo), function () use ($hacer) {
            $hacer();
            return response('ok');
        });
        $n = count(array_filter(DB::getQueryLog(), fn ($q) => str_starts_with(strtolower($q['query']), 'select')));
        DB::disableQueryLog();

        return $n;
    }

    private function cantidad(): int
    {
        return (int) DB::table('cosas')->where('id', 1)->first()->cantidad;
    }

    public function test_la_misma_pregunta_va_una_sola_vez_y_con_otros_valores_no(): void
    {
        $this->assertSame(1, $this->lecturas(function () { $this->cantidad(); $this->cantidad(); $this->cantidad(); }));
        $this->assertSame(2, $this->lecturas(function () {
            DB::table('cosas')->where('id', 1)->get();
            DB::table('cosas')->where('id', 2)->get();
        }));
    }

    public function test_despues_de_escribir_se_lee_de_nuevo(): void
    {
        $this->lecturas(function () {
            $this->assertSame(3, $this->cantidad());
            DB::table('cosas')->where('id', 1)->update(['cantidad' => 9]);
            $this->assertSame(9, $this->cantidad());
            DB::table('cosas')->where('id', 1)->increment('cantidad');
            $this->assertSame(10, $this->cantidad());
            DB::statement('UPDATE cosas SET cantidad = 20');
            $this->assertSame(20, $this->cantidad());
        });
    }

    public function test_lo_que_se_deshace_no_queda_recordado(): void
    {
        $this->lecturas(function () {
            DB::beginTransaction();
            DB::table('cosas')->where('id', 1)->update(['cantidad' => 50]);
            $this->assertSame(50, $this->cantidad());
            DB::rollBack();
            $this->assertSame(3, $this->cantidad());
        });
    }

    public function test_cambiar_una_fila_no_dana_la_siguiente_lectura(): void
    {
        $this->lecturas(function () {
            $f = DB::table('cosas')->where('id', 1)->first();
            $f->cantidad = 999;
            $this->assertSame(3, $this->cantidad());
        });
    }

    public function test_al_guardar_algo_y_fuera_de_la_peticion_siempre_va_a_la_base(): void
    {
        $this->assertSame(2, $this->lecturas(function () { $this->cantidad(); $this->cantidad(); }, 'POST'));

        // Al terminar un GET no queda nada prendido.
        $this->lecturas(fn () => $this->cantidad());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->cantidad();
        $this->cantidad();
        $this->assertCount(2, DB::getQueryLog());
    }

    // ── La sesión en un solo viaje ──────────────────────────────────────────

    private function conSesion(): array
    {
        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true); $t->timestamp('created_at')->nullable();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id(); $t->morphs('tokenable'); $t->text('name'); $t->string('token', 64)->unique();
            $t->text('abilities')->nullable(); $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable(); $t->timestamps();
        });
        // Un token de otra persona antes, para que los dos números no coincidan.
        $otro = Usuario::create(['nombre' => 'Otro', 'email' => 'o@d.com', 'password' => 'x', 'rol' => 'vendedor']);
        $otro->createToken('app');
        $otro->createToken('app');
        $paola = Usuario::create(['nombre' => 'Paola', 'email' => 'p@d.com', 'password' => 'x', 'rol' => 'vendedor']);

        return [$paola, $paola->createToken('app')->plainTextToken];
    }

    public function test_el_token_y_su_duena_llegan_en_una_consulta(): void
    {
        [$paola, $texto] = $this->conSesion();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $token = Sanctum::personalAccessTokenModel()::findToken($texto);
        $this->assertSame('Paola', $token->tokenable->nombre);
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();

        // Igual que buscándolos por separado.
        $this->assertEquals($paola->fresh()->getAttributes(), $token->tokenable->getAttributes());
        $this->assertEquals($token->fresh()->getAttributes(), $token->getAttributes());
        $this->assertSame(['*'], $token->abilities);
    }

    public function test_un_token_malo_o_borrado_no_entra(): void
    {
        [$paola, $texto] = $this->conSesion();
        [$id, $secreto] = explode('|', $texto);
        $modelo = Sanctum::personalAccessTokenModel();

        $this->assertNull($modelo::findToken("$id|otracosa"));
        $this->assertNull($modelo::findToken('1|' . $secreto));      // el secreto de Paola con el número de otro
        $this->assertNull($modelo::findToken('999|' . $secreto));
        $this->assertNull($modelo::findToken('cualquiera'));
        $this->assertSame($paola->id, $modelo::findToken($secreto)->tokenable->id);   // sin número también sirve, como en Sanctum

        $paola->tokens()->delete();
        $this->assertNull($modelo::findToken($texto));
    }

    public function test_desactivar_o_borrar_a_alguien_le_cierra_la_puerta_de_una(): void
    {
        [$paola, $texto] = $this->conSesion();
        $entra = function () use ($texto) {
            $this->app['auth']->forgetGuards();
            return $this->withToken($texto)->getJson('/api/mensajes-de-ordenes/sin-leer')->status() !== 401;
        };

        $this->assertTrue($entra());
        DB::table('usuarios')->where('id', $paola->id)->update(['activo' => false]);
        $this->assertFalse($entra());
        DB::table('usuarios')->where('id', $paola->id)->delete();
        $this->assertFalse($entra());
    }
}
