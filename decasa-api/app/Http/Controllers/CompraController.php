<?php

namespace App\Http\Controllers;

use App\Models\Compra;
use Illuminate\Http\Request;

/**
 * La lista de compras: qué hace falta, quién lo pidió, y cuando alguien lo
 * compra — quién, cuánto costó, cuándo y la factura. Es de todos, como la
 * libreta de Proveedores: cualquiera que inició sesión la lee, pide algo o
 * marca que ya lo compró. Borrar un pedido pendiente (se pidió por error, ya
 * no hace falta) queda para el supervisor; una vez comprado, la fila es
 * historial y no se borra — es el registro de en qué se gastó la plata.
 */
class CompraController extends Controller
{
    private function comoJson(Compra $c): array
    {
        return [
            'id'                => $c->id,
            'item'              => $c->item,
            'cantidad'          => $c->cantidad,
            'notas'             => $c->notas,
            'estado'            => $c->estado,
            'solicitado_por'    => $c->solicitante?->nombre,
            'solicitado_en'     => $c->created_at->toIso8601String(),
            'comprador_nombre'  => $c->comprador_nombre,
            'precio'            => $c->precio !== null ? (float) $c->precio : null,
            'fecha_compra'      => $c->fecha_compra?->toDateString(),
            'factura_foto_url'  => $c->factura_foto_url,
            'registrado_por'    => $c->registradoPor?->nombre,
            'comprado_en'       => $c->estaComprado() ? $c->updated_at->toIso8601String() : null,
            // Enlace con Costos → Materiales (mejora 5): qué material era y si su precio se actualizó
            'material_id'       => $c->material_id ?? null,
            'material_nombre'   => $c->material?->nombre,
            'cantidad_material' => isset($c->cantidad_material) ? (float) $c->cantidad_material : null,
            'precio_material_actualizado' => (bool) ($c->precio_material_actualizado ?? false),
            // Ciclo de compras: la solicitud se pasó a una orden de compra (2026-12-22).
            'orden_compra_id'     => $c->orden_compra_id ?? null,
            'orden_compra'        => $c->orden_compra_id ? $c->ordenCompra?->referencia() : null,
            'orden_compra_estado' => $c->orden_compra_id ? $c->ordenCompra?->estado : null,
        ];
    }

    /** GET /api/compras?estado=pendiente|comprado */
    public function index(Request $request)
    {
        $q = Compra::with('solicitante:id,nombre', 'registradoPor:id,nombre');
        if (\App\Support\Esquema::columna('compras', 'material_id')) $q->with('material:id,nombre');
        if (\App\Support\Esquema::columna('compras', 'orden_compra_id')) $q->with('ordenCompra:id,numero,estado');

        if ($estado = $request->query('estado')) {
            $q->where('estado', $estado);
        }

        // Pendientes: lo más antiguo primero (lo que lleva más tiempo
        // esperando sube arriba). Historial: lo más reciente primero.
        $q->orderBy('created_at', $estado === 'pendiente' ? 'asc' : 'desc');

        return response()->json($q->get()->map(fn (Compra $c) => $this->comoJson($c)));
    }

