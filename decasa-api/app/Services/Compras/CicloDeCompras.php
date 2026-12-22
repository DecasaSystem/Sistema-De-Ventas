<?php

namespace App\Services\Compras;

use App\Models\Compra;
use App\Models\CuentaPorPagar;
use App\Models\FacturaProveedorItem;
use App\Models\Material;
use App\Models\OrdenCompra;
use App\Models\OrdenCompraItem;
use App\Models\RecepcionCompra;
use App\Models\Usuario;
use App\Services\Costos\PrecioDeMaterial;
use App\Services\Finanzas\Cierres;
use App\Services\Finanzas\Periodo;
use App\Services\Materiales\MovimientoMaterial;
use App\Services\NotificacionService;
use App\Support\Esquema;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * El ciclo de compras (auditoría ERP, Fase 2, paso 2). Decisiones del usuario, 2026-12-22:
 *
 * - La lista de Compras de siempre es la SOLICITUD. Varias se pasan a una orden de compra; lo
 *   pequeño de contado se sigue marcando comprado directo (CompraController, como antes).
 * - La OC la aprueba un supervisor si su total pasa del tope (`compras_tope_aprobacion`, de
 *   fábrica $2.000.000); si no, sale de una. Si la hace un supervisor, queda aprobada por él.
 * - Lo recibido queda abierto hasta que llegue todo o alguien cierre la OC con motivo.
 * - Lo recibido entra a las existencias (solo los materiales que las llevan) por
 *   `MovimientoMaterial`, la única puerta: al precio de la factura si llegó con ella; si no, al de
 *   la OC, y cuando la factura llega después con otro precio se corrige el costo promedio
 *   (`MovimientoMaterial::ajusteDeCosto`).
 * - La factura del proveedor ES la cuenta por pagar de Finanzas (`CuentaPorPagar` con
 *   `orden_compra_id`): una sola, Finanzas la cuenta una vez y se paga allá. De contado = queda
 *   pagada ahí mismo con `CuentaPorPagar::registrarAbono`.
 * - El precio de la factura NO cambia las recetas solo: se pregunta en cada factura, como en
 *   Compras, y solo quien maneja Costos (`compras.precio_en_recetas`).
 * - Si la factura no cuadra con la OC o con lo recibido (precio o cantidad), se avisa y se pide
 *   confirmar (`DiferenciasEnFactura`); no se frena del todo: el proveedor manda lo que manda.
 */
class CicloDeCompras
{
    public const CLAVE_TOPE       = 'compras_tope_aprobacion';
    public const TOPE_DE_FABRICA  = 2_000_000;
    /** La categoría de Finanzas de las facturas de compras (de las de fábrica). */
    public const CATEGORIA_GASTO  = 'Insumos de taller';

    // ── Ajustes ───────────────────────────────────────────────────────────

    public static function tope(): float
    {
        $v = Esquema::tabla('configuracion')
            ? DB::table('configuracion')->where('clave', self::CLAVE_TOPE)->value('valor') : null;

        return $v !== null && is_numeric($v) ? (float) $v : (float) self::TOPE_DE_FABRICA;
    }

    public static function guardarTope(float $tope): void
    {
        DB::table('configuracion')->updateOrInsert(['clave' => self::CLAVE_TOPE], ['valor' => (string) round(max(0, $tope))]);
    }

    // ── Orden de compra ───────────────────────────────────────────────────

