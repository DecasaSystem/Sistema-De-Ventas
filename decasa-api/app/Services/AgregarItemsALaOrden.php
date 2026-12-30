<?php

namespace App\Services;

use App\Events\InventarioActualizado;
use App\Http\Controllers\OrdenController;
use App\Models\Inventario;
use App\Models\InventarioMovimiento;
use App\Models\InventarioVariante;
use App\Models\InventarioVarianteCombinacion;
use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\Produccion;
use App\Models\Producto;
use App\Models\ProductoVariante;
use App\Models\Usuario;
use App\Support\Esquema;
use App\Support\StockMedida;

/**
 * Agregar productos a una orden que ya existe, con todo lo que se puede decir
 * de un producto en Nueva orden: de inventario (tela, medida, otra tienda, en
 * juego), llevado a la fábrica, para fabricar, personalizado, diseño especial o
 * mueble único, con promoción, descuento, obsequio, bocetos y ficha.
 *
 * Lo usan Editar orden (y su atajo "Cambiar" en la tarjeta del producto) y el
 * cambio de algo ya entregado (CambioDeProducto). Antes cada uno tenía lo suyo y
 * el de lo entregado no dejaba personalizar ni decir casi nada del diseño
 * especial (usuario, 2026-12-17: "es como montar una nueva orden dentro de otra").
 *
 * No recalcula el total ni la comisión: eso lo hace quien llama. Va dentro de
 * la transacción de quien llama.
 */
class AgregarItemsALaOrden
{
    /** Las reglas de validación de la lista que llega en `$c`. */
    public static function reglas(string $c): array
    {
        return [
            $c                       => 'sometimes|nullable|array',
            "{$c}.*.producto_id"         => 'nullable|integer|exists:productos,id',
            "{$c}.*.variante_id"         => 'nullable|integer|exists:producto_variantes,id',
            "{$c}.*.combo_config_id"     => 'nullable|integer|exists:producto_variante_configs,id',
            "{$c}.*.variante_detalle"    => 'nullable|string|max:200',
            "{$c}.*.tienda_origen_id"    => 'nullable|integer|exists:tiendas,id',
            "{$c}.*.nombre_custom"       => "required_without:{$c}.*.producto_id|nullable|string|max:200",
            "{$c}.*.categoria_custom"    => 'nullable|string|max:100',
            "{$c}.*.cantidad"            => "required_with:{$c}|integer|min:1",
            "{$c}.*.precio_unitario"     => "required_with:{$c}|numeric|min:0",
            "{$c}.*.es_personalizado"    => 'nullable|boolean',
            "{$c}.*.fabricar_pedido"     => 'nullable|boolean',
            "{$c}.*.es_restauracion"     => 'nullable|boolean',
            "{$c}.*.retapizar"           => 'nullable|boolean',
            "{$c}.*.es_regalo"            => 'nullable|boolean',
            "{$c}.*.specs_personalizacion" => 'nullable|array',
            "{$c}.*.boceto_urls"         => 'nullable|array|max:10',
            "{$c}.*.boceto_urls.*"       => 'nullable|string|max:500',
            "{$c}.*.fecha_entrega_prom"  => 'sometimes|nullable|date',
            // Lo mismo que se puede decir de un producto en Nueva orden
            // (usuario, 2026-12-01: "es como si estuviera agregando un
            // producto desde cero"). Antes `producto_unico` se leía abajo pero
            // la validación lo quitaba, y lo demás no existía al editar.
            "{$c}.*.producto_unico"      => 'nullable|boolean',
            "{$c}.*.venta_juego"         => 'nullable|in:juego,pieza',
            "{$c}.*.tela_por_definir"    => 'nullable|boolean',
            "{$c}.*.promocion_id"        => 'nullable|integer',
            "{$c}.*.ficha_especial"      => 'nullable|array',
            // El descuento propio del producto, para mostrarlo (el precio ya
            // llega rebajado). Ver OrdenItem::descuentoDe.
            "{$c}.*.descuento_unitario"  => 'nullable|numeric|min:0',
            "{$c}.*.descuento_pct"       => 'nullable|numeric|min:0|max:100',
        ];
    }

