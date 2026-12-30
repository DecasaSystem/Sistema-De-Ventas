<?php

namespace App\Services;

use App\Events\InventarioActualizado;
use App\Http\Controllers\OrdenController;
use App\Models\DespachoItem;
use App\Models\EntregaLinea;
use App\Models\Inventario;
use App\Models\InventarioMovimiento;
use App\Models\InventarioVariante;
use App\Models\InventarioVarianteCombinacion;
use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\OrdenMensaje;
use App\Models\Produccion;
use App\Models\Promocion;
use App\Models\Tienda;
use App\Models\Usuario;
use App\Support\Esquema;
use App\Support\StockMedida;
use Illuminate\Support\Facades\DB;

/**
 * Cambiar cuántas unidades lleva un producto que ya está en la orden, desde
 * Editar orden (usuario, 2026-12-30: "hicieron la orden con 3 sillas y en
 * realidad eran 4 o 5").
 *
 * Antes solo se podía en lo de inventario, y a medias: se apartaba el producto
 * pero no su tela ni la combinación tela × medida, la medida no se revisaba y se
 * podía bajar por debajo de lo ya entregado. En lo que va al taller el servidor
 * botaba la cantidad sin decir nada.
 *
 * El precio y el descuento por unidad no cambian. El total, la bonificación, la
 * tela y los materiales los pone al día quien llama (OrdenController::update),
 * por los caminos de siempre.
 */
class CambiarCantidad
{
    /**
     * Por qué no se puede dejar el producto en esa cantidad, o null si se puede.
     * Con $bloquear toma las filas del inventario (al aplicarlo); sin él solo
     * mira (al pedirlo un vendedor).
     */
    public static function porQueNo(Orden $orden, OrdenItem $item, int $nueva, bool $bloquear = false): ?string
    {
        $nombre = self::nombre($item);
        $actual = (int) $item->cantidad;

        if (! $item->estaVivo()) {
            return "\"{$nombre}\" ya salió de la orden: no se le puede cambiar la cantidad.";
        }

        if ($nueva < $actual && ($no = self::porQueNoBaja($orden, $item, $nueva))) return $no;

        // Vendido por juegos: la cantidad va en piezas y tiene que dar juegos completos.
        $n = (int) $item->piezas_juego;
        if ($n > 1 && ! $item->es_pieza_suelta && $nueva % $n !== 0) {
            return "\"{$nombre}\" se vendió en juego de {$n}: la cantidad tiene que ser de juegos completos.";
        }

        // Un borrador no aparta nada: el stock se revisa al confirmarlo.
        if ($nueva <= $actual || $orden->estado === 'borrador' || ! self::saleDeInventario($item)) return null;

        return self::porQueNoHay($orden, $item, $actual, $nueva, $bloquear);
    }

    /**
     * Mueve lo apartado y deja el renglón en la cantidad nueva. Va dentro de la
     * transacción de quien llama. Un problema tumba la edición entera (422).
     *
     * @return array<int,array<string,mixed>> lo que se anota en el historial
     */
    public static function aplicar(Orden $orden, OrdenItem $item, int $nueva, Usuario $usuario): array
    {
        // Como está de verdad: otra edición o una entrega pudo cambiarlo recién.
        $item->setRawAttributes(OrdenItem::lockForUpdate()->findOrFail($item->id)->getAttributes(), true);
        $actual = (int) $item->cantidad;
        if ($nueva === $actual) return [];

        if ($no = self::porQueNo($orden, $item, $nueva, true)) abort(422, $no);

        $nombre = self::nombre($item);
        $dif    = $nueva - $actual;
        $pieza  = $orden->estado !== 'borrador' && $item->vaAlTaller() ? self::pieza($item) : null;

        // La que falta no se puede meter en una pieza que ya va por la mitad (o
        // que ya está hecha): entra como otro renglón, con su propia pieza.
        if ($dif > 0 && $pieza && self::empezada($pieza)) {
            return self::enOtroRenglon($orden, $item, $dif, $usuario);
        }

        if ($dif > 0) self::validarCupo($orden, $item, $dif);

        if ($orden->estado !== 'borrador' && self::saleDeInventario($item)) {
            self::moverApartado($orden, $item, $dif, $usuario);
        }

        $item->update(['cantidad' => $nueva]);

        if ($dif < 0 && $pieza) self::loQueSobraEnElTaller($orden, $item, $pieza, $actual, $nueva, $usuario);

        return [[
            'campo'   => "item_{$item->id}_cantidad",
            'label'   => "{$nombre} — cantidad",
            'antes'   => $actual,
            'despues' => $nueva,
        ]];
    }