    /**
     * @param array{proveedor_id?: ?int, proveedor_nombre?: ?string, fecha_entrega?: ?string,
     *              dias_credito?: ?int, notas?: ?string,
     *              items: array<int, array{material_id?: ?int, compra_id?: ?int, descripcion?: ?string, unidad?: ?string, cantidad: float, precio: float}>} $data
     */
    public static function crear(array $data, Usuario $u): OrdenCompra
    {
        $oc = DB::transaction(function () use ($data, $u) {
            $numero = (int) DB::table('ordenes_compra')->lockForUpdate()->max('numero') + 1;
            $renglones = self::armarRenglones($data['items']);
            $total = round(array_sum(array_map(fn ($r) => $r['cantidad'] * $r['precio'], $renglones)), 2);

            $proveedorNombre = $data['proveedor_nombre'] ?? null;
            if (! empty($data['proveedor_id'])) {
                $proveedorNombre = DB::table('proveedores')->where('id', $data['proveedor_id'])->value('nombre') ?? $proveedorNombre;
            }
            $diasCredito = $data['dias_credito'] ?? (! empty($data['proveedor_id']) && Esquema::columna('proveedores', 'dias_credito')
                ? DB::table('proveedores')->where('id', $data['proveedor_id'])->value('dias_credito') : null);

            $necesitaAprobacion = $total > self::tope() && ! $u->puede('compras.aprobar');

            $oc = OrdenCompra::create([
                'numero'           => $numero,
                'proveedor_id'     => $data['proveedor_id'] ?? null,
                'proveedor_nombre' => $proveedorNombre,
                'estado'           => $necesitaAprobacion ? OrdenCompra::POR_APROBAR : OrdenCompra::APROBADA,
                'fecha_entrega'    => $data['fecha_entrega'] ?? null,
                'dias_credito'     => $diasCredito,
                'total'            => $total,
                'notas'            => $data['notas'] ?? null,
                'creada_por'       => $u->id,
                'aprobada_por'     => $necesitaAprobacion ? null : $u->id,
                'aprobada_at'      => $necesitaAprobacion ? null : now(),
            ]);

            foreach ($renglones as $r) {
                $oc->items()->create($r);
            }

            // Las solicitudes de la lista quedan amarradas a la OC (ya no se compran sueltas).
            $solicitudes = array_values(array_filter(array_column($renglones, 'compra_id')));
            if ($solicitudes) {
                $ocupadas = Compra::whereIn('id', $solicitudes)
                    ->where(fn ($q) => $q->where('estado', '!=', 'pendiente')->orWhereNotNull('orden_compra_id'))->exists();
                if ($ocupadas) {
                    throw ValidationException::withMessages(['items' => ['Una de las solicitudes ya se compró o ya está en otra orden de compra.']]);
                }
                Compra::whereIn('id', $solicitudes)->update(['orden_compra_id' => $oc->id]);
            }

            return $oc;
        });

        if ($oc->estado === OrdenCompra::POR_APROBAR) {
            self::avisar('compra_por_aprobar', "{$oc->referencia()} espera aprobación",
                "{$u->nombre} armó una orden de compra a " . ($oc->nombreProveedor() ?? 'un proveedor') . ' por ' . self::pesos((float) $oc->total) . '.',
                $oc, null, true);
        }

        return $oc;
    }

    /** Los renglones validados: con material del catálogo toma su nombre y unidad si no vienen. */
    private static function armarRenglones(array $items): array
    {
        if (! $items) throw ValidationException::withMessages(['items' => ['Agrega al menos un material o producto.']]);

        $materiales = Material::whereIn('id', array_filter(array_column($items, 'material_id')))->get()->keyBy('id');
        $out = [];
        foreach ($items as $i => $it) {
            $mat = ! empty($it['material_id']) ? $materiales->get($it['material_id']) : null;
            $descripcion = trim((string) ($it['descripcion'] ?? '')) ?: ($mat?->nombre ?? '');
            if ($descripcion === '') {
                throw ValidationException::withMessages(["items.$i.descripcion" => ['Escribe qué se compra o escoge el material.']]);
            }
            $cantidad = round((float) ($it['cantidad'] ?? 0), 4);
            if ($cantidad <= 0) {
                throw ValidationException::withMessages(["items.$i.cantidad" => ["Falta cuánto de {$descripcion}."]]);
            }
            $out[] = [
                'material_id' => $mat?->id,
                'compra_id'   => $it['compra_id'] ?? null,
                'descripcion' => mb_substr($descripcion, 0, 150),
                'unidad'      => mb_substr((string) ($it['unidad'] ?? $mat?->unidad ?? ''), 0, 30) ?: null,
                'cantidad'    => $cantidad,
                'precio'      => round(max(0, (float) ($it['precio'] ?? 0)), 2),
            ];
        }

        return $out;
    }

    public static function aprobar(OrdenCompra $oc, Usuario $u): OrdenCompra
    {
        if ($oc->estado !== OrdenCompra::POR_APROBAR) {
            throw ValidationException::withMessages(['estado' => ['Esta orden de compra no está esperando aprobación.']]);
        }
        $oc->update(['estado' => OrdenCompra::APROBADA, 'aprobada_por' => $u->id, 'aprobada_at' => now()]);
        self::avisar('compra_aprobada', "{$oc->referencia()} aprobada", "{$u->nombre} aprobó la orden de compra a {$oc->nombreProveedor()}. Ya se le puede mandar al proveedor.", $oc, $oc->creada_por);

        return $oc;
    }

    /** No se aprueba: queda anulada con el motivo y las solicitudes vuelven a la lista. */
    public static function rechazar(OrdenCompra $oc, string $motivo, Usuario $u): OrdenCompra
    {
        if ($oc->estado !== OrdenCompra::POR_APROBAR) {
            throw ValidationException::withMessages(['estado' => ['Esta orden de compra no está esperando aprobación.']]);
        }
        self::anularSinMirar($oc, $motivo, $u);
        self::avisar('compra_aprobada', "{$oc->referencia()} no se aprobó", "{$u->nombre}: {$motivo}", $oc, $oc->creada_por);

        return $oc;
    }

