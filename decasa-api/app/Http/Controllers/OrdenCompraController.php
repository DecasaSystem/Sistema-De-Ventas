<?php

namespace App\Http\Controllers;

use App\Models\Gasto;
use App\Models\Material;
use App\Models\OrdenCompra;
use App\Models\OrdenCompraItem;
use App\Services\Compras\CicloDeCompras;
use App\Services\Finanzas\Periodo;
use App\Support\Esquema;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Órdenes de compra (ciclo de compras, auditoría ERP Fase 2; usuario 2026-12-22). Todo con
 * `acceso_compras`; aprobar, con `compras.aprobar` (supervisor). Las cuentas están en
 * `Services/Compras/CicloDeCompras`; aquí solo se valida y se arma el JSON.
 */
class OrdenCompraController extends Controller
{
    /** GET /api/compras/ordenes?estado=abiertas|todas|por_aprobar|… */
    public function index(Request $request)
    {
        $estado = $request->query('estado', 'abiertas');
        $q = OrdenCompra::with(['proveedor:id,nombre', 'items', 'creador:id,nombre'])
            ->when($estado === 'abiertas', fn ($q) => $q->whereIn('estado', OrdenCompra::ABIERTAS))
            ->when($estado === 'cerradas', fn ($q) => $q->whereNotIn('estado', OrdenCompra::ABIERTAS))
            ->when(! in_array($estado, ['abiertas', 'cerradas', 'todas'], true), fn ($q) => $q->where('estado', $estado))
            ->orderByDesc('numero')->limit(200);

        $facturado = $this->facturadoPorOrden($q->pluck('id')->all());

        return response()->json($q->get()->map(fn ($oc) => $this->resumen($oc, $facturado[$oc->id] ?? null)));
    }

    /** GET /api/compras/ordenes/{id} */
    public function show(int $id)
    {
        $oc = OrdenCompra::with(['proveedor', 'items.material:id,nombre,unidad,lleva_existencias', 'creador:id,nombre',
            'aprobador:id,nombre', 'recepciones.items', 'recepciones.recibidaPor:id,nombre', 'facturas.abonos', 'facturas.renglones'])
            ->findOrFail($id);

        return response()->json($this->detalle($oc));
    }

    /** POST /api/compras/ordenes */
    public function store(Request $request)
    {
        $data = $request->validate([
            'proveedor_id'          => 'nullable|integer|exists:proveedores,id',
            'proveedor_nombre'      => 'nullable|required_without:proveedor_id|string|max:120',
            'fecha_entrega'         => 'nullable|date',
            'dias_credito'          => 'nullable|integer|min:0|max:365',
            'notas'                 => 'nullable|string|max:2000',
            'items'                 => 'required|array|min:1|max:80',
            'items.*.material_id'   => 'nullable|integer|exists:materiales,id',
            'items.*.compra_id'     => 'nullable|integer|exists:compras,id',
            'items.*.descripcion'   => 'nullable|string|max:150',
            'items.*.unidad'        => 'nullable|string|max:30',
            'items.*.cantidad'      => 'required|numeric|min:0.0001',
            'items.*.precio'        => 'required|numeric|min:0',
        ], [
            'proveedor_nombre.required_without' => 'Escoge el proveedor o escribe su nombre.',
            'items.required'                    => 'Agrega al menos un material o producto.',
            'items.*.cantidad.required'         => 'Falta la cantidad de un renglón.',
            'items.*.precio.required'           => 'Falta el precio de un renglón.',
        ]);

        $oc = CicloDeCompras::crear($data, $request->user());

        return $this->show($oc->id)->setStatusCode(201);
    }

    /** POST /api/compras/ordenes/{id}/aprobar */
    public function aprobar(Request $request, int $id)
    {
        abort_unless($request->user()->puede('compras.aprobar'), 403, 'Solo un supervisor aprueba órdenes de compra.');
        CicloDeCompras::aprobar(OrdenCompra::findOrFail($id), $request->user());

        return $this->show($id);
    }

