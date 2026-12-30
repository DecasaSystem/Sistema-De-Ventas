<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

class Orden extends Model
{
    use Auditable;

    protected $table = 'ordenes';

    /**
     * Estados que NO son una venta: la cotización es una propuesta que el
     * cliente todavía no acepta, y el borrador es una venta sin cerrar.
     * Excluir en estadísticas, reportes, comisiones y cartera.
     */
    public const ESTADOS_NO_COMERCIALES = ['cotizacion', 'borrador'];

    /**
     * Lo que NO cuenta en Reportes ni en Finanzas: lo que no es venta y lo
     * cancelado. Una orden cancelada conserva su `valor_total` y sus pagos,
     * y con solo ESTADOS_NO_COMERCIALES el "Total vendido" del Resumen las
     * seguía sumando, mientras el resumen mensual y la cartera ya las sacaban:
     * dos pantallas, dos cifras para el mismo mes. Decisión del dueño
     * (2026-10-09): los reportes no cuentan órdenes canceladas, ni lo vendido
     * ni lo cobrado de ellas.
     */
    public const ESTADOS_FUERA_DE_REPORTES = ['cancelado', 'cotizacion', 'borrador'];

    /**
     * Lo que NO cuenta en la plata que entró y salió por fecha de pago
     * ("cobrado" de Reportes, cobranza del período, flujo de caja de Finanzas).
     *
     * Aquí la orden cancelada SÍ cuenta (usuario, 2026-11-19: "es plata que ya
     * no está"). Antes, al cancelar, sus abonos desaparecían de los meses en
     * que entraron —aunque la tienda todavía tenía la plata— y el día en que se
     * le devolvía al cliente no se veía nada. Ahora el anticipo cuenta el día
     * que entró y la devolución (pago negativo `tipo = reembolso`) resta el
     * día que sale, como en la Caja de la tienda. Lo VENDIDO no cambia: una
     * cancelada sigue sin ser venta (ESTADOS_FUERA_DE_REPORTES).
     *
     * Solo en lo de la empresa y la tienda. Lo de cada persona (ranking,
     * estadísticas del vendedor) sigue sin la cancelada: no es una venta suya.
     */
    public const ESTADOS_FUERA_DE_LO_COBRADO = ['cotizacion', 'borrador'];

    /**
     * Estados en los que una orden NO tiene stock apartado.
     *
     * Los tres primeros porque ya se soltó —se entregó, se canceló o se
     * devolvió—; los otros dos porque todavía no se ha apartado nada: un
     * borrador y una cotización solo tocan inventario al confirmarse
     * (`OrdenController::completarBorrador`, `CotizacionController::convertir`).
     *
     * Vive aquí porque la misma lista la necesitan tres sitios que tienen que
     * decir lo mismo: quién lista las reservas, quién audita los descuadres y
     * quién suelta la reserva al cancelar. Cuando cada uno llevaba su propia
     * copia se desincronizaban, y de ahí salían los apartados fantasma que
     * nadie lograba explicar.
     */
    public const ESTADOS_SIN_RESERVA = [
        'entregado', 'cancelado', 'devuelto', 'cotizacion', 'borrador',
    ];

    protected $fillable = [
        // Lo que el vendedor puso del anticipo en un borrador (no es plata recibida).
        'anticipo_borrador',
        'cliente_id',
        'vendedor_id',
        'tienda_id',
        'tienda_abonada_id',
        'canal',
        'entrega_inmediata',
        'recoge_en_tienda',
        'es_separado',
        'tipo',
        'estado',
        'confirmada_en',
        'cotizada_en',
        'numero_orden',
        'serie',
        'serie_numero',
        'motivo_serie',
        'grupo_secuencia',
        // La referencia que tenía una orden anulada cuyo número se soltó para
        // correr las siguientes (ver NumeracionOrdenes::liberarYCorrer()).
        'numero_anulado',
        'cotizacion_estado',
        'cotizacion_numero',
        'cotizacion_valida_hasta',
        'motivo_perdida',
        // Embudo (2026-12-23): motivo de la lista, cuándo se marcó y de qué chat salió.
        'motivo_perdida_lista', 'perdida_at', 'conversacion_wa_id',
        'contacto_nombre',
        'contacto_telefono',
        'contacto_email',
        'valor_total',
        'descuento_total',
        'descuento_condicionado',
        'costo_envio',
        'descuento_condicionado_pct',
        'descuento_condicionado_revertido_at',
        'anticipo_pct',
        'notas',
        'fecha_sugerida_vendedor',
        'fecha_taller_sugerida',   // prometió antes de lo que alcanzaba el taller (2026-12-22)
        'es_compartida',
        // FV2 cuya comisión no se divide por 1,19 (ver la migración fv2_sin_descontar_iva).
        'sin_descontar_iva',
        'covendedor_id',
        'factura_foto_url',
        // Todas las fotos del comprobante; factura_foto_url lleva la primera.
        'factura_fotos',
        'firma_url',
        'anexo_foto_url',
        // La declaración de diseños especiales firmada en papel (la de la
        // tienda sin firmar en el sistema), como la foto del anexo.
        'declaracion_foto_url',
        'direccion_envio',
        'ciudad_envio',
        'departamento_envio',
        'listo_entrega_at',
        'tienda_vendedor_id',
        'clave_envio',
    ];

    /**
     * De qué tienda era el vendedor cuando vendió.
     *
     * Una venta digital cuenta para la tienda del vendedor, no para la de la
     * orden (ver ComisionController::tiendaParaComision). Se miraba su tienda
     * de HOY, y esa cuenta se rehace con cada pago, cambio de canal o
     * "Recalcular": Manuela vendió el 31 de agosto en Tienda Virtual, pasó al
     * Norte el 1 de septiembre, y su venta de agosto terminó sumándole al
     * Norte. Se guarda al crear la orden y cuando cambia el vendedor.
     *
     * Es la tienda donde TRABAJABA ese día, no la de su ficha: una venta por
     * WhatsApp de quien está cubriendo en el Norte es del Norte, como su meta
     * en Mis estadísticas (usuario, 2026-12-22). Ver Usuario::tiendaDeTrabajo.
     */
    protected static function booted(): void
    {
        static::creating(function (Orden $o) {
            if ($o->vendedor_id && ! $o->tienda_vendedor_id && self::guardaTiendaVendedor()) {
                $o->tienda_vendedor_id = Usuario::tiendaDeTrabajoDe((int) $o->vendedor_id);
            }
        });

        static::updating(function (Orden $o) {
            // Por dónde se puede pasar de un estado a otro: ver EstadosOrden.
            \App\Support\EstadosOrden::vigilar($o);

            if ($o->isDirty('vendedor_id') && ! $o->isDirty('tienda_vendedor_id') && self::guardaTiendaVendedor()) {
                $o->tienda_vendedor_id = $o->vendedor_id
                    ? self::tiendaDelVendedorEnLaFecha($o)
                    : null;
            }
        });

        // Una cotización o un borrador que pasa a venta: el costo de fabricación que se congela
        // es el de hoy, no el del día en que se cotizó (Costos, CostoDeItem).
        static::updated(function (Orden $o) {
            if ($o->wasChanged('estado')
                && in_array($o->getOriginal('estado'), self::ESTADOS_NO_COMERCIALES, true)
                && ! in_array($o->estado, self::ESTADOS_NO_COMERCIALES, true)) {
                try {
                    \App\Services\Costos\CostoDeItem::recongelarOrden($o->id);
                } catch (\Throwable $e) {
                    \Log::warning('recongelarOrden', ['orden' => $o->id, 'err' => $e->getMessage()]);
                }
            }
        });
    }