    /** Anular: solo si no ha llegado nada ni hay facturas. Las solicitudes vuelven a la lista. */
    public static function anular(OrdenCompra $oc, string $motivo, Usuario $u): OrdenCompra
    {
        if (! $oc->estaAbierta()) {
            throw ValidationException::withMessages(['estado' => ['Esta orden de compra ya está cerrada.']]);
        }
        if ($oc->items()->where('cantidad_recibida', '>', 0)->exists() || self::facturasVivas($oc)->exists()) {
            throw ValidationException::withMessages(['estado' => ['Ya llegó algo o ya tiene factura: ciérrala con lo que llegó.']]);
        }
        self::anularSinMirar($oc, $motivo, $u);

        return $oc;
    }

    private static function anularSinMirar(OrdenCompra $oc, string $motivo, Usuario $u): void
    {
        DB::transaction(function () use ($oc, $motivo, $u) {
            $oc->update(['estado' => OrdenCompra::ANULADA, 'motivo_cierre' => mb_substr($motivo, 0, 200), 'cerrada_por' => $u->id, 'cerrada_at' => now()]);
            Compra::where('orden_compra_id', $oc->id)->where('estado', 'pendiente')->update(['orden_compra_id' => null]);
        });
    }

    /** Lo que falta ya no va a llegar: se cierra con lo recibido. */
    public static function cerrar(OrdenCompra $oc, string $motivo, Usuario $u): OrdenCompra
    {
        if (! in_array($oc->estado, [OrdenCompra::APROBADA, OrdenCompra::PARCIAL], true)) {
            throw ValidationException::withMessages(['estado' => ['Solo se cierra una orden de compra aprobada que espera mercancía.']]);
        }
        if (! $oc->items()->where('cantidad_recibida', '>', 0)->exists()) {
            throw ValidationException::withMessages(['estado' => ['No ha llegado nada: anúlala en vez de cerrarla.']]);
        }
        DB::transaction(function () use ($oc, $motivo, $u) {
            $oc->update(['estado' => OrdenCompra::CERRADA, 'motivo_cierre' => mb_substr($motivo, 0, 200), 'cerrada_por' => $u->id, 'cerrada_at' => now()]);
            self::terminarSolicitudes($oc, $u);
        });

        return $oc;
    }

    public static function marcarEnviada(OrdenCompra $oc): OrdenCompra
    {
        if ($oc->estado === OrdenCompra::POR_APROBAR) {
            throw ValidationException::withMessages(['estado' => ['Falta que un supervisor la apruebe.']]);
        }
        if (! $oc->enviada_at) $oc->update(['enviada_at' => now()]);

        return $oc;
    }

    // ── Recepción ─────────────────────────────────────────────────────────

