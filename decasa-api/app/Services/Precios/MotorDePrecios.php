<?php

namespace App\Services\Precios;

use App\Models\Producto;
use App\Models\Promocion;
use App\Models\PromocionProducto;
use App\Support\Esquema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * El precio de una venta, en el servidor: línea por línea y el total.
 *
 * Hasta ahora la cuenta la hacía la pantalla (NuevaOrdenView: precio de lista,
 * promoción, descuento del producto, descuento al total, 5 % por efectivo,
 * flete) y mandaba el precio ya rebajado. El servidor solo lo guardaba. Que la
 * cuenta viva en dos lados ya causó el bucle de la firma ("la orden cambió",
 * 2026-11-23). Este motor es LA MISMA cuenta, regla por regla, en un solo
 * sitio del servidor (`POST /precios/cotizar`), para que la pantalla, las
 * cotizaciones, Editar orden y Elena la pidan en vez de hacerla.
 *
 * No cambia ninguna regla de plata (2026-12-22). Cada paso dice de qué función
 * de la pantalla salió; `MotorDePreciosTest` lo prueba con sus casos. Mientras
 * la pantalla siga haciendo su cuenta, `TestigoDePrecios` compara lo que manda
 * con lo que da el motor y solo lo anota en el log.
 *
 * Las cantidades y precios van en la unidad que escoge el vendedor: juegos
 * completos o piezas sueltas (utils/juegos.js). `enviar` dice cómo lo guarda
 * el servidor: siempre en piezas.
 */
final class MotorDePrecios
{
    private const MEDIOS_SIN_PERDER = ['efectivo', 'transferencia'];

    /** @var Collection<int, Producto> */
    private Collection $productos;

    /** [config_id => ['precio_adicional' => float, 'piezas_por_juego' => ?int]] */
    private array $configs = [];

    /** [variante_id => ?float precio_variante] */
    private array $variantes = [];

    /** Filas de promociones vigentes en la tienda (como `GET /promociones/vigentes`). */
    private array $promos = [];

    /**
     * $entrada: tienda_id, items[], descuento{modo,valor}, descuento_condicionado{modo,valor},
     * anticipo{monto, medios[]}, borrador, costo_envio. Ver PrecioController::cotizar.
     */
    public function cotizar(array $entrada): array
    {
        $items    = array_values($entrada['items'] ?? []);
        $tiendaId = (int) ($entrada['tienda_id'] ?? 0);
        $this->cargar($items, $tiendaId);

        $lineas = array_map(fn ($it) => $this->linea($it, $tiendaId), $items);

        // subtotalItems: lo que espera precio no suma.
        $subtotal = array_sum(array_map(fn ($l) => $l['cotizar_precio'] ? 0 : $l['cantidad'] * $l['precio'], $lineas));

        // descuentoTotal: en pesos o en %, nunca más que el subtotal.
        $descuento = min($this->monto($entrada['descuento'] ?? null, $subtotal), $subtotal);
        $base      = max(0, $subtotal - $descuento);

        // anticipoPierdeDescuento: con tarjeta, Addi u "otro" el 5 % no se da
        // desde el principio (lo mismo que OrdenController::store).
        $hayCotizar = collect($lineas)->contains('cotizar_precio', true);
        $anticipo   = (float) ($entrada['anticipo']['monto'] ?? 0);
        $medios     = array_filter((array) ($entrada['anticipo']['medios'] ?? []));
        $pierde     = empty($entrada['borrador']) && ! $hayCotizar && $anticipo > 0
            && collect($medios)->contains(fn ($m) => ! in_array($m, self::MEDIOS_SIN_PERDER, true));

        $condPedido   = min($this->monto($entrada['descuento_condicionado'] ?? null, $base), $base);
        $condicionado = $pierde ? 0 : $condPedido;

        // costoEnvio y valorTotal.
        $flete = (float) round(max(0, (float) ($entrada['costo_envio'] ?? 0)));
        $total = max(0, $base - $condicionado) + $flete;

        $lista       = array_sum(array_map(fn ($l) => $l['cotizar_precio'] || $l['regalo'] ? 0 : $l['cantidad'] * $l['lista'], $lineas));
        $enPromos    = array_sum(array_map(fn ($l) => $l['cotizar_precio'] || $l['regalo'] ? 0 : $l['cantidad'] * min($l['lista'], $l['promocion']['rebaja'] ?? 0), $lineas));

        return [
            'lineas'  => $lineas,
            'totales' => [
                'precio_lista'           => $lista,
                'rebaja_promociones'     => $enPromos,
                'subtotal'               => $subtotal,
                'descuento'              => $descuento,
                'descuento_condicionado' => $condicionado,
                'pierde_condicionado'    => $pierde && $condPedido > 0,
                'costo_envio'            => $flete,
                'total'                  => $total,
                // descuentoGeneral: todo lo rebajado sobre la lista (sin el flete).
                'descuento_general'      => max(0, $lista - ($total - $flete)),
            ],
        ];
    }