    /**
     * Lo que va en `Orden::create` para la clave del envío (ver
     * OrdenController::ordenYaEnviada): nada si no vino o si la columna no
     * existe. Si la migración no hubiera corrido, crear órdenes tiene que
     * seguir funcionando —solo sin esta protección—.
     */
    public static function conClaveEnvio(?string $clave): array
    {
        return $clave && self::tieneClaveEnvio() ? ['clave_envio' => $clave] : [];
    }

    public static function tieneClaveEnvio(): bool
    {
        return \App\Support\Esquema::columna('ordenes', 'clave_envio');
    }

    /**
     * Si la columna existe: en las pruebas con esquema propio puede no estar.
     * Sin caché a propósito: las pruebas cambian de esquema en el mismo
     * proceso, y es una consulta solo al crear una orden o cambiarle vendedor.
     */
    private static function guardaTiendaVendedor(): bool
    {
        return \App\Support\Esquema::columna('ordenes', 'tienda_vendedor_id');
    }

    protected function casts(): array
    {
        return [
            'valor_total'      => 'decimal:2',
            'descuento_total'  => 'decimal:2',
            'descuento_condicionado' => 'decimal:2',
            'costo_envio'      => 'decimal:2',
            // Los porcentajes viajan como número, no como "50.00".
            //
            // `decimal:2` los serializa a texto con dos decimales, y la
            // pantalla los pintaba tal cual: el campo "% de anticipo sugerido"
            // decía 50,00 y el aviso del descuento, "5,00%". Nadie escribe
            // medio punto porcentual, así que esos dos ceros solo estorban al
            // leer. La columna sigue siendo decimal en la base: esto es cómo
            // sale, no cómo se guarda.
            'descuento_condicionado_pct' => 'float',
            'descuento_condicionado_revertido_at' => 'datetime',
            'anticipo_pct'     => 'float',
            'es_compartida'    => 'boolean',
            'sin_descontar_iva' => 'boolean',
            // No suma a la meta ni al pool y no paga comisión (la pone un
            // supervisor: ver la migración ordenes_fuera_del_pool). No va en
            // $fillable: solo se cambia por su ruta, con motivo.
            'fuera_del_pool'   => 'boolean',
            'fuera_del_pool_at' => 'datetime',
            'entrega_inmediata' => 'boolean',
            'recoge_en_tienda' => 'boolean',
            'es_separado'      => 'boolean',
            'listo_entrega_at' => 'datetime',
            'factura_fotos'    => 'array',
            'anticipo_borrador' => 'array',
            'confirmada_en'    => 'datetime',
            'cotizada_en'      => 'datetime',
            'cotizacion_valida_hasta' => 'date',
            'fecha_sugerida_vendedor' => 'date',
            'fecha_taller_sugerida'   => 'date',
        ];
    }

    protected $appends = ['esta_vencida', 'cotizacion_ref', 'contacto_display', 'referencia'];

    // ── Descuentos ───────────────────────────────────────────────────────────

    /**
     * Subtotal antes de cualquier descuento. El monto es la fuente de verdad,
     * así que el subtotal se reconstruye sumándolos de vuelta.
     */
    /**
     * Cuándo se entrega la orden completa: la fecha más lejana de sus ítems,
     * porque el cliente recibe todo cuando esté listo el último.
     *
     * Null si todavía falta asignarle fecha a alguno — media orden con fecha
     * no es una fecha de entrega, y decir la del primero prometería algo que
     * no se va a cumplir.
     *
     * Requiere `items` cargada.
     */
    public function fechaEntregaEstimada(): ?\Carbon\Carbon
    {
        // Solo lo que el cliente va a recibir: lo que devolvió para cambiarlo
        // ya no se entrega, y mirarlo dejaría la orden sin fecha para siempre.
        $items = $this->items->filter->estaVivo();

        // Lo que ya tiene en la casa no necesita fecha: solo falta la de lo
        // que está por entregar.
        $falta = fn ($i) => empty($i->fecha_entrega_prom)
            && $this->estado !== 'entregado' && (int) $i->cantidad > (int) ($i->cantidad_entregada ?? 0);
        if ($items->contains($falta)) return null;

        $items = $items->filter(fn ($i) => ! empty($i->fecha_entrega_prom));
        if ($items->isEmpty()) return null;

        return $items
            ->map(fn ($i) => \Carbon\Carbon::parse($i->fecha_entrega_prom))
            ->sortDesc()
            ->first();
    }

    /**
     * La fecha que muestra la tarjeta de la lista de órdenes, para no tener que
     * entrar a cada una (usuario, 2026-12-23). Si va atrasada, la más vieja de
     * lo que se le quedó debiendo: con un producto vencido y otro para enero,
     * decir "enero" al lado de "Atrasado" no explica nada. Si no, la misma del
     * detalle (null = falta ponerle fecha a algo).
     * Necesita los items cargados.
     */
    public function fechaEntregaDeLaTarjeta(?\Carbon\CarbonInterface $hoy = null): ?\Carbon\Carbon
    {
        if (! $this->estaAtrasada($hoy)) return $this->fechaEntregaEstimada();

        return $this->items->filter(fn (OrdenItem $i) => $i->estaAtrasado($hoy))
            ->map(fn (OrdenItem $i) => \Carbon\Carbon::parse($i->fecha_entrega_prom))
            ->sort()
            ->first();
    }

    public function subtotalBruto(): float
    {
        return (float) $this->valor_total
            + (float) $this->descuento_total
            + (float) $this->descuento_condicionado
            - $this->costoEnvio();
    }

    // ── Flete (costo de envío) ───────────────────────────────────────────────
    //
    // Usuario, 2026-12-04: el flete se le cobra al cliente como un agregado de
    // la orden. Va DENTRO de `valor_total` (es lo que el cliente paga: saldo,
    // cartera, el 50 %, los pagos y las entregas lo cobran sin cambiar nada) y
    // aparte en `costo_envio`, porque:
    //  - no es venta: no suma a la meta, al pool, al 5 % ni a "lo vendido" de
    //    Reportes y Estadísticas (usuario, mismo día);
    //  - ningún descuento lo rebaja (ni el general ni el de efectivo): se suma
    //    al final, entero.
    // Para "cuánto se vendió" usar `valorSinEnvio()` / `sqlValorSinEnvio()`,
    // nunca `valor_total` a secas.

    /** El flete de la orden (0 si no tiene, o si la base no tiene la columna). */
    public function costoEnvio(): float
    {
        return round(max(0.0, (float) ($this->costo_envio ?? 0)), 2);
    }

    /** Lo que vale la venta sin el flete: la base de bonificación y de lo vendido. */
    public function valorSinEnvio(): float
    {
        return max(0.0, (float) $this->valor_total - $this->costoEnvio());
    }

