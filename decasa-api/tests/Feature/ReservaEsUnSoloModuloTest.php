<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * La Reserva tenía dos módulos ("Reserva" para el supervisor y "Fábrica" para
 * los demás). Usuario, 2026-12-21: el mismo nombre para todos los roles. La
 * migración junta las dos filas en `reserva`.
 */
class ReservaEsUnSoloModuloTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('modulo_items');
        Schema::dropIfExists('modulos');
        Schema::create('modulos', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 60)->unique();
            $t->string('nombre', 60);
            $t->string('icono', 60);
            $t->boolean('visible')->default(true);
            $t->unsignedSmallInteger('orden')->default(0);
            $t->timestamps();
        });
    }

    private function correr(): void
    {
        (require database_path('migrations/2026_12_21_000001_reserva_es_un_solo_modulo.php'))->up();
    }

    private function fila(string $clave, string $nombre, string $icono, bool $visible): void
    {
        DB::table('modulos')->insert(compact('clave', 'nombre', 'icono', 'visible'));
    }

    public function test_quita_la_fila_fabrica_y_deja_reserva(): void
    {
        $this->fila('fabrica', 'Fábrica', 'BuildingOffice2Icon', true);
        $this->fila('reserva', 'Reserva', 'CubeIcon', true);

        $this->correr();

        $this->assertFalse(DB::table('modulos')->where('clave', 'fabrica')->exists());
        $r = DB::table('modulos')->where('clave', 'reserva')->first();
        $this->assertSame('Reserva', $r->nombre);
        $this->assertSame('CubeIcon', $r->icono);
        $this->assertTrue((bool) $r->visible);
    }

    public function test_si_fabrica_estaba_prendida_la_reserva_queda_prendida(): void
    {
        $this->fila('fabrica', 'Fábrica', 'BuildingOffice2Icon', true);
        $this->fila('reserva', 'Bodega', 'CubeIcon', false);

        $this->correr();

        $r = DB::table('modulos')->where('clave', 'reserva')->first();
        $this->assertTrue((bool) $r->visible);
        $this->assertSame('Bodega', $r->nombre, 'El nombre que puso la empresa se respeta.');
    }

    public function test_si_las_dos_estaban_apagadas_sigue_apagada(): void
    {
        $this->fila('fabrica', 'Fábrica', 'BuildingOffice2Icon', false);
        $this->fila('reserva', 'Reserva', 'CubeIcon', false);

        $this->correr();

        $this->assertFalse((bool) DB::table('modulos')->where('clave', 'reserva')->value('visible'));
        $this->assertSame(1, DB::table('modulos')->count());
    }

    public function test_sin_fila_reserva_la_de_fabrica_pasa_a_ser_la_reserva(): void
    {
        $this->fila('fabrica', 'Fábrica', 'BuildingOffice2Icon', true);

        $this->correr();

        $r = DB::table('modulos')->where('clave', 'reserva')->first();
        $this->assertNotNull($r);
        $this->assertSame('Reserva', $r->nombre);
        $this->assertSame('CubeIcon', $r->icono);
        $this->assertFalse(DB::table('modulos')->where('clave', 'fabrica')->exists());
    }

    public function test_sin_fila_fabrica_no_hace_nada(): void
    {
        $this->fila('reserva', 'Reserva', 'CubeIcon', true);

        $this->correr();

        $this->assertSame(1, DB::table('modulos')->count());
    }
}
