<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 5, paso 4 (usuario, 2026-12-23): lo que el código traía "de fábrica" y era
 * de Decasa pasa a la base como versión suya, para después dejar la fábrica neutra
 * sin que Decasa note nada.
 *
 * - `plantillas_documento.origen`: null = guardada en Gestión; 'inicial' = el texto
 *   con que arrancó la empresa. Lo guardado en Gestión manda siempre
 *   (PlantillasDocumento::vigente).
 * - Los anexos de ventas y restauraciones (también las versiones viejas que hay
 *   firmadas: 2026-10, restauracion-2026-11), la declaración de diseños especiales
 *   y los mensajes de WhatsApp, tal como los resolvía el código el 2026-12-23
 *   (datos/2026_12_28_textos_de_decasa.json; el nombre de la empresa se pone de la
 *   tabla `empresas`).
 * - Los mensajes ganan el rótulo de los productos del resumen ("🛋️ *Productos:*",
 *   antes escrito en OrdenDetalleView).
 * - Las reglas del cotizador de costos de Decasa (antes en BomBuilder).
 * - Las listas de fabricación de hoy, solo las que Decasa no había cambiado.
 *
 * Solo agrega: no inserta lo que ya existe (clave + versión, clave de configuración,
 * lista ya cambiada) y no cambia ningún texto guardado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('plantillas_documento') && ! Schema::hasColumn('plantillas_documento', 'origen')) {
            Schema::table('plantillas_documento', function (Blueprint $t) {
                $t->string('origen', 20)->nullable()->after('nota');
            });
        }

        if (! Schema::hasTable('empresas')) return;
        $empresa = DB::table('empresas')->where('slug', 'decasa')->first();
        if (! $empresa) return;

        $this->plantillas($empresa);
        $this->configuracion();
    }

    private function plantillas(object $empresa): void
    {
        if (! Schema::hasTable('plantillas_documento')) return;

        $completo = trim((string) ($empresa->nombre_completo ?? '')) ?: $empresa->nombre;
        $json = file_get_contents(__DIR__ . '/datos/2026_12_28_textos_de_decasa.json');
        $json = str_replace(['§EMPRESA_COMPLETO§', '§EMPRESA§'], [addcslashes($completo, '"\\'), addcslashes($empresa->nombre, '"\\')], $json);

        foreach (json_decode($json, true) as $fila) {
            if ($fila['clave'] === 'mensajes_whatsapp') {
                $fila['contenido']['resumen_productos'] ??= '🛋️ *Productos:*';
            }
            $existe = DB::table('plantillas_documento')
                ->where('clave', $fila['clave'])->where('version', $fila['version'])->exists();
            if ($existe) continue;

            DB::table('plantillas_documento')->insert([
                'clave'      => $fila['clave'],
                'version'    => $fila['version'],
                'contenido'  => json_encode($fila['contenido'], JSON_UNESCAPED_UNICODE),
                'nota'       => 'Texto de ' . $empresa->nombre . ' que traía el sistema (guardado como suyo).',
                'origen'     => 'inicial',
                'creado_por' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Los mensajes ya guardados en Gestión no tenían el rótulo de los productos:
        // se les pone el de siempre para que el resumen salga igual.
        DB::table('plantillas_documento')->where('clave', 'mensajes_whatsapp')->get(['id', 'contenido'])
            ->each(function ($f) {
                $c = json_decode($f->contenido, true) ?: [];
                if (array_key_exists('resumen_productos', $c)) return;
                $c['resumen_productos'] = '🛋️ *Productos:*';
                DB::table('plantillas_documento')->where('id', $f->id)
                    ->update(['contenido' => json_encode($c, JSON_UNESCAPED_UNICODE)]);
            });
    }

    private function configuracion(): void
    {
        if (! Schema::hasTable('configuracion')) return;
        $fecha = Schema::hasColumn('configuracion', 'updated_at') ? ['updated_at' => now()] : [];

        if (! DB::table('configuracion')->where('clave', 'costos_reglas_cotizador')->exists()) {
            DB::table('configuracion')->insert([
                'clave' => 'costos_reglas_cotizador',
                'valor' => "Los comedores (mesas) y las sillas se fabrican y venden SIEMPRE por separado. Si piden un \"comedor 6 puestos\", la receta es SOLO la mesa. Nunca incluyas sillas.\n"
                         . 'Los productos se fabrican a pedido, no hay piezas terminadas en stock.',
            ] + $fecha);
        }

        // Listas de fabricación: las de hoy, solo donde Decasa no tiene la suya
        // (ni con la clave de antes de partirse: material → base y cubierta).
        $valor = DB::table('configuracion')->where('clave', 'opciones_fabricacion')->value('valor');
        $mapa  = is_string($valor) ? (json_decode($valor, true) ?: []) : [];
        $listas = json_decode(file_get_contents(__DIR__ . '/datos/2026_12_28_listas_de_fabricacion_de_decasa.json'), true);
        foreach ($listas as $l) {
            $tiene = fn ($k) => $k && is_array($mapa[$k] ?? null) && count($mapa[$k]);
            if ($tiene($l['clave']) || $tiene($l['antes'] ?? null)) continue;
            $mapa[$l['clave']] = $l['lista'];
        }
        DB::table('configuracion')->updateOrInsert(
            ['clave' => 'opciones_fabricacion'],
            ['valor' => json_encode((object) $mapa, JSON_UNESCAPED_UNICODE)] + $fecha,
        );
    }

    public function down(): void
    {
        // Solo agrega datos que no se deben perder: no se deshace.
    }
};