    /** ¿Ya le metió mano el taller? Una programada que espera su día, no. */
    public static function empezada(Produccion $pieza): bool
    {
        if ($pieza->estado === 'cancelado') return false;

        return $pieza->estado !== 'pendiente'
            || $pieza->pasos->contains(fn ($p) => in_array($p->estado, ['en_proceso', 'completado'], true));
    }

    // ── Bajar ────────────────────────────────────────────────────────────────

    /** Lo que ya tiene el cliente, va en un camión o está en garantía no se puede quitar. */
    private static function porQueNoBaja(Orden $orden, OrdenItem $item, int $nueva): ?string
    {
        $nombre     = self::nombre($item);
        $entregadas = (int) $item->cantidad_entregada;
        if ($nueva < $entregadas) {
            return "De \"{$nombre}\" ya se entregaron {$entregadas}: no se puede bajar a {$nueva}. Lo entregado se cambia con \"Cambiar producto\" en el detalle de la orden.";
        }

        // Es del cliente: volvió para arreglarlo y se le va a llevar otra vez.
        $enGarantia = (int) $item->cantidad_en_garantia;
        if ($nueva < $entregadas + $enGarantia) {
            return "\"{$nombre}\" tiene {$enGarantia} en garantía, que ya es del cliente: no se puede bajar a {$nueva}.";
        }

        $enCamion = self::enCamion($orden, $item);
        if ($nueva < $entregadas + $enCamion) {
            return "De \"{$nombre}\" ya van {$enCamion} en una entrega programada: no se puede bajar a {$nueva}. Primero sácala de la ruta en Despacho.";
        }

        return null;
    }

    /** Unidades de este producto en una ruta o entrega que todavía no se hace. */
    private static function enCamion(Orden $orden, OrdenItem $item): int
    {
        if (! Esquema::tabla('despacho_items')) return 0;

        $van = 0;
        foreach (DespachoItem::where('orden_id', $orden->id)->vivas()->with('lineas')->get() as $entrega) {
            // Sin líneas escritas lleva todo lo que falte y se pueda entregar.
            $van += $entrega->lineas->isEmpty()
                ? ($item->estaListoParaEntregar() ? $item->pendienteEntregar() : 0)
                : (int) $entrega->lineas->where('orden_item_id', $item->id)
                    ->whereIn('resultado', EntregaLinea::SE_QUEDO)->sum('cantidad');
        }

        return min($van, $item->pendienteEntregar());
    }

    /**
     * Quedaron menos que las que el taller tiene. Los prefabricados que ya no
     * hacen falta vuelven; y si ya las había empezado, sobra trabajo hecho: no se
     * mueve solo a ningún lado, queda escrito en la orden y les llega a los
     * supervisores (la misma decisión de las cancelaciones, usuario, 2026-11-17).
     */
    private static function loQueSobraEnElTaller(Orden $orden, OrdenItem $item, Produccion $pieza, int $antes, int $ahora, Usuario $usuario): void
    {
        $deMas = array_sum(MovimientoPrefabricado::enUso((int) $pieza->id)) - $ahora;
        foreach (MovimientoPrefabricado::enUso((int) $pieza->id) as $preId => $n) {
            if ($deMas <= 0) break;
            $vuelven = min($n, $deMas);
            MovimientoPrefabricado::mover($preId, 'devuelto', $vuelven,
                "Fabricación #{$pieza->id} bajó de {$antes} a {$ahora}: vuelve a Prefabricados", $usuario->id, (int) $pieza->id);
            $deMas -= $vuelven;
        }

        if (! self::empezada($pieza)) return;

        $sobran = $antes - $ahora;
        $hecho  = in_array($pieza->estado, ['listo', 'entregado'], true) ? 'ya las tenía terminadas' : 'ya las había empezado';
        $texto  = '⚠️ "' . self::nombre($item) . "\" bajó de {$antes} a {$ahora} y el taller {$hecho}: "
            . ($sobran === 1 ? 'sobra 1. ' : "sobran {$sobran}. ")
            . ($item->retapizar
                ? 'En el inventario vuelve a salir libre en la tienda, pero está en la fábrica: traerlo o ajustar el inventario.'
                : 'Decidan si va a la Reserva, a una tienda o se vende aparte.');

        if (Esquema::tabla('orden_mensajes')) {
            OrdenMensaje::delSistema(['orden_id' => $orden->id, 'usuario_id' => $usuario->id, 'mensaje' => $texto]);
        }
        DB::afterCommit(function () use ($orden, $usuario, $texto) {
            foreach (Usuario::where('rol', 'supervisor')->where('activo', true)->where('id', '!=', $usuario->id)->get() as $sup) {
                NotificacionService::crear('orden_editada', "Sobra algo hecho en el taller — {$orden->referencia}", $texto,
                    ['orden_id' => $orden->id], $sup->id);
            }
        });
    }