    /** POST /api/compras/ordenes/{id}/rechazar */
    public function rechazar(Request $request, int $id)
    {
        abort_unless($request->user()->puede('compras.aprobar'), 403, 'Solo un supervisor aprueba órdenes de compra.');
        $data = $request->validate(['motivo' => 'required|string|max:200'], ['motivo.required' => 'Di por qué no se aprueba.']);
        CicloDeCompras::rechazar(OrdenCompra::findOrFail($id), $data['motivo'], $request->user());

        return $this->show($id);
    }

    /** POST /api/compras/ordenes/{id}/enviada — se le mandó al proveedor (WhatsApp, correo). */
    public function enviada(int $id)
    {
        CicloDeCompras::marcarEnviada(OrdenCompra::findOrFail($id));

        return $this->show($id);
    }

    /** POST /api/compras/ordenes/{id}/cerrar — lo que falta ya no llega. */
    public function cerrar(Request $request, int $id)
    {
        $data = $request->validate(['motivo' => 'required|string|max:200'], ['motivo.required' => 'Di por qué se cierra (ej. el proveedor no tiene más).']);
        CicloDeCompras::cerrar(OrdenCompra::findOrFail($id), $data['motivo'], $request->user());

        return $this->show($id);
    }

    /** POST /api/compras/ordenes/{id}/anular — no ha llegado nada. */
    public function anular(Request $request, int $id)
    {
        $data = $request->validate(['motivo' => 'required|string|max:200'], ['motivo.required' => 'Di por qué se anula.']);
        CicloDeCompras::anular(OrdenCompra::findOrFail($id), $data['motivo'], $request->user());

        return $this->show($id);
    }

    /** POST /api/compras/ordenes/{id}/recibir — llegó mercancía, con o sin la factura. */
    public function recibir(Request $request, int $id)
    {
        $data = $request->validate([
            'fecha'                         => 'nullable|date',
            'notas'                         => 'nullable|string|max:1000',
            'fotos'                         => 'nullable|array|max:10',
            'items'                         => 'required|array|min:1',
            'items.*.orden_compra_item_id'  => 'required|integer',
            'items.*.cantidad'              => 'nullable|numeric|min:0',
            'con_factura'                   => 'nullable|boolean',
        ] + $this->reglasFactura('factura.', false));

        $factura = null;
        if (! empty($data['con_factura'])) {
            $factura = $data['factura'] ?? [];
            if (empty($factura['fecha_factura'])) $factura['fecha_factura'] = $data['fecha'] ?? Periodo::hoy()->toDateString();
            $factura['confirmar_diferencias'] = (bool) $request->input('confirmar_diferencias');
        }

        CicloDeCompras::recibir(OrdenCompra::findOrFail($id), $data['items'],
            ['fecha' => $data['fecha'] ?? null, 'notas' => $data['notas'] ?? null, 'fotos' => $data['fotos'] ?? null],
            $factura, $request->user());

        return $this->show($id);
    }

    /** POST /api/compras/ordenes/{id}/facturas — llegó la factura después de la mercancía. */
    public function factura(Request $request, int $id)
    {
        $data = $request->validate($this->reglasFactura('', true) + [
            'items'                         => 'required|array|min:1',
            'items.*.orden_compra_item_id'  => 'required|integer',
            'items.*.cantidad'              => 'nullable|numeric|min:0',
            'items.*.precio'                => 'required|numeric|min:0',
            'confirmar_diferencias'         => 'nullable|boolean',
        ]);

        CicloDeCompras::registrarFactura(OrdenCompra::findOrFail($id), $data, $request->user());

        return $this->show($id);
    }

    private function reglasFactura(string $p, bool $obligatoria): array
    {
        return [
            "{$p}numero_factura"      => 'nullable|string|max:60',
            "{$p}fecha_factura"       => ($obligatoria ? 'required' : 'nullable') . '|date',
            "{$p}fecha_vencimiento"   => 'nullable|date',
            "{$p}de_contado"          => 'nullable|boolean',
            "{$p}metodo_pago"         => ['nullable', Rule::in(Gasto::METODOS)],
            "{$p}comprobante_fotos"   => 'nullable|array|max:10',
            "{$p}notas"               => 'nullable|string|max:2000',
            "{$p}actualizar_precios"  => 'nullable|array',
            "{$p}actualizar_precios.*"=> 'integer',
            "{$p}precios"             => 'nullable|array',
        ];
    }

