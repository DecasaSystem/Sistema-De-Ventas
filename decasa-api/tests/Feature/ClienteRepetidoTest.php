<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Services\ClientesRepetidos;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Al crear un cliente se avisa si ya existe (usuario, 2026-12-15), aunque los
 * datos estén escritos de otra forma, y sin avisar por cualquiera.
 */
class ClienteRepetidoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('clientes', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('cedula')->nullable(); $t->string('telefono')->nullable();
            $t->string('email')->nullable(); $t->string('direccion')->nullable(); $t->string('tipo')->default('oficial');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('ordenes', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('cliente_id')->nullable(); });
    }

    private function cliente(string $nombre, array $mas = []): Cliente
    {
        return Cliente::create(['nombre' => $nombre] + $mas);
    }

    private function buscar(array $d)
    {
        return ClientesRepetidos::buscar($d['nombre'] ?? null, $d['cedula'] ?? null, $d['telefono'] ?? null, $d['email'] ?? null);
    }

    /** La lista de Clientes encuentra lo que el buscador recomienda al escribir (usuario, 2026-12-30). */
    public function test_la_lista_se_busca_por_palabras_en_cualquier_orden(): void
    {
        $this->cliente('María Elena Gómez', ['telefono' => '3001234567', 'cedula' => '41900111']);
        $this->cliente('María Ruiz');
        $buscar = fn (string $t) => app(\App\Http\Controllers\ClienteController::class)
            ->index(\Illuminate\Http\Request::create('/', 'GET', ['search' => $t]))->getData(true)['data'];

        $this->assertSame(['María Elena Gómez'], array_column($buscar('gómez maría'), 'nombre'));
        $this->assertSame(['María Elena Gómez'], array_column($buscar('300 123 4567'), 'nombre'));
        $this->assertSame(['María Elena Gómez'], array_column($buscar('41900111'), 'nombre'));
        $this->assertCount(2, $buscar('maría'));
        $this->assertCount(0, $buscar('maría pérez'));
    }

    public function test_el_mismo_telefono_aunque_este_escrito_distinto(): void
    {
        $this->cliente('Ana Ruiz', ['telefono' => '+57 300 123-4567']);

        foreach (['3001234567', '300 123 4567', '573001234567'] as $tel) {
            $r = $this->buscar(['nombre' => 'Otro Nombre', 'telefono' => $tel]);
            $this->assertCount(1, $r, $tel);
            $this->assertSame('el mismo teléfono', $r[0]->motivo);
            $this->assertFalse($r[0]->misma_cedula);
        }
        // Dos teléfonos en el mismo campo
        $this->cliente('Luis Mora', ['telefono' => '3101112233/3204445566']);
        $this->assertSame('Luis Mora', $this->buscar(['telefono' => '3204445566'])[0]->nombre);
    }

    public function test_la_misma_cedula_con_puntos_y_el_nit_con_su_digito(): void
    {
        $this->cliente('Ana Ruiz', ['cedula' => '1.094.555.666']);
        $this->cliente('Muebles El Roble SAS', ['cedula' => '900123456-7']);

        $this->assertTrue($this->buscar(['cedula' => '1094555666'])[0]->misma_cedula);
        $this->assertSame('Muebles El Roble SAS', $this->buscar(['cedula' => '900.123.456'])[0]->nombre);
        // A medio escribir todavía no es la misma
        $this->assertCount(0, $this->buscar(['cedula' => '109455']));
    }

    public function test_el_nombre_igual_en_otro_orden_o_incompleto(): void
    {
        // "Perez" sin tilde: SQLite distingue tildes en el LIKE; MySQL (producción) no.
        $this->cliente('José Alberto Perez Gómez');

        $this->assertSame('el mismo nombre', $this->buscar(['nombre' => 'perez gomez JOSE alberto'])[0]->motivo);
        $this->assertSame('un nombre parecido', $this->buscar(['nombre' => 'Jose Perez'])[0]->motivo);
        // Un solo nombre no dice nada
        $this->assertCount(0, $this->buscar(['nombre' => 'Alberto']));
        $this->assertCount(0, $this->buscar(['nombre' => 'Alberto Ramírez']));
    }

    public function test_un_error_de_dedo_avisa_pero_fernando_no_es_fernanda(): void
    {
        $this->cliente('Fernando Gonzalez');

        $this->assertCount(1, $this->buscar(['nombre' => 'Fernando Gonzales'])->where('motivo', 'un nombre parecido'));
        $this->assertCount(0, $this->buscar(['nombre' => 'Fernanda Gonzalez']));
    }

    public function test_nombre_parecido_con_otra_cedula_es_otra_persona(): void
    {
        $this->cliente('Juan Carlos Perez', ['cedula' => '111222333']);

        $this->assertCount(0, $this->buscar(['nombre' => 'Juan Perez', 'cedula' => '999888777']));
        $this->assertCount(1, $this->buscar(['nombre' => 'Juan Perez']));
        // El nombre exacto sí avisa: la cédula pudo quedar mal escrita.
        $this->assertCount(1, $this->buscar(['nombre' => 'Juan Carlos Perez', 'cedula' => '999888777']));
    }

    public function test_el_de_la_misma_cedula_va_primero_aunque_haya_muchos_con_el_nombre(): void
    {
        for ($i = 0; $i < 130; $i++) $this->cliente('Maria Lopez ' . chr(65 + $i % 26) . 'x' . $i);
        $esta = $this->cliente('Cliente Viejo', ['cedula' => '555444333']);
        DB::table('ordenes')->insert([['cliente_id' => $esta->id], ['cliente_id' => $esta->id]]);

        $r = $this->buscar(['nombre' => 'Maria Lopez', 'cedula' => '555444333']);
        $this->assertSame($esta->id, $r[0]->id);
        $this->assertSame(2, $r[0]->ordenes_count);
        $this->assertLessThanOrEqual(5, $r->count());
    }

    public function test_sin_datos_no_busca(): void
    {
        $this->cliente('Ana Ruiz');
        $this->assertCount(0, $this->buscar([]));
        $this->assertCount(0, $this->buscar(['nombre' => '  ', 'cedula' => 'abc', 'telefono' => '-']));
    }
}