    // ── Subir ────────────────────────────────────────────────────────────────

    /**
     * Las que faltan de algo que el taller ya empezó: el mismo producto, al mismo
     * precio, en otro renglón que entra al taller desde el primer paso. Lo que ya
     * va hecho sigue como iba y se puede entregar sin esperar a las nuevas.
     */
    private static function enOtroRenglon(Orden $orden, OrdenItem $item, int $cuantas, Usuario $usuario): array
    {
        $specs = $item->specs_personalizacion;

        $agregado = AgregarItemsALaOrden::agregar($orden, [[
            'producto_id'           => $item->producto_id,
            'variante_id'           => $item->variante_id,
            'combo_config_id'       => $item->combo_config_id,
            // En un retapizado la línea dice "de qué tela a qué tela" y se vuelve
            // a armar desde la tela que tiene el mueble.
            'variante_detalle'      => $item->retapizar ? ($specs['tela_original'] ?? null) : $item->variante_detalle,
            'tienda_origen_id'      => $item->tienda_origen_id,
            'nombre_custom'         => $item->nombre_custom,
            'categoria_custom'      => $item->categoria_custom,
            'cantidad'              => $cuantas,
            'precio_unitario'       => $item->precio_unitario,
            'descuento_unitario'    => $item->descuento_unitario,
            'descuento_pct'         => $item->descuento_pct,
            'es_personalizado'      => $item->es_personalizado,
            'fabricar_pedido'       => $item->fabricar_pedido,
            'es_restauracion'       => $item->es_restauracion,
            'retapizar'             => $item->retapizar,
            'es_regalo'             => $item->es_regalo,
            'specs_personalizacion' => $specs,
            'ficha_especial'        => $item->ficha_especial,
            'boceto_urls'           => $item->bocetos_list,
            'fecha_entrega_prom'    => $item->fecha_entrega_prom?->toDateString(),
            'venta_juego'           => $item->piezas_juego ? ($item->es_pieza_suelta ? 'pieza' : 'juego') : null,
            'promocion_id'          => $item->promocion_id,
        ]], $usuario, "Edición orden #{$orden->id} — más unidades");

        $cambio = $agregado['cambios'][0];
        $cambio['label'] = self::nombre($item) . ' — ' . ($cuantas === 1 ? 'una más' : "{$cuantas} más")
            . ' (el taller ya había empezado las otras: va en otro renglón)';

        return [$cambio];
    }

    /** Lo que falta para llegar a la cantidad nueva: producto, tela, medida y su combinación. */
    private static function porQueNoHay(Orden $orden, OrdenItem $item, int $actual, int $nueva, bool $bloquear): ?string
    {
        $dif    = $nueva - $actual;
        $tienda = (int) ($item->tienda_origen_id ?? $orden->tienda_id);
        $fila   = fn ($q) => $bloquear ? $q->lockForUpdate()->first() : $q->first();
        $libreDe = fn ($f) => $f ? (int) $f->cantidad_disponible - (int) $f->cantidad_reservada : 0;

        $libres = [$libreDe($fila(Inventario::where('producto_id', $item->producto_id)->where('tienda_id', $tienda)))];

        if ($item->variante_id) {
            $tela = $fila(InventarioVariante::where('variante_id', $item->variante_id)->where('tienda_id', $tienda));
            $combo = $item->combo_config_id
                ? $fila(InventarioVarianteCombinacion::where('variante_id', $item->variante_id)
                    ->where('config_id', $item->combo_config_id)->where('tienda_id', $tienda))
                : null;
            // Con medida y sin su combinación anotada, lo de esa tela que está en
            // OTRA medida no sirve (la misma cuenta de Nueva orden).
            $enOtras = $item->combo_config_id && ! $combo
                ? (int) InventarioVarianteCombinacion::where('variante_id', $item->variante_id)->where('tienda_id', $tienda)
                    ->sum(DB::raw('CASE WHEN cantidad_disponible > cantidad_reservada THEN cantidad_disponible - cantidad_reservada ELSE 0 END'))
                : 0;
            $libres[] = $libreDe($tela) - $enOtras;
            if ($combo) $libres[] = $libreDe($combo);
        }
        // La medida se revisa aparte de la tela (StockMedida). Lo que esta orden
        // ya tenía cuenta como apartado: solo se necesita lo que se suma.
        if ($item->combo_config_id) {
            $medida = StockMedida::libre((int) $item->combo_config_id, $tienda, null, $bloquear);
            if ($medida !== null) $libres[] = $medida;
        }

        $libre = max(0, min($libres));
        if ($libre >= $dif) return null;

        $detalle = $item->variante_detalle ? " ({$item->variante_detalle})" : '';
        $donde   = Tienda::find($tienda)?->nombre ?? 'esa tienda';

        return '"' . self::nombre($item) . "{$detalle}\" no alcanza para subir de {$actual} a {$nueva}: "
            . ($dif === 1 ? 'falta 1' : "faltan {$dif}") . " y en {$donde} "
            . ($libre === 0 ? 'no queda ninguno libre. ' : "solo " . ($libre === 1 ? 'queda 1 libre. ' : "quedan {$libre} libres. "))
            . 'Agrega lo que falta como otro producto: de otra tienda o para fabricar.';
    }

