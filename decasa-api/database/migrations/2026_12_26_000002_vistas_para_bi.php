<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vistas de solo lectura para una herramienta de análisis (Metabase, Looker
 * Studio, Power BI), Fase 4, usuario 2026-12-23.
 *
 * - Todas empiezan por `bi_` y traen la fecha ya en hora de Bogotá (la base
 *   guarda UTC) y los nombres de tienda, vendedor y producto ya cruzados.
 * - No traen datos personales del cliente (ni cédula, ni teléfono, ni correo,
 *   ni dirección): solo su id y cómo nos conoció.
 * - Ventas = lo mismo que Reportes: sin cotizaciones ni borradores; las
 *   canceladas vienen con su estado para filtrarlas (en "vendido" no cuentan,
 *   en "cobrado" sí, como en Reportes).
 * - El flete no es venta: `valor_sin_envio`.
 *
 * Para conectarlas, en Aiven se crea un usuario de solo lectura con permiso
 * SELECT solo sobre estas vistas (ver docs/PROYECTO.md, Reportes).
 *
 * Solo en MySQL (producción): las pruebas montan sus propios esquemas.
 * No toca ninguna tabla; bajar la migración borra solo las vistas.
 */
return new class extends Migration
{
    private const VISTAS = ['bi_ventas', 'bi_items', 'bi_pagos', 'bi_cotizaciones', 'bi_inventario', 'bi_produccion'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') return;
        $bog = "CONVERT_TZ(%s, '+00:00', '-05:00')";
        $f = fn (string $col) => sprintf($bog, $col);
        $envio = Schema::hasColumn('ordenes', 'costo_envio') ? 'COALESCE(o.costo_envio, 0)' : '0';
        $origen = Schema::hasColumn('clientes', 'origen') ? 'c.origen' : 'NULL';
        $chat = Schema::hasColumn('ordenes', 'conversacion_wa_id') ? 'o.conversacion_wa_id' : 'NULL';
        $motivo = Schema::hasColumn('ordenes', 'motivo_perdida_lista') ? 'o.motivo_perdida_lista' : 'NULL';

        $this->vista("CREATE OR REPLACE VIEW bi_ventas AS
            SELECT o.id AS orden_id, o.numero_orden, o.serie, DATE({$f('o.created_at')}) AS fecha,
                   o.estado, o.tipo, o.canal, o.tienda_id, t.nombre AS tienda,
                   o.vendedor_id, u.nombre AS vendedor, o.covendedor_id, o.es_compartida,
                   o.cliente_id, {$origen} AS origen_cliente, {$chat} AS conversacion_wa_id,
                   o.valor_total, {$envio} AS costo_envio, o.valor_total - {$envio} AS valor_sin_envio,
                   (o.estado = 'cancelado') AS cancelada
            FROM ordenes o
            LEFT JOIN tiendas t ON t.id = o.tienda_id
            LEFT JOIN usuarios u ON u.id = o.vendedor_id
            LEFT JOIN clientes c ON c.id = o.cliente_id
            WHERE o.estado NOT IN ('cotizacion', 'borrador')");

        $this->vista("CREATE OR REPLACE VIEW bi_items AS
            SELECT i.id AS item_id, i.orden_id, DATE({$f('o.created_at')}) AS fecha, o.estado AS estado_orden,
                   o.tienda_id, t.nombre AS tienda, i.producto_id, p.nombre AS producto, p.categoria,
                   i.cantidad, i.precio_unitario, i.cantidad * i.precio_unitario AS subtotal,
                   (i.devuelto_en IS NOT NULL) AS devuelto
            FROM orden_items i
            JOIN ordenes o ON o.id = i.orden_id
            LEFT JOIN productos p ON p.id = i.producto_id
            LEFT JOIN tiendas t ON t.id = o.tienda_id
            WHERE o.estado NOT IN ('cotizacion', 'borrador')");

        $this->vista("CREATE OR REPLACE VIEW bi_pagos AS
            SELECT pg.id AS pago_id, pg.orden_id, DATE({$f('pg.created_at')}) AS fecha, pg.monto, pg.metodo, pg.tipo,
                   pg.tienda_id, t.nombre AS tienda, o.estado AS estado_orden
            FROM pagos pg
            JOIN ordenes o ON o.id = pg.orden_id
            LEFT JOIN tiendas t ON t.id = pg.tienda_id");

        $this->vista("CREATE OR REPLACE VIEW bi_cotizaciones AS
            SELECT o.id AS cotizacion_id, DATE({$f('o.created_at')}) AS fecha, o.cotizacion_estado, {$motivo} AS motivo_perdida,
                   o.cotizacion_valida_hasta, o.tienda_id, t.nombre AS tienda, o.vendedor_id, u.nombre AS vendedor,
                   o.valor_total - {$envio} AS valor
            FROM ordenes o
            LEFT JOIN tiendas t ON t.id = o.tienda_id
            LEFT JOIN usuarios u ON u.id = o.vendedor_id
            WHERE o.cotizacion_estado IS NOT NULL");

        $this->vista("CREATE OR REPLACE VIEW bi_inventario AS
            SELECT inv.producto_id, p.nombre AS producto, p.categoria, p.precio_base AS precio_venta,
                   inv.tienda_id, t.nombre AS tienda, t.activa AS tienda_abierta,
                   inv.cantidad_disponible, inv.cantidad_reservada
            FROM inventario inv
            JOIN productos p ON p.id = inv.producto_id
            JOIN tiendas t ON t.id = inv.tienda_id");

        $this->vista("CREATE OR REPLACE VIEW bi_produccion AS
            SELECT pr.id AS pieza_id, oi.orden_id, pr.destino, pr.producto_id, p.nombre AS producto, pr.cantidad, pr.estado,
                   pr.fecha_compromiso, pr.fecha_real, DATE({$f('pr.created_at')}) AS fecha_creada
            FROM produccion pr
            LEFT JOIN orden_items oi ON oi.id = pr.orden_item_id
            LEFT JOIN productos p ON p.id = pr.producto_id");
    }

    /**
     * Una vista que falla (una columna que no está) no puede frenar el arranque
     * de Render, que corre las migraciones solo: se anota en el log y sigue.
     */
    private function vista(string $sql): void
    {
        try {
            DB::statement($sql);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[vistas-bi] No se pudo crear: ' . $e->getMessage());
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') return;
        foreach (self::VISTAS as $v) DB::statement("DROP VIEW IF EXISTS {$v}");
    }
};