    /**
     * Llegó mercancía. $renglones = [{orden_compra_item_id, cantidad}]. Si llegó con la factura,
     * $factura trae sus datos y los precios de cada renglón (ver registrarFactura): primero se
     * registra la factura y lo recibido entra a ese precio.
     */
    public static function recibir(OrdenCompra $oc, array $renglones, array $datos, ?array $factura, Usuario $u): RecepcionCompra
    {
        if (! in_array($oc->estado, [OrdenCompra::APROBADA, OrdenCompra::PARCIAL], true)) {
            throw ValidationException::withMessages(['estado' => [$oc->estado === OrdenCompra::POR_APROBAR
                ? 'Falta que un supervisor apruebe esta orden de compra.' : 'Esta orden de compra ya no espera mercancía.']]);
        }
        $renglones = array_values(array_filter($renglones, fn ($r) => (float) ($r['cantidad'] ?? 0) > 0));
        if (! $renglones) throw ValidationException::withMessages(['items' => ['Escribe cuánto llegó de al menos un renglón.']]);

        $recepcion = DB::transaction(function () use ($oc, $renglones, $datos, $factura, $u) {
            $items = $oc->items()->lockForUpdate()->get()->keyBy('id');
            foreach ($renglones as $r) {
                if (! $items->has($r['orden_compra_item_id'])) {
                    throw ValidationException::withMessages(['items' => ['Un renglón no es de esta orden de compra.']]);
                }
            }

            $cpp = null;
            if ($factura) {
                $factura['items'] = array_map(fn ($r) => [
                    'orden_compra_item_id' => $r['orden_compra_item_id'],
                    'cantidad'             => $r['cantidad'],
                    'precio'               => $factura['precios'][$r['orden_compra_item_id']] ?? $items[$r['orden_compra_item_id']]->precio,
                ], $renglones);
                $cpp = self::registrarFactura($oc, $factura, $u, conLaMercancia: true);
                $items = $oc->items()->get()->keyBy('id');
            }

            $recepcion = RecepcionCompra::create([
                'orden_compra_id'     => $oc->id,
                'fecha'               => $datos['fecha'] ?? Periodo::hoy()->toDateString(),
                'cuenta_por_pagar_id' => $cpp?->id,
                'fotos'               => $datos['fotos'] ?? null,
                'notas'               => $datos['notas'] ?? null,
                'recibida_por'        => $u->id,
            ]);

            $conExistencias = Esquema::columna('materiales', 'lleva_existencias')
                ? Material::whereIn('id', $items->pluck('material_id')->filter())->where('lleva_existencias', true)->pluck('id')->flip()
                : collect();

            foreach ($renglones as $r) {
                /** @var OrdenCompraItem $item */
                $item = $items[$r['orden_compra_item_id']];
                $cant = round((float) $r['cantidad'], 4);

                // A qué costo entra: la factura que vino con la mercancía; si ya se había facturado
                // de antemano lo que llega, ese precio; si no, el pactado (la factura corrige después).
                $costo = (float) $item->precio;
                if ($factura) {
                    $costo = (float) $item->precio_facturado;
                } elseif ((float) $item->cantidad_facturada > (float) $item->cantidad_recibida && $item->precio_facturado !== null) {
                    $costo = (float) $item->precio_facturado;
                }

                $movId = null;
                if ($item->material_id && $conExistencias->has($item->material_id)) {
                    $mov = MovimientoMaterial::entrada($item->material_id, $cant, $costo,
                        "Recibido {$oc->referencia()}" . ($oc->nombreProveedor() ? ' · ' . $oc->nombreProveedor() : ''),
                        ['recepcion_compra_id' => $recepcion->id]);
                    $movId = $mov['id'];
                }

                $recepcion->items()->create([
                    'orden_compra_item_id'   => $item->id,
                    'cantidad'               => $cant,
                    'costo_unitario'         => $costo,
                    'material_movimiento_id' => $movId,
                ]);
                $item->update(['cantidad_recibida' => round((float) $item->cantidad_recibida + $cant, 4)]);
            }

            $completa = $oc->items()->get()->every(fn (OrdenCompraItem $i) => $i->falta() <= 0.00005);
            $oc->update(['estado' => $completa ? OrdenCompra::RECIBIDA : OrdenCompra::PARCIAL]);
            if ($completa) self::terminarSolicitudes($oc, $u);

            return $recepcion;
        });

        if ($oc->creada_por && $oc->creada_por !== $u->id) {
            self::avisar('compra_recibida', "Llegó mercancía de {$oc->referencia()}",
                "{$u->nombre} recibió " . ($oc->estado === OrdenCompra::RECIBIDA ? 'todo lo' : 'una parte de lo') . " que se le pidió a {$oc->nombreProveedor()}.",
                $oc, $oc->creada_por);
        }

        return $recepcion;
    }

    // ── Factura del proveedor (= cuenta por pagar de Finanzas) ─────────────

