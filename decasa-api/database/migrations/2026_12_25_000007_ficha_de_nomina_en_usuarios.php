<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ficha completa del trabajador en Nómina (usuario, 2026-12-22: "convertirlo
 * en un apartado profesional como los ERP"): hasta cuándo va el contrato,
 * afiliaciones (EPS, pensión, caja, ARL) y a qué cuenta se le paga. Las usan
 * el desprendible, el certificado laboral y, cuando se conecte, la PILA.
 *
 * Solo agrega columnas opcionales.
 */
return new class extends Migration
{
    private const COLUMNAS = [
        'nomina_fin_contrato'      => 'date',
        'nomina_eps'               => 'string',
        'nomina_fondo_pension'     => 'string',
        'nomina_caja_compensacion' => 'string',
        'nomina_arl'               => 'string',
        'nomina_banco'             => 'string',
        'nomina_tipo_cuenta'       => 'string',
        'nomina_cuenta'            => 'string',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('usuarios')) return;
        foreach (self::COLUMNAS as $col => $tipo) {
            if (Schema::hasColumn('usuarios', $col)) continue;
            Schema::table('usuarios', function (Blueprint $t) use ($col, $tipo) {
                $tipo === 'date' ? $t->date($col)->nullable() : $t->string($col, 120)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::COLUMNAS) as $col) {
            if (Schema::hasColumn('usuarios', $col)) {
                Schema::table('usuarios', fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
    }
};
