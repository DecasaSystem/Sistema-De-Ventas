<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\Inventario;
use App\Models\InventarioMovimiento;
use App\Models\InventarioVariante;
use App\Models\InventarioVarianteCombinacion;
use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\Produccion;
use App\Models\ProductoVariante;
use App\Models\Usuario;
use App\Mail\CotizacionEnviadaMail;
use App\Services\ConsumoTelas;
use App\Services\NotificacionService;
use App\Support\BuscarPorPalabras;
use App\Support\ConvierteImagenesPdf;
use App\Support\StockMedida;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Cotizaciones: propuestas de precio para clientes que todavía no compran.
 *
 * Diferencias con una orden (a propósito):
 *   - no valida stock ni reserva inventario
 *   - no crea producción ni comisión
 *   - no consume consecutivo de orden (usa COT-N por grupo de tienda)
 *   - el cliente es opcional; basta un contacto suelto o nada
 *   - no pide firma, anexo, comprobante ni anticipo
 */
class CotizacionController extends Controller
{
    use ConvierteImagenesPdf;

    /** Días de vigencia de fábrica; los vigentes se cambian en Gestión → Documentos → Cotización. */
    private const DIAS_VIGENCIA = 15;

    /**
     * GET /api/cotizaciones
     * Vendedor: solo las suyas. Supervisor y facturador: todas.
     * Filtros: cotizacion_estado (uno o varios con coma), tienda_id, desde, hasta,
     * search, vencidas. La primera página trae cuántas hay activas.
     */
    public function index(Request $request)
    {
        $usuario = $request->user();

        $estados = array_filter(explode(',', (string) $request->query('cotizacion_estado')));

        $query = Orden::cotizacionesQueVe($usuario, in_array('convertida', $estados, true))
            ->with([
                'cliente:id,nombre,telefono',
                'tienda:id,nombre',
                'vendedor:id,nombre',
            ])
            ->withCount('items');

        if ($estados) {
            $query->whereIn('cotizacion_estado', $estados);
        }
        if ($v = $request->query('tienda_id')) {
            $query->where('tienda_id', $v);
        }
        if ($v = $request->query('desde')) {
            $query->whereDate('created_at', '>=', $v);
        }
        if ($v = $request->query('hasta')) {
            $query->whereDate('created_at', '<=', $v);
        }

        // Vencidas se filtra por fecha, no por estado guardado.
        if ($request->boolean('vencidas')) {
            $query->whereDate('cotizacion_valida_hasta', '<', \App\Services\RangoFechas::hoyTexto())
                  ->whereNotIn('cotizacion_estado', ['convertida', 'perdida']);
        }

        if ($search = $request->query('search')) {
            $limpio = ltrim(trim($search), '#');
            $limpio = preg_replace('/^cot-?/i', '', $limpio);

            if ($limpio !== '') $query->where(function ($q) use ($limpio) {
                $q->whereHas('cliente', fn ($c) => BuscarPorPalabras::en($c, $limpio, ['nombre', 'telefono']))
                  ->orWhere(fn ($c) => BuscarPorPalabras::en($c, $limpio, ['contacto_nombre', 'contacto_telefono']));
                if (is_numeric($limpio)) {
                    $q->orWhere('cotizacion_numero', (int) $limpio);
                }
            });
        }

        $pagina = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(20);

        return response()->json($pagina->toArray() + ($pagina->currentPage() > 1 ? [] : [
            'activas' => Orden::cotizacionesQueVe($usuario)->whereIn('cotizacion_estado', ['abierta', 'enviada'])->count(),
        ]));
    }