    /**
     * @param array{numero_factura?: ?string, fecha_factura: string, fecha_vencimiento?: ?string,
     *              items: array<int, array{orden_compra_item_id: int, cantidad: float, precio: float}>,
     *              comprobante_fotos?: ?array, notas?: ?string, de_contado?: bool, metodo_pago?: ?string,
     *              actualizar_precios?: array<int>, confirmar_diferencias?: bool} $data
     * @param bool $conLaMercancia  la factura vino con lo que se está recibiendo (desde recibir())
     */
    public static function registrarFactura(OrdenCompra $oc, array $data, Usuario $u, bool $conLaMercancia = false): CuentaPorPagar
    {
        if (in_array($oc->estado, [OrdenCompra::POR_APROBAR, OrdenCompra::ANULADA], true)) {
            throw ValidationException::withMessages(['estado' => ['Esta orden de compra no está aprobada.']]);
        }
        $fecha = Carbon::parse($data['fecha_factura'])->toDateString();
        Cierres::exigirAbierto(Periodo::mesDe($fecha));

        $renglones = array_values(array_filter($data['items'] ?? [], fn ($r) => (float) ($r['cantidad'] ?? 0) > 0));
        if (! $renglones) throw ValidationException::withMessages(['items' => ['Escribe cuánto cobra la factura de al menos un renglón.']]);

        $items = $oc->items()->get()->keyBy('id');
        foreach ($renglones as $r) {
            if (! $items->has($r['orden_compra_item_id'] ?? null)) {
                throw ValidationException::withMessages(['items' => ['Un renglón no es de esta orden de compra.']]);
            }
        }

        $avisos = self::diferencias($items, $renglones, $conLaMercancia);
        if ($avisos && empty($data['confirmar_diferencias'])) throw new DiferenciasEnFactura($avisos);

        $paraRecetas = array_map('intval', $data['actualizar_precios'] ?? []);
        if ($paraRecetas && ! $u->puede('compras.precio_en_recetas')) {
            throw ValidationException::withMessages(['actualizar_precios' => ['Solo quien maneja Costos puede poner el precio en las recetas.']]);
        }

        $vence = ! empty($data['fecha_vencimiento'])
            ? Carbon::parse($data['fecha_vencimiento'])->toDateString()
            : Carbon::parse($fecha)->addDays(! empty($data['de_contado']) ? 0 : (int) ($oc->dias_credito ?? 0))->toDateString();
        if ($vence < $fecha) throw ValidationException::withMessages(['fecha_vencimiento' => ['El vencimiento no puede ser antes de la factura.']]);

        return DB::transaction(function () use ($oc, $data, $u, $renglones, $items, $fecha, $vence, $paraRecetas, $conLaMercancia) {
            $monto = round(array_sum(array_map(fn ($r) => (float) $r['cantidad'] * (float) $r['precio'], $renglones)), 2);

            $cpp = CuentaPorPagar::create([
                'proveedor_id'       => $oc->proveedor_id,
                'proveedor_nombre'   => $oc->proveedor_id ? null : $oc->proveedor_nombre,
                'orden_compra_id'    => $oc->id,
                'concepto'           => mb_substr($oc->referencia() . ' · ' . ($oc->nombreProveedor() ?? 'Proveedor'), 0, 160),
                'numero_factura'     => $data['numero_factura'] ?? null,
                'categoria_gasto_id' => self::categoriaGasto(),
                'monto'              => $monto,
                'fecha_factura'      => $fecha,
                'fecha_vencimiento'  => $vence,
                'estado'             => 'pendiente',
                'comprobante_fotos'  => $data['comprobante_fotos'] ?? null,
                'notas'              => $data['notas'] ?? null,
                'registrado_por'     => $u->id,
            ]);

            $conExistencias = Esquema::columna('materiales', 'lleva_existencias')
                ? Material::whereIn('id', $items->pluck('material_id')->filter())->where('lleva_existencias', true)->pluck('id')->flip()
                : collect();

            foreach ($renglones as $r) {
                /** @var OrdenCompraItem $item */
                $item   = $items[$r['orden_compra_item_id']];
                $cant   = round((float) $r['cantidad'], 4);
                $precio = round((float) $r['precio'], 2);

                FacturaProveedorItem::create([
                    'cuenta_por_pagar_id'  => $cpp->id,
                    'orden_compra_item_id' => $item->id,
                    'material_id'          => $item->material_id,
                    'cantidad'             => $cant,
                    'precio'               => $precio,
                ]);

                // Lo que ya había llegado sin factura entró al precio de la OC: se corrige el promedio.
                if (! $conLaMercancia && $item->material_id && $conExistencias->has($item->material_id)) {
                    $sinFactura = max(0, (float) $item->cantidad_recibida - (float) $item->cantidad_facturada);
                    MovimientoMaterial::ajusteDeCosto($item->material_id, min($cant, $sinFactura), $precio - (float) $item->precio,
                        'Factura ' . ($cpp->numero_factura ?: '') . " de {$oc->referencia()}: otro precio que el de la orden",
                        ['cuenta_por_pagar_id' => $cpp->id]);
                }

                $item->update([
                    'cantidad_facturada' => round((float) $item->cantidad_facturada + $cant, 4),
                    'precio_facturado'   => $precio,
                ]);

                if ($item->material_id && in_array($item->id, $paraRecetas, true)) {
                    $material = Material::find($item->material_id);
                    if ($material) PrecioDeMaterial::aplicar($material, ['precio_unitario' => $precio], $u->id, 'factura de ' . $oc->referencia());
                }
            }

            if (! empty($data['de_contado']) && $monto > 0) {
                $cpp->registrarAbono($monto, $fecha, $data['metodo_pago'] ?? 'efectivo', $data['comprobante_fotos'] ?? null, $u->id);
            }

            return $cpp->fresh();
        });
    }

