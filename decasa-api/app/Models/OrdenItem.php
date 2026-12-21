<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

class OrdenItem extends Model
{
    use Auditable;

    protected $table = 'orden_items';

    public $timestamps = false;

    // bocetos_list junta boceto_url y boceto_fotos en una sola lista; se expone
    // para que la pantalla de editar pueda mostrarlos y reemplazarlos sin tener
    // que rearmar esa mezcla por su cuenta.
    protected $appends = ['tipo_item', 'bocetos_list', 'variante_texto', 'juego_texto', 'trabajo_fabrica_label'];

    // El costo de fabricación no viaja con la orden: lo ve solo quien tiene Costos, por su
    // propia ruta (Costos → Márgenes → Lo vendido). Un vendedor no debe ver cuánto cuesta.
    protected $hidden = ['costo_unitario', 'costo_materiales_unitario', 'costo_ficha_id', 'costo_congelado_at'];

    protected $fillable = [
        'orden_id',
        'producto_id',
        'nombre_custom',
        'categoria_custom',
        'variante_id',
        'combo_config_id',
        'variante_detalle',
        // Producto que se vende en juego: la cantidad va en piezas (lo que
        // mueve el stock). piezas_juego = N del juego al venderlo;
        // es_pieza_suelta = se vendieron piezas sueltas, no juegos completos.
        'piezas_juego',
        'es_pieza_suelta',
        'tienda_origen_id',
        'cantidad',
        // Cuántas ya se entregaron. Caché de entrega_lineas: ver EntregaLinea.
        'cantidad_entregada',
        'cantidad_cancelada',
        // De lo entregado, cuántas unidades volvieron a estar por entregar
        // porque se están arreglando por garantía. Ya salieron del inventario
        // la primera vez: al volverlas a entregar no se descuenta otra vez.
        'cantidad_en_garantia',
        'precio_unitario',
        // El descuento propio de este producto (Nueva orden): cuánto se le
        // rebajó a cada unidad y, si se escribió en %, cuál. El precio ya va
        // rebajado; esto es para mostrarlo y para seguir el borrador igual.
        'descuento_unitario',
        'descuento_pct',
        'es_personalizado',
        'fabricar_pedido',
        'es_restauracion',
        // Un mueble que ya existe y del que solo hay uno: no está en el
        // catálogo y tampoco pasa por el taller, porque ya está hecho.
        'producto_unico',
        // Mueble de stock al que se le cambia la tela en la fábrica: se
        // aparta como catálogo y a la vez entra al taller.
        'retapizar',
        'es_regalo',
        'usa_stock_tienda',
        // "Se lo lleva de una": el cliente sale de la tienda con esto en la
        // mano. Por producto, no por orden: el reloj se lo lleva, el mueble no.
        'llevar_ahora',
        // Se vendió con la medida pero sin tela: falta definirla antes de despachar.
        'tela_por_definir',
        'specs_personalizacion',
        'boceto_url',
        'boceto_fotos',
        // Cómo va el mueble especial, dicho para el cliente: lo que aprueba y
        // firma en la declaración de diseños especiales (DeclaracionEspeciales).
        'ficha_especial',
        'fecha_entrega_prom',
        // Con qué promoción se vendió (Inventario → Promociones). El precio ya
        // quedó rebajado: esto es para saberlo, no para recalcularlo.
        'promocion_id',
        // El cliente lo devolvió para cambiarlo por otro. Se queda en la orden
        // como rastro, pero deja de sumar al total.
        'devuelto_en',
        'motivo_devolucion',
        // Lo que costaba fabricarlo el día de la venta (Costos, CostoDeItem): el margen de lo
        // vendido no cambia cuando mañana sube un material. Lo pone el modelo al crearse.
        'costo_unitario',
        'costo_materiales_unitario',
        'costo_ficha_id',
        'costo_congelado_at',
    ];

