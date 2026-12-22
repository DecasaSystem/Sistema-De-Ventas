<?php

namespace App\Http\Controllers;

use App\Events\SurtidoAceptado;
use App\Events\SurtidoEnviado;
use App\Events\SurtidoRechazado;
use App\Jobs\EnviarSurtidoProgramado;
use App\Models\Inventario;
use App\Models\InventarioMovimiento;
use App\Models\InventarioVariante;
use App\Models\InventarioVarianteCombinacion;
use App\Models\InventarioVarianteConfig;
use App\Models\Orden;
use App\Models\ProductoVariante;
use App\Models\Surtido;
use App\Models\SurtidoItem;
use App\Models\SurtidoTienda;
use App\Models\Tienda;
use App\Models\TiendaReemplazo;
use App\Models\Usuario;
use App\Services\NotificacionService;
use App\Support\ConvierteImagenesPdf;
use App\Support\StockVariantes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SurtidoController extends Controller
{
    // El logo del PDF viene en AVIF y DomPDF no lo entiende.
    use ConvierteImagenesPdf;

    /**
     * "Nuevo surtido desde fábrica" ya no es solo del supervisor: se le puede
     * dar el permiso a cualquiera (acceso_surtir), igual que pasó con redes o
     * comisiones. Vive aquí y no en la ruta porque el middleware `role:` solo
     * sabe comparar el rol, no una columna aparte.
     */
    private function puedeIniciarSurtido(?Usuario $usuario): bool
    {
        // Ya no hay atajo por rol: hasta el supervisor necesita la bandera
        // prendida (la trae de por defecto por el respaldo de la migración).
        return $usuario && $usuario->acceso_surtir;
    }

    /**
     * POST /api/inventario/surtir
     * Quien tenga acceso al módulo crea un surtido y notifica a los
     * vendedores validadores.
     */
    public function crear(Request $request)
    {
        if (! $this->puedeIniciarSurtido($request->user())) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $data = $request->validate([
            'notas'                                     => 'nullable|string|max:1000',
            'fuente_fabrica'                            => 'boolean',
            'programado_para'                           => 'nullable|date|after:now',
            'tiendas'                                   => 'required|array|min:1',
            'tiendas.*.tienda_id'                       => 'required|exists:tiendas,id',
            'tiendas.*.vendedor_validador_id'            => 'required|exists:usuarios,id',
            'tiendas.*.items'                           => 'required|array|min:1',
            'tiendas.*.items.*.producto_id'             => 'required|exists:productos,id',
            'tiendas.*.items.*.cantidad'                => 'required|integer|min:1',
            'tiendas.*.items.*.variante_id'             => 'nullable|exists:producto_variantes,id',
            'tiendas.*.items.*.combo_config_id'         => 'nullable|exists:producto_variante_configs,id',
            'tiendas.*.items.*.especificaciones'        => 'nullable|array',
        ]);

        $supervisor     = $request->user();
        $programadoPara = isset($data['programado_para']) ? \Carbon\Carbon::parse($data['programado_para']) : null;
        $desdeFabrica   = $request->boolean('fuente_fabrica');
        $fabricaId      = $desdeFabrica ? Tienda::where('es_fabrica', true)->value('id') : null;

        $surtido = DB::transaction(function () use ($data, $supervisor, $programadoPara, $desdeFabrica, $fabricaId) {
            $surtido = Surtido::create([
                'supervisor_id'   => $supervisor->id,
                'notas'           => $data['notas'] ?? null,
                'fuente_fabrica'  => $desdeFabrica,
                'estado'          => $programadoPara ? 'programado' : 'enviado',
                'programado_para' => $programadoPara,
            ]);

            // Si viene de fábrica, reservar stock en fábrica para cada producto
            if ($desdeFabrica && $fabricaId) {
                $todosItems = collect($data['tiendas'])->flatMap(fn($t) => $t['items']);

                // ── Stock por producto (total general) ────────────────────────
                $productosUnicos = $todosItems
                    ->groupBy('producto_id')
                    ->map(fn($items) => $items->sum('cantidad'));

                foreach ($productosUnicos as $productoId => $cantTotal) {
                    $inv = Inventario::where('producto_id', $productoId)
                        ->where('tienda_id', $fabricaId)
                        ->lockForUpdate()->first();

                    $libre = $inv ? $inv->cantidad_disponible - $inv->cantidad_reservada : 0;
                    if ($libre < $cantTotal) {
                        // Con el nombre y lo que hay: "#57" no le decía nada a nadie.
                        $nombre = DB::table('productos')->where('id', $productoId)->value('nombre') ?? "#{$productoId}";
                        abort(422, "No hay suficiente {$nombre} libre en la Reserva: hay " . max(0, $libre) . " y se piden {$cantTotal}.");
                    }
                    $inv->increment('cantidad_reservada', $cantTotal);
                }

                // ── Stock por variante (tela/talla) ───────────────────────────
                $varianteTotales = $todosItems
                    ->filter(fn($i) => !empty($i['variante_id']))
                    ->groupBy('variante_id')
                    ->map(fn($items) => collect($items)->sum('cantidad'));

                foreach ($varianteTotales as $varianteId => $cantTotal) {
                    $invVar = InventarioVariante::where('variante_id', $varianteId)
                        ->where('tienda_id', $fabricaId)
                        ->lockForUpdate()->first();
                    $libre = $invVar ? ($invVar->cantidad_disponible - $invVar->cantidad_reservada) : 0;
                    if ($libre < $cantTotal) {
                        abort(422, "Stock insuficiente de esta variante específica en fábrica.");
                    }
                    // Se aparta, no solo se revisa (usuario, 2026-12-04): antes
                    // dos surtidos seguidos podían prometer la misma tela.
                    $invVar->increment('cantidad_reservada', $cantTotal);
                }

                // ── Combinación tela × variante personalizada ─────────────────
                $comboTotales = $todosItems
                    ->filter(fn($i) => !empty($i['variante_id']) && !empty($i['combo_config_id']))
                    ->groupBy(fn($i) => $i['variante_id'] . '-' . $i['combo_config_id'])
                    ->map(fn($items) => collect($items)->sum('cantidad'));

                foreach ($comboTotales as $clave => $cantTotal) {
                    [$varianteId, $comboId] = array_map('intval', explode('-', $clave));
                    $invCombo = InventarioVarianteCombinacion::where('variante_id', $varianteId)
                        ->where('config_id', $comboId)
                        ->where('tienda_id', $fabricaId)
                        ->lockForUpdate()->first();
                    $libre = $invCombo ? ($invCombo->cantidad_disponible - $invCombo->cantidad_reservada) : 0;
                    if ($libre < $cantTotal) {
                        abort(422, "Stock insuficiente de esta combinación en fábrica.");
                    }
                    $invCombo->increment('cantidad_reservada', $cantTotal);
                }

                // ── Stock por variante personalizada (config) ─────────────────
                $configTotales = $todosItems
                    ->filter(fn($i) => !empty($i['especificaciones']['config_id']))
                    ->groupBy(fn($i) => (int) $i['especificaciones']['config_id'])
                    ->map(fn($items) => collect($items)->sum('cantidad'));

                foreach ($configTotales as $configId => $cantTotal) {
                    $invVC = InventarioVarianteConfig::where('config_id', $configId)
                        ->where('tienda_id', $fabricaId)
                        ->lockForUpdate()->first();
                    $libre = $invVC ? ($invVC->cantidad_disponible - $invVC->cantidad_reservada) : 0;
                    if ($libre < $cantTotal) {
                        abort(422, "Stock insuficiente de esta variante personalizada en fábrica.");
                    }
                    $invVC->increment('cantidad_reservada', $cantTotal);
                }
            }

            foreach ($data['tiendas'] as $tiendaData) {
                $st = SurtidoTienda::create([
                    'surtido_id'           => $surtido->id,
                    'tienda_id'            => $tiendaData['tienda_id'],
                    'vendedor_validador_id' => $tiendaData['vendedor_validador_id'],
                    'estado'               => 'pendiente',
                ]);

                foreach ($tiendaData['items'] as $item) {
                    SurtidoItem::create([
                        'surtido_tienda_id' => $st->id,
                        'producto_id'       => $item['producto_id'],
                        'variante_id'       => $item['variante_id']       ?? null,
                        'combo_config_id'   => $item['combo_config_id']   ?? null,
                        'cantidad'          => $item['cantidad'],
                        'especificaciones'  => $item['especificaciones']   ?? null,
                        // Si apartó tela/medida/variante en la fábrica, para
                        // soltarla al aceptar, rechazar o cancelar.
                        'variante_apartada' => $desdeFabrica && $fabricaId
                            && (!empty($item['variante_id']) || !empty($item['especificaciones']['config_id'])),
                    ]);
                }
            }

            return $surtido;
        });

        $surtido->load('tiendas.vendedorValidador:id,nombre', 'tiendas.tienda:id,nombre', 'tiendas.items.producto:id,nombre');

        if ($programadoPara) {
            // Despachar el job con delay para que se ejecute en el momento programado
            EnviarSurtidoProgramado::dispatch($surtido->id)->delay($programadoPara);
        } else {
            // Notificar de inmediato a cada vendedor validador
            foreach ($surtido->tiendas as $st) {
                $cantidadProductos = $st->items->count();

                try {
                    event(new SurtidoEnviado(
                        $surtido->id,
                        $st->vendedor_validador_id,
                        $supervisor->nombre,
                        $cantidadProductos,
                    ));
                } catch (\Throwable) {}

                NotificacionService::crear(
                    'surtido_enviado',
                    'Surtido pendiente de validación',
                    "{$supervisor->nombre} envió {$cantidadProductos} producto(s) a tu tienda. Valida la recepción.",
                    ['surtido_id' => $surtido->id],
                    $st->vendedor_validador_id,
                );
            }
        }

        return response()->json($surtido, 201);
    }

    /**
     * GET /api/inventario/surtidos
     * Historial de surtidos — de quien tenga acceso al módulo.
     */
    public function index(Request $request)
    {
        if (! $this->puedeIniciarSurtido($request->user())) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $query = Surtido::with([
            'supervisor:id,nombre',
            'tiendas.tienda:id,nombre',
            'tiendas.vendedorValidador:id,nombre',
            'tiendas.items.producto:id,nombre',
        ]);

        if ($v = $request->query('desde')) {
            $query->whereDate('created_at', '>=', $v);
        }
        if ($v = $request->query('hasta')) {
            $query->whereDate('created_at', '<=', $v);
        }
        if ($v = $request->query('estado')) {
            $query->where('estado', $v);
        }

        return response()->json($query->orderByDesc('created_at')->paginate(20));
    }

    /**
     * GET /api/inventario/surtidos/pendientes
     * Surtidos pendientes de validación para el vendedor autenticado.
     */
    public function pendientes(Request $request)
    {
        $usuario = $request->user();

        $pendientes = SurtidoTienda::with([
            'surtido.supervisor:id,nombre',
            'tienda:id,nombre',
            'items.producto:id,nombre,categoria,foto_url',
        ])
            // Lo que le espera, y lo que espera a quien hoy está cubriendo.
            ->where(fn ($q) => TiendaReemplazo::dondeValida($q, (int) $usuario->id, 'tienda_id'))
            ->where('estado', 'pendiente')
            // Un surtido programado no le sale a la tienda antes de su fecha
            // (antes salía de una y se podía aceptar algo que no había salido).
            ->whereHas('surtido', fn ($q) => $q->where('estado', '!=', 'programado'))
            ->orderByDesc('id')
            ->get();

        return response()->json($pendientes);
    }

    /**
     * GET /api/inventario/surtidos/{id}
     * Detalle de un surtido.
     */
    public function show(int $id)
    {
        if (! $this->puedeIniciarSurtido(auth()->user())) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $surtido = Surtido::with([
            'supervisor:id,nombre',
            'tiendas.tienda:id,nombre',
            'tiendas.vendedorValidador:id,nombre',
            'tiendas.items.producto:id,nombre,categoria,foto_url',
        ])->findOrFail($id);

        return response()->json($surtido);
    }

    /**
     * GET /api/inventario/surtidos/{id}/pdf?tienda={surtidoTiendaId}
     *
     * La remisión: la hoja que acompaña la mercancía y que se firma al
     * descargarla. Sin ella, lo que llega a la tienda se compara de memoria
     * contra lo que alguien dijo que había mandado.
     *
     * Va una hoja por tienda. Con `tienda` se saca solo la de una, que es lo
     * que se imprime cuando el envío se reparte entre varias y cada camión
     * lleva la suya.
     */
    public function pdf(Request $request, int $id)
    {
        if (! $this->puedeIniciarSurtido($request->user())) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $surtido = Surtido::with([
            'supervisor:id,nombre',
            'tiendas.tienda:id,nombre',
            'tiendas.vendedorValidador:id,nombre',
            'tiendas.items.producto:id,nombre,categoria',
            'tiendas.items.variante',
            'tiendas.items.comboConfig.tipo',
            'tiendas.items.comboConfig.opcion',
        ])->findOrFail($id);

        $tiendas = $surtido->tiendas;

        if ($soloTienda = $request->query('tienda')) {
            $tiendas = $tiendas->where('id', (int) $soloTienda)->values();

            if ($tiendas->isEmpty()) {
                return response()->json(['message' => 'Esa tienda no está en este surtido.'], 404);
            }
        }

        // De dónde salió la mercancía. Es lo primero que se pregunta cuando
        // algo no cuadra: no es lo mismo reclamarle a fábrica que a una tienda.
        $origen = $surtido->fuente_fabrica
            ? (Tienda::where('es_fabrica', true)->value('nombre') ?? 'Fábrica')
            : 'Inventario general';

        $logoBase64 = $this->avifToPngBase64(public_path('img/logo.avif'));

        $pdf = \App\Support\TextoPdf::vista('pdf.surtido', compact('surtido', 'tiendas', 'origen', 'logoBase64'));
        $pdf->setPaper('letter');

        $sufijo = $soloTienda ? '-' . \Illuminate\Support\Str::slug($tiendas->first()->tienda?->nombre ?? 'tienda') : '';

        return $pdf->download("surtido-{$surtido->id}{$sufijo}.pdf");
    }

    /**
     * PATCH /api/inventario/surtido-tiendas/{id}/aceptar
     * Vendedor acepta el surtido. Body opcional: items=[{id, cantidad_aceptada}] para aceptación parcial.
     */
    public function aceptar(Request $request, int $id)
    {
        $data    = $request->validate(['notas_vendedor' => 'required|string|min:1|max:500']);
        $usuario = $request->user();

        $st = SurtidoTienda::with(['surtido.supervisor:id,nombre', 'tienda:id,nombre', 'items'])->findOrFail($id);

        // El validador, o quien hoy lo está cubriendo en esa tienda.
        if (! TiendaReemplazo::puedeValidar((int) $usuario->id, $st->vendedor_validador_id, $st->tienda_id)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }
        if ($st->estado !== 'pendiente') {
            return response()->json(['message' => 'Este surtido ya fue respondido.'], 422);
        }
        if ($st->surtido->estado === 'programado') {
            return response()->json(['message' => 'Este surtido todavía no se ha enviado.'], 422);
        }

        // Mapa item_id → cantidad_aceptada (vacío = aceptar todo completo)
        $cantidadesMap = collect($request->input('items', []))
            ->keyBy('id')
            ->map(fn($i) => (int) $i['cantidad_aceptada']);

        $fabricaId = $st->surtido->fuente_fabrica
            ? Tienda::where('es_fabrica', true)->value('id')
            : null;

        DB::transaction(function () use ($st, $usuario, $fabricaId, $cantidadesMap, $data) {
            // Dos toques seguidos en "Aceptar" (el celular sin señal reintenta)
            // entraban los dos antes de que el primero cambiara el estado: la
            // mercancía se sumaba dos veces a la tienda y salía dos veces de la
            // fábrica. Se vuelve a mirar el estado con la fila bloqueada.
            $estado = SurtidoTienda::whereKey($st->id)->lockForUpdate()->value('estado');
            if ($estado !== 'pendiente') {
                abort(422, 'Este surtido ya fue respondido.');
            }

            foreach ($st->items as $item) {
                $cantAceptada = $cantidadesMap->has($item->id)
                    ? min($cantidadesMap[$item->id], $item->cantidad)
                    : $item->cantidad;

                $item->update(['cantidad_aceptada' => $cantAceptada]);

                // Fábrica: siempre liberar la reserva completa; solo descontar disponible por lo aceptado
                if ($fabricaId) {
                    $invFab = Inventario::where('producto_id', $item->producto_id)
                        ->where('tienda_id', $fabricaId)
                        ->first();
                    if ($invFab) {
                        if ($cantAceptada > 0) {
                            $invFab->decrement('cantidad_disponible', $cantAceptada);
                        }
                        // Liberar reserva completa independientemente de cuánto se aceptó
                        if ($invFab->cantidad_reservada >= $item->cantidad) {
                            $invFab->decrement('cantidad_reservada', $item->cantidad);
                        }
                    }
                    $this->soltarVarianteApartada($item, $fabricaId);
                    // Variante (talla o tapizado) — descontar inventario_variantes de fábrica
                    if ($cantAceptada > 0) {
                        if ($item->variante_id) {
                            // Direct FK reference (new items)
                            InventarioVariante::where('variante_id', $item->variante_id)
                                ->where('tienda_id', $fabricaId)
                                ->decrement('cantidad_disponible', $cantAceptada);
                            if ($item->combo_config_id) {
                                InventarioVarianteCombinacion::where('variante_id', $item->variante_id)
                                    ->where('config_id', $item->combo_config_id)
                                    ->where('tienda_id', $fabricaId)
                                    ->decrement('cantidad_disponible', $cantAceptada);
                            }
                        } else {
                            // Fallback: resolve variant from especificaciones (legacy items)
                            $esp = $item->especificaciones;
                            if ($esp && !empty($esp['medida'])) {
                                $medida = mb_strtolower(trim($esp['medida']));
                                $varianteTalla = ProductoVariante::where('producto_id', $item->producto_id)
                                    ->whereNotNull('medida')->get()
                                    ->first(fn($v) => mb_strtolower(trim($v->medida)) === $medida);
                                if ($varianteTalla) {
                                    InventarioVariante::where('variante_id', $varianteTalla->id)
                                        ->where('tienda_id', $fabricaId)
                                        ->decrement('cantidad_disponible', $cantAceptada);
                                }
                            } elseif ($esp && !empty($esp['marca']) && !empty($esp['tela']) && !empty($esp['color'])) {
                                $variante = ProductoVariante::where('producto_id', $item->producto_id)->get()
                                    ->first(fn($v) =>
                                        mb_strtolower(trim($v->marca ?? '')) === mb_strtolower(trim($esp['marca'])) &&
                                        mb_strtolower(trim($v->marca_tela))  === mb_strtolower(trim($esp['tela']))  &&
                                        mb_strtolower(trim($v->nombre_color)) === mb_strtolower(trim($esp['color']))
                                    );
                                if ($variante) {
                                    InventarioVariante::where('variante_id', $variante->id)
                                        ->where('tienda_id', $fabricaId)
                                        ->decrement('cantidad_disponible', $cantAceptada);
                                }
                            } elseif ($esp && !empty($esp['config_id'])) {
                                InventarioVarianteConfig::where('config_id', (int) $esp['config_id'])
                                    ->where('tienda_id', $fabricaId)
                                    ->decrement('cantidad_disponible', $cantAceptada);
                            }
                        }
                    }
                }

                if ($cantAceptada <= 0) continue;

                $inv = Inventario::firstOrCreate(
                    ['producto_id' => $item->producto_id, 'tienda_id' => $st->tienda_id],
                    ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 1]
                );
                $inv->increment('cantidad_disponible', $cantAceptada);

                $varianteId = null;

                if ($item->variante_id) {
                    // Direct FK reference (new items)
                    $varianteId = $item->variante_id;
                    $invVar = InventarioVariante::firstOrCreate(
                        ['variante_id' => $varianteId, 'tienda_id' => $st->tienda_id],
                        ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
                    );
                    $invVar->increment('cantidad_disponible', $cantAceptada);

                    if ($item->combo_config_id) {
                        $invCombo = InventarioVarianteCombinacion::firstOrCreate(
                            ['variante_id' => $varianteId, 'config_id' => $item->combo_config_id, 'tienda_id' => $st->tienda_id],
                            ['cantidad_disponible' => 0, 'cantidad_reservada' => 0]
                        );
                        $invCombo->increment('cantidad_disponible', $cantAceptada);
                    }
                } else {
                    // Fallback: resolve variant from especificaciones (legacy items)
                    $esp = $item->especificaciones;

                    if ($esp && !empty($esp['medida'])) {
                        // Variante por talla (ej: colchones)
                        $medida   = trim($esp['medida']);
                        $variante = ProductoVariante::where('producto_id', $item->producto_id)
                            ->whereNotNull('medida')->get()
                            ->first(fn($v) => mb_strtolower(trim($v->medida)) === mb_strtolower($medida));

                        if (!$variante) {
                            $variante = ProductoVariante::create([
                                'producto_id' => $item->producto_id,
                                'medida'      => $medida,
                                'activo'      => true,
                            ]);
                            $tiendaIds = Inventario::where('producto_id', $item->producto_id)->pluck('tienda_id');
                            foreach ($tiendaIds as $tid) {
                                InventarioVariante::firstOrCreate(
                                    ['variante_id' => $variante->id, 'tienda_id' => $tid],
                                    ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
                                );
                            }
                        }

                        $varianteId = $variante->id;
                        $invVar = InventarioVariante::firstOrCreate(
                            ['variante_id' => $varianteId, 'tienda_id' => $st->tienda_id],
                            ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
                        );
                        $invVar->increment('cantidad_disponible', $cantAceptada);

                    } elseif ($esp && !empty($esp['marca']) && !empty($esp['tela']) && !empty($esp['color'])) {
                        // Variante por tela (tapizado)
                        $marca = trim($esp['marca']);
                        $tela  = trim($esp['tela']);
                        $color = trim($esp['color']);

                        $variante = ProductoVariante::where('producto_id', $item->producto_id)
                            ->get()
                            ->first(function ($v) use ($marca, $tela, $color) {
                                return mb_strtolower(trim($v->marca ?? '')) === mb_strtolower($marca)
                                    && mb_strtolower(trim($v->marca_tela)) === mb_strtolower($tela)
                                    && mb_strtolower(trim($v->nombre_color)) === mb_strtolower($color);
                            });

                        if (!$variante) {
                            $variante = ProductoVariante::create([
                                'producto_id'  => $item->producto_id,
                                'marca'        => $marca,
                                'marca_tela'   => $tela,
                                'nombre_color' => $color,
                                'activo'       => true,
                            ]);
                            $tiendaIds = Inventario::where('producto_id', $item->producto_id)->pluck('tienda_id');
                            foreach ($tiendaIds as $tid) {
                                InventarioVariante::firstOrCreate(
                                    ['variante_id' => $variante->id, 'tienda_id' => $tid],
                                    ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
                                );
                            }
                        }

                        $varianteId = $variante->id;
                        $invVar = InventarioVariante::firstOrCreate(
                            ['variante_id' => $varianteId, 'tienda_id' => $st->tienda_id],
                            ['cantidad_disponible' => 0, 'cantidad_reservada' => 0, 'stock_minimo' => 0]
                        );
                        $invVar->increment('cantidad_disponible', $cantAceptada);

                    } elseif ($esp && !empty($esp['config_id'])) {
                        $invVC = InventarioVarianteConfig::firstOrCreate(
                            ['config_id' => (int) $esp['config_id'], 'tienda_id' => $st->tienda_id],
                            ['cantidad_disponible' => 0, 'cantidad_reservada' => 0]
                        );
                        $invVC->increment('cantidad_disponible', $cantAceptada);
                    }
                }

                InventarioMovimiento::create([
                    'producto_id'  => $item->producto_id,
                    'tienda_id'    => $st->tienda_id,
                    'variante_id'  => $varianteId,
                    'tipo'         => 'entrada',
                    'cantidad'     => $cantAceptada,
                    'motivo'       => 'Surtido #' . $st->surtido_id,
                    'usuario_id'   => $usuario->id,
                ]);
            }

            // La variante es opcional al surtir (usuario, 2026-12-04: "en
            // inventario no es obligado que haya una variante asignada"). Lo que
            // sale de la fábrica sin variante baja solo el total; si con eso lo
            // marcado de tela/medida ya no cabe, se recorta, igual que al vender
            // o trasladar sin escoger variante.
            if ($fabricaId) {
                foreach ($st->items->pluck('producto_id')->unique() as $productoId) {
                    StockVariantes::cuadrar((int) $productoId, (int) $fabricaId, "Surtido #{$st->surtido_id}");
                }
            }

            $st->update([
                'estado'         => 'aceptado',
                'notas_vendedor' => $data['notas_vendedor'],
                'respondido_at'  => now(),
            ]);

            $this->recalcularEstadoSurtido($st->surtido_id);
        });

        $supervisor = $st->surtido->supervisor;

        $aceptadoParcial = $cantidadesMap->isNotEmpty() && $st->items->some(
            fn($i) => $cantidadesMap->has($i->id) && $cantidadesMap[$i->id] < $i->cantidad
        );

        try {
            event(new SurtidoAceptado(
                $st->surtido_id,
                $supervisor->id,
                $st->tienda->nombre,
                $usuario->nombre,
            ));
        } catch (\Throwable) {}

        $notaTexto = $data['notas_vendedor'];
        NotificacionService::crear(
            'surtido_aceptado',
            $aceptadoParcial ? 'Surtido aceptado parcialmente' : 'Surtido aceptado',
            $aceptadoParcial
                ? "{$st->tienda->nombre} aceptó parcialmente el surtido #{$st->surtido_id}. Nota: {$notaTexto}"
                : "{$st->tienda->nombre} confirmó la recepción del surtido #{$st->surtido_id} ({$usuario->nombre}). Nota: {$notaTexto}",
            ['surtido_id' => $st->surtido_id],
            $supervisor->id,
        );

        return response()->json($st->fresh('tienda:id,nombre', 'vendedorValidador:id,nombre', 'items.producto:id,nombre'));
    }

    /**
     * PATCH /api/inventario/surtido-tiendas/{id}/rechazar
     * Vendedor rechaza el surtido.
     */
    public function rechazar(Request $request, int $id)
    {
        $data    = $request->validate(['notas_vendedor' => 'nullable|string|max:500']);
        $usuario = $request->user();

        $st = SurtidoTienda::with(['surtido.supervisor:id,nombre', 'surtido.tiendas', 'tienda:id,nombre', 'items'])->findOrFail($id);

        // El validador, o quien hoy lo está cubriendo en esa tienda.
        if (! TiendaReemplazo::puedeValidar((int) $usuario->id, $st->vendedor_validador_id, $st->tienda_id)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }
        if ($st->estado !== 'pendiente') {
            return response()->json(['message' => 'Este surtido ya fue respondido.'], 422);
        }
        if ($st->surtido->estado === 'programado') {
            return response()->json(['message' => 'Este surtido todavía no se ha enviado.'], 422);
        }

        // Si viene de fábrica, se suelta lo que se apartó para ESTA tienda (cada
        // tienda del surtido apartó lo suyo). Todo en una transacción y con la
        // fila bloqueada: un doble toque soltaba la reserva dos veces.
        $fabricaId = $st->surtido->fuente_fabrica ? Tienda::where('es_fabrica', true)->value('id') : null;

        DB::transaction(function () use ($st, $fabricaId, $data) {
            $estado = SurtidoTienda::whereKey($st->id)->lockForUpdate()->value('estado');
            if ($estado !== 'pendiente') {
                abort(422, 'Este surtido ya fue respondido.');
            }

            if ($fabricaId) {
                $this->soltarApartado($st, $fabricaId);
            }

            $st->update([
                'estado'          => 'rechazado',
                'notas_vendedor'  => $data['notas_vendedor'] ?? null,
                'respondido_at'   => now(),
            ]);

            $this->recalcularEstadoSurtido($st->surtido_id);
        });

        $supervisor = $st->surtido->supervisor;

        try {
            event(new SurtidoRechazado(
                $st->surtido_id,
                $supervisor->id,
                $st->tienda->nombre,
                $usuario->nombre,
                $data['notas_vendedor'] ?? null,
            ));
        } catch (\Throwable) {}

        NotificacionService::crear(
            'surtido_rechazado',
            'Surtido rechazado',
            "{$st->tienda->nombre} rechazó el surtido #{$st->surtido_id}" . ($data['notas_vendedor'] ? ": {$data['notas_vendedor']}" : ''),
            ['surtido_id' => $st->surtido_id],
            $supervisor->id,
        );

        return response()->json($st);
    }

    /**
     * POST /api/inventario/surtidos/{id}/cancelar  { motivo }
     *
     * Cancela lo que todavía no ha respondido ninguna tienda (usuario,
     * 2026-12-04). Antes no había cómo: si el validador nunca contestaba, lo
     * apartado en la fábrica quedaba apartado para siempre y nadie más lo
     * podía mandar ni vender. Lo que una tienda ya aceptó o rechazó se queda
     * como está; un surtido programado se cancela entero y su envío ya no sale.
     */
    public function cancelar(Request $request, int $id)
    {
        $usuario = $request->user();
        if (! $this->puedeIniciarSurtido($usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $data = $request->validate(['motivo' => 'required|string|min:3|max:500']);

        $surtido = Surtido::with(['tiendas.items', 'tiendas.tienda:id,nombre'])->findOrFail($id);
        $eraProgramado = $surtido->estado === 'programado';
        $fabricaId = $surtido->fuente_fabrica ? Tienda::where('es_fabrica', true)->value('id') : null;

        $canceladas = DB::transaction(function () use ($surtido, $fabricaId, $usuario, $data) {
            Surtido::whereKey($surtido->id)->lockForUpdate()->first();

            $canceladas = collect();
            foreach ($surtido->tiendas as $st) {
                $estado = SurtidoTienda::whereKey($st->id)->lockForUpdate()->value('estado');
                if ($estado !== 'pendiente') {
                    continue;
                }
                if ($fabricaId) {
                    $this->soltarApartado($st, $fabricaId);
                }
                $st->update(['estado' => 'cancelado', 'respondido_at' => now()]);
                $canceladas->push($st);
            }

            if ($canceladas->isEmpty()) {
                abort(422, 'Este surtido ya no tiene nada pendiente: todas las tiendas respondieron.');
            }

            $surtido->update([
                'cancelado_at'       => now(),
                'cancelado_por_id'   => $usuario->id,
                'motivo_cancelacion' => $data['motivo'],
            ]);
            $this->recalcularEstadoSurtido($surtido->id);

            return $canceladas;
        });

        // A quien le había llegado el aviso de validar se le dice que ya no.
        // Si estaba programado, todavía no le había llegado nada.
        if (! $eraProgramado) {
            foreach ($canceladas as $st) {
                NotificacionService::crear(
                    'surtido_cancelado',
                    'Surtido cancelado',
                    "{$usuario->nombre} canceló el surtido #{$surtido->id} a {$st->tienda?->nombre}: {$data['motivo']}. Ya no tienes que recibirlo.",
                    ['surtido_id' => $surtido->id],
                    $st->vendedor_validador_id,
                );
            }
        }

        return response()->json($surtido->fresh([
            'supervisor:id,nombre', 'tiendas.tienda:id,nombre', 'tiendas.vendedorValidador:id,nombre', 'tiendas.items.producto:id,nombre',
        ]));
    }

    /**
     * GET /api/inventario/vendedores-tienda/{tiendaId}
     * Todos los vendedores activos. Los de esa tienda aparecen primero.
     * Se devuelven todos para que el supervisor pueda asignar cualquiera,
     * independientemente de si tienen tienda_default_id configurada.
     */
    public function vendedoresTienda(int $tiendaId)
    {
        // En la Bodega Fábrica no hay vendedores: lo que llega ahí entra a la
        // Reserva, y quien lo recibe es quien maneja la Reserva.
        //
        // Los supervisores también pueden recibir (dueño, 2026-11-07): a veces
        // quien está para aceptar lo que llega es un supervisor y no un
        // vendedor. Van después de la gente de esa tienda.
        if (Tienda::where('id', $tiendaId)->where('es_fabrica', true)->exists()) {
            return response()->json(
                Usuario::with('tiendaDefault:id,nombre')
                    ->where(fn($q) => $q->where('acceso_reserva', true)->orWhere('rol', 'supervisor'))
                    ->where('activo', true)
                    ->orderByRaw("CASE WHEN rol = 'supervisor' THEN 1 ELSE 0 END")
                    ->orderBy('nombre')
                    ->get(['id', 'nombre', 'email', 'rol', 'tienda_default_id'])
            );
        }

        // Primero quienes trabajan HOY en esa tienda: los de la ficha que no
        // andan en otra parte y quien vino a cubrir o a apoyar (usuario,
        // 2026-12-22). Quien está cubriendo en otra tienda baja con los demás:
        // no está para recibir.
        $aqui = Usuario::trabajanHoyEn($tiendaId)->pluck('id')->map(fn ($v) => (int) $v)->flip();
        $tiendas = Tienda::pluck('nombre', 'id');

        $vendedores = Usuario::with('tiendaDefault:id,nombre')
            ->whereIn('rol', ['vendedor', 'supervisor'])
            ->where('activo', true)
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'email', 'rol', 'tienda_default_id'])
            ->map(function ($u) use ($aqui, $tiendas) {
                $u->trabaja_aqui = isset($aqui[(int) $u->id]);
                // Dónde está hoy, si no es la de su ficha (para decirlo en la lista).
                $hoy = $u->tiendaDeTrabajo();
                $u->tienda_hoy_id = $hoy;
                $u->tienda_hoy_nombre = $hoy && (int) $hoy !== (int) $u->tienda_default_id ? ($tiendas[$hoy] ?? null) : null;
                return $u;
            })
            ->sortBy(fn ($u) => ($u->rol === 'supervisor' ? 1 : ($u->trabaja_aqui ? 0 : 2)) . mb_strtolower($u->nombre))
            ->values();

        return response()->json($vendedores);
    }

    /**
     * GET /api/inventario/recomendaciones
     *
     * Recomienda por venta en riesgo, no por estante vacío.
     *
     * El catálogo tiene cientos de productos y cada tienda maneja solo una parte:
     * que una sede tenga cero de algo que nunca vende no es un problema. Lo que
     * duele es quedarse sin lo que sí se vende. Por eso la métrica es cuántas
     * unidades van a faltar en el próximo mes al ritmo de venta actual.
     *
     * Motivos, de más a menos urgente:
     *  · perdiendo_venta : hay demanda y el stock libre está en cero
     *  · por_agotarse    : no alcanza para cubrir el horizonte objetivo
     *  · bajo_minimo     : bajo el stock_minimo que alguien configuró a mano,
     *                      aunque no tenga rotación (es una decisión humana)
     *
     * Los productos sin stock y sin rotación quedan fuera del listado; solo se
     * informa cuántos son.
     */
    public function recomendaciones(Request $request)
    {
        if (! $this->puedeIniciarSurtido($request->user())) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $VENTANA_DIAS   = (int) $request->query('ventana', 90);   // historial que se mira
        $HORIZONTE_DIAS = (int) $request->query('horizonte', 30); // stock que se quiere tener
        $desde          = now()->subDays($VENTANA_DIAS);

        // ── Demanda: lo que se vendió por tienda y producto ──────────────────
        $ventas = DB::table('orden_items as oi')
            ->join('ordenes as o', 'o.id', '=', 'oi.orden_id')
            ->whereNotNull('oi.producto_id')
            ->whereNotIn('o.estado', array_merge(['cancelado'], Orden::ESTADOS_NO_COMERCIALES))
            ->where('o.created_at', '>=', $desde)
            ->selectRaw('o.tienda_id, oi.producto_id, SUM(oi.cantidad) AS unidades')
            ->groupBy('o.tienda_id', 'oi.producto_id')
            ->get()
            ->keyBy(fn($r) => "{$r->tienda_id}_{$r->producto_id}");

        // Antes se sumaba aquí una "demanda insatisfecha" contando las
        // notificaciones de sin_stock_libre. Estaba mal por dos lados: esa
        // alerta salía DESPUÉS de una venta buena —así que contaba dos veces la
        // misma venta— y dependía de un tipo de notificación que ya no se crea.
        // La demanda son las ventas; el stock dice si hay que reponer.

        // ── Inventario de todo lo que tiene demanda o mínimo configurado ─────
        $inventario = DB::table('inventario as inv')
            ->join('productos as p', 'p.id', '=', 'inv.producto_id')
            ->join('tiendas as t',   't.id', '=', 'inv.tienda_id')
            ->where('p.activo', true)
            ->where('t.activa', true)
            ->selectRaw("
                inv.tienda_id,
                t.nombre AS tienda_nombre,
                inv.producto_id,
                p.nombre AS producto_nombre,
                p.categoria,
                p.foto_url,
                inv.cantidad_disponible,
                inv.cantidad_reservada,
                COALESCE(inv.stock_minimo, 0) AS stock_minimo
            ")
            ->get()
            ->keyBy(fn($r) => "{$r->tienda_id}_{$r->producto_id}");

        $recomendados  = collect();
        $sinRotacion   = 0;

        // Lo que hay libre en la Reserva de cada producto (2026-12-22, reabastecimiento): de ahí
        // sale el surtido, así que "Llevar" no puede pasar de eso. La fábrica no se recomienda a
        // sí misma: lo que le falta va en "Qué fabricar" de Producción.
        $fabricaId = \Illuminate\Support\Facades\Schema::hasColumn('tiendas', 'es_fabrica')
            ? Tienda::where('es_fabrica', true)->value('id') : null;
        $enReserva = $fabricaId
            ? DB::table('inventario')->where('tienda_id', $fabricaId)
                ->selectRaw('producto_id, CASE WHEN cantidad_disponible > cantidad_reservada THEN cantidad_disponible - cantidad_reservada ELSE 0 END AS libre')
                ->pluck('libre', 'producto_id')
            : collect();

        foreach ($inventario as $key => $inv) {
            if ($fabricaId && (int) $inv->tienda_id === (int) $fabricaId) continue;
            $vendidas = (int) ($ventas->get($key)->unidades ?? 0);

            $demandaTotal  = $vendidas;
            $demandaDiaria = $demandaTotal / max($VENTANA_DIAS, 1);
            $necesarioMes  = (int) ceil($demandaDiaria * $HORIZONTE_DIAS);

            $stockLibre = (int) $inv->cantidad_disponible - (int) $inv->cantidad_reservada;
            $minimo     = (int) $inv->stock_minimo;

            $faltante = max(0, $necesarioMes - $stockLibre);

            // Mínimo configurado a mano. Solo cuenta si alguien lo subió por
            // encima de 1: ese es el valor por defecto con el que nace todo el
            // inventario, así que tomarlo como señal metería el catálogo entero.
            $bajoMinimo = $minimo > 1 && $stockLibre <= $minimo;
            if ($bajoMinimo) {
                $faltante = max($faltante, $minimo - $stockLibre);
            }

            if ($faltante <= 0) {
                // Sin stock y sin demanda: no es una alerta, solo catálogo que
                // esa tienda no maneja. Se cuenta pero no se lista.
                if ($stockLibre <= 0 && $demandaTotal === 0) $sinRotacion++;
                continue;
            }

            $cobertura = $demandaDiaria > 0
                ? (int) floor($stockLibre / $demandaDiaria)
                : null;

            $motivo = match (true) {
                $demandaTotal > 0 && $stockLibre <= 0 => 'perdiendo_venta',
                $demandaTotal > 0                     => 'por_agotarse',
                default                               => 'bajo_minimo',
            };

            $recomendados->push((object) [
                'tienda_id'        => (int) $inv->tienda_id,
                'tienda_nombre'    => $inv->tienda_nombre,
                'producto_id'      => (int) $inv->producto_id,
                'producto_nombre'  => $inv->producto_nombre,
                'categoria'        => $inv->categoria,
                'foto_url'         => $inv->foto_url,
                'stock_actual'     => (int) $inv->cantidad_disponible,
                'stock_libre'      => $stockLibre,
                'stock_minimo'     => $minimo,
                'ventas_periodo'   => $vendidas,
                'demanda_diaria'   => round($demandaDiaria, 2),
                'cobertura_dias'   => $cobertura,
                'faltante'         => $faltante,   // lo que hay que llevar
                'motivo'           => $motivo,
                'en_reserva'       => $fabricaId ? (int) ($enReserva[$inv->producto_id] ?? 0) : null,
            ]);
        }

        if ($recomendados->isEmpty()) {
            return response()->json([
                'tiendas'          => [],
                'sin_rotacion'     => $sinRotacion,
                'ventana_dias'     => $VENTANA_DIAS,
                'horizonte_dias'   => $HORIZONTE_DIAS,
            ]);
        }

        $perPage = min((int) $request->query('per_page', 12), 50);
        $page    = max((int) $request->query('page', 1), 1);

        $tiendas = $recomendados
            ->groupBy('tienda_id')
            ->map(function ($items) use ($perPage, $page) {
                $first = $items->first();

                // Primero lo que ya está costando ventas, y dentro de cada grupo
                // lo que más falta. El faltante ordena solo: es unidades reales.
                $ordenados = $items->sortByDesc(fn($i) =>
                    (match ($i->motivo) {
                        'perdiendo_venta' => 1000000,
                        'por_agotarse'    => 500000,
                        default           => 0,
                    })
                    + min($i->faltante, 9999) * 10
                    + min((int) round($i->demanda_diaria * 100), 9)
                )->values();

                $total = $ordenados->count();

                return [
                    'tienda_id'        => $first->tienda_id,
                    'tienda_nombre'    => $first->tienda_nombre,
                    'perdiendo_venta'  => $items->where('motivo', 'perdiendo_venta')->count(),
                    'por_agotarse'     => $items->where('motivo', 'por_agotarse')->count(),
                    'bajo_minimo'      => $items->where('motivo', 'bajo_minimo')->count(),
                    'unidades_faltantes' => (int) $items->sum('faltante'),
                    'total'            => $total,
                    'page'             => $page,
                    'last_page'        => (int) ceil($total / $perPage),
                    'per_page'         => $perPage,
                    'productos'        => $ordenados->forPage($page, $perPage)->values(),
                    // Todo lo que se puede mandar ya desde la Reserva, sin paginar: "Pasar al surtido".
                    'para_surtir'      => $ordenados->filter(fn ($i) => ($i->en_reserva ?? 0) > 0)
                        ->map(fn ($i) => [
                            'producto_id' => $i->producto_id, 'producto_nombre' => $i->producto_nombre, 'categoria' => $i->categoria,
                            'foto_url' => $i->foto_url, 'en_reserva' => $i->en_reserva, 'cantidad' => min($i->faltante, $i->en_reserva),
                        ])->values(),
                ];
            })
            // Las tiendas con ventas en riesgo primero
            ->sortByDesc(fn($t) => $t['perdiendo_venta'] * 1000 + $t['unidades_faltantes'])
            ->values();

        return response()->json([
            'tiendas'        => $tiendas,
            'sin_rotacion'   => $sinRotacion,
            'ventana_dias'   => $VENTANA_DIAS,
            'horizonte_dias' => $HORIZONTE_DIAS,
        ]);
    }

    private function recalcularEstadoSurtido(int $surtidoId): void
    {
        $tiendas    = SurtidoTienda::where('surtido_id', $surtidoId)->get();
        $pendientes = $tiendas->where('estado', 'pendiente')->count();
        $rechazados = $tiendas->where('estado', 'rechazado')->count();
        $aceptados  = $tiendas->where('estado', 'aceptado')->count();

        if ($pendientes === 0) {
            // Las tiendas canceladas no cuentan como rechazo: si ninguna
            // recibió ni rechazó nada, el surtido entero quedó cancelado.
            $nuevoEstado = match (true) {
                $rechazados > 0 => 'rechazado_parcial',
                $aceptados > 0  => 'completado',
                default         => 'cancelado',
            };
            // Por el modelo (no por consulta) para que lo vea EstadosSurtido.
            Surtido::find($surtidoId)?->update(['estado' => $nuevoEstado]);
        }
    }

    /**
     * Suelta lo que una tienda del surtido tenía apartado en la fábrica: el
     * total del producto y, si lo apartó, la tela/medida/variante. Para
     * rechazar y cancelar (al aceptar se suelta renglón por renglón).
     */
    private function soltarApartado(SurtidoTienda $st, int $fabricaId): void
    {
        foreach ($st->items as $item) {
            $invFab = Inventario::where('producto_id', $item->producto_id)
                ->where('tienda_id', $fabricaId)->lockForUpdate()->first();
            if ($invFab && $invFab->cantidad_reservada >= $item->cantidad) {
                $invFab->decrement('cantidad_reservada', $item->cantidad);
            }
            $this->soltarVarianteApartada($item, $fabricaId);
        }
    }

    /**
     * Suelta la tela/medida/variante que el renglón apartó al crearse. Los
     * surtidos de antes del 2026-12-04 no apartaban nada (variante_apartada
     * en falso): ahí no hay nada que soltar.
     */
    private function soltarVarianteApartada(SurtidoItem $item, int $fabricaId): void
    {
        if (! $item->variante_apartada) {
            return;
        }

        $soltar = function ($query) use ($item) {
            $fila = $query->lockForUpdate()->first();
            if ($fila && $fila->cantidad_reservada > 0) {
                $fila->decrement('cantidad_reservada', min((int) $fila->cantidad_reservada, (int) $item->cantidad));
            }
        };

        if ($item->variante_id) {
            $soltar(InventarioVariante::where('variante_id', $item->variante_id)->where('tienda_id', $fabricaId));
            if ($item->combo_config_id) {
                $soltar(InventarioVarianteCombinacion::where('variante_id', $item->variante_id)
                    ->where('config_id', $item->combo_config_id)->where('tienda_id', $fabricaId));
            }
        } elseif (! empty($item->especificaciones['config_id'])) {
            $soltar(InventarioVarianteConfig::where('config_id', (int) $item->especificaciones['config_id'])
                ->where('tienda_id', $fabricaId));
        }
    }
}
