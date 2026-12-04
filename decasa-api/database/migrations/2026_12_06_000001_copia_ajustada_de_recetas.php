<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Copiar la receta a otra medida ajustando las cantidades (usuario, 2026-12-04: "que se me
 * permita reutilizar los mismos materiales… y con un porcentaje irlos bajando si la medida es
 * menor o subiendo si es mayor"). Solo agrega: de qué receta salió la copia y con qué %, para
 * poder "volver a copiar" con lo mismo si después cambia la principal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fichas_tecnicas', function (Blueprint $t) {
            if (! Schema::hasColumn('fichas_tecnicas', 'copia_de_id')) {
                $t->unsignedBigInteger('copia_de_id')->nullable();
            }
            if (! Schema::hasColumn('fichas_tecnicas', 'copia_pct')) {
                $t->decimal('copia_pct', 6, 2)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('fichas_tecnicas', fn (Blueprint $t) => $t->dropColumn(['copia_de_id', 'copia_pct']));
    }
};
