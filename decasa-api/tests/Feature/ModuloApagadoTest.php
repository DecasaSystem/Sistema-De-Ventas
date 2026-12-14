<?php

namespace Tests\Feature;

use App\Events\NuevaNotificacion;
use App\Models\Modulo;
use App\Models\Usuario;
use App\Services\NotificacionService;
use App\Support\TiposNotificacion;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Un módulo apagado en Gestión → Módulos se apaga de verdad (usuario,
 * 2026-12-14): sus avisos no salen. Los del corazón del programa salen igual.
 */
class ModuloApagadoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->json('notificaciones_apagadas')->nullable(); $t->timestamps();
        });
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('tipo');
            $t->string('titulo'); $t->text('mensaje'); $t->boolean('leida')->default(false);
            $t->boolean('urgente')->default(false); $t->json('datos')->nullable(); $t->timestamps();
        });
        Schema::create('modulos', function (Blueprint $t) {
            $t->id(); $t->string('clave')->unique(); $t->string('plantilla')->nullable(); $t->string('nombre');
            $t->string('icono')->default('X'); $t->json('config')->nullable(); $t->boolean('visible')->default(true);
            $t->integer('orden')->default(0); $t->timestamps();
        });
        \App\Support\Esquema::olvidar();
        Modulo::olvidar();

        Event::fake([NuevaNotificacion::class]);
        Queue::fake();
    }

    public function test_un_modulo_apagado_no_manda_sus_avisos(): void
    {
        $u = Usuario::forceCreate(['nombre' => 'Sup', 'rol' => 'supervisor', 'activo' => true]);
        Modulo::create(['clave' => 'citas', 'nombre' => 'Citas', 'icono' => 'X', 'visible' => false]);
        Modulo::create(['clave' => 'cotizaciones', 'nombre' => 'Cotizaciones', 'icono' => 'X', 'visible' => true]);

        NotificacionService::crear('visita_recordatorio', 'Visita', 'Hoy', [], $u->id);
        NotificacionService::crear('cita_recordatorio', 'Cita', 'Hoy', [], $u->id);
        NotificacionService::crear('cotizacion_por_vencer', 'Cotización', 'Vence', [], $u->id);
        NotificacionService::crear('venta_nueva', 'Venta', 'Nueva', [], $u->id);

        $this->assertEqualsCanonicalizing(
            ['cotizacion_por_vencer', 'venta_nueva'],
            DB::table('notificaciones')->pluck('tipo')->all(),
        );
    }

    public function test_sin_fila_el_modulo_cuenta_como_encendido(): void
    {
        $this->assertFalse(Modulo::estaApagado('redes'));
        $this->assertSame('citas', TiposNotificacion::moduloDe('cita_recordatorio'));
        $this->assertNull(TiposNotificacion::moduloDe('venta_nueva'));
    }
}