    /**
     * SQL de `valorSinEnvio()` para sumar ventas en una consulta. Si la base
     * todavía no tiene la columna (pruebas con esquemas a mano), es el total.
     */
    public static function sqlValorSinEnvio(string $alias = 'ordenes'): string
    {
        $col = $alias !== '' ? "{$alias}." : '';

        return \App\Support\Esquema::columna('ordenes', 'costo_envio')
            ? "({$col}valor_total - COALESCE({$col}costo_envio, 0))"
            : "{$col}valor_total";
    }

    /**
     * Porcentaje que representa el descuento comercial. Es informativo: el monto
     * manda, y recalcular desde este % daría una cifra ligeramente distinta.
     */
    public function getDescuentoPctAttribute(): float
    {
        $base = $this->subtotalBruto();
        return $base > 0 ? round((float) $this->descuento_total / $base * 100, 1) : 0.0;
    }

    // ── Descuento condicionado al medio de pago ──────────────────────────────

    /** Medios de pago que conservan el descuento. Tarjeta y "otro" no lo dan. */
    public const METODOS_CON_DESCUENTO = ['efectivo', 'transferencia'];

    /**
     * Medios de pago que cobran comisión de franquicia (el 5,5%): la tarjeta
     * y Addi. De esa plata la empresa recibe menos, y nadie comisiona sobre
     * lo que se queda el intermediario.
     */
    public const METODOS_CON_FRANQUICIA = ['tarjeta', 'addi'];

    /**
     * Deja por fuera de una consulta las órdenes marcadas "fuera del pool":
     * no suman a la meta ni al pool de su tienda y no pagan comisión.
     *
     * Dueño, 2026-10-23: en Decasa Norte las ventas de Jessica Rincón ya se le
     * pagaron aparte y las FV2 de Margarita no son del equipo, pero estaban
     * armando el pool. Es una marca por orden, no una regla de tienda: las
     * demás ventas y las demás tiendas se calculan igual que siempre.
     *
     * Toda consulta de comisiones que sume ventas pasa por aquí. Si la base
     * todavía no tiene la columna (pruebas con esquemas a mano), no filtra.
     *
     * @param \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder $q
     */
    public static function sinLasFueraDelPool($q, string $alias = 'o')
    {
        if (! \App\Support\Esquema::columna('ordenes', 'fuera_del_pool')) return $q;

        return $q->where(fn ($w) => $w->whereNull("$alias.fuera_del_pool")->orWhere("$alias.fuera_del_pool", false));
    }

    /**
     * ¿La orden todavía tiene descuento condicionado que se pueda perder?
     */
    public function tieneDescuentoCondicionadoVivo(): bool
    {
        return (float) $this->descuento_condicionado > 0
            && $this->descuento_condicionado_revertido_at === null;
    }

    /**
     * Un medio de pago hace perder el descuento si no es efectivo ni transferencia.
     */
    public static function metodoPierdeDescuento(?string $metodo): bool
    {
        return $metodo !== null && ! in_array($metodo, self::METODOS_CON_DESCUENTO, true);
    }

    /**
     * Cuánto costaría la orden si se pierde el descuento condicionado.
     */
    public function valorSinDescuentoCondicionado(): float
    {
        return (float) $this->valor_total + (float) $this->descuento_condicionado;
    }

    // ── Series especiales ────────────────────────────────────────────────────

    /** Serie de órdenes con descuento especial. */
    public const SERIE_FV2 = 'FV2';

    /**
     * Las restauraciones llevan su propia numeración (R-1092) y no gastan
     * consecutivo de venta: no son una venta de mueble, son un trabajo sobre
     * un mueble del cliente.
     *
     * Solo las órdenes que son ÍNTEGRAMENTE restauración. Si además se le
     * vende algo, es una venta con un arreglo incluido y lleva número normal.
     */
    public const SERIE_RESTAURACION = 'R';

    /**
     * No es una serie real: nunca se guarda en `serie`. Es el valor que se le
     * manda a NumeracionOrdenes::convertir() para decir "sácala de FV2/R y
     * dale número de venta normal de su tienda" — el otro sentido de la
     * corrección, para cuando la equivocación fue marcarla como serie
     * especial de más.
     */
    public const SERIE_NORMAL = 'NORMAL';

    /**
     * Cómo se nombra esta orden donde sea que se muestre: "FV2-3" si es de
     * serie especial, "#4261" si es una orden normal. Evita que las FV2
     * aparezcan como "#" vacío por no tener numero_orden.
     */
    public function getReferenciaAttribute(): string
    {
        // Se anuló y su número se le dio a la siguiente: ya no es de nadie,
        // pero hay que seguir sabiendo cuál era para encontrarla.
        if ($this->numero_anulado) {
            return 'Anulada (era ' . $this->numero_anulado . ')';
        }
        if ($this->serie && $this->serie_numero) {
            return $this->serie . '-' . $this->serie_numero;
        }
        if ($this->cotizacion_numero && $this->estado === 'cotizacion') {
            return 'COT-' . $this->cotizacion_numero;
        }
        // Sin consecutivo todavía: el número se gasta cuando la venta es de
        // verdad. Mostrar el id de la tabla no le dice nada a nadie.
        if ($this->numero_orden === null) {
            if ($this->estado === 'borrador')             return 'Borrador';
            // Esperando el precio del taller: si el cliente no acepta, no se
            // quema ningún consecutivo.
            if ($this->estado === 'pendiente_cotizacion') return 'Sin número — esperando precio';
        }

        return '#' . ($this->numero_orden ?? $this->id);
    }

    public function getEsDescuentoEspecialAttribute(): bool
    {
        return $this->serie === self::SERIE_FV2;
    }

    // ── Cotizaciones ─────────────────────────────────────────────────────────

    /**
     * Órdenes que cuentan como venta. Excluye cotizaciones (el cliente todavía
     * no compra) y borradores (falta cerrar el papeleo). Usar en estadísticas,
     * reportes, comisiones y cartera.
     */
    public function scopeComerciales($query)
    {
        return $query->whereNotIn('estado', ['cotizacion', 'borrador']);
    }

    /** Estados en los que una orden nunca sale "Atrasado". */
    public const ESTADOS_SIN_ATRASO = ['entregado', 'cancelado', 'devuelto'];

    /**
     * ¿La orden está atrasada? Sigue abierta y algún producto que el cliente
     * TODAVÍA no tiene ya pasó su fecha de entrega. Lo ya entregado no cuenta:
     * en una entrega parcial, lo que salió a tiempo no deja la orden atrasada
     * por lo que queda para después (#1328, usuario, 2026-12-07).
     * Una sola regla para la lista, el detalle, el filtro, Reportes y el aviso
     * diario: si se cambia aquí, cambiar también scopeAtrasadas.
     * Necesita los items cargados.
     */
    public function estaAtrasada(?\Carbon\CarbonInterface $hoy = null): bool
    {
        if (in_array($this->estado, self::ESTADOS_SIN_ATRASO, true)) return false;
        // Separado: el cliente todavía no dice para cuándo (usuario, 2026-12-11).
        if ($this->es_separado) return false;
        $hoy ??= \App\Services\RangoFechas::hoy();

        return $this->items->contains(fn (OrdenItem $i) => $i->estaAtrasado($hoy));
    }