    /** POST /api/compras — pedir algo. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'item'     => 'required|string|max:150',
            'cantidad' => 'nullable|string|max:50',
            'notas'    => 'nullable|string|max:1000',
        ], [
            'item.required' => 'Escribe qué hace falta comprar.',
        ]);

        $compra = Compra::create($data + [
            'solicitado_por_id' => $request->user()->id,
            'estado'            => 'pendiente',
        ]);

        return response()->json($this->comoJson($compra->load('solicitante:id,nombre')), 201);
    }

    /**
     * PATCH /api/compras/{id}/comprar
     *
     * Completa el pedido con lo que se compró de verdad. Una vez marcado no
     * se puede volver a marcar ni editar desde aquí — si algo quedó mal hay
     * que decírselo a un supervisor, que puede borrar un pendiente pero no
     * un comprado.
     */
    public function marcarComprado(Request $request, int $id)
    {
        $compra = Compra::findOrFail($id);

        if ($compra->estaComprado()) {
            return response()->json(['message' => 'Esto ya estaba marcado como comprado.'], 422);
        }
        if ($compra->orden_compra_id ?? null) {
            return response()->json(['message' => 'Esta solicitud va en una orden de compra: se marca sola al recibir la mercancía.'], 422);
        }

        $data = $request->validate([
            'comprador_nombre' => 'required|string|max:120',
            'precio'           => 'required|numeric|min:0',
            'fecha_compra'     => 'required|date',
            'factura_foto_url' => 'required|string|max:500',
        ], [
            'comprador_nombre.required' => 'Falta quién lo compró.',
            'precio.required'           => 'Falta cuánto costó.',
            'fecha_compra.required'     => 'Falta cuándo se compró.',
            'factura_foto_url.required' => 'Falta la foto de la factura.',
        ]);

        // Si es un material de Costos, la factura le pone el precio (mejora 5, usuario 2026-12-04).
        // Opcional, y solo quien maneja Costos: cambiar un precio mueve todas las recetas que lo usan.
        $enlace = $request->validate([
            'material_id'       => 'nullable|integer|exists:materiales,id',
            'cantidad_material' => 'nullable|required_with:material_id|numeric|min:0.0001',
            'actualizar_precio' => 'nullable|boolean',
        ], [
            'cantidad_material.required_with' => 'Falta cuántas unidades del material trae la factura.',
        ]);
        $usuario = $request->user();
        $conMaterial = ! empty($enlace['material_id']) && \App\Support\Esquema::columna('compras', 'material_id');
        if ($conMaterial && ! $usuario->puede('compras.precio_en_recetas')) {
            return response()->json(['message' => 'Solo quien maneja Costos puede enlazar la compra con un material.'], 403);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($compra, $data, $enlace, $conMaterial, $usuario) {
            $extra = [];
            if ($conMaterial) {
                $extra = [
                    'material_id'       => (int) $enlace['material_id'],
                    'cantidad_material' => (float) $enlace['cantidad_material'],
                ];
                if (! empty($enlace['actualizar_precio'])) {
                    $material = \App\Models\Material::findOrFail($enlace['material_id']);
                    // Precio por unidad del material = lo que costó ÷ cuántas unidades trajo
                    $unitario = round((float) $data['precio'] / (float) $enlace['cantidad_material'], 2);
                    \App\Services\Costos\PrecioDeMaterial::aplicar($material, ['precio_unitario' => $unitario], $usuario->id, 'factura de Compras');
                    $extra['precio_material_actualizado'] = true;
                }
            }

            $compra->update($data + $extra + [
                'estado'            => 'comprado',
                'registrado_por_id' => $usuario->id,
            ]);

            // Si el material lleva existencias, lo comprado entra con su costo y mueve el
            // promedio (auditoría ERP, Fase 2, 2026-12-22). Lo de las recetas no cambia aquí.
            if ($conMaterial && \App\Support\Esquema::columna('materiales', 'lleva_existencias')
                && \App\Models\Material::where('id', $enlace['material_id'])->value('lleva_existencias')) {
                $cant = (float) $enlace['cantidad_material'];
                \App\Services\Materiales\MovimientoMaterial::entrada(
                    (int) $enlace['material_id'], $cant, round((float) $data['precio'] / $cant, 2),
                    'Compra: ' . mb_substr((string) $compra->item, 0, 150), ['compra_id' => $compra->id],
                );
            }
        });

        return response()->json($this->comoJson($compra->fresh(['solicitante:id,nombre', 'registradoPor:id,nombre'])));
    }

    /**
     * DELETE /api/compras/{id}
     *
     * Solo pendientes, y solo supervisor: una vez comprado es el registro de
     * un gasto real, con foto y todo — no se borra.
     */
    public function destroy(int $id)
    {
        $compra = Compra::findOrFail($id);

        if ($compra->estaComprado()) {
            return response()->json(['message' => 'Ya se compró: es historial y no se puede borrar.'], 422);
        }
        if ($compra->orden_compra_id ?? null) {
            return response()->json(['message' => 'Está en una orden de compra: anula la orden o quítala de ahí primero.'], 422);
        }

        $compra->delete();

        return response()->json(['ok' => true]);
    }
}