    // ── Una línea ────────────────────────────────────────────────────────────

    private function linea(array $it, int $tiendaId): array
    {
        $producto  = isset($it['producto_id']) ? $this->productos->get((int) $it['producto_id']) : null;
        $configIds = array_values(array_filter(array_map('intval', (array) ($it['config_ids'] ?? []))));
        $variante  = isset($it['variante_id']) ? (int) $it['variante_id'] : null;
        $cantidad  = max(0, (float) ($it['cantidad'] ?? 1));
        $regalo    = ! empty($it['regalo']);
        $cotizar   = ! empty($it['cotizar_precio']);
        $fabricar  = ! empty($it['fabricar']);
        $personal  = ! empty($it['personalizado']);
        $restaura  = ! empty($it['restauracion']);

        // Juego o pieza (aplicarJuego): la opción puede traer su propio número de piezas.
        $configUnica = count($configIds) === 1 ? $configIds[0] : null;
        $n           = $producto ? $this->piezasDeOpcion($producto, $configUnica) : 0;
        $porJuego    = $n ? ($it['por_juego'] ?? true) !== false : null;

        // Precio de lista: el del catálogo, salvo lo personalizado sin catálogo
        // (no viene de un producto a su precio), lo que no es un producto y lo
        // ya pactado: un borrador o una cotización guardados traen su precio
        // (con la promoción que tenía) y no se vuelve a mirar el catálogo
        // (NuevaOrdenView, al seguirlos: _sin_promo). Si el catálogo cambió,
        // eso lo avisa la verificación de la cotización, no el motor.
        $pactado     = ! empty($it['sin_promo']) && isset($it['precio']);
        $delCatalogo = $producto && (! $personal || $fabricar) && ! $restaura && ! $pactado;
        $lista       = $delCatalogo
            ? $this->precioDeLista($producto, $configIds, $variante, $n, $porJuego, $configUnica)
            : (float) ($it['precio'] ?? 0);

        $avisos = [];
        if ($delCatalogo && isset($it['precio']) && abs((float) $it['precio'] - $lista) > 0.009) {
            $avisos[] = 'precio_distinto_del_catalogo';
        }

        // promoParaItem / rebajaDePromo.
        $promo  = $this->promoPara($it, $producto, $configIds, $variante, $cantidad, $fabricar, $tiendaId, $lista, $n, $porJuego);
        $rebaja = $promo ? $this->rebajaDePromo($promo, $lista, $n, $porJuego) : 0.0;

        // precioEfectivo: la promoción primero; el descuento del producto, sobre lo que queda.
        $baseLinea = $lista - $rebaja;
        $valorDesc = (float) ($it['descuento']['valor'] ?? 0);
        $desc      = 0.0;
        if ($valorDesc) {
            $desc = ($it['descuento']['modo'] ?? 'monto') === 'pct'
                ? (float) round($baseLinea * $valorDesc / 100)
                : (float) round($valorDesc);
        }
        $precio = $regalo ? 0.0 : max(0, $baseLinea - $desc);

        // lineaParaEnviar: en piezas, como las guarda el servidor.
        $enviar = ['cantidad' => $cantidad, 'precio_unitario' => $precio];
        if ($n && $porJuego) {
            $enviar = ['cantidad' => $cantidad * $n, 'precio_unitario' => floor($precio / $n * 100) / 100, 'venta_juego' => 'juego'];
        } elseif ($n) {
            $enviar['venta_juego'] = 'pieza';
        }
        // descuentoParaEnviar: el del producto (sin la promoción), en la unidad del precio guardado.
        $montoDesc = $regalo || $cotizar ? 0 : max(0, $baseLinea - $precio);
        if ($montoDesc > 0) {
            $enviar['descuento_unitario'] = $n && $porJuego ? round($montoDesc / $n, 2) : $montoDesc;
            if (($it['descuento']['modo'] ?? 'monto') === 'pct') {
                $enviar['descuento_pct'] = min(100, $valorDesc);
            }
        }
        if ($promo) $enviar['promocion_id'] = $promo['id'];
        elseif ($pactado && ! empty($it['promocion_id'])) $enviar['promocion_id'] = (int) $it['promocion_id'];

        return [
            'producto_id'    => $producto?->id,
            'cantidad'       => $cantidad,
            'unidad'         => $n ? ($porJuego ? 'juego' : 'pieza') : 'unidad',
            'piezas_por_juego' => $n ?: null,
            'lista'          => $lista,
            'promocion'      => $promo ? [
                'id' => $promo['id'], 'nombre' => $promo['nombre'], 'tipo' => $promo['tipo'],
                'valor' => $promo['valor'], 'rebaja' => $rebaja,
            ] : null,
            'descuento'      => $regalo ? 0.0 : max(0, $baseLinea - $precio),
            'precio'         => $precio,
            'subtotal'       => $cotizar ? 0.0 : $cantidad * $precio,
            'regalo'         => $regalo,
            'cotizar_precio' => $cotizar,
            'enviar'         => $enviar,
            'avisos'         => $avisos,
        ];
    }