    /**
     * Lo que no se puede agregar a una venta que ya existe, antes de mover nada.
     * Lo usan el cambio de algo entregado y el pedido de productos nuevos.
     */
    public static function revisar(Orden $orden, array $lista): void
    {
        $soloRestauracion = $lista ? $orden->esSoloRestauracion() : false;

        foreach ($lista as $i) {
            $nombre = trim((string) ($i['nombre_custom'] ?? ''))
                ?: (Producto::find($i['producto_id'] ?? 0)?->nombre ?? 'el producto nuevo');

            // Ventas y restauraciones van en órdenes separadas.
            if (! empty($i['es_restauracion']) && ! $soloRestauracion) {
                abort(422, "Esta orden es una venta: la restauración de \"{$nombre}\" va en una orden aparte.");
            }
            // Con $0 lo que se fabrica queda "esperando cotización" y la orden
            // se traba; un obsequio sí va en $0.
            $vaAlTaller = empty($i['producto_unico']) && (empty($i['producto_id']) || ! empty($i['es_personalizado']));
            if ($vaAlTaller && empty($i['es_regalo']) && (float) $i['precio_unitario'] <= 0) {
                abort(422, "Ponle precio a \"{$nombre}\": con $0 la orden quedaría esperando cotización.");
            }
        }
    }