    /** Las unidades que se suman también gastan el cupo de su promoción. */
    private static function validarCupo(Orden $orden, OrdenItem $item, int $dif): void
    {
        if (! $item->promocion_id || in_array($orden->estado, Promocion::ESTADOS_SIN_CUPO, true)) return;

        $lineas = [[
            'promocion_id'     => $item->promocion_id,
            'producto_id'      => $item->producto_id,
            'variante_id'      => $item->variante_id,
            'combo_config_id'  => $item->combo_config_id,
            'es_personalizado' => $item->es_personalizado,
            'tienda_origen_id' => $item->tienda_origen_id,
            'cantidad'         => $dif,
        ]];
        OrdenController::validarPromocionesDeLaVenta(
            OrdenController::promocionesDeLaVenta($lineas, (int) $orden->tienda_id), $lineas, (int) $orden->tienda_id, true);
    }

    // ── Lo común ─────────────────────────────────────────────────────────────

    /** Aparta (dif > 0) o suelta (dif < 0) solo la diferencia, en todo lo que apartó la venta. */
    private static function moverApartado(Orden $orden, OrdenItem $item, int $dif, Usuario $usuario): void
    {
        $tienda = (int) ($item->tienda_origen_id ?? $orden->tienda_id);
        $mover  = fn ($q) => $q->where('tienda_id', $tienda)
            ->{$dif > 0 ? 'increment' : 'decrement'}('cantidad_reservada', abs($dif));

        if ($item->variante_id) {
            $mover(InventarioVariante::where('variante_id', $item->variante_id));
            if ($item->combo_config_id) {
                $mover(InventarioVarianteCombinacion::where('variante_id', $item->variante_id)->where('config_id', $item->combo_config_id));
            }
        }
        $mover(Inventario::where('producto_id', $item->producto_id));

        $tipo = $dif > 0 ? 'reserva' : 'liberacion';
        InventarioMovimiento::create([
            'producto_id' => $item->producto_id,
            'tienda_id'   => $tienda,
            'variante_id' => $item->variante_id,
            'tipo'        => $tipo,
            'cantidad'    => abs($dif),
            'motivo'      => "Edición orden #{$orden->id} — ajuste cantidad",
            'usuario_id'  => $usuario->id,
        ]);

        $productoId = (int) $item->producto_id;
        DB::afterCommit(function () use ($tienda, $productoId, $tipo) {
            try {
                event(new InventarioActualizado($tienda, $productoId, $tipo));
            } catch (\Throwable) {}
        });

        // Salen de otra tienda: a la gente de allá se le van más muebles.
        if ($dif > 0 && $tienda !== (int) $orden->tienda_id) {
            $que = self::nombre($item) . " ({$dif} más)";
            DB::afterCommit(fn () => AgregarItemsALaOrden::avisarTiendas($orden, [$tienda => [$que]], 'edición'));
        }
    }

    /** Lo de catálogo, retapizado incluido: está apartado en una tienda. */
    private static function saleDeInventario(OrdenItem $item): bool
    {
        return ! $item->es_personalizado && ! $item->producto_unico && (bool) $item->producto_id;
    }

    private static function pieza(OrdenItem $item): ?Produccion
    {
        return $item->produccion()->with('pasos')->where('estado', '!=', 'cancelado')->first();
    }

    private static function nombre(OrdenItem $item): string
    {
        return $item->producto?->nombre ?? $item->nombre_custom ?? "Ítem #{$item->id}";
    }
}