    /**
     * La versión de una opción (precio completo de esa versión; en 0, el del
     * producto), la de una tela con precio propio, o el del producto. Varias
     * opciones (1.40 + baúl) suman sus precios, como en la pantalla.
     */
    private function precioDeLista(Producto $p, array $configIds, ?int $variante, int $n, ?bool $porJuego, ?int $configUnica): float
    {
        $base = (float) $p->precio_base;
        if ($configIds) {
            $suma = array_sum(array_map(fn ($id) => (float) ($this->configs[$id]['precio_adicional'] ?? 0), $configIds));
            $juego = $suma > 0 ? $suma : $base;
        } elseif ($variante && isset($this->variantes[$variante]) && $this->variantes[$variante] !== null) {
            $juego = (float) $this->variantes[$variante];
        } else {
            $juego = $base;
        }

        if (! $n || $porJuego) return $juego;

        // precioPieza: el propio del producto (si el juego es el del
        // producto), o el del juego repartido hacia abajo al centavo.
        $propia = $n !== $this->piezasPorJuego($p);
        if (! $propia && $p->precio_pieza !== null && $p->precio_pieza !== '') return (float) $p->precio_pieza;

        return floor($juego / $n * 100) / 100;
    }

    private function piezasPorJuego(Producto $p): int
    {
        $n = (int) ($p->piezas_por_juego ?? 0);
        return $n > 1 ? $n : 0;
    }

    /** piezasDeOpcion: alas de a 4 en un producto de a 2. */
    private function piezasDeOpcion(Producto $p, ?int $configId): int
    {
        $n = $this->piezasPorJuego($p);
        if (! $n || ! $configId) return $n;
        $propio = (int) ($this->configs[$configId]['piezas_por_juego'] ?? 0);
        return $propio > 1 ? $propio : $n;
    }

    // ── Promociones (utils/promociones.js) ──────────────────────────────────

    private function promoPara(array $it, ?Producto $p, array $configIds, ?int $variante, float $cantidad, bool $fabricar, int $tiendaId, float $lista, int $n, ?bool $porJuego): ?array
    {
        // puedeLlevarPromo.
        if (! $p || ! empty($it['sin_promo']) || ! empty($it['regalo']) || ! empty($it['cotizar_precio']) || ! empty($it['restauracion'])) return null;
        if (! empty($it['personalizado']) && ! $fabricar) return null;

        $origen = isset($it['tienda_origen_id']) ? (int) $it['tienda_origen_id'] : $tiendaId;
        $delProducto = array_values(array_filter($this->promos, fn ($r) =>
            $r['producto_id'] === $p->id && $this->aplicaALaLinea($r, $fabricar, $origen, $cantidad)));
        if (! $delProducto) return null;

        $piezas = array_values(array_filter($delProducto, fn ($r) => $r['aplica_a'] === 'pieza'));
        if ($piezas) $delProducto = $piezas;

        $sinVersion = ! $configIds && ! $variante;
        $concretas = array_values(array_filter($delProducto, fn ($r) =>
            ($r['config_id'] && in_array($r['config_id'], $configIds, true))
            || ($r['variante_id'] && $r['variante_id'] === $variante)
            || ($r['sin_versiones'] && $sinVersion)));
        $generales = array_values(array_filter($delProducto, fn ($r) => ! $r['config_id'] && ! $r['variante_id'] && ! $r['sin_versiones']));
        $candidatas = $concretas ?: $generales;
        if (! $candidatas) return null;

        // La que más rebaja; con empate, la primera.
        $mejor = $candidatas[0];
        foreach ($candidatas as $r) {
            if ($this->rebajaDePromo($r, $lista, $n, $porJuego) > $this->rebajaDePromo($mejor, $lista, $n, $porJuego)) $mejor = $r;
        }

        return $mejor;
    }