    /** GET /api/compras/materiales — el catálogo de Costos para armar la OC (con lo que falta). */
    public function materiales()
    {
        $cols = ['id', 'nombre', 'unidad', 'precio_unitario'];
        $conExist = Esquema::columna('materiales', 'lleva_existencias');
        if ($conExist) array_push($cols, 'lleva_existencias', 'existencia', 'apartado', 'stock_minimo');

        $q = Material::query()->select($cols)->orderBy('nombre');
        if (Esquema::columna('materiales', 'activo')) $q->where('activo', true);

        return response()->json($q->get()->map(function ($m) use ($conExist) {
            $libre = $conExist ? round((float) $m->existencia - (float) $m->apartado, 4) : null;

            return [
                'id'                => $m->id,
                'nombre'            => $m->nombre,
                'unidad'            => $m->unidad,
                'precio'            => (float) $m->precio_unitario,
                'lleva_existencias' => (bool) ($m->lleva_existencias ?? false),
                'libre'             => $libre,
                'stock_minimo'      => $conExist && $m->stock_minimo !== null ? (float) $m->stock_minimo : null,
                'bajo_minimo'       => $conExist && $m->lleva_existencias && $m->stock_minimo !== null && $libre < (float) $m->stock_minimo,
            ];
        }));
    }

    /** GET /api/compras/materiales/{id}/precios — a cuánto se ha comprado, factura por factura. */
    public function precios(int $id)
    {
        $m = Material::findOrFail($id);

        return response()->json([
            'material' => ['id' => $m->id, 'nombre' => $m->nombre, 'unidad' => $m->unidad, 'precio' => (float) $m->precio_unitario,
                           'costo_promedio' => isset($m->costo_promedio) ? (float) $m->costo_promedio : null],
            'compras'  => CicloDeCompras::preciosDeMaterial($id),
        ]);
    }

    /** GET /api/compras/proveedores/evaluacion */
    public function evaluacion()
    {
        return response()->json(CicloDeCompras::evaluacionProveedores());
    }

    /** GET /api/compras/ajustes */
    public function ajustes(Request $request)
    {
        return response()->json(['tope_aprobacion' => CicloDeCompras::tope(), 'puede_aprobar' => $request->user()->puede('compras.aprobar'),
                                 'precio_en_recetas' => $request->user()->puede('compras.precio_en_recetas')]);
    }

    /** PUT /api/compras/ajustes — el tope de aprobación (supervisor). */
    public function guardarAjustes(Request $request)
    {
        abort_unless($request->user()->puede('compras.aprobar'), 403, 'Solo un supervisor cambia el tope de aprobación.');
        $data = $request->validate(['tope_aprobacion' => 'required|numeric|min:0']);
        CicloDeCompras::guardarTope((float) $data['tope_aprobacion']);

        return $this->ajustes($request);
    }

    // ── JSON ──────────────────────────────────────────────────────────────

    private function facturadoPorOrden(array $ids): array
    {
        if (! $ids || ! Esquema::columna('cuentas_por_pagar', 'orden_compra_id')) return [];

        return \App\Models\CuentaPorPagar::with('abonos')->whereIn('orden_compra_id', $ids)->where('estado', '!=', 'anulada')->get()
            ->groupBy('orden_compra_id')
            ->map(fn ($fs) => ['facturas' => $fs->count(), 'facturado' => (float) $fs->sum('monto'), 'saldo' => (float) $fs->sum(fn ($f) => $f->saldo())])
            ->all();
    }

