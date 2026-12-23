<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La empresa como dato (usuario, 2026-12-23, Fase 5: "yo quiero que usen
 * SODEGE y venderlo o alquilarlo a varias empresas… no tiene que haber datos
 * predeterminados en el código de una empresa en particular").
 *
 * SODEGE es el programa; Decasa es la primera empresa que lo usa. El camino es
 * una sola instalación y una sola base para todas (como Trello), así que cada
 * dato tendrá su `empresa_id`. Este es el primer paso y solo agrega:
 *
 * - `empresas`: nombre, nombre completo, a qué se dedica (lo lee el asistente de
 *   IA), logo (ruta dentro de public/ o enlace https) y si está activa.
 * - Decasa queda como la empresa 1, con lo que el código traía escrito a mano.
 *   Si ya guardaron "Datos de la empresa" en Gestión → Documentos, el nombre sale
 *   de ahí.
 * - `usuarios.empresa_id` y `tiendas.empresa_id`, todos en la 1. Las demás tablas
 *   lo reciben en pasos siguientes (docs/PLAN.md, Fase 5).
 *
 * A Decasa no le cambia nada: lo que salía con "Decasa" escrito en el código
 * ahora sale de esta fila, con el mismo texto.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('empresas')) {
            Schema::create('empresas', function (Blueprint $t) {
                $t->id();
                $t->string('nombre', 80);
                $t->string('nombre_completo', 160)->nullable();
                $t->string('slug', 60)->unique();
                $t->string('descripcion', 255)->nullable();
                $t->string('logo', 255)->nullable();
                $t->boolean('activa')->default(true);
                $t->timestamps();
            });
        }

        if (! DB::table('empresas')->exists()) {
            $nombre = 'Decasa';
            $completo = 'Decasa Muebles y Decoración';

            // Lo que ya hayan guardado en Gestión → Documentos manda.
            if (Schema::hasTable('plantillas_documento')) {
                $fila = DB::table('plantillas_documento')->where('clave', 'empresa')->orderByDesc('id')->value('contenido');
                $datos = is_string($fila) ? json_decode($fila, true) : null;
                if (is_array($datos)) {
                    $nombre = trim((string) ($datos['nombre'] ?? '')) ?: $nombre;
                    $completo = trim((string) ($datos['nombre_completo'] ?? '')) ?: $completo;
                }
            }

            DB::table('empresas')->insert([
                'id'              => 1,
                'nombre'          => mb_substr($nombre, 0, 80),
                'nombre_completo' => mb_substr($completo, 0, 160),
                'slug'            => 'decasa',
                'descripcion'     => 'fábrica de muebles con tiendas en Armenia y Pereira, Colombia',
                'logo'            => 'img/logo.avif',
                'activa'          => true,
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);
        }

        $primera = DB::table('empresas')->orderBy('id')->value('id');

        foreach (['usuarios', 'tiendas'] as $tabla) {
            if (! Schema::hasTable($tabla)) continue;
            if (! Schema::hasColumn($tabla, 'empresa_id')) {
                Schema::table($tabla, fn (Blueprint $t) => $t->unsignedBigInteger('empresa_id')->nullable()->index());
            }
            DB::table($tabla)->whereNull('empresa_id')->update(['empresa_id' => $primera]);
        }
    }

    public function down(): void
    {
        foreach (['usuarios', 'tiendas'] as $tabla) {
            if (Schema::hasTable($tabla) && Schema::hasColumn($tabla, 'empresa_id')) {
                Schema::table($tabla, function (Blueprint $t) use ($tabla) {
                    $t->dropIndex("{$tabla}_empresa_id_index");
                    $t->dropColumn('empresa_id');
                });
            }
        }
        Schema::dropIfExists('empresas');
    }
};
