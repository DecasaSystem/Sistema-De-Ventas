<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kardex: el libro único del inventario (auditoría ERP 2026-12-21, §3.1).
 *
 * Cada renglón es un cambio de saldo en un nivel del stock (producto,
 * tela/variante, medida, tela × medida, metros de tela del catálogo) con quién,
 * desde qué documento y por qué. Lo escribe solo `App\Support\RegistroKardex`
 * desde los modelos (trait `LlevaKardex`): no hay que acordarse de anotarlo.
 *
 * Sin llaves foráneas a propósito: el libro no se borra cuando se borra un
 * producto, una tienda o una variante.
 *
 * Al crearse arranca con el saldo de hoy de cada fila (`saldo_inicial`): desde
 * ahí, la suma del libro tiene que dar el saldo guardado. `kardex:conciliar`
 * lo revisa cada noche.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('kardex')) {
            Schema::create('kardex', function (Blueprint $t) {
                $t->id();
                // producto | variante | medida | combinacion | tela
                $t->string('nivel', 12);
                $t->unsignedBigInteger('producto_id')->nullable();
                $t->unsignedBigInteger('variante_id')->nullable();
                $t->unsignedBigInteger('config_id')->nullable();
                $t->unsignedBigInteger('tienda_id')->nullable();
                $t->unsignedBigInteger('tela_id')->nullable();
                // disponible | reservada
                $t->string('campo', 12);
                // saldo_inicial | entrada | salida | apartado | soltado | descuadre
                $t->string('tipo', 16);
                $t->decimal('cantidad', 12, 2);
                // El saldo de la fila después del movimiento, cuando se sabe.
                $t->decimal('saldo', 12, 2)->nullable();
                $t->string('documento_tipo', 30)->nullable();
                $t->unsignedBigInteger('documento_id')->nullable();
                $t->string('motivo', 200)->nullable();
                $t->unsignedBigInteger('usuario_id')->nullable();
                $t->string('usuario_nombre', 120)->nullable();
                $t->string('origen', 10)->default('web');
                $t->string('ruta', 160)->nullable();
                $t->timestamp('created_at')->nullable();

                $t->index(['producto_id', 'tienda_id']);
                $t->index('variante_id');
                $t->index('config_id');
                $t->index('tela_id');
                $t->index(['documento_tipo', 'documento_id']);
                $t->index(['nivel', 'created_at']);
            });
        }

        $this->saldoInicial();
    }

    /**
     * El saldo de hoy de cada fila con algo, como primer renglón del libro.
     * Un INSERT … SELECT por nivel y campo: no trae nada a PHP.
     */
    private function saldoInicial(): void
    {
        if (DB::table('kardex')->exists()) {
            return; // ya arrancó (la migración corrió antes)
        }

        $ahora = now()->format('Y-m-d H:i:s');
        $niveles = [
            ['inventario',                         'producto',    ['producto_id' => 'producto_id', 'tienda_id' => 'tienda_id'], ['cantidad_disponible' => 'disponible', 'cantidad_reservada' => 'reservada']],
            ['inventario_variantes',               'variante',    ['variante_id' => 'variante_id', 'tienda_id' => 'tienda_id'], ['cantidad_disponible' => 'disponible', 'cantidad_reservada' => 'reservada']],
            ['inventario_variante_configs',        'medida',      ['config_id' => 'config_id', 'tienda_id' => 'tienda_id'],     ['cantidad_disponible' => 'disponible', 'cantidad_reservada' => 'reservada']],
            ['inventario_variante_combinaciones',  'combinacion', ['variante_id' => 'variante_id', 'config_id' => 'config_id', 'tienda_id' => 'tienda_id'], ['cantidad_disponible' => 'disponible', 'cantidad_reservada' => 'reservada']],
            ['catalogo_telas',                     'tela',        ['id' => 'tela_id'],                                          ['metros_disponibles' => 'disponible', 'metros_reservados' => 'reservada']],
        ];

        foreach ($niveles as [$tabla, $nivel, $llave, $campos]) {
            if (! Schema::hasTable($tabla)) continue;

            foreach ($campos as $columna => $campo) {
                if (! Schema::hasColumn($tabla, $columna)) continue;

                $select = DB::table($tabla)->where($columna, '<>', 0);
                $selects = [DB::raw("'$nivel' as nivel")];
                foreach ($llave as $origen => $destino) {
                    $selects[] = DB::raw("$origen as $destino");
                }
                $selects[] = DB::raw("'$campo' as campo");
                $selects[] = DB::raw("'saldo_inicial' as tipo");
                $selects[] = DB::raw("$columna as cantidad");
                $selects[] = DB::raw("$columna as saldo");
                $selects[] = DB::raw("'Saldo al empezar el kardex' as motivo");
                $selects[] = DB::raw("'consola' as origen");
                $selects[] = DB::raw("'$ahora' as created_at");

                DB::table('kardex')->insertUsing(
                    array_merge(['nivel'], array_values($llave), ['campo', 'tipo', 'cantidad', 'saldo', 'motivo', 'origen', 'created_at']),
                    $select->select($selects)
                );
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('kardex');
    }
};