    /**
     * Anular una factura de una OC (desde Finanzas → Por pagar): se le quita a la OC lo facturado
     * y, si había corregido el costo promedio, se devuelve la corrección.
     */
    public static function anularFactura(CuentaPorPagar $cpp, Usuario $u): void
    {
        DB::transaction(function () use ($cpp) {
            foreach ($cpp->renglones()->with('item')->get() as $r) {
                $item = $r->item;
                if ($item) $item->update(['cantidad_facturada' => max(0, round((float) $item->cantidad_facturada - (float) $r->cantidad, 4))]);
            }
            if (Esquema::columna('material_movimientos', 'cuenta_por_pagar_id')) {
                $ajustes = DB::table('material_movimientos')->where('cuenta_por_pagar_id', $cpp->id)->where('tipo', 'ajuste_costo')->get();
                foreach ($ajustes as $a) {
                    MovimientoMaterial::deshacerAjusteDeCosto($a, 'Se anuló la factura ' . ($cpp->numero_factura ?: '#' . $cpp->id), ['cuenta_por_pagar_id' => $cpp->id]);
                }
            }
        });
    }

    /**
     * Lo que no cuadra entre la factura nueva, la OC y lo recibido (three-way match).
     * Tolerancia de precio: medio peso o 0,5 % (redondeos del proveedor).
     *
     * @return array<int, array{item_id: int, descripcion: string, tipo: string, texto: string}>
     */
    public static function diferencias($items, array $renglones, bool $conLaMercancia): array
    {
        $avisos = [];
        foreach ($renglones as $r) {
            $item = $items[$r['orden_compra_item_id']];
            $cant = (float) $r['cantidad'];
            $precio = (float) $r['precio'];
            $pactado = (float) $item->precio;
            $u = $item->unidad ?: 'und';

            if ($pactado > 0 && abs($precio - $pactado) > max(0.5, $pactado * 0.005)) {
                $pct = round(($precio / $pactado - 1) * 100, 1);
                $avisos[] = ['item_id' => $item->id, 'descripcion' => $item->descripcion, 'tipo' => 'precio',
                    'texto' => "La orden dice " . self::pesos($pactado) . " y la factura " . self::pesos($precio) . " por {$u} (" . ($pct > 0 ? '+' : '') . str_replace('.', ',', (string) $pct) . ' %).'];
            }
            $facturado = (float) $item->cantidad_facturada + $cant;
            $recibido  = (float) $item->cantidad_recibida + ($conLaMercancia ? $cant : 0);
            if ($facturado > (float) $item->cantidad + 0.00005) {
                $avisos[] = ['item_id' => $item->id, 'descripcion' => $item->descripcion, 'tipo' => 'cantidad',
                    'texto' => 'Cobra ' . self::num($facturado) . " {$u} y se pidieron " . self::num((float) $item->cantidad) . '.'];
            } elseif ($facturado > $recibido + 0.00005) {
                $avisos[] = ['item_id' => $item->id, 'descripcion' => $item->descripcion, 'tipo' => 'cantidad',
                    'texto' => 'Cobra ' . self::num($facturado) . " {$u} y han llegado " . self::num($recibido) . '.'];
            }
        }

        return $avisos;
    }

    /** Cómo va cada renglón de la OC: pedido, recibido, facturado, y lo que no cuadra hoy. */
    public static function cuadre(OrdenCompra $oc): array
    {
        $avisos = [];
        foreach ($oc->items as $i) {
            $u = $i->unidad ?: 'und';
            if ($i->precio_facturado !== null && (float) $i->precio > 0
                && abs((float) $i->precio_facturado - (float) $i->precio) > max(0.5, (float) $i->precio * 0.005)) {
                $avisos[] = ['item_id' => $i->id, 'descripcion' => $i->descripcion, 'tipo' => 'precio',
                    'texto' => 'Facturado a ' . self::pesos((float) $i->precio_facturado) . ' y pactado a ' . self::pesos((float) $i->precio) . " por {$u}."];
            }
            if ((float) $i->cantidad_facturada > (float) $i->cantidad_recibida + 0.00005) {
                $avisos[] = ['item_id' => $i->id, 'descripcion' => $i->descripcion, 'tipo' => 'cantidad',
                    'texto' => 'Facturado ' . self::num((float) $i->cantidad_facturada) . " {$u} y han llegado " . self::num((float) $i->cantidad_recibida) . '.'];
            } elseif ((float) $i->cantidad_recibida > (float) $i->cantidad + 0.00005) {
                $avisos[] = ['item_id' => $i->id, 'descripcion' => $i->descripcion, 'tipo' => 'cantidad',
                    'texto' => 'Llegaron ' . self::num((float) $i->cantidad_recibida) . " {$u} y se pidieron " . self::num((float) $i->cantidad) . '.'];
            }
        }
        if (! $oc->estaAbierta() && $oc->estado !== OrdenCompra::ANULADA) {
            $sinFactura = $oc->items->filter(fn ($i) => (float) $i->cantidad_recibida > (float) $i->cantidad_facturada + 0.00005);
            foreach ($sinFactura as $i) {
                $avisos[] = ['item_id' => $i->id, 'descripcion' => $i->descripcion, 'tipo' => 'factura',
                    'texto' => 'Llegaron ' . self::num((float) $i->cantidad_recibida) . ' ' . ($i->unidad ?: 'und') . ' y falta la factura de ' . self::num((float) $i->cantidad_recibida - (float) $i->cantidad_facturada) . '.'];
            }
        }

        return $avisos;
    }

