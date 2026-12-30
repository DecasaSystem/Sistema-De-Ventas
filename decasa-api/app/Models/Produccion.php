<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Produccion extends Model
{
    protected $table = 'produccion';

    public $timestamps = false;

    /**
     * La tela apartada por la pieza sigue a su estado: terminada, se
     * descuenta; cancelada, se suelta.
     *
     * Va aquí y no en cada sitio que cierra o cancela una producción porque
     * son varios (completar el último paso, cambiar el estado a mano, la
     * pieza de Reserva) y basta olvidar uno para que la tela quede apartada
     * para siempre. Lo que cambia estado por consulta directa —cancelar la
     * orden entera— suelta la tela por su cuenta.
     */
    protected static function booted(): void
    {
        // Por dónde se puede pasar de un estado a otro: ver EstadosProduccion.
        static::updating(fn (Produccion $p) => \App\Support\EstadosProduccion::vigilar($p));

        static::updated(function (Produccion $p) {
            if (! $p->wasChanged('estado')) return;

            $termino = in_array($p->estado, ['listo', 'entregado'], true);
            $cancelo = $p->estado === 'cancelado';
            if (! $termino && ! $cancelo) return;

            // El prefabricado que usaba (el esqueleto) vuelve a la fábrica.
            // Las cancelaciones por consulta directa lo llaman por su cuenta.
            if ($cancelo) {
                \App\Services\MovimientoPrefabricado::devolverDe([$p->id], auth()->id());
            }

            // La reserva cuelga del ítem de la orden, o de la producción
            // misma cuando se fabrica para la Reserva sin orden.
            if ($p->orden_item_id) {
                $termino
                    ? \App\Services\ConsumoTelas::consumirItem((int) $p->orden_item_id)
                    : \App\Services\ConsumoTelas::liberarItem((int) $p->orden_item_id);
            } elseif ($p->esReserva()) {
                $termino
                    ? \App\Services\ConsumoTelas::consumirProduccion((int) $p->id)
                    : \App\Services\ConsumoTelas::liberarProduccion((int) $p->id);
            }

            // Los materiales de la receta (madera, espuma, herrajes…), igual que la tela.
            $mat = \App\Services\Materiales\ConsumoMateriales::class;
            if ($p->orden_item_id) {
                $termino ? $mat::consumirItem((int) $p->orden_item_id) : $mat::liberarItem((int) $p->orden_item_id);
            } elseif ($p->esReserva()) {
                $termino ? $mat::consumirProduccion((int) $p->id) : $mat::liberarProduccion((int) $p->id);
            }
        });

        /**
         * Una pieza que había vuelto de despacho deja de estar "volviendo" el
         * día que vuelve a quedar lista. Se cierra aquí y no donde se cierra
         * la producción por la misma razón que la tela: son varios los sitios
         * que la dan por terminada, y basta olvidar uno para que el retorno
         * quede abierto para siempre y la bandeja del supervisor mienta.
         */
        static::updated(function (Produccion $p) {
            if (! $p->wasChanged('estado')) return;
            if (! in_array($p->estado, ['listo', 'entregado', 'en_reserva', 'cancelado'], true)) return;
            // Las pruebas montan el esquema a mano y casi ninguna tiene esta
            // tabla; sin ella no hay retorno que cerrar.
            if (! \App\Support\Esquema::tabla('produccion_retornos')) return;

            ProduccionRetorno::where('produccion_id', $p->id)
                ->abiertos()
                ->update(['resuelto_at' => now()]);
        });
    }

    /** Las veces que esta pieza volvió de despacho al taller. */
    public function retornos()
    {
        return $this->hasMany(ProduccionRetorno::class, 'produccion_id');
    }

    protected $fillable = [
        'orden_item_id',
        'destino',
        'producto_id',
        'variante_id',
        'combo_config_id',
        'variante_detalle',
        'cantidad',
        'specs',
        'creado_por',
        'depositado_at',
        'fecha_inicio',
        'fecha_compromiso',
        'fecha_real',
        'estado',
        'motivo_retraso',
        'despachado_por',
        // La fabricación que terminó en Prefabricados (2026-12-11).
        'prefabricado_id',
        // A qué fila de Prefabricados vuelve si se mandó a reponer (2026-12-14).
        'para_prefabricado_id',
        // Programación de producción (2026-12-22): de qué plan es, qué día arranca y
        // los pasos y quién hace cada uno (se aplican al arrancar).
        'programacion_id',
        'programada_para',
        'plan',
    ];

    protected function casts(): array
    {
        return [
            'fecha_inicio'      => 'date',
            'fecha_compromiso'  => 'date',
            'fecha_real'        => 'date',
            'specs'             => 'array',
            'depositado_at'     => 'datetime',
            // Orden de producción (2026-12-22): cuándo el taller dijo lo que de verdad gastó.
            'consumo_confirmado_at' => 'datetime',
            'programada_para'   => 'date',
            'plan'              => 'array',
        ];
    }

    public function ordenItem()
    {
        return $this->belongsTo(OrdenItem::class, 'orden_item_id');
    }

    public function pasos()
    {
        return $this->hasMany(ProduccionPaso::class, 'produccion_id')->orderBy('orden');
    }

    public function pasoActual()
    {
        return $this->hasOne(ProduccionPaso::class, 'produccion_id')
            ->whereIn('estado', ['en_proceso', 'pendiente'])
            ->orderBy('orden');
    }

    public function despachador()
    {
        return $this->belongsTo(Usuario::class, 'despachado_por');
    }

    /** Lo que se produce cuando la pieza no viene de una venta (destino=reserva). */
    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function variante()
    {
        return $this->belongsTo(ProductoVariante::class, 'variante_id');
    }

    public function comboConfig()
    {
        return $this->belongsTo(ProductoVarianteConfig::class, 'combo_config_id');
    }

    /**
     * La medida de la pieza para su fila de Prefabricados: la opción del
     * combo (la medida de una cama) o, si no, la medida de la variante. Sin
     * nada, null (la fila sin medida).
     */
    public function medidaParaPrefabricado(): ?string
    {
        $cfg = $this->comboConfig;
        if ($cfg && $cfg->opcion) return $cfg->opcion->nombre;

        return $this->variante?->medida ?: null;
    }

    /** El prefabricado al que entró la pieza, si terminó en Prefabricados. */
    public function prefabricado()
    {
        return $this->belongsTo(Prefabricado::class, 'prefabricado_id');
    }

    /** La programación del taller de la que hace parte (2026-12-22). */
    public function programacion()
    {
        return $this->belongsTo(ProgramacionProduccion::class, 'programacion_id');
    }

    /**
     * Las piezas que hoy son trabajo del taller: no han salido (ni canceladas,
     * ni entregadas, ni en la Reserva) y su orden sigue viva. Una pieza cuya
     * orden se canceló o se entregó, o cuyo producto salió de la orden, no es
     * trabajo de nadie aunque le haya quedado un paso abierto. Las de la
     * Reserva no tienen orden. Es la regla de Carga de trabajo y del filtro por
     * paso de Producción: las dos pantallas cuentan lo mismo.
     */
    public function scopeEnElTaller($query)
    {
        return $query
            ->whereIn('produccion.estado', \App\Services\CargaDeTrabajo::ESTADOS_PIEZA_EN_TALLER)
            ->where(function ($q) {
                $q->whereNull('produccion.orden_item_id')
                  ->orWhereHas('ordenItem', fn ($i) => $i->whereNull('devuelto_en')
                      ->whereHas('orden', fn ($o) => $o->whereIn('estado', \App\Services\CargaDeTrabajo::ESTADOS_ORDEN_ABIERTA)));
            });
    }

    /**
     * Las piezas que están en un paso del taller (usuario, 2026-12-23: "saber
     * cuáles están en ebanistería o tapicería").
     *  - `ahora`: ese paso es el que se está haciendo (el paso en proceso).
     *  - `despues`: todavía les falta ese paso, pero van en otro (lo que le
     *    llega a ese proceso: su cola).
     * Los pasos se crean y se renombran en Producción → Procesos: se busca por
     * la clave, que no cambia al renombrar.
     */
    public function scopeEnElPaso($query, string $clave, string $modo = 'ahora')
    {
        $estadoPaso = $modo === 'despues' ? 'pendiente' : 'en_proceso';

        return $query
            // Una pieza sin arrancar no está en ningún paso todavía.
            ->where('produccion.estado', '!=', 'pendiente')
            ->whereHas('pasos', fn ($p) => $p->where('tipo_proceso', $clave)->where('estado', $estadoPaso));
    }

    /**
     * Buscar una pieza como la nombra la gente: por el cliente, el producto o el
     * número de la orden (usuario, 2026-12-29: buscaba al cliente y no salía).
     *
     * Palabra por palabra, en cualquier orden y repartidas entre el cliente y el
     * producto: "sofá pérez" es el sofá de Pérez, que con tantos productos que se
     * llaman igual es lo que uno quiere. Antes se buscaba el texto pegado, no
     * salían los diseños especiales (su nombre va en el renglón, no en el
     * catálogo) ni las órdenes con solo el nombre del contacto.
     *
     *   1328 / #1328     la orden, y las que empiezan así.
     *   R-1098, FV2-45   la de esa serie.
     */
    public function scopeBuscar($query, string $texto)
    {
        $limpio = mb_strtolower(trim(ltrim(trim($texto), '#')));
        if ($limpio === '') return $query;

        $serie = preg_match('/^(fv2|[a-z]+)[\s-]*(\d+)$/', $limpio, $m) ? [mb_strtoupper($m[1]), (int) $m[2]] : null;

        return $query->where(function ($q) use ($limpio, $serie) {
            $q->where(function ($todas) use ($limpio) {
                foreach (preg_split('/\s+/u', $limpio) as $palabra) {
                    $como = ["%{$palabra}%"];
                    $todas->where(fn ($una) => $una
                        // Las piezas para la Reserva no tienen orden: el producto
                        // cuelga de la pieza (2026-12-23).
                        ->whereHas('producto', fn ($p) => $p->whereRaw('LOWER(nombre) LIKE ?', $como))
                        ->orWhereHas('ordenItem', fn ($i) => $i->where(fn ($r) => $r
                            ->whereRaw("LOWER(COALESCE(orden_items.nombre_custom, '')) LIKE ?", $como)
                            ->orWhereHas('producto', fn ($p) => $p->whereRaw('LOWER(nombre) LIKE ?', $como))
                            ->orWhereHas('orden', fn ($o) => $o->where(fn ($c) => $c
                                ->whereRaw("LOWER(COALESCE(ordenes.contacto_nombre, '')) LIKE ?", $como)
                                ->orWhereHas('cliente', fn ($n) => $n->whereRaw('LOWER(nombre) LIKE ?', $como)))))));
                }
            });

            if (ctype_digit($limpio)) {
                $q->orWhereHas('ordenItem.orden', fn ($o) => $o->where(fn ($n) => $n
                    ->whereRaw('CAST(numero_orden AS CHAR) LIKE ?', ["{$limpio}%"])
                    ->orWhereRaw('CAST(serie_numero AS CHAR) LIKE ?', ["{$limpio}%"])));
            } elseif ($serie) {
                $q->orWhereHas('ordenItem.orden', fn ($o) => $o->where('serie', $serie[0])->where('serie_numero', $serie[1]));
            }
        });
    }

    /** ¿Está programada y todavía no le llega su día (o no ha arrancado)? */
    public function esperaSuDia(): bool
    {
        // `arrancada_at` en el plan: ya le llegó su día (una sin pasos se queda
        // pendiente como en Producir, pero ya no espera nada).
        return $this->estado === 'pendiente' && $this->programada_para !== null
            && is_array($this->plan) && empty($this->plan['arrancada_at']);
    }

    public function creador()
    {
        return $this->belongsTo(Usuario::class, 'creado_por');
    }

    /** ¿Se fabrica para la Reserva de Fábrica en vez de para una orden? */
    public function esReserva(): bool
    {
        return $this->destino === 'reserva';
    }

    /** El nombre del producto, venga de la orden o de las columnas directas. */
    public function productoNombre(): ?string
    {
        return $this->ordenItem?->producto?->nombre
            ?? $this->ordenItem?->nombre_custom
            ?? $this->producto?->nombre;
    }

    /**
     * Borra piezas con todo lo que cuelga de ellas y no se va solo: los
     * retornos de despacho (apuntan a un paso, por eso van primero) y los
     * pasos (sus trabajadores y calificaciones se van en cascada). La tela
     * apartada se va en cascada y una garantía queda sin la pieza.
     *
     * Una sola puerta para borrar del taller: al eliminar una orden (venta o
     * borrador) y al eliminar en Producción una pieza cancelada. Antes el
     * borrador borraba la pieza sin sus pasos y la base lo frenaba.
     */
    /**
     * Le pone al taller la nueva fecha de entrega de un producto.
     *
     * Si el aviso de las 7 a. m. ya había marcado la pieza "retrasado" (su
     * fecha venció estando en proceso) y ahora se le da una fecha que todavía
     * no llega, deja de estar retrasada y vuelve a "en proceso" (el aviso solo
     * pasa a retrasado lo que estaba en proceso). Antes quedaba "retrasado"
     * para siempre y Reportes → Atrasos la seguía contando (#1328, 2026-12-07).
     */
    public static function moverFechaCompromiso(int $ordenItemId, ?string $fecha): void
    {
        static::where('orden_item_id', $ordenItemId)->update(['fecha_compromiso' => $fecha]);

        if ($fecha && substr($fecha, 0, 10) >= \App\Services\RangoFechas::hoyTexto()) {
            static::where('orden_item_id', $ordenItemId)->where('estado', 'retrasado')
                ->update(['estado' => 'en_proceso']);
        }
    }

    public static function borrarConLoQueCuelga(iterable $ids): void
    {
        $ids = collect($ids)->filter()->values();
        if ($ids->isEmpty()) return;

        // Si alguna usaba un prefabricado que no se había devuelto, vuelve.
        \App\Services\MovimientoPrefabricado::devolverDe($ids, auth()->id(), 'se borró');

        if (\App\Support\Esquema::tabla('produccion_retornos')) {
            \Illuminate\Support\Facades\DB::table('produccion_retornos')->whereIn('produccion_id', $ids)->delete();
        }
        \Illuminate\Support\Facades\DB::table('produccion_pasos')->whereIn('produccion_id', $ids)->delete();
        static::whereIn('id', $ids)->delete();
    }

    public function diasRestantes(): int
    {
        // Días enteros de calendario: en Carbon 3 diffInDays da decimales
        // (la hora de ahora contra la medianoche del compromiso).
        return (int) \App\Services\RangoFechas::hoy()->diffInDays(
            \Carbon\Carbon::parse($this->fecha_compromiso)->startOfDay(), false
        );
    }
}