    /**
     * POST /api/cotizaciones
     * No toca inventario ni exige stock: es solo una propuesta de precio.
     */
    /**
     * Si este envío ya había llegado, la respuesta que lleva a esa cotización
     * (ver OrdenController::ordenYaEnviada). Sin `id`: la pantalla, al verlo,
     * pediría otra vez la consulta de costo que ya pidió el primer envío.
     */
    private function cotizacionYaEnviada(?string $clave)
    {
        if (! $clave || ! Orden::tieneClaveEnvio()) return null;

        $cotizacion = Orden::where('clave_envio', $clave)->first();
        if (! $cotizacion) return null;

        return response()->json([
            'message'       => "Esta cotización ya se había registrado ({$cotizacion->referencia}). No se creó otra.",
            'cotizacion_id' => $cotizacion->id,
            'ya_existia'    => true,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            // Cliente opcional: puede venir un cliente formal, un contacto suelto, o nada.
            'cliente_id'                         => 'nullable|exists:clientes,id',
            'contacto_nombre'                    => 'nullable|string|max:150',
            'contacto_telefono'                  => 'nullable|string|max:40',
            'contacto_email'                     => 'nullable|email|max:150',

            'tienda_id'                          => 'required|exists:tiendas,id',
            'canal'                              => 'required|in:fisica,whatsapp,instagram,facebook,pagina,red_social,otro',
            'notas'                              => 'nullable|string|max:1000',
            'descuento_total'                    => 'nullable|numeric|min:0',
            // El descuento si paga en efectivo o transferencia: la pantalla lo
            // deja poner y antes se perdía al guardar (el total guardado no era
            // el que se veía). Monto primero, como en la orden.
            'descuento_condicionado_monto'       => 'nullable|numeric|min:0',
            'descuento_condicionado_pct'         => 'nullable|numeric|min:0|max:100',
            // El flete (usuario, 2026-12-04): se cotiza y pasa a la orden.
            'costo_envio'                        => 'nullable|numeric|min:0|max:100000000',
            'dias_vigencia'                      => 'nullable|integer|min:1|max:180',

            'items'                              => 'required|array|min:1',
            'items.*.producto_id'                => 'nullable|integer|exists:productos,id',
            'items.*.nombre_custom'              => 'required_without:items.*.producto_id|nullable|string|max:200',
            'items.*.categoria_custom'           => 'nullable|string|max:100',
            'items.*.variante_id'                => 'nullable|integer|exists:producto_variantes,id',
            'items.*.combo_config_id'            => 'nullable|integer|exists:producto_variante_configs,id',
            'items.*.variante_detalle'           => 'nullable|string|max:200',
            'items.*.venta_juego'                => 'nullable|in:juego,pieza',
            'items.*.tienda_origen_id'           => 'nullable|integer|exists:tiendas,id',
            'items.*.cantidad'                   => 'required|integer|min:1',
            'items.*.precio_unitario'            => 'required|numeric|min:0',
            // El descuento propio del producto (el precio ya llega rebajado).
            'items.*.descuento_unitario'         => 'nullable|numeric|min:0',
            'items.*.descuento_pct'              => 'nullable|numeric|min:0|max:100',
            'items.*.es_personalizado'           => 'nullable|boolean',
            'items.*.fabricar_pedido'            => 'nullable|boolean',
            'items.*.producto_unico'             => 'nullable|boolean',
            // Lo mismo que se guarda de un producto en una orden (revisión del
            // 2026-12-03): antes la cotización no lo recibía y al pasarla a
            // orden la restauración salía como venta (número de venta, meta,
            // anexo de ventas), el obsequio como producto sin precio, la
            // promoción sin nombre y la medida "tela por definir" como stock.
            'items.*.es_restauracion'            => 'nullable|boolean',
            'items.*.es_regalo'                  => 'nullable|boolean',
            'items.*.promocion_id'               => 'nullable|integer',
            'items.*.tela_por_definir'           => 'nullable|boolean',
            'items.*.specs_personalizacion'      => 'nullable|array',
            // La ficha de la declaración de diseños especiales (DeclaracionEspeciales).
            'items.*.ficha_especial'             => 'nullable|array',
            'items.*.boceto_url'                 => 'nullable|string|max:500',
            'items.*.boceto_urls'                => 'nullable|array',
            // Igual que en las órdenes: la clave del envío, repetida en cada
            // reintento, para que un internet malo no deje dos cotizaciones.
            'clave_envio'                        => 'nullable|string|max:64',
        ]);

        if ($yaEnviada = $this->cotizacionYaEnviada($data['clave_envio'] ?? null)) {
            return $yaEnviada;
        }

        $tiendaId = $data['tienda_id'];

        // Producto que se vende en juego: la cantidad llega en piezas.
        foreach ($data['items'] as $k => $i) {
            $juego = OrdenItem::datosDeJuego($i);
            if (is_string($juego)) {
                return response()->json(['message' => $juego], 422);
            }
            $data['items'][$k]['_juego'] = $juego;
        }

        // Venta o restauración, no las dos: la misma regla que al crear la
        // orden (OrdenController::store). Si se dejara pasar aquí, al
        // convertirla no habría cómo numerarla ni contarla.
        $conRest = collect($data['items'])->filter(fn ($i) => ! empty($i['es_restauracion']))->count();
        if ($conRest > 0 && $conRest < count($data['items'])) {
            return response()->json([
                'message' => 'Una cotización es de venta o de restauración, no las dos. Haz la restauración en una cotización aparte.',
            ], 422);
        }
        $esRestauracion = $conRest > 0;

        $subtotal       = collect($data['items'])->sum(fn($i) => $i['cantidad'] * $i['precio_unitario']);
        $descuentoTotal = min((float) ($data['descuento_total'] ?? 0), $subtotal);
        $base           = $subtotal - $descuentoTotal;

        // Descuento por efectivo o transferencia, sobre lo ya rebajado (como
        // en la orden). Al convertirla, si el anticipo es con tarjeta, Addi u
        // otro, se quita (ver convertir).
        $condMonto = isset($data['descuento_condicionado_monto'])
            ? (float) $data['descuento_condicionado_monto']
            : round($base * (float) ($data['descuento_condicionado_pct'] ?? 0) / 100, 2);
        $descuentoCondicionado = max(0.0, min(round($condMonto, 2), $base));
        $pctCondicionado = $descuentoCondicionado > 0 && $base > 0 ? $descuentoCondicionado / $base * 100 : null;

        // El flete va encima, entero (ningún descuento lo rebaja; ver Orden::costoEnvio).
        $costoEnvio = round(max(0.0, (float) ($data['costo_envio'] ?? 0)), 2);

        $valorTotal = $base - $descuentoCondicionado + $costoEnvio;

        $promos = OrdenController::promocionesDeLaVenta($data['items'], (int) $tiendaId);
        // A qué aplica sí se mira; el cupo no, porque una cotización no aparta (se mira al convertirla).
        OrdenController::validarPromocionesDeLaVenta($promos, $data['items'], (int) $tiendaId, false);

        try {
        $cotizacion = DB::transaction(function () use ($data, $tiendaId, $valorTotal, $descuentoTotal, $request, $esRestauracion, $descuentoCondicionado, $pctCondicionado, $promos, $costoEnvio) {
            $orden = Orden::create([
                ...Orden::conClaveEnvio($data['clave_envio'] ?? null),
                'cliente_id'              => $data['cliente_id'] ?? null,
                'contacto_nombre'         => $data['contacto_nombre'] ?? null,
                'contacto_telefono'       => $data['contacto_telefono'] ?? null,
                'contacto_email'          => $data['contacto_email'] ?? null,
                'vendedor_id'             => $request->user()->id,
                'tienda_id'               => $tiendaId,
                'canal'                   => $data['canal'],
                'tipo'                    => $esRestauracion ? 'restauracion' : 'venta',
                'estado'                  => 'cotizacion',
                'cotizacion_estado'       => 'abierta',
                // Desde el día de hoy en Colombia: con now() (UTC), una
                // cotización hecha después de las 7 p. m. valía un día menos.
                'cotizacion_valida_hasta' => \App\Services\RangoFechas::hoy()->addDays($data['dias_vigencia'] ?? self::diasVigencia())->toDateString(),
                'valor_total'             => $valorTotal,
                'descuento_total'         => $descuentoTotal,
                ...(\App\Support\Esquema::columna('ordenes', 'descuento_condicionado') ? [
                    'descuento_condicionado'     => $descuentoCondicionado,
                    'descuento_condicionado_pct' => $pctCondicionado,
                ] : []),
                ...(\App\Support\Esquema::columna('ordenes', 'costo_envio') ? ['costo_envio' => $costoEnvio] : []),
                'anticipo_pct'            => 0,
                'notas'                   => $data['notas'] ?? null,
            ]);

            // Ítems: misma forma que en una orden, pero sin tocar inventario
            // ni crear producción.
            foreach ($data['items'] as $itemData) {
                $esPersonalizado  = (bool) ($itemData['es_personalizado'] ?? false);
                $esProductoCustom = empty($itemData['producto_id']);

                $varianteId     = $itemData['variante_id']      ?? null;
                $origenTiendaId = $itemData['tienda_origen_id'] ?? $tiendaId;

                $specsExtra = $itemData['specs_personalizacion'] ?? null;
                if ($varianteId && ! $esPersonalizado && ! $esProductoCustom) {
                    $v = ProductoVariante::find($varianteId);
                    $specsExtra = array_merge($specsExtra ?? [], [
                        'variante_marca' => $v?->marca_tela,
                        'variante_color' => $v?->nombre_color,
                    ]);
                }

                OrdenItem::create([
                    'orden_id'              => $orden->id,
                    'producto_id'           => $itemData['producto_id'] ?? null,
                    'nombre_custom'         => $esProductoCustom ? ($itemData['nombre_custom'] ?? null) : null,
                    'categoria_custom'      => $esProductoCustom ? ($itemData['categoria_custom'] ?? null) : null,
                    'variante_id'           => $varianteId,
                    'combo_config_id'       => $itemData['combo_config_id'] ?? null,
                    'variante_detalle'      => OrdenItem::detalleDeVariante(
                        $itemData['variante_detalle'] ?? null,
                        $itemData['combo_config_id'] ?? null,
                        $varianteId
                    ),
                    ...($itemData['_juego'] ?? []),
                    'tienda_origen_id'      => $origenTiendaId !== $tiendaId ? $origenTiendaId : null,
                    'cantidad'              => $itemData['cantidad'],
                    'precio_unitario'       => $itemData['precio_unitario'],
                    ...OrdenItem::descuentoDe($itemData),
                    'es_personalizado'      => $esPersonalizado || $esProductoCustom,
                    'fabricar_pedido'       => (bool) ($itemData['fabricar_pedido'] ?? false) && ! $esProductoCustom,
                    // Un mueble que ya está hecho: la marca viaja para que al
                    // aceptar la cotización la orden tampoco lo mande al taller.
                    'producto_unico'        => (bool) ($itemData['producto_unico'] ?? false),
                    'es_restauracion'       => (bool) ($itemData['es_restauracion'] ?? false),
                    'es_regalo'             => (bool) ($itemData['es_regalo'] ?? false),
                    ...(\App\Support\Esquema::columna('orden_items', 'tela_por_definir') ? [
                        'tela_por_definir' => ! empty($itemData['tela_por_definir']) && ! $varianteId
                            && ! $esPersonalizado && ! $esProductoCustom && empty($itemData['producto_unico']),
                    ] : []),
                    ...OrdenController::promocionDelItem($promos, $itemData, $varianteId, $itemData['combo_config_id'] ?? null),
                    'specs_personalizacion' => $specsExtra,
                    'boceto_url'            => isset($itemData['boceto_urls'])
                        ? (array_values(array_filter($itemData['boceto_urls']))[0] ?? null)
                        : ($itemData['boceto_url'] ?? null),
                    'boceto_fotos'          => isset($itemData['boceto_urls']) && count(array_filter($itemData['boceto_urls'])) > 1
                        ? array_values(array_filter($itemData['boceto_urls']))
                        : null,
                    'fecha_entrega_prom'    => null,
                    ...(($ficha = \App\Support\DeclaracionEspeciales::normalizarFicha($itemData['ficha_especial'] ?? null))
                        ? ['ficha_especial' => $ficha] : []),
                ]);
            }

            $this->asignarNumeroCotizacion($orden);

            return $orden;
        });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Dos envíos iguales a la vez: el otro ya la creó.
            if ($yaEnviada = $this->cotizacionYaEnviada($data['clave_envio'] ?? null)) {
                return $yaEnviada;
            }
            throw $e;
        }

        return response()->json(
            $cotizacion->load(['cliente:id,nombre,telefono', 'tienda:id,nombre', 'vendedor:id,nombre', 'items']),
            201
        );
    }