    private function resumen(OrdenCompra $oc, ?array $fact): array
    {
        $hoy = Periodo::hoy()->toDateString();
        $pedido   = (float) $oc->items->sum('cantidad');
        $recibido = (float) $oc->items->sum(fn ($i) => min((float) $i->cantidad_recibida, (float) $i->cantidad));

        return [
            'id'              => $oc->id,
            'numero'          => $oc->numero,
            'referencia'      => $oc->referencia(),
            'proveedor_id'    => $oc->proveedor_id,
            'proveedor'       => $oc->nombreProveedor(),
            'estado'          => $oc->estado,
            'fecha_entrega'   => $oc->fecha_entrega?->toDateString(),
            'atrasada'        => $oc->fecha_entrega && in_array($oc->estado, [OrdenCompra::APROBADA, OrdenCompra::PARCIAL], true)
                                 && $oc->fecha_entrega->toDateString() < $hoy,
            'total'           => (float) $oc->total,
            'renglones'       => $oc->items->count(),
            'resumen_items'   => $oc->items->take(3)->pluck('descripcion')->all(),
            'pct_recibido'    => $pedido > 0 ? (int) floor($recibido / $pedido * 100) : 0,
            'facturas'        => $fact['facturas'] ?? 0,
            'facturado'       => $fact['facturado'] ?? 0.0,
            'saldo'           => $fact['saldo'] ?? 0.0,
            'enviada'         => (bool) $oc->enviada_at,
            'creada_por'      => $oc->creador?->nombre,
            'creada_en'       => $oc->created_at?->toIso8601String(),
        ];
    }

    private function detalle(OrdenCompra $oc): array
    {
        $facturas = $oc->facturas->where('estado', '!=', 'anulada');

        return $this->resumen($oc, [
            'facturas' => $facturas->count(), 'facturado' => (float) $facturas->sum('monto'),
            'saldo' => (float) $facturas->sum(fn ($f) => $f->saldo()),
        ]) + [
            'dias_credito'    => $oc->dias_credito,
            'notas'           => $oc->notas,
            'telefono'        => $oc->proveedor?->telefono,
            'whatsapp'        => $oc->proveedor?->usuario_whatsapp ?? null,
            'correo'          => $oc->proveedor?->correo,
            'aprobada_por'    => $oc->aprobador?->nombre,
            'aprobada_en'     => $oc->aprobada_at?->toIso8601String(),
            'enviada_en'      => $oc->enviada_at?->toIso8601String(),
            'motivo_cierre'   => $oc->motivo_cierre,
            'items'           => $oc->items->map(fn (OrdenCompraItem $i) => [
                'id'                 => $i->id,
                'material_id'        => $i->material_id,
                'lleva_existencias'  => (bool) ($i->material?->lleva_existencias ?? false),
                'compra_id'          => $i->compra_id,
                'descripcion'        => $i->descripcion,
                'unidad'             => $i->unidad,
                'cantidad'           => (float) $i->cantidad,
                'precio'             => (float) $i->precio,
                'subtotal'           => round((float) $i->cantidad * (float) $i->precio, 2),
                'recibida'           => (float) $i->cantidad_recibida,
                'facturada'          => (float) $i->cantidad_facturada,
                'precio_facturado'   => $i->precio_facturado !== null ? (float) $i->precio_facturado : null,
                'falta'              => $i->falta(),
            ])->values(),
            'recepciones'     => $oc->recepciones->map(fn ($r) => [
                'id'          => $r->id,
                'fecha'       => $r->fecha->toDateString(),
                'recibida_por'=> $r->recibidaPor?->nombre,
                'con_factura' => (bool) $r->cuenta_por_pagar_id,
                'notas'       => $r->notas,
                'fotos'       => $r->fotos ?? [],
                'items'       => $r->items->map(fn ($ri) => [
                    'orden_compra_item_id' => $ri->orden_compra_item_id,
                    'cantidad'             => (float) $ri->cantidad,
                    'costo_unitario'       => $ri->costo_unitario !== null ? (float) $ri->costo_unitario : null,
                ])->values(),
            ])->values(),
            'facturas_lista'  => $oc->facturas->map(fn ($f) => [
                'id'                => $f->id,
                'numero_factura'    => $f->numero_factura,
                'fecha_factura'     => $f->fecha_factura->toDateString(),
                'fecha_vencimiento' => $f->fecha_vencimiento->toDateString(),
                'monto'             => (float) $f->monto,
                'pagado'            => $f->pagado(),
                'saldo'             => $f->saldo(),
                'estado'            => $f->estado,
                'vencida'           => $f->estado === 'pendiente' && $f->fecha_vencimiento->toDateString() < Periodo::hoy()->toDateString(),
                'comprobante_fotos' => $f->comprobante_fotos ?? [],
            ])->values(),
            'avisos'          => CicloDeCompras::cuadre($oc),
        ];
    }
}