    // ── Historial y evaluación ────────────────────────────────────────────

    /** El precio al que se ha comprado un material, factura por factura (lo más nuevo primero). */
    public static function preciosDeMaterial(int $materialId, int $limite = 40): array
    {
        return DB::table('factura_proveedor_items as fi')
            ->join('cuentas_por_pagar as c', 'c.id', '=', 'fi.cuenta_por_pagar_id')
            ->leftJoin('proveedores as p', 'p.id', '=', 'c.proveedor_id')
            ->leftJoin('ordenes_compra as oc', 'oc.id', '=', 'c.orden_compra_id')
            ->where('fi.material_id', $materialId)->where('c.estado', '!=', 'anulada')
            ->orderByDesc('c.fecha_factura')->orderByDesc('fi.id')->limit($limite)
            ->get(['c.fecha_factura', 'c.numero_factura', 'fi.cantidad', 'fi.precio', 'oc.numero as oc_numero',
                   DB::raw('COALESCE(p.nombre, c.proveedor_nombre) as proveedor')])
            ->map(fn ($r) => [
                'fecha'     => Carbon::parse($r->fecha_factura)->toDateString(),
                'proveedor' => $r->proveedor,
                'factura'   => $r->numero_factura,
                'oc'        => $r->oc_numero ? 'OC-' . $r->oc_numero : null,
                'cantidad'  => (float) $r->cantidad,
                'precio'    => (float) $r->precio,
            ])->all();
    }