    /**
     * @param array<int,array<string,mixed>> $items  validados con `reglas()`
     * @return array{items: OrdenItem[], cambios: array<int,array<string,mixed>>, origenes: array<int,string[]>}
     */
    public static function agregar(Orden $orden, array $items, Usuario $usuario, string $motivo): array
    {
        $creados  = [];
        $cambios  = [];
        $origenes = [];   // [tienda_origen_id => ["Nombre (cant)", ...]]

        // Las mismas reglas que al crear la orden (store): promoción de
        // la tienda de la venta, "tela por definir" según Ajustes.
        $promosNuevos = OrdenController::promocionesDeLaVenta($items, (int) $orden->tienda_id);
        // Sus líneas de antes ya cuentan en el cupo: estas se suman.
        OrdenController::validarPromocionesDeLaVenta($promosNuevos, $items, (int) $orden->tienda_id,
            ! in_array($orden->estado, \App\Models\Promocion::ESTADOS_SIN_CUPO, true));
        $pideTelaNuevos = \App\Support\AjustesSistema::pideTela();

        foreach ($items as $nuevoData) {
            $esCustom        = empty($nuevoData['producto_id']);                 // diseño especial (fuera de catálogo)
            $esUnico         = (bool) ($nuevoData['producto_unico'] ?? false) && $esCustom;   // ya hecho: ni stock ni taller
            $esPersonalizado = (bool) ($nuevoData['es_personalizado'] ?? false) || $esCustom;
            $fabricarPedido  = (bool) ($nuevoData['fabricar_pedido'] ?? false) && ! $esCustom;
            // De stock, pero se va a la fábrica a cambiarle la tela:
            // solo sobre un mueble de inventario, igual que al crear.
            $retapizar       = (bool) ($nuevoData['retapizar'] ?? false) && ! $esPersonalizado && ! $esUnico;
            $productoId      = $esCustom ? null : (int) $nuevoData['producto_id'];
            $varianteId      = $esCustom ? null : ($nuevoData['variante_id'] ?? null);
            $cantidad        = (int) $nuevoData['cantidad'];
            $precio          = (float) $nuevoData['precio_unitario'];
            $origenId        = (int) ($nuevoData['tienda_origen_id'] ?? $orden->tienda_id);

            $bocetos = array_values(array_filter($nuevoData['boceto_urls'] ?? []));

            $varianteDetalleNuevo = $esCustom ? null : OrdenItem::detalleDeVariante(
                $nuevoData['variante_detalle'] ?? null,
                $nuevoData['combo_config_id'] ?? null,
                $varianteId
            );
            $specsNuevo = $nuevoData['specs_personalizacion'] ?? null;
            if ($retapizar) {
                if ($falta = OrdenItem::faltaParaFabrica((array) $specsNuevo, 'el mueble')) {
                    abort(422, $falta);
                }
                [$varianteDetalleNuevo, $specsNuevo] = OrdenItem::armarRetapizado($varianteDetalleNuevo, (array) $specsNuevo);
            } elseif ($varianteId && ! $esPersonalizado) {
                // Como al crear: la tela elegida queda también en las
                // specs (el motivo de la reserva y el acta la leen).
                $v = ProductoVariante::find($varianteId);
                $specsNuevo = array_merge((array) $specsNuevo, [
                    'variante_marca' => $v?->marca_tela,
                    'variante_color' => $v?->nombre_color,
                ]);
            }

            // Producto que se vende en juego: la cantidad llega en piezas.
            $juegoNuevo = OrdenItem::datosDeJuego($nuevoData);
            if (is_string($juegoNuevo)) {
                abort(422, $juegoNuevo);
            }
            $comboNuevo = $esCustom ? null : ($nuevoData['combo_config_id'] ?? null);
            // Se sabe la medida, la tela se define después (como en Nueva orden).
            $telaPorDefinir = $pideTelaNuevos && ! empty($nuevoData['tela_por_definir'])
                && ! $varianteId && ! $esPersonalizado && ! $esUnico;

            // Solo los ítems de stock verifican y reservan inventario —
            // y no en un borrador, que no aparta nada hasta que se
            // confirma.
            if (! $esPersonalizado && ! $esUnico && $orden->estado !== 'borrador') {
                if ($varianteId) {
                    $invV       = InventarioVariante::where('variante_id', $varianteId)->where('tienda_id', $origenId)->lockForUpdate()->first();
                    $stockLibre = $invV ? ($invV->cantidad_disponible - $invV->cantidad_reservada) : 0;
                } else {
                    $inv        = Inventario::where('producto_id', $productoId)->where('tienda_id', $origenId)->lockForUpdate()->first();
                    $stockLibre = $inv ? ($inv->cantidad_disponible - $inv->cantidad_reservada) : 0;
                }
                if ($stockLibre < $cantidad) {
                    $nomProd = Producto::find($productoId)?->nombre ?? "Producto #{$productoId}";
                    abort(422, "Stock insuficiente para \"{$nomProd}\". Libre: {$stockLibre}, necesario: {$cantidad}.");
                }
                // La medida, aparte de la tela (ver StockMedida). Lo
                // que esta orden ya tenía sí cuenta: también la espera.
                if (! empty($nuevoData['combo_config_id'])) {
                    $libreMedida = StockMedida::libre((int) $nuevoData['combo_config_id'], (int) $origenId, null, true);
                    if ($libreMedida !== null && $libreMedida < $cantidad) {
                        abort(422, OrdenController::mensajeSinStock(
                            ['producto_id' => $productoId, 'cantidad' => $cantidad, 'combo_config_id' => $nuevoData['combo_config_id'],
                             'variante_id' => $varianteId, 'variante_detalle' => $nuevoData['variante_detalle'] ?? null],
                            null, $origenId, $libreMedida
                        ));
                    }
                }
            }

            $nuevoItem = OrdenItem::create([
                'orden_id'              => $orden->id,
                'producto_id'           => $productoId,
                'variante_id'           => $varianteId,
                // Agregar un ítem al editar tiene que guardar la variante
                // igual que al crear la orden: antes se perdía.
                'combo_config_id'       => $comboNuevo,
                'variante_detalle'      => $varianteDetalleNuevo,
                ...$juegoNuevo,
                'nombre_custom'         => $esCustom ? ($nuevoData['nombre_custom'] ?? null) : null,
                'categoria_custom'      => $esCustom ? ($nuevoData['categoria_custom'] ?? null) : null,
                'cantidad'              => $cantidad,
                'precio_unitario'       => $precio,
                ...OrdenItem::descuentoDe($nuevoData),
                'es_personalizado'      => $esPersonalizado,
                'fabricar_pedido'       => $fabricarPedido,
                'es_restauracion'       => (bool) ($nuevoData['es_restauracion'] ?? false),
                'producto_unico'        => $esUnico,
                'retapizar'             => $retapizar,
                'es_regalo'             => (bool) ($nuevoData['es_regalo'] ?? false),
                'tienda_origen_id'      => ($esPersonalizado || $esUnico) ? null : ($origenId !== (int) $orden->tienda_id ? $origenId : null),
                'specs_personalizacion' => $specsNuevo,
                'boceto_url'            => $bocetos[0] ?? null,
                'boceto_fotos'          => count($bocetos) > 1 ? $bocetos : null,
                'fecha_entrega_prom'    => $nuevoData['fecha_entrega_prom'] ?? null,
                ...(Esquema::columna('orden_items', 'tela_por_definir') ? ['tela_por_definir' => $telaPorDefinir] : []),
                // Con qué promoción salió el precio (ya viene rebajado).
                ...OrdenController::promocionDelItem($promosNuevos, $nuevoData, $varianteId, $comboNuevo),
                // La ficha que el cliente aprueba en la declaración.
                ...(($ficha = \App\Support\DeclaracionEspeciales::normalizarFicha($nuevoData['ficha_especial'] ?? null))
                    && Esquema::columna('orden_items', 'ficha_especial')
                    ? ['ficha_especial' => $ficha] : []),
            ]);

            // El cambio de tela entra al taller Y aparta stock (abajo,
            // por la rama de los de inventario). En un borrador la
            // producción la crea completarBorrador con lo demás.
            if ($retapizar && $orden->estado !== 'borrador') {
                Produccion::create([
                    'orden_item_id'    => $nuevoItem->id,
                    'fecha_inicio'     => \App\Services\RangoFechas::hoyTexto(),
                    'fecha_compromiso' => $nuevoData['fecha_entrega_prom'] ?? null,
                    'estado'           => 'pendiente',
                ]);
            }

            if ($esUnico) {
                // Ya está hecho y no sale de inventario: no hay stock
                // que reservar ni trabajo que mandar al taller.
            } elseif ($esPersonalizado) {
                // Ítem a producción: crear su registro (supervisor asigna fecha después).
                Produccion::create([
                    'orden_item_id'    => $nuevoItem->id,
                    'fecha_inicio'     => \App\Services\RangoFechas::hoyTexto(),
                    // La fecha que se le prometió por este producto, si
                    // se puso (igual que al crear); si no, la asigna el supervisor.
                    'fecha_compromiso' => $nuevoData['fecha_entrega_prom'] ?? null,
                    'estado'           => 'pendiente',
                ]);
            } elseif ($orden->estado === 'borrador') {
                // Un borrador no reserva: la reserva se hace toda junta
                // al confirmarlo (completarBorrador).
            } else {
                // Reservar variante (si aplica) + stock base, notificar a la tienda.
                if ($varianteId) {
                    InventarioVariante::where('variante_id', $varianteId)->where('tienda_id', $origenId)
                        ->increment('cantidad_reservada', $cantidad);
                    // Tela × medida: también la combinación, como al crear.
                    // Antes se apartaba la tela pero no la medida.
                    if ($comboNuevo) {
                        InventarioVarianteCombinacion::where('variante_id', $varianteId)
                            ->where('config_id', $comboNuevo)
                            ->where('tienda_id', $origenId)
                            ->increment('cantidad_reservada', $cantidad);
                    }
                }
                Inventario::where('producto_id', $productoId)->where('tienda_id', $origenId)
                    ->increment('cantidad_reservada', $cantidad);
                InventarioMovimiento::create([
                    'producto_id' => $productoId,
                    'tienda_id'   => $origenId,
                    'variante_id' => $varianteId,
                    'tipo'        => 'reserva',
                    'cantidad'    => $cantidad,
                    'motivo'      => $motivo,
                    'usuario_id'  => $usuario->id,
                ]);
                // Que Reverb no conteste no puede tumbar el cambio (igual que
                // al crear la orden). Sale al guardar, no con el stock bloqueado.
                \Illuminate\Support\Facades\DB::afterCommit(function () use ($origenId, $productoId) {
                    try {
                        event(new InventarioActualizado((int) $origenId, (int) $productoId, 'reserva'));
                    } catch (\Throwable) {}
                });

                // Si el stock sale de otra tienda, registrar para avisarle
                if ($origenId !== (int) $orden->tienda_id) {
                    $nomOrigen = Producto::find($productoId)?->nombre ?? "Producto #{$productoId}";
                    $origenes[$origenId][] = "{$nomOrigen} ({$cantidad})";
                }
            }

            $nomProd   = $esCustom
                ? ($nuevoData['nombre_custom'] ?? 'Diseño especial')
                : (Producto::find($productoId)?->nombre ?? "Producto #{$productoId}");
            $tipoTxt   = $esCustom ? ' (diseño especial)' : ($fabricarPedido ? ' (para fabricar)' : ($esPersonalizado ? ' (personalizado)' : ($retapizar ? ' (' . mb_strtolower(OrdenItem::TRABAJOS_FABRICA[OrdenItem::trabajoFabrica((array) $specsNuevo)]) . ' en fábrica)' : '')));
            $creados[] = $nuevoItem;
            $cambios[] = [
                'campo'   => "item_nuevo_{$nuevoItem->id}",
                'label'   => 'Ítem agregado',
                'antes'   => null,
                'despues' => "{$nomProd}{$tipoTxt} × {$cantidad} @ $" . number_format($precio, 0, ',', '.'),
            ];
        }

        return ['items' => $creados, 'cambios' => $cambios, 'origenes' => $origenes];
    }

    /** A la gente de la tienda de donde se sacó algo: se les va un mueble. */
    public static function avisarTiendas(Orden $orden, array $origenes, string $que): void
    {
        foreach ($origenes as $origenId => $lista) {
            $resumen = implode(', ', $lista);
            $vendedoresOrigen = Usuario::trabajanHoyEn($origenId)
                ->where('rol', 'vendedor')
                ->where('activo', true)
                ->pluck('id');
            foreach ($vendedoresOrigen as $vendedorId) {
                NotificacionService::crear(
                    'venta_otra_tienda',
                    'Stock tomado de tu tienda',
                    "Orden {$orden->referencia} ({$que}): {$resumen}",
                    ['orden_id' => $orden->id, 'tienda_id' => (int) $origenId],
                    $vendedorId,
                );
            }
        }
    }
}
