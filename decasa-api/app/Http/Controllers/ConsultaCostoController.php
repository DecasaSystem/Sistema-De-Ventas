<?php

namespace App\Http\Controllers;

use App\Events\ConsultaMensajeEnviado;
use App\Models\ConsultaCosto;
use App\Models\ConsultaCostoDesglose;
use App\Models\ConsultaCostoItem;
use App\Models\ConsultaCostoMensaje;
use App\Models\OrdenItem;
use App\Models\Usuario;
use App\Services\NotificacionService;
use App\Services\RebajaDeConsulta;
use App\Support\AjustesSistema;
use App\Support\CostosVisibles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ConsultaCostoController extends Controller
{
    /**
     * GET /api/consultas-costo/receptores
     * Lista de supervisores y ebanistas activos que pueden recibir consultas.
     */
    public function receptores(Request $request)
    {
        // Atender consultas de costo es un permiso (`acceso_costos`), no un
        // cargo: antes se preguntaba por el rol y eso ataba la funcion al
        // nombre que tuviera la persona.
        $usuarios = Usuario::where('acceso_costos', true)
            ->where('activo', true)
            ->with('rolAsignado:id,nombre')
            ->orderBy('rol')
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'rol', 'rol_id']);

        // Se manda cómo se llama el puesto en esta empresa, no la clave con la
        // que el código lo reconoce: en la lista tiene que decir "Ebanista" o
        // lo que la empresa haya puesto, no un nombre interno.
        return response()->json($usuarios->map(fn ($u) => [
            'id'         => $u->id,
            'nombre'     => $u->nombre,
            'rol'        => $u->rol,
            'rol_nombre' => $u->rolAsignado?->nombre,
        ]));
    }

    /**
     * GET /api/consultas-costo
     * Vendedor: sus consultas. Supervisor/ebanista: las asignadas a él.
     */
    public function index(Request $request)
    {
        $usuario = $request->user();

        $query = ConsultaCosto::with([
            'orden.cliente:id,nombre,telefono',
            'orden.tienda:id,nombre',
            'asignadoA:id,nombre,rol',
            'solicitadoPor:id,nombre',
            'items.ordenItem',
            'items.desglose',
        ]);

        if (! $this->soloLasQueLeTocan($query, $usuario, $request->boolean('monitoreo'))) {
            return response()->json([]);
        }

        $consultas = $query->orderByRaw("FIELD(estado, 'pendiente', 'respondida')")
            ->orderByDesc('created_at')
            ->get();
        $consultas->each(fn ($c) => CostosVisibles::enConsulta($c, $usuario));

        return response()->json($consultas);
    }

    /**
     * GET /api/consultas-costo/conteo
     *
     * Cuántas le esperan respuesta, para el número del menú. Antes ese número
     * salía de descargar TODAS las consultas —con sus ítems y desgloses, sin
     * límite, y crecen para siempre— cada vez que alguien abría la app.
     * Mismo alcance que la lista (sin `monitoreo`, que es la vista completa
     * del supervisor y no la suya).
     */
    public function conteo(Request $request)
    {
        $query = ConsultaCosto::query();

        if (! $this->soloLasQueLeTocan($query, $request->user(), false)) {
            return response()->json(['pendientes' => 0]);
        }

        return response()->json(['pendientes' => $query->where('estado', 'pendiente')->count()]);
    }

    /**
     * Deja en la consulta solo lo que esta persona puede ver. Devuelve false si
     * no puede ver ninguna (y entonces no hay nada que buscar).
     */
    private function soloLasQueLeTocan($query, $usuario, bool $monitoreo): bool
    {
        if ($usuario->rol === 'vendedor') {
            $query->where('solicitado_por_id', $usuario->id);
        } elseif ($usuario->rol === 'supervisor') {
            // Con ?monitoreo=1 el supervisor ve TODAS las consultas del sistema
            if (! $monitoreo) {
                $query->where(function ($q) use ($usuario) {
                    $q->where('asignado_a_id', $usuario->id)
                      ->orWhere('solicitado_por_id', $usuario->id);
                });
            }
        } elseif ($usuario->acceso_costos) {
            $query->where('asignado_a_id', $usuario->id);
        } else {
            return false;
        }

        return true;
    }

    /**
     * POST /api/consultas-costo
     * Crea una consulta de costo para los ítems personalizados de una orden.
     */
    public function store(Request $request)
    {
        $usuario = $request->user();

        $data = $request->validate([
            'orden_id'          => 'required|integer|exists:ordenes,id',
            'asignado_a_id'     => 'required|integer|exists:usuarios,id',
            'notas_adicionales' => 'nullable|string|max:1000',
        ]);

        // Verificar que el receptor es supervisor o ebanista activo
        $receptor = Usuario::findOrFail($data['asignado_a_id']);
        if (! $receptor->acceso_costos) {
            return response()->json(['message' => 'El receptor no tiene acceso a costos.'], 422);
        }
        if (! $receptor->activo) {
            return response()->json(['message' => 'El receptor seleccionado no está activo.'], 422);
        }

        // Verificar que la orden tiene ítems personalizados. El cambio de tela
        // a un mueble de stock también se consulta: lo que cuesta depende de
        // la tela nueva y eso lo sabe el taller.
        $itemsPersonalizados = OrdenItem::where('orden_id', $data['orden_id'])
            ->where(fn ($q) => $q->where('es_personalizado', true)->orWhere('retapizar', true))
            ->get();

        if ($itemsPersonalizados->isEmpty()) {
            return response()->json(['message' => 'La orden no tiene ítems personalizados.'], 422);
        }

        // Verificar que no haya ya una consulta pendiente para esta orden
        $existente = ConsultaCosto::where('orden_id', $data['orden_id'])
            ->where('estado', 'pendiente')
            ->first();

        if ($existente) {
            return response()->json(['message' => 'Ya hay una consulta pendiente para esta orden.'], 422);
        }

        $consulta = DB::transaction(function () use ($data, $usuario, $itemsPersonalizados) {
            $consulta = ConsultaCosto::create([
                'orden_id'          => $data['orden_id'],
                'asignado_a_id'     => $data['asignado_a_id'],
                'solicitado_por_id' => $usuario->id,
                'estado'            => 'pendiente',
                'notas_adicionales' => $data['notas_adicionales'] ?? null,
            ]);

            foreach ($itemsPersonalizados as $item) {
                ConsultaCostoItem::create([
                    'consulta_id'  => $consulta->id,
                    'orden_item_id' => $item->id,
                    'estado'        => 'pendiente',
                ]);
            }

            return $consulta;
        });

        // Notificar al receptor
        $consulta->load('orden.cliente:id,nombre');
        $clienteNombre = $consulta->orden->cliente->nombre ?? 'Cliente';

        NotificacionService::crear(
            'consulta_costo_nueva',
            'Nueva consulta de costo',
            "Orden " . ($consulta->orden->referencia ?? '#' . $data['orden_id']) . " — {$clienteNombre}: {$itemsPersonalizados->count()} ítem(s) por cotizar",
            ['consulta_id' => $consulta->id, 'orden_id' => $data['orden_id']],
            $data['asignado_a_id'],
        );

        return response()->json(['message' => 'Consulta enviada.', 'consulta_id' => $consulta->id], 201);
    }

    /**
     * GET /api/consultas-costo/{id}
     * Detalle completo con info de la orden.
     */
    public function show(Request $request, int $id)
    {
        $usuario  = $request->user();
        $consulta = ConsultaCosto::with([
            'orden.cliente:id,nombre,telefono',
            'orden.vendedor:id,nombre',
            'orden.tienda:id,nombre',
            'asignadoA:id,nombre,rol',
            'solicitadoPor:id,nombre',
            'items.ordenItem.producto:id,nombre,categoria,foto_url,precio_base',
            'items.desglose',
        ])->findOrFail($id);

        // Supervisores pueden ver cualquier consulta (monitoreo)
        // Para otros roles, solo si son participantes
        if ($usuario->rol !== 'supervisor' &&
            $consulta->asignado_a_id !== $usuario->id &&
            $consulta->solicitado_por_id !== $usuario->id) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        // Quien preguntó recibe el precio; el desglose y la ganancia, solo quien ve costos.
        return response()->json(CostosVisibles::enConsulta($consulta, $usuario));
    }

    /**
     * PUT /api/consultas-costo/{id}/items/{itemId}
     * Receptor guarda el desglose y margen de un ítem.
     */
    public function guardarItem(Request $request, int $id, int $itemId)
    {
        $usuario      = $request->user();
        $consulta     = ConsultaCosto::findOrFail($id);
        $consultaItem = ConsultaCostoItem::where('consulta_id', $id)->findOrFail($itemId);

        if ($consulta->asignado_a_id !== $usuario->id) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        if ($consulta->estado === 'respondida') {
            return response()->json(['message' => 'Esta consulta ya fue respondida.'], 422);
        }

        $data = $request->validate([
            'precio_manual'       => 'nullable|numeric|min:0',
            'margen_ganancia_pct' => 'nullable|integer|min:0|max:500',
            'desglose'            => 'nullable|array',
            'desglose.*.tipo'     => 'required_with:desglose|in:material,carpintero,tapicero,laquero',
            'desglose.*.nombre'   => 'required_with:desglose|string|max:200',
            'desglose.*.cantidad' => 'required_with:desglose|numeric|min:0.001',
            'desglose.*.precio_unitario' => 'required_with:desglose|numeric|min:0',
            // Una fila de material puede venir del catálogo de Materiales (mejora 9)
            'desglose.*.material_id' => 'nullable|integer|exists:materiales,id',
        ]);

        $esModoManual = isset($data['precio_manual']) && $data['precio_manual'] !== null;

        if (! $esModoManual && empty($data['desglose'])) {
            return response()->json(['message' => 'Ingresa un precio manual o completa el desglose de costos.'], 422);
        }

        DB::transaction(function () use ($data, $consultaItem, $esModoManual) {
            $consultaItem->desglose()->delete();

            if ($esModoManual) {
                $precioFinal = round($data['precio_manual'], 2);
                $consultaItem->update([
                    'precio_base'         => $precioFinal,
                    'margen_ganancia_pct' => 0,
                    'precio_final'        => $precioFinal,
                    'estado'              => 'calculado',
                ]);
            } else {
                $precioBase = 0;
                $conMaterial = \App\Support\Esquema::columna('consulta_costo_desglose', 'material_id');
                foreach ($data['desglose'] as $fila) {
                    $subtotal = round($fila['cantidad'] * $fila['precio_unitario'], 2);
                    $precioBase += $subtotal;
                    ConsultaCostoDesglose::create([
                        'consulta_item_id' => $consultaItem->id,
                        'tipo'             => $fila['tipo'],
                        'nombre'           => $fila['nombre'],
                        'cantidad'         => $fila['cantidad'],
                        'precio_unitario'  => $fila['precio_unitario'],
                        'subtotal'         => $subtotal,
                    ] + ($conMaterial && $fila['tipo'] === 'material' ? ['material_id' => $fila['material_id'] ?? null] : []));
                }

                $margen      = $data['margen_ganancia_pct'] ?? 0;
                $precioFinal = round($precioBase * (1 + $margen / 100), 2);

                $consultaItem->update([
                    'precio_base'         => $precioBase,
                    'margen_ganancia_pct' => $margen,
                    'precio_final'        => $precioFinal,
                    'estado'              => 'calculado',
                ]);
            }
        });

        $consultaItem->load('desglose');

        return response()->json($consultaItem);
    }

    /**
     * POST /api/consultas-costo/{id}/enviar
     * Receptor envía todos los precios al vendedor.
     * Actualiza precio_unitario de cada orden_item con el precio calculado.
     */
    public function enviar(Request $request, int $id)
    {
        $usuario  = $request->user();
        $consulta = ConsultaCosto::with(['items.ordenItem.producto:id,nombre', 'orden.cliente:id,nombre', 'orden'])->findOrFail($id);

        if ($consulta->asignado_a_id !== $usuario->id) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        if ($consulta->estado === 'respondida') {
            return response()->json(['message' => 'Esta consulta ya fue respondida.'], 422);
        }

        // Verificar que todos los ítems estén calculados
        $pendientes = $consulta->items->where('estado', 'pendiente')->count();
        if ($pendientes > 0) {
            return response()->json([
                'message' => "Faltan {$pendientes} ítem(s) por calcular antes de enviar.",
            ], 422);
        }

        DB::transaction(function () use ($consulta) {
            foreach ($consulta->items as $item) {
                // El ordenItem puede ser null si el ítem fue borrado de la orden
                // después de crear la consulta. En ese caso lo saltamos.
                if (! $item->ordenItem) {
                    \Log::warning('enviar: ordenItem no encontrado, saltando', [
                        'consulta_item_id' => $item->id,
                        'orden_item_id'    => $item->orden_item_id,
                    ]);
                    continue;
                }
                $item->ordenItem->update(['precio_unitario' => $item->precio_final]);

                // Con desglose, lo que calculó el ebanista ES el costo de fabricación de esa
                // venta: queda congelado en el ítem para Finanzas y el margen de lo vendido
                // (mejora 2). Sin ficha (no salió de una receta). Con "Precio manual" no: es
                // precio de venta, no costo.
                $this->congelarCostoDeLaConsulta($item);

                // Bucle de aprendizaje: el precio_base del ebanista es el COSTO real de
                // fabricación, comparable con el precio_ia del estimado. Se enlaza con el
                // estimado de la IA para que futuros muebles parecidos aprendan de esta
                // corrección (docs/PROYECTO.md §6.11, Fase 5). Best-effort: no debe romper el envío.
                //
                // Solo con desglose. En "Precio manual" el ebanista escribe un precio de
                // VENTA (la pantalla lo llena con el precio de catálogo) y se guarda con
                // margen 0: tomarlo como costo le enseñaba a la IA que se quedaba corta a
                // la mitad y la empujaba a inflar las cantidades.
                try {
                    $costoHumano = (int) round((float) $item->precio_base);
                    if ($costoHumano > 0 && $item->desglose()->exists()) {
                        app(\App\Services\Costos\FewShotProvider::class)->registrarCorreccion(
                            // Lo mismo que el cotizador recibe como `nombre`: el nombre
                            // escrito o, en un producto del catálogo, el del producto.
                            $item->ordenItem->nombre_custom ?: $item->ordenItem->producto?->nombre,
                            $item->ordenItem->categoria_custom,
                            $costoHumano,
                            $item->ordenItem->id,
                            $consulta->asignado_a_id,
                        );
                    }
                } catch (\Throwable $e) {
                    \Log::warning('enviar: registrarCorreccion falló', ['err' => $e->getMessage()]);
                }
            }

            // El total sale de la misma cuenta del resto del sistema: descuentos y
            // descuento condicionado se respetan y lo devuelto no suma. Antes se
            // sumaba cantidad × precio a secas y una orden con descuento subía de total.
            $consulta->orden->recalcularTotal();
            ComisionController::sincronizarValorOrden($consulta->orden->fresh());

            $consulta->update([
                'estado'        => 'respondida',
                'respondido_at' => now(),
            ]);
        });

        // Avisarle a quien preguntó. El texto cambia según qué preguntó: en una
        // cotización el precio ya quedó puesto y lo único que falta es
        // mandársela al cliente; en una orden hay que revisarla.
        $orden      = $consulta->orden->fresh();
        $esCotiz    = $orden->estado === 'cotizacion';
        $paraQuien  = $orden->cliente?->nombre ?: $orden->contacto_nombre;
        $deQuien    = $paraQuien ? " de {$paraQuien}" : '';
        $totalItems = $consulta->items->count();
        $total      = '$' . number_format((float) $orden->valor_total, 0, ',', '.');
        $ref        = $orden->referencia ?? '#' . $consulta->orden_id;
        $quien      = $usuario->nombre;

        NotificacionService::crear(
            tipo:      'consulta_costo_respondida',
            titulo:    $esCotiz ? 'Ya tienes el precio de tu cotización' : 'Precio de consulta de costo listo',
            mensaje:   $esCotiz
                ? "{$quien} le puso precio a {$totalItems} ítem(s) de la cotización {$ref}{$deQuien}. "
                    . "Queda en {$total} y ya sale así en el PDF: puedes enviársela al cliente."
                : "{$quien} calculó el precio de {$totalItems} ítem(s) en la orden {$ref}{$deQuien}. Total: {$total}.",
            datos:     [
                'consulta_id' => $consulta->id,
                'orden_id'    => $consulta->orden_id,
                'es_cotizacion' => $esCotiz,
            ],
            usuarioId: $consulta->solicitado_por_id,
        );

        return response()->json(['message' => 'Precios enviados al vendedor.']);
    }

    private function congelarCostoDeLaConsulta(ConsultaCostoItem $item): void
    {
        try {
            if (! \App\Services\Costos\CostoDeItem::hayCongelado()) return;
            $filas = $item->desglose()->get(['tipo', 'subtotal']);
            if ($filas->isEmpty()) return;

            $item->ordenItem->forceFill([
                'costo_unitario'            => round((float) $item->precio_base, 2),
                'costo_materiales_unitario' => round((float) $filas->where('tipo', 'material')->sum('subtotal'), 2),
                'costo_ficha_id'            => null,
                'costo_congelado_at'        => now(),
            ])->saveQuietly();
        } catch (\Throwable $e) {
            \Log::warning('enviar: no se congeló el costo', ['err' => $e->getMessage()]);
        }
    }

    /**
     * POST /api/consultas-costo/{id}/items/{itemId}/receta — el desglose que armó el ebanista
     * pasa a ser una receta de Costos (mejora 9, usuario 2026-12-04), así lo que se calculó a
     * mano para un mueble no se pierde y el próximo parecido ya tiene receta.
     *
     * Las filas de material se enlazan al catálogo (por el material escogido o por el nombre)
     * y toman su precio de hoy, como cualquier receta; carpintero/tapicero/laquero quedan
     * como mano de obra con el costo escrito. Body: `vincular_producto` (bool): si el ítem es
     * de un producto de Inventario y ese producto todavía no tiene receta general, la receta
     * queda como la suya; si no, queda suelta (un personalizado casi nunca es el producto tal cual).
     */
    public function crearReceta(Request $request, int $id, int $itemId, \App\Services\Costos\RecetasDeProductos $recetas)
    {
        $usuario = $request->user();
        $consulta = ConsultaCosto::findOrFail($id);
        $consultaItem = ConsultaCostoItem::with(['desglose', 'ordenItem.producto:id,nombre,categoria'])
            ->where('consulta_id', $id)->findOrFail($itemId);

        $puede = $usuario->rol === 'supervisor' || $usuario->rol === 'ebanista'
            || $usuario->tienePermiso('acceso_costos') || $consulta->asignado_a_id === $usuario->id;
        if (! $puede) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }
        if ($consultaItem->desglose->isEmpty()) {
            return response()->json(['message' => 'Este ítem se respondió con precio manual: no hay desglose para armar la receta.'], 422);
        }
        $hayEnlace = \App\Support\Esquema::columna('consulta_costo_items', 'ficha_tecnica_id');
        if ($hayEnlace && $consultaItem->ficha_tecnica_id && \App\Models\FichaTecnica::whereKey($consultaItem->ficha_tecnica_id)->exists()) {
            return response()->json(['message' => 'Ya se creó la receta de este ítem.', 'ficha_tecnica_id' => $consultaItem->ficha_tecnica_id], 422);
        }

        $oi = $consultaItem->ordenItem;
        $producto = $oi?->producto;
        $productoId = null;
        if ($request->boolean('vincular_producto') && $producto) {
            try {
                $recetas->validarLugar($producto->id, null);
                $productoId = $producto->id;
            } catch (\Illuminate\Validation\ValidationException) {
                $productoId = null;   // ya tiene receta: queda suelta
            }
        }

        $oficios = ['carpintero' => 'Carpintería', 'tapicero' => 'Tapicería', 'laquero' => 'Lacado'];
        $items = $consultaItem->desglose->map(function ($f) use ($oficios) {
            $esMo = $f->tipo !== 'material';
            return [
                'seccion'         => $esMo ? 'MANO DE OBRA' : 'MATERIALES',
                'descripcion'     => $esMo ? ($oficios[$f->tipo] ?? ucfirst($f->tipo)) . ': ' . $f->nombre : $f->nombre,
                'cantidad'        => (float) $f->cantidad,
                'unidad'          => $esMo ? 'trabajo' : null,
                'precio_unitario' => (float) $f->precio_unitario,
                'es_mano_obra'    => $esMo,
                'material_id'     => $esMo ? null : ($f->material_id ?? null),
            ];
        })->values()->all();

        $nombre = $oi?->nombre_custom ?: ($producto?->nombre ?: 'Consulta #' . $consulta->id);
        $sub = Request::create('/', 'POST', [
            'nombre'      => $nombre,
            'categoria'   => $oi?->categoria_custom ?: ($producto?->categoria ?: 'PERSONALIZADO'),
            'producto_id' => $productoId,
            'items'       => $items,
        ]);
        $sub->setUserResolver(fn () => $usuario);

        $respuesta = DB::transaction(function () use ($sub, $recetas, $consultaItem, $hayEnlace) {
            $r = app(FichaTecnicaController::class)->store($sub, $recetas);
            if ($hayEnlace) {
                $consultaItem->forceFill(['ficha_tecnica_id' => $r->getData(true)['id'] ?? null])->saveQuietly();
            }
            return $r;
        });

        return $respuesta;
    }

    /**
     * PATCH /api/consultas-costo/{id}/ajustar-precio
     * El vendedor que solicitó la cotización puede aplicar un descuento
     * o fijar precios manuales por ítem sobre los precios respondidos, hasta el
     * tope de Gestión → Ajustes; más abajo lo aprueba un supervisor (RebajaDeConsulta).
     * Actualiza precio_unitario en orden_items y recalcula valor_total.
     */
    public function ajustarPrecio(Request $request, int $id)
    {
        $usuario  = $request->user();
        $consulta = ConsultaCosto::with(['items.ordenItem', 'orden'])->findOrFail($id);

        if ($consulta->solicitado_por_id !== $usuario->id && $usuario->rol !== 'supervisor') {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        if ($consulta->estado !== 'respondida') {
            return response()->json(['message' => 'Solo se pueden ajustar precios de consultas respondidas.'], 422);
        }

        // 'cotizacion' incluido: una cotización es una propuesta, el precio se
        // puede mover las veces que haga falta mientras el cliente no compre.
        if (! in_array($consulta->orden->estado, ['cotizacion', 'pendiente_cotizacion', 'pendiente_anticipo'])) {
            return response()->json(['message' => 'La orden ya no permite ajuste de precios.'], 422);
        }

        $data = $request->validate([
            'descuento_pct' => 'nullable|numeric|min:0|max:99',
            'items'         => 'nullable|array',
            'items.*.consulta_item_id' => 'required_with:items|integer|exists:consulta_costo_items,id',
            'items.*.precio_ajustado'  => 'required_with:items|numeric|min:0',
        ]);

        if (! isset($data['descuento_pct']) && empty($data['items'])) {
            return response()->json(['message' => 'Envía descuento_pct o una lista de precios ajustados por ítem.'], 422);
        }

        $precios = RebajaDeConsulta::precios($consulta, $data);

        // Quien no aprueba cambios de plata baja solo hasta el tope de Gestión → Ajustes
        // y antes de que el cliente acepte. Confirmada, ya es una venta: su precio se
        // cambia como el de cualquier otra, con aprobación.
        if ($precios && ! $usuario->puede('cambios_plata.aprobar') && $consulta->orden->estado === 'pendiente_anticipo') {
            return response()->json(['message' => 'El cliente ya aceptó este precio. Para cambiarlo, pídelo desde Editar orden y lo aprueba un supervisor.'], 422);
        }
        if (RebajaDeConsulta::requiereAprobacion($usuario, $consulta, $precios)) {
            $tope = str_replace('.', ',', (string) AjustesSistema::topeRebajaConsulta());

            return response()->json([
                'message'             => $tope === '0'
                    ? 'Bajar el precio que respondió fábrica lo aprueba un supervisor: pídelo con el motivo y un soporte.'
                    : "Tú puedes bajar hasta el {$tope} % de lo que respondió fábrica. Más que eso lo aprueba un supervisor: pídelo con el motivo y un soporte.",
                'requiere_aprobacion' => true,
                'cambios'             => RebajaDeConsulta::filas($consulta, $precios),
                'pedido'              => ['cambios_orden' => RebajaDeConsulta::pedido($consulta, $precios)],
            ], 403);
        }

        $cambios = [];

        DB::transaction(function () use ($consulta, $precios, &$cambios) {
            foreach ($consulta->items as $ci) {
                if (! array_key_exists($ci->id, $precios)) continue;

                $cambios[] = [
                    'item'    => $ci->ordenItem->nombre_custom ?? "Ítem #{$ci->orden_item_id}",
                    'antes'   => $ci->ordenItem->precio_unitario,
                    'despues' => $precios[$ci->id],
                ];

                $ci->ordenItem->update(['precio_unitario' => $precios[$ci->id]]);
            }

            // Mismo total que en `enviar`: con descuentos y sin lo devuelto
            $consulta->orden->recalcularTotal();
            ComisionController::sincronizarValorOrden($consulta->orden->fresh());
        });

        // Registrar auditoría
        if (! empty($cambios)) {
            \App\Models\OrdenEdicion::create([
                'orden_id'   => $consulta->orden_id,
                'usuario_id' => $usuario->id,
                'cambios'    => array_map(fn($c) => [
                    'campo'   => 'precio_cotizacion',
                    'label'   => "Precio ajustado — {$c['item']}",
                    'antes'   => $c['antes'],
                    'despues' => $c['despues'],
                ], $cambios),
            ]);
        }

        // Devolver consulta con precios actualizados
        $consulta->load(['items.ordenItem', 'orden']);

        return response()->json([
            'message' => 'Precios ajustados correctamente.',
            'consulta' => CostosVisibles::enConsulta($consulta, $usuario),
            'orden_valor_total' => $consulta->orden->valor_total,
        ]);
    }

    /**
     * GET /api/consultas-costo/{id}/mensajes
     */
    public function mensajes(Request $request, int $id)
    {
        $usuario  = $request->user();
        $consulta = ConsultaCosto::findOrFail($id);

        if ($usuario->rol !== 'supervisor' &&
            $consulta->asignado_a_id !== $usuario->id &&
            $consulta->solicitado_por_id !== $usuario->id) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $mensajes = ConsultaCostoMensaje::with('usuario:id,nombre,rol')
            ->where('consulta_id', $id)
            ->orderBy('created_at')
            ->get();

        return response()->json($mensajes);
    }

    /**
     * POST /api/consultas-costo/{id}/mensajes
     */
    public function enviarMensaje(Request $request, int $id)
    {
        $usuario  = $request->user();
        $consulta = ConsultaCosto::findOrFail($id);

        if ($consulta->asignado_a_id !== $usuario->id && $consulta->solicitado_por_id !== $usuario->id) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $data = $request->validate([
            'mensaje' => 'required|string|max:1000',
        ]);

        $msg = ConsultaCostoMensaje::create([
            'consulta_id' => $id,
            'usuario_id'  => $usuario->id,
            'mensaje'     => $data['mensaje'],
        ]);

        $msg->load('usuario:id,nombre,rol');

        // Broadcast en tiempo real al canal de la consulta
        broadcast(new ConsultaMensajeEnviado($msg->toArray(), $id));

        // Notificar a la otra parte
        $destinatarioId = $consulta->asignado_a_id === $usuario->id
            ? $consulta->solicitado_por_id
            : $consulta->asignado_a_id;

        NotificacionService::crear(
            'consulta_costo_mensaje',
            'Nuevo mensaje en consulta de costo',
            "{$usuario->nombre}: " . mb_strimwidth($data['mensaje'], 0, 80, '…'),
            ['consulta_id' => $id, 'orden_id' => $consulta->orden_id],
            $destinatarioId,
        );

        return response()->json($msg, 201);
    }
}
