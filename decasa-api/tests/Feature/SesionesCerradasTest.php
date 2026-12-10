<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A quien se saca del programa se le cierran las sesiones.
 *
 * Antes desactivar a alguien o cambiarle la contraseña dejaba vivos sus
 * tokens (duran 60 días): el celular de quien se fue de la empresa seguía
 * entrando a órdenes, clientes y caja. Ver revisión de seguridad
 * 2026-12-10, hallazgo H5.
 *
 * El esquema se monta a mano: el historial de migraciones no corre en SQLite.
 */
class SesionesCerradasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->unsignedBigInteger('rol_id')->nullable();
            $t->boolean('activo')->default(true); $t->boolean('no_usa_programa')->default(false);
            $t->json('nav_favoritos')->nullable(); $t->timestamps();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id(); $t->morphs('tokenable'); $t->string('name'); $t->string('token', 64)->unique();
            $t->text('abilities')->nullable(); $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable(); $t->timestamps();
        });
    }

    private function usuario(string $nombre, string $rol): Usuario
    {
        return Usuario::create([
            'nombre' => $nombre, 'email' => strtolower($nombre) . '@decasa.com',
            'password' => Hash::make('secreta123'), 'rol' => $rol,
        ]);
    }

    /** Una petición cualquiera con sesión, con el token dado. */
    private function entra(string $token)
    {
        // El guard guarda al usuario de la petición anterior: se olvida para
        // que cada llamada se autentique de cero, como en la vida real.
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->patchJson('/api/auth/mi-nav', ['nav_favoritos' => null]);
    }

    public function test_desactivar_cierra_las_sesiones_abiertas(): void
    {
        $jefe = $this->usuario('Jefe', 'supervisor');
        $vendedora = $this->usuario('Marta', 'vendedor');
        $tokenJefe = $jefe->createToken('t')->plainTextToken;
        $tokenMarta = $vendedora->createToken('t')->plainTextToken;

        $this->entra($tokenMarta)->assertOk();

        $this->entra($tokenJefe)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenJefe)->patchJson("/api/usuarios/{$vendedora->id}/toggle-activo")
            ->assertOk()->assertJson(['activo' => false]);

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $vendedora->id)->count());
        $this->entra($tokenMarta)->assertUnauthorized();
    }

    public function test_un_usuario_inactivo_no_entra_aunque_le_quede_un_token(): void
    {
        // Desactivado por fuera del botón (la base, un comando): el token sigue
        // en la tabla, pero no sirve.
        $vendedora = $this->usuario('Marta', 'vendedor');
        $token = $vendedora->createToken('t')->plainTextToken;
        DB::table('usuarios')->where('id', $vendedora->id)->update(['activo' => false]);

        $this->entra($token)->assertUnauthorized();
    }

    public function test_el_supervisor_le_pone_otra_contrasena_y_se_cierran_sus_sesiones(): void
    {
        $jefe = $this->usuario('Jefe', 'supervisor');
        $vendedora = $this->usuario('Marta', 'vendedor');
        $tokenMarta = $vendedora->createToken('t')->plainTextToken;

        $this->entra($jefe->createToken('t')->plainTextToken)->assertOk();
        $this->postJson("/api/usuarios/{$vendedora->id}/reset-password", ['password' => 'otraClave99'])
            ->assertOk();

        $this->entra($tokenMarta)->assertUnauthorized();
    }

    public function test_cambiar_su_propia_contrasena_cierra_las_otras_sesiones_pero_no_esta(): void
    {
        $vendedora = $this->usuario('Marta', 'vendedor');
        $celular = $vendedora->createToken('celular')->plainTextToken;
        $computador = $vendedora->createToken('computador')->plainTextToken;

        $this->entra($computador)->assertOk();
        $this->patchJson('/api/auth/mi-cuenta', [
            'password_actual'             => 'secreta123',
            'password_nuevo'              => 'nuevaClave99',
            'password_nuevo_confirmation' => 'nuevaClave99',
        ])->assertOk();

        $this->entra($computador)->assertOk();
        $this->entra($celular)->assertUnauthorized();
    }
}