    /**
     * La misma regla que estaAtrasada(), en la consulta (filtro "Atrasadas").
     * Un separado no necesita filtro aparte: sus productos no tienen fecha.
     */
    public function scopeAtrasadas($query)
    {
        return $query->whereNotIn('estado', self::ESTADOS_SIN_ATRASO)
            ->whereHas('items', fn ($q) => $q->porEntregar()
                ->whereDate('fecha_entrega_prom', '<', \App\Services\RangoFechas::hoyTexto()));
    }

    /**
     * Lo que se mira cuando se pregunta "¿qué toca entregar?": lo que está en
     * espera y lo que ya va tarde, en el estado que esté (usuario, 2026-12-23).
     */
    public function scopeEsperaOAtrasadas($query)
    {
        return $query->where(fn ($q) => $q->where('ordenes.estado', 'pendiente_anticipo')
            ->orWhere(fn ($o) => $o->atrasadas()));
    }

    /**
     * Por fecha de entrega, con la MISMA fecha que dice la tarjeta
     * (fechaEntregaDeLaTarjeta): la vencida más vieja si va atrasada; si no, la
     * del último producto. Las que no tienen fecha van siempre al final, en los
     * dos sentidos: no se sabe cuándo salen.
     */
    public function scopePorFechaDeEntrega($query, bool $lejanasPrimero = false)
    {
        $items = 'FROM orden_items oi WHERE oi.orden_id = ordenes.id AND oi.devuelto_en IS NULL';
        $falta = 'oi.cantidad > COALESCE(oi.cantidad_entregada, 0)';
        $fecha = "COALESCE(
            (SELECT MIN(oi.fecha_entrega_prom) $items AND $falta
              AND DATE(oi.fecha_entrega_prom) < ? AND ordenes.estado <> 'devuelto'),
            CASE WHEN EXISTS (SELECT 1 $items AND $falta AND oi.fecha_entrega_prom IS NULL) THEN NULL
                 ELSE (SELECT MAX(oi.fecha_entrega_prom) $items) END)";
        $hoy = \App\Services\RangoFechas::hoyTexto();

