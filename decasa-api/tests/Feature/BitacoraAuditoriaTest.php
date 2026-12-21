<?php

namespace Tests\Feature;

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Usuario;
use App\Support\RegistroAuditoria;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Bitácora de auditoría general (auditoría ERP 2026-12-21).
 *
 * Lo que importa: cada cambio de un registro que importa queda con quién y con
 * el valor de antes y de después; lo que se deshace en una transacción no
 * queda; dentro de una transacción se escribe de un solo golpe al confirmar
 * (cada consulta cuesta ~200 ms en producción); y la ve solo el super admin.
 */
class BitacoraAuditoriaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->unsignedBigInteger('rol_id')->nullable();
            $t->boolean('activo')->default(true); $t->boolean('es_super_admin')->default(false);
            $t->timestamps();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id(); $t->morphs('tokenable'); $t->string('name'); $t->string('token', 64)->unique();
            $t->text('abilities')->nullable(); $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable(); $t->timestamps();
        });
        Schema::create('clientes', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('cedula')->nullable(); $t->string('telefono')->nullable();
            $t->string('direccion')->nullable(); $t->timestamp('created_at')->nullable();
        });
        (require database_path('migrations/2026_12_21_000004_crear_auditoria.php'))->up();
    }

    private function usuario(string $nombre, string $rol = 'supervisor', bool $superAdmin = false): Usuario
    {
        return Usuario::forceCreate(['nombre' => $nombre, 'rol' => $rol, 'activo' => true, 'es_super_admin' => $superAdmin]);
    }

    public function test_un_cambio_queda_con_quien_y_el_valor_de_antes_y_despues(): void
    {
        $quien = $this->usuario('Daniela');
        $this->actingAs($quien);

        $c = Cliente::create(['nombre' => 'Ana Gómez', 'telefono' => '3001112233']);
        $c->update(['telefono' => '3009998877', 'direccion' => 'Cra 14 #11-93']);
        $c->update(['telefono' => '3009998877']); // no cambió nada: no se anota

        $filas = Auditoria::where('modelo', 'Cliente')->orderBy('id')->get();
        $this->assertCount(2, $filas);

        $this->assertSame('creado', $filas[0]->accion);
        $this->assertSame([null, 'Ana Gómez'], $filas[0]->cambios['nombre']);

        $this->assertSame('actualizado', $filas[1]->accion);
        $this->assertSame((int) $c->id, (int) $filas[1]->registro_id);
        $this->assertSame(['3001112233', '3009998877'], $filas[1]->cambios['telefono']);
        $this->assertSame([null, 'Cra 14 #11-93'], $filas[1]->cambios['direccion']);
        $this->assertArrayNotHasKey('nombre', $filas[1]->cambios, 'solo lo que cambió');
        $this->assertSame($quien->id, (int) $filas[1]->usuario_id);
        $this->assertSame('Daniela', $filas[1]->usuario_nombre);
    }

    public function test_borrar_deja_lo_que_tenia(): void
    {
        $c = Cliente::create(['nombre' => 'Pedro', 'cedula' => '1094']);
        $c->delete();

        $fila = Auditoria::where('accion', 'eliminado')->first();
        $this->assertSame(['1094', null], $fila->cambios['cedula']);
    }

    public function test_dentro_de_una_transaccion_se_escribe_de_un_solo_insert_al_confirmar(): void
    {
        $inserts = 0;
        DB::listen(function ($q) use (&$inserts) {
            if (str_starts_with(strtolower($q->sql), 'insert into "auditoria"')) $inserts++;
        });

        DB::transaction(function () {
            Cliente::create(['nombre' => 'Uno']);
            Cliente::create(['nombre' => 'Dos']);
            Cliente::create(['nombre' => 'Tres']);
            $this->assertSame(0, Auditoria::count(), 'nada se escribe antes de confirmar');
        });

        $this->assertSame(3, Auditoria::count());
        $this->assertSame(1, $inserts, 'un solo viaje a la base para los tres');
    }

    public function test_lo_que_se_deshace_no_queda_en_la_bitacora(): void
    {
        try {
            DB::transaction(function () {
                Cliente::create(['nombre' => 'No pasó']);
                throw new \RuntimeException('falla a mitad');
            });
        } catch (\RuntimeException) {
        }

        DB::transaction(fn () => Cliente::create(['nombre' => 'Sí pasó']));

        $this->assertSame(1, Auditoria::count());
        $this->assertSame([null, 'Sí pasó'], Auditoria::first()->cambios['nombre']);
    }

    public function test_un_punto_intermedio_deshecho_solo_quita_lo_suyo(): void
    {
        DB::transaction(function () {
            Cliente::create(['nombre' => 'Afuera']);
            try {
                DB::transaction(function () {
                    Cliente::create(['nombre' => 'Adentro']);
                    throw new \RuntimeException('se deshace solo lo de adentro');
                });
            } catch (\RuntimeException) {
            }
        });

        $this->assertSame(['Afuera'], Auditoria::get()->map(fn ($a) => $a->cambios['nombre'][1])->all());
    }

    /** `olvidarTodo()` a mitad de una transacción (Bonificaciones lo hace) no pierde nada. */
    public function test_limpiar_las_memorias_a_mitad_de_la_transaccion_no_pierde_nada(): void
    {
        DB::transaction(function () {
            Cliente::create(['nombre' => 'Antes']);
            \App\Support\CachesDePeticion::olvidarTodo();
            Cliente::create(['nombre' => 'Después']);
        });

        $this->assertSame(['Antes', 'Después'], Auditoria::orderBy('id')->get()->map(fn ($a) => $a->cambios['nombre'][1])->all());
    }

    /** Una de adentro confirmada y otra al mismo nivel deshecha: la primera queda. */
    public function test_lo_de_adentro_confirmado_queda_aunque_otra_de_adentro_se_deshaga(): void
    {
        DB::transaction(function () {
            DB::transaction(fn () => Cliente::create(['nombre' => 'Confirmado']));
            try {
                DB::transaction(function () {
                    Cliente::create(['nombre' => 'Deshecho']);
                    throw new \RuntimeException('falla');
                });
            } catch (\RuntimeException) {
            }
        });

        $this->assertSame(['Confirmado'], Auditoria::get()->map(fn ($a) => $a->cambios['nombre'][1])->all());
    }

    public function test_sin_anotar_no_deja_rastro(): void
    {
        RegistroAuditoria::sinAnotar(fn () => Cliente::create(['nombre' => 'Migración']));
        $this->assertSame(0, Auditoria::count());
    }

    public function test_la_contrasena_nunca_se_guarda_en_la_bitacora(): void
    {
        $u = $this->usuario('Martha', 'vendedor');
        $u->update(['password' => bcrypt('secreta')]);

        $fila = Auditoria::where('modelo', 'Usuario')->where('accion', 'actualizado')->first();
        $this->assertSame(['(oculto)', '(cambió)'], $fila->cambios['password']);
        $this->assertStringNotContainsString('$2y$', json_encode(Auditoria::pluck('cambios')));
    }

    public function test_la_ve_el_super_admin_y_no_un_supervisor_cualquiera(): void
    {
        $super = $this->usuario('Dueño', 'supervisor', true);
        $sup   = $this->usuario('Supervisora');
        $vend  = $this->usuario('Vendedor', 'vendedor');
        Cliente::create(['nombre' => 'Ana']);

        Sanctum::actingAs($vend);
        $this->getJson('/api/auditoria')->assertStatus(403);

        Sanctum::actingAs($sup);
        $this->getJson('/api/auditoria')->assertStatus(403);

        Sanctum::actingAs($super);
        $r = $this->getJson('/api/auditoria?modelo=Cliente')->assertOk();
        $this->assertSame('Clientes', $r->json('data.0.modelo_nombre'));
        $this->assertSame([null, 'Ana'], $r->json('data.0.cambios.nombre'));
    }

    public function test_sin_super_admin_la_ven_los_supervisores(): void
    {
        $sup = $this->usuario('Supervisora');
        Sanctum::actingAs($sup);
        $this->getJson('/api/auditoria')->assertOk();
    }

    public function test_filtra_por_campo_y_pagina_con_ver_mas(): void
    {
        $super = $this->usuario('Dueño', 'supervisor', true);
        $c = Cliente::create(['nombre' => 'Ana', 'telefono' => '1']);
        for ($i = 2; $i <= 60; $i++) $c->update(['telefono' => (string) $i]);
        $c->update(['direccion' => 'Calle 1']);

        Sanctum::actingAs($super);
        $r = $this->getJson('/api/auditoria?campo=direccion')->assertOk();
        $this->assertCount(1, $r->json('data'));

        $p1 = $this->getJson('/api/auditoria?campo=telefono')->assertOk();
        $this->assertCount(50, $p1->json('data'));
        $this->assertTrue($p1->json('hay_mas'));
        $ultimo = $p1->json('data.49.id');
        $p2 = $this->getJson('/api/auditoria?campo=telefono&antes_de=' . $ultimo)->assertOk();
        $this->assertCount(10, $p2->json('data'), '59 cambios + la creación');
        $this->assertFalse($p2->json('hay_mas'));
    }
}
