<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Unos productos (o versiones suyas) más baratos en unas tiendas, de una fecha
 * a otra. Ver las migraciones promociones_por_tienda y
 * promociones_varios_productos.
 *
 * La promoción son las reglas (cuánto, fechas, tiendas); qué se rebaja va en
 * `objetivos` (uno o varios productos, cada uno con todas sus versiones, solo
 * algunas o ninguna). Así la misma rebaja se pone a varios productos de una.
 *
 * El precio de lista no cambia: la pantalla de Nueva orden le aplica la
 * rebaja a la línea (como el descuento por producto) y la orden guarda el
 * precio ya rebajado más `promocion_id`.
 *
 * `aplica_a` dice a qué líneas: de stock, una pieza puntual con cupo, todo o
 * solo lo que se manda a fabricar (migración promociones_a_que_aplican). La
 * pantalla lo respeta al calcular y el servidor lo exige al guardar
 * (OrdenController::validarPromocionesDeLaVenta).
 */
class Promocion extends Model
{
    use Auditable;

    protected $table = 'promociones';

    public const TIPOS = ['porcentaje', 'monto', 'precio'];

    /** En el orden en que se ofrecen en la pantalla ("solo fabricar" de última). */
    public const APLICA_A = ['existencia', 'pieza', 'todo', 'fabricar'];

    /** Estados de orden que no gastan cupo: no apartan el mueble (Orden::ESTADOS_SIN_RESERVA, sin "entregado"). */
    public const ESTADOS_SIN_CUPO = ['borrador', 'cotizacion', 'cancelado', 'devuelto'];

    // producto_id/config_id/variante_id: columnas de antes, con el primer
    // producto copiado. Lo que vale es `objetivos`.
    protected $fillable = [
        'nombre', 'producto_id', 'config_id', 'variante_id',
        'tipo', 'valor', 'fecha_inicio', 'fecha_fin', 'activa', 'creado_por_id',
        'aplica_a', 'tienda_origen_id', 'cupo', 'nota',
    ];

    protected function casts(): array
    {
        return [
            'valor'        => 'decimal:2',
            'fecha_inicio' => 'date:Y-m-d',
            'fecha_fin'    => 'date:Y-m-d',
            'activa'       => 'boolean',
            'cupo'         => 'integer',
        ];
    }

    public function tiendaOrigen()
    {
        return $this->belongsTo(Tienda::class, 'tienda_origen_id');
    }

    /** existencia | pieza | todo | fabricar. Sin la columna (antes de migrar), como siempre: todo. */
    public function aplicaA(): string
    {
        $v = $this->getAttribute('aplica_a');
        return in_array($v, self::APLICA_A, true) ? $v : (array_key_exists('aplica_a', $this->attributes) ? 'existencia' : 'todo');
    }

    /**
     * ¿Le sirve a una línea que se manda a fabricar ($esFabricar) o que sale de
     * stock de la tienda $origenId? null si sí; si no, por qué (para el 422).
     * El cupo se mira aparte (cupoUsado), porque depende de toda la venta.
     */
    public function porQueNoAplica(bool $esFabricar, ?int $origenId): ?string
    {
        $nombre = $this->nombre ? "La promoción \"{$this->nombre}\"" : 'La promoción';
        return match ($this->aplicaA()) {
            'existencia' => $esFabricar ? "{$nombre} es solo para muebles en existencia, no para mandar a fabricar." : null,
            'fabricar'   => $esFabricar ? null : "{$nombre} es solo para mandar a fabricar, no para lo que está en existencia.",
            'pieza'      => $esFabricar
                ? "{$nombre} es para una pieza puntual que ya está hecha, no para mandar a fabricar."
                : ((int) $origenId !== (int) $this->tienda_origen_id
                    ? "{$nombre} es para la pieza que está en " . ($this->tiendaOrigen?->nombre ?? 'otra tienda') . ': la línea tiene que salir de ahí.'
                    : null),
            default      => null,
        };
    }

    /**
     * Cuántas unidades ya se vendieron con ella, en órdenes que apartan (no
     * borradores, cotizaciones, canceladas ni devueltas). $sinOrdenId: la orden
     * que se está guardando, que se cuenta aparte con lo que trae ahora.
     */
    public function cupoUsado(?int $sinOrdenId = null): int
    {
        // Ya contado para toda la lista (contarCupos).
        if ($sinOrdenId === null && $this->cupoContado !== null) return $this->cupoContado;

        return (int) \Illuminate\Support\Facades\DB::table('orden_items')
            ->join('ordenes', 'ordenes.id', '=', 'orden_items.orden_id')
            ->where('orden_items.promocion_id', $this->id)
            ->whereNotIn('ordenes.estado', self::ESTADOS_SIN_CUPO)
            ->whereNull('orden_items.devuelto_en')
            ->when($sinOrdenId, fn ($q) => $q->where('ordenes.id', '!=', $sinOrdenId))
            ->sum('orden_items.cantidad');
    }