    /**
     * Cómo cumple cada proveedor (últimos 12 meses):
     * - a tiempo: de las OC con fecha de entrega que ya llegaron (o se cerraron), cuántas llegaron
     *   completas a más tardar ese día; las abiertas que ya se pasaron cuentan como tarde;
     * - precio: en promedio, cuánto se alejó la factura del precio pactado;
     * - subidas: cuánto cambió su precio de cada material entre la primera y la última factura.
     */
    public static function evaluacionProveedores(): array
    {
        $desde = Periodo::hoy()->subMonths(12)->toDateString();
        $hoy   = Periodo::hoy()->toDateString();

        $ocs = OrdenCompra::with(['items', 'recepciones'])
            ->where('estado', '!=', OrdenCompra::ANULADA)->where('created_at', '>=', $desde)->get();

        $por = [];
        foreach ($ocs as $oc) {
            $clave = $oc->proveedor_id ? 'p' . $oc->proveedor_id : 'n' . mb_strtolower((string) $oc->proveedor_nombre);
            $p = &$por[$clave];
            $p ??= ['proveedor_id' => $oc->proveedor_id, 'proveedor' => $oc->nombreProveedor() ?? 'Sin proveedor',
                    'ordenes' => 0, 'comprado' => 0.0, 'con_fecha' => 0, 'a_tiempo' => 0, 'tarde' => 0, 'abiertas' => 0,
                    'dias_tarde' => [], 'difs_precio' => [], 'subidas' => []];
            $p['ordenes']++;
            $p['comprado'] += (float) $oc->total;
            if ($oc->estaAbierta()) $p['abiertas']++;

            if ($oc->fecha_entrega) {
                $limite = $oc->fecha_entrega->toDateString();
                $llegoTodo = in_array($oc->estado, [OrdenCompra::RECIBIDA, OrdenCompra::CERRADA], true);
                $ultima = $oc->recepciones->max(fn ($r) => $r->fecha->toDateString());
                if ($llegoTodo && $ultima) {
                    $p['con_fecha']++;
                    if ($ultima <= $limite) {
                        $p['a_tiempo']++;
                    } else {
                        $p['tarde']++;
                        $p['dias_tarde'][] = (int) Carbon::parse($limite)->diffInDays(Carbon::parse($ultima), true);
                    }
                } elseif ($oc->estaAbierta() && $limite < $hoy) {
                    $p['con_fecha']++;
                    $p['tarde']++;
                    $p['dias_tarde'][] = (int) Carbon::parse($limite)->diffInDays(Carbon::parse($hoy), true);
                }
            }
            foreach ($oc->items as $i) {
                if ($i->precio_facturado !== null && (float) $i->precio > 0) {
                    $p['difs_precio'][] = ((float) $i->precio_facturado / (float) $i->precio - 1) * 100;
                }
            }
            unset($p);
        }

        // Cuánto subió cada material con ese proveedor (primera vs última factura del año).
        $lineas = DB::table('factura_proveedor_items as fi')
            ->join('cuentas_por_pagar as c', 'c.id', '=', 'fi.cuenta_por_pagar_id')
            ->whereNotNull('fi.material_id')->where('c.estado', '!=', 'anulada')
            ->whereDate('c.fecha_factura', '>=', $desde)
            ->orderBy('c.fecha_factura')->orderBy('fi.id')
            ->get(['c.proveedor_id', 'c.proveedor_nombre', 'fi.material_id', 'fi.precio']);
        $porMaterial = [];
        foreach ($lineas as $l) {
            $clave = $l->proveedor_id ? 'p' . $l->proveedor_id : 'n' . mb_strtolower((string) $l->proveedor_nombre);
            $porMaterial[$clave][$l->material_id][] = (float) $l->precio;
        }
        foreach ($porMaterial as $clave => $mats) {
            if (! isset($por[$clave])) continue;
            foreach ($mats as $precios) {
                if (count($precios) >= 2 && $precios[0] > 0) $por[$clave]['subidas'][] = (end($precios) / $precios[0] - 1) * 100;
            }
        }

        return collect($por)->map(function ($p) {
            $prom = fn (array $v) => $v ? round(array_sum($v) / count($v), 1) : null;

            return [
                'proveedor_id'      => $p['proveedor_id'],
                'proveedor'         => $p['proveedor'],
                'ordenes'           => $p['ordenes'],
                'abiertas'          => $p['abiertas'],
                'comprado'          => round($p['comprado']),
                'con_fecha'         => $p['con_fecha'],
                'a_tiempo'          => $p['a_tiempo'],
                'tarde'             => $p['tarde'],
                'pct_a_tiempo'      => $p['con_fecha'] ? (int) round($p['a_tiempo'] / $p['con_fecha'] * 100) : null,
                'dias_tarde_prom'   => $prom($p['dias_tarde']),
                'dif_precio_prom'   => $prom($p['difs_precio']),
                'variacion_precio'  => $prom($p['subidas']),
            ];
        })->sortByDesc('comprado')->values()->all();
    }

    // ── Ayudas ────────────────────────────────────────────────────────────

    /** Las solicitudes de la OC pasan a compradas (sin precio: la plata va por la factura). */
    private static function terminarSolicitudes(OrdenCompra $oc, Usuario $u): void
    {
        $ultima = $oc->recepciones()->max('fecha');
        Compra::where('orden_compra_id', $oc->id)->where('estado', 'pendiente')->update([
            'estado'            => 'comprado',
            'comprador_nombre'  => mb_substr((string) ($oc->nombreProveedor() ?? $oc->referencia()), 0, 120),
            'fecha_compra'      => $ultima ? Carbon::parse($ultima)->toDateString() : Periodo::hoy()->toDateString(),
            'registrado_por_id' => $u->id,
            'updated_at'        => now(),
        ]);
    }

    private static function facturasVivas(OrdenCompra $oc)
    {
        return CuentaPorPagar::where('orden_compra_id', $oc->id)->where('estado', '!=', 'anulada');
    }

    private static function categoriaGasto(): int
    {
        $id = DB::table('categorias_gasto')->where('nombre', self::CATEGORIA_GASTO)->value('id')
            ?? DB::table('categorias_gasto')->where('area', 'produccion')->orderBy('orden')->value('id')
            ?? DB::table('categorias_gasto')->orderBy('id')->value('id');
        if (! $id) throw ValidationException::withMessages(['categoria' => ['Falta crear las categorías de gasto en Finanzas.']]);

        return (int) $id;
    }

    private static function avisar(string $tipo, string $titulo, string $mensaje, OrdenCompra $oc, ?int $usuarioId, bool $aSupervisores = false): void
    {
        try {
            if ($aSupervisores) {
                // Usuario null = todos los supervisores.
                NotificacionService::crear($tipo, $titulo, $mensaje, ['orden_compra_id' => $oc->id], null, true);
            } elseif ($usuarioId) {
                NotificacionService::crear($tipo, $titulo, $mensaje, ['orden_compra_id' => $oc->id], $usuarioId);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function pesos(float $v): string
    {
        return '$' . number_format($v, 0, ',', '.');
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
    }
}
