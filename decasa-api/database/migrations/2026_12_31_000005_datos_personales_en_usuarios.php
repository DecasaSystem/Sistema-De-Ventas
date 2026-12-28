<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El teléfono de cada trabajador y a quién llamar en una emergencia (usuario,
 * 2026-12-28: que cada uno pueda poner al día sus datos). Solo agrega columnas.
 */
return new class extends Migration {
    private const COLUMNAS = ['telefono' => 30, 'emergencia_nombre' => 100, 'emergencia_telefono' => 30];

    public function up(): void
    {
        foreach (self::COLUMNAS as $c => $largo) {
            if (Schema::hasTable('usuarios') && ! Schema::hasColumn('usuarios', $c)) {
                Schema::table('usuarios', fn (Blueprint $t) => $t->string($c, $largo)->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::COLUMNAS) as $c) {
            if (Schema::hasColumn('usuarios', $c)) Schema::table('usuarios', fn (Blueprint $t) => $t->dropColumn($c));
        }
    }
};