    /**
     * GET /api/cotizaciones/{id}
     */
    public function show(Request $request, int $id)
    {
        $cotizacion = Orden::cotizaciones()
            ->with([
                'cliente',
                'tienda:id,nombre',
                'vendedor:id,nombre,firma_url',
                'items.producto:id,nombre,categoria',
                'items.variante',
                ...(\App\Support\Esquema::columna('orden_items', 'promocion_id') ? ['items.promocion:id,nombre,tipo,valor'] : []),
            ])
            ->findOrFail($id);

        if (! $this->puedeVer($request->user(), $cotizacion)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        return response()->json($cotizacion);
    }

    /**
     * PATCH /api/cotizaciones/{id}/estado
     * Marca la cotización como enviada o perdida. Convertir en orden es otro
     * flujo aparte porque exige cliente formal, firma y anticipo.
     */
    public function cambiarEstado(Request $request, int $id)
    {
        $data = $request->validate([
            'cotizacion_estado' => 'required|in:abierta,enviada,perdida',
            'motivo_perdida'    => 'nullable|string|max:300',
            // El motivo de la lista de Gestión (embudo, 2026-12-23). Obligatorio al marcarla perdida.
            'motivo_lista'      => 'nullable|string|max:60',
        ]);
        $hayLista = \App\Support\Esquema::columna('ordenes', 'motivo_perdida_lista');
        if ($data['cotizacion_estado'] === 'perdida' && $hayLista && empty($data['motivo_lista']) && $request->has('motivo_lista')) {
            return response()->json(['message' => 'Escoge por qué se perdió.'], 422);
        }

        $cotizacion = Orden::cotizaciones()->findOrFail($id);

        if (! $this->puedeVer($request->user(), $cotizacion)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        if ($cotizacion->cotizacion_estado === 'convertida') {
            return response()->json([
                'message' => 'Esta cotización ya se convirtió en orden.',
            ], 422);
        }

        $cotizacion->update([
            'cotizacion_estado' => $data['cotizacion_estado'],
            'motivo_perdida'    => $data['cotizacion_estado'] === 'perdida'
                ? ($data['motivo_perdida'] ?? null)
                : null,
        ] + ($hayLista ? [
            'motivo_perdida_lista' => $data['cotizacion_estado'] === 'perdida' ? ($data['motivo_lista'] ?? null) : null,
            'perdida_at'           => $data['cotizacion_estado'] === 'perdida' ? now() : null,
        ] : []));

        return response()->json($cotizacion->fresh());
    }

    /**
     * DELETE /api/cotizaciones/{id}
     * Se puede borrar sin consecuencias: no reservó stock ni generó comisión.
     */
    public function destroy(Request $request, int $id)
    {
        $cotizacion = Orden::cotizaciones()->findOrFail($id);

        if (! $this->puedeVer($request->user(), $cotizacion)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        if ($cotizacion->cotizacion_estado === 'convertida') {
            return response()->json([
                'message' => 'No se puede eliminar una cotización que ya es orden.',
            ], 422);
        }

        DB::transaction(function () use ($cotizacion) {
            OrdenItem::where('orden_id', $cotizacion->id)->delete();
            $cotizacion->delete();
        });

        return response()->json(['message' => 'Cotización eliminada.']);
    }

    /**
     * POST /api/cotizaciones/{id}/verificar
     * Antes de convertir: avisa si algún precio cambió respecto al catálogo y
     * si falta stock. No modifica nada — es para que el vendedor decida.
     */
    public function verificar(Request $request, int $id)
    {
        $cotizacion = Orden::cotizaciones()
            ->with(['items.producto:id,nombre,precio_base,precio_pieza', 'items.variante', 'items.comboConfig'])
            ->findOrFail($id);

        if (! $this->puedeVer($request->user(), $cotizacion)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        return response()->json([
            'esta_vencida'     => $cotizacion->esta_vencida,
            'valida_hasta'     => $cotizacion->cotizacion_valida_hasta?->toDateString(),
            'precios_cambiados' => $this->preciosCambiados($cotizacion),
            'faltantes_stock'  => $this->faltantesStock($cotizacion),
        ]);
    }

    /**
     * POST /api/cotizaciones/{id}/convertir
     * El cliente aceptó: la cotización pasa a ser orden real. Aquí sí se exige
     * cliente formal y firma, se reserva inventario y se asigna número de orden.
     *
     * Los precios cotizados se respetan aunque el catálogo haya cambiado: es lo
     * que se le prometió al cliente. El cambio solo se advierte.
     */
    public function convertir(Request $request, int $id)
    {
        $usuario = $request->user();

        $cotizacion = Orden::cotizaciones()
            ->with(['items.producto:id,nombre,precio_base,precio_pieza', 'items.variante', 'items.comboConfig'])
            ->findOrFail($id);

        if (! $this->puedeVer($usuario, $cotizacion)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        if ($cotizacion->cotizacion_estado === 'convertida') {
            return response()->json(['message' => 'Esta cotización ya se convirtió en orden.'], 422);
        }

        // En una restauración el anexo es opcional (Orden::esSoloRestauracion).
        $esPresencial = $cotizacion->canal === 'fisica' && ! $cotizacion->esSoloRestauracion();

        $data = $request->validate([
            // Cliente formal: obligatorio para una orden. Puede venir uno existente
            // o los datos para crearlo.
            'cliente_id'          => 'required_without:cliente_nuevo|nullable|exists:clientes,id',
            'cliente_nuevo'       => 'required_without:cliente_id|nullable|array',
            'cliente_nuevo.nombre'   => 'required_with:cliente_nuevo|string|max:150',
            'cliente_nuevo.telefono' => 'required_with:cliente_nuevo|string|max:40',
            'cliente_nuevo.cedula'   => 'nullable|string|max:40',
            'cliente_nuevo.email'    => 'nullable|email|max:150',

            'firma_url'           => 'required|string|max:500',
            'anticipo_monto'      => 'required|numeric|min:0',
            'anticipo_metodo'     => 'nullable|in:efectivo,transferencia,tarjeta,addi,otro',
            'anticipo_referencia' => 'nullable|string|max:100',
            'anticipo_pagos'                => 'nullable|array|min:1',
            'anticipo_pagos.*.monto'        => 'required_with:anticipo_pagos|numeric|min:0.01',
            'anticipo_pagos.*.metodo'       => 'required_with:anticipo_pagos|in:efectivo,transferencia,tarjeta,addi,otro',
            'anticipo_pagos.*.referencia'   => 'nullable|string|max:100',
            'anticipo_pct'        => 'nullable|numeric|min:0|max:100',
            // El comprobante del anticipo, como en Nueva orden. Antes la
            // conversión no lo recibía y el pago quedaba sin soporte.
            'factura_foto_url'    => 'nullable|string|max:500',
            'factura_fotos'       => 'nullable|array|max:10',
            'factura_fotos.*'     => 'string|max:500',

            'anexo_foto_url'      => ($esPresencial ? 'required' : 'nullable') . '|string|max:500',
            // La declaración de diseños especiales en papel (DeclaracionEspeciales).
            'declaracion_foto_url' => 'nullable|string|max:500',
            'departamento_envio'  => 'nullable|string|max:100',
            'ciudad_envio'        => 'nullable|string|max:100',
            'direccion_envio'     => 'nullable|string|max:300',
            'notas'               => 'nullable|string|max:1000',
            // Lo que se le promete al cliente al cerrar. Pasa a ser la fecha
            // de entrega de la orden, igual que en una venta directa.
            'fecha_sugerida_vendedor' => 'nullable|date|after:2020-01-01|before:2100-01-01',

            // El vendedor confirma que vio las advertencias de precio.
            'aceptar_cambios_precio' => 'nullable|boolean',

            // Descuento especial: la orden nace con serie FV2.
            'es_fv2'       => 'nullable|boolean',
            'motivo_serie' => 'nullable|string|max:300',
            // FV2 a la que no se le quita el IVA en la comisión (con permiso).
            'fv2_sin_iva'  => 'nullable|boolean',
        ]);

        // La fecha que se promete al cerrar no va en un día que ya pasó
        // (App\Support\FechaPrometida): la orden nacería atrasada.
        \App\Support\FechaPrometida::frenarSiYaPaso($data['fecha_sugerida_vendedor'] ?? null, [], 'fecha_sugerida_vendedor');

        if ($cotizacion->esta_vencida && ! $request->boolean('aceptar_cambios_precio')) {
            return response()->json([
                'message' => 'Esta cotización está vencida. Revisa los precios antes de convertirla.',
                'esta_vencida' => true,
                'precios_cambiados' => $this->preciosCambiados($cotizacion),
            ], 409);
        }

        $cambios = $this->preciosCambiados($cotizacion);
        if (! empty($cambios) && ! $request->boolean('aceptar_cambios_precio')) {
            return response()->json([
                'message' => 'Algunos precios cambiaron desde que se cotizó.',
                'precios_cambiados' => $cambios,
            ], 409);
        }

        // Declaración de diseños especiales: donde se pide el anexo, también
        // lo que se fabrica a la medida la pide (aquí, la foto del papel). Con
        // productos sin precio queda esperando cotización y se pide al confirmarla.
        $quedaSinPrecio = $cotizacion->items->contains(fn ($i) => $i->es_personalizado && (float) $i->precio_unitario === 0.0 && ! $i->es_regalo);
        if ($esPresencial && ! $quedaSinPrecio && ($falta =\App\Support\DeclaracionEspeciales::faltaEnOrden($cotizacion, $data['declaracion_foto_url'] ?? null))) {
            return response()->json([
                'message' => $falta,
                'errors'  => ['declaracion_foto_url' => [$falta]],
            ], 422);
        }

        $esFv2     = $request->boolean('es_fv2', false);
        $fv2SinIva = $esFv2 && $request->boolean('fv2_sin_iva') && $usuario->puede_fv2_sin_iva;

        $fotosFactura = array_values(array_filter($data['factura_fotos'] ?? []));
        if (! $fotosFactura && ! empty($data['factura_foto_url'])) {
            $fotosFactura = [$data['factura_foto_url']];
        }

        // El descuento por efectivo o transferencia no se da si el anticipo
        // se paga con tarjeta, Addi u otro: la misma regla que al crear la
        // orden (OrdenController::store), que nunca lo otorga en ese caso.
        $metodosAnticipo = ! empty($data['anticipo_pagos'])
            ? array_column($data['anticipo_pagos'], 'metodo')
            : (($data['anticipo_monto'] ?? 0) > 0 ? [$data['anticipo_metodo'] ?? 'efectivo'] : []);
        $quitaCondicionado = (float) ($cotizacion->descuento_condicionado ?? 0) > 0
            && collect($metodosAnticipo)->contains(fn ($m) => Orden::metodoPierdeDescuento($m));

        $orden = DB::transaction(function () use ($cotizacion, $data, $usuario, $esFv2, $fv2SinIva, $fotosFactura, $quitaCondicionado) {
            Orden::bloquearSiSigue($cotizacion->id, fn ($o) => $o->cotizacion_estado !== 'convertida',
                'Esta cotización ya se convirtió en orden.');

            // 1. Cliente formal
            $clienteId = $data['cliente_id'] ?? $cotizacion->cliente_id;
            if (! $clienteId && ! empty($data['cliente_nuevo'])) {
                $clienteId = Cliente::create([
                    'nombre'   => $data['cliente_nuevo']['nombre'],
                    'telefono' => $data['cliente_nuevo']['telefono'],
                    'cedula'   => $data['cliente_nuevo']['cedula'] ?? null,
                    'email'    => $data['cliente_nuevo']['email']  ?? null,
                ])->id;
            }

            // 1b. Promociones: la cotización pudo hacerse cuando quedaba cupo
            //     (la pieza puntual) y ya no. Se vuelve a mirar, con bloqueo.
            $lineas = $cotizacion->items->map(fn ($i) => [
                'promocion_id'     => $i->promocion_id,
                'producto_id'      => $i->producto_id,
                'combo_config_id'  => $i->combo_config_id,
                'variante_id'      => $i->variante_id,
                'es_personalizado' => $i->es_personalizado,
                'tienda_origen_id' => $i->tienda_origen_id,
                'cantidad'         => $i->cantidad,
            ])->all();
            OrdenController::validarPromocionesDeLaVenta(
                OrdenController::promocionesDeLaVenta($lineas, (int) $cotizacion->tienda_id),
                $lineas, (int) $cotizacion->tienda_id, true, $cotizacion->id
            );

            // 2. Stock: es la primera vez que esta cotización toca inventario.
            //    Se verifica y reserva con bloqueo, igual que una orden nueva.
            foreach ($cotizacion->items as $item) {
                if ($item->es_personalizado || ! $item->producto_id) continue;

                $origenTiendaId = $item->tienda_origen_id ?? $cotizacion->tienda_id;

                $inv = $item->variante_id
                    ? InventarioVariante::where('variante_id', $item->variante_id)
                        ->where('tienda_id', $origenTiendaId)->lockForUpdate()->first()
                    : Inventario::where('producto_id', $item->producto_id)
                        ->where('tienda_id', $origenTiendaId)->lockForUpdate()->first();

                $stockLibre = $inv ? $inv->cantidad_disponible - $inv->cantidad_reservada : 0;

                if ($stockLibre < $item->cantidad) {
                    $nombre = $item->producto->nombre ?? $item->nombre_custom ?? 'ítem';
                    abort(422, "Ya no hay stock suficiente de \"{$nombre}\". Libre: {$stockLibre}, necesario: {$item->cantidad}.");
                }

                // La medida va aparte de la tela (ver StockMedida). La
                // cotización misma no se cuenta como competencia.
                if ($item->combo_config_id) {
                    $libreMedida = StockMedida::libre((int) $item->combo_config_id, (int) $origenTiendaId, (int) $cotizacion->id, true);
                    if ($libreMedida !== null && $libreMedida < $item->cantidad) {
                        $nombre  = $item->producto->nombre ?? 'ítem';
                        $detalle = $item->variante_detalle ? " ({$item->variante_detalle})" : '';
                        abort(422, "Ya no hay stock de \"{$nombre}{$detalle}\" en esa medida: quedan {$libreMedida} libres y la cotización lleva {$item->cantidad}.");
                    }
                }

                if ($item->variante_id) {
                    InventarioVariante::where('variante_id', $item->variante_id)
                        ->where('tienda_id', $origenTiendaId)
                        ->increment('cantidad_reservada', $item->cantidad);
                    if ($item->combo_config_id) {
                        InventarioVarianteCombinacion::where('variante_id', $item->variante_id)
                            ->where('config_id', $item->combo_config_id)
                            ->where('tienda_id', $origenTiendaId)
                            ->increment('cantidad_reservada', $item->cantidad);
                    }
                }

                Inventario::where('producto_id', $item->producto_id)
                    ->where('tienda_id', $origenTiendaId)
                    ->increment('cantidad_reservada', $item->cantidad);

                InventarioMovimiento::create([
                    'producto_id' => $item->producto_id,
                    'tienda_id'   => $origenTiendaId,
                    'tipo'        => 'reserva',
                    'cantidad'    => $item->cantidad,
                    'motivo'      => "Cotización {$cotizacion->cotizacion_ref} convertida en orden",
                    'usuario_id'  => $usuario->id,
                ]);
            }

            // La fecha que se acaba de acordar con el cliente es la fecha de
            // entrega: ni los ítems ni el taller arrancan en blanco.
            $fechaPrometida = $data['fecha_sugerida_vendedor'] ?? null;

            if ($fechaPrometida) {
                $cotizacion->items()->update(['fecha_entrega_prom' => $fechaPrometida]);
            }

            // 3. Producción para los ítems personalizados. El mueble único no:
            //    ya está hecho, y aceptar la cotización no lo cambia.
            foreach ($cotizacion->items->where('es_personalizado', true)->where('producto_unico', false) as $item) {
                if (! $item->produccion) {
                    Produccion::create([
                        'orden_item_id'    => $item->id,
                        'fecha_inicio'     => \App\Services\RangoFechas::hoyTexto(),
                        'fecha_compromiso' => $fechaPrometida,
                        'estado'           => 'pendiente',
                    ]);
                }
            }

            $tieneItemsSinPrecio = $cotizacion->items->contains(
                fn($i) => $i->es_personalizado && (float) $i->precio_unitario === 0.0
                          && ! $i->es_regalo
            );

            // 4. La cotización se transforma en orden: misma fila, sin duplicar ítems.
            $cotizacion->update([
                'cliente_id'         => $clienteId,
                'estado'             => $tieneItemsSinPrecio ? 'pendiente_cotizacion' : 'pendiente_anticipo',
                'cotizacion_estado'  => 'convertida',
                'firma_url'          => $data['firma_url'],
                'fecha_sugerida_vendedor' => $data['fecha_sugerida_vendedor'] ?? null,
                'anexo_foto_url'     => $data['anexo_foto_url']     ?? null,
                ...(! empty($data['declaracion_foto_url']) ? ['declaracion_foto_url' => $data['declaracion_foto_url']] : []),
                'departamento_envio' => $data['departamento_envio'] ?? null,
                'ciudad_envio'       => $data['ciudad_envio']       ?? null,
                'direccion_envio'    => $data['direccion_envio']    ?? null,
                'notas'              => $data['notas'] ?? $cotizacion->notas,
                'anticipo_pct'       => $data['anticipo_pct'] ?? 50,
                ...($fotosFactura ? ['factura_foto_url' => $fotosFactura[0], 'factura_fotos' => $fotosFactura] : []),
                ...($quitaCondicionado ? [
                    'valor_total'                => (float) $cotizacion->valor_total + (float) $cotizacion->descuento_condicionado,
                    'descuento_condicionado'     => 0,
                    'descuento_condicionado_pct' => null,
                ] : []),
                // Si se marcó descuento especial, la orden nace con serie FV2 y el número
                // se asigna abajo junto con el resto de la numeración.
                'serie'              => $esFv2 ? Orden::SERIE_FV2 : null,
                'motivo_serie'       => $esFv2 ? ($data['motivo_serie'] ?? null) : null,
                ...($fv2SinIva ? ['sin_descontar_iva' => true] : []),
            ]);

            // Ya es una venta: aparta la tela de lo que va al taller, igual
            // que el stock de arriba. Va después de cambiarle el estado,
            // porque una 'cotizacion' no aparta nada.
            ConsumoTelas::sincronizarOrden($cotizacion);
            \App\Services\Materiales\ConsumoMateriales::sincronizarOrden($cotizacion);

            // 5. Anticipo
            if (($data['anticipo_monto'] ?? 0) > 0) {
                if (! empty($data['anticipo_pagos'])) {
                    foreach ($data['anticipo_pagos'] as $p) {
                        if (($p['monto'] ?? 0) > 0) {
                            $cotizacion->pagos()->create([
                                'vendedor_id' => $usuario->id,
                                'tipo'        => 'anticipo',
                                'monto'       => $p['monto'],
                                'metodo'      => $p['metodo'],
                                'referencia'  => $p['referencia'] ?? null,
                            ]);
                        }
                    }
                } else {
                    $cotizacion->pagos()->create([
                        'vendedor_id' => $usuario->id,
                        'tipo'        => 'anticipo',
                        'monto'       => $data['anticipo_monto'],
                        'metodo'      => $data['anticipo_metodo'] ?? 'efectivo',
                        'referencia'  => $data['anticipo_referencia'] ?? null,
                    ]);
                }
            }

            return $cotizacion;
        });

        // Número de orden real y comisión: solo ahora que es una venta. Si
        // quedó esperando el precio de algún ítem todavía puede no cerrarse, y
        // el número se asigna cuando el cliente acepte (confirmarCotizacion).
        if ($orden->fresh()->estado !== 'pendiente_cotizacion') {
            // La venta es de hoy, no del día en que se cotizó.
            $orden->nacerComoVentaHoy();
            OrdenController::asignarNumeroOrden($orden);
            ComisionController::crearParaOrden($orden->fresh());
        }

        $ordenFresh = $orden->fresh()->load([
            'cliente:id,nombre,cedula,telefono',
            'vendedor:id,nombre',
            'tienda:id,nombre',
            'items.producto:id,nombre,categoria,foto_url',
            'items.produccion',
            'pagos',
        ]);

        foreach (Usuario::where('rol', 'supervisor')->where('activo', true)->where('id', '!=', $usuario->id)->get() as $sup) {
            NotificacionService::crear(
                'venta_nueva',
                'Cotización convertida en venta',
                "Orden {$ordenFresh->referencia} — " . ($ordenFresh->cliente->nombre ?? 'Cliente')
                    . ' · $' . number_format($ordenFresh->valor_total, 0, ',', '.') . ' COP',
                ['orden_id' => $orden->id, 'tienda_id' => (int) $orden->tienda_id],
                $sup->id,
            );
        }

        return response()->json($ordenFresh);
    }

    /**
     * GET /api/cotizaciones/{id}/pdf
     * Documento propio: sin saldo, sin firma del cliente y con la validez visible.
     */
    public function pdf(Request $request, int $id)
    {
        $cotizacion = Orden::cotizaciones()
            ->with([
                'cliente',
                'tienda:id,nombre',
                'vendedor:id,nombre,firma_url',
                'items.producto:id,nombre,categoria',
                ...(\App\Support\Esquema::columna('orden_items', 'promocion_id') ? ['items.promocion:id,nombre'] : []),
            ])
            ->findOrFail($id);

        if (! $this->puedeVer($request->user(), $cotizacion)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $firmaVendedor = $this->urlToBase64($cotizacion->vendedor?->firma_url);
        $logoBase64    = \App\Support\EmpresaActual::logoParaPdf();

        $pdf = \App\Support\TextoPdf::vista('pdf.cotizacion', compact('cotizacion', 'firmaVendedor', 'logoBase64'));
        $pdf->setPaper('letter');

        $nombre = strtolower($cotizacion->cotizacion_ref ?? ('cotizacion-' . $cotizacion->id));

        return $pdf->download($nombre . '.pdf');
    }

    /**
     * POST /api/cotizaciones/{id}/enviar
     *
     * Manda la cotización al cliente por correo. El correo es opcional en todo
     * el módulo —mucha gente solo deja el teléfono—, así que se puede escribir
     * uno en el momento; si tampoco hay, queda WhatsApp, que no pasa por aquí.
     */
    public function enviar(Request $request, int $id)
    {
        ini_set('memory_limit', '512M');
        set_time_limit(120);

        $cotizacion = Orden::cotizaciones()
            ->with('cliente:id,nombre,email')
            ->findOrFail($id);

        if (! $this->puedeVer($request->user(), $cotizacion)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $data = $request->validate([
            'email' => 'nullable|email|max:150',
        ]);

        $email = $data['email']
            ?? $cotizacion->cliente?->email
            ?? $cotizacion->contacto_email;

        if (! $email) {
            return response()->json([
                'message' => 'No hay correo al que enviarla. Escribe uno, o mándala por WhatsApp.',
                'errors'  => ['email' => ['Hace falta un correo.']],
            ], 422);
        }

        try {
            Mail::to($email)->send(new CotizacionEnviadaMail($cotizacion->id));
        } catch (\Throwable $e) {
            try {
                \Log::error('CotizacionController::enviar: fallo', [
                    'cotizacion_id' => $cotizacion->id,
                    'error'         => $e->getMessage(),
                ]);
            } catch (\Throwable) {}
            return response()->json(['message' => 'No se pudo enviar el correo: ' . $e->getMessage()], 502);
        }

        // Si el cliente no tenía correo guardado y el vendedor escribió uno, se
        // guarda: la próxima vez ya no hay que volver a pedirlo.
        if (! $cotizacion->contacto_email && ! $cotizacion->cliente?->email) {
            $cotizacion->update(['contacto_email' => $email]);
        }

        return response()->json(['message' => "Cotización enviada a {$email}."]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * COT-N con contador propio por grupo de tienda, separado del consecutivo
     * de órdenes para no gastar números reales en gente que solo pregunta.
     */
    private function asignarNumeroCotizacion(Orden $cotizacion): void
    {
        $grupo  = OrdenController::grupoDeTienda($cotizacion->tienda_id);
        $seqKey = $grupo ? 'cot_' . $grupo : null;

        if ($seqKey) {
            $actual = DB::table('orden_secuencias')
                ->where('grupo', $seqKey)
                ->lockForUpdate()
                ->value('ultimo_numero');

            // La secuencia se crea en la migración, pero si la tienda es nueva
            // y su grupo no existe todavía, se inicializa aquí.
            if ($actual === null) {
                DB::table('orden_secuencias')->insert(['grupo' => $seqKey, 'ultimo_numero' => 0]);
                $actual = 0;
            }

            $siguiente = $actual + 1;

            DB::table('orden_secuencias')
                ->where('grupo', $seqKey)
                ->update(['ultimo_numero' => $siguiente]);
        } else {
            // Tienda sin grupo: consecutivo global de cotizaciones.
            $siguiente = (int) (Orden::cotizaciones()->lockForUpdate()->max('cotizacion_numero') ?? 0) + 1;
        }

        $cotizacion->update([
            'cotizacion_numero' => $siguiente,
            'grupo_secuencia'   => $grupo,
        ]);
    }

    /**
     * Ítems cuyo precio de catálogo ya no coincide con el cotizado.
     * No bloquea: el precio prometido al cliente se respeta, solo se avisa.
     */
    private function preciosCambiados(Orden $cotizacion): array
    {
        $cambios = [];

        foreach ($cotizacion->items as $item) {
            if ($item->es_personalizado || ! $item->producto_id || $item->es_regalo) continue;
            // Con promoción el precio cotizado es el de la promoción: compararlo
            // con el de lista diría siempre "cambió".
            if ($item->promocion_id) continue;
            // Con varias opciones a la vez (1.40 + con baúl) no queda guardada
            // una sola opción: no hay con qué comparar.
            if (! $item->combo_config_id && ! $item->variante_id && $item->variante_detalle) continue;

            // La versión escogida (la cama de 1.40) tiene su precio completo;
            // antes se comparaba con el precio general y toda cama con medida
            // salía "con el precio cambiado".
            $precioConfig = $item->combo_config_id ? (float) ($item->comboConfig?->precio_adicional ?? 0) : 0;
            $precioActual = $item->variante_id && $item->variante?->precio_variante
                ? (float) $item->variante->precio_variante
                : ($precioConfig > 0 ? $precioConfig : (float) ($item->producto->precio_base ?? 0));

            if ($precioActual <= 0) continue;

            // En juego el precio guardado es por pieza: se compara con lo
            // mismo, no con el del juego entero (que saldría siempre "cambiado").
            if ((int) $item->piezas_juego > 1) {
                $precioActual = $item->es_pieza_suelta && $item->producto?->precio_pieza !== null
                    ? (float) $item->producto->precio_pieza
                    : floor($precioActual / (int) $item->piezas_juego * 100) / 100;
            }

            // Lo cotizado de lista: el precio guardado más el descuento que se
            // le dio a ese producto (el descuento no es un cambio de precio).
            $precioCotizado = (float) $item->precio_unitario + (float) ($item->descuento_unitario ?? 0);

            if (abs($precioActual - $precioCotizado) >= 0.01) {
                $cambios[] = [
                    'item_id'        => $item->id,
                    'nombre'         => $item->producto->nombre ?? $item->nombre_custom,
                    'precio_cotizado' => $precioCotizado,
                    'precio_actual'  => $precioActual,
                    'diferencia'     => round($precioActual - $precioCotizado, 2),
                ];
            }
        }

        return $cambios;
    }

    /**
     * Ítems de catálogo que hoy no tienen stock libre suficiente.
     */
    private function faltantesStock(Orden $cotizacion): array
    {
        $faltantes = [];

        foreach ($cotizacion->items as $item) {
            if ($item->es_personalizado || ! $item->producto_id) continue;

            $origenTiendaId = $item->tienda_origen_id ?? $cotizacion->tienda_id;

            $inv = $item->variante_id
                ? InventarioVariante::where('variante_id', $item->variante_id)
                    ->where('tienda_id', $origenTiendaId)->first()
                : Inventario::where('producto_id', $item->producto_id)
                    ->where('tienda_id', $origenTiendaId)->first();

            $libre = $inv ? $inv->cantidad_disponible - $inv->cantidad_reservada : 0;

            if ($libre < $item->cantidad) {
                $faltantes[] = [
                    'item_id'   => $item->id,
                    'nombre'    => $item->producto->nombre ?? $item->nombre_custom,
                    'necesario' => (int) $item->cantidad,
                    'libre'     => (int) $libre,
                ];
            }
        }

        return $faltantes;
    }

    /** Los días que vale una cotización si el vendedor no escoge otros. */
    private static function diasVigencia(): int
    {
        return (int) (\App\Support\PlantillasDocumento::vigente(\App\Support\EsquemasPlantillas::COTIZACION)['contenido']['dias_vigencia']
            ?? self::DIAS_VIGENCIA);
    }

    private function veTodas($usuario): bool
    {
        return $usuario->rol === 'supervisor'
            || (bool) ($usuario->facturacion ?? false);
    }

    private function puedeVer($usuario, Orden $cotizacion): bool
    {
        return $this->veTodas($usuario) || $cotizacion->vendedor_id === $usuario->id;
    }
}