    /** Lo vendido con ella, si se contó con contarCupos(). */
    private ?int $cupoContado = null;

    /**
     * Cuenta de una vez lo vendido con cada promoción de una lista (la misma
     * cuenta de cupoUsado): una por una era un viaje a la base por promoción.
     * Solo para mostrar listas: al vender se cuenta en el momento.
     */
    public static function contarCupos(iterable $promos): void
    {
        $conCupo = collect($promos)->filter(fn (self $p) => $p->cupo !== null);
        if ($conCupo->isEmpty()) return;

        $usado = \Illuminate\Support\Facades\DB::table('orden_items')
            ->join('ordenes', 'ordenes.id', '=', 'orden_items.orden_id')
            ->whereIn('orden_items.promocion_id', $conCupo->pluck('id'))
            ->whereNotIn('ordenes.estado', self::ESTADOS_SIN_CUPO)
            ->whereNull('orden_items.devuelto_en')
            ->groupBy('orden_items.promocion_id')
            ->selectRaw('orden_items.promocion_id, SUM(orden_items.cantidad) AS total')
            ->pluck('total', 'promocion_id');

        $conCupo->each(function (self $p) use ($usado) {
            $p->cupoContado = (int) ($usado[$p->id] ?? 0);
        });
    }

    /** Lo que queda del cupo; null si no tiene. */
    public function cupoRestante(?int $sinOrdenId = null): ?int
    {
        return $this->cupo === null ? null : max(0, (int) $this->cupo - $this->cupoUsado($sinOrdenId));
    }

    /** Lo que rebaja: una fila por producto o por versión. */
    public function objetivos()
    {
        return $this->hasMany(PromocionProducto::class, 'promocion_id')->orderBy('id');
    }

    public function tiendas()
    {
        return $this->belongsToMany(Tienda::class, 'promocion_tienda', 'promocion_id', 'tienda_id');
    }

    public function creadoPor()
    {
        return $this->belongsTo(Usuario::class, 'creado_por_id');
    }

    /** Lo que hay que cargar para mostrarla o calcular precios. */
    public const RELACIONES = [
        'objetivos.producto:id,nombre,categoria,precio_base,foto_url',
        'objetivos.config.opcion',
        'objetivos.variante',
        'tiendas:id,nombre',
        'tiendaOrigen:id,nombre',
    ];

    /** Hoy en Colombia: después de las 7 p. m. UTC ya es otro día allá. */
    public static function hoy(): string
    {
        return Carbon::now('America/Bogota')->toDateString();
    }

    /** Las que corren en esa fecha (hoy si no se dice), encendidas. */
    public function scopeVigentes(Builder $q, ?string $fecha = null): Builder
    {
        $fecha ??= self::hoy();
        return $q->where('activa', true)
            ->whereDate('fecha_inicio', '<=', $fecha)
            ->whereDate('fecha_fin', '>=', $fecha);
    }

    public function scopeEnTienda(Builder $q, int $tiendaId): Builder
    {
        return $q->whereHas('tiendas', fn ($t) => $t->where('tiendas.id', $tiendaId));
    }

    /** vigente | programada | terminada | apagada — para la lista. */
    public function estado(?string $hoy = null): string
    {
        $hoy ??= self::hoy();
        if (! $this->activa) return 'apagada';
        if ($this->fecha_fin->toDateString() < $hoy) return 'terminada';
        if ($this->fecha_inicio->toDateString() > $hoy) return 'programada';
        return 'vigente';
    }

    /** ¿Alguno de sus productos o versiones es el de esta línea? (Ver PromocionProducto::leAplicaA.) */
    public function leAplicaA(int $productoId, ?int $configId, ?int $varianteId): bool
    {
        return $this->objetivos->contains(fn (PromocionProducto $o) => $o->leAplicaA($productoId, $configId, $varianteId));
    }

    /** Cuánto queda una unidad que valía $lista. Nunca menos de 0 ni más de $lista. */
    public function precioCon(float $lista): float
    {
        $valor = (float) $this->valor;
        $queda = match ($this->tipo) {
            'porcentaje' => $lista - round($lista * $valor / 100),
            'monto'      => $lista - $valor,
            'precio'     => min($lista, $valor),
            default      => $lista,
        };
        return max(0, min($lista, $queda));
    }
}