        return $query->orderByRaw("$fecha IS NULL", [$hoy])
            ->orderByRaw($fecha . ($lejanasPrimero ? ' DESC' : ' ASC'), [$hoy])
            // Con la misma fecha, siempre en el mismo orden: si no, al bajar la
            // lista por páginas una orden sale dos veces y otra ninguna.
            ->orderBy('ordenes.id');
    }

    public function scopeCotizaciones($query)
    {
        return $query->where('estado', 'cotizacion');
    }

    /**
     * Las cotizaciones que ve esta persona: el supervisor y quien factura, todas;
     * los demás, las suyas. Una convertida ya es una orden (cambia de estado), así
     * que solo entra si se pide: por eso la pestaña Convertidas salía vacía.
     */
    public function scopeCotizacionesQueVe($query, Usuario $usuario, bool $conConvertidas = false)
    {
        return $query
            ->where(fn ($q) => $q->where('estado', 'cotizacion')
                ->when($conConvertidas, fn ($c) => $c->orWhere('cotizacion_estado', 'convertida')))
            ->when($usuario->rol !== 'supervisor' && ! $usuario->facturacion, fn ($q) => $q->where('vendedor_id', $usuario->id));
    }

    /**
     * Vencida se calcula, no se guarda: así una cotización nunca aparece vigente
     * por error si el job diario no corrió.
     */
    public function getEstaVencidaAttribute(): bool
    {
        if ($this->estado !== 'cotizacion' || ! $this->cotizacion_valida_hasta) {
            return false;
        }
        if (in_array($this->cotizacion_estado, ['convertida', 'perdida'], true)) {
            return false;
        }

        return $this->cotizacion_valida_hasta->endOfDay()->isPast();
    }

    public function getCotizacionRefAttribute(): ?string
    {
        return $this->cotizacion_numero ? 'COT-' . $this->cotizacion_numero : null;
    }

    /**
     * A quién va dirigida: cliente formal si existe, si no el contacto suelto.
     */
    public function getContactoDisplayAttribute(): string
    {
        // Solo lee la relación si ya viene cargada: este accesor está en
        // $appends y se evalúa en cada orden serializada, así que tocar
        // cliente() aquí provocaría una consulta por fila en los listados.
        $nombreCliente = $this->relationLoaded('cliente') ? $this->cliente?->nombre : null;

        return $nombreCliente
            ?? $this->contacto_nombre
            ?? 'Sin datos de contacto';
    }

    public function cliente()
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }

    public function vendedor()
    {
        return $this->belongsTo(Usuario::class, 'vendedor_id');
    }

    public function covendedor()
    {
        return $this->belongsTo(Usuario::class, 'covendedor_id');
    }

    public function tienda()
    {
        return $this->belongsTo(Tienda::class, 'tienda_id');
    }

    /**
     * De qué tipo es una orden, en SQL, para partir la plata en los reportes.
     *
     * Tres cajones que no se solapan, para que la suma de los tres dé
     * exactamente el total y nadie tenga que cuadrar diferencias a mano:
     *
     *   fv2          → la serie con descuento especial. Manda sobre lo demás,
     *                  igual que al numerarla: si lleva FV2 impreso, es FV2.
     *   restauracion → el mueble es del cliente. Se reconoce por la serie R o
     *                  porque TODOS sus ítems son restauración; una que mezcla
     *                  un comedor con una restauración es una venta, que es
     *                  como se numera y como se comisiona.
     *   venta        → todo lo demás.
     *
     * Vive aquí y no repetida en cada consulta porque el resumen, las tiendas,
     * los vendedores y el Excel tienen que partir la plata igual: si una lo
     * hiciera distinto, los reportes dejarían de cuadrar entre ellos.
     */
    public static function sqlTipo(string $alias = 'o'): string
    {
        return "
            CASE
                WHEN {$alias}.serie = '" . self::SERIE_FV2 . "' THEN 'fv2'
                WHEN {$alias}.serie = '" . self::SERIE_RESTAURACION . "' THEN 'restauracion'
                WHEN {$alias}.id IN (
                    SELECT oi.orden_id FROM orden_items oi
                    GROUP BY oi.orden_id HAVING COUNT(*) = SUM(oi.es_restauracion)
                ) THEN 'restauracion'
                ELSE 'venta'
            END
        ";
    }

    /**
     * La misma regla de `sqlTipo` para una orden ya cargada: es restauración
     * si va en la serie R o si TODO lo que lleva son muebles del cliente.
     *
     * El anexo de garantías es de lo que se vende (dueño, 2026-10-16): en una
     * restauración es opcional. Una que mezcla un producto con una
     * restauración es una venta y sí lo pide.
     */
    public function esSoloRestauracion(): bool
    {
        if ($this->serie === self::SERIE_RESTAURACION) return true;

        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();

        return $items->isNotEmpty() && $items->every(fn ($i) => (bool) $i->es_restauracion);
    }

    /**
     * Las tres columnas de plata por tipo, para meter en un SELECT.
     *
     * @param string $monto  qué se suma: el pago cobrado o el valor de la orden
     */
    public static function selectMontosPorTipo(string $monto, string $alias = 'o'): string
    {
        $tipo = self::sqlTipo($alias);

        return "
            COALESCE(SUM(CASE WHEN ($tipo) = 'venta'        THEN $monto ELSE 0 END), 0) AS monto_venta,
            COALESCE(SUM(CASE WHEN ($tipo) = 'restauracion' THEN $monto ELSE 0 END), 0) AS monto_restauracion,
            COALESCE(SUM(CASE WHEN ($tipo) = 'fv2'          THEN $monto ELSE 0 END), 0) AS monto_fv2
        ";
    }

    /** La tienda que ayudo con el contacto y se lleva la mitad de la venta. */
    public function tiendaAbonada()
    {
        return $this->belongsTo(Tienda::class, 'tienda_abonada_id');
    }

    /**
     * Las órdenes que esta persona puede ver.
     *
     * Quien no está limitado a lo suyo —un supervisor— las ve todas. Al
     * vendedor le salen las que vendió y, además, aquellas en las que le toca
     * parte:
     *
     *  - Las que le compartieron como covendedor. Comisiona la mitad de esa
     *    venta, así que no puede ser invisible para él.
     *  - Las que un independiente le abonó a SU tienda. Ahí la mitad de la
     *    comisión se reparte entre todos los que trabajan en la tienda
     *    (ver ComisionController::sincronizarAbonoAlmacen), así que la orden
     *    es tan suya como del que la vendió. El borrador no cuenta: todavía
     *    se está armando y no se ha compartido con nadie.
     *  - Si lleva facturación, las entregadas de su tienda, que es lo que
     *    tiene que facturar.
     *
     * La regla vive aquí y no en cada controlador porque estaba copiada en
     * tres sitios: la lista, el detalle y el módulo de restauraciones. Ahora
     * los tres responden lo mismo, que es lo mínimo para que una orden no
     * aparezca en una pantalla y dé "no autorizado" en la siguiente.
     */
    public function scopeVisiblesPara($query, Usuario $usuario)
    {
        // Un facturador factura lo de TODAS las tiendas: el sistema ya le
        // avisa de cada abono que entra en cualquiera de ellas y le deja
        // tomar su facturación (ver PagoController::tomarFacturacion, que no
        // mira tienda ni estado). Lo que faltaba era poder abrir la orden
        // para ver qué está facturando: le llegaba el aviso, entraba, y le
        // salía "No autorizado". Ver no es tocar — editar y cobrar siguen
        // con sus reglas de siempre. (Y quién más las abre todas, también.)
        if ($usuario->abreCualquierOrden()) {
            return $query;
        }

        return $query->suyas($usuario);
    }

    /**
     * Las que le salen en el módulo Órdenes. Casi siempre lo mismo que
     * visiblesPara; la diferencia es quien tiene "solo las suyas" y además otro
     * módulo que las abre todas (Producción, Despacho…): desde allá las abre,
     * pero en Órdenes le salen solo las de él.
     */
    public function scopeEnSuModulo($query, Usuario $usuario)
    {
        return $usuario->enOrdenesSoloLasSuyas() ? $query->suyas($usuario) : $query->visiblesPara($usuario);
    }

    /** Las de esta persona: lo que explica scopeVisiblesPara y, a quien no es vendedor, aquellas en las que trabaja. */
    public function scopeSuyas($query, Usuario $usuario)
    {
        $equipo = self::tiendaDelEquipo($usuario);

        return $query->where(function ($q) use ($usuario, $equipo) {
            $q->where('vendedor_id', $usuario->id)
              ->orWhere('covendedor_id', $usuario->id);

            // Las ventas de la tienda son de la tienda: a quien trabaja ahí le
            // salen todas las que se hicieron ahí, las venda quien las venda.
            // Ver laDeSuTienda().
            if ($equipo) {
                $q->orWhere(fn ($q2) => $q2
                    ->where('tienda_id', $equipo)
                    ->whereNotIn('estado', self::ESTADOS_NO_COMERCIALES));
            }

            if ($usuario->rol !== 'vendedor') {
                self::dondeLeToca($q, $usuario);

                return;
            }
            $suTienda = $usuario->tiendaDeTrabajo();
            if (! $suTienda) {
                return;
            }

            $q->orWhere(fn ($q2) => $q2
                ->where('tienda_abonada_id', $suTienda)
                ->where('estado', '!=', 'borrador'));
        });
    }

    /**
     * La tienda cuyas ventas le salen a esta persona como de su equipo: la
     * tienda donde trabaja hoy (la de su ficha, o la que está cubriendo: ver
     * Usuario::tiendaDeTrabajo), si vende en una tienda. Un independiente no tiene equipo: sus
     * ventas son solo suyas (y la "sede" de independientes no es una tienda
     * donde se atienda a nadie). Tampoco quien no es vendedor: un trabajador
     * del taller con sede en la fábrica no atiende las ventas de ahí.
     */
    private static function tiendaDelEquipo(Usuario $usuario): ?int
    {
        $tienda = (int) $usuario->tiendaDeTrabajo();
        if (! $tienda || $usuario->independiente || $usuario->rol !== 'vendedor') return null;

        self::$sedesIndependientes ??= \App\Support\Esquema::columna('tiendas', 'es_independientes')
            ? Tienda::where('es_independientes', true)->pluck('id')->map(fn ($v) => (int) $v)->all()
            : [];

        return in_array($tienda, self::$sedesIndependientes, true) ? null : $tienda;
    }

    private static ?array $sedesIndependientes = null;

    /**
     * Dónde trabajaba el vendedor el día de la venta. Al cambiarle el vendedor
     * a una orden vieja, cuenta dónde estaba ese día el nuevo, no dónde está
     * hoy: si hoy cubre en el Norte, una venta suya de octubre en El Edén no
     * se vuelve del Norte.
     */
    public static function tiendaDelVendedorEnLaFecha(Orden $o): ?int
    {
        $fecha = $o->created_at
            ? \Illuminate\Support\Carbon::parse($o->created_at)->setTimezone('America/Bogota')->toDateString()
            : null;

        $ficha = ($v = Usuario::where('id', $o->vendedor_id)->value('tienda_default_id')) ? (int) $v : null;

        return Usuario::tiendaDeTrabajoDe((int) $o->vendedor_id, $ficha, $fecha);
    }

    /** Se vuelve a preguntar cuáles son las sedes de independientes (para los tests). */
    public static function olvidarSedes(): void
    {
        self::$sedesIndependientes = null;
    }

    /**
     * ¿Es una venta de la tienda donde trabaja esta persona?
     *
     * Las ventas de una tienda son de la tienda y de quien las vendió. Marta
     * y yo trabajamos en el Norte: mis ventas le salen a ella y las de ella a
     * mí, porque el cliente vuelve al Norte a abonar o a preguntar y la que
     * esté lo tiene que poder atender. Si me paso a Unicentro:
     *  - lo que vendí en el Norte le sigue saliendo a ella (la orden quedó con
     *    la tienda del Norte) y a mí (porque la vendí yo);
     *  - lo que venda ahora en Unicentro ya no le sale a ella;
     *  - lo que ella venda en el Norte ya no me sale a mí.
     *
     * Se mira la tienda de la ORDEN (dónde se vendió), no la del vendedor. Una
     * cotización o un borrador todavía no son una venta de la tienda: siguen
     * siendo solo de quien los está armando.
     */
    public function laDeSuTienda(Usuario $usuario): bool
    {
        $equipo = self::tiendaDelEquipo($usuario);

        return $equipo !== null
            && (int) $this->tienda_id === $equipo
            && ! in_array($this->estado, self::ESTADOS_NO_COMERCIALES, true);
    }

    /**
     * A qué cajas puede entrar un pago que registra esta persona (ids), o null
     * si a cualquiera (el supervisor): la de la orden, la de la tienda con la
     * que se comparte y la de donde trabaja hoy. Antes la pantalla ofrecía
     * todas y el servidor no miraba: un vendedor podía anotarle efectivo a la
     * caja de otra tienda, que quedaba descuadrada (auditoría de seguridad,
     * 2026-12-26).
     *
     * @return array<int, int>|null
     */
    public function cajasDondeCobra(Usuario $usuario): ?array
    {
        if ($usuario->tocaCualquierOrden()) return null;

        return array_values(array_unique(array_map('intval', array_filter([
            $this->tienda_id, $this->tienda_abonada_id, $usuario->tiendaDeTrabajo(),
        ]))));
    }

    /**
     * Bloquea la orden y revisa que siga en ese estado, para lo que solo se
     * hace una vez (completar un borrador, confirmar o convertir una
     * cotización). Va de primero dentro de la transacción: con dos toques
     * seguidos, los dos leían el estado viejo y quedaban dos anticipos.
     */
    public static function bloquearSiSigue(int $id, callable $sigue, string $siNo): self
    {
        $orden = self::lockForUpdate()->findOrFail($id);
        if (! $sigue($orden)) {
            abort(response()->json(['message' => $siNo], 422));
        }

        return $orden;
    }

    /**
     * ¿Puede cobrarle a esta orden: registrar un abono, verificarlo o
     * corregirle el medio de pago?
     *
     * Para un vendedor es la misma respuesta que "¿puede verla?", y a propósito: si la
     * venta se comparte con una tienda, el cliente puede llegar a esa tienda
     * a abonar, y quien lo atienda tiene que poder recibirle la plata. Va
     * aparte de laPuedeVer() porque es un permiso sobre dinero: si algún día
     * se separan, se cambia aquí y no hay que buscarlo por los controladores.
     */
    public function laPuedeCobrar(Usuario $usuario): bool
    {
        if ($usuario->tocaCualquierOrden())                    return true;
        if ((int) $this->vendedor_id   === (int) $usuario->id) return true;
        if ((int) $this->covendedor_id === (int) $usuario->id) return true;
        // El cliente vuelve a la tienda a abonar: quien esté ahí le recibe.
        if ($this->laDeSuTienda($usuario))                     return true;

        $tienda = (int) $usuario->tiendaDeTrabajo();
        if (! $tienda) return false;

        if ($usuario->rol === 'vendedor'
            && (int) $this->tienda_abonada_id === $tienda && $this->estado !== 'borrador') {
            return true;
        }

        // Al facturador se le abrió VER todas las órdenes, pero recibir plata
        // es otra cosa: aquí sigue la regla de siempre —las entregadas de su
        // tienda, para cuadrar caja—. Si algún día tiene que poder cobrar en
        // cualquier tienda, se decide y se cambia aquí; no se hereda de un
        // permiso de lectura sin que nadie lo haya pedido.
        return (bool) $usuario->facturacion
            && (int) $this->tienda_id === $tienda
            && $this->estado === 'entregado';
    }

    /**
     * ¿Puede editarla, completarla o mover su cotización?
     *
     * Una venta compartida es de los dos: del vendedor y de su covendedor, o
     * de la tienda a la que se le abona la mitad. Si el cliente vuelve donde
     * el otro a cambiar un producto o a corregir la dirección, ese otro tiene
     * que poder hacerlo, no mandarlo a buscar a quien hizo la venta. Antes
     * solo el vendedor principal pasaba, aunque la venta le saliera en la
     * lista al covendedor.
     *
     * Es "ver" sin el caso de facturación: quien ve las entregadas de su
     * tienda para cuadrar caja no es dueño de la venta y no la edita.
     */
    public function laPuedeEditar(Usuario $usuario): bool
    {
        if ($usuario->tocaCualquierOrden())                    return true;
        if ((int) $this->vendedor_id   === (int) $usuario->id) return true;
        if ((int) $this->covendedor_id === (int) $usuario->id) return true;
        // Una venta de la tienda: si el cliente vuelve a cambiar algo o a
        // corregir la dirección, quien esté lo atiende.
        if ($this->laDeSuTienda($usuario))                     return true;

        $tienda = (int) $usuario->tiendaDeTrabajo();

        return $tienda > 0
            && $usuario->rol === 'vendedor'
            && (int) $this->tienda_abonada_id === $tienda
            && $this->estado !== 'borrador';
    }

    /**
     * La misma regla que `scopeVisiblesPara`, para una orden concreta.
     *
     * Un facturador las ve todas: tiene que revisar la información completa
     * de lo que factura, venga de la tienda que venga. Es SOLO leer — lo que
     * puede tocar lo dicen `laPuedeEditar` y `laPuedeCobrar`, cada una con su
     * regla, que no cambian.
     */
    public function laPuedeVer(Usuario $usuario): bool
    {
        if ($this->laPuedeCobrar($usuario)) return true;
        if ($usuario->abreCualquierOrden()) return true;

        return $usuario->rol !== 'vendedor' && $this->leTocaPorOtroLado($usuario);
    }

    /**
     * ¿Le toca esta orden aunque no tenga un módulo que las abra todas? El
     * conductor que la lleva o la llevó (acta, hoja de entrega, devolución),
     * quien tiene asignada una visita o la visita de una garantía de ella y
     * quien hizo un paso de alguno de sus muebles en el taller.
     */
    private function leTocaPorOtroLado(Usuario $usuario): bool
    {
        return self::whereKey($this->id)->where(fn ($q) => self::dondeLeToca($q, $usuario))->exists();
    }

    private static function dondeLeToca($q, Usuario $usuario): void
    {
        $q->orWhereHas('entregas.despacho', fn ($d) => $d->where(fn ($d2) => $d2
            ->where('conductor_id', $usuario->id)->orWhere('entregado_por_id', $usuario->id)));

        if (\App\Support\Esquema::columna('visitas', 'orden_id')) {
            $q->orWhereIn('ordenes.id', Visita::where('asignado_a_id', $usuario->id)->whereNotNull('orden_id')->select('orden_id'));
        }
        if (\App\Support\Esquema::columna('garantias', 'visita_por_id')) {
            $q->orWhereIn('ordenes.id', Garantia::where('visita_por_id', $usuario->id)->select('orden_id'));
        }
        if (\App\Support\Esquema::columna('paso_trabajadores', 'usuario_id')) {
            $q->orWhereIn('ordenes.id', \Illuminate\Support\Facades\DB::table('paso_trabajadores as pt')
                ->join('produccion_pasos as pp', 'pp.id', '=', 'pt.paso_id')
                ->join('produccion as pr', 'pr.id', '=', 'pp.produccion_id')
                ->join('orden_items as oi', 'oi.id', '=', 'pr.orden_item_id')
                ->where('pt.usuario_id', $usuario->id)
                ->select('oi.orden_id'));
        }
    }

    /**
     * ¿Este usuario puede hacerle una ENTREGA DIRECTA a esta orden?
     *
     * La entrega directa es el camino corto —sin ruta ni conductor— para
     * cuando los conductores no están usando el programa. Exige el permiso
     * `acceso_entregas` y que haya ALGO que entregar hoy: un producto de
     * catálogo apartado, o uno fabricado que el taller ya dio por listo. Ya
     * no hace falta que la orden entera esté en `listo_entrega`: el reloj
     * se entrega el día de la venta y el mueble cuando salga.
     *
     *  - Supervisor: cualquier orden dentro de su alcance normal.
     *  - Vendedor: solo si es suya (la vendió o es covendedor) Y salió de su
     *    tienda — no puede despachar mercancía de otra sede.
     *  - Y en los dos casos: que nadie más la esté despachando ya.
     */
    public function laPuedeEntregarDirecto(Usuario $usuario): bool
    {
        if (! $usuario->acceso_entregas)      return false;
        if (! $this->tieneAlgoParaEntregar()) return false;

        if ($usuario->rol === 'supervisor') {
            if (! $this->laPuedeVer($usuario)) return false;
        } else {
            $esSuya = (int) $this->vendedor_id   === (int) $usuario->id
                   || (int) $this->covendedor_id === (int) $usuario->id;

            if (! $esSuya) return false;
            if ((int) $this->tienda_id !== (int) $usuario->tiendaDeTrabajo()) return false;
        }

        return ! $this->tieneDespachoActivo();
    }

    /** Los estados en los que una orden es una venta viva con algo por entregar. */
    public const ESTADOS_ENTREGABLES = ['pendiente_anticipo', 'en_produccion', 'listo_entrega'];

    /** ¿Hay al menos un producto que se pueda entregar hoy? */
    public function tieneAlgoParaEntregar(): bool
    {
        if (! in_array($this->estado, self::ESTADOS_ENTREGABLES, true)) return false;

        return $this->itemsEntregables()->isNotEmpty();
    }

    /**
     * Los productos que se pueden entregar hoy, con cuántas unidades faltan.
     *
     * @return \Illuminate\Support\Collection<int, OrdenItem>
     */
    public function itemsEntregables()
    {
        $this->loadMissing('items.produccion');

        return $this->items->filter(fn ($i) => $i->estaListoParaEntregar())->values();
    }

    /**
     * Cómo va la entrega: cuántas unidades se han entregado de las que van.
     *
     * Es lo que pinta "entrega parcial 1/2" en la orden y en las listas. No
     * es un estado nuevo: la orden se queda en el suyo (en producción, lista)
     * y esto la acompaña.
     *
     * @return array{total:int, entregados:int, pendientes:int, parcial:bool, completa:bool}
     */
    public function resumenEntrega(): array
    {
        $vivos = $this->items->filter->estaVivo();
        $total = (int) $vivos->sum('cantidad');
        $hecho = (int) $vivos->sum('cantidad_entregada');

        return [
            'total'      => $total,
            'entregados' => min($hecho, $total),
            'pendientes' => max(0, $total - $hecho),
            'parcial'    => $hecho > 0 && $hecho < $total,
            'completa'   => $total > 0 && $hecho >= $total,
        ];
    }

    /**
     * Vuelve a sacar el total de la orden a partir de lo que sigue vivo.
     *
     * Lo devuelto no se cobra, así que no puede seguir sumando. Los descuentos
     * se topan contra el subtotal nuevo: si el descuento era mayor que lo que
     * quedó, dejarlo tal cual daría un total negativo. Lo ya pagado no se
     * toca: queda a favor del cliente contra el total nuevo.
     */
    public function recalcularTotal(): void
    {
        $this->load('items');

        $subtotal = $this->items->filter->estaVivo()
            ->sum(fn ($i) => $i->cantidad * $i->precio_unitario);

        $descuento    = min((float) $this->descuento_total, $subtotal);
        $baseCond     = max(0, $subtotal - $descuento);
        // El descuento por efectivo que ya se perdió (pagó con tarjeta) no
        // vuelve solo porque la orden se recalcule: misma regla de Editar
        // orden. La cifra se deja donde está, es el rastro de cuánto era.
        $perdido      = $this->descuento_condicionado_revertido_at !== null;
        $condicionado = $perdido ? 0.0 : min((float) $this->descuento_condicionado, $baseCond);

        $this->update([
            'descuento_total'        => $descuento,
            'descuento_condicionado' => $perdido ? $this->descuento_condicionado : $condicionado,
            // El flete va encima, entero: ningún descuento lo rebaja.
            'valor_total'            => $baseCond - $condicionado + $this->costoEnvio(),
        ]);
    }

    /** ¿Ya recibió el cliente todo lo que compró? */
    public function todoEntregado(): bool
    {
        return $this->resumenEntrega()['completa'];
    }

    /**
     * En qué estado queda la orden después de entregar parte (o todo).
     *
     *  - Todo entregado: `entregado`.
     *  - Algo volvió y espera decisión: `devuelto`.
     *  - Queda algo por fabricar: `en_produccion`.
     *  - Queda algo ya listo o de catálogo: `listo_entrega` si la orden ya
     *    había llegado ahí (o iba en camión); si no, se queda como estaba —el
     *    supervisor la pone lista cuando corresponda, como siempre—.
     */
    public function estadoTrasEntrega(bool $hayDevolucionPendiente = false): string
    {
        if ($this->todoEntregado()) return 'entregado';
        if ($hayDevolucionPendiente) return 'devuelto';

        $this->loadMissing('items.produccion');
        $pendientes = $this->items->filter(fn ($i) => $i->pendienteEntregar() > 0);

        $hayEnTaller = $pendientes->contains(fn ($i) =>
            $i->pasaPorElTaller()
            && ($i->produccion === null || ! in_array($i->produccion->estado, ['listo', 'entregado'], true))
        );
        if ($hayEnTaller) return 'en_produccion';

        if (in_array($this->estado, ['listo_entrega', 'en_camino', 'devuelto'], true)) return 'listo_entrega';

        return $this->estado;
    }

    /**
     * ¿Ya la está despachando alguien más? Un conductor que la lleva en su ruta,
     * o una entrega directa que otro abrió y todavía no termina.
     *
     * Solo cuentan los despachos vivos. Los que ya se cerraron —una ruta que se
     * completó sin entregar esta orden, o una entrega que después se revirtió—
     * dejan su fila ahí para siempre, y esa fila vieja no puede seguir
     * bloqueando la orden: por eso se mira el estado del despacho y no la sola
     * existencia del item. Tampoco cuenta la parada que ya se entregó en una
     * ruta que sigue andando (ver DespachoItem::scopeVivas).
     */
    public function tieneDespachoActivo(): bool
    {
        return DespachoItem::where('orden_id', $this->id)->vivas()->exists();
    }

    /**
     * Por qué esta orden NO se puede marcar "el cliente la recoge en la
     * tienda", o null si sí se puede (usuario, 2026-11-28).
     *
     * Es para lo que ya existe y el cliente queda de ir por él después: el
     * camión no la lleva y la entrega quien está en la tienda. Lo que se
     * fabrica, se retapiza o está en el taller por garantía no: eso sale del
     * taller y lo lleva el camión. Tampoco una que ya va en una ruta (primero
     * se saca de ahí).
     */
    public function porQueNoRecogeEnTienda(): ?string
    {
        if (! in_array($this->estado, self::ESTADOS_ENTREGABLES, true)
            && ! in_array($this->estado, ['borrador', 'pendiente_cotizacion'], true)) {
            return 'Esta orden ya no tiene nada por entregar.';
        }

        $this->loadMissing('items');
        $delTaller = $this->items->first(fn ($i) => ! $i->devuelto_en && $i->pendienteEntregar() > 0 && $i->pasaPorElTaller());
        if ($delTaller) {
            $nombre = $delTaller->nombre_custom ?: ($delTaller->producto?->nombre ?? 'un producto');
            return "\"{$nombre}\" pasa por el taller: lo que se fabrica sale de allá y lo lleva el camión.";
        }

        // Sin la tabla (esquemas de prueba armados a mano) no hay rutas.
        if ($this->exists && \App\Support\Esquema::tabla('despacho_items') && $this->tieneDespachoActivo()) {
            return 'Esta orden ya está en una ruta o en una entrega en curso. Sácala de ahí primero.';
        }

        return null;
    }

    public function items()
    {
        return $this->hasMany(OrdenItem::class, 'orden_id');
    }

    public function pagos()
    {
        return $this->hasMany(Pago::class, 'orden_id');
    }

    /** El anexo de garantías firmado dentro del sistema (el último, si hubo varios). */
    public function anexoGarantia()
    {
        return $this->hasOne(AnexoGarantia::class, 'orden_id')
            ->ofMany(['id' => 'max'], fn ($q) => $q->where('estado', 'firmado'));
    }

    /**
     * Lo que lleva pagado el cliente.
     *
     * Si los pagos ya vienen cargados se suman en memoria. Preguntarlo otra
     * vez a la base es un viaje por cada llamada, y esto se llama dos veces
     * seguidas en el detalle de la orden —una por el total y otra por el
     * saldo— y una vez por orden en las listas que ya las traen con sus pagos.
     *
     * OJO al registrar un pago: quien haya cargado la relación antes se queda
     * con la foto vieja y acá saldría un total de menos. Después de crear o
     * corregir un pago hay que pasar por `fresh()` —o volver a cargar `pagos`—
     * antes de preguntar. Es lo que hacen hoy los dos caminos de cobro, el de
     * PagoController y el del conductor en DespachoController.
     */
    public function totalPagado(): float
    {
        if ($this->relationLoaded('pagos')) {
            return (float) $this->pagos->sum('monto');
        }

        return (float) $this->pagos()->sum('monto');
    }

    /**
     * Cuánto de esta orden entró por datáfono.
     *
     * Se usa para la comisión: de esa plata la empresa no recibe el 5,5% que se
     * queda la franquicia, así que el vendedor no comisiona sobre ella. Se mira
     * pago por pago y no "si tocó la tarjeta", porque en un pago mixto sólo el
     * pedazo que pasó por datáfono tiene ese costo.
     */
    /**
     * La venta nace HOY: el día en que el cliente la aceptó, no el día en que
     * se abrió la cotización o el borrador.
     *
     * `created_at` es la fecha de la venta en todo el sistema —reportes, meta,
     * pool, comisiones, bolsón de los independientes—. Una cotización hecha
     * en julio y aceptada en agosto es una venta de agosto y se cobra el 20
     * de septiembre, como cualquier venta de agosto. Antes se quedaba con la
     * fecha de la cotización y caía en un mes ya cerrado, y había que moverla
     * a mano con una migración.
     *
     * La fecha en que se abrió queda en `cotizada_en`. Se llama solo en el
     * momento en que la orden se vuelve venta (justo antes de tomar su
     * consecutivo), nunca sobre una venta que ya existía.
     */
    public function nacerComoVentaHoy(): void
    {
        $ahora   = now();
        $cambios = ['created_at' => $ahora, 'confirmada_en' => $ahora];

        self::$hayCotizadaEn ??= \App\Support\Esquema::columna('ordenes', 'cotizada_en');
        if (self::$hayCotizadaEn && ! $this->cotizada_en) {
            $cambios['cotizada_en'] = $this->created_at;
        }

        // Por consulta directa: no es una edición de la orden, y no debe
        // disparar avisos ni dejar rastro de "editada".
        static::whereKey($this->id)->update($cambios);
        $this->forceFill($cambios)->syncOriginalAttributes(array_keys($cambios));
    }

    private static ?bool $hayCotizadaEn = null;

    /** Se vuelve a mirar si la base tiene `cotizada_en` (para los tests). */
    public static function olvidarEsquema(): void
    {
        self::$hayCotizadaEn = null;
    }

    public function pagadoConTarjeta(): float
    {
        // Igual que totalPagado(): con los pagos en memoria no hace falta
        // volver a preguntar. En el cálculo de comisiones esto se llama por
        // cada orden del mes.
        // Addi cuenta igual que la tarjeta: también se queda el 5,5%.
        if ($this->relationLoaded('pagos')) {
            return (float) $this->pagos->whereIn('metodo', self::METODOS_CON_FRANQUICIA)->sum('monto');
        }

        return (float) $this->pagos()->whereIn('metodo', self::METODOS_CON_FRANQUICIA)->sum('monto');
    }

    public function saldoPendiente(): float
    {
        return (float) $this->valor_total - $this->totalPagado();
    }

    /**
     * Lo que el cliente tiene pagado de más y se le puede devolver.
     *
     * En una orden viva es lo pagado por encima del total (se quitó o se
     * cambió algo que ya estaba pago). En una cancelada la venta no existió:
     * todo lo que haya pagado es suyo (la orden conserva su `valor_total`,
     * así que el saldo de siempre no lo dice).
     */
    public function saldoAFavor(): float
    {
        $pagado = $this->totalPagado();
        $favor  = $this->estado === 'cancelado' ? $pagado : $pagado - (float) $this->valor_total;

        return round(max(0.0, $favor), 2);
    }

    /** SQL de `saldoAFavor()`, para listar sin cargar orden por orden. */
    public static function sqlSaldoAFavor(string $tabla = 'ordenes'): string
    {
        $pagado = "(SELECT COALESCE(SUM(p.monto), 0) FROM pagos p WHERE p.orden_id = {$tabla}.id)";

        return "(CASE WHEN {$tabla}.estado = 'cancelado' THEN {$pagado} ELSE {$pagado} - {$tabla}.valor_total END)";
    }

    public function despachoItem()
    {
        return $this->hasOne(DespachoItem::class, 'orden_id');
    }

    /** Todas las entregas que ha tenido: con parciales puede haber varias. */
    public function entregas()
    {
        return $this->hasMany(DespachoItem::class, 'orden_id');
    }

    public function ediciones()
    {
        return $this->hasMany(OrdenEdicion::class, 'orden_id')->orderByDesc('created_at');
    }
}
