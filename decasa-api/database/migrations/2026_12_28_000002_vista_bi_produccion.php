<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * La vista `bi_produccion` no se creó en producción (revisado el 2026-12-23,
 * solo lectura): `2026_12_26_000002_vistas_para_bi` pedía `produccion.created_at`
 * y esa tabla nunca la tuvo (nació solo con `updated_at`). La migración anotó el
 * error en el log y siguió, como estaba pensado; las otras cinco vistas sí están.
 *
 * Se vuelve a crear con `fecha_inicio` (el día que la pieza entró al taller), que
 * es una fecha sin hora: no hace falta pasarla a hora de Bogotá. Si algún día la
 * tabla tiene `created_at`, se agrega también como `fecha_creada`.
 *
 * De paso: el producto de una pieza de una orden está en el renglón de la orden
 * (`produccion.producto_id` solo lo llevan las de la Reserva), y un diseño especial
 * no tiene producto del catálogo: su nombre es `orden_items.nombre_custom`. La
 * vista de antes dejaba sin nombre la mitad de las piezas.
 *
 * Solo en MySQL. No toca ninguna tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable('produccion')) return;

        $creada = Schema::hasColumn('produccion', 'created_at')
            ? "DATE(CONVERT_TZ(pr.created_at, '+00:00', '-05:00'))"
            : 'NULL';

        try {
            DB::statement("CREATE OR REPLACE VIEW bi_produccion AS
                SELECT pr.id AS pieza_id, oi.orden_id, pr.destino, COALESCE(pr.producto_id, oi.producto_id) AS producto_id, COALESCE(p.nombre, oi.nombre_custom) AS producto, COALESCE(p.categoria, oi.categoria_custom) AS categoria, pr.cantidad, pr.estado,
                       pr.fecha_inicio, pr.fecha_compromiso, pr.fecha_real, {$creada} AS fecha_creada
                FROM produccion pr
                LEFT JOIN orden_items oi ON oi.id = pr.orden_item_id
                LEFT JOIN productos p ON p.id = COALESCE(pr.producto_id, oi.producto_id)");
        } catch (\Throwable $e) {
            // Igual que las demás vistas: no puede frenar el arranque de Render.
            Log::warning('[vistas-bi] No se pudo crear bi_produccion: ' . $e->getMessage());
        }
    }

    public function down(): void
    {
        // La vista la quita la migración de las vistas al bajarla.
    }
};
