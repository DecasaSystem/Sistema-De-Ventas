<?php

namespace App\Http\Controllers;

use App\Events\DespachoAsignado;
use App\Events\OrdenEntregada;
use App\Models\Camion;
use App\Models\Despacho;
use App\Models\DespachoItem;
use App\Models\Devolucion;
use App\Models\EntregaLinea;
use App\Models\Inventario;
use App\Models\InventarioMovimiento;
use App\Models\InventarioVariante;
use App\Models\Orden;
use App\Models\Pago;
use App\Models\Produccion;
use App\Models\Usuario;
use App\Services\DescuentoCondicionadoService;
use App\Services\EntregaService;
use App\Services\FleteDeViaje;
use App\Services\NotificacionService;
use App\Support\ConvierteImagenesPdf;
use App\Support\PlantillasDocumento;
use App\Support\StockVariantes;
use App\Support\VideosCloudinary;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class DespachoController extends Controller
{
    use ConvierteImagenesPdf;

    /**
     * GET /api/despacho/cola
     *
     * Lo que se puede subir a un camión y nadie está despachando: las órdenes
     * listas para entrega, y también las que siguen en el taller pero ya
     * tienen algo que entregar —el reloj mientras se fabrica el comedor—. En
     * esas la ruta lleva solo lo que está; lo demás vuelve a la cola cuando
     * el taller lo termine.
     *
     * Cada orden trae sus productos con cuánto falta y si ya se puede.
     */
    public function cola(Request $request)
    {
        $ordenes = $this->ordenesDeLaCola([
            'cliente:id,nombre,telefono,direccion',
            'tienda:id,nombre',
            'items.producto:id,nombre,foto_url',
            'items.produccion:id,orden_item_id,estado',
        ]);

        \App\Models\OrdenItem::precargarVariantes($ordenes->pluck('items')->flatten());

        $ordenes->transform(function ($o) {
            $o->total_pagado    = (float) ($o->pagos_sum_monto ?? 0);
            $o->saldo_pendiente = (float) $o->valor_total - $o->total_pagado;
            unset($o->pagos_sum_monto);
            self::anotarEntregables($o);
            // Con lo que arranca el flete del viaje: 0 en el primero (ya va
            // en la orden), el de la orden desde el segundo. Solo consulta
            // en las que ya tuvieron un viaje.
            $o->flete_sugerido = FleteDeViaje::sugerido($o);
            return $o;
        });

        return response()->json($ordenes);
    }

    /**
     * GET /api/despacho/cola/conteo
     *
     * Cuántas órdenes hay en la cola, y nada más. Es el número del menú: antes
     * se sacaba descargando la cola ENTERA —órdenes, clientes, productos— cada
     * vez que un supervisor abría la app, aunque nunca entrara a Despacho.
     * Cuenta con el mismo filtro que la cola, así que no puede decir otro número.
     */
    public function conteoCola()
    {
        // Lo listo entra siempre (ver cabeEnRuta): se cuenta en la base, sin
        // traer nada. Solo lo que sigue en el taller necesita mirar sus ítems.
        $listas = $this->candidatasDeLaCola()->where('estado', 'listo_entrega')->count();

        $delTaller = $this->candidatasDeLaCola()
            ->whereIn('estado', ['en_produccion', 'pendiente_anticipo'])
            ->with('items.produccion:id,orden_item_id,estado')
            ->get()
            ->filter(fn ($o) => self::cabeEnRuta($o))
            ->count();

        return response()->json(['total' => $listas + $delTaller]);
    }

    /**
     * Las órdenes que están esperando camión, en el orden en que se atienden.
     * La misma consulta para la lista y para el conteo: si cada uno tuviera la
     * suya, tarde o temprano el número del menú no cuadraría con la lista.
     */
    private function ordenesDeLaCola(array $relaciones)
    {
        return $this->candidatasDeLaCola()->with($relaciones)->withSum('pagos', 'monto')
            // Lo listo primero, y dentro de eso lo que lleva más tiempo esperando.
            ->orderByRaw("estado = 'listo_entrega' DESC")
            ->orderBy('listo_entrega_at')
            ->orderBy('created_at')
            ->get()
            // Del taller solo entra lo que tiene algo listo para hoy.
            ->filter(fn ($o) => self::cabeEnRuta($o))
            ->values();
    }

    /** Las que podrían ir en un camión: vivas y sin un despacho en curso. */
    private function candidatasDeLaCola()
    {
        return Orden::query()
            ->whereIn('estado', ['listo_entrega', 'en_produccion', 'pendiente_anticipo'])
            // Una parada ya entregada de una ruta que sigue andando no la
            // tiene tomada: lo que falta vuelve a la cola (DespachoItem::scopeVivas).
            ->whereDoesntHave('entregas', fn($q) => $q->vivas())
            // El cliente la recoge en la tienda: el camión no la lleva.
            ->when(\App\Support\Esquema::columna('ordenes', 'recoge_en_tienda'),
                fn ($q) => $q->where('recoge_en_tienda', false));
    }

    /** Deja en cada producto cuánto falta por entregar y si ya se puede. */
    private static function anotarEntregables(Orden $orden): void
    {
        $orden->items->each(function ($oi) {
            $oi->pendiente_entregar = $oi->pendienteEntregar();
            $oi->entregable         = $oi->estaListoParaEntregar();
            $oi->produccion_estado  = $oi->produccion?->estado;
            // Con qué pieza del taller se corresponde. Lo necesita el botón de
            // "devolver al taller" de la cola, que trabaja por producto y no
            // por orden: de una orden con tres muebles vuelve el que se rayó.
            $oi->produccion_id      = $oi->produccion?->id;
            unset($oi->produccion);
        });
        $orden->entrega = $orden->resumenEntrega();
    }

    /**
     * Lo que va en una entrega de ruta, leído de la petición: [{orden_item_id,
     * cantidad}]. Sin lista, todo lo que se pueda entregar hoy. Devuelve el
     * mapa limpio o el mensaje de por qué no cuadra.
     *
     * @return array<int,int>|string
     */
    private function lineasParaRuta(Request $request, Orden $orden): array|string
    {
        $orden->loadMissing('items.produccion', 'items.producto:id,nombre');
        $crudo = $request->input('lineas');

        if (! $crudo) {
            $todo = EntregaService::entregablesDe($orden);
            return $todo ?: (EntregaService::faltaDefinirTela($orden) ?? 'Esta orden no tiene nada que se pueda entregar todavía.');
        }

        $lista = is_array($crudo) ? $crudo : json_decode($crudo, true);
        if (! is_array($lista)) return 'No se entendió qué va en la ruta.';

        return EntregaService::validarLineas($orden, $lista);
    }

    /**
     * ¿Se puede subir esta orden a un camión?
     *
     * Lista para entrega, como siempre. O una orden MIXTA —algo de catálogo y
     * algo que se fabrica— que todavía espera al taller pero ya tiene lo de
     * catálogo listo: el reloj sale hoy y el comedor cuando esté. Una orden
     * solo de catálogo no entra por aquí: esa la pone lista el supervisor.
     */
    private static function cabeEnRuta(Orden $orden): bool
    {
        // El cliente la recoge en la tienda (ver Orden::porQueNoRecogeEnTienda).
        if ($orden->recoge_en_tienda) return false;
        if ($orden->estado === 'listo_entrega') return true;
        if (! in_array($orden->estado, ['en_produccion', 'pendiente_anticipo'], true)) return false;

        $orden->loadMissing('items.produccion');
        $esperaTaller = $orden->items->contains(fn ($i) =>
            $i->vaAlTaller() && $i->pendienteEntregar() > 0 && ! $i->estaListoParaEntregar()
        );

        return $esperaTaller && $orden->itemsEntregables()->isNotEmpty();
    }

    // ── Rutas (borradores) ────────────────────────────────────────────────────

    /**
     * PATCH /api/despacho/{id}/reprogramar
     * Supervisor reprograma la fecha de una ruta ya enviada (asignado).
     */
    public function reprogramarRuta(Request $request, int $id)
    {
        $data = $request->validate([
            'fecha_despacho' => 'required|date',
        ]);

        // Un día que no se trabaja se pregunta antes (CalendarioNegocio).
        \App\Support\CalendarioNegocio::frenarSiCerrado($data['fecha_despacho'] ?? null, null, 'fecha_despacho', $request->boolean(\App\Support\CalendarioNegocio::AUN_CERRADO), 'La ruta');
        $despacho = Despacho::whereIn('estado', ['asignado', 'borrador'])->findOrFail($id);
        $despacho->update(['fecha_despacho' => $data['fecha_despacho']]);

        // Notificar al conductor de la nueva fecha
        if ($despacho->conductor_id) {
            $fechaFmt   = \Carbon\Carbon::parse($data['fecha_despacho'])->locale('es')->isoFormat('D [de] MMMM');
            $nombreRuta = $despacho->nombre_ruta ?? "Ruta #{$despacho->id}";
            NotificacionService::crear(
                'ruta_atrasada',
                'Fecha de ruta actualizada',
                "{$nombreRuta} ha sido reprogramada para el {$fechaFmt}",
                ['despacho_id' => $despacho->id],
                $despacho->conductor_id,
            );
        }

        return response()->json($despacho);
    }

    /**
     * GET /api/despacho/rutas
     * Lista rutas en borrador del supervisor.
     */
    public function rutas(Request $request)
    {
        $rutas = Despacho::with([
            'camion:id,nombre',
            'items' => fn($q) => $q->orderBy('posicion'),
            'items.orden:id,cliente_id,valor_total,estado',
            'items.orden.cliente:id,nombre,telefono,direccion',
            'items.orden.pagos:id,orden_id,monto',
            'items.orden.items:id,orden_id,producto_id,nombre_custom,cantidad,cantidad_entregada,devuelto_en',
            'items.orden.items.producto:id,nombre',
            'items.lineas',
        ])->where('estado', 'borrador')
            ->orderBy('fecha_despacho')
            ->orderByDesc('created_at')
            ->get();

        $rutas->each(fn($ruta) => $ruta->items->each(function ($item) {
            if ($item->orden) {
                self::anotarParcial($item);
                $pagado = (float) $item->orden->pagos->sum('monto');
                $item->orden->saldo_pendiente = (float) $item->orden->valor_total - $pagado;
                unset($item->orden->pagos);
            }
        }));

        return response()->json($rutas);
    }

    /**
     * POST /api/despacho/rutas
     * Crea una ruta en borrador (nombre + fecha, sin órdenes aún).
     */
    public function crearRuta(Request $request)
    {
        $data = $request->validate([
            'nombre_ruta'    => 'required|string|max:120',
            'fecha_despacho' => 'required|date',
            'instrucciones'  => 'nullable|string|max:2000',
        ]);

        \App\Support\CalendarioNegocio::frenarSiCerrado($data['fecha_despacho'] ?? null, null, 'fecha_despacho', $request->boolean(\App\Support\CalendarioNegocio::AUN_CERRADO), 'La ruta');

        $despacho = Despacho::create([
            'supervisor_id'  => $request->user()->id,
            'estado'         => 'borrador',
            'nombre_ruta'    => $data['nombre_ruta'],
            'fecha_despacho' => $data['fecha_despacho'],
            'instrucciones'  => $data['instrucciones'] ?? null,
        ]);

        return response()->json($despacho, 201);
    }

    /**
     * PATCH /api/despacho/rutas/{id}
     * Edita nombre, fecha o instrucciones de una ruta borrador.
     */
    public function actualizarRuta(Request $request, int $id)
    {
        $data = $request->validate([
            'nombre_ruta'    => 'sometimes|nullable|string|max:120',
            'fecha_despacho' => 'sometimes|required|date',
            'instrucciones'  => 'sometimes|nullable|string|max:2000',
        ]);

        $ruta = Despacho::where('estado', 'borrador')->findOrFail($id);
        if (isset($data['fecha_despacho']) && substr($data['fecha_despacho'], 0, 10) !== $ruta->fecha_despacho?->toDateString()) {
            \App\Support\CalendarioNegocio::frenarSiCerrado($data['fecha_despacho'] ?? null, null, 'fecha_despacho', $request->boolean(\App\Support\CalendarioNegocio::AUN_CERRADO), 'La ruta');
        }
        $ruta->update($data);

        return response()->json($ruta);
    }

    /**
     * DELETE /api/despacho/rutas/{id}
     * Elimina una ruta borrador y devuelve sus órdenes a la cola.
     */
    public function eliminarRuta(int $id)
    {
        $ruta = Despacho::where('estado', 'borrador')->findOrFail($id);

        DB::transaction(function () use ($ruta) {
            $ruta->items()->delete();
            $ruta->delete();
        });

        return response()->json(['ok' => true]);
    }

    /**
     * POST /api/despacho/rutas/{id}/ordenes
     * Agrega una orden de la cola a una ruta borrador.
     */
    public function agregarOrdenARuta(Request $request, int $id)
    {
        $data  = $request->validate([
            'orden_id' => 'required|exists:ordenes,id',
            // Qué productos van en el camión: [{orden_item_id, cantidad}].
            // Sin lista, todo lo que se pueda entregar hoy.
            'lineas'   => 'nullable',
            // El flete de este viaje si es el segundo o uno posterior (ver
            // FleteDeViaje). Sin él, el de la orden.
            'flete'    => 'nullable|numeric|min:0|max:100000000',
            'nota'     => 'nullable|string|max:500',
        ]);
        $ruta  = Despacho::where('estado', 'borrador')->findOrFail($id);
        $orden = Orden::with('items.produccion')->findOrFail($data['orden_id']);

        if (! self::cabeEnRuta($orden)) {
            return response()->json(['message' => 'La orden no está en cola de entrega.'], 422);
        }

        $yaEnRuta = DespachoItem::where('orden_id', $data['orden_id'])->vivas()->exists();

        if ($yaEnRuta) {
            return response()->json(['message' => 'Esta orden ya está en una ruta activa.'], 422);
        }

        $lineas = $this->lineasParaRuta($request, $orden);
        if (is_string($lineas)) {
            return response()->json(['message' => $lineas], 422);
        }

        $posicion = $ruta->items()->count() + 1;

        $item = DespachoItem::create([
            'despacho_id' => $ruta->id,
            'orden_id'    => $data['orden_id'],
            'posicion'    => $posicion,
            'estado'      => 'pendiente',
            ...(FleteDeViaje::hayColumnas() ? ['flete' => FleteDeViaje::leer($data['flete'] ?? null, $orden)] : []),
            ...(! empty($data['nota']) ? ['nota' => $data['nota']] : []),
        ]);
        EntregaService::fijarLineas($item, $lineas);

        $item->load(
            'orden:id,cliente_id,valor_total,estado', 'orden.cliente:id,nombre,telefono,direccion', 'orden.pagos:id,orden_id,monto',
            'orden.items:id,orden_id,producto_id,nombre_custom,cantidad,cantidad_entregada,devuelto_en', 'orden.items.producto:id,nombre',
            'lineas',
        );
        if ($item->orden) {
            self::anotarParcial($item);
            $pagado = (float) $item->orden->pagos->sum('monto');
            $item->orden->saldo_pendiente = (float) $item->orden->valor_total - $pagado;
            unset($item->orden->pagos);
        }

        return response()->json($item, 201);
    }

    /**
     * DELETE /api/despacho/rutas/{id}/ordenes/{itemId}
     * Quita una orden de una ruta borrador (la devuelve a la cola).
     */
    public function quitarOrdenDeRuta(int $id, int $itemId)
    {
        $ruta = Despacho::where('estado', 'borrador')->findOrFail($id);
        $item = DespachoItem::where('despacho_id', $ruta->id)->findOrFail($itemId);
        $item->lineas()->delete();
        $item->delete();

        // Reindexar posiciones
        $ruta->items()->orderBy('posicion')->get()->each(function ($it, $i) {
            $it->update(['posicion' => $i + 1]);
        });

        return response()->json(['ok' => true]);
    }

    /**
     * PATCH /api/despacho/entregas/{despachoItemId}/flete  { flete }
     *
     * Cambia el flete de un viaje extra ya programado (ver FleteDeViaje):
     * Despacho lo escribe; $0 si el viaje extra fue culpa de la fábrica. Solo
     * mientras la entrega no se ha hecho, y nunca en el primer viaje, que ya
     * lo cubre el flete de Nueva orden.
     */
    public function fijarFlete(Request $request, int $despachoItemId)
    {
        $data = $request->validate(['flete' => 'required|numeric|min:0|max:100000000']);
        $item = DespachoItem::with('orden.items')->findOrFail($despachoItemId);

        if (! FleteDeViaje::hayColumnas()) {
            return response()->json(['message' => 'El servidor todavía no tiene el flete por viaje.'], 422);
        }
        if ($item->estado !== 'pendiente' || (float) $item->flete_cobrado > 0) {
            return response()->json(['message' => 'Esa entrega ya se hizo: su flete ya quedó en la orden.'], 422);
        }
        if (! FleteDeViaje::esViajeExtra($item->orden)) {
            return response()->json(['message' => 'Es el primer viaje de la orden: ya lo cubre el flete de Nueva orden.'], 422);
        }

        $item->update(['flete' => round((float) $data['flete'], 2)]);

        return response()->json(['id' => $item->id, 'flete' => (float) $item->flete]);
    }

    /**
     * PATCH /api/despacho/entregas/{despachoItemId}/nota  { nota }
     *
     * La nota de una parada. Se puede cambiar también con la ruta ya enviada:
     * "la señora solo está después de las 11" casi siempre se sabe cuando el
     * camión ya está asignado, y por eso al conductor le llega el aviso.
     */
    public function fijarNota(Request $request, int $despachoItemId)
    {
        $data = $request->validate(['nota' => 'present|nullable|string|max:500']);
        $item = DespachoItem::with('despacho', 'orden.cliente:id,nombre')->findOrFail($despachoItemId);

        if ($item->estado !== 'pendiente' || ! in_array($item->despacho?->estado, DespachoItem::DESPACHOS_VIVOS, true)) {
            return response()->json(['message' => 'Esa entrega ya se hizo: su nota no se puede cambiar.'], 422);
        }

        $nota = trim((string) $data['nota']) ?: null;
        if ($nota === $item->nota) {
            return response()->json(['id' => $item->id, 'nota' => $nota]);
        }

        $item->update(['nota' => $nota]);

        // En borrador el conductor todavía no sabe de la ruta.
        $conductorId = $item->despacho->conductor_id;
        if ($item->despacho->estado !== 'borrador' && $conductorId && (int) $conductorId !== (int) $request->user()->id) {
            $cliente = $item->orden?->cliente?->nombre ?? $item->orden?->referencia;
            NotificacionService::crear(
                'despacho_asignado',
                $nota ? "Nota en la entrega de {$cliente}" : "Se quitó la nota de {$cliente}",
                $nota ?? 'La entrega ya no tiene nota.',
                ['despacho_id' => $item->despacho_id, 'orden_id' => $item->orden_id],
                $conductorId,
            );
        }

        return response()->json(['id' => $item->id, 'nota' => $nota]);
    }

    /**
     * PATCH /api/despacho/rutas/{id}/reordenar
     * Actualiza las posiciones de los items de una ruta borrador.
     */
    public function reordenarRuta(Request $request, int $id)
    {
        $data = $request->validate([
            'items'            => 'required|array',
            'items.*.id'       => 'required|integer',
            'items.*.posicion' => 'required|integer|min:1',
        ]);

        $ruta = Despacho::where('estado', 'borrador')->findOrFail($id);

        DB::transaction(function () use ($data, $ruta) {
            foreach ($data['items'] as $itemData) {
                DespachoItem::where('despacho_id', $ruta->id)
                    ->where('id', $itemData['id'])
                    ->update(['posicion' => $itemData['posicion']]);
            }
        });

        return response()->json(['ok' => true]);
    }

    /**
     * PATCH /api/despacho/rutas/{id}/enviar
     * Cierra la ruta: asigna camión, cambia estados y notifica al conductor.
     */
    public function enviarRuta(Request $request, int $id)
    {
        $data = $request->validate([
            'camion_id'     => 'required|exists:camiones,id',
            'nombre_ruta'   => 'sometimes|nullable|string|max:120',
            'instrucciones' => 'sometimes|nullable|string|max:2000',
        ]);
        $ruta    = Despacho::with('items.orden')->where('estado', 'borrador')->findOrFail($id);
        $usuario = $request->user();

        if ($ruta->items->isEmpty()) {
            return response()->json(['message' => 'La ruta no tiene órdenes asignadas.'], 422);
        }

        $camion = Camion::findOrFail($data['camion_id']);
        if (! $camion->conductor_id) {
            return response()->json(['message' => 'El camión no tiene conductor asignado.'], 422);
        }

        $conductor = Usuario::findOrFail($camion->conductor_id);
        if (! $conductor->activo || $conductor->rol !== 'conductor') {
            return response()->json(['message' => 'El conductor del camión no está disponible.'], 422);
        }

        DB::transaction(function () use ($ruta, $camion, $conductor, $usuario, $data) {
            // Las órdenes NO pasan a en_camino aquí — lo hacen cuando el conductor inicia la ruta
            $update = [
                'camion_id'    => $camion->id,
                'conductor_id' => $conductor->id,
                'supervisor_id' => $usuario->id,
                'estado'       => 'asignado',
            ];
            if (array_key_exists('nombre_ruta', $data))   $update['nombre_ruta']   = $data['nombre_ruta'];
            if (array_key_exists('instrucciones', $data)) $update['instrucciones'] = $data['instrucciones'];
            $ruta->update($update);
        });

        event(new DespachoAsignado($ruta->id, $conductor->id, $ruta->items->count()));

        $fechaFmt   = \Carbon\Carbon::parse($ruta->fecha_despacho)->locale('es')->isoFormat('D [de] MMMM');
        $nombreRuta = $ruta->nombre_ruta ? " — {$ruta->nombre_ruta}" : '';

        NotificacionService::crear(
            'despacho_asignado',
            'Nuevas entregas asignadas',
            "Tienes {$ruta->items->count()} entrega(s) para el {$fechaFmt}{$nombreRuta}",
            ['despacho_id' => $ruta->id],
            $conductor->id,
        );

        return response()->json(['ok' => true]);
    }

    /**
     * GET /api/despacho/asignados
     * Órdenes en estado en_camino agrupadas por despacho (camión + fecha).
     */
    public function asignados(Request $request)
    {
        $camionId = $request->query('camion_id');
        $desde    = $request->query('desde');
        $hasta    = $request->query('hasta');

        $items = DespachoItem::with([
            'despacho.camion:id,nombre,placa',
            'despacho.conductor:id,nombre',
            'despacho.supervisor:id,nombre',
            'orden:id,cliente_id,tienda_id,valor_total,estado,created_at',
            'orden.cliente:id,nombre,telefono,direccion',
            'orden.tienda:id,nombre,ciudad',
            'orden.pagos:id,orden_id,monto',
            'orden.items:id,orden_id,producto_id,nombre_custom,cantidad,cantidad_entregada,devuelto_en',
            'orden.items.producto:id,nombre',
            'lineas',
        ])->whereHas('despacho', function ($q) use ($camionId, $desde, $hasta) {
            $q->whereIn('estado', ['asignado', 'en_ruta'])->where('tipo', 'ruta');
            if ($camionId) $q->where('camion_id', $camionId);
            if ($desde)    $q->whereDate('fecha_despacho', '>=', $desde);
            if ($hasta)    $q->whereDate('fecha_despacho', '<=', $hasta);
        })
            ->orderBy('despacho_id')
            ->orderBy('posicion')
            ->get();

        $items->each(function ($item) {
            if ($item->orden) {
                self::anotarParcial($item);
                $totalPagado = (float) $item->orden->pagos->sum('monto');
                $item->orden->total_pagado    = $totalPagado;
                $item->orden->saldo_pendiente = (float) $item->orden->valor_total - $totalPagado;
                unset($item->orden->pagos);
            }
        });

        $agrupado = $items->groupBy('despacho_id')->values();

        return response()->json($agrupado);
    }

    /**
     * POST /api/despacho/asignar
     * Crea un despacho asignado a un camión (el conductor se toma del camión).
     */
    public function asignar(Request $request)
    {
        $data = $request->validate([
            'camion_id'          => 'required|exists:camiones,id',
            'fecha_despacho'     => 'required|date',
            'ordenes'            => 'required|array|min:1',
            'ordenes.*.orden_id' => 'required|exists:ordenes,id',
            'ordenes.*.posicion' => 'required|integer|min:1',
            // Qué va de cada orden; sin lista, todo lo que se pueda entregar.
            'ordenes.*.lineas'   => 'nullable|array',
            // El flete del viaje si es el segundo o uno posterior (FleteDeViaje).
            'ordenes.*.flete'    => 'nullable|numeric|min:0|max:100000000',
            'ordenes.*.nota'     => 'nullable|string|max:500',
            'nombre_ruta'        => 'nullable|string|max:120',
            'instrucciones'      => 'nullable|string|max:2000',
            'notas'              => 'nullable|string|max:1000',
        ]);

        \App\Support\CalendarioNegocio::frenarSiCerrado($data['fecha_despacho'] ?? null, null, 'fecha_despacho', $request->boolean(\App\Support\CalendarioNegocio::AUN_CERRADO), 'La ruta');

        $camion = Camion::findOrFail($data['camion_id']);

        if (! $camion->conductor_id) {
            return response()->json(['message' => 'El camión no tiene conductor asignado.'], 422);
        }

        $conductor = Usuario::findOrFail($camion->conductor_id);

        if ($conductor->rol !== 'conductor') {
            return response()->json(['message' => 'El usuario asignado al camión no es un conductor.'], 422);
        }
        if (! $conductor->activo) {
            return response()->json(['message' => 'El conductor del camión no está activo.'], 422);
        }

        $usuario = $request->user();

        $despacho = DB::transaction(function () use ($data, $usuario, $camion, $conductor) {
            $despacho = Despacho::create([
                'camion_id'      => $camion->id,
                'conductor_id'   => $conductor->id,
                'supervisor_id'  => $usuario->id,
                'fecha_despacho' => $data['fecha_despacho'],
                'estado'         => 'asignado',
                'nombre_ruta'    => $data['nombre_ruta']   ?? null,
                'instrucciones'  => $data['instrucciones'] ?? null,
                'notas'          => $data['notas']         ?? null,
            ]);

            foreach ($data['ordenes'] as $item) {
                $orden = Orden::with('items.produccion', 'items.producto:id,nombre')
                    ->lockForUpdate()->findOrFail($item['orden_id']);

                if (! self::cabeEnRuta($orden)) {
                    abort(422, "La orden {$orden->referencia} no tiene nada listo para entregar.");
                }

                $lineas = ! empty($item['lineas'])
                    ? EntregaService::validarLineas($orden, $item['lineas'])
                    : EntregaService::entregablesDe($orden);
                if (is_string($lineas)) abort(422, $lineas);
                if (! $lineas) abort(422, EntregaService::faltaDefinirTela($orden) ?? "La orden {$orden->referencia} no tiene nada listo para entregar.");

                $yaAsignada = DespachoItem::where('orden_id', $item['orden_id'])->vivas()->exists();

                if ($yaAsignada) {
                    abort(422, "La orden {$orden->referencia} ya está en un despacho activo.");
                }

                $entrega = DespachoItem::create([
                    'despacho_id' => $despacho->id,
                    'orden_id'    => $item['orden_id'],
                    'posicion'    => $item['posicion'],
                    'estado'      => 'pendiente',
                    ...(FleteDeViaje::hayColumnas() ? ['flete' => FleteDeViaje::leer($item['flete'] ?? null, $orden)] : []),
                    ...(! empty($item['nota']) ? ['nota' => $item['nota']] : []),
                ]);
                EntregaService::fijarLineas($entrega, $lineas);

                $orden->update(['estado' => 'en_camino']);
            }

            return $despacho;
        });

        $despacho->load('items.orden.cliente:id,nombre', 'conductor:id,nombre', 'camion:id,nombre,placa');

        event(new DespachoAsignado(
            $despacho->id,
            $conductor->id,
            count($data['ordenes']),
        ));

        $nombreCamion = $camion->nombre ? " — {$camion->nombre}" : '';
        $fechaFmt     = \Carbon\Carbon::parse($data['fecha_despacho'])->locale('es')->isoFormat('D [de] MMMM');

        NotificacionService::crear(
            'despacho_asignado',
            'Nuevas entregas asignadas',
            "Tienes " . count($data['ordenes']) . " entrega(s) para el {$fechaFmt}{$nombreCamion}",
            ['despacho_id' => $despacho->id],
            $conductor->id,
        );

        return response()->json($despacho, 201);
    }

    /**
     * GET /api/despacho/conductores
     * Lista de conductores activos.
     */
    public function conductores(Request $request)
    {
        $conductores = Usuario::where('rol', 'conductor')
            ->where('activo', true)
            ->get(['id', 'nombre', 'email', 'tienda_default_id']);

        return response()->json($conductores);
    }

    /**
     * GET /api/despacho/historial
     */
    public function historial(Request $request)
    {
        $query = Despacho::with([
            'camion:id,nombre,placa',
            'conductor:id,nombre',
            'items.orden.cliente:id,nombre',
        ])->where('estado', 'completado')->where('tipo', 'ruta');

        if ($v = $request->query('camion_id')) {
            $query->where('camion_id', $v);
        }
        if ($v = $request->query('desde')) {
            $query->whereDate('fecha_despacho', '>=', $v);
        }
        if ($v = $request->query('hasta')) {
            $query->whereDate('fecha_despacho', '<=', $v);
        }
        // Búsqueda por nombre de conductor — para encontrar, por ejemplo,
        // todas las entregas de una cuenta de prueba y confirmar cuáles
        // fueron reales.
        if ($v = $request->query('conductor')) {
            $query->whereHas('conductor', fn ($q) => \App\Support\BuscarPorPalabras::en($q, (string) $v, ['nombre']));
        }

        return response()->json($query->orderByDesc('fecha_despacho')->paginate(20));
    }

    /**
     * GET /api/despacho/{id}
     */
    public function show(int $id)
    {
        $despacho = Despacho::with([
            'conductor:id,nombre',
            'supervisor:id,nombre',
            'items.orden.cliente:id,nombre,telefono,direccion',
            'items.orden.tienda:id,nombre',
            'items.orden.pagos',
            'items.orden.items.producto:id,nombre',
            'items.lineas',
        ])->findOrFail($id);

        $despacho->items->each(function ($item) {
            $item->orden->total_pagado    = (float) $item->orden->pagos->sum('monto');
            $item->orden->saldo_pendiente = (float) $item->orden->valor_total - $item->orden->total_pagado;
        });

        return response()->json($despacho);
    }

    /**
     * GET /api/despacho/por-orden/{ordenId}
     * Devuelve los datos del despacho_item y despacho para una orden entregada.
     * Accesible por supervisor, vendedor y conductor.
     */
    public function porOrden(Request $request, int $ordenId)
    {
        // El despacho de una orden lo ve quien puede ver la orden (regla 5).
        // Antes cualquier sesión lo pedía por número (revisión de seguridad,
        // 2026-11-14).
        $orden = Orden::find($ordenId);
        if (! $orden || ! $orden->laPuedeVer($request->user())) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $item = DespachoItem::with([
            'despacho.conductor:id,nombre',
            'despacho.entregadoPor:id,nombre',
            'despacho.supervisor:id,nombre',
        ])->where('orden_id', $ordenId)->latest('id')->first();

        if (! $item) {
            return response()->json(null);
        }

        return response()->json($item);
    }

    /**
     * GET /api/despacho/entregas-de/{ordenId}
     *
     * Todas las entregas que ya se hicieron de una orden, con qué llevó cada
     * una. Con entregas por producto una orden puede tener varias —el reloj
     * un día, el comedor otro— y cada una tiene su acta y sus fotos; ver solo
     * la última dejaba las anteriores como si no hubieran pasado.
     */
    /**
     * ¿Puede esta persona deshacer esta entrega?
     *
     * El supervisor, siempre. Y quien la hizo, durante las 24 horas
     * siguientes: es el "me acabo de equivocar de orden", que se nota en el
     * momento. Pasado eso, ya se le pide a un supervisor.
     */
    private function puedeDeshacerEntrega(DespachoItem $entrega, Usuario $usuario): bool
    {
        if (! in_array($entrega->estado, ['entregado', 'devuelto'], true)) return false;
        if ($usuario->rol === 'supervisor') return true;

        $despacho = $entrega->despacho;
        $laHizo = $despacho && in_array((int) $usuario->id, [(int) $despacho->entregado_por_id, (int) $despacho->conductor_id], true);

        return $laHizo && $entrega->entregado_at && $entrega->entregado_at->gt(now()->subDay());
    }

    /**
     * POST /api/despacho/entregas/{despachoItemId}/deshacer  { motivo }
     *
     * Deshace UNA entrega —parcial o completa, directa o de ruta— que se hizo
     * por error ("entregué la orden que no era"):
     *  - lo que salió vuelve al inventario, apartado otra vez para la orden;
     *  - baja lo entregado de cada producto y lo del taller vuelve a "listo";
     *  - la orden queda en el estado que le toca con lo que de verdad lleva
     *    entregado (lista para entregar, en producción...), no siempre en
     *    "pendiente de anticipo" como la reversión vieja;
     *  - queda escrito en la orden quién la deshizo, por qué y la evidencia
     *    que tenía (fotos, firma), porque la entrega se borra.
     *
     * El cobro que se haya registrado en esa entrega NO se borra: esa plata
     * pudo haber entrado de verdad. Se avisa cuánto fue para que, si también
     * fue un error, se corrija en Pagos.
     */
    public function deshacerEntrega(Request $request, int $despachoItemId)
    {
        $usuario = $request->user();
        $entrega = DespachoItem::with('despacho', 'orden')->findOrFail($despachoItemId);

        if (! $this->puedeDeshacerEntrega($entrega, $usuario)) {
            return response()->json([
                'message' => $entrega->estado === 'pendiente'
                    ? 'Esa entrega todavía no se ha hecho: no hay nada que deshacer.'
                    : 'Solo un supervisor puede deshacer esta entrega (quien la hizo puede hacerlo durante las primeras 24 horas).',
            ], $entrega->estado === 'pendiente' ? 422 : 403);
        }

        if (! $entrega->lineas()->exists()) {
            return response()->json([
                'message' => 'Es una entrega de antes de que se entregara por producto y no dice qué se llevó: '
                           . 'pídele a un supervisor que use "Revertir entrega" en la orden.',
            ], 422);
        }

        // Si en esa entrega el cliente devolvió algo, eso ya abrió su propio
        // trámite (taller, cambio): deshacerla a ciegas lo dejaría colgado.
        if (\App\Models\Devolucion::where('despacho_item_id', $entrega->id)->exists()) {
            return response()->json([
                'message' => 'En esa entrega el cliente devolvió algo, y eso ya tiene su propio trámite. Resuélvelo primero en Devoluciones.',
            ], 422);
        }

        // Lo mismo con una garantía: el cliente ya reclamó por un mueble de
        // esa entrega, y la garantía cuenta con que se le entregó. Deshacerla
        // devolvería al inventario una pieza que está en su casa (o en el taller).
        if (\App\Services\GarantiaService::bloqueaDeshacer($entrega)) {
            return response()->json([
                'message' => 'El cliente ya pidió garantía por algo de esa entrega. Resuelve la garantía primero.',
            ], 422);
        }

        $data = $request->validate(['motivo' => 'required|string|min:3|max:300'], [
            'motivo.required' => 'Escribe por qué se deshace la entrega.',
            'motivo.min'      => 'Escribe por qué se deshace la entrega.',
        ]);

        $orden   = $entrega->orden->loadMissing('items.producto:id,nombre');
        $antes   = $orden->estado;
        // Qué se había llevado, en palabras: "Sofá tres puestos × 1, Silla × 6".
        $resumen = $entrega->lineas()->whereIn('resultado', EntregaLinea::SE_QUEDO)->get()
            ->map(function ($l) use ($orden) {
                $it = $orden->items->firstWhere('id', $l->orden_item_id);
                return ($it?->nombre_custom ?: ($it?->producto?->nombre ?? 'Producto')) . " × {$l->cantidad}";
            })->join(', ');
        $evidencia = array_values(array_filter([
            ...array_column((array) ($entrega->fotos_producto ?? []), 'url'),
            $entrega->foto_producto, $entrega->firma_recibido_url,
        ]));

        // Lo cobrado en esa entrega: los pagos de la orden entre que se abrió
        // la entrega y que se cerró. No se tocan, solo se avisa.
        $cobrado = $entrega->despacho && $entrega->entregado_at
            ? (float) Pago::where('orden_id', $orden->id)
                ->whereBetween('created_at', [$entrega->despacho->created_at, $entrega->entregado_at->copy()->addMinutes(2)])
                ->sum('monto')
            : 0.0;

        DB::transaction(function () use ($entrega, $usuario, $data, $orden, $antes, $resumen, $evidencia) {
            // El viaje no cuenta: su flete sale de la orden (antes de que
            // revertir borre la entrega, que es la que dice cuánto fue).
            FleteDeViaje::devolver($entrega, $usuario);
            EntregaService::revertir($entrega, $usuario, $data['motivo']);

            // El estado que le toca con lo que de verdad lleva entregado.
            $orden->refresh()->load('items.produccion');
            $nuevo = $orden->estadoTrasEntrega();
            if ($nuevo === 'entregado' && ! $orden->todoEntregado()) {
                // Lo que se había entregado ya estaba listo: vuelve a estarlo.
                $nuevo = 'listo_entrega';
            }
            $orden->update(['estado' => $nuevo] + ($nuevo !== 'listo_entrega' ? ['listo_entrega_at' => null] : []));

            \App\Models\OrdenEdicion::create([
                'orden_id'   => $orden->id,
                'usuario_id' => $usuario->id,
                'cambios'    => [[
                    'campo'     => 'entrega',
                    'label'     => 'Entrega deshecha',
                    'antes'     => trim("{$resumen} — {$antes}", ' —'),
                    'despues'   => "{$nuevo} — {$data['motivo']}",
                    'evidencia' => $evidencia,
                ]],
            ]);
        });

        $orden->refresh();

        // Que el vendedor se entere: su orden volvió a estar por entregar.
        if ($orden->vendedor_id && (int) $orden->vendedor_id !== (int) $usuario->id) {
            NotificacionService::crear(
                'orden_editada',
                'Se deshizo una entrega',
                "{$usuario->nombre} deshizo la entrega de la orden {$orden->referencia} ({$resumen}). Motivo: {$data['motivo']}",
                ['orden_id' => $orden->id],
                $orden->vendedor_id,
            );
        }

        $cop = fn ($v) => '$' . number_format($v, 0, ',', '.');

        return response()->json([
            'message'      => 'Entrega deshecha: lo entregado volvió al inventario y la orden quedó por entregar.',
            'estado_orden' => $orden->estado,
            'cobrado_en_esa_entrega' => $cobrado,
            'aviso'        => $cobrado > 0
                ? "En esa entrega se registró un cobro de {$cop($cobrado)}. Sigue en la orden: si también fue un error, corrígelo en Pagos."
                : null,
        ]);
    }

    public function entregasDe(Request $request, int $ordenId)
    {
        $usuario = $request->user();
        $orden   = Orden::with('items.producto:id,nombre')->findOrFail($ordenId);

        if (! $orden->laPuedeVer($usuario) && ! $usuario->acceso_despacho && ! $usuario->facturacion) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $nombres = $orden->items->mapWithKeys(fn ($i) => [$i->id => $i->producto->nombre ?? $i->nombre_custom ?? 'Producto']);

        $entregas = DespachoItem::with([
            'despacho:id,tipo,estado,conductor_id,entregado_por_id,fecha_despacho',
            'despacho.conductor:id,nombre', 'despacho.entregadoPor:id,nombre',
            'lineas',
        ])
            ->where('orden_id', $orden->id)
            ->whereIn('estado', ['entregado', 'devuelto'])
            ->orderByDesc('entregado_at')->orderByDesc('id')
            ->get()
            ->map(function (DespachoItem $e) use ($nombres, $usuario) {
                $agrupa = fn ($lineas) => $lineas->groupBy('orden_item_id')
                    ->map(fn ($g, $itemId) => [
                        'orden_item_id' => (int) $itemId,
                        'nombre'        => $nombres[$itemId] ?? 'Producto',
                        'cantidad'      => (int) $g->sum('cantidad'),
                    ])->values();

                return [
                    'id'            => $e->id,
                    'estado'        => $e->estado,
                    'entregado_at'  => $e->entregado_at,
                    'tipo'          => $e->despacho?->tipo,
                    'quien'         => $e->despacho?->quienEntrega(),
                    // Sin líneas: entrega de antes de las parciales, llevó todo.
                    'llevo_todo'    => $e->lineas->isEmpty(),
                    'entregados'    => $agrupa($e->lineas->whereIn('resultado', EntregaLinea::SE_QUEDO)),
                    'devueltos'     => $agrupa($e->lineas->where('resultado', EntregaLinea::DEVUELTO)),
                    'conforme'      => $e->conforme,
                    'observaciones' => $e->observaciones_entrega,
                    'tiene_acta'    => $e->firma_recibido_url !== null,
                    'firma_omitida_motivo' => $e->firma_omitida_motivo,
                    'recibido_por'  => $e->recibido_por_nombre,
                    'foto_producto' => $e->foto_producto,
                    'fotos_producto' => $e->fotos_producto,
                    'foto_pago'     => $e->foto_pago,
                    // Se puede deshacer (ver deshacerEntrega). Las de antes de las
                    // entregas por producto no dicen qué se llevó: esas no.
                    'puede_deshacer' => $e->lineas->isNotEmpty() && $this->puedeDeshacerEntrega($e, $usuario),
                ];
            });

        return response()->json($entregas);
    }

    // ── Entrega directa (sin ruta ni conductor) ───────────────────────────────

    /**
     * POST /api/despacho/entrega-directa  { orden_id }
     *
     * El camino corto para cuando los conductores no usan el programa: el
     * vendedor o supervisor dueño de la orden abre la entrega él mismo.
     *
     * Crea un despacho sintético (tipo=directa, sin camión ni conductor, con
     * `entregado_por_id`) y su item. De ahí en adelante la entrega corre por
     * exactamente los mismos endpoints y la misma pantalla que la de un
     * conductor — mismo descuento de inventario, mismo cierre de producción,
     * misma acta. El permiso `acceso_entregas` ya lo validó el middleware.
     */
    public function crearEntregaDirecta(Request $request)
    {
        $data    = $request->validate(['orden_id' => 'required|exists:ordenes,id']);
        $usuario = $request->user();

        $item = DB::transaction(function () use ($data, $usuario) {
            $orden = Orden::lockForUpdate()->findOrFail($data['orden_id']);

            // ¿Ya la está despachando alguien? (un conductor con su ruta, u otra
            // entrega directa). Se mira antes que el permiso porque la mía sin
            // terminar se reusa: el vendedor volvió a abrir la pantalla y no hay
            // que duplicarle el despacho.
            $yaActiva = DespachoItem::with('despacho')
                ->where('orden_id', $orden->id)
                ->vivas()
                ->first();

            if ($yaActiva) {
                if ($yaActiva->despacho->esDirecta()
                    && (int) $yaActiva->despacho->entregado_por_id === (int) $usuario->id) {
                    return $yaActiva;
                }
                throw new \Illuminate\Http\Exceptions\HttpResponseException(
                    response()->json(['message' => 'Esta orden ya está en un despacho activo.'], 422)
                );
            }

            if (! $orden->laPuedeEntregarDirecto($usuario)) {
                $motivo = ! $orden->tieneAlgoParaEntregar()
                    ? 'Todavía no hay nada que entregar: lo de catálogo ya se entregó y lo demás sigue en el taller.'
                    : 'Esta orden no es tuya o salió de otra tienda.';
                throw new \Illuminate\Http\Exceptions\HttpResponseException(
                    response()->json(['message' => $motivo], 422)
                );
            }

            return EntregaService::abrirDirecta($orden, $usuario);
        });

        return response()->json(['despacho_item_id' => $item->id], 201);
    }

    /**
     * DELETE /api/despacho/entrega-directa/{ordenId}
     *
     * Cancela una entrega directa empezada y no terminada — la orden vuelve
     * a la cola. Solo quien la abrió o un supervisor, y solo si todavía no
     * se registró el pago/las fotos (después de eso hay plata y acta de por
     * medio: se completa la entrega o un supervisor la revierte).
     */
    public function cancelarEntregaDirecta(Request $request, int $ordenId)
    {
        $usuario = $request->user();

        $item = DespachoItem::with('despacho')
            ->where('orden_id', $ordenId)
            ->where('estado', 'pendiente')
            ->whereHas('despacho', fn ($q) => $q->where('tipo', 'directa'))
            ->firstOrFail();

        $esSuya = (int) $item->despacho->entregado_por_id === (int) $usuario->id;
        if (! $esSuya && $usuario->rol !== 'supervisor') {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        if ($item->foto_producto !== null) {
            return response()->json([
                'message' => 'Ya registraste el pago y las fotos. Completa la entrega o pide a un supervisor que la revierta.',
            ], 422);
        }

        DB::transaction(function () use ($item) {
            $despacho = $item->despacho;
            $item->delete();
            $despacho->delete();
        });

        return response()->json(['ok' => true]);
    }

    /**
     * PATCH /api/despacho/mis-entregas/rutas/{despachoId}/iniciar
     * Conductor marca una ruta como "en proceso" (asignado → en_ruta).
     * Solo si ya es el día de la fecha asignada.
     */
    public function iniciarRuta(Request $request, int $despachoId)
    {
        $usuario  = $request->user();
        $despacho = Despacho::findOrFail($despachoId);

        if ((int) $despacho->conductor_id !== (int) $usuario->id) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        if ($despacho->estado !== 'asignado') {
            return response()->json(['message' => 'Esta ruta ya está en proceso o fue completada.'], 422);
        }

        // Solo puede iniciar si ya llegó o pasó la fecha de despacho
        if ($despacho->fecha_despacho && $despacho->fecha_despacho->gt(\App\Services\RangoFechas::hoy())) {
            $fechaFmt = $despacho->fecha_despacho->locale('es')->isoFormat('dddd D [de] MMMM');
            return response()->json([
                'message' => "Esta ruta está programada para el {$fechaFmt}. Aún no puedes iniciarla.",
            ], 422);
        }

        DB::transaction(function () use ($despacho) {
            // Ahora sí pasan a en_camino — el conductor está saliendo
            foreach ($despacho->items()->with('orden')->get() as $item) {
                $item->orden?->update(['estado' => 'en_camino']);
            }
            $despacho->update(['estado' => 'en_ruta']);
        });

        return response()->json(['ok' => true]);
    }

    /**
     * GET /api/despacho/mis-entregas
     * Conductor autenticado: lista sus entregas activas ordenadas por posicion.
     */
    public function misEntregas(Request $request)
    {
        $usuario = $request->user();

        $items = DespachoItem::with([
            'despacho:id,conductor_id,estado,nombre_ruta,instrucciones,notas,fecha_despacho',
            'orden.cliente:id,nombre,telefono,direccion',
            'orden.tienda:id,nombre,ciudad',
            'orden.items.producto:id,nombre,foto_url',
            'orden.items.variante', 'orden.items.comboConfig.tipo', 'orden.items.comboConfig.opcion',
            'orden.pagos:id,orden_id,monto,metodo,tipo',
            'lineas',
        ])->whereHas('despacho', function ($q) use ($usuario) {
            $q->where('conductor_id', $usuario->id)
                ->whereIn('estado', ['asignado', 'en_ruta']);
        })->where('estado', 'pendiente')
            ->orderBy('despacho_id')  // despachos más antiguos primero (los que ya venía haciendo)
            ->orderBy('posicion')     // dentro de cada despacho, el orden asignado
            ->get()
            ->unique('orden_id')  // evita duplicados si la misma orden está en dos despachos activos
            ->values();

        $items->each(function ($item) {
            $totalPagado = (float) $item->orden->pagos->sum('monto');
            $item->orden->total_pagado    = $totalPagado;
            // Lo que cobra el conductor es lo mismo que dicen el detalle y la
            // hoja de ruta: con el flete del viaje extra, y en una entrega
            // parcial no se cobra hoy (es_parcial).
            $item->flete_sin_cobrar       = FleteDeViaje::sinCobrar($item);
            self::anotarParcial($item);
            $item->orden->saldo_pendiente = (float) $item->orden->valor_total - $totalPagado + $item->flete_sin_cobrar;
            $item->orden->formas_pago     = self::formasDePago($item->orden->pagos);
            unset($item->orden->pagos);
        });

        return response()->json($items);
    }

    /**
     * ¿Al cliente le seguirá faltando algo después de esta parada? Entonces el
     * saldo no se cobra hoy. Contar productos no sirve: en el último viaje van
     * menos de los que tiene la orden y aun así la completa.
     */
    private static function anotarParcial(DespachoItem $item): void
    {
        $item->es_parcial = ! DespachoItem::lineasCubren($item->orden, $item->lineas);
    }

    /**
     * Con qué medios ha pagado el cliente, para que el conductor lea "pagada
     * con tarjeta" sin que nadie lo tenga que escribir en una nota. Las
     * devoluciones y el saldo pasado desde otra orden no son un medio.
     *
     * @return list<string>
     */
    private static function formasDePago(\Illuminate\Support\Collection $pagos): array
    {
        return $pagos
            ->filter(fn ($p) => (float) $p->monto > 0 && $p->metodo && $p->tipo !== 'traslado_saldo')
            ->pluck('metodo')->unique()->values()->all();
    }

    /**
     * GET /api/despacho/mis-entregas/historial
     * Conductor autenticado: entregas ya completadas, paginadas.
     */
    public function misHistorial(Request $request)
    {
        $usuario = $request->user();

        $items = DespachoItem::with([
            'orden.cliente:id,nombre,telefono,direccion',
            'orden.tienda:id,nombre,ciudad',
            'orden.items.producto:id,nombre,foto_url',
            'orden.items.variante', 'orden.items.comboConfig.tipo', 'orden.items.comboConfig.opcion',
        ])->whereHas('despacho', function ($q) use ($usuario) {
            $q->where('conductor_id', $usuario->id);
        })->where('estado', 'entregado')
            ->orderByDesc('entregado_at')
            ->paginate(20);

        return response()->json($items);
    }

    /**
     * ¿Este usuario puede operar esta entrega?
     *
     * El conductor al que se le asignó la ruta, o —cuando es una entrega
     * directa— quien la abrió (vendedor/supervisor).
     */
    private function puedeOperarEntrega(DespachoItem $item, Usuario $usuario): bool
    {
        return (int) $item->despacho->conductor_id     === (int) $usuario->id
            || (int) $item->despacho->entregado_por_id === (int) $usuario->id;
    }

    /**
     * GET /api/despacho/mis-entregas/{despachoItemId}
     */
    public function showEntrega(Request $request, int $despachoItemId)
    {
        $usuario = $request->user();

        $item = DespachoItem::with([
            'despacho:id,conductor_id,entregado_por_id,notas',
            'orden.cliente:id,nombre,telefono,direccion,cedula',
            'orden.tienda:id,nombre,ciudad',
            'orden.items.producto:id,nombre,foto_url',
            'orden.items.produccion:id,orden_item_id,estado',
            'orden.items.variante', 'orden.items.comboConfig.tipo', 'orden.items.comboConfig.opcion',
            'orden.pagos:id,orden_id,monto,metodo,referencia,tipo,created_at',
            'lineas',
        ])->findOrFail($despachoItemId);

        if (! $this->puedeOperarEntrega($item, $usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $item->orden->total_pagado    = $item->orden->totalPagado();
        $item->orden->formas_pago     = self::formasDePago($item->orden->pagos);
        // Con el flete de este viaje extra, que se suma al entregar.
        $item->flete_sin_cobrar       = FleteDeViaje::sinCobrar($item);
        $item->orden->saldo_pendiente = $item->orden->saldoPendiente() + $item->flete_sin_cobrar;

        // Qué se puede entregar hoy y cuánto falta de cada cosa: el
        // formulario deja escoger qué va en ESTA entrega. Lo que ya se
        // entregó o sigue en el taller se ve, pero no se puede marcar.
        $item->orden->items->each(function ($oi) {
            $oi->pendiente_entregar = $oi->pendienteEntregar();
            $oi->entregable         = $oi->estaListoParaEntregar();
            $oi->produccion_estado  = $oi->produccion?->estado;
            unset($oi->produccion);
        });
        $item->orden->entrega = $item->orden->resumenEntrega();

        // Descuento que se pierde si el cliente paga con tarjeta: el conductor
        // necesita saber cuánto tendría que cobrar en ese caso y por qué, para
        // poder explicárselo al cliente en el momento.
        $orden = $item->orden;
        if ($orden->tieneDescuentoCondicionadoVivo()) {
            $item->descuento_condicionado = [
                'monto'               => (float) $orden->descuento_condicionado,
                'pct'                 => (float) $orden->descuento_condicionado_pct,
                'valor_actual'        => (float) $orden->valor_total,
                'valor_sin_descuento' => $orden->valorSinDescuentoCondicionado(),
                'saldo_actual'        => round($orden->saldoPendiente(), 2),
                'saldo_sin_descuento' => round($orden->valorSinDescuentoCondicionado() - $orden->totalPagado(), 2),
                'metodos_que_lo_conservan' => Orden::METODOS_CON_DESCUENTO,
                'explicacion'         => DescuentoCondicionadoService::explicacion($orden),
            ];
        }

        return response()->json($item);
    }

    /**
     * PATCH /api/despacho/mis-entregas/{despachoItemId}/lineas  { lineas: [{orden_item_id, cantidad}] }
     *
     * Deja escrito qué va en esta entrega ANTES de entregarla. Es lo que hace
     * que la orden de entrega impresa diga lo que de verdad sale hoy y no
     * todo lo que falta: si se entregan 2 de 4, la hoja lleva esos 2. Al
     * registrar el pago las líneas se vuelven a escribir con lo que se marcó
     * en el formulario, así que esto no amarra nada.
     */
    public function fijarLineasEntrega(Request $request, int $despachoItemId)
    {
        $usuario = $request->user();
        $item    = DespachoItem::with('despacho', 'orden')->findOrFail($despachoItemId);

        if (! $this->puedeOperarEntrega($item, $usuario) && ! $usuario->acceso_despacho && $usuario->rol !== 'supervisor') {
            return response()->json(['message' => 'No autorizado.'], 403);
        }
        if ($item->estado !== 'pendiente') {
            return response()->json(['message' => 'Esta entrega ya se cerró: lo que llevó ya quedó escrito.'], 422);
        }

        $lineas = $this->leerLineas($request, $item);
        if ($lineas instanceof \Illuminate\Http\JsonResponse) {
            return $lineas;
        }

        EntregaService::fijarLineas($item, $lineas);

        return response()->json(['lineas' => $item->lineas()->get()]);
    }

    /**
     * POST /api/despacho/mis-entregas/{despachoItemId}/pago
     * Multipart: monto, metodo, referencia, fotos_producto[{orden_item_id}][], fotos_pago[]
     */
    public function registrarPago(Request $request, int $despachoItemId)
    {
        $usuario = $request->user();
        $item    = DespachoItem::with('despacho', 'orden')->findOrFail($despachoItemId);

        if (! $this->puedeOperarEntrega($item, $usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }
        if ($item->estado === 'entregado') {
            return response()->json(['message' => 'Esta entrega ya fue completada.'], 422);
        }

        // Con el flete de este viaje si es uno extra: se le suma a la orden al
        // guardar la entrega, pero el saldo que se cobra hoy ya lo incluye.
        $fleteViaje     = FleteDeViaje::sinCobrar($item);
        $saldoPendiente = $item->orden->saldoPendiente() + $fleteViaje;

        // ── Qué va en esta entrega ───────────────────────────────────────────
        // Por producto: el reloj hoy, el mueble cuando salga. Sin lista, va
        // todo lo que falte y se pueda entregar (así funcionaban las entregas
        // antes de las parciales, y así sigue funcionando la del conductor).
        $lineas = $this->leerLineas($request, $item);
        if ($lineas instanceof \Illuminate\Http\JsonResponse) {
            return $lineas;
        }

        // ── Lo que se devuelve ───────────────────────────────────────────────
        // Se lee antes de validar el resto porque cambia las reglas: si el
        // cliente devuelve todo no hay nada que cobrar, y exigirle el pago al
        // conductor lo dejaría trabado en la puerta de la casa.
        $devoluciones = $this->leerDevoluciones($request, $item, $lineas);
        if ($devoluciones instanceof \Illuminate\Http\JsonResponse) {
            return $devoluciones;
        }

        $devueltoPorItem = collect($devoluciones)->groupBy('orden_item_id')
            ->map(fn ($g) => (int) collect($g)->sum('cantidad'))->all();
        $devuelveTodo = $devoluciones && $this->devuelveTodoLoQueVa($lineas, $devueltoPorItem);

        // El saldo se cobra cuando el cliente queda con TODO lo que compró.
        // En una entrega parcial todavía le falta recibir algo, así que el
        // pago es opcional: puede abonar, no se le exige.
        // ── Con qué paga: uno o varios medios ────────────────────────────────
        // Debe $1.000.000 y paga $500.000 con tarjeta y $500.000 en efectivo:
        // llega `pagos` (JSON [{monto, metodo, referencia}]) y se guarda un
        // pago por cada medio, igual que el anticipo partido de Nueva orden.
        // Así comisiones le resta la franquicia solo a lo de tarjeta/Addi (lo
        // suma pago por pago) y la caja ve cada medio por su lado. `monto` +
        // `metodo` sueltos siguen sirviendo (un teléfono con la pantalla vieja).
        $conLista = $request->filled('pagos');
        $pagosLista = [];
        if ($conLista) {
            $pagosLista = $this->leerPagos($request);
            if ($pagosLista instanceof \Illuminate\Http\JsonResponse) {
                return $pagosLista;
            }
        }

        $esLaUltima   = $this->completaLaOrden($item->orden, $lineas, $devueltoPorItem);
        $requierePago = $saldoPendiente > 0.01 && $esLaUltima && ! $devuelveTodo;
        $traePago     = $requierePago || ($conLista
            ? count($pagosLista) > 0
            : (float) $request->input('monto', 0) > 0);

        if ($requierePago && $conLista && ! $pagosLista) {
            return response()->json([
                'message' => 'Falta el pago: es la última entrega y el cliente tiene saldo pendiente.',
                'errors'  => ['pagos' => ['Escribe cuánto paga y con qué.']],
            ], 422);
        }

        $data = $request->validate([
            'monto'         => ($requierePago && ! $conLista) ? 'required|numeric|min:1'                         : 'nullable|numeric|min:0',
            // Con la lista, la pantalla manda `metodo=varios`: un servidor viejo
            // lo rechaza (422) en vez de guardar todo con un solo medio. Aquí
            // se ignora: mandan los de la lista.
            'metodo'        => $conLista ? 'nullable|string'
                : ($traePago ? 'required|in:efectivo,transferencia,tarjeta,addi,otro' : 'nullable|in:efectivo,transferencia,tarjeta,addi,otro'),
            'pagos'         => 'nullable|string',
            'referencia'    => 'nullable|string|max:100',
            // Una por formulario: el mismo envío no cobra dos veces.
            'clave_envio'   => 'nullable|string|max:60',
            // Fotos por producto: `fotos_producto[{orden_item_id}][]`, hasta 3
            // de cada uno. `foto_producto` (una sola para todo) queda para un
            // teléfono que todavía tenga la pantalla vieja.
            'foto_producto'      => 'nullable|image|max:10240',
            'fotos_producto'     => 'nullable|array|max:15',
            'fotos_producto.*'   => 'array|max:3',
            'fotos_producto.*.*' => 'image|max:10240',
            // Una o varias fotos del comprobante: `foto_pago` (una) o
            // `fotos_pago[]` (lista). Obligatoria si hay pago. El comprobante
            // y el anexo también pueden ser PDF (pedido del usuario, 2026-10-28).
            'foto_pago'     => 'nullable|file|mimes:jpg,jpeg,png,gif,bmp,webp,pdf|max:10240',
            'fotos_pago'    => 'nullable|array|max:6',
            'fotos_pago.*'  => 'file|mimes:jpg,jpeg,png,gif,bmp,webp,pdf|max:10240',
            // Los de cada pago cuando son varios: `fotos_pago_por_pago[i][]`.
            'fotos_pago_por_pago'     => 'nullable|array|max:4',
            'fotos_pago_por_pago.*'   => 'array|max:6',
            'fotos_pago_por_pago.*.*' => 'file|mimes:jpg,jpeg,png,gif,bmp,webp,pdf|max:10240',
            // Videos cortos (máx. 30 s), ya subidos directo a Cloudinary desde
            // el celular: llegan como enlace, con el producto o el pago al que
            // son (usuario, 2026-12-03). Cuentan como su foto o su comprobante.
            'videos_producto'         => 'nullable|array|max:15',
            'videos_producto.*'       => 'array|max:3',
            'videos_producto.*.*'     => 'string|max:500',
            'videos_pago'             => 'nullable|array|max:6',
            'videos_pago.*'           => 'string|max:500',
            'videos_pago_por_pago'    => 'nullable|array|max:4',
            'videos_pago_por_pago.*'  => 'array|max:6',
            'videos_pago_por_pago.*.*'=> 'string|max:500',
            'foto_anexo'    => 'nullable|file|mimes:jpg,jpeg,png,gif,bmp,webp,pdf|max:10240',

            // ── Acta de satisfacción ─────────────────────────────────────────
            // La firma es obligatoria salvo que se explique por qué no se pudo
            // conseguir: sin eso, el acta no respalda nada.
            'firma_recibido'       => 'nullable|image|max:10240',
            'firma_omitida_motivo' => 'nullable|string|max:300',
            'recibido_por_nombre'  => 'nullable|string|max:150',
            'recibido_por_cedula'  => 'nullable|string|max:40',
            'conforme'             => 'nullable|boolean',
            'observaciones_entrega'=> 'nullable|string|max:500',
            'foto_novedad'         => 'nullable|image|max:10240',

            // ── Lo que se devuelve ───────────────────────────────────────────
            // JSON con [{orden_item_id, cantidad, motivo}]. Va por producto: en
            // el camión pueden ir la cama y dos mesas y volver solo la cama.
            'devoluciones'         => 'nullable|string',
            'foto_devolucion'      => 'nullable|image|max:10240',
        ]);

        $conforme = $request->has('conforme') ? $request->boolean('conforme') : null;

        // Un solo medio a la manera de antes: se vuelve una lista de uno.
        if (! $conLista && $traePago && (float) ($data['monto'] ?? 0) > 0) {
            $pagosLista = [[
                'monto'      => round((float) $data['monto'], 2),
                'metodo'     => $data['metodo'],
                'referencia' => $data['referencia'] ?? null,
            ]];
        }
        $montoCobrado = round(array_sum(array_column($pagosLista, 'monto')), 2);

        // El mismo formulario otra vez, con el pago ya guardado: se contesta que
        // sí, para que la pantalla siga con "entregado".
        $clave = $data['clave_envio'] ?? null;
        if ($this->yaSeCobroEstaEntrega($item, $clave, $pagosLista)) {
            return $this->entregaConSaldo($item);
        }

        // ── Fotos de lo que se entrega, producto por producto ────────────────
        // Cada producto que se queda el cliente necesita al menos una foto: es
        // la evidencia de que llegó, y si después reclama una silla, tiene que
        // haber foto de esa silla. Lo que vuelve en el camión no la necesita.
        // Un video del producto (enlace de Cloudinary) vale como su foto: va en
        // la misma lista y no se vuelve a subir.
        $soloVideos = fn ($lista) => array_values(array_filter((array) $lista, [VideosCloudinary::class, 'esVideoSubido']));
        $videosProducto = (array) $request->input('videos_producto', []);
        $fotosPorProducto = collect((array) $request->file('fotos_producto', []))
            ->map(fn ($fs) => array_values(array_filter((array) $fs)));
        foreach ($videosProducto as $id => $vs) {
            $fotosPorProducto[$id] = array_merge($fotosPorProducto[$id] ?? [], $soloVideos($vs));
        }
        $fotosPorProducto = $fotosPorProducto->filter(fn ($fs) => count($fs) > 0);
        $fotoUnica = $request->file('foto_producto');

        $ajenas = $fotosPorProducto->keys()->reject(fn ($id) => isset($lineas[(int) $id]));
        if ($ajenas->isNotEmpty()) {
            return response()->json(['message' => 'Hay fotos de un producto que no va en esta entrega.'], 422);
        }

        $seQuedan = collect($lineas)
            ->filter(fn ($cant, $itemId) => $cant - (int) ($devueltoPorItem[$itemId] ?? 0) > 0)
            ->keys();

        if (! $fotoUnica) {
            $sinFoto = $seQuedan->reject(fn ($id) => $fotosPorProducto->has($id));
            if ($sinFoto->isNotEmpty()) {
                $nombres = \App\Models\OrdenItem::with('producto:id,nombre')->whereIn('id', $sinFoto)->get()
                    ->map(fn ($oi) => $oi->nombre_custom ?: ($oi->producto?->nombre ?? 'producto'))->join(', ', ' y ');
                return response()->json([
                    'message' => "Falta la foto de: {$nombres}.",
                    'errors'  => ['fotos_producto' => ["Sube al menos una foto de cada producto que se entrega."]],
                ], 422);
            }
            // Si vuelve todo, la evidencia es la de lo que se devolvió.
            if ($seQuedan->isEmpty() && $fotosPorProducto->isEmpty() && ! $request->hasFile('foto_devolucion')) {
                return response()->json([
                    'message' => 'Sube una foto de lo que se llevó.',
                    'errors'  => ['fotos_producto' => ['Sube al menos una foto.']],
                ], 422);
            }
        }

        $archivosPago = $request->hasFile('fotos_pago')
            ? array_values((array) $request->file('fotos_pago'))
            : ($request->hasFile('foto_pago') ? [$request->file('foto_pago')] : []);
        $archivosPago = array_merge($archivosPago, $soloVideos($request->input('videos_pago', [])));

        // ── Comprobantes de cada pago ────────────────────────────────────────
        // Con varios medios cada uno trae el suyo (`fotos_pago_por_pago[i][]`,
        // i = el renglón de `pagos`): el voucher del datáfono va con el pago
        // de tarjeta y el pantallazo con el de transferencia, y si después
        // corrigen uno se sabe cuál es cuál (usuario, 2026-11-17). Los
        // `fotos_pago[]` sueltos siguen valiendo para todos (pantalla vieja).
        $porPago   = (array) $request->file('fotos_pago_por_pago', []);
        foreach ((array) $request->input('videos_pago_por_pago', []) as $i => $vs) {
            $porPago[$i] = array_merge(array_values(array_filter((array) ($porPago[$i] ?? []))), $soloVideos($vs));
        }
        $archivosDe = [];
        foreach ($pagosLista as $k => $p) {
            $suyos = array_values(array_filter((array) ($porPago[$p['i'] ?? $k] ?? [])));
            $archivosDe[$k] = $suyos ?: $archivosPago;
        }
        $faltan = collect($pagosLista)->keys()->filter(fn ($k) => ! $archivosDe[$k]);
        if ($traePago && $pagosLista && $faltan->isNotEmpty()) {
            $cuales = $faltan->map(fn ($k) => $pagosLista[$k]['metodo'] . ' $' . number_format($pagosLista[$k]['monto'], 0, ',', '.'))->join(', ', ' y ');
            return response()->json([
                'message' => count($pagosLista) > 1 ? "Falta el comprobante de: {$cuales}." : 'Falta la foto del comprobante de pago.',
                'errors'  => ['foto_pago' => ['Sube la foto o el pantallazo del comprobante de cada pago.']],
            ], 422);
        }
        if ($traePago && ! $pagosLista && ! $archivosPago) {
            return response()->json([
                'message' => 'Falta la foto del comprobante de pago.',
                'errors'  => ['foto_pago' => ['Sube la foto o el pantallazo del comprobante.']],
            ], 422);
        }

        if (! $request->hasFile('firma_recibido') && empty($data['firma_omitida_motivo'])) {
            return response()->json([
                'message' => 'Falta la firma de quien recibe. Si no hay quien firme, indica el motivo.',
                'errors'  => ['firma_recibido' => ['Se requiere la firma o el motivo por el que no se pudo obtener.']],
            ], 422);
        }

        if ($request->hasFile('firma_recibido') && empty($data['recibido_por_nombre'])) {
            return response()->json([
                'message' => 'Falta el nombre de quien recibe.',
                'errors'  => ['recibido_por_nombre' => ['Indica quién está recibiendo.']],
            ], 422);
        }

        // Si llegó con novedad hay que decir cuál: "con novedad" a secas no sirve
        // de nada cuando el reclamo llegue después.
        if ($conforme === false && empty($data['observaciones_entrega'])) {
            return response()->json([
                'message' => 'Describe la novedad con la que llegó el producto.',
                'errors'  => ['observaciones_entrega' => ['Explica qué pasó con el producto.']],
            ], 422);
        }

        // ── Descuento condicionado al medio de pago ──────────────────────────
        // Si el cliente paga con tarjeta pierde el descuento por efectivo o
        // transferencia: hay que quitarlo ANTES de validar el monto, porque el
        // saldo a cobrar sube y con el saldo viejo se rechazaría el pago correcto.
        // Con varios medios basta con que UNO sea tarjeta/Addi/otro para que el
        // descuento se pierda: es la misma regla del anticipo partido en Nueva
        // orden (la condición era pagar todo en efectivo o transferencia).
        $orden = $item->orden;
        $metodoQueLoPierde = collect($pagosLista)->pluck('metodo')
            ->first(fn ($m) => Orden::metodoPierdeDescuento($m));
        $pierdeDescuento = $traePago
            && $orden->tieneDescuentoCondicionadoVivo()
            && $metodoQueLoPierde !== null;

        if ($pierdeDescuento) {
            $saldoExigido = round($orden->valorSinDescuentoCondicionado() - $orden->totalPagado() + $fleteViaje, 2);

            // Con tarjeta no se puede cobrar menos: el descuento ya no aplica.
            // Solo en la última entrega: en una parcial es un abono y el
            // descuento se pierde igual, pero el saldo se cobra al final.
            if ($requierePago && $montoCobrado < $saldoExigido - 0.01) {
                return response()->json([
                    'message' => (count($pagosLista) > 1
                            ? 'Una parte se paga con ' . $metodoQueLoPierde . ' y el descuento no aplica: entre todos los pagos debes cobrar '
                            : 'Al pagar con ' . $metodoQueLoPierde . ' el descuento no aplica: debes cobrar ')
                        . '$' . number_format($saldoExigido, 0, ',', '.') . '.',
                    'descuento_condicionado' => [
                        'monto'               => (float) $orden->descuento_condicionado,
                        'saldo_sin_descuento' => $saldoExigido,
                        'explicacion'         => DescuentoCondicionadoService::explicacion($orden),
                    ],
                ], 422);
            }

            // Se quita al guardar, junto con el pago: si después falla la subida
            // de una foto, el cliente no se queda sin descuento y sin pago.
            $saldoPendiente = $saldoExigido;
        }

        if ($traePago && $montoCobrado > $saldoPendiente + 0.01) {
            return response()->json([
                'message' => 'Lo cobrado ($' . number_format($montoCobrado, 0, ',', '.') . ') supera el saldo pendiente ($'
                    . number_format(round($saldoPendiente, 2), 0, ',', '.') . ').',
            ], 422);
        }

        $fotosProducto = [];
        foreach ($fotosPorProducto as $ordenItemId => $archivos) {
            foreach ($archivos as $archivo) {
                $fotosProducto[] = [
                    'orden_item_id' => (int) $ordenItemId,
                    'url'           => is_string($archivo) ? $archivo : $this->subirCloudinary($archivo),
                ];
            }
        }
        if ($fotoUnica) {
            $fotosProducto[] = ['orden_item_id' => null, 'url' => $this->subirCloudinary($fotoUnica)];
        }
        // Cada archivo se sube una sola vez aunque lo usen varios pagos (los
        // sueltos de la pantalla vieja).
        $subidos = [];
        $subir = function ($f) use (&$subidos) {
            if (is_string($f)) return $f;   // un video: ya está en Cloudinary
            $clave = spl_object_id($f);
            return $subidos[$clave] ??= $this->subirCloudinary($f);
        };
        $fotosDePago = [];
        foreach ($archivosDe as $k => $archivos) {
            $fotosDePago[$k] = array_map($subir, $archivos);
        }
        // La entrega guarda todos los comprobantes juntos (miniaturas y acta).
        $fotosPago    = $fotosDePago
            ? array_values(array_unique(array_merge(...array_values($fotosDePago))))
            : array_map($subir, $archivosPago);
        $fotoPago     = $fotosPago[0] ?? null;
        $fotoAnexo    = $request->hasFile('foto_anexo')
            ? $this->subirCloudinary($request->file('foto_anexo'))
            : null;
        $firmaRecibido = $request->hasFile('firma_recibido')
            ? $this->subirCloudinary($request->file('firma_recibido'))
            : null;
        $fotoNovedad   = $request->hasFile('foto_novedad')
            ? $this->subirCloudinary($request->file('foto_novedad'))
            : null;
        $fotoDevolucion = $request->hasFile('foto_devolucion')
            ? $this->subirCloudinary($request->file('foto_devolucion'))
            : null;
        // La primera foto queda como "la" foto de la entrega (miniaturas y la
        // regla de cierre). Si todo volvió en el camión, la de la devolución.
        $fotoProducto = $fotosProducto[0]['url'] ?? $fotoDevolucion;

        $repetida = DB::transaction(function () use ($item, $data, $usuario, $fotoProducto, $fotosProducto, $fotoPago, $fotosPago, $fotoAnexo, $traePago, $pagosLista, $fotosDePago, $esLaUltima, $firmaRecibido, $fotoNovedad, $conforme, $devoluciones, $fotoDevolucion, $lineas, $devueltoPorItem, $montoCobrado, $clave, $metodoQueLoPierde) {
            // Todo lo de arriba se leyó sin bloquear (hay fotos que subir en el
            // medio). Aquí se bloquea la orden y se mira otra vez: que nadie haya
            // cerrado la entrega y que lo cobrado siga cabiendo en lo que debe.
            $orden = Orden::lockForUpdate()->findOrFail($item->orden_id);
            $item->refresh();
            $item->setRelation('orden', $orden);
            if ($item->estado === 'entregado') {
                abort(response()->json(['message' => 'Esta entrega ya fue completada.'], 422));
            }
            if ($this->yaSeCobroEstaEntrega($item, $clave, $traePago ? $pagosLista : [])) return true;

            $pierdeDescuento = $traePago && $metodoQueLoPierde !== null && $orden->tieneDescuentoCondicionadoVivo();
            $debe = ($pierdeDescuento ? $orden->valorSinDescuentoCondicionado() - $orden->totalPagado() : $orden->saldoPendiente())
                + FleteDeViaje::sinCobrar($item);
            if ($traePago && $montoCobrado > $debe + 0.01) {
                abort(response()->json([
                    'message' => 'Mientras tanto entró otro pago en esta orden: ahora debe $'
                        . number_format(max(0, round($debe, 2)), 0, ',', '.') . ' y estás cobrando $'
                        . number_format($montoCobrado, 0, ',', '.') . '. Vuelve a abrir la entrega.',
                ], 422));
            }
            if ($pierdeDescuento) {
                DescuentoCondicionadoService::quitar($orden, $usuario, $metodoQueLoPierde);
                $orden->refresh();
            }

            // El flete del viaje extra entra a la orden con la entrega.
            FleteDeViaje::cobrar($item, $usuario);

            $item->update([
                'foto_producto'  => $fotoProducto,
                'fotos_producto' => $fotosProducto ?: null,
                'foto_pago'     => $fotoPago,
                'fotos_pago'    => $fotosPago ?: null,

                // Acta de satisfacción
                'firma_recibido_url'    => $firmaRecibido,
                'recibido_por_nombre'   => $data['recibido_por_nombre'] ?? null,
                'recibido_por_cedula'   => $data['recibido_por_cedula'] ?? null,
                'conforme'              => $conforme,
                'observaciones_entrega' => $data['observaciones_entrega'] ?? null,
                'foto_novedad_url'      => $fotoNovedad,
                'firma_omitida_motivo'  => $firmaRecibido ? null : ($data['firma_omitida_motivo'] ?? null),
            ]);

            if ($fotoAnexo) {
                \App\Services\PapelesDeLaOrden::anexoAlEntregar($item->orden, $fotoAnexo, $usuario);
            }

            // Qué se llevó el cliente en esta entrega, y qué volvió.
            EntregaService::fijarLineas($item, $lineas, $devueltoPorItem);

            // Un pago por cada medio, cada uno con su comprobante.
            foreach ($traePago ? $pagosLista : [] as $k => $p) {
                $suyas = $fotosDePago[$k] ?? $fotosPago;
                Pago::create([
                    'orden_id'    => $item->orden_id,
                    'vendedor_id' => $usuario->id,
                    // Cobrado al entregar: el efectivo no entra a la caja de la tienda
                    'despacho_item_id' => $item->id,
                    // En la última entrega es el saldo; en una parcial, un abono.
                    'tipo'        => $esLaUltima ? 'saldo_final' : 'abono',
                    'monto'       => $p['monto'],
                    'metodo'      => $p['metodo'],
                    'referencia'  => $p['referencia'] ?? null,
                    'comprobante_url'   => $suyas[0] ?? null,
                    'comprobante_fotos' => $suyas ?: null,
                    ...Pago::claveParaGuardar($clave ? "{$clave}:{$k}" : null),
                ]);
            }

            // Lo que se regresó en el camión. Se guarda acá y no al marcar
            // entregado porque es acá donde el conductor sube la foto y
            // escribe el motivo, delante del cliente.
            foreach ($devoluciones as $d) {
                Devolucion::create([
                    'orden_id'         => $item->orden_id,
                    'orden_item_id'    => $d['orden_item_id'],
                    'despacho_item_id' => $item->id,
                    'cantidad'         => $d['cantidad'],
                    'motivo'           => $d['motivo'],
                    'preferencia_cliente' => $d['preferencia'] ?? null,
                    'foto_url'         => $fotoDevolucion,
                    'fecha'            => \App\Services\RangoFechas::hoyTexto(),
                    'reportado_por_id' => $usuario->id,
                    'estado'           => 'pendiente',
                ]);
            }

            return false;
        });
        if ($repetida) return $this->entregaConSaldo($item);

        // Fuera de la transacción: avisar no puede tumbar una entrega ya hecha.
        foreach (Devolucion::where('despacho_item_id', $item->id)->with('orden.cliente', 'item.producto')->get() as $dev) {
            DevolucionController::avisarDevolucion($dev);
        }

        // El otro camino por el que se cobra una orden. Si el conductor cobró
        // con datáfono, la comisión también tiene que bajar 5,5%.
        ComisionController::sincronizarValorOrden($item->orden->fresh());

        $item->load('orden.cliente:id,nombre');
        $item->orden->total_pagado    = $item->orden->totalPagado();
        $item->orden->saldo_pendiente = $item->orden->saldoPendiente();

        // Una novedad en la entrega no puede quedarse solo en el acta: hay que
        // enterarse el mismo día, no cuando el cliente reclame.
        if ($conforme === false) {
            $cliente = $item->orden->cliente?->nombre ?? 'cliente';

            foreach (Usuario::where('activo', true)
                ->where('id', '!=', $usuario->id)
                ->where(fn($q) => $q->where('rol', 'supervisor')->orWhere('facturacion', true))
                ->get() as $d
            ) {
                NotificacionService::crear(
                    tipo:      'entrega_con_novedad',
                    titulo:    'Entrega recibida con novedad',
                    mensaje:   "Orden {$item->orden->referencia} de {$cliente}: "
                             . ($data['observaciones_entrega'] ?? 'el cliente reportó un problema')
                             . " (entregó {$usuario->nombre})",
                    datos:     ['orden_id' => $item->orden_id, 'despacho_item_id' => $item->id],
                    usuarioId: $d->id,
                );
            }
        }

        return response()->json($item);
    }

    /** La entrega con lo pagado y lo que falta, como la espera la pantalla. */
    private function entregaConSaldo(DespachoItem $item)
    {
        $item->load('orden.cliente:id,nombre');
        $item->orden->total_pagado    = $item->orden->totalPagado();
        $item->orden->saldo_pendiente = $item->orden->saldoPendiente();

        return response()->json($item);
    }

    /**
     * ¿Este mismo formulario ya guardó sus pagos? Pasa cuando se guardó pero no
     * alcanzó a llegar la respuesta (o falló el paso siguiente, "entregado") y
     * se toca otra vez: en una entrega parcial el abono quedaba doble. Si en el
     * camino cambiaron las cifras no es el mismo: se frena para que lo miren.
     */
    private function yaSeCobroEstaEntrega(DespachoItem $item, ?string $clave, array $pagosLista): bool
    {
        if (! $clave || ! \App\Support\Esquema::columna('pagos', 'clave_envio')) return false;

        $guardados = Pago::where('despacho_item_id', $item->id)
            ->whereIn('clave_envio', array_map(fn ($k) => "{$clave}:{$k}", range(0, 3)))->orderBy('id')->get();
        if ($guardados->isEmpty()) return false;

        $firma = fn ($p) => $p['metodo'] . '|' . number_format((float) $p['monto'], 2, '.', '');
        if ($guardados->map($firma)->all() !== collect($pagosLista)->map($firma)->values()->all()) {
            abort(response()->json([
                'message' => 'El pago de esta entrega ya quedó registrado ($'
                    . number_format((float) $guardados->sum('monto'), 0, ',', '.') . '). Cierra y vuelve a abrir la entrega para seguir.',
            ], 422));
        }

        return true;
    }

    /**
     * Los medios con que paga el cliente en la entrega, ya comprobados.
     *
     * Llega como JSON dentro del multipart (el formulario sube fotos):
     * [{monto, metodo, referencia}]. Los renglones en $0 se ignoran; hasta 4
     * medios (tarjeta + efectivo + transferencia… más no se ha visto).
     *
     * @return array<int, array{monto: float, metodo: string, referencia: ?string}>|\Illuminate\Http\JsonResponse
     */
    private function leerPagos(Request $request)
    {
        $crudo = $request->input('pagos');
        $lista = is_array($crudo) ? $crudo : json_decode((string) $crudo, true);
        if (! is_array($lista)) {
            return response()->json(['message' => 'No se entendió con qué paga el cliente.'], 422);
        }

        $metodos = ['efectivo', 'transferencia', 'tarjeta', 'addi', 'otro'];
        $limpios = [];
        foreach (array_values($lista) as $i => $p) {
            $monto =is_array($p) && is_numeric($p['monto'] ?? null) ? round((float) $p['monto'], 2) : null;
            if ($monto === null || $monto < 0) {
                return response()->json(['message' => 'Uno de los pagos no tiene un monto válido.', 'errors' => ['pagos' => ['Revisa los montos.']]], 422);
            }
            if ($monto < 0.01) continue;
            if (! in_array($p['metodo'] ?? null, $metodos, true)) {
                return response()->json(['message' => 'Escoge con qué se paga cada parte.', 'errors' => ['pagos' => ['Falta el método de un pago.']]], 422);
            }
            $ref = trim((string) ($p['referencia'] ?? ''));
            // `i`: el renglón como llegó, para casar sus comprobantes
            // (`fotos_pago_por_pago[i][]`) aunque se salten los de $0.
            $limpios[] = ['i' => $i, 'monto' => $monto, 'metodo' => $p['metodo'], 'referencia' => $ref !== '' ? mb_substr($ref, 0, 100) : null];
        }

        if (count($limpios) > 4) {
            return response()->json(['message' => 'Máximo 4 formas de pago en una entrega.', 'errors' => ['pagos' => ['Máximo 4.']]], 422);
        }

        return $limpios;
    }

    /**
     * Qué productos van en esta entrega, ya comprobados.
     *
     * Llega como JSON dentro del multipart: [{orden_item_id, cantidad}]. Sin
     * lista, va todo lo que falte y se pueda entregar hoy.
     *
     * @return array<int,int>|\Illuminate\Http\JsonResponse  [orden_item_id => cantidad]
     */
    private function leerLineas(Request $request, DespachoItem $item)
    {
        $orden = $item->orden()->with('items.produccion', 'items.producto:id,nombre')->first();
        $crudo = $request->input('lineas');

        if (! $crudo) {
            // Lo que se cargó al armar la ruta, si todavía se puede entregar;
            // si no se cargó nada en particular, todo lo que se pueda hoy.
            $entregables = EntregaService::entregablesDe($orden);
            $cargado     = $item->lineas()->whereIn('resultado', EntregaLinea::SE_QUEDO)->get()
                ->groupBy('orden_item_id')->map(fn ($g) => (int) $g->sum('cantidad'));
            $todo = [];
            foreach ($cargado as $itemId => $cant) {
                if (isset($entregables[$itemId])) $todo[$itemId] = min($cant, $entregables[$itemId]);
            }
            if (! $todo) $todo = $entregables;
            if (! $todo) {
                return response()->json([
                    'message' => EntregaService::faltaDefinirTela($orden)
                        ?? 'No hay nada que entregar: lo de catálogo ya se entregó y lo demás sigue en el taller.',
                ], 422);
            }
            return $todo;
        }

        $lista = is_array($crudo) ? $crudo : json_decode($crudo, true);
        if (! is_array($lista)) {
            return response()->json(['message' => 'No se entendió qué se entrega.'], 422);
        }

        $limpias = EntregaService::validarLineas($orden, $lista);
        if (is_string($limpias)) {
            return response()->json(['message' => $limpias, 'errors' => ['lineas' => [$limpias]]], 422);
        }

        return $limpias;
    }

    /**
     * Lo que el conductor marcó como devuelto, ya comprobado.
     *
     * Llega como JSON dentro del multipart porque el formulario sube fotos.
     * Devuelve la lista limpia, o una respuesta de error si algo no cuadra —
     * un ítem que no iba en esta entrega, o más unidades de las que iban.
     *
     * @param  array<int,int> $lineas  lo que va en esta entrega
     * @return array<int, array{orden_item_id:int, cantidad:int, motivo:string}>|\Illuminate\Http\JsonResponse
     */
    private function leerDevoluciones(Request $request, DespachoItem $item, array $lineas)
    {
        $crudo = $request->input('devoluciones');

        if (! $crudo) {
            return [];
        }

        $lista = is_array($crudo) ? $crudo : json_decode($crudo, true);

        if (! is_array($lista)) {
            return response()->json(['message' => 'No se entendió lo que se devuelve.'], 422);
        }

        $itemsOrden = $item->orden->items->keyBy('id');
        $limpias    = [];

        foreach ($lista as $d) {
            $itemId   = (int) ($d['orden_item_id'] ?? 0);
            $cantidad = (int) ($d['cantidad'] ?? 0);
            $motivo   = trim((string) ($d['motivo'] ?? ''));
            // Qué prefiere el cliente (arreglar / otra igual / otro producto).
            // Lo anota quien entrega; decide el supervisor.
            $prefiere = in_array($d['preferencia'] ?? null, ['arreglar', 'cambiar_mismo', 'cambiar_otro'], true)
                ? $d['preferencia'] : null;

            if ($cantidad < 1) continue;

            $ordenItem = $itemsOrden->get($itemId);
            if (! $ordenItem || ! isset($lineas[$itemId])) {
                return response()->json([
                    'message' => 'Se está devolviendo algo que no iba en esta entrega.',
                ], 422);
            }
            if ($cantidad > $lineas[$itemId]) {
                $nombre = $ordenItem->nombre_custom ?: ($ordenItem->producto?->nombre ?? 'ese producto');
                return response()->json([
                    'message' => "No se pueden devolver {$cantidad} de {$nombre}: iban {$lineas[$itemId]}.",
                ], 422);
            }
            // Sin motivo la devolución no sirve para decidir nada después.
            if (mb_strlen($motivo) < 3) {
                return response()->json([
                    'message' => 'Falta decir por qué se devuelve.',
                    'errors'  => ['devoluciones' => ['Escribe el motivo de la devolución.']],
                ], 422);
            }

            $limpias[] = ['orden_item_id' => $itemId, 'cantidad' => $cantidad, 'motivo' => $motivo, 'preferencia' => $prefiere];
        }

        return $limpias;
    }

    /** ¿Se regresó absolutamente todo lo que iba en esta entrega? */
    private function devuelveTodoLoQueVa(array $lineas, array $devueltoPorItem): bool
    {
        foreach ($lineas as $itemId => $cant) {
            if ((int) $cant > (int) ($devueltoPorItem[$itemId] ?? 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * ¿Con esta entrega el cliente queda con todo lo que compró?
     *
     * Lo que ya tenía, más lo que va ahora y se queda, contra lo que lleva la
     * orden. Es lo que decide si se le cobra el saldo o no.
     */
    private function completaLaOrden(Orden $orden, array $lineas, array $devueltoPorItem): bool
    {
        foreach ($orden->items as $item) {
            $seQueda = (int) ($lineas[$item->id] ?? 0) - (int) ($devueltoPorItem[$item->id] ?? 0);
            if ($item->pendienteEntregar() > max(0, $seQueda)) {
                return false;
            }
        }

        return true;
    }

    /**
     * GET /api/ordenes/{ordenId}/orden-entrega
     *
     * La hoja que se lleva quien entrega: la que antes se hacía a mano.
     * Datos del cliente, lo que va, el total, lo abonado y lo que hay que
     * cobrar contra entrega, y espacio para la firma de quien recibe.
     *
     * Qué lista (de lo más preciso a lo más general):
     *  - `?entrega=` (id de una entrega de esta orden): lo que se cargó en
     *    ese viaje. Si la entrega sigue abierta, solo lo que de verdad se
     *    puede entregar hoy (igual que al registrarla: si una pieza volvió al
     *    taller después de armar la ruta, no sale en la hoja).
     *  - `?lineas=` ([{orden_item_id, cantidad}], lo marcado en la cola de
     *    Despacho antes de subirla al camión): eso, revisado contra lo que se
     *    puede entregar.
     *  - Nada: lo que ya está listo para entregar. Antes era todo lo que
     *    faltaba, también lo del taller: en una orden de 3 cosas con 1 en
     *    producción la hoja decía 3 (pedido del usuario, 2026-12-07).
     *
     * `?formato=json` devuelve lo mismo que imprime, para la vista previa.
     */
    public function ordenEntrega(Request $request, int $ordenId)
    {
        $usuario = $request->user();

        $orden = Orden::with(self::RELACIONES_HOJA_ENTREGA)->findOrFail($ordenId);

        if (! $orden->laPuedeVer($usuario) && ! $usuario->acceso_despacho && ! $usuario->facturacion) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $entrega = null;
        if ($request->query('entrega')) {
            $entrega = DespachoItem::with('despacho.conductor:id,nombre', 'despacho.entregadoPor:id,nombre', 'lineas')
                ->where('orden_id', $orden->id)->find($request->query('entrega'));
        }

        $pedidas = null;
        if (! $entrega && $request->filled('lineas')) {
            $crudo = $request->input('lineas');
            $lista = is_array($crudo) ? $crudo : json_decode((string) $crudo, true);
            if (! is_array($lista)) {
                return response()->json(['message' => 'No se entendió qué va en la entrega.'], 422);
            }
            $pedidas = EntregaService::validarLineas($orden, $lista);
            if (is_string($pedidas)) {
                return response()->json(['message' => $pedidas], 422);
            }
        }

        $hoja = $this->datosHojaEntrega($orden, $entrega, $pedidas);

        if ($request->query('formato') === 'json') {
            return response()->json($this->hojaParaVistaPrevia($hoja));
        }

        $pdf = \App\Support\TextoPdf::vista('pdf.orden_entrega', $hoja + [
            'logoBase64' => \App\Support\EmpresaActual::logoParaPdf(),
        ]);
        $pdf->setPaper('letter');

        return $pdf->download(self::nombreHojaEntrega($orden));
    }

    /**
     * GET /api/despacho/{id}/ordenes-entrega
     *
     * Las órdenes de entrega de TODAS las paradas de una ruta, una por hoja y
     * en el orden de la ruta, en un solo PDF: se imprimen de una vez antes de
     * que el camión salga, en vez de abrir orden por orden.
     */
    public function ordenesEntregaDeRuta(Request $request, int $id)
    {
        $usuario  = $request->user();
        $despacho = Despacho::with([
            'conductor:id,nombre', 'entregadoPor:id,nombre',
            'items' => fn ($q) => $q->orderBy('posicion'),
            'items.lineas',
        ])->findOrFail($id);

        $esSuya = (int) $despacho->conductor_id === (int) $usuario->id;
        if (! $esSuya && ! $usuario->acceso_despacho && $usuario->rol !== 'supervisor') {
            return response()->json(['message' => 'No autorizado.'], 403);
        }
        if ($despacho->items->isEmpty()) {
            return response()->json(['message' => 'La ruta no tiene órdenes.'], 422);
        }

        $ordenes = Orden::with(self::RELACIONES_HOJA_ENTREGA)
            ->whereIn('id', $despacho->items->pluck('orden_id'))->get()->keyBy('id');

        $hojas = $despacho->items
            ->filter(fn (DespachoItem $item) => $ordenes->has($item->orden_id))
            ->map(function (DespachoItem $item) use ($ordenes, $despacho) {
                $item->setRelation('despacho', $despacho);
                return $this->datosHojaEntrega($ordenes[$item->orden_id], $item, null);
            })->values();

        $pdf = \App\Support\TextoPdf::vista('pdf.ordenes_entrega_ruta', [
            'hojas'      => $hojas,
            'logoBase64' => \App\Support\EmpresaActual::logoParaPdf(),
        ]);
        $pdf->setPaper('letter');

        $nombre = $despacho->nombre_ruta ? \Illuminate\Support\Str::slug($despacho->nombre_ruta) : 'ruta-' . $despacho->id;

        return $pdf->download("ordenes-entrega-{$nombre}.pdf");
    }

    /** Lo que la hoja de entrega necesita de la orden. */
    private const RELACIONES_HOJA_ENTREGA = [
        'cliente:id,nombre,telefono,direccion,cedula', 'vendedor:id,nombre', 'tienda:id,nombre',
        'items.producto:id,nombre', 'items.produccion:id,orden_item_id,estado',
        'items.variante', 'items.comboConfig.tipo', 'items.comboConfig.opcion',
        'pagos',
    ];

    private static function nombreHojaEntrega(Orden $orden): string
    {
        return 'orden-entrega-' . strtolower(str_replace(['#', ' '], ['', '-'], (string) $orden->referencia)) . '.pdf';
    }

    /**
     * Todo lo que lleva una orden de entrega: lo usan el PDF de una orden, el
     * de toda la ruta y la vista previa, así los tres dicen lo mismo.
     *
     * @param array<int,int>|null $pedidas  [orden_item_id => cantidad] ya revisadas
     */
    private function datosHojaEntrega(Orden $orden, ?DespachoItem $entrega, ?array $pedidas): array
    {
        [$lineas, $yaEntregado, $sinNadaListo] = $this->lineasParaHoja($orden, $entrega, $pedidas);
        $pendientes = $this->pendientesTras($orden, $lineas);
        $parcial    = $lineas->isNotEmpty() && $pendientes->isNotEmpty();
        $abonos     = $orden->totalPagado();
        // El flete de este viaje extra todavía no está en la orden (se suma
        // al entregar), pero la hoja ya tiene que cobrarlo.
        $fleteViaje = $entrega ? FleteDeViaje::sinCobrar($entrega) : 0.0;

        // La fecha de la hoja es la del viaje si ya tiene ruta con fecha (se
        // imprime la víspera para salir temprano); si no, hoy. En hora de
        // Bogotá: con now() en UTC, después de las 7 p. m. decía mañana.
        $abierta = $entrega && $entrega->estado === 'pendiente';
        $fecha   = $abierta && $entrega->despacho?->fecha_despacho
            ? \Carbon\Carbon::parse($entrega->despacho->fecha_despacho, 'America/Bogota')
            : now('America/Bogota');

        return [
            // La redacción (título, condiciones, rótulos, pie) es la que se
            // guardó en Gestión → Documentos; los datos salen de la orden.
            'plantilla'    => self::plantillaDeEntrega($orden),
            'orden'        => $orden,
            'lineas'       => $lineas,
            'yaEntregado'  => $yaEntregado,
            // Lo que NO va en esta hoja y sigue debiéndosele al cliente: en
            // una parcial es lo primero que pregunta quien recibe.
            'pendientes'   => $pendientes,
            'parcial'      => $parcial,
            'sinNadaListo' => $sinNadaListo,
            'valorEntrega' => (float) $lineas->sum('valor'),
            // Lo que explica por qué la suma de los renglones no da el total
            // del pedido: el descuento de la orden y el flete.
            'descuentoPedido' => round((float) $orden->descuento_total + (float) $orden->descuento_condicionado, 2),
            'flete'        => $orden->costoEnvio() + $fleteViaje,
            'totalPedido'  => (float) $orden->valor_total + $fleteViaje,
            'abonos'       => $abonos,
            'saldo'        => max(0, (float) $orden->valor_total + $fleteViaje - $abonos),
            'entregador'   => $entrega?->despacho?->quienEntrega(),
            'fechaHoja'    => $fecha->locale('es')->isoFormat('D [de] MMMM [de] YYYY'),
            'generado'     => now('America/Bogota')->format('d/m/Y H:i'),
        ];
    }

    /** La hoja en JSON, para pintarla en la app antes de descargarla. */
    private function hojaParaVistaPrevia(array $h): array
    {
        $o = $h['orden'];

        return [
            'referencia'  => $o->referencia,
            'titulo'      => $h['plantilla']['titulo'],
            'etiqueta_saldo' => $h['plantilla']['etiqueta_saldo'],
            'fecha'       => $h['fechaHoja'],
            'cliente'     => [
                'nombre'    => $o->cliente->nombre ?? null,
                'cedula'    => $o->cliente->cedula ?? null,
                'telefono'  => $o->cliente->telefono ?? null,
                'direccion' => $o->direccion_envio ?: ($o->cliente->direccion ?? null),
                'ciudad'    => trim(($o->ciudad_envio ?: '') . ($o->departamento_envio ? ', ' . $o->departamento_envio : '')) ?: null,
            ],
            'asesor'      => $o->vendedor->nombre ?? null,
            'tienda'      => $o->tienda->nombre ?? null,
            'lineas'      => $h['lineas']->values()->all(),
            'pendientes'  => $h['pendientes']->values()->all(),
            'ya_entregado' => $h['yaEntregado']->values()->all(),
            'parcial'     => $h['parcial'],
            'sin_nada_listo' => $h['sinNadaListo'],
            'valor_entrega' => $h['valorEntrega'],
            'descuento_pedido' => $h['descuentoPedido'],
            'flete'       => $h['flete'],
            'total_pedido' => $h['totalPedido'],
            'abonos'      => $h['abonos'],
            'saldo'       => $h['saldo'],
            'notas'       => $o->notas,
            'entregador'  => $h['entregador'],
            'archivo'     => self::nombreHojaEntrega($o),
        ];
    }

    /**
     * El texto vigente de la orden de entrega con los datos de esta orden
     * puestos donde dice {referencia}, {cliente}, {tienda} o {asesor}.
     */
    public static function plantillaDeEntrega(Orden $orden): array
    {
        $p = PlantillasDocumento::vigente(PlantillasDocumento::ORDEN_ENTREGA)['contenido'];
        $datos = [
            'referencia' => $orden->referencia,
            'cliente'    => $orden->cliente->nombre ?? '',
            'tienda'     => $orden->tienda->nombre ?? '',
            'asesor'     => $orden->vendedor->nombre ?? '',
        ];

        foreach (['titulo', 'etiqueta_saldo', 'firma_recibe', 'firma_recibe_ayuda', 'firma_entrega', 'pie'] as $campo) {
            $p[$campo] = PlantillasDocumento::conDatos((string) $p[$campo], $datos);
        }
        $p['condiciones'] = array_map(fn ($c) => PlantillasDocumento::conDatos($c, $datos), $p['condiciones']);

        return $p;
    }

    /**
     * Qué renglones van en una hoja de entrega, y qué ya se entregó antes.
     *
     * Mismo criterio que la entrega de verdad (`leerLineas`): una entrega
     * abierta lleva lo cargado que todavía se puede entregar, y sin nada
     * cargado, todo lo que esté listo. Lo del taller nunca va en la lista: va
     * abajo, en "queda pendiente".
     *
     * @param array<int,int>|null $pedidas  lo marcado en la cola, ya revisado
     * @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection, 2: bool}
     *         [lo que va, lo ya entregado antes, ¿se listó lo pendiente porque no había nada listo?]
     */
    private function lineasParaHoja(Orden $orden, ?DespachoItem $entrega, ?array $pedidas = null): array
    {
        $nombre = fn ($i) => $i->producto->nombre ?? $i->nombre_custom ?? 'Producto';

        $cantidades = $this->cantidadesParaHoja($orden, $entrega, $pedidas);
        $sinNadaListo = false;

        // Nada listo ni cargado pero el cliente todavía espera algo: la hoja
        // lista lo que falta (como antes) y lo dice, para que no se cargue
        // un mueble que sigue en el taller.
        if (! $cantidades) {
            $cantidades = $orden->items->filter->estaVivo()
                ->mapWithKeys(fn ($i) => [$i->id => $i->pendienteEntregar()])
                ->filter(fn ($c) => $c > 0)->all();
            $sinNadaListo = (bool) $cantidades;
        }

        $lineas = $orden->items->filter->estaVivo()
            ->map(function ($i) use ($cantidades, $nombre) {
                $cant = (int) ($cantidades[$i->id] ?? 0);
                return [
                    'id' => $i->id, 'nombre' => $nombre($i), 'variante' => $i->variante_texto,
                    'cantidad' => $cant, 'valor' => $cant * (float) $i->precio_unitario,
                ];
            })
            ->filter(fn ($l) => $l['cantidad'] > 0)->values();

        // Orden sin nada pendiente (ya entregada): se reimprime con todo.
        $reimpresion = $lineas->isEmpty();
        if ($reimpresion) {
            $lineas = $orden->items->filter->estaVivo()->map(fn ($i) => [
                'id' => $i->id, 'nombre' => $nombre($i), 'variante' => $i->variante_texto,
                'cantidad' => (int) $i->cantidad, 'valor' => (int) $i->cantidad * (float) $i->precio_unitario,
            ])->values();
        }

        // En la reimpresión todo va en la lista: anotarlo además como "ya
        // entregado antes" lo contaría dos veces en el papel.
        $yaEntregado = $reimpresion ? collect() : $orden->items->filter(fn ($i) => (int) $i->cantidad_entregada > 0)
            ->map(fn ($i) => ['nombre' => $nombre($i), 'variante' => $i->variante_texto, 'cantidad' => (int) $i->cantidad_entregada])->values();

        return [$lineas, $yaEntregado, $sinNadaListo];
    }

    /**
     * Cuántas unidades de cada producto van en la hoja, antes de los
     * respaldos de `lineasParaHoja`.
     *
     * @return array<int,int>  [orden_item_id => cantidad]
     */
    private function cantidadesParaHoja(Orden $orden, ?DespachoItem $entrega, ?array $pedidas): array
    {
        if ($pedidas !== null) {
            return $pedidas;
        }

        if ($entrega) {
            $cargado = $entrega->lineas->whereIn('resultado', EntregaLinea::SE_QUEDO)
                ->groupBy('orden_item_id')->map(fn ($g) => (int) $g->sum('cantidad'));

            // Ya cerrada: lo que se llevó, tal cual (es historia).
            if ($entrega->estado !== 'pendiente') {
                return $cargado->filter(fn ($c) => $c > 0)->all();
            }

            // Abierta: lo cargado que todavía se puede entregar; sin nada
            // cargado (ruta de antes de las parciales), todo lo listo.
            $entregables = EntregaService::entregablesDe($orden);
            $va = [];
            foreach ($cargado as $itemId => $cant) {
                if (isset($entregables[$itemId])) $va[$itemId] = min($cant, $entregables[$itemId]);
            }

            return $va ?: $entregables;
        }

        return EntregaService::entregablesDe($orden);
    }

    /**
     * Lo que le seguirá faltando al cliente después de esta entrega.
     *
     * Es la otra mitad de la hoja: si hoy van 2 de 4, el papel tiene que
     * decir cuáles 2 quedan para la próxima, y por qué (en el taller, o
     * simplemente no se cargaron).
     *
     * @return \Illuminate\Support\Collection<int, array{nombre:string, cantidad:int, motivo:string}>
     */
    private function pendientesTras(Orden $orden, \Illuminate\Support\Collection $lineas): \Illuminate\Support\Collection
    {
        $orden->loadMissing('items.produccion');
        $nombre = fn ($i) => $i->producto->nombre ?? $i->nombre_custom ?? 'Producto';

        return $orden->items->filter->estaVivo()
            ->map(function ($i) use ($lineas, $nombre) {
                $vaAhora = (int) ($lineas->firstWhere('id', $i->id)['cantidad'] ?? 0);
                $queda   = $i->pendienteEntregar() - $vaAhora;
                if ($queda <= 0) return null;

                return [
                    'nombre'   => $nombre($i),
                    'variante' => $i->variante_texto,
                    'cantidad' => $queda,
                    'motivo'   => ! $i->estaListoParaEntregar() ? 'en el taller'
                        : ($i->esperaTela() ? 'falta definir la tela' : 'no va en esta entrega'),
                ];
            })
            ->filter()->values();
    }

    /**
     * GET /api/despacho/{id}/hoja-ruta
     *
     * La hoja del conductor: las paradas en orden, a quién y dónde, qué se
     * baja en cada una y cuánto cobrar. Al final, cuánto debe volver.
     */
    public function hojaRuta(Request $request, int $id)
    {
        $usuario  = $request->user();
        $despacho = Despacho::with([
            'conductor:id,nombre', 'supervisor:id,nombre', 'camion:id,nombre,placa',
            'items' => fn ($q) => $q->orderBy('posicion'),
            'items.lineas',
            'items.orden.cliente:id,nombre,telefono,direccion,cedula',
            'items.orden.vendedor:id,nombre',
            'items.orden.items.producto:id,nombre',
            'items.orden.items.variante', 'items.orden.items.comboConfig.tipo', 'items.orden.items.comboConfig.opcion',
            'items.orden.pagos',
        ])->findOrFail($id);

        $esSuya = (int) $despacho->conductor_id === (int) $usuario->id;
        if (! $esSuya && ! $usuario->acceso_despacho && $usuario->rol !== 'supervisor') {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $paradas = $despacho->items->map(function (DespachoItem $item) {
            $orden = $item->orden;
            [$lineas] = $this->lineasParaHoja($orden, $item);
            $pendientes = $this->pendientesTras($orden, $lineas);
            $parcial    = $pendientes->isNotEmpty();
            $abonado = $orden->totalPagado();
            // El flete de este viaje extra se suma al entregar; la hoja ya lo cobra.
            $total   = (float) $orden->valor_total + FleteDeViaje::sinCobrar($item);

            return [
                'posicion'   => $item->posicion,
                'referencia' => $orden->referencia,
                'cliente'    => $orden->cliente->nombre ?? '—',
                'cedula'     => $orden->cliente->cedula ?? null,
                'telefono'   => $orden->cliente->telefono ?? null,
                'direccion'  => $orden->direccion_envio ?: ($orden->cliente->direccion ?? null),
                'ciudad'     => $orden->ciudad_envio,
                'asesor'     => $orden->vendedor->nombre ?? null,
                'lineas'     => $lineas->all(),
                'parcial'    => $parcial,
                'pendientes' => $pendientes->all(),
                'total'      => $total,
                'abonado'    => $abonado,
                'saldo'      => max(0, $total - $abonado),
                'formas'     => self::formasDePago($orden->pagos),
                'notas'      => $orden->notas,
                // La de Despacho para esta parada.
                'nota'       => $item->nota,
            ];
        })->values();

        $pdf = \App\Support\TextoPdf::vista('pdf.hoja_ruta', [
            'despacho'    => $despacho,
            'paradas'     => $paradas,
            // Solo lo que se cobra hoy: en una parcial el saldo espera.
            'totalCobrar' => $paradas->reject(fn ($p) => $p['parcial'])->sum('saldo'),
            'logoBase64'  => \App\Support\EmpresaActual::logoParaPdf(),
        ]);
        $pdf->setPaper('letter');

        $nombre = $despacho->nombre_ruta ? \Illuminate\Support\Str::slug($despacho->nombre_ruta) : 'ruta-' . $despacho->id;

        return $pdf->download("hoja-ruta-{$nombre}.pdf");
    }

    /**
     * GET /api/ordenes/{ordenId}/acta-entrega[?entrega=]
     *
     * PDF del acta de satisfacción firmada por quien recibió. Es el acta de
     * UNA entrega: con `entrega` se pide la de esa; sin él, la última
     * firmada. Lista solo lo que se entregó en ese viaje —una orden puede
     * tener varias actas si se entregó por partes— y deja escrito qué quedó
     * pendiente y qué se devolvió, para que el papel cuente lo que pasó.
     */
    public function actaEntrega(Request $request, int $ordenId)
    {
        $usuario = $request->user();

        $query = DespachoItem::with([
            'despacho.conductor:id,nombre',
            'despacho.entregadoPor:id,nombre',
            'orden.cliente:id,nombre,telefono,cedula',
            'orden.tienda:id,nombre,ciudad',
            'orden.items.producto:id,nombre',
            'orden.items.produccion:id,orden_item_id,estado',
            'orden.items.variante', 'orden.items.comboConfig.tipo', 'orden.items.comboConfig.opcion',
            'lineas',
        ])
            ->where('orden_id', $ordenId)
            ->whereNotNull('firma_recibido_url');

        $item = $request->query('entrega')
            ? $query->find($request->query('entrega'))
            : $query->latest('entregado_at')->first();

        if (! $item) {
            return response()->json(['message' => 'Esta orden no tiene acta de entrega firmada.'], 404);
        }

        $orden = $item->orden;

        // El acta es un papel de la orden: quien puede verla, la imprime.
        if (! $orden->laPuedeVer($usuario) && ! $usuario->facturacion) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        [$entregados, $devueltos, $pendientes] = $this->lineasDelActa($orden, $item);

        $firmaBase64 = $this->urlToBase64($item->firma_recibido_url);
        $logoBase64  = \App\Support\EmpresaActual::logoParaPdf();

        // El texto del acta (Gestión → Documentos) que estaba vigente el día de
        // la entrega: lo que firmó quien recibió, aunque después se cambie.
        $acta = PlantillasDocumento::vigenteEn(\App\Support\EsquemasPlantillas::ACTA,
            $item->entregado_at ? \Carbon\Carbon::parse($item->entregado_at) : null)['contenido'];
        foreach ($acta as $k => $v) {
            if (is_string($v)) $acta[$k] = PlantillasDocumento::conDatos($v, ['referencia' => $orden->referencia]);
        }

        $pdf = \App\Support\TextoPdf::vista('pdf.acta_entrega', compact(
            'orden', 'item', 'entregados', 'devueltos', 'pendientes', 'firmaBase64', 'logoBase64', 'acta'
        ));
        $pdf->setPaper('letter');

        $sufijo = $request->query('entrega') ? "-e{$item->id}" : '';

        return $pdf->download('acta-' . strtolower(str_replace('#', '', $orden->referencia)) . $sufijo . '.pdf');
    }

    /**
     * Qué dice el acta de una entrega: lo que se quedó en la casa, lo que
     * volvió en el camión y lo que sigue pendiente para otra entrega.
     *
     * Una entrega sin líneas escritas (de antes de las parciales) llevó la
     * orden completa, así que se lista todo.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection, 2: \Illuminate\Support\Collection}
     */
    private function lineasDelActa(Orden $orden, DespachoItem $entrega): array
    {
        $nombre = fn ($i) => $i->producto->nombre ?? $i->nombre_custom ?? 'Producto personalizado';
        $porItem = fn ($grupo) => $grupo->groupBy('orden_item_id')->map(fn ($g) => (int) $g->sum('cantidad'));

        $seQuedo = $porItem($entrega->lineas->whereIn('resultado', EntregaLinea::SE_QUEDO));
        $volvio  = $porItem($entrega->lineas->where('resultado', EntregaLinea::DEVUELTO));

        $fila = fn ($i, $cant) => [
            'id' => $i->id, 'nombre' => $nombre($i), 'variante' => $i->variante_texto, 'cantidad' => $cant,
        ];

        if ($entrega->lineas->isEmpty()) {
            $entregados = $orden->items->filter->estaVivo()->map(fn ($i) => $fila($i, (int) $i->cantidad))->values();
            return [$entregados, collect(), collect()];
        }

        $entregados = $orden->items->filter(fn ($i) => ($seQuedo[$i->id] ?? 0) > 0)
            ->map(fn ($i) => $fila($i, $seQuedo[$i->id]))->values();
        $devueltos  = $orden->items->filter(fn ($i) => ($volvio[$i->id] ?? 0) > 0)
            ->map(fn ($i) => $fila($i, $volvio[$i->id]))->values();

        // Lo pendiente se mira contra lo que falta HOY: si esta acta es de una
        // entrega vieja y después se entregó el resto, ya no hay pendientes.
        // Si la entrega está cerrada, lo que llevó ya está descontado de
        // `pendienteEntregar`, así que se pasa una lista vacía como "va ahora".
        $pendientes = $this->pendientesTras($orden, collect());

        return [$entregados, $devueltos, $pendientes];
    }

    /**
     * PATCH /api/despacho/mis-entregas/{despachoItemId}/entregar
     * Marca como entregado — requiere fotos + pago previos.
     *
     * Lo que pasa de verdad (stock, producción, estado de la orden) vive en
     * EntregaService: es la misma puerta por la que sale el reloj que el
     * cliente se lleva del mostrador y el mueble que lleva el conductor.
     */
    public function entregar(Request $request, int $despachoItemId)
    {
        $usuario = $request->user();

        $item = DespachoItem::with([
            'despacho.conductor:id,nombre',
            'despacho.entregadoPor:id,nombre',
            'orden.cliente:id,nombre',
        ])->findOrFail($despachoItemId);

        if (! $this->puedeOperarEntrega($item, $usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }
        if (in_array($item->estado, ['entregado', 'devuelto'], true)) {
            return response()->json(['message' => 'Ya fue entregada.'], 422);
        }
        if (! $item->puedeEntregar()) {
            return response()->json([
                'message' => 'Debes registrar el pago y subir ambas fotos antes de marcar como entregado.',
            ], 422);
        }

        // Conductor de ruta, o quien la abrió si fue entrega directa.
        $esDirecta      = $item->despacho->esDirecta();
        $quienEntregaId = $item->despacho->conductor_id ?? $item->despacho->entregado_por_id ?? $usuario->id;
        $quienEntrega   = $item->despacho->quienEntrega() ?? $usuario->nombre;
        $etiquetaCanal  = $esDirecta ? 'entrega directa' : 'conductor';

        FleteDeViaje::cobrar($item, $usuario);
        $resultado = EntregaService::entregar($item, (int) $quienEntregaId, $etiquetaCanal);

        $item->refresh()->load('orden.cliente:id,nombre', 'orden.items', 'lineas');
        $orden   = $item->orden;
        $entrega = $orden->resumenEntrega();
        $parcial = $entrega['parcial'];
        $item->orden->entrega = $entrega;

        $queSeEntrego = $parcial
            ? " ({$entrega['entregados']} de {$entrega['total']} productos; falta el resto)"
            : '';

        event(new OrdenEntregada(
            $item->orden_id,
            $orden->cliente->nombre,
            $quienEntrega,
            $orden->referencia,
        ));

        NotificacionService::crear(
            'entregado',
            ($parcial ? 'Entrega parcial' : 'Orden entregada') . ($esDirecta ? '' : ' por conductor'),
            "Orden {$orden->referencia} de {$orden->cliente->nombre}: "
                . ($parcial ? 'se entregó parte' : 'fue entregada') . " por {$quienEntrega}{$queSeEntrego}",
            ['orden_id' => $item->orden_id],
        );

        // Facturar cuando el cliente ya tiene todo: una entrega parcial no
        // cierra la venta. Tampoco la que solo le devuelve el mueble arreglado
        // por garantía: esa venta ya se facturó la primera vez. Si hubo un
        // cambio por otro producto con diferencia de valor, sí hay algo que
        // revisar en la factura, y se avisa así.
        $garantias = ! empty($resultado['garantias'])
            ? \App\Models\Garantia::whereIn('id', $resultado['garantias'])->get()
            : collect();
        $difGarantia = (float) $garantias->sum('diferencia_valor');
        if ($garantias->isNotEmpty() && abs($difGarantia) >= 0.01) {
            foreach (Usuario::facturadoresDe($orden->tienda_id)->get() as $vendedor) {
                NotificacionService::crear(
                    'facturar',
                    'Cambio por garantía: revisar la factura',
                    "Orden {$orden->referencia} de {$orden->cliente->nombre}: se entregó un cambio por garantía con diferencia de $"
                        . number_format($difGarantia, 0, ',', '.') . '.',
                    ['orden_id' => $item->orden_id],
                    $vendedor->id,
                );
            }
        }
        if (! $parcial && $resultado['estado_orden'] === 'entregado' && $garantias->isEmpty()) {
            $facturacionVendedores = Usuario::facturadoresDe($orden->tienda_id)->get();

            foreach ($facturacionVendedores as $vendedor) {
                NotificacionService::crear(
                    'facturar',
                    'Orden pendiente de facturación',
                    "Orden {$orden->referencia} de {$orden->cliente->nombre} fue entregada — pendiente de facturación",
                    // Con la facturación electrónica prendida, el aviso abre la
                    // revisión de la factura en vez del detalle de la orden.
                    ['orden_id' => $item->orden_id]
                        + (\App\Support\ReglasFacturacion::activo() ? ['factura_electronica' => true] : []),
                    $vendedor->id,
                );
            }
        }

        return response()->json($item);
    }

    private function subirCloudinary($file): string
    {
        $cloudName = config('services.cloudinary.cloud_name');
        $apiKey    = config('services.cloudinary.api_key');
        $apiSecret = config('services.cloudinary.api_secret');
        $timestamp = time();
        $folder    = 'decasa/entregas';

        // El comprobante y el anexo pueden llegar en PDF: va como "raw" y con
        // ".pdf" en el nombre, igual que en UploadController (la app sabe por
        // el enlace que es un PDF).
        $params = ['folder' => $folder, 'timestamp' => $timestamp];
        $esPdf  = strtolower((string) $file->guessExtension()) === 'pdf';
        if ($esPdf) {
            $params['public_id'] = Str::lower(Str::random(20)) . '.pdf';
        }
        ksort($params);
        $signature = sha1(collect($params)->map(fn ($v, $k) => "{$k}={$v}")->implode('&') . $apiSecret);

        $response = Http::attach(
            'file',
            file_get_contents($file->getRealPath()),
            $file->getClientOriginalName()
        )->post("https://api.cloudinary.com/v1_1/{$cloudName}/" . ($esPdf ? 'raw' : 'image') . '/upload', $params + [
            'api_key'   => $apiKey,
            'signature' => $signature,
        ]);

        if (! $response->ok()) {
            $detalle = $response->json('error.message') ?? $response->body();
            abort(502, "Error Cloudinary: {$detalle}");
        }

        return $response->json('secure_url');
    }
}