    private function aplicaALaLinea(array $r, bool $fabricar, int $origen, float $cantidad): bool
    {
        return match ($r['aplica_a']) {
            'existencia' => ! $fabricar,
            'fabricar'   => $fabricar,
            'pieza'      => ! $fabricar && $origen === $r['tienda_origen_id'] && ($r['cupo_restante'] ?? INF) >= ($cantidad ?: 1),
            default      => true,
        };
    }

    /** Cuánto le quita a una unidad; en pieza suelta, el monto o el precio del juego se reparten. */
    private function rebajaDePromo(array $r, float $base, int $n, ?bool $porJuego): float
    {
        $partes = $n > 1 && $porJuego === false ? $n : 1;
        $valor  = (float) $r['valor'];
        $rebaja = match ($r['tipo']) {
            'porcentaje' => round($base * $valor / 100),
            'monto'      => round($valor / $partes),
            'precio'     => $base - round($valor / $partes),
            default      => 0,
        };

        return (float) max(0, min($base, $rebaja));
    }

    // ── Lo que se lee de la base, una vez ────────────────────────────────────

    private function cargar(array $items, int $tiendaId): void
    {
        $ids = collect($items)->pluck('producto_id')->filter()->map(fn ($v) => (int) $v)->unique()->values();
        $this->productos = Producto::whereIn('id', $ids)->get()->keyBy('id');

        $configIds = collect($items)->flatMap(fn ($i) => (array) ($i['config_ids'] ?? []))->filter()->map(fn ($v) => (int) $v)->unique();
        if ($configIds->isNotEmpty()) {
            $cols = ['id', 'precio_adicional'];
            if (Esquema::columna('producto_variante_configs', 'piezas_por_juego')) $cols[] = 'piezas_por_juego';
            foreach (DB::table('producto_variante_configs')->whereIn('id', $configIds)->get($cols) as $c) {
                $this->configs[(int) $c->id] = ['precio_adicional' => (float) ($c->precio_adicional ?? 0), 'piezas_por_juego' => $c->piezas_por_juego ?? null];
            }
        }

        $varIds = collect($items)->pluck('variante_id')->filter()->map(fn ($v) => (int) $v)->unique();
        if ($varIds->isNotEmpty() && Esquema::columna('producto_variantes', 'precio_variante')) {
            $this->variantes = DB::table('producto_variantes')->whereIn('id', $varIds)->pluck('precio_variante', 'id')
                ->map(fn ($v) => $v === null ? null : (float) $v)->all();
        }

        // Las mismas filas que la pantalla recibe de PromocionController::vigentes.
        $this->promos = [];
        if (! $tiendaId || $ids->isEmpty() || ! Esquema::tabla('promociones')) return;
        $promos = Promocion::vigentes()->enTienda($tiendaId)->with('objetivos')->get()
            ->tap(fn ($lista) => Promocion::contarCupos($lista))
            ->reject(
fn (Promocion $p) => $p->cupoRestante() === 0);
        foreach ($promos as $p) {
            foreach ($p->objetivos as $o) {
                /** @var PromocionProducto $o */
                if (! $ids->contains((int) $o->producto_id)) continue;
                $this->promos[] = [
                    'id'               => (int) $p->id,
                    'nombre'           => $p->nombre,
                    'tipo'             => $p->tipo,
                    'valor'            => (float) $p->valor,
                    'aplica_a'         => $p->aplicaA(),
                    'tienda_origen_id' => $p->tienda_origen_id ? (int) $p->tienda_origen_id : null,
                    'cupo_restante'    => $p->cupoRestante(),
                    'producto_id'      => (int) $o->producto_id,
                    'config_id'        => $o->config_id ? (int) $o->config_id : null,
                    'variante_id'      => $o->variante_id ? (int) $o->variante_id : null,
                    'sin_versiones'    => (bool) $o->sin_versiones,
                ];
            }
        }
    }

    /** Monto de un descuento escrito en pesos o en % (pctValido: el % entre 0 y 100). */
    private function monto(?array $d, float $base): float
    {
        $v = (float) ($d['valor'] ?? 0);
        if (($d['modo'] ?? 'monto') === 'pct') {
            return (float) round($base * min(max(0, $v), 100) / 100);
        }

        return (float) round(max(0, $v));
    }
}