    /**
     * El costo de fabricación se congela al crear el renglón, venga de donde venga (Nueva orden,
     * Editar orden, cotización, agregar lo olvidado…): una sola puerta. Si cambia el producto o
     * la medida, se vuelve a tomar. Nunca frena la orden (CostoDeItem lo hace a lo mejor posible).
     */
    protected static function booted(): void
    {
        static::creating(fn (OrdenItem $i) => \App\Services\Costos\CostoDeItem::congelar($i));

        static::updating(function (OrdenItem $i) {
            if (($i->isDirty('producto_id') || $i->isDirty('combo_config_id')) && ! $i->isDirty('costo_unitario')) {
                \App\Services\Costos\CostoDeItem::congelar($i, true);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'precio_unitario'       => 'decimal:2',
            'descuento_unitario'    => 'decimal:2',
            'descuento_pct'         => 'decimal:2',
            'es_personalizado'      => 'boolean',
            'fabricar_pedido'       => 'boolean',
            'es_restauracion'       => 'boolean',
            'producto_unico'        => 'boolean',
            'retapizar'             => 'boolean',
            'es_regalo'             => 'boolean',
            'usa_stock_tienda'      => 'boolean',
            'llevar_ahora'          => 'boolean',
            'tela_por_definir'      => 'boolean',
            'piezas_juego'          => 'integer',
            'es_pieza_suelta'       => 'boolean',
            'cantidad_entregada'    => 'integer',
            'cantidad_cancelada'    => 'integer',
            'cantidad_en_garantia'  => 'integer',
            'specs_personalizacion' => 'array',
            'boceto_fotos'          => 'array',
            'ficha_especial'        => 'array',
            'fecha_entrega_prom'    => 'date',
            'devuelto_en'           => 'date',
        ];
    }

    /**
     * Clasifica el ítem para mostrarlo distinto en la orden:
     *   catalogo        → producto de inventario (sale de stock)
     *   retapizar       → producto de inventario que pasa por el taller a cambiarle la tela
     *   producto_unico  → mueble que ya existe, fuera de catálogo, no va al taller
     *   diseno_especial → producto que no existe en catálogo (a fabricar desde cero)
     *   fabricar        → producto del catálogo sin stock, mandado a producción
     *   personalizado   → producto existente al que se le cambian detalles
     */
    public function getTipoItemAttribute(): string
    {
        // Va antes que 'diseno_especial': una restauración también es un
        // personalizado sin producto_id, y sin esta marca se confundirían.
        if ($this->es_restauracion)      return 'restauracion';
        // Lo mismo el mueble único: por dentro es un personalizado sin
        // catálogo, y si no se mirara aquí saldría como "diseño especial",
        // que es exactamente lo contrario —algo que hay que fabricar—.
        if ($this->producto_unico)       return 'producto_unico';
        // Antes que 'catalogo': por dentro es un ítem de stock, y sin esta
        // marca saldría como uno más de inventario estando en el taller.
        if ($this->retapizar)            return 'retapizar';
        if (! $this->es_personalizado)   return 'catalogo';
        if ($this->producto_id === null) return 'diseno_especial';
        if ($this->fabricar_pedido)      return 'fabricar';
        return 'personalizado';
    }

    /**
     * El tipo_item de arriba en SQL, juntado en las clases que se ven en
     * Reportes (tabla con alias `oi`). Lo que se fabrica igual al catálogo
     * cuenta como catálogo, y el retapizado como personalizado.
     */
    public const CLASE_REPORTE_SQL = "CASE
        WHEN COALESCE(oi.es_restauracion, 0) = 1 THEN 'restauracion'
        WHEN COALESCE(oi.producto_unico, 0) = 1  THEN 'producto_unico'
        WHEN oi.producto_id IS NULL              THEN 'diseno_especial'
        WHEN COALESCE(oi.retapizar, 0) = 1       THEN 'personalizado'
        WHEN COALESCE(oi.es_personalizado, 0) = 1 AND COALESCE(oi.fabricar_pedido, 0) = 0 THEN 'personalizado'
        ELSE 'catalogo'
    END";

    public const CLASES_REPORTE = ['catalogo', 'personalizado', 'diseno_especial', 'producto_unico', 'restauracion'];

    public function getBocetosListAttribute(): array
    {
        if ($this->boceto_fotos) {
            return $this->boceto_fotos;
        }
        return $this->boceto_url ? [$this->boceto_url] : [];
    }

    /**
     * Se vendió la medida sin tela y todavía hay que escogerla antes de
     * despacharla. Con "tela por definir" apagado en Gestión → Ajustes no
     * espera nada: lo vendido así antes de apagarlo también sale.
     */
    public function esperaTela(): bool
    {
        return (bool) $this->tela_por_definir && \App\Support\AjustesSistema::pideTela();
    }

    /**
     * Qué variante exacta se vendió, en una sola línea: tela, color, medida.
     *
     * El nombre del producto solo no basta para despachar. "SOFA CONFORT" hay
     * de varias telas, y el que arma el pedido no puede adivinar cuál: si no
     * está escrito, se manda el que no es. Por eso se muestra en la orden y en
     * el PDF, no solo en el inventario.
     *
     * Se arma aquí y no en cada pantalla para que la orden, el PDF y el acta
     * digan exactamente lo mismo.
     */
    public function getVarianteTextoAttribute(): ?string
    {
        // Lo del juego va pegado a la variante: es lo que hace que "2" en la
        // columna de cantidad se lea bien (2 piezas = 1 juego), en la orden,
        // el PDF y el acta por igual.
        $texto = implode(' · ', array_filter([$this->varianteSinJuego(), $this->juego_texto]));
        return $texto !== '' ? $texto : null;
    }

    /**
     * Cómo se vendió un producto que va en juego, para leer la cantidad (que
     * siempre está en piezas): "1 juego de 2 piezas", "Pieza suelta de un
     * juego de 2". null si no se vendió en juego.
     */
    public function getJuegoTextoAttribute(): ?string
    {
        $n = (int) $this->piezas_juego;
        if ($n < 2) return null;
        $cant = (int) $this->cantidad;

        if ($this->es_pieza_suelta) {
            return ($cant === 1 ? 'Pieza suelta' : "{$cant} piezas sueltas") . " de un juego de {$n}";
        }

        $juegos = intdiv($cant, $n);
        $resto  = $cant % $n;   // solo si se editó la cantidad después
        return ($juegos === 1 ? '1 juego' : "{$juegos} juegos") . " de {$n} piezas"
            . ($resto ? " + {$resto} suelta(s)" : '');
    }

    /**
     * Valida y arma lo del juego para un ítem que se va a crear.
     *
     * La pantalla dice si se vendió por juego o por pieza (`venta_juego`); el
     * número de piezas lo pone el catálogo, no la pantalla. Devuelve los
     * campos para OrdenItem::create o un mensaje si no cuadra.
     *
     * Sin juego devuelve [] y no un par de nulos: así una venta normal ni
     * menciona esas columnas al guardarse.
     */
    public static function datosDeJuego(array $itemData): array|string
    {
        $modo = $itemData['venta_juego'] ?? null;
        if (! $modo || empty($itemData['producto_id'])) {
            return [];
        }

        $producto = Producto::find($itemData['producto_id']);
        if (! $producto?->seVendeEnJuego()) {
            // Se quitó el juego mientras se armaba la orden: va por unidad.
            return [];
        }

        // La opción elegida puede traer otro número de piezas (alas de a 4).
        $n = $producto->piezasDelJuego($itemData['combo_config_id'] ?? null);
        if ($modo === 'juego' && ((int) $itemData['cantidad']) % $n !== 0) {
            return "\"{$producto->nombre}\" se vende en juego de {$n}: la cantidad tiene que ser de juegos completos.";
        }

        return ['piezas_juego' => $n, 'es_pieza_suelta' => $modo === 'pieza'];
    }

    private function varianteSinJuego(): ?string
    {
        // Lo que se eligió al vender, palabra por palabra. Manda sobre todo lo
        // demás: si mañana alguien renombra la opción en el catálogo, la orden
        // tiene que seguir diciendo lo que se le vendió al cliente.
        if (($this->variante_detalle ?? '') !== '') {
            return $this->variante_detalle;
        }

        $partes = [];

        if ($this->relationLoaded('variante') ? $this->variante : ($this->variante_id ? $this->variante : null)) {
            $v = $this->variante;
            $partes = array_filter([$v->marca, $v->marca_tela, $v->nombre_color, $v->medida]);
        }

        // La combinación añade la medida/talla concreta dentro de esa tela.
        // Sólo el valor: el tipo se llama "Cama Miami medidas" y al lado del
        // nombre del producto no aporta nada, estorba.
        if ($this->combo_config_id && $this->comboConfig) {
            $opcion = $this->comboConfig->opcion->nombre ?? null;
            if ($opcion) $partes[] = $opcion;
        }

        // Los personalizados no llevan variante de catálogo: la tela elegida
        // queda en las specs. Es el mismo dato para quien despacha.
        if (! $partes) {
            $specs  = $this->specs_personalizacion ?? [];
            $partes = array_filter([
                $specs['variante_marca'] ?? null,
                $specs['variante_color'] ?? null,
            ]);
        }

        $texto = trim(implode(' · ', $partes));
        return $texto !== '' ? $texto : null;
    }

    /**
     * Carga de una vez lo que `variante_texto` necesita para armarse, solo en
     * los ítems que lo van a necesitar.
     *
     * `variante_texto` va en $appends, así que se arma al mandar CADA ítem. Un
     * ítem que ya guardó su `variante_detalle` no toca la base; uno viejo que
     * no lo tiene iba a buscar su tela y su opción por separado: una lista de
     * 50 piezas eran hasta 150 consultas antes de responder. Aquí se hacen
     * tres, para todos juntos, y ninguna si no hace falta.
     *
     * @param \Illuminate\Support\Collection<int, OrdenItem|null> $items
     */
    public static function precargarVariantes(\Illuminate\Support\Collection $items): void
    {
        $faltan = $items->filter(fn ($i) => $i instanceof self
            && ($i->variante_detalle ?? '') === ''
            && ($i->variante_id || $i->combo_config_id));

        if ($faltan->isNotEmpty()) {
            (new \Illuminate\Database\Eloquent\Collection($faltan->values()->all()))
                ->loadMissing(['variante', 'comboConfig.opcion']);
        }
    }

    /**
     * Las columnas del descuento propio del producto, de lo que mandó la
     * pantalla (`descuento_unitario` en pesos por unidad y, si se escribió en
     * %, `descuento_pct`). Siempre las dos, así un borrador al que le quitaron
     * el descuento lo suelta. [] si la base todavía no tiene las columnas.
     *
     * No cambia lo que se cobra: el precio ya llega rebajado. Un obsequio no
     * lleva descuento (vale $0 por ser obsequio, no por rebaja).
     */
    public static function descuentoDe(array $itemData): array
    {
        if (! \App\Support\Esquema::columna('orden_items', 'descuento_unitario')) return [];

        $monto = round(max(0.0, (float) ($itemData['descuento_unitario'] ?? 0)), 2);
        $pct   = isset($itemData['descuento_pct']) && $itemData['descuento_pct'] !== null
            ? round(min(100.0, max(0.0, (float) $itemData['descuento_pct'])), 2)
            : null;
        if (! empty($itemData['es_regalo']) || $monto <= 0) {
            $monto = 0.0;
            $pct   = null;
        }

        return [
            'descuento_unitario' => $monto,
            ...(\App\Support\Esquema::columna('orden_items', 'descuento_pct') ? ['descuento_pct' => $pct ?: null] : []),
        ];
    }

    /**
     * El texto de variante que se guarda al crear un ítem.
     *
     * Lo normal es que lo mande la pantalla, que es la que sabe todo lo que se
     * eligió (un producto puede llevar medida y color a la vez). Si no viene
     * —una app abierta desde antes, o la orden creada desde otro lado— se
     * reconstruye de la opción o de la tela, para que el ítem no se guarde
     * mudo teniendo el dato a mano.
     */
    public static function detalleDeVariante(?string $detalle, $comboConfigId = null, $varianteId = null): ?string
    {
        $detalle = trim((string) $detalle);
        if ($detalle !== '') {
            return mb_substr($detalle, 0, 200);
        }

        if ($comboConfigId && $cfg = ProductoVarianteConfig::with('opcion')->find($comboConfigId)) {
            if ($cfg->opcion?->nombre) {
                return $cfg->opcion->nombre;
            }
        }

        if ($varianteId && $v = ProductoVariante::find($varianteId)) {
            $texto = trim(implode(' · ', array_filter([$v->marca, $v->marca_tela, $v->nombre_color, $v->medida])));
            if ($texto !== '') {
                return $texto;
            }
        }

        return null;
    }

    /**
     * Lo que se guarda de un mueble de stock que se manda a cambiar de tela.
     *
     * La línea de variante pasa a decir "de qué tela a qué tela": es lo que
     * necesita el taller para saber qué sofá recoger y quien despacha para
     * no mandar el que no es. La tela que tiene HOY se guarda aparte en las
     * specs (`tela_original`), y las marcas variante_marca/variante_color se
     * quitan: describen la tela vieja y en la orden saldrían como si fuera
     * la que se vendió.
     *
     * Se usa igual al crear la orden, al agregar el ítem desde editar y al
     * marcar uno que ya estaba: si cada sitio lo armara a su manera, la
     * orden diría una cosa y el taller otra.
     *
     * @return array{0: string, 1: array}  [variante_detalle, specs]
     */
    public static function armarRetapizado(?string $telaActual, array $specs): array
    {
        unset($specs['variante_marca'], $specs['variante_color']);

        $trabajo = self::trabajoFabrica($specs);
        $specs['trabajo'] = $trabajo;

        $telaActual = trim((string) $telaActual);
        if ($telaActual !== '') {
            $specs = ['tela_original' => $telaActual] + $specs;
        }

        if ($trabajo !== 'tela') {
            // La tela no cambia: la línea dice qué trabajo es y cuál mueble
            // recoger; qué hay que hacerle va en las notas. Sin 'tela' en las
            // specs, además, no se apartan metros que nadie va a usar.
            unset($specs['tela']);
            $detalle = self::TRABAJOS_FABRICA[$trabajo] . ($telaActual !== '' ? " · {$telaActual}" : '');

            return [mb_substr(trim($detalle), 0, 200), $specs];
        }

        $detalle = ($telaActual !== '' ? $telaActual : 'Tela actual') . ' → ' . trim((string) ($specs['tela'] ?? ''));

        return [mb_substr(trim($detalle), 0, 200), $specs];
    }

    /**
     * Qué se le hace en la fábrica a un mueble de stock que se manda allá
     * antes de entregarlo. Todos siguen el mismo camino —se aparta en su
     * tienda, entra a producción y no se entrega hasta que el taller lo da
     * por listo—; lo que cambia es qué necesita saber el taller.
     */
    public const TRABAJOS_FABRICA = [
        'tela'    => 'Cambio de tela',
        'color'   => 'Cambio de color',
        'arreglo' => 'Arreglo',
        // Agregarle o cambiarle algo que no está roto: el comedor de la tienda
        // con cubierta de madera en vez de vidrio. Antes se metía como
        // "arreglo" y el taller lo leía como una reparación.
        'modificacion' => 'Modificación',
    ];

    /** El trabajo de las specs. Lo que se marcó antes de que hubiera tipos era cambio de tela. */
    public static function trabajoFabrica(?array $specs): string
    {
        $t = (string) (($specs ?? [])['trabajo'] ?? 'tela');

        return array_key_exists($t, self::TRABAJOS_FABRICA) ? $t : 'tela';
    }

    /**
     * Lo que le falta a un mueble que se manda a la fábrica para que el
     * taller sepa qué hacerle, o null si está completo. El cambio de tela
     * necesita la tela nueva; el color y el arreglo, que se diga qué.
     */
    public static function faltaParaFabrica(?array $specs, string $nombre): ?string
    {
        $specs = (array) $specs;

        if (self::trabajoFabrica($specs) === 'tela') {
            return trim((string) ($specs['tela'] ?? '')) === ''
                ? "Di qué tela nueva lleva \"{$nombre}\" para mandarlo a retapizar."
                : null;
        }

        return trim((string) ($specs['notas'] ?? '')) === ''
            ? "Di qué hay que hacerle a \"{$nombre}\" en la fábrica (color, arreglo, qué se le cambia…)."
            : null;
    }

    /**
     * ¿Está en $0 esperando que alguien le ponga precio?
     *
     * Lo personalizado y el cambio de tela se cotizan: cuánto cuestan lo sabe
     * el taller. El arreglo y el cambio de color no: van con el precio del
     * mueble. El obsequio tampoco, que va en $0 a propósito.
     */
    public function esperaCotizacion(): bool
    {
        if ($this->es_regalo || (float) $this->precio_unitario != 0.0) return false;
        if ($this->es_personalizado) return true;

        return $this->retapizar && self::trabajoFabrica($this->specs_personalizacion) === 'tela';
    }

    /** "Cambio de tela", "Arreglo"… — para el historial y los avisos. */
    public function getTrabajoFabricaLabelAttribute(): ?string
    {
        if (! $this->retapizar) return null;

        return self::TRABAJOS_FABRICA[self::trabajoFabrica($this->specs_personalizacion)];
    }

    /**
     * Al dejar de retapizarlo vuelve a ser un ítem de stock cualquiera: la
     * línea de variante vuelve a la tela que tiene, y las specs se quedan
     * solo con el rastro de la variante, como las de cualquier otro.
     *
     * @return array{0: ?string, 1: ?array}  [variante_detalle, specs]
     */
    public function deshacerRetapizado(): array
    {
        $specs   = $this->specs_personalizacion ?? [];
        $detalle = $specs['tela_original'] ?? null;
        if ($detalle === null) {
            $detalle = self::detalleDeVariante(null, $this->combo_config_id, $this->variante_id);
        }

        $rastro = null;
        if ($this->variante_id && $v = ProductoVariante::find($this->variante_id)) {
            $rastro = ['variante_marca' => $v->marca_tela, 'variante_color' => $v->nombre_color];
        }

        return [$detalle, $rastro];
    }

    public function comboConfig()
    {
        return $this->belongsTo(ProductoVarianteConfig::class, 'combo_config_id');
    }

    /**
     * Solo los renglones vivos en una consulta de "lo vendido" (`orden_items as oi`).
     *
     * Lo devuelto, cambiado o cancelado queda en la orden como rastro
     * (`devuelto_en`): contarlo en "lo más vendido" sumaba el sofá que se
     * cambió por una mesa como sofá vendido y mesa vendida (revisión
     * 2026-11-17). El total de la orden ya no lo cuenta; el ranking tampoco.
     */
    public static function vivos($consulta, string $alias = 'oi')
    {
        return \App\Support\Esquema::columna('orden_items', 'devuelto_en')
            ? $consulta->whereNull("{$alias}.devuelto_en")
            : $consulta;
    }

    /** ¿Sigue siendo parte de lo que el cliente va a recibir? */
    public function estaVivo(): bool
    {
        return $this->devuelto_en === null;
    }

    /**
     * Cuántas unidades le faltan al cliente por recibir de este producto.
     * Lo devuelto para cambio ya no cuenta: no es de la orden.
     */
    public function pendienteEntregar(): int
    {
        if (! $this->estaVivo()) return 0;

        return max(0, (int) $this->cantidad - (int) $this->cantidad_entregada);
    }

    /**
     * ¿Tiene trabajo en el taller?
     *
     * Lo personalizado y lo que se fabrica desde cero, sí; el mueble único no
     * (ya está hecho). Y el de stock al que se le cambia la tela también,
     * aunque por inventario sea un ítem de catálogo: ese sofá no se puede
     * entregar hasta que vuelva de la fábrica.
     *
     * Es LA pregunta que se hacía en varios sitios como
     * `es_personalizado && ! producto_unico`; está aquí para que la marca de
     * retapizar cuente en todos ellos y no se olvide en ninguno.
     */
    public function vaAlTaller(): bool
    {
        if ($this->retapizar) return true;

        return $this->es_personalizado && ! $this->producto_unico;
    }

    /**
     * ¿Tiene que esperar al taller para entregarse?
     *
     * Lo que se fabrica o se retapiza (`vaAlTaller`), y además lo que se está
     * arreglando por garantía aunque sea de catálogo: la mesa de noche que
     * volvió con la pata floja no se entrega otra vez hasta que el taller la
     * dé por lista.
     */
    public function pasaPorElTaller(): bool
    {
        return $this->vaAlTaller() || (int) $this->cantidad_en_garantia > 0;
    }

    /**
     * ¿Se puede entregar hoy?
     *
     * Lo de catálogo sí siempre (está apartado en la tienda), lo que ya está
     * hecho también; lo que pasa por el taller —se fabrica, o se retapiza—,
     * solo cuando el taller lo dio por listo. Antes la orden entera esperaba
     * a que TODO estuviera listo, y el reloj se quedaba en la tienda hasta
     * que saliera el mueble.
     */
    public function estaListoParaEntregar(): bool
    {
        if ($this->pendienteEntregar() <= 0) return false;
        if (! $this->pasaPorElTaller())       return true;

        $produccion = $this->relationLoaded('produccion') ? $this->produccion : $this->produccion()->first();

        // Sin producción —una orden vieja, o una pieza que nunca entró al
        // taller— la única que puede decir que está es la orden: si alguien
        // la marcó lista para entrega (o ya va en el camión), la pieza está.
        // Antes se quedaba sin poderse entregar nunca, y la orden salía en
        // despacho con "no tiene nada listo para entregar".
        if ($produccion === null) {
            $estadoOrden = $this->relationLoaded('orden')
                ? $this->orden?->estado
                : Orden::whereKey($this->orden_id)->value('estado');

            return in_array($estadoOrden, ['listo_entrega', 'en_camino'], true);
        }

        // "Entregado" en producción no siempre es cierto: en el tablero se
        // puede poner a mano, y hubo piezas marcadas así sin haber salido
        // nunca (la #1257 y otras siete). Si al cliente le falta —lo mira
        // pendienteEntregar(), arriba—, la pieza está hecha y se puede llevar.
        return in_array($produccion->estado, ['listo', 'entregado'], true);
    }

    public function lineasEntrega()
    {
        return $this->hasMany(EntregaLinea::class, 'orden_item_id');
    }

    /** Los que cuentan para el total: lo devuelto ya no se cobra. */
    public function scopeVivos($query)
    {
        return $query->whereNull('devuelto_en');
    }

    /**
     * Los que al cliente todavía le faltan (la versión en SQL de
     * pendienteEntregar() > 0). Es lo único que puede estar atrasado: lo ya
     * entregado cumplió su fecha aunque esa fecha haya pasado.
     */
    public function scopePorEntregar($query)
    {
        return $query->whereNull('devuelto_en')
            ->whereRaw('cantidad > COALESCE(cantidad_entregada, 0)');
    }

    /**
     * ¿Este producto está atrasado? Le falta al cliente y su fecha de entrega
     * ya pasó. Caso real (#1328, usuario, 2026-12-07): la base y las sillas
     * (prometidas el 4 dic) se entregaron el 5; el sofá cama quedó para el 30
     * de enero. La orden salía "Atrasado" porque se miraba la fecha de la base
     * y las sillas, que ya tenía el cliente.
     */
    public function estaAtrasado(?\Carbon\CarbonInterface $hoy = null): bool
    {
        if (! $this->fecha_entrega_prom || $this->pendienteEntregar() <= 0) return false;
        $hoy ??= \App\Services\RangoFechas::hoy();

        return \Carbon\Carbon::parse($this->fecha_entrega_prom)->startOfDay()->lt($hoy->copy()->startOfDay());
    }

    public function orden()
    {
        return $this->belongsTo(Orden::class, 'orden_id');
    }

    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function promocion()
    {
        return $this->belongsTo(Promocion::class, 'promocion_id');
    }

    public function produccion()
    {
        return $this->hasOne(Produccion::class, 'orden_item_id');
    }

    public function variante()
    {
        return $this->belongsTo(ProductoVariante::class, 'variante_id');
    }

    public function tiendaOrigen()
    {
        return $this->belongsTo(Tienda::class, 'tienda_origen_id');
    }
}
