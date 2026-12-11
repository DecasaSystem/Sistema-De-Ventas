<?php

namespace App\Http\Controllers;

use App\Events\InventarioActualizado;
use App\Events\OrdenActualizada;
use App\Events\OrdenListaParaEntrega;
use App\Mail\CotizacionMail;
use App\Services\ConsumoTelas;
use App\Services\EntregaService;
use App\Services\NotificacionService;
use App\Models\Inventario;
use App\Models\Usuario;
use App\Models\InventarioMovimiento;
use App\Models\InventarioVariante;
use App\Models\InventarioVarianteCombinacion;
use App\Models\Comision;
use App\Models\DespachoItem;
use App\Models\Orden;
use App\Models\OrdenItem;
use App\Models\OrdenMensaje;
use App\Models\Pago;
use App\Models\Produccion;
use App\Models\Producto;
use App\Models\ProductoVariante;
use App\Models\Tienda;
use App\Support\ConvierteImagenesPdf;
use App\Support\FechaPrometida;
use App\Support\StockMedida;
use App\Support\StockVariantes;
use App\Services\NumeracionOrdenes;
use App\Support\PdfOrdenUnaHoja;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Support\Esquema;

class OrdenController extends Controller
{
    use ConvierteImagenesPdf;

    /**
     * Órdenes que ya salieron: se corrigen los papeles, no el negocio.
     *
     * Antes no se podían tocar en absoluto, y eso dejaba una orden entregada
     * con la foto de la factura borrosa sin forma de arreglarla. Ahora se
     * entra a editar igual, pero sólo a lo que no mueve nada: fotos, notas,
     * datos de contacto y las specs y bocetos de lo que se fabricó.
     */
    private const ESTADOS_SOLO_PAPELES = ['listo_entrega', 'en_camino', 'entregado'];

    /**
     * Lo que no se toca cuando la orden ya salió: esto ya se cobró, ya
     * descontó bodega y ya calculó comisión. Cambiar un producto entregado
     * tiene su propio camino (`cambiarProductoEntregado`), que sabe no
     * cobrarlo dos veces.
     */
    private const CAMPOS_QUE_MUEVEN_PLATA = [
        'descuento_total', 'descuento_condicionado_monto', 'costo_envio', 'anticipo_pct',
        'vendedor_id', 'tienda_id', 'tienda_abonada_id', 'covendedor_id', 'es_compartida',
    ];

    // `retapizar` va aquí aunque no sea plata: mandar al taller un mueble que
    // ya se entregó no tiene sentido, y sacarlo del taller tampoco.
    private const CAMPOS_ITEM_QUE_MUEVEN_PLATA = ['precio_unitario', 'cantidad', 'producto_id', 'retapizar'];

    /**
     * Lo que un supervisor sí puede corregir en una orden que ya salió: el
     * precio (de cada ítem y los descuentos). No toca bodega, solo cuánto
     * valió la venta — y de ahí, la comisión y la cartera.
     */
    private const CAMPOS_PRECIO_ORDEN = ['descuento_total', 'descuento_condicionado_monto', 'costo_envio'];

    /**
     * Lo otro que un supervisor puede corregir en una orden que ya salió: con
     * quién se reparte la comisión. Un independiente que olvidó compartir una
     * venta con el almacén, o una venta a nombre del asesor equivocado, se
     * notan cuando ya se entregó —muchas veces al liquidar el mes—. No toca
     * bodega ni la plata del cliente: solo rehace las comisiones sin pagar.
     *
     * La tienda de la orden no va aquí: de ella sale lo apartado en bodega.
     */
    private const CAMPOS_REPARTO_COMISION = ['vendedor_id', 'tienda_abonada_id', 'covendedor_id', 'es_compartida'];

    /**
     * Buscar una orden como la escribe la gente: por el cliente o por su número.
     *
     * El número de una orden depende de su serie: la venta normal lleva el
     * consecutivo (#2567), la de descuento especial "FV2-45" y la restauración
     * "R-1098". Antes solo el consecutivo se buscaba por pedazos; una
     * restauración solo aparecía escribiendo "R-1098" completo, "1098" a secas
     * no la encontraba, y "R" o "fv2" no traían nada.
     *
     *   2567 / #25   el consecutivo, el número de cualquier serie o el que tenía
     *                una anulada que lo contenga; las exactas van primero.
     *   R, R-, fv2   todas las de esa serie.
     *   R-10, fv245  las de esa serie cuyo número empieza así ("FV2-45" trae la
     *                45, la 450, la 4512…). Con guion, espacio o pegado, y en
     *                mayúsculas o minúsculas.
     *
     * Todo lo demás se busca en el nombre del cliente, igual que antes. Una
     * serie no: "R" traería a todo cliente con una erre en el nombre.
     */
    private function buscarPorClienteONumero($query, string $search): void
    {
        $limpio = trim(ltrim(trim($search), '#'));   // "#123" = "123"
        if ($limpio === '') return;

        $term = '%' . mb_strtolower($limpio) . '%';

        // ¿Empieza por el nombre de una serie? Las que existen, más largas
        // primero: así "FV2-4" es la serie FV2 con el 4, y no la F con "V2-4".
        $series = collect([Orden::SERIE_FV2, Orden::SERIE_RESTAURACION])
            ->merge(Orden::query()->whereNotNull('serie')->distinct()->pluck('serie'))
            ->map(fn ($s) => strtoupper((string) $s))
            ->filter()
            ->unique()
            ->sortByDesc(fn ($s) => strlen($s))
            ->values();

        $deSerie = null;   // ['serie' => 'FV2', 'numero' => '45' | '']
        $mayus   = strtoupper($limpio);
        foreach ($series as $s) {
            if (str_starts_with($mayus, $s)) {
                $resto = ltrim(substr($mayus, strlen($s)), " -\t");
                if ($resto === '' || ctype_digit($resto)) {
                    $deSerie = ['serie' => $s, 'numero' => $resto];
                    break;
                }
            }
        }

        $soloNumero = ctype_digit($limpio);

        // El nombre se busca palabra por palabra, en cualquier orden: "maria
        // gomez" encuentra a "María Elena Gómez". Antes se buscaba el texto
        // pegado y con el segundo nombre de por medio no salía nada.
        $palabras = collect(preg_split('/\s+/u', mb_strtolower($limpio)))
            ->filter(fn ($p) => $p !== '')
            ->map(fn ($p) => '%' . $p . '%')
            ->values();

        $query->where(function ($q) use ($term, $limpio, $deSerie, $soloNumero, $palabras) {
            // Una anulada que soltó su número se sigue buscando por el que
            // tenía: es el que está en el papel del cliente.
            $q->whereRaw('LOWER(COALESCE(numero_anulado, "")) LIKE ?', [$term]);

            // Lo que se escribió es una serie ("R", "fv2", "R-10"): se busca en
            // ella y no en los nombres. Si no, "R" traía a todo cliente con
            // una erre en el nombre, y lo que se quería eran las restauraciones.
            // Un número solo tampoco es un nombre.
            if (! $deSerie && ! $soloNumero) {
                $q->orWhereHas('cliente', function ($c) use ($palabras) {
                    foreach ($palabras as $p) $c->whereRaw('LOWER(nombre) LIKE ?', [$p]);
                });
                // La orden sin cliente registrado lleva el nombre del contacto.
                $q->orWhere(function ($c) use ($palabras) {
                    $c->whereNull('cliente_id');
                    foreach ($palabras as $p) $c->whereRaw('LOWER(COALESCE(contacto_nombre, "")) LIKE ?', [$p]);
                });
            }

            if ($soloNumero) {
                $q->orWhereRaw('CAST(numero_orden AS CHAR) LIKE ?', ["%{$limpio}%"])
                  ->orWhereRaw('CAST(serie_numero AS CHAR) LIKE ?', ["%{$limpio}%"])
                  // El id de la base solo es "el número" de las que todavía no
                  // tienen consecutivo (así las muestra `referencia`). Antes se
                  // comparaba siempre: buscar "45" traía también una orden
                  // cualquiera cuyo id interno era 45 y que en pantalla es #1290.
                  ->orWhere(fn ($q2) => $q2->whereNull('numero_orden')->whereNull('serie_numero')->where('id', (int) $limpio));

                // Un celular (7 dígitos o más): también el del cliente.
                if (strlen($limpio) >= 7) {
                    $q->orWhereHas('cliente', fn ($c) => $c->where('telefono', 'like', "%{$limpio}%"))
                      ->orWhere('contacto_telefono', 'like', "%{$limpio}%");
                }
            }

            if ($deSerie) {
                $q->orWhere(function ($q2) use ($deSerie) {
                    $q2->where('serie', $deSerie['serie']);
                    if ($deSerie['numero'] !== '') {
                        $q2->whereRaw('CAST(serie_numero AS CHAR) LIKE ?', [$deSerie['numero'] . '%']);
                    }
                });
            }
        });

        // Lo que más se parece a lo que se escribió, arriba: el número exacto,
        // después los que empiezan así y al final los que solo lo contienen.
        // Quien busca "45" quiere la 45; luego la 450 antes que la 2045.
        if ($soloNumero) {
            $n = (int) $limpio;
            $query->orderByRaw(
                'CASE WHEN numero_orden = ? OR serie_numero = ? THEN 0
                      WHEN CAST(numero_orden AS CHAR) LIKE ? OR CAST(serie_numero AS CHAR) LIKE ? THEN 1
                      ELSE 2 END',
                [$n, $n, "{$limpio}%", "{$limpio}%"]
            );
        } elseif ($deSerie && $deSerie['numero'] !== '') {
            $query->orderByRaw(
                'CASE WHEN serie = ? AND serie_numero = ? THEN 0 ELSE 1 END',
                [$deSerie['serie'], (int) $deSerie['numero']]
            );
        }

        // Al buscar, lo que sigue vivo va primero, después lo entregado y al
        // final lo cancelado (usuario, 2026-12-01: "que salgan primero las que
        // siguen activas y de último las entregadas"). Va después de qué tanto
        // se parece el número y antes de lo fijado y la fecha.
        $query->orderByRaw("CASE WHEN estado = 'cancelado' THEN 2 WHEN estado = 'entregado' THEN 1 ELSE 0 END");
    }

    /**
     * GET /api/ordenes/sugerencias?q=maira gonsales
     *
     * "¿Quisiste decir…?": cuando la búsqueda por nombre no encuentra nada, los
     * clientes con un nombre parecido. Solo entre los de órdenes que quien
     * busca puede ver: a un vendedor no se le sugieren clientes ajenos.
     */
    public function sugerenciasBusqueda(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        // Un número o una serie ("2567", "R-10", "fv2") no es un nombre.
        if (mb_strlen($q) < 3 || preg_match('/\d/', $q)) {
            return response()->json([]);
        }

        $clientes = \App\Models\Cliente::query()
            ->whereIn('id', Orden::query()
                ->visiblesPara($request->user())
                ->where('estado', '!=', 'cotizacion')
                ->whereNotNull('cliente_id')
                ->select('cliente_id'))
            ->pluck('nombre');

        return response()->json(
            collect(\App\Support\NombresParecidos::para($q, $clientes))
                ->map(fn ($nombre) => ['nombre' => $nombre])
                ->values()
        );
    }

    /**
     * GET /api/ordenes/vendedores
     *
     * Los vendedores que se ofrecen en el filtro "Vendedor" de Órdenes. Salen
     * de las órdenes que la persona ve (visiblesPara), no de la lista de
     * usuarios: así al supervisor le salen todos los que han vendido y al
     * vendedor los de su tienda y con quienes compartió, sin dejarle ver
     * nombres de otras tiendas ni escoger a alguien cuyas órdenes no ve.
     */
    public function vendedoresDelFiltro(Request $request)
    {
        $base = fn () => Orden::query()
            ->where('estado', '!=', 'cotizacion')
            ->visiblesPara($request->user());

        $ids = $base()->whereNotNull('vendedor_id')->distinct()->pluck('vendedor_id')
            ->merge($base()->whereNotNull('covendedor_id')->distinct()->pluck('covendedor_id'))
            ->map(fn ($v) => (int) $v)->unique()->values();

        $vendedores = \App\Models\Usuario::whereIn('id', $ids)
            ->get(['id', 'nombre', 'activo'])
            // Los que siguen trabajando primero; los que ya no, al final.
            ->sortBy(fn ($u) => [($u->activo ?? true) ? 0 : 1, mb_strtolower($u->nombre)])
            ->values()
            ->map(fn ($u) => ['id' => $u->id, 'nombre' => $u->nombre, 'activo' => (bool) ($u->activo ?? true)]);

        return response()->json($vendedores);
    }

    /**
     * GET /api/ordenes
     * Vendedor: solo las suyas. Supervisor: todas.
     * Filtros: estado, tienda_id, vendedor_id, desde, hasta.
     */
    public function index(Request $request)
    {
        $usuario = $request->user();

        $query = Orden::with([
            'cliente:id,nombre,telefono',
            'tienda:id,nombre',
            'vendedor:id,nombre,independiente',
            // Con quién se comparte: la tarjeta de una restauración compartida lo dice.
            'covendedor:id,nombre',
            'tiendaAbonada:id,nombre',
            'items.produccion.pasoActual',
        ])->withSum('pagos', 'monto')
            // Las cotizaciones tienen su propio módulo: no se mezclan con órdenes.
            ->where('estado', '!=', 'cotizacion');

        // Lo suyo, lo que le compartieron y lo que le abonaron a su tienda.
        $query->visiblesPara($usuario);

        if ($v = $request->query('estado')) {
            $query->where('estado', $v);
        }
        if ($v = $request->query('tienda_id')) {
            $query->where('tienda_id', $v);
        }
        // Las de un vendedor: las que vendió y las que le compartieron
        // (covendedor), porque las dos son suyas y cobra por ellas. Va encima
        // de visiblesPara: solo recorta lo que la persona ya ve, nunca abre
        // órdenes de otra tienda.
        if ($v = (int) $request->query('vendedor_id')) {
            $query->where(fn ($q) => $q->where('vendedor_id', $v)->orWhere('covendedor_id', $v));
        }
        if ($v = $request->query('desde')) {
            $query->whereDate('created_at', '>=', $v);
        }
        if ($v = $request->query('hasta')) {
            $query->whereDate('created_at', '<=', $v);
        }
        // Apartado de órdenes con descuento especial: ?serie=FV2 solo esas, ?serie=normales
        // solo las que llevan consecutivo corriente.
        if ($v = $request->query('serie')) {
            $v === 'normales'
                ? $query->whereNull('serie')
                : $query->where('serie', strtoupper($v));
        }
        // Atrasadas: la misma regla que la etiqueta "Atrasado" de cada orden
        // (un producto que el cliente todavía no tiene, con la fecha de entrega
        // vencida, y la orden sin cerrar), en el estado que esté: en
        // producción, lista, esperando anticipo... Regla en Orden::scopeAtrasadas.
        if ($request->boolean('atrasados')) {
            $query->atrasadas();
        }
        if ($search = $request->query('search')) {
            $this->buscarPorClienteONumero($query, (string) $search);
        }

        // Las que uno fijó van de primeras. El orden se arma en la consulta y no
        // al pintar, porque la lista viene paginada: si se ordenara después,
        // una orden fijada que cayó en la página 3 nunca subiría.
        $uid = $request->user()->id;
        $ordenes = $query
            ->addSelect([
                'fijada' => DB::table('orden_fijadas')
                    ->selectRaw('1')
                    ->whereColumn('orden_fijadas.orden_id', 'ordenes.id')
                    ->where('orden_fijadas.usuario_id', $uid)
                    ->limit(1),
            ])
            ->when($request->query('orden') === 'entrega', function ($q) {
                // Por lo que se entrega primero. Solo lo que sigue pendiente:
                // preguntarse "qué sale esta semana" no incluye lo que ya se
                // entregó ni lo cancelado.
                //
                // La fecha de una orden es la del ítem MÁS LEJANO —el cliente
                // recibe todo cuando esté listo el último— y se ignoran los que
                // devolvió para cambiar, que ya no se entregan.
                //
                // Acá no se respeta lo fijado a propósito: si uno pide ver por
                // urgencia y algo fijado se cuela arriba sin que le toque, la
                // lista deja de responder a la pregunta que se le hizo.
                $fecha = '(SELECT MAX(oi.fecha_entrega_prom) FROM orden_items oi
                           WHERE oi.orden_id = ordenes.id AND oi.devuelto_en IS NULL)';

                $q->whereNotIn('estado', ['entregado', 'cancelado', 'borrador', 'cotizacion'])
                  // Las que todavía no tienen fecha van al final: no se sabe
                  // cuándo salen, así que no pueden encabezar una lista de
                  // urgencias. En MySQL un NULL se ordenaría primero.
                  ->orderByRaw("$fecha IS NULL")
                  ->orderByRaw("$fecha ASC");
            }, function ($q) use ($uid) {
                $q->orderByRaw('(SELECT 1 FROM orden_fijadas f WHERE f.orden_id = ordenes.id AND f.usuario_id = ?) IS NOT NULL DESC', [$uid])
                  // Un borrador completado hoy es una venta de hoy, aunque se
                  // haya empezado hace dos semanas: si se ordenara por
                  // `created_at` caería al fondo y nadie lo vería.
                  ->orderByRaw('COALESCE(confirmada_en, created_at) DESC');
            })
            // La página normal son 20. Se deja pedir más para que quien ya
            // había bajado por la lista pueda recargarla entera de una: si se
            // le devolvieran solo las primeras 20, perdería el sitio donde iba.
            ->paginate(min((int) $request->query('per_page', 20) ?: 20, 200));

        $hoy = \App\Services\RangoFechas::hoy();

        OrdenItem::precargarVariantes($ordenes->getCollection()->pluck('items')->flatten());

        $ordenes->getCollection()->transform(function ($o) use ($hoy) {
            $o->fijada          = (bool) $o->fijada;
            $o->total_pagado    = (float) ($o->pagos_sum_monto ?? 0);
            $o->saldo_pendiente = (float) $o->valor_total - $o->total_pagado;
            // "Entrega parcial 1/2": los ítems ya vienen cargados, sale de ahí.
            $o->entrega         = $o->resumenEntrega();

            // Paso actual de producción (solo órdenes en_produccion con pasos activos)
            $o->paso_produccion_actual = null;
            if ($o->estado === 'en_produccion') {
                foreach ($o->items as $item) {
                    if (! $item->produccion) continue;
                    if ($item->produccion->estado === 'pendiente_despachador') {
                        $o->paso_produccion_actual = 'pendiente_despachador';
                        break;
                    }
                    $paso = $item->produccion->pasoActual;
                    if ($paso && $paso->estado === 'en_proceso') {
                        $o->paso_produccion_actual = $paso->tipo_proceso;
                        break;
                    }
                }
            }

            // ¿Algún producto que al cliente le falta ya pasó su fecha? (lo
            // entregado no cuenta; regla en Orden::estaAtrasada).
            $o->atrasado = $o->estaAtrasada($hoy);

            unset($o->items);
            return $o;
        });

        return response()->json($ordenes);
    }

    /**
     * POST /api/ordenes
     *
     * Crea la orden, reserva inventario, registra anticipo y
     * crea registros de producción para items personalizados.
     * Todo en una sola transacción atómica.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'cliente_id'                    => 'required|exists:clientes,id',
            'tienda_id'                     => 'required|exists:tiendas,id',
            'canal'                         => 'required|in:fisica,whatsapp,instagram,facebook,pagina,red_social,otro',
            'tipo'                          => 'nullable|in:venta,restauracion',
            // 0 es válido: el formulario ofrece "$0 — sin anticipo" y la orden
            // queda pendiente de pago. Con min:1 esa opción devolvía un error de
            // validación en inglés sobre un campo que el vendedor no ve, y la
            // conclusión era "solo me deja crear la orden con el 50%".
            'anticipo_pct'                  => 'nullable|numeric|min:0|max:100',
            'descuento_total'               => 'nullable|numeric|min:0',
            // El flete que se le cobra al cliente (usuario, 2026-12-04).
            'costo_envio'                   => 'nullable|numeric|min:0|max:100000000',
            // `after` ademas de `date`: un ano mal tecleado —"0026" por
            // "2026"— pasa como fecha valida y queda guardado, y luego
            // encabeza cualquier lista ordenada por entrega.
            'fecha_sugerida_vendedor'       => 'nullable|date|after:2020-01-01|before:2100-01-01',
            // Separado: pagó pero todavía no dice para cuándo (usuario, 2026-12-11).
            'es_separado'                   => 'nullable|boolean',
            'notas'                              => 'nullable|string|max:1000',
            'factura_foto_url'                   => 'nullable|string|max:500',
            // Varias fotos del comprobante; factura_foto_url se llena con la primera.
            'factura_fotos'                      => 'nullable|array|max:10',
            'factura_fotos.*'                    => 'string|max:500',
            'firma_url'                          => 'nullable|string|max:500',
            'anexo_foto_url'                     => 'nullable|string|max:500',
            // La declaración de diseños especiales firmada en papel.
            'declaracion_foto_url'               => 'nullable|string|max:500',
            'departamento_envio'                 => 'nullable|string|max:100',
            'ciudad_envio'                       => 'nullable|string|max:100',
            'direccion_envio'                    => 'nullable|string|max:300',
            'anticipo_monto'                       => 'required|numeric|min:0',
            // En un borrador: lo que el vendedor puso del anticipo, para
            // seguirlo igual. No se registra ningún pago (ver anticipo_borrador).
            'anticipo_plan'                        => 'nullable|array',
            'anticipo_plan.monto'                  => 'nullable|numeric|min:0',
            'anticipo_plan.metodo'                 => 'nullable|in:efectivo,transferencia,tarjeta,addi,otro',
            'anticipo_plan.referencia'             => 'nullable|string|max:100',
            'anticipo_plan.partido'                => 'nullable|boolean',
            'anticipo_plan.monto1'                 => 'nullable|numeric|min:0',
            'anticipo_plan.metodo2'                => 'nullable|in:efectivo,transferencia,tarjeta,addi,otro',
            'anticipo_plan.referencia2'            => 'nullable|string|max:100',
            'anticipo_metodo'                      => 'nullable|in:efectivo,transferencia,tarjeta,addi,otro',
            'anticipo_referencia'                  => 'nullable|string|max:100',
            'anticipo_pagos'                       => 'nullable|array|min:1',
            'anticipo_pagos.*.monto'               => 'required_with:anticipo_pagos|numeric|min:0.01',
            'anticipo_pagos.*.metodo'              => 'required_with:anticipo_pagos|in:efectivo,transferencia,tarjeta,addi,otro',
            'anticipo_pagos.*.referencia'          => 'nullable|string|max:100',
            'guardar_borrador'                     => 'nullable|boolean',
            'entrega_inmediata'                    => 'nullable|boolean',
            // El cliente lo recoge en la tienda más tarde: no va en el camión.
            'recoge_en_tienda'                     => 'nullable|boolean',
            // Orden con descuento especial (serie FV2): numeración propia, sigue contando
            // como venta y generando comisión.
            'es_fv2'                               => 'nullable|boolean',
            // FV2 a la que no se le quita el IVA en la comisión. Solo cuenta si
            // quien la crea tiene el permiso (Trabajadores).
            'fv2_sin_iva'                          => 'nullable|boolean',
            'tienda_abonada_id'                    => 'nullable|integer|exists:tiendas,id',
            'motivo_serie'                         => 'nullable|string|max:300',
            // Descuento que solo vale si paga en efectivo o transferencia. Se
            // acepta en pesos o en %; el monto tiene prioridad porque es lo que
            // el vendedor escribió y no debe recalcularse desde un % redondeado.
            'descuento_condicionado_pct'           => 'nullable|numeric|min:0|max:100',
            'descuento_condicionado_monto'         => 'nullable|numeric|min:0',
            'es_compartida'                      => 'nullable|boolean',
            'covendedor_id'                      => 'nullable|integer|exists:usuarios,id',
            'items'                              => 'required|array|min:1',
            'items.*.producto_id'                => 'nullable|exists:productos,id',
            'items.*.nombre_custom'              => 'required_without:items.*.producto_id|nullable|string|max:200',
            'items.*.categoria_custom'           => 'nullable|string|max:100',
            'items.*.variante_id'                => 'nullable|exists:producto_variantes,id',
            // La opción elegida (la medida de la cama, el color). Faltaba en las
            // reglas, así que aunque la pantalla la mandara, validate() la
            // descartaba y el ítem se guardaba sin decir cuál era.
            'items.*.combo_config_id'            => 'nullable|integer|exists:producto_variante_configs,id',
            'items.*.variante_detalle'           => 'nullable|string|max:200',
            // Se sabe la medida pero no la tela: se define después desde la
            // orden y no se despacha sin ella (ver definirTela).
            'items.*.tela_por_definir'           => 'nullable|boolean',
            // Producto en juego: 'juego' (cantidad = juegos × piezas) o
            // 'pieza' (piezas sueltas). Ver OrdenItem::datosDeJuego.
            'items.*.venta_juego'                => 'nullable|in:juego,pieza',
            'items.*.tienda_origen_id'           => 'nullable|exists:tiendas,id',
            'items.*.cantidad'                   => 'required|integer|min:1',
            'items.*.precio_unitario'            => 'required|numeric|min:0',
            // El descuento propio del producto (el precio ya llega rebajado):
            // solo para mostrarlo y seguir el borrador. Ver OrdenItem::descuentoDe.
            'items.*.descuento_unitario'         => 'nullable|numeric|min:0',
            'items.*.descuento_pct'              => 'nullable|numeric|min:0|max:100',
            // La promoción con la que se rebajó (ver promocionDelItem).
            'items.*.promocion_id'               => 'nullable|integer',
            'items.*.es_personalizado'           => 'nullable|boolean',
            'items.*.fabricar_pedido'            => 'nullable|boolean',
            'items.*.es_restauracion'            => 'nullable|boolean',
            'items.*.producto_unico'             => 'nullable|boolean',
            // Mueble de stock que se manda a la fábrica a cambiarle la tela:
            // se aparta como catálogo y a la vez entra al taller.
            'items.*.retapizar'                  => 'nullable|boolean',
            'items.*.es_regalo'                  => 'nullable|boolean',
            'items.*.usa_stock_tienda'           => 'nullable|boolean',
            // "Se lo lleva ahora": este producto sale con el cliente de una.
            'items.*.llevar_ahora'               => 'nullable|boolean',
            'items.*.specs_personalizacion'      => 'nullable|array',
            // Cómo va el mueble especial, dicho para el cliente (DeclaracionEspeciales).
            'items.*.ficha_especial'             => 'nullable|array',
            'items.*.boceto_url'                 => 'nullable|string|max:500',
            'items.*.boceto_urls'                => 'nullable|array|max:10',
            'items.*.boceto_urls.*'              => 'nullable|string|max:500',
            'items.*.fecha_entrega_prometida'    => 'nullable|date',
            // La clave de este envío: la pantalla la genera al abrir el
            // formulario y la repite en cada reintento. Ver ordenYaEnviada().
            'clave_envio'                        => 'nullable|string|max:64',
            // Seguir un borrador: la misma pantalla de "Nueva orden", con lo
            // que se había guardado, y la misma puerta para confirmarlo. Los
            // ítems que ya existían llegan con su id y se actualizan en su
            // sitio (no se borran y recrean: pueden tener una consulta de
            // costo colgada).
            'borrador_id'                        => 'nullable|integer',
            // La cotización que se está pasando a orden desde Nueva orden: se
            // convierte en su sitio, como un borrador (ver abajo).
            'cotizacion_id'                      => 'nullable|integer',
            'items.*.id'                         => 'nullable|integer',
            // El anexo de garantías firmado en el sistema (en la tienda o a
            // distancia). Ver AnexoGarantiaController.
            'anexo_id'                           => 'nullable|integer',
        ]);

        // El mismo envío que ya llegó (se cortó el internet, la respuesta no
        // volvió, le dio dos veces): se devuelve la orden que ya existe en
        // vez de crear otra. Va lo primero: más abajo el segundo envío podría
        // fallar por "sin stock", porque lo apartó el primero.
        if ($yaEnviada = $this->ordenYaEnviada($data['clave_envio'] ?? null)) {
            return $yaEnviada;
        }

        // Todo usuario debe tener su firma registrada antes de crear órdenes
        if (! $request->user()->firma_url) {
            return response()->json([
                'message' => 'Debes registrar tu firma en Mi Perfil antes de crear órdenes.',
            ], 422);
        }

        $guardarBorrador = $request->boolean('guardar_borrador', false);

        // El borrador que se está siguiendo, si viene uno. Se revisa aquí y se
        // vuelve a bloquear dentro de la transacción: dos pestañas
        // confirmándolo a la vez no pueden hacer dos ventas.
        $borradorId = $data['borrador_id'] ?? null;

        // Pasar una cotización a orden desde Nueva orden (usuario, 2026-12-03:
        // "que no se pierda ningún dato"): la misma fila se vuelve la orden,
        // por esta misma puerta (anexo firmado o a distancia, anticipo en dos
        // medios, compartida, se lo lleva ahora…), como un borrador. Si
        // mientras tanto se guardó como borrador (venta a distancia esperando
        // la firma), ya es un borrador y se sigue como tal.
        $desdeCotizacion = false;
        if (! $borradorId && ! empty($data['cotizacion_id'])) {
            $cot = Orden::find($data['cotizacion_id']);
            if (! $cot) {
                return response()->json(['message' => 'Esa cotización ya no existe.'], 404);
            }
            if ($cot->estado === 'cotizacion') {
                if ($cot->cotizacion_estado === 'convertida') {
                    return response()->json(['message' => 'Esta cotización ya se convirtió en orden.', 'orden_id' => $cot->id], 422);
                }
                if ($cot->cotizacion_estado === 'perdida') {
                    return response()->json(['message' => 'Esta cotización está marcada como perdida. Ábrela otra vez para pasarla a orden.'], 422);
                }
                $u = $request->user();
                if (! ($u->rol === 'supervisor' || (bool) ($u->facturacion ?? false) || (int) $cot->vendedor_id === (int) $u->id)) {
                    return response()->json(['message' => 'No tienes permiso para convertir esta cotización.'], 403);
                }
                $desdeCotizacion = true;
                $idsCot = $cot->items()->pluck('id')->map(fn ($id) => (int) $id)->all();
                foreach ($data['items'] as $i) {
                    if (! empty($i['id']) && ! in_array((int) $i['id'], $idsCot, true)) {
                        return response()->json(['message' => 'Uno de los productos no es de esta cotización.'], 422);
                    }
                }
            } elseif ($cot->estado !== 'borrador') {
                return response()->json(['message' => 'Esta cotización ya se convirtió en orden.', 'orden_id' => $cot->id], 422);
            }
            $borradorId = $cot->id;
        }

        if ($borradorId && ! $desdeCotizacion) {
            $borrador = Orden::find($borradorId);
            if (! $borrador) {
                return response()->json(['message' => 'Ese borrador ya no existe.'], 404);
            }
            if ($borrador->estado !== 'borrador') {
                return response()->json([
                    'message'  => 'Este borrador ya se confirmó o se canceló.',
                    'orden_id' => $borrador->id,
                ], 422);
            }
            if (! $borrador->laPuedeEditar($request->user())) {
                return response()->json(['message' => 'No tienes permiso para seguir este borrador.'], 403);
            }
            // Los ítems que dicen ser del borrador tienen que serlo.
            $idsBorrador = $borrador->items()->pluck('id')->map(fn ($id) => (int) $id)->all();
            foreach ($data['items'] as $i) {
                if (! empty($i['id']) && ! in_array((int) $i['id'], $idsBorrador, true)) {
                    return response()->json(['message' => 'Uno de los productos no es de este borrador.'], 422);
                }
            }
        }

        // Separado (usuario, 2026-12-11): el cliente pagó, pero todavía no dice
        // para cuándo lo quiere. La orden queda sin fecha (ni la de la orden ni
        // la de cada producto), así no sale atrasada; un supervisor se la pone
        // en el detalle cuando el cliente avise. Lo que sale con el cliente de
        // una no es un separado.
        $esSeparado = $request->boolean('es_separado') && ! $request->boolean('entrega_inmediata');
        if ($esSeparado) {
            $data['fecha_sugerida_vendedor'] = null;
            foreach ($data['items'] as $n => $i) {
                $data['items'][$n]['fecha_entrega_prometida'] = null;
            }
        }

        // La fecha prometida no va en un día que ya pasó (FechaPrometida).
        // Lo que ya traía el borrador se respeta. La orden que se crea sola al
        // firmar (OrdenDelAnexo) tampoco se frena: la fecha la escogió el
        // vendedor al mandar el enlace y el cliente pudo firmar días después.
        if (! $request->attributes->get('orden_del_anexo')) {
            $yaPuestas = $borradorId
                ? array_merge(
                    [Orden::whereKey($borradorId)->value('fecha_sugerida_vendedor')],
                    OrdenItem::where('orden_id', $borradorId)->pluck('fecha_entrega_prom')->all(),
                )
                : [];
            FechaPrometida::frenarSiYaPaso($data['fecha_sugerida_vendedor'] ?? null, $yaPuestas, 'fecha_sugerida_vendedor');
            foreach ($data['items'] as $n => $i) {
                FechaPrometida::frenarSiYaPaso($i['fecha_entrega_prometida'] ?? null, $yaPuestas, "items.$n.fecha_entrega_prometida");
            }
        }

        // Con quién se comparte: vendedor, supervisor o alguien marcado "Apto
        // para compartir ventas". Un borrador que ya lo traía sigue igual.
        if (! empty($data['es_compartida']) && ! empty($data['covendedor_id'])
            && (int) $data['covendedor_id'] !== (int) ($borradorId ? Orden::whereKey($borradorId)->value('covendedor_id') : 0)
            && ($error = self::porQueNoSeComparteCon((int) $data['covendedor_id']))) {
            return response()->json(['message' => $error], 422);
        }

        $tiendaId        = $data['tienda_id'];
        $anticupoPct     = $data['anticipo_pct'] ?? 50;
        $esFv2           = $request->boolean('es_fv2', false);
        $fv2SinIva       = $esFv2 && $request->boolean('fv2_sin_iva') && $request->user()->puede_fv2_sin_iva;

        // Compartir la venta con otra tienda. Nació para los independientes (van
        // a un almacén, les pasan el contacto y cierran ellos), y desde el
        // 2026-11-12 también lo hacen los vendedores de tienda y los
        // supervisores (dueño: "eso debería ser posible"). Para ellos es 50/50
        // con la otra tienda, como una venta compartida con un asesor de allá:
        // la mitad le suma a su meta y la otra mitad a la de quien vendió. Lo
        // que cambia según quién vende lo decide
        // ComisionController::sincronizarAbonoAlmacen, no esta validación.
        $tiendaAbonadaId = $data['tienda_abonada_id'] ?? null;
        if ($tiendaAbonadaId) {
            if ((int) $tiendaAbonadaId === (int) $tiendaId) {
                return response()->json([
                    'message' => 'La tienda que se lleva la mitad no puede ser la misma de la orden.',
                ], 422);
            }
            // Las dos formas de compartir a la vez no estan definidas y no
            // cuadran: la venta se repartiria entre tres por dos reglas
            // distintas y sumaria mas de lo que vale.
            if ($request->boolean('es_compartida')) {
                return response()->json([
                    'message' => 'Una venta se comparte con otro asesor o con un almacén, no con los dos.',
                ], 422);
            }
        }

        // "Se lo lleva ahora": el cliente sale de la tienda con esos productos.
        // Es por producto —el reloj se lo lleva, el mueble se fabrica— y solo
        // aplica a lo que ya existe: catálogo y mueble único. Un ítem para
        // fabricar marcado así se ignora sin tumbar la venta.
        //
        // `entrega_inmediata` es la marca vieja de toda la orden: equivale a
        // marcar todo lo que se pueda. La marca se guarda SIEMPRE, incluso en
        // un borrador: es la intención del vendedor y hay que respetarla al
        // completarlo. Lo que sí espera al borrador es la ENTREGA en sí.
        $quiereEntregaInmediata = $request->boolean('entrega_inmediata', false);
        // "Tela por definir" apagado en Gestión → Ajustes: la medida se vende
        // sola, como cualquier producto (también si una pantalla vieja manda
        // la marca).
        $pideTela = \App\Support\AjustesSistema::pideTela();
        foreach ($data['items'] as $k => $i) {
            if (! $pideTela) {
                $data['items'][$k]['tela_por_definir'] = false;
                $i['tela_por_definir'] = false;
            }
            // Producto que se vende en juego: la cantidad llega en piezas.
            $juego = OrdenItem::datosDeJuego($i);
            if (is_string($juego)) {
                return response()->json(['message' => $juego], 422);
            }
            $data['items'][$k]['_juego'] = $juego;

            // Cambio de tela: es un mueble de stock —de catálogo, con
            // producto— que además pasa por la fábrica. Sobre un
            // personalizado o un mueble único no tiene sentido: esos no
            // tienen stock que apartar.
            $retapizar = ! empty($i['retapizar']);
            if ($retapizar) {
                if (empty($i['producto_id']) || ! empty($i['es_personalizado']) || ! empty($i['producto_unico'])) {
                    return response()->json([
                        'message' => 'Llevarlo a la fábrica solo aplica a un mueble que está en inventario.',
                    ], 422);
                }
                // Sin saber qué hacerle (la tela nueva, el color, el arreglo)
                // el taller no tiene nada que hacer con él.
                if ($falta = OrdenItem::faltaParaFabrica($i['specs_personalizacion'] ?? [], 'el mueble')) {
                    return response()->json(['message' => $falta], 422);
                }
            }
            $data['items'][$k]['retapizar'] = $retapizar;

            $seLleva = $quiereEntregaInmediata || ! empty($i['llevar_ahora']);
            // Lo que se retapiza existe, pero se va a la fábrica, no con el
            // cliente: no se puede llevar hoy.
            // Con la tela por definir tampoco: no se sabe cuál sale.
            $existe  = ! empty($i['producto_unico'])
                    || (empty($i['es_personalizado']) && ! empty($i['producto_id']) && ! $retapizar
                        && empty($i['tela_por_definir']));
            $data['items'][$k]['llevar_ahora'] = $seLleva && $existe;
        }
        $hayParaLlevar = collect($data['items'])->contains(fn ($i) => $i['llevar_ahora']);

        // "Lo recoge en la tienda" (usuario, 2026-11-28): queda de ir por él
        // después, así que la orden no entra a la cola del camión. Solo con lo
        // que ya existe: si algo se fabrica o se retapiza, sale del taller y
        // lo lleva el camión, y la marca se ignora (igual que "se lo lleva
        // ahora" en lo que se fabrica). Si se lo lleva todo hoy, sobra.
        // "Ya existe" es lo mismo que arriba para "se lo lleva ahora": de
        // catálogo sin retapizar, o mueble único (la tela por definir sí vale:
        // se recoge cuando la escojan).
        $recogeEnTienda = $request->boolean('recoge_en_tienda')
            && collect($data['items'])->every(fn ($i) => ! empty($i['producto_unico'])
                || (empty($i['es_personalizado']) && ! empty($i['producto_id']) && empty($i['retapizar'])))
            && ! collect($data['items'])->every(fn ($i) => $i['llevar_ahora']);

        // Calcular valor total server-side (subtotal de ítems menos descuento global)
        $subtotalItems = collect($data['items'])->sum(
            fn ($i) => $i['cantidad'] * $i['precio_unitario']
        );
        $descuentoTotal = min((float) ($data['descuento_total'] ?? 0), $subtotalItems);
        $baseCondicionado = $subtotalItems - $descuentoTotal;

        // Descuento por pagar en efectivo o transferencia. Se calcula sobre la base
        // ya rebajada para no descontar dos veces sobre lo mismo.
        //
        // Si algún método del anticipo inicial no es efectivo ni transferencia,
        // el descuento no se otorga desde el principio: la condición ya está
        // incumplida y no tiene sentido darlo para quitarlo en el mismo acto.
        $montoCondicionadoPedido = isset($data['descuento_condicionado_monto'])
            ? (float) $data['descuento_condicionado_monto']
            : null;
        $pctCondicionado = $montoCondicionadoPedido !== null
            ? ($baseCondicionado > 0 ? $montoCondicionadoPedido / $baseCondicionado * 100 : 0)
            : (float) ($data['descuento_condicionado_pct'] ?? 0);

        $metodosAnticipo = ! empty($data['anticipo_pagos'])
            ? array_column($data['anticipo_pagos'], 'metodo')
            : (($data['anticipo_monto'] ?? 0) > 0 ? [$data['anticipo_metodo'] ?? 'efectivo'] : []);

        $anticipoPierdeDescuento = collect($metodosAnticipo)
            ->contains(fn($m) => Orden::metodoPierdeDescuento($m));

        // Si vino el monto se respeta tal cual; si vino el %, se calcula. Nunca
        // se recalcula un monto recibido a partir de su % derivado: perdería pesos.
        $descuentoCondicionado = 0.0;
        if (! $anticipoPierdeDescuento) {
            $descuentoCondicionado = $montoCondicionadoPedido !== null
                ? round($montoCondicionadoPedido, 2)
                : round($baseCondicionado * $pctCondicionado / 100, 2);

            $descuentoCondicionado = max(0.0, min($descuentoCondicionado, $baseCondicionado));
        }

        // El flete va encima, entero: ningún descuento lo rebaja y no es venta
        // (no suma a la meta ni a la bonificación; ver Orden::costoEnvio).
        $costoEnvio = round(max(0.0, (float) ($data['costo_envio'] ?? 0)), 2);

        $valorTotal = $baseCondicionado - $descuentoCondicionado + $costoEnvio;

        // Una restauración no le suma a la meta de la tienda y una venta sí,
        // así que no pueden ir juntas: la orden entera es de una cosa o de la
        // otra. Si se mezclaran no habría forma de decir cuánto cuenta.
        $conRest = collect($data['items'])->filter(fn ($i) => ! empty($i['es_restauracion']))->count();
        if ($conRest > 0 && $conRest < count($data['items'])) {
            return response()->json([
                'message' => 'Una orden es de venta o de restauración, no las dos. ' .
                             'Haz la restauración en una orden aparte.',
            ], 422);
        }

        // Detectar si hay ítems personalizados sin precio (cotización pendiente)
        // Un obsequio tambien va en $0, y no espera ningun precio. Antes se
        // miraba solo el precio, asi que una venta con un regalo quedaba
        // atrapada esperando una cotizacion que nadie iba a mandar.
        $tieneItemsCotizacionPendiente = collect($data['items'])->contains(
            // El cambio de tela también se cotiza: cuánto cuesta depende de
            // la tela nueva, y eso lo sabe el taller. El arreglo y el cambio
            // de color no: van con el precio del mueble, que el vendedor sube
            // si el arreglo se cobra.
            fn($i) => (($i['es_personalizado'] ?? false)
                        || ($i['retapizar'] && OrdenItem::trabajoFabrica($i['specs_personalizacion'] ?? []) === 'tela'))
                      && (($i['precio_unitario'] ?? 0) == 0)
                      && ! ($i['es_regalo'] ?? false)
                      // Un mueble que ya está hecho no tiene nada que cotizar:
                      // su precio se pone al venderlo, no lo calcula el taller.
                      && ! ($i['producto_unico'] ?? false)
        );

        // El anexo firmado en el sistema. Tiene que ser de este cliente y no
        // estar pegado a otra orden; y si se firmó a distancia viendo el
        // resumen, la orden tiene que ser la misma que el cliente vio.
        $anexo = null;
        if (! empty($data['anexo_id'])) {
            $anexo = \App\Models\AnexoGarantia::find($data['anexo_id']);
            if (! $anexo || ! $anexo->estaFirmado()) {
                return response()->json(['message' => 'El anexo de garantías todavía no está firmado.'], 422);
            }
            if ($anexo->orden_id && (int) $anexo->orden_id !== (int) $borradorId) {
                return response()->json(['message' => 'Ese anexo ya es de otra orden. Pídele al cliente que firme uno nuevo.'], 422);
            }
            if ($anexo->cliente_id && (int) $anexo->cliente_id !== (int) $data['cliente_id']) {
                return response()->json(['message' => 'El anexo lo firmó otro cliente.'], 422);
            }
            if ($anexo->resumen_hash && ! $guardarBorrador) {
                if (! $anexo->coincideCon($data['items'], (float) $descuentoTotal + (float) $descuentoCondicionado - $costoEnvio)) {
                    return response()->json([
                        'message' => 'La orden cambió después de que el cliente la firmó (productos, cantidades o precios). '
                                   . 'Envíale el enlace otra vez para que firme lo que de verdad va.',
                        'codigo'  => 'anexo_desactualizado',
                    ], 422);
                }
            }
            // La declaración de diseños especiales va con ese anexo: si la
            // orden trae productos que la piden, el cliente tuvo que aprobar
            // ESAS fichas. Si después se cambió una medida o la tela, o se
            // agregó un especial, lo que firmó ya no es lo que se va a hacer.
            // (Con la foto del papel no se mira: el papel es la constancia.)
            // Firmado sin declaración y con precio por consultar: se pide al
            // confirmar la cotización, no aquí.
            $especialesPedido = \App\Support\DeclaracionEspeciales::lineasQueAplican($data['items']);
            if (! $guardarBorrador && $especialesPedido && empty($data['declaracion_foto_url'])
                && ! (! $anexo->especiales_hash && $tieneItemsCotizacionPendiente)
                && ! hash_equals((string) $anexo->especiales_hash, \App\Support\DeclaracionEspeciales::huella($especialesPedido))) {
                return response()->json([
                    'message' => $anexo->especiales_hash
                        ? 'Las especificaciones de los productos especiales cambiaron después de que el cliente las aprobó. Que firme otra vez lo que de verdad se va a fabricar.'
                        : 'El cliente firmó sin la declaración de los productos especiales. Que firme otra vez para aprobarlos.',
                    'codigo'  => 'anexo_desactualizado',
                ], 422);
            }
            // Firmó el anexo de restauraciones y después se agregó un producto:
            // ya es una venta y la garantía de lo que se vende está en el de
            // ventas, que no firmó (usuario, 2026-11-17).
            if (! $guardarBorrador && $anexo->esDeRestauracion()
                && ! collect($data['items'])->every(fn ($i) => ! empty($i['es_restauracion']))) {
                return response()->json([
                    'message' => 'El cliente firmó el anexo de restauraciones, pero la orden ahora también lleva productos. Que firme otra vez: le sale el anexo de garantías de ventas.',
                    'codigo'  => 'anexo_desactualizado',
                ], 422);
            }
            // Una sola firma: la del anexo sirve de firma de la orden.
            if (empty($data['firma_url']) && $anexo->firma_url) {
                $data['firma_url'] = $anexo->firma_url;
            }
        }

        if (! $guardarBorrador) {
            // Firma requerida solo cuando no hay cotización pendiente
            if (empty($data['firma_url']) && ! $tieneItemsCotizacionPendiente) {
                return response()->json([
                    'message' => 'Se requiere la firma del cliente para confirmar la orden.',
                    'errors'  => ['firma_url' => ['La firma es obligatoria.']],
                ], 422);
            }

            // Anexo de garantías (dueño, 2026-10-16): en una venta presencial
            // es obligatorio, firmado aquí en el sistema o la foto del papel.
            // En una restauración es opcional: la garantía es de lo que se
            // vende (misma regla que Orden::esSoloRestauracion). Con precio
            // por consultar se pide al confirmar la cotización.
            $soloRestauracion = collect($data['items'])->every(fn ($i) => ! empty($i['es_restauracion']));
            if (($data['canal'] ?? null) === 'fisica' && ! $soloRestauracion && ! $tieneItemsCotizacionPendiente
                && ! $anexo && empty($data['anexo_foto_url'])) {
                return response()->json([
                    'message' => 'Falta el anexo de garantías: que el cliente lo firme en el sistema o sube la foto del anexo firmado en papel.',
                    'errors'  => ['anexo_foto_url' => ['El anexo de garantías es obligatorio en la venta.']],
                ], 422);
            }

            // Declaración de diseños especiales (dueño, 2026-10-21): donde se
            // pide el anexo, lo que se fabrica fuera del catálogo la pide
            // también — firmada en el sistema con el anexo (revisado arriba) o
            // la foto del papel. Con precio por consultar se pide al confirmar.
            if (($data['canal'] ?? null) === 'fisica' && ! $soloRestauracion && ! $tieneItemsCotizacionPendiente
                && ! $anexo && empty($data['declaracion_foto_url'])
                && \App\Support\DeclaracionEspeciales::lineasQueAplican($data['items'])) {
                return response()->json([
                    'message' => 'Falta la declaración de diseños especiales: que el cliente la firme en el sistema con el anexo o sube la foto de la declaración firmada en papel.',
                    'errors'  => ['declaracion_foto_url' => ['La declaración de diseños especiales es obligatoria en lo que se fabrica a la medida.']],
                ], 422);
            }

            // No se fuerza un mínimo — el vendedor puede poner cualquier monto ≥ 0
        }

        // Protección contra doble envío: misma orden del mismo vendedor en los últimos 15 segundos
        $duplicado = Orden::where('vendedor_id', $request->user()->id)
            ->where('cliente_id', $data['cliente_id'])
            ->where('tienda_id', $tiendaId)
            ->where('valor_total', $valorTotal)
            ->where('created_at', '>=', now()->subSeconds(15))
            // El borrador que se está siguiendo no es un duplicado de sí mismo.
            ->when($borradorId, fn ($q) => $q->where('id', '!=', $borradorId))
            ->first();

        if ($duplicado) {
            return response()->json([
                'message' => 'Esta orden ya fue registrada hace unos segundos.',
                'orden_id' => $duplicado->id,
            ], 409);
        }

        // La fecha de entrega de toda la orden: la que el vendedor acordó con el
        // cliente. Si no la puso, los ítems quedan sin fecha y a quien supervisa
        // le llega el aviso de que hay que ponerla. Se resuelve acá afuera
        // porque también decide, después de la transacción, qué aviso se manda.
        $fechaEntregaInicial = $data['fecha_sugerida_vendedor'] ?? null;

        // Las fotos del comprobante: una o varias. La primera va también en
        // la columna de siempre para el PDF y los reportes.
        $fotosFactura = array_values(array_filter($data['factura_fotos'] ?? []));
        if (! $fotosFactura && ! empty($data['factura_foto_url'])) {
            $fotosFactura = [$data['factura_foto_url']];
        }

        try {
        $orden = DB::transaction(function () use ($data, $tiendaId, $anticupoPct, $valorTotal, $descuentoTotal, $request, $tieneItemsCotizacionPendiente, $guardarBorrador, $quiereEntregaInmediata, $recogeEnTienda, $esFv2, $fv2SinIva, $descuentoCondicionado, $pctCondicionado, $tiendaAbonadaId, $fechaEntregaInicial, $fotosFactura, $borradorId, $desdeCotizacion, $costoEnvio, $esSeparado) {

            $borrador = null;
            if ($borradorId) {
                $borrador = Orden::lockForUpdate()->find($borradorId);
                $estadoEsperado = $desdeCotizacion ? 'cotizacion' : 'borrador';
                if (! $borrador || $borrador->estado !== $estadoEsperado || ($desdeCotizacion && $borrador->cotizacion_estado === 'convertida')) {
                    abort(422, 'Este borrador ya se confirmó o se canceló.');
                }
            }

            // --- 1. Verificar stock para items no personalizados (con bloqueo) ---
            // La medida se suma por orden: dos líneas de la misma 1.40 piden dos.
            $pedidoPorMedida = [];
            foreach ($data['items'] as $item) {
                if (! ($item['es_personalizado'] ?? false) && ! empty($item['producto_id']) && empty($item['producto_unico'])) {
                    $varianteId    = $item['variante_id']      ?? null;
                    $origenTiendaId = $item['tienda_origen_id'] ?? $tiendaId;
                    $comboConfigIdCheck = $item['combo_config_id'] ?? null;

                    // La medida se revisa aparte de la tela: se puede saber que
                    // es la 1.40 sin saber de qué tela (ver StockMedida).
                    if ($comboConfigIdCheck) {
                        $claveMedida = $comboConfigIdCheck . '-' . $origenTiendaId;
                        $pedidoPorMedida[$claveMedida] = ($pedidoPorMedida[$claveMedida] ?? 0) + (int) $item['cantidad'];
                        $libreMedida = StockMedida::libre((int) $comboConfigIdCheck, (int) $origenTiendaId, $borradorId, true);
                        if ($libreMedida !== null && $libreMedida < $pedidoPorMedida[$claveMedida]) {
                            abort(422, $this->mensajeSinStock($item, null, $origenTiendaId, $libreMedida));
                        }
                    }

                    if ($varianteId) {
                        // Tela y medida juntas solo si esa combinación se
                        // registró. Si no, la tela se revisa sola: antes se
                        // buscaba la combinación, no existía y daba "0 libres"
                        // aunque hubiera de esa tela y de esa medida.
                        $inv = $comboConfigIdCheck
                            ? InventarioVarianteCombinacion::where('variante_id', $varianteId)
                                ->where('config_id', $comboConfigIdCheck)
                                ->where('tienda_id', $origenTiendaId)
                                ->lockForUpdate()->first()
                            : null;
                        if (! $inv) {
                            $inv = InventarioVariante::where('variante_id', $varianteId)
                                ->where('tienda_id', $origenTiendaId)
                                ->lockForUpdate()->first();
                            // Con medida elegida, lo de esa tela que ya está
                            // anotado en OTRA medida (gris 1.60) no sirve.
                            if ($inv && $comboConfigIdCheck) {
                                $enOtras = (int) InventarioVarianteCombinacion::where('variante_id', $varianteId)
                                    ->where('tienda_id', $origenTiendaId)
                                    ->sum(DB::raw('CASE WHEN cantidad_disponible > cantidad_reservada THEN cantidad_disponible - cantidad_reservada ELSE 0 END'));
                                $inv = (clone $inv)->setAttribute('cantidad_reservada', (int) $inv->cantidad_reservada + $enOtras);
                            }
                        }
                    } else {
                        $inv = Inventario::where('producto_id', $item['producto_id'])
                            ->where('tienda_id', $origenTiendaId)
                            ->lockForUpdate()->first();
                    }

                    $stockLibre = $inv
                        ? $inv->cantidad_disponible - $inv->cantidad_reservada
                        : 0;

                    if ($stockLibre < $item['cantidad']) {
                        abort(422, $this->mensajeSinStock($item, $inv, $origenTiendaId, $stockLibre));
                    }
                }
            }

            // --- 2. Crear la orden (o rellenar el borrador que se sigue) ---
            $campos = [
                // Única en la base: dos envíos iguales que lleguen a la vez no
                // pueden crear dos órdenes; el segundo choca aquí.
                ...Orden::conClaveEnvio($data['clave_envio'] ?? null),
                'cliente_id'        => $data['cliente_id'],
                'vendedor_id'       => $request->user()->id,
                'tienda_id'         => $tiendaId,
                'canal'             => $data['canal'],
                'tipo'              => $data['tipo'] ?? 'venta',
                // Nace como venta normal aunque se lleve algo: la entrega del
                // mostrador se registra abajo, por la misma puerta que las demás,
                // y es ella la que deja la orden en 'entregado' si se lo llevó todo.
                'estado'            => $guardarBorrador
                    ? 'borrador'
                    : ($tieneItemsCotizacionPendiente ? 'pendiente_cotizacion' : 'pendiente_anticipo'),
                'entrega_inmediata' => $quiereEntregaInmediata,
                // Siempre que exista la columna (el borrador que se sigue
                // también la apaga si la quitaron); una base sin ella no se entera.
                ...(\App\Support\Esquema::columna('ordenes', 'recoge_en_tienda') ? ['recoge_en_tienda' => $recogeEnTienda] : []),
                'valor_total'       => $valorTotal,
                'descuento_total'   => $descuentoTotal,
                'descuento_condicionado'     => $descuentoCondicionado,
                'descuento_condicionado_pct' => $descuentoCondicionado > 0 ? $pctCondicionado : null,
                ...(\App\Support\Esquema::columna('ordenes', 'costo_envio') ? ['costo_envio' => $costoEnvio] : []),
                'anticipo_pct'      => $anticupoPct,
                'notas'             => $data['notas'] ?? null,
                // Lo que el vendedor le prometió al cliente pasa a ser la fecha
                // de entrega de una vez (ver abajo, al crear los ítems).
                'fecha_sugerida_vendedor' => $data['fecha_sugerida_vendedor'] ?? null,
                ...(\App\Support\Esquema::columna('ordenes', 'es_separado') ? ['es_separado' => $esSeparado] : []),
                'es_compartida'     => $data['es_compartida'] ?? false,
                'covendedor_id'     => ($data['es_compartida'] ?? false) ? ($data['covendedor_id'] ?? null) : null,
                'factura_foto_url'  => $fotosFactura[0] ?? null,
                'factura_fotos'     => $fotosFactura ?: null,
                'firma_url'           => $data['firma_url'] ?? null,
                'anexo_foto_url'      => $data['anexo_foto_url'] ?? null,
                // Solo si vino: así una base sin la columna no se entera.
                ...(! empty($data['declaracion_foto_url']) ? ['declaracion_foto_url' => $data['declaracion_foto_url']] : []),
                'departamento_envio' => $data['departamento_envio'] ?? null,
                'ciudad_envio'       => $data['ciudad_envio'] ?? null,
                'direccion_envio'    => $data['direccion_envio'] ?? null,
                // Serie especial: el número FV2-N se asigna al confirmar la orden
                'tienda_abonada_id'  => $tiendaAbonadaId,
                'serie'              => $esFv2 ? Orden::SERIE_FV2 : null,
                'motivo_serie'       => $esFv2 ? ($data['motivo_serie'] ?? null) : null,
                // Solo se escribe prendida: apagada es el valor por defecto.
                ...($fv2SinIva ? ['sin_descontar_iva' => true] : []),
            ];
            // El borrador guarda el anticipo que se puso (sin registrarlo) para
            // seguirlo igual; al confirmar, ya es un pago de verdad y se quita.
            // Antes se perdía y al seguirlo volvía a $0 y en efectivo (2026-11-23).
            if (\App\Support\Esquema::columna('ordenes', 'anticipo_borrador')) {
                $campos['anticipo_borrador'] = $guardarBorrador && ! empty($data['anticipo_plan'])
                    ? $data['anticipo_plan'] : null;
            }

            if ($borrador) {
                // La venta sigue siendo de quien la empezó, aunque la termine
                // el covendedor o alguien de la tienda.
                unset($campos['vendedor_id']);
                // Si el borrador se guardó como FV2 sin IVA y ya no lo es,
                // hay que apagarla (encendida ya va en $campos).
                if (! $fv2SinIva && $borrador->sin_descontar_iva) {
                    $campos['sin_descontar_iva'] = false;
                }
                // La venta nace ahora, no el día que se abrió el borrador.
                if (! $guardarBorrador) $campos['confirmada_en'] = now();
                // La cotización queda como convertida (su COT-N se conserva
                // para saber de dónde salió), aunque se guarde como borrador.
                if ($desdeCotizacion) $campos['cotizacion_estado'] = 'convertida';
                $borrador->update($campos);
                $orden = $borrador;
            } else {
                $orden = Orden::create($campos);
            }

            // Los ítems que ya tenía el borrador, para actualizarlos en su sitio.
            $itemsPrevios = $borrador ? $orden->items()->get()->keyBy('id') : collect();
            $itemsQueQuedan = [];

            // Con qué promoción se vendió cada producto (Inventario →
            // Promociones). El precio ya viene rebajado de la pantalla, como
            // el descuento por producto: esto solo lo deja escrito.
            $promosDeLaVenta = $this->promocionesDeLaVenta($data['items'], (int) $tiendaId);
            // Y que cada una le toque a su línea (existencia, pieza, fabricar) y le quede cupo.
            self::validarPromocionesDeLaVenta($promosDeLaVenta, $data['items'], (int) $tiendaId, ! $guardarBorrador, $orden->id);

            // --- 3. Crear items, reservar stock y crear producción ---
            foreach ($data['items'] as $itemData) {
                $esPersonalizado  = (bool) ($itemData['es_personalizado'] ?? false);
                $esProductoCustom = empty($itemData['producto_id']); // no existe en catálogo
                // Ya está hecho: no está en catálogo (así que no toca stock)
                // pero tampoco hay nada que fabricar.
                $esProductoUnico  = (bool) ($itemData['producto_unico'] ?? false);
                // De stock, pero se va a la fábrica a cambiarle la tela.
                $retapizar        = (bool) ($itemData['retapizar'] ?? false);

                $varianteId     = $itemData['variante_id']      ?? null;
                $comboConfigId  = $itemData['combo_config_id']  ?? null;
                $origenTiendaId = $itemData['tienda_origen_id'] ?? $tiendaId;

                $varianteDetalle = OrdenItem::detalleDeVariante(
                    $itemData['variante_detalle'] ?? null, $comboConfigId, $varianteId
                );

                // Snapshot del nombre de variante para legibilidad
                $specsExtra = $itemData['specs_personalizacion'] ?? null;
                if ($retapizar) {
                    // "De qué tela a qué tela", y la tela actual aparte en las
                    // specs. Ver OrdenItem::armarRetapizado.
                    [$varianteDetalle, $specsExtra] = OrdenItem::armarRetapizado($varianteDetalle, $specsExtra ?? []);
                } elseif ($varianteId && ! $esPersonalizado && ! $esProductoCustom) {
                    $v = ProductoVariante::find($varianteId);
                    $specsExtra = array_merge($specsExtra ?? [], [
                        'variante_marca' => $v?->marca_tela,
                        'variante_color' => $v?->nombre_color,
                    ]);
                }

                $atributosItem = [
                    'orden_id'              => $orden->id,
                    'producto_id'           => $itemData['producto_id'] ?? null,
                    'nombre_custom'         => $esProductoCustom ? ($itemData['nombre_custom'] ?? null) : null,
                    'categoria_custom'      => $esProductoCustom ? ($itemData['categoria_custom'] ?? null) : null,
                    'variante_id'           => $varianteId,
                    'combo_config_id'       => $comboConfigId,
                    'variante_detalle'      => $varianteDetalle,
                    ...($itemData['_juego'] ?? []),
                    'tienda_origen_id'      => $origenTiendaId !== $tiendaId ? $origenTiendaId : null,
                    'cantidad'              => $itemData['cantidad'],
                    'precio_unitario'       => $itemData['precio_unitario'],
                    ...OrdenItem::descuentoDe($itemData),
                    'es_personalizado'      => $esPersonalizado || $esProductoCustom,
                    'fabricar_pedido'       => (bool) ($itemData['fabricar_pedido'] ?? false) && ! $esProductoCustom,
                    'es_restauracion'       => (bool) ($itemData['es_restauracion'] ?? false),
                    'producto_unico'        => $esProductoUnico,
                    'retapizar'             => $retapizar,
                    'es_regalo'             => (bool) ($itemData['es_regalo'] ?? false),
                    'llevar_ahora'          => (bool) ($itemData['llevar_ahora'] ?? false),
                    ...(Esquema::columna('orden_items', 'tela_por_definir') ? [
                        'tela_por_definir' => ! empty($itemData['tela_por_definir']) && ! $varianteId
                            && ! $esPersonalizado && ! $esProductoCustom && ! $esProductoUnico,
                    ] : []),
                    'specs_personalizacion' => $specsExtra,
                    'boceto_url'            => isset($itemData['boceto_urls'])
                        ? (array_values(array_filter($itemData['boceto_urls']))[0] ?? null)
                        : ($itemData['boceto_url'] ?? null),
                    'boceto_fotos'          => isset($itemData['boceto_urls']) && count(array_filter($itemData['boceto_urls'])) > 1
                        ? array_values(array_filter($itemData['boceto_urls']))
                        : null,
                    // La fecha sale de lo que se le prometió al cliente en el
                    // punto de venta. Antes nacía vacía y alguien tenía que ir
                    // orden por orden poniéndola; ahora entra sola y quien
                    // supervisa solo corrige la que vea mal.
                    'fecha_entrega_prom'    => $fechaEntregaInicial,
                    ...$this->promocionDelItem($promosDeLaVenta, $itemData, $varianteId, $comboConfigId),
                    // La ficha que el cliente aprueba en la declaración. Solo
                    // si trae algo (un ítem de catálogo nunca la lleva).
                    ...(($ficha = \App\Support\DeclaracionEspeciales::normalizarFicha($itemData['ficha_especial'] ?? null))
                        ? ['ficha_especial' => $ficha] : []),
                ];

                $previo = ! empty($itemData['id']) ? $itemsPrevios->get((int) $itemData['id']) : null;
                if ($previo) {
                    // Si iba en juego y ya no, lo de antes no puede quedarse
                    // pegado (si sigue en juego, $atributosItem ya lo trae).
                    $limpiarJuego = $previo->piezas_juego ? ['piezas_juego' => null, 'es_pieza_suelta' => false] : [];
                    // La ficha que se borró en el borrador también se borra.
                    $limpiarFicha = $previo->ficha_especial && ! isset($atributosItem['ficha_especial']) ? ['ficha_especial' => null] : [];
                    $previo->update($atributosItem + $limpiarJuego + $limpiarFicha);
                    $item = $previo;
                    $itemsQueQuedan[] = $previo->id;
                } else {
                    $item = OrdenItem::create($atributosItem);
                }

                // ¿Va al taller? ¿Aparta stock? Son dos preguntas aparte, no
                // una sola con ramas: el cambio de tela responde sí a las dos
                // —se aparta el sofá de la tienda Y entra al taller—.
                //
                // El mueble único responde no a las dos: no tiene stock que
                // reservar, y mandarlo al taller sería inventarle un trabajo a
                // alguien sobre un mueble que ya está terminado.
                $vaAlTaller = $retapizar || (($esPersonalizado || $esProductoCustom) && ! $esProductoUnico);
                $tocaStock  = ! $esPersonalizado && ! $esProductoCustom && ! $esProductoUnico;

                // Solo crear producción si la orden es confirmada, no si es borrador
                if ($vaAlTaller && ! $guardarBorrador) {
                    Produccion::create([
                        'orden_item_id'    => $item->id,
                        'fecha_inicio'     => \App\Services\RangoFechas::hoyTexto(),
                        // El taller trabaja contra la misma fecha que se le
                        // prometió al cliente, no contra una en blanco.
                        'fecha_compromiso' => $fechaEntregaInicial,
                        'estado'           => 'pendiente',
                    ]);
                }

                if (! $tocaStock) {
                    // Nada que apartar: no hay registro de inventario detrás.
                } elseif ($guardarBorrador) {
                    // Un borrador NO reserva stock — es un boceto de venta, no
                    // una venta. La reserva se hace al confirmarlo
                    // (completarBorrador), igual que una cotización solo toca
                    // inventario cuando se convierte. Reservar aquí dejaba
                    // stock bloqueado por borradores que a veces ni se
                    // completan, y si se borraban o se abandonaban la reserva
                    // quedaba huérfana.
                } else {
                    // Reservar stock en la tienda de origen (puede ser otra tienda).
                    // Lo que se lleva ahora también se reserva primero: la entrega
                    // del mostrador —abajo, fuera de la transacción— es la que lo
                    // saca del inventario, por la misma puerta que el conductor.
                    $varianteMarca = $specsExtra['variante_marca'] ?? '';
                    $varianteColor = $specsExtra['variante_color'] ?? '';
                    $motivo = "Orden #{$orden->id}" . ($varianteId && $varianteMarca !== '' ? " ({$varianteMarca} - {$varianteColor})" : '');
                    // Que en el historial del inventario se vea que ese sofá
                    // no se vendió tal cual: se fue a la fábrica.
                    if ($retapizar) {
                        $trabajo = mb_strtolower(OrdenItem::TRABAJOS_FABRICA[OrdenItem::trabajoFabrica($specsExtra)]);
                        $motivo .= " — {$trabajo} en fábrica ({$varianteDetalle})";
                    }

                    if ($varianteId) {
                        InventarioVariante::where('variante_id', $varianteId)
                            ->where('tienda_id', $origenTiendaId)
                            ->increment('cantidad_reservada', $itemData['cantidad']);
                        // Si hay combo, reservar también en inventario_variante_combinaciones
                        if ($comboConfigId) {
                            InventarioVarianteCombinacion::where('variante_id', $varianteId)
                                ->where('config_id', $comboConfigId)
                                ->where('tienda_id', $origenTiendaId)
                                ->increment('cantidad_reservada', $itemData['cantidad']);
                        }
                        // Las variantes son parte del stock base → reservar en ambos
                        Inventario::where('producto_id', $itemData['producto_id'])
                            ->where('tienda_id', $origenTiendaId)
                            ->increment('cantidad_reservada', $itemData['cantidad']);
                    } else {
                        Inventario::where('producto_id', $itemData['producto_id'])
                            ->where('tienda_id', $origenTiendaId)
                            ->increment('cantidad_reservada', $itemData['cantidad']);
                    }

                    InventarioMovimiento::create([
                        'producto_id' => $itemData['producto_id'],
                        'tienda_id'   => $origenTiendaId,
                        'tipo'        => 'reserva',
                        'cantidad'    => $itemData['cantidad'],
                        'motivo'      => $motivo,
                        'usuario_id'  => $request->user()->id,
                    ]);
                }
            }

            // Lo que se sacó del carrito al seguir el borrador se va. Un
            // borrador no tiene producción, reservas ni entregas, así que no
            // hay nada que devolver; si tenía una consulta de costo, ese ítem
            // sale de ella.
            if ($borrador) {
                $sobran = $itemsPrevios->keys()->diff($itemsQueQuedan);
                if ($sobran->isNotEmpty()) {
                    OrdenItem::whereIn('id', $sobran->all())->delete();
                }
                $orden->unsetRelation('items');
            }

            // Apartar la tela de lo que va al taller. Igual que el stock, un
            // borrador no aparta nada: se hace al confirmarlo. Si a una tela
            // no le alcanzan los metros esto tumba la orden con el motivo.
            if (! $guardarBorrador) {
                ConsumoTelas::sincronizarOrden($orden);
            }

            // --- 4. Registrar anticipo solo en órdenes confirmadas (no borradores) ---
            if (! $guardarBorrador && $data['anticipo_monto'] > 0) {
                $uid = $request->user()->id;
                if (!empty($data['anticipo_pagos'])) {
                    foreach ($data['anticipo_pagos'] as $p) {
                        if (($p['monto'] ?? 0) > 0) {
                            $orden->pagos()->create(['vendedor_id' => $uid, 'tipo' => 'anticipo', 'monto' => $p['monto'], 'metodo' => $p['metodo'], 'referencia' => $p['referencia'] ?? null]);
                        }
                    }
                } else {
                    $orden->pagos()->create(['vendedor_id' => $uid, 'tipo' => 'anticipo', 'monto' => $data['anticipo_monto'], 'metodo' => $data['anticipo_metodo'], 'referencia' => $data['anticipo_referencia'] ?? null]);
                }
            }

            return $orden;
        });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Dos envíos iguales llegaron a la vez: el otro ganó. Se devuelve
            // su orden, que es esta misma. Otra llave repetida sí es un error.
            if ($yaEnviada = $this->ordenYaEnviada($data['clave_envio'] ?? null)) {
                return $yaEnviada;
            }
            throw $e;
        }

        // El anexo firmado queda de esta orden: en su PDF sale el n° de pedido.
        if ($anexo && (int) $anexo->orden_id !== (int) $orden->id) {
            $anexo->update(['orden_id' => $orden->id]);
        }

        $relacionesRespuesta = [
            'cliente:id,nombre,cedula,telefono',
            'vendedor:id,nombre,independiente',
            'tienda:id,nombre',
            'items.producto:id,nombre,categoria,foto_url',
            'items.variante', 'items.comboConfig.tipo', 'items.comboConfig.opcion',
            'items.tiendaOrigen:id,nombre',
            'items.produccion',
            'pagos',
        ];
        $ordenCargada = $orden->load($relacionesRespuesta);

        $estadoFinal = $guardarBorrador ? 'borrador' : ($tieneItemsCotizacionPendiente ? 'pendiente_cotizacion' : 'pendiente_anticipo');

        try {
            event(new OrdenActualizada(
                $orden->id,
                (int) $tiendaId,
                $estadoFinal,
                $ordenCargada->cliente->nombre,
            ));
        } catch (\Throwable) {
            // Broadcasting failure never blocks the response
        }

        // El consecutivo se gasta cuando la venta es de verdad.
        //
        // Un borrador no lo toma, y una orden que está esperando el precio del
        // taller tampoco: si el cliente no acepta, ese número quedaría quemado
        // para siempre. Se le asigna al confirmar que aceptó
        // (confirmarCotizacion), y ahí mismo nace la comisión.
        $esperandoPrecio = $estadoFinal === 'pendiente_cotizacion';

        if (! $guardarBorrador && ! $esperandoPrecio) {
            // El borrador pudo abrirse otro día (u otro mes): la venta es de hoy.
            if ($borradorId) {
                $orden->nacerComoVentaHoy();
                $ordenCargada->created_at = $orden->created_at;
            }
            self::asignarNumeroOrden($orden);
            $ordenCargada->numero_orden = $orden->numero_orden;
            ComisionController::crearParaOrden($orden);
        }

        // El cliente se lleva ahora lo que marcó: se registra como una entrega
        // de mostrador —la misma puerta que el conductor— con lo que sale hoy.
        // Si se lo llevó todo, la orden queda entregada; si no, lo demás sigue
        // su camino (reserva o taller) y la orden muestra "entrega parcial".
        if (! $guardarBorrador && ! $esperandoPrecio && $hayParaLlevar) {
            $this->entregarLoQueSeLleva($orden, $request->user());
            $ordenCargada = $orden->fresh($relacionesRespuesta);
            $ordenCargada->total_pagado    = $ordenCargada->totalPagado();
            $ordenCargada->saldo_pendiente = $ordenCargada->saldoPendiente();
            $ordenCargada->entrega         = $ordenCargada->resumenEntrega();
        }

        if (! $guardarBorrador) {
            $supervisores = Usuario::where('rol', 'supervisor')
                ->where('activo', true)
                ->where('id', '!=', $request->user()->id)
                ->get();

            foreach ($supervisores as $sup) {
                NotificacionService::crear(
                    'venta_nueva',
                    'Nueva venta registrada',
                    "Orden {$orden->referencia} — {$ordenCargada->cliente->nombre} · $" . number_format($valorTotal, 0, ',', '.') . " COP",
                    ['orden_id' => $orden->id, 'tienda_id' => (int) $tiendaId, 'valor_total' => $valorTotal],
                    $sup->id,
                );

                // Ya no se pide asignar la fecha: entró sola con lo que el
                // vendedor le prometió al cliente. El aviso pasa a ser para
                // revisarla —quien supervisa solo corrige la que vea mal— y
                // solo vuelve a ser un encargo cuando la orden quedó sin fecha.
                if ($sup->notif_asignar_fecha && ! $tieneItemsCotizacionPendiente) {
                    $sinFecha = $fechaEntregaInicial === null;
                    // Un separado no tiene fecha a propósito: el aviso dice que
                    // espera al cliente y no es urgente.
                    $separado = $sinFecha && $esSeparado;

                    if ($separado) NotificacionService::crear(
                        'asignar_fecha',
                        'Orden separada: sin fecha todavía',
                        "Orden {$orden->referencia} de {$ordenCargada->cliente->nombre} es un separado: el cliente avisa cuándo la quiere. Ponle la fecha cuando avise.",
                        ['orden_id' => $orden->id],
                        $sup->id,
                    );
                    else NotificacionService::crear(
                        'asignar_fecha',
                        $sinFecha ? 'Falta la fecha de entrega' : 'Revisar fecha de entrega',
                        $sinFecha
                            ? "Orden {$orden->referencia} de {$ordenCargada->cliente->nombre} quedó sin fecha: hay que ponérsela."
                            : "Orden {$orden->referencia} de {$ordenCargada->cliente->nombre} quedó para el "
                              . \Carbon\Carbon::parse($fechaEntregaInicial)->locale('es')->isoFormat('D [de] MMMM')
                              . ", que es lo que le prometieron al cliente.",
                        ['orden_id' => $orden->id],
                        $sup->id,
                        // Sin fecha sí es urgente: nadie sabe para cuándo va.
                        urgente: $sinFecha,
                    );
                }
            }

            // Notificar a facturadores sobre el anticipo inicial (solo si se registró uno)
            $facturadores = $data['anticipo_monto'] > 0
                ? Usuario::where('facturacion', true)->where('activo', true)->where('id', '!=', $request->user()->id)->get()
                : collect();

            if ($facturadores->isNotEmpty()) {
                $montoFormateado = '$ ' . number_format($data['anticipo_monto'], 0, ',', '.');
                foreach ($facturadores as $facturador) {
                    NotificacionService::crear(
                        tipo:      'abono_registrado',
                        titulo:    "Pago registrado – Orden {$orden->referencia}",
                        mensaje:   "{$request->user()->nombre} registró un anticipo de {$montoFormateado} en la orden de {$ordenCargada->cliente->nombre}.",
                        datos:     ['orden_id' => $orden->id],
                        usuarioId: $facturador->id,
                    );
                }
            }
        }

        // Notificar cambio de inventario, detectar ventas cruzadas y alertar si sin stock
        $origenesExternos = [];
        $fabricaId = Tienda::where('es_fabrica', true)->value('id');
        $itemsFabrica = [];

        foreach ($data['items'] as $itemData) {
            if (! ($itemData['es_personalizado'] ?? false) && ! empty($itemData['producto_id'])) {
                $origenTiendaId = $itemData['tienda_origen_id'] ?? $tiendaId;
                // Apartar producto no es venderlo: el aviso de "se acabó" sale
                // cuando el producto sale del inventario, al entregarlo.
                //
                // La orden ya está guardada: que Reverb no conteste no puede
                // convertir la venta en un error para quien la acaba de hacer.
                try {
                    event(new InventarioActualizado((int) $origenTiendaId, (int) $itemData['producto_id'], 'reserva'));
                } catch (\Throwable) {}

                if ($fabricaId && (int) $origenTiendaId === (int) $fabricaId) {
                    $itemsFabrica[] = $itemData;
                } elseif ($origenTiendaId && (int) $origenTiendaId !== (int) $tiendaId) {
                    $origenesExternos[] = (int) $origenTiendaId;
                }
            }
        }

        // Notificaciones de stock cruzado solo para órdenes confirmadas
        if (! $guardarBorrador) {
            if (!empty($itemsFabrica)) {
                $productoIds = array_column($itemsFabrica, 'producto_id');
                $productos = Producto::whereIn('id', $productoIds)->pluck('nombre', 'id');
                $resumen = collect($itemsFabrica)
                    ->map(fn($i) => ($productos[$i['producto_id']] ?? "Producto #{$i['producto_id']}") . " ({$i['cantidad']} ud.)")
                    ->implode(', ');

                $supervisores = Usuario::where('rol', 'supervisor')
                    ->where('activo', true)
                    ->where('id', '!=', $request->user()->id)
                    ->get();
                foreach ($supervisores as $sup) {
                    NotificacionService::crear(
                        'reserva_fabrica',
                        'Producto tomado de reserva',
                        "Orden {$orden->referencia}: {$resumen}",
                        ['orden_id' => $orden->id],
                        $sup->id,
                    );
                }
            }

            foreach (array_unique($origenesExternos) as $origenId) {
                $itemsOrigen = $ordenCargada->items
                    ->where('tienda_origen_id', $origenId)
                    ->where('es_personalizado', false);

                $productosStr = $itemsOrigen
                    ->map(fn($i) => "{$i->producto->nombre} ({$i->cantidad})")
                    ->implode(', ');

                $productosIds = $itemsOrigen->pluck('producto_id')->values();

                $vendedoresOrigen = Usuario::where('tienda_default_id', $origenId)
                    ->where('rol', 'vendedor')
                    ->where('activo', true)
                    ->pluck('id');

                foreach ($vendedoresOrigen as $vendedorId) {
                    NotificacionService::crear(
                        'venta_otra_tienda',
                        'Venta desde otra tienda',
                        "Orden {$orden->referencia} - {$productosStr}",
                        [
                            'orden_id'  => $orden->id,
                            'tienda_id' => $origenId,
                            'productos' => $productosIds,
                        ],
                        $vendedorId,
                    );
                }
            }
        }

        // Enviar cotización por email solo en órdenes confirmadas (no borradores — el frontend llama reenviarCotizacion por separado)
        if (! $guardarBorrador && $ordenCargada->cliente->email) {
            try {
                Mail::to($ordenCargada->cliente->email)
                    ->send(new CotizacionMail($orden->id));
            } catch (\Throwable) {
                // El email nunca bloquea la respuesta
            }
        }

        return response()->json($ordenCargada, 201);
    }

    /**
     * Lo que se le dice al vendedor cuando un producto ya no tiene stock libre.
     *
     * Antes decía "Stock insuficiente para variante ID 36. Stock libre: 0,
     * solicitado: 1." y el vendedor no tenía cómo saber cuál de los productos
     * del carrito era, ni en qué tienda. El stock que ve en la lista es el del
     * producto entero (todas sus medidas o telas): una medida puede estar en 0
     * aunque el producto diga "3 en stock". Por eso se nombra la medida/tela y
     * se dice si lo que hay ya está apartado para otra orden.
     */
    private function mensajeSinStock(array $item, $inv, $tiendaId, int|float $libre): string
    {
        $nombre  = Producto::find($item['producto_id'])?->nombre ?? 'un producto';
        $detalle = OrdenItem::detalleDeVariante(
            $item['variante_detalle'] ?? null, $item['combo_config_id'] ?? null, $item['variante_id'] ?? null
        );
        $que    = $detalle ? "\"{$nombre} ({$detalle})\"" : "\"{$nombre}\"";
        $tienda = Tienda::find($tiendaId)?->nombre ?? 'esa tienda';
        $libre  = max(0, (int) $libre);
        $lleva  = (int) $item['cantidad'];

        $hay      = (int) ($inv?->cantidad_disponible ?? 0);
        $apartado = (int) ($inv?->cantidad_reservada ?? 0);
        $porQue   = $libre === 0 && $hay > 0 && $apartado > 0
            ? " Hay {$hay}, pero ya está apartado para otra orden."
            : '';

        $cuanto = $libre === 0 ? 'no queda ninguno libre' : "solo quedan {$libre} libres y la orden lleva {$lleva}";

        return "No hay stock de {$que} en {$tienda}: {$cuanto}.{$porQue} "
             . 'Escoge otra medida o tela, otra tienda, o mándalo a fabricar.';
    }

    /**
     * PATCH /api/ordenes/{id}/recoge-en-tienda   { recoge: bool }
     *
     * El cliente queda de ir a la tienda por lo que compró (en dos días, la
     * otra semana): la orden sale de la cola del camión y, cuando llegue, la
     * entrega quien está en la tienda con "Entregar ahora" (usuario,
     * 2026-11-28). Apagarla la devuelve a la cola, si tiene algo listo.
     *
     * Lo marca quien puede editar la orden (los de su tienda, el supervisor).
     * No mueve plata ni inventario: lo apartado sigue apartado en la tienda.
     */
    public function recogeEnTienda(Request $request, int $id)
    {
        $data    = $request->validate(['recoge' => 'required|boolean']);
        $usuario = $request->user();

        $orden = DB::transaction(function () use ($id, $data, $usuario) {
            $orden = Orden::with('items.producto:id,nombre', 'items.produccion')->lockForUpdate()->findOrFail($id);
            if (! $orden->laPuedeEditar($usuario)) {
                abort(403, 'No tienes permiso para cambiar esta orden.');
            }

            $recoge = (bool) $data['recoge'];
            if ((bool) $orden->recoge_en_tienda === $recoge) return $orden;

            if ($recoge && ($motivo = $orden->porQueNoRecogeEnTienda())) {
                abort(422, $motivo);
            }

            $orden->update(['recoge_en_tienda' => $recoge]);

            if (\App\Support\Esquema::tabla('orden_mensajes')) {
                OrdenMensaje::delSistema([
                    'orden_id'   => $orden->id,
                    'usuario_id' => $usuario->id,
                    'mensaje'    => $recoge
                        ? 'El cliente la recoge en la tienda: no va en el camión.'
                        : 'Ya no la recoge en la tienda: vuelve a la cola del camión.',
                ]);
            }

            return $orden;
        });

        return response()->json(['recoge_en_tienda' => (bool) $orden->recoge_en_tienda]);
    }

    /**
     * POST /api/ordenes/{id}/items/{itemId}/definir-tela   { variante_id }
     *
     * La cama se vendió sabiendo la medida pero no la tela ("la 1.40, la tela
     * la escoge en la casa"). Aquí se escoge. Mientras no se defina no se
     * despacha (EntregaService::entregablesDe): se mandaría la que no es.
     *
     * Aparta la tela como la habría apartado la venta si se hubiera escogido
     * desde el principio: la medida y el total ya se habían apartado al vender.
     */
    public function definirTela(Request $request, int $id, int $itemId)
    {
        $data = $request->validate([
            'variante_id' => 'required|integer|exists:producto_variantes,id',
        ]);
        $usuario = $request->user();

        $item = DB::transaction(function () use ($id, $itemId, $data, $usuario) {
            $orden = Orden::lockForUpdate()->findOrFail($id);
            if (! $orden->laPuedeEditar($usuario)) {
                abort(403, 'No tienes permiso para cambiar esta orden.');
            }

            $item = OrdenItem::where('orden_id', $orden->id)->lockForUpdate()->findOrFail($itemId);
            if (! $item->tela_por_definir) {
                abort(422, 'Este producto ya tiene la tela definida.');
            }

            $variante = ProductoVariante::find($data['variante_id']);
            if (! $variante || (int) $variante->producto_id !== (int) $item->producto_id || ! $variante->activo) {
                abort(422, 'Esa tela no es de este producto.');
            }

            $origenId = (int) ($item->tienda_origen_id ?? $orden->tienda_id);
            $cantidad = $item->pendienteEntregar();
            $aparta   = $cantidad > 0 && ! in_array($orden->estado, Orden::ESTADOS_SIN_RESERVA, true);

            $combo = $item->combo_config_id
                ? InventarioVarianteCombinacion::where('variante_id', $variante->id)
                    ->where('config_id', $item->combo_config_id)
                    ->where('tienda_id', $origenId)
                    ->lockForUpdate()->first()
                : null;

            if ($aparta) {
                // La misma cuenta que al vender (store): la combinación si se
                // registró; si no, la tela menos lo de ella anotado en otras medidas.
                if ($combo) {
                    $libre = (int) $combo->cantidad_disponible - (int) $combo->cantidad_reservada;
                } else {
                    $inv = InventarioVariante::where('variante_id', $variante->id)
                        ->where('tienda_id', $origenId)->lockForUpdate()->first();
                    $enOtras = $item->combo_config_id
                        ? (int) InventarioVarianteCombinacion::where('variante_id', $variante->id)
                            ->where('tienda_id', $origenId)
                            ->sum(DB::raw('CASE WHEN cantidad_disponible > cantidad_reservada THEN cantidad_disponible - cantidad_reservada ELSE 0 END'))
                        : 0;
                    $libre = $inv ? (int) $inv->cantidad_disponible - (int) $inv->cantidad_reservada - $enOtras : 0;
                }

                if ($libre < $cantidad) {
                    $tela   = trim(implode(' · ', array_filter([$variante->marca_tela, $variante->nombre_color])));
                    $tienda = Tienda::find($origenId)?->nombre ?? 'esa tienda';
                    abort(422, $libre > 0
                        ? "De la tela \"{$tela}\" solo quedan {$libre} libres en {$tienda} y este producto lleva {$cantidad}. Escoge otra tela."
                        : "La tela \"{$tela}\" no tiene stock libre en {$tienda} para este producto. Escoge otra tela.");
                }

                InventarioVariante::where('variante_id', $variante->id)->where('tienda_id', $origenId)
                    ->increment('cantidad_reservada', $cantidad);
                $combo?->increment('cantidad_reservada', $cantidad);

                InventarioMovimiento::create([
                    'producto_id' => $item->producto_id,
                    'tienda_id'   => $origenId,
                    'variante_id' => $variante->id,
                    'tipo'        => 'reserva',
                    'cantidad'    => $cantidad,
                    'motivo'      => "Orden #{$orden->id} — tela definida ({$variante->marca_tela} - {$variante->nombre_color}) por {$usuario->nombre}",
                    'usuario_id'  => $usuario->id,
                ]);
            }

            // La medida que ya decía y, ahora, la tela.
            $medida = $item->combo_config_id ? OrdenItem::detalleDeVariante(null, $item->combo_config_id) : null;
            $tela   = trim(implode(' · ', array_filter([$variante->marca, $variante->marca_tela, $variante->nombre_color])));

            $item->update([
                'variante_id'           => $variante->id,
                'variante_detalle'      => mb_substr(implode(' · ', array_filter([$medida, $tela])), 0, 200) ?: null,
                'tela_por_definir'      => false,
                'specs_personalizacion' => array_merge($item->specs_personalizacion ?? [], [
                    'variante_marca' => $variante->marca_tela,
                    'variante_color' => $variante->nombre_color,
                ]),
            ]);

            return $item;
        });

        try {
            event(new InventarioActualizado(
                (int) ($item->tienda_origen_id ?? $item->orden->tienda_id), (int) $item->producto_id, 'reserva'
            ));
        } catch (\Throwable) {}

        return response()->json($item->fresh(['variante', 'comboConfig.opcion']));
    }

    /**
     * POST /api/ordenes/{id}/reenviar-cotizacion
     * Re-envía la cotización por email al cliente.
     *
     * { email?, documentos?: orden | anexo | ambos } — pedido del usuario
     * (2026-12-04): desde el detalle se escoge si va solo la orden, solo el
     * anexo firmado (el que firman desde Nueva orden, en la tienda o a
     * distancia) o los dos en un solo correo. Sin `documentos`, solo la orden,
     * como siempre (Nueva orden lo llama así al crearla).
     */
    public function reenviarCotizacion(Request $request, int $id)
    {
        ini_set('memory_limit', '512M');
        set_time_limit(120);

        $usuario = $request->user();

        $data = $request->validate([
            'email'      => 'nullable|email|max:150',
            'documentos' => 'nullable|in:orden,anexo,ambos',
        ]);
        $documentos = $data['documentos'] ?? 'orden';

        $orden = Orden::with('cliente:id,nombre,email')->findOrFail($id);

        if (! $orden->laPuedeEditar($usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $email = $data['email'] ?? $orden->cliente?->email;

        if (! $email) {
            return response()->json(['message' => 'El cliente no tiene email registrado.'], 422);
        }

        // El anexo firmado en el sistema (el último). La foto del papel no
        // cuenta: no es un documento que el sistema arme.
        $anexoId = null;
        if ($documentos !== 'orden') {
            $anexoId = \App\Models\AnexoGarantia::hayTabla() ? $orden->anexoGarantia?->id : null;
            if (! $anexoId) {
                return response()->json(['message' => 'Esta orden no tiene un anexo firmado en el sistema.'], 422);
            }
        }

        try {
            Mail::to($email)->send(new CotizacionMail($orden->id, $documentos !== 'anexo', $anexoId));
        } catch (\Throwable $e) {
            try { \Log::error('reenviarCotizacion: fallo', ['orden_id' => $orden->id, 'error' => $e->getMessage()]); } catch (\Throwable) {}
            return response()->json(['message' => 'No se pudo enviar el correo: ' . $e->getMessage()], 502);
        }

        $que = match ($documentos) {
            'anexo' => 'Anexo firmado enviado',
            'ambos' => 'Orden y anexo firmado enviados',
            default => 'Cotización enviada',
        };

        return response()->json(['message' => "{$que} a {$email}."]);
    }

    /**
     * GET /api/ordenes/{id}
     */
    public function show(Request $request, int $id)
    {
        $usuario = $request->user();

        $orden = Orden::with([
            'cliente',
            'vendedor:id,nombre,independiente',
            'tienda:id,nombre',
            'covendedor:id,nombre',
            'tiendaAbonada:id,nombre',
            'items.producto:id,nombre,categoria,precio_base,personalizable,foto_url,medidas,material',
            'items.variante', 'items.comboConfig.tipo', 'items.comboConfig.opcion',
            'items.tiendaOrigen:id,nombre',
            'items.produccion.pasos.completadoPor:id,nombre',
            // Quiénes hicieron cada paso, para que al final la orden muestre
            // por las manos de quién pasó el mueble.
            'items.produccion.pasos.participantes.usuario:id,nombre',
            'items.produccion.despachador:id,nombre',
            'pagos.facturacionTomadaPor:id,nombre',
            'ediciones.usuario:id,nombre',
            // "Promoción" junto al producto que se vendió con una.
            ...(Esquema::columna('orden_items', 'promocion_id') ? ['items.promocion:id,nombre,tipo,valor'] : []),
            ...(\App\Models\AnexoGarantia::hayTabla()
                // Sin lista de columnas: el "último firmado" (ofMany) hace un
                // join con la misma tabla y en MySQL `orden_id` sin tabla es
                // ambiguo — tumbaba el detalle de todas las órdenes. El token
                // y la IP ya van ocultos en el modelo.
                ? ['anexoGarantia']
                : []),
        ])->findOrFail($id);

        // La misma regla que la lista: si le sale ahí, tiene que poder abrirla.
        if (! $orden->laPuedeVer($usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $orden->total_pagado    = $orden->totalPagado();
        $orden->saldo_pendiente = $orden->saldoPendiente();
        // Lo que se le puede devolver (en una cancelada, todo lo pagado).
        $orden->saldo_a_favor   = $orden->saldoAFavor();
        $orden->atrasado        = $orden->estaAtrasada();

        // ¿Puede este usuario entregarla él mismo, sin conductor? (permiso
        // `acceso_entregas`, algo listo para entregar, y suya / de su tienda si
        // es vendedor)
        $orden->puede_entregar_directo = $orden->laPuedeEntregarDirecto($usuario);

        // ¿Le puede recibir un abono o editarla? Lo dice el servidor con su
        // regla, no la pantalla. Antes la pantalla repetía la regla a mano y se
        // quedó con la vieja: cuando "las ventas de la tienda son de la tienda"
        // (2026-10-03) solo cambió aquí, al compañero de la tienda le salía la
        // orden pero sin "Registrar pago" ni "Editar" (usuario, 2026-11-27: "a
        // algunas órdenes no dejan registrar abonos"). El estado y el saldo los
        // sigue mirando la pantalla.
        $orden->puede_cobrar = $orden->laPuedeCobrar($usuario);
        $orden->puede_editar = $orden->laPuedeEditar($usuario);

        // El anexo firmado, para mandárselo al cliente por WhatsApp (usuario,
        // 2026-12-04). Un enlace wa.me no lleva archivos: va el enlace con que
        // el cliente descarga lo que firmó (la misma ruta pública de la página
        // de firma: solo sirve ya firmado y no vence). Solo a quien puede
        // mandarle la orden por correo (la misma regla de reenviar-cotizacion):
        // el token abre los datos del cliente.
        $anexoFirmado = $orden->relationLoaded('anexoGarantia') ? $orden->anexoGarantia : null;
        $orden->anexo_enlaces = $anexoFirmado && $orden->puede_editar && $anexoFirmado->token
            ? array_filter([
                'anexo'       => AnexoGarantiaController::enlacePdf($anexoFirmado, 'anexo', $request),
                'declaracion' => $anexoFirmado->tieneDeclaracion()
                    ? AnexoGarantiaController::enlacePdf($anexoFirmado, 'declaracion', $request)
                    : null,
            ])
            : null;

        // "Lo recoge en la tienda": si se puede prender y, si no, por qué. Se
        // pregunta solo a quien la puede cambiar y mientras esté apagada.
        $orden->recoge_en_tienda_no_se_puede = $orden->puede_editar && ! $orden->recoge_en_tienda
            ? $orden->porQueNoRecogeEnTienda()
            : null;

        // Para quien la mira: si ya no la puede modificar (pasaron los días de
        // la garantía) y hasta cuándo podía. La pantalla cambia "Editar" por
        // "Pedir cambio de dinero".
        $orden->edicion_vencida = \App\Services\CambiosDePlata::edicionVencida($usuario, $orden);
        $orden->editable_hasta  = \App\Services\CambiosDePlata::editableHasta($orden)?->toIso8601String();
        $orden->dias_para_editar = \App\Services\CambiosDePlata::diasParaEditar($orden);

        // Cómo va la entrega, por producto y en total. Es lo que deja ver que
        // el reloj ya se lo llevaron y el mueble no.
        $orden->items->each(function ($i) {
            $i->pendiente_entregar = $i->pendienteEntregar();
            $i->entregable         = $i->estaListoParaEntregar();
        });
        $orden->entrega = $orden->resumenEntrega();

        // La declaración de diseños especiales: qué productos la piden y, si
        // falta (o se cambió una ficha después de firmar), por qué. La pantalla
        // lo usa para pedir la ficha, mandarla a firmar o pedir la foto.
        $aplican = \App\Support\DeclaracionEspeciales::itemsQueAplican($orden);
        $orden->declaracion = $aplican->isEmpty() ? null : [
            'items' => $aplican->pluck('id')->values(),
            'falta' => \App\Support\DeclaracionEspeciales::faltaEnOrden($orden),
            // Las que no tienen la ficha completa: sin eso no se manda a firmar.
            'sin_ficha' => $aplican->filter(fn ($i) => \App\Support\DeclaracionEspeciales::faltaEnFicha($i->ficha_especial))->pluck('id')->values(),
        ];

        return response()->json($orden);
    }

    /**
     * PATCH /api/orden-items/{id}/ficha-especial  { ficha: {...} }
     *
     * La ficha del mueble especial de una orden ya creada: lo que el cliente
     * aprueba en la declaración de diseños especiales. Para llenarla antes de
     * mandarla a firmar, o corregirla. Si el cliente ya había firmado la
     * declaración y la ficha cambia, deja de valer: hay que firmar otra vez
     * (la firmada queda guardada como estaba, con su PDF).
     */
    public function fichaEspecial(Request $request, int $id)
    {
        $item  = OrdenItem::with('orden')->findOrFail($id);
        $orden = $item->orden;
        if (! $orden || ! $orden->laPuedeEditar($request->user())) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }
        if (in_array($orden->estado, ['entregado', 'cancelado', 'devuelto'], true)) {
            return response()->json(['message' => 'Esta orden ya no se puede cambiar.'], 422);
        }
        if (! Esquema::columna('orden_items', 'ficha_especial')) {
            return response()->json(['message' => 'Falta correr la migración de la declaración de diseños especiales.'], 409);
        }

        $request->validate(['ficha' => 'nullable|array']);
        $ficha = \App\Support\DeclaracionEspeciales::normalizarFicha($request->input('ficha'));
        $antes = $item->ficha_especial;
        $item->update(['ficha_especial' => $ficha]);

        // Que quede escrito en el chat de la orden: si ya estaba firmada, el
        // cliente tiene que volver a aprobarla.
        if ($antes != $ficha) {
            try {
                $nombre = $item->producto?->nombre ?? $item->nombre_custom ?? 'el producto';
                \App\Models\OrdenMensaje::delSistema([
                    'orden_id'   => $orden->id,
                    'usuario_id' => $request->user()->id,
                    'mensaje'    => "📝 Se " . ($antes ? 'cambió' : 'llenó') . " la ficha de {$nombre} para la declaración de diseños especiales.",
                ]);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $orden->unsetRelation('items');

        return response()->json([
            'ficha_especial' => $item->ficha_especial,
            'falta_en_ficha' => \App\Support\DeclaracionEspeciales::faltaEnFicha($ficha),
            'falta'          => \App\Support\DeclaracionEspeciales::faltaEnOrden($orden),
        ]);
    }

    /**
     * POST /api/ordenes/{id}/confirmar-cotizacion
     * El vendedor confirma que el cliente aceptó el precio:
     * registra firma, anticipo y transiciona a pendiente_anticipo.
     */
    public function confirmarCotizacion(Request $request, int $id)
    {
        $usuario = $request->user();
        $orden   = Orden::with('items')->findOrFail($id);

        if ($orden->estado !== 'pendiente_cotizacion') {
            return response()->json(['message' => 'La orden no está pendiente de cotización.'], 422);
        }

        if (! $orden->laPuedeEditar($usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        // En una restauración el anexo es opcional (Orden::esSoloRestauracion).
        $esPresencial = $orden->canal === 'fisica' && ! $orden->esSoloRestauracion();
        // El cliente ya firmó a distancia (orden + anexo por el enlace): esa
        // firma vale, y el anexo firmado reemplaza la foto del papel.
        $yaFirmo        = (bool) $orden->firma_url;
        $anexoFirmado   = \App\Models\AnexoGarantia::hayTabla()
            && \App\Models\AnexoGarantia::where('orden_id', $orden->id)->where('estado', 'firmado')->deVentas()->exists();

        $data = $request->validate([
            'firma_url'          => ($yaFirmo ? 'nullable' : 'required') . '|string|max:500',
            'factura_foto_url'   => 'nullable|string|max:500',
            'factura_fotos'      => 'nullable|array|max:10',
            'factura_fotos.*'    => 'string|max:500',
            'anexo_foto_url'     => ($esPresencial && ! $anexoFirmado ? 'required' : 'nullable') . '|string|max:500',
            'declaracion_foto_url' => 'nullable|string|max:500',
            'anticipo_monto'              => 'required|numeric|min:0',
            'anticipo_metodo'             => 'required|in:efectivo,transferencia,tarjeta,addi,otro',
            'anticipo_referencia'         => 'nullable|string|max:100',
            'anticipo_pagos'              => 'nullable|array|min:1',
            'anticipo_pagos.*.monto'      => 'required_with:anticipo_pagos|numeric|min:0.01',
            'anticipo_pagos.*.metodo'     => 'required_with:anticipo_pagos|in:efectivo,transferencia,tarjeta,addi,otro',
            'anticipo_pagos.*.referencia' => 'nullable|string|max:100',
        ]);

        // Declaración de diseños especiales: donde se pide el anexo, también.
        // Vale la firmada a distancia con las fichas como están hoy, o la foto
        // del papel.
        if ($esPresencial && ($falta = \App\Support\DeclaracionEspeciales::faltaEnOrden($orden, $data['declaracion_foto_url'] ?? null))) {
            return response()->json([
                'message' => $falta,
                'errors'  => ['declaracion_foto_url' => [$falta]],
            ], 422);
        }

        DB::transaction(function () use ($orden, $data, $usuario) {
            $orden->update([
                'firma_url'        => ($data['firma_url'] ?? null) ?: $orden->firma_url,
                'factura_foto_url' => ($data['factura_fotos'][0] ?? null) ?: ($data['factura_foto_url'] ?? null),
                'factura_fotos'    => ! empty($data['factura_fotos']) ? array_values($data['factura_fotos']) : (! empty($data['factura_foto_url']) ? [$data['factura_foto_url']] : null),
                'anexo_foto_url'   => $data['anexo_foto_url'] ?? null,
                ...(! empty($data['declaracion_foto_url']) ? ['declaracion_foto_url' => $data['declaracion_foto_url']] : []),
                'estado'           => 'pendiente_anticipo',
            ]);

            if ($data['anticipo_monto'] > 0) {
                if (!empty($data['anticipo_pagos'])) {
                    foreach ($data['anticipo_pagos'] as $p) {
                        if (($p['monto'] ?? 0) > 0) {
                            $orden->pagos()->create(['vendedor_id' => $usuario->id, 'tipo' => 'anticipo', 'monto' => $p['monto'], 'metodo' => $p['metodo'], 'referencia' => $p['referencia'] ?? null]);
                        }
                    }
                } else {
                    $orden->pagos()->create(['vendedor_id' => $usuario->id, 'tipo' => 'anticipo', 'monto' => $data['anticipo_monto'], 'metodo' => $data['anticipo_metodo'], 'referencia' => $data['anticipo_referencia'] ?? null]);
                }
            }
        });

        // Aquí sí es una venta: el cliente aceptó el precio. Ahora toma el
        // consecutivo y nace la comisión. Mientras esperaba el precio no tenía
        // número, para no quemar uno si el cliente decía que no.
        if (! $orden->numero_orden) {
            // La venta es del día en que el cliente aceptó, no del día en que
            // se abrió la cotización: así cae en su mes y se cobra el 20 del
            // siguiente, como todas.
            $orden->nacerComoVentaHoy();
            self::asignarNumeroOrden($orden);
            ComisionController::crearParaOrden($orden->fresh());
        }

        $orden->refresh();
        $orden->loadMissing(['cliente:id,nombre', 'tienda:id,nombre']);
        $clienteNombre = $orden->cliente->nombre ?? '';
        $tiendaId      = $orden->tienda_id;

        // Notificar supervisores: orden confirmada + asignar fecha
        $supervisores = Usuario::where('rol', 'supervisor')
            ->where('activo', true)
            ->where('id', '!=', $request->user()->id)
            ->get();
        foreach ($supervisores as $sup) {
            NotificacionService::crear(
                'venta_nueva',
                'Cotización aceptada — orden confirmada',
                "Orden {$orden->referencia} — {$clienteNombre} confirmó el precio",
                ['orden_id' => $orden->id, 'tienda_id' => (int) $tiendaId],
                $sup->id,
            );

            if ($sup->notif_asignar_fecha) {
                NotificacionService::crear(
                    'asignar_fecha',
                    'Asignar fecha de entrega',
                    "Orden {$orden->referencia} de {$clienteNombre} necesita fecha de entrega",
                    ['orden_id' => $orden->id],
                    $sup->id,
                );
            }
        }

        // Notificar facturadores si se registró anticipo
        if ($data['anticipo_monto'] > 0) {
            $facturadores = Usuario::where('facturacion', true)
                ->where('activo', true)
                ->where('id', '!=', $usuario->id)
                ->get();

            $montoFormateado = '$ ' . number_format($data['anticipo_monto'], 0, ',', '.');
            foreach ($facturadores as $facturador) {
                NotificacionService::crear(
                    'abono_registrado',
                    "Pago registrado – Orden {$orden->referencia}",
                    "{$usuario->nombre} registró un anticipo de {$montoFormateado} en la orden de {$clienteNombre}.",
                    ['orden_id' => $orden->id],
                    $facturador->id,
                );
            }
        }

        event(new OrdenActualizada($orden->id, (int) $tiendaId, 'pendiente_anticipo', $clienteNombre));

        return response()->json(['message' => 'Cotización confirmada. Orden en pendiente de anticipo.']);
    }

    /**
     * PATCH /api/ordenes/{id}
     * Edita datos de la orden (notas, canal, ítems).
     * Solo disponible en estados pendiente_anticipo y en_produccion.
     * Registra auditoría en orden_ediciones.
     */
    public function update(Request $request, int $id)
    {
        $usuario = $request->user();

        $data = $request->validate([
            'notas'                         => 'sometimes|nullable|string|max:1000',
            'fecha_sugerida_vendedor'       => 'sometimes|nullable|date',
            // Fotos de la orden: se pueden reemplazar o quitar al editar
            'factura_foto_url'              => 'sometimes|nullable|string|max:500',
            'factura_fotos'                 => 'sometimes|nullable|array|max:10',
            'factura_fotos.*'               => 'string|max:500',
            'anexo_foto_url'                => 'sometimes|nullable|string|max:500',
            // La firma es la constancia de que el cliente aceptó: se puede
            // reemplazar (firmó torcido, se cortó el trazo) pero no borrar.
            'firma_url'                     => 'sometimes|string|max:500',
            'canal'                         => 'sometimes|nullable|in:fisica,whatsapp,instagram,facebook,pagina,red_social,otro',
            'departamento_envio'            => 'sometimes|nullable|string|max:100',
            'ciudad_envio'                  => 'sometimes|nullable|string|max:100',
            'direccion_envio'               => 'sometimes|nullable|string|max:300',
            // 0 es válido, igual que al crear: una orden puede quedar sin anticipo
            'anticipo_pct'                  => 'sometimes|nullable|numeric|min:0|max:100',
            'descuento_total'               => 'sometimes|nullable|numeric|min:0',
            'descuento_condicionado_monto'  => 'sometimes|nullable|numeric|min:0',
            'costo_envio'                   => 'sometimes|nullable|numeric|min:0|max:100000000',
            'vendedor_id'                   => 'sometimes|nullable|integer|exists:usuarios,id',
            'tienda_id'                     => 'sometimes|nullable|integer|exists:tiendas,id',
            'tienda_abonada_id'             => 'sometimes|nullable|integer|exists:tiendas,id',
            'covendedor_id'                 => 'sometimes|nullable|integer|exists:usuarios,id',
            'es_compartida'                 => 'sometimes|boolean',
            // FV2 "sin restar el IVA" que se le olvidó marcar a quien la vendió
            // (o que se marcó de más). Solo un super admin (ver más abajo).
            'sin_descontar_iva'             => 'sometimes|boolean',
            'items'                         => 'sometimes|nullable|array',
            'items.*.id'                    => 'required_with:items|integer|exists:orden_items,id',
            'items.*.specs_personalizacion' => 'sometimes|nullable|array',
            'items.*.precio_unitario'       => 'sometimes|nullable|numeric|min:0',
            // Cuánto queda rebajado el producto si al editar se le dio un
            // descuento. Solo se toma junto con un cambio de precio.
            'items.*.descuento_unitario'    => 'sometimes|nullable|numeric|min:0',
            'items.*.fecha_entrega_prom'    => 'sometimes|nullable|date|after:2020-01-01|before:2100-01-01',
            'items.*.cantidad'              => 'sometimes|nullable|integer|min:1',
            'items.*.producto_id'           => 'sometimes|nullable|exists:productos,id',
            // Mandar (o dejar de mandar) un mueble de stock a cambiarle la
            // tela: el cliente ya lo había comprado tal cual y se arrepintió
            // del color, o al revés.
            'items.*.retapizar'             => 'sometimes|boolean',
            // Bocetos de un ítem que ya existe: la lista que se manda reemplaza
            // a la que había. Antes solo se podían poner al crear el ítem.
            'items.*.boceto_urls'           => 'sometimes|nullable|array|max:10',
            'items.*.boceto_urls.*'         => 'nullable|string|max:500',
            'items_eliminar'                => 'sometimes|nullable|array',
            'items_eliminar.*'              => 'integer|exists:orden_items,id',
            'items_nuevos'                       => 'sometimes|nullable|array',
            'items_nuevos.*.producto_id'         => 'nullable|integer|exists:productos,id',
            'items_nuevos.*.variante_id'         => 'nullable|integer|exists:producto_variantes,id',
            'items_nuevos.*.combo_config_id'     => 'nullable|integer|exists:producto_variante_configs,id',
            'items_nuevos.*.variante_detalle'    => 'nullable|string|max:200',
            'items_nuevos.*.tienda_origen_id'    => 'nullable|integer|exists:tiendas,id',
            'items_nuevos.*.nombre_custom'       => 'required_without:items_nuevos.*.producto_id|nullable|string|max:200',
            'items_nuevos.*.categoria_custom'    => 'nullable|string|max:100',
            'items_nuevos.*.cantidad'            => 'required_with:items_nuevos|integer|min:1',
            'items_nuevos.*.precio_unitario'     => 'required_with:items_nuevos|numeric|min:0',
            'items_nuevos.*.es_personalizado'    => 'nullable|boolean',
            'items_nuevos.*.fabricar_pedido'     => 'nullable|boolean',
            'items_nuevos.*.es_restauracion'     => 'nullable|boolean',
            'items_nuevos.*.retapizar'           => 'nullable|boolean',
            'items_nuevos.*.es_regalo'            => 'nullable|boolean',
            'items_nuevos.*.specs_personalizacion' => 'nullable|array',
            'items_nuevos.*.boceto_urls'         => 'nullable|array|max:10',
            'items_nuevos.*.boceto_urls.*'       => 'nullable|string|max:500',
            'items_nuevos.*.fecha_entrega_prom'  => 'sometimes|nullable|date',
            // Lo mismo que se puede decir de un producto en Nueva orden
            // (usuario, 2026-12-01: "es como si estuviera agregando un
            // producto desde cero"). Antes `producto_unico` se leía abajo pero
            // la validación lo quitaba, y lo demás no existía al editar.
            'items_nuevos.*.producto_unico'      => 'nullable|boolean',
            'items_nuevos.*.venta_juego'         => 'nullable|in:juego,pieza',
            'items_nuevos.*.tela_por_definir'    => 'nullable|boolean',
            'items_nuevos.*.promocion_id'        => 'nullable|integer',
            'items_nuevos.*.ficha_especial'      => 'nullable|array',
            // El descuento propio del producto, para mostrarlo (el precio ya
            // llega rebajado). Ver OrdenItem::descuentoDe.
            'items_nuevos.*.descuento_unitario'  => 'nullable|numeric|min:0',
            'items_nuevos.*.descuento_pct'       => 'nullable|numeric|min:0|max:100',
        ]);

        $orden = Orden::with(['items', 'items.producto:id,nombre'])->findOrFail($id);

        if (! $orden->laPuedeEditar($usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        // Pasados los días de la garantía, el vendedor ya no modifica nada:
        // ni la tela ni las notas. Le queda pedir un cambio de dinero.
        if (\App\Services\CambiosDePlata::edicionVencida($usuario, $orden)) {
            return response()->json([
                'message'         => \App\Services\CambiosDePlata::mensajeVencida($orden),
                'edicion_vencida' => true,
            ], 403);
        }

        // 'pendiente_cotizacion' se permite a propósito: es la salida cuando se
        // dejó activada la consulta de costo sin querer. El vendedor le pone el
        // precio él mismo y la orden sigue su curso, en vez de quedarse trabada
        // esperando a un supervisor que no tiene nada que cotizar.
        $abierta = in_array($orden->estado, ['borrador', 'pendiente_anticipo', 'en_produccion', 'pendiente_cotizacion'], true);
        $cerrada = in_array($orden->estado, self::ESTADOS_SOLO_PAPELES, true);

        if (! $abierta && ! $cerrada) {
            return response()->json([
                'message' => 'No se puede editar una orden en estado "' . $orden->estado . '".',
            ], 422);
        }

        // Una fecha prometida nueva o cambiada no va en un día que ya pasó
        // (FechaPrometida). La que la orden ya tenía se deja aunque sea vieja:
        // editarle las notas a una orden atrasada no obliga a moverle la fecha.
        if (array_key_exists('fecha_sugerida_vendedor', $data)) {
            FechaPrometida::frenarSiYaPaso(
                $data['fecha_sugerida_vendedor'],
                [$orden->fecha_sugerida_vendedor?->toDateString()],
                'fecha_sugerida_vendedor',
            );
        }
        foreach ($data['items'] ?? [] as $n => $itemData) {
            if (! array_key_exists('fecha_entrega_prom', $itemData)) {
                continue;
            }
            $actual = $orden->items->firstWhere('id', (int) ($itemData['id'] ?? 0));
            FechaPrometida::frenarSiYaPaso(
                $itemData['fecha_entrega_prom'],
                [$actual?->fecha_entrega_prom?->toDateString()],
                "items.$n.fecha_entrega_prom",
            );
        }
        foreach ($data['items_nuevos'] ?? [] as $n => $nuevoData) {
            FechaPrometida::frenarSiYaPaso($nuevoData['fecha_entrega_prom'] ?? null, [], "items_nuevos.$n.fecha_entrega_prom");
        }


        // Una orden que ya salió se sigue pudiendo corregir, pero sólo en lo
        // que no toca plata ni bodega: la foto de la factura salió borrosa, el
        // anexo firmado no se subió, la dirección quedó mal escrita. Cambiarle
        // el precio o los productos es otra cosa —eso ya se cobró, ya descontó
        // inventario y ya calculó comisión— y tiene su propio camino.
        //
        // Salvo el precio, para un supervisor: una orden que se vendió por
        // menos de lo que quedó registrado le infla la comisión a alguien y
        // descuadra la cartera. Corregir el precio o los descuentos no toca
        // bodega —el producto y la cantidad siguen siendo los mismos—, y el
        // resto del camino (total, comisiones sin pagar, historial) es el de
        // cualquier edición.
        $corrigePrecios = $cerrada && $usuario->rol === 'supervisor';

        if ($cerrada) {
            $prohibidos = array_values(array_intersect(
                array_keys($data),
                $corrigePrecios
                    ? array_diff(self::CAMPOS_QUE_MUEVEN_PLATA, self::CAMPOS_PRECIO_ORDEN, self::CAMPOS_REPARTO_COMISION)
                    : self::CAMPOS_QUE_MUEVEN_PLATA
            ));

            if (! empty($data['items_nuevos']))  $prohibidos[] = 'items_nuevos';
            if (! empty($data['items_eliminar'])) $prohibidos[] = 'items_eliminar';

            foreach ($data['items'] ?? [] as $item) {
                foreach (self::CAMPOS_ITEM_QUE_MUEVEN_PLATA as $campo) {
                    if ($corrigePrecios && $campo === 'precio_unitario') continue;
                    if (array_key_exists($campo, $item)) $prohibidos[] = "items.{$campo}";
                }
            }

            if ($prohibidos) {
                return response()->json([
                    'message' => 'Esta orden ya se entregó: de aquí en adelante sólo se corrigen fotos, notas y datos de contacto'
                        . ($corrigePrecios ? ', los precios y descuentos, y con quién se comparte la venta. ' : '. ')
                        . 'Para cambiar un producto entregado hay una opción aparte en el detalle de la orden.',
                    'campos'  => array_values(array_unique($prohibidos)),
                ], 422);
            }
        }

        // Un vendedor no cambia plata solo: lo pide y un supervisor lo aprueba
        // (ver App\Services\CambiosDePlata y SolicitudCambioController). La
        // pantalla ya separa lo de plata en una solicitud; esto frena a quien
        // lo intente por otro lado, o con la app vieja abierta. Va después de
        // la regla de la orden ya entregada, que responde lo suyo.
        if (\App\Services\CambiosDePlata::requiereAprobacion($usuario, $orden)) {
            $dePlata = \App\Services\CambiosDePlata::deOrden($orden, $data);
            if ($dePlata) {
                return response()->json([
                    'message'             => 'Los cambios de dinero los aprueba un supervisor: envíalos como solicitud, con el motivo y un soporte.',
                    'requiere_aprobacion' => true,
                    'cambios'             => $dePlata,
                ], 403);
            }
        }

        // Reasignar de quién es la venta (vendedor, tienda, co-vendedor) es
        // cosa de supervisores. Abonarle la mitad a una tienda NO cambia el
        // dueño de la venta —solo a quién se le acredita la otra mitad y para
        // la meta de qué tienda cuenta—, así que eso también lo puede corregir
        // el propio vendedor de la orden si se le olvidó marcarlo al crearla.
        $camposReasignacion = ['vendedor_id', 'tienda_id', 'covendedor_id', 'es_compartida'];
        $reasignando        = collect($camposReasignacion)->contains(fn ($c) => array_key_exists($c, $data));
        $ajustandoAbono     = array_key_exists('tienda_abonada_id', $data);

        if ($reasignando && $usuario->rol !== 'supervisor') {
            return response()->json(['message' => 'Solo un supervisor puede reasignar vendedor/tienda.'], 403);
        }

        if ($ajustandoAbono
            && $usuario->rol !== 'supervisor'
            && (int) $orden->vendedor_id !== (int) $usuario->id) {
            return response()->json(['message' => 'Solo el vendedor de la orden o un supervisor puede cambiar la tienda con la que se comparte la venta.'], 403);
        }

        // Cambiar el canal puede mover la comisión de tienda: lo digital cuenta
        // para la tienda de la persona, lo físico para la de la orden (ver
        // ComisionController::tiendaParaComision). Si la mueve, pesa igual que
        // una reasignación: no se toca lo que ya está listo o pagado.
        $mueveComision = false;
        if (array_key_exists('canal', $data) && $data['canal'] !== $orden->canal) {
            $conCanalNuevo = (clone $orden)->setAttribute('canal', $data['canal']);
            $mueveComision = ComisionController::tiendaParaComision($conCanalNuevo)
                !== ComisionController::tiendaParaComision($orden);
        }

        // "Lista" es que ya se puede cobrar, no que se cobró: el supervisor la
        // corrige igual —es justo cuando se nota el error, al liquidar el mes—
        // y la comisión se rehace con la fecha de la venta, así que cae en su
        // mes. Lo pagado sí frena a todos: esa plata ya salió.
        if ($reasignando || $ajustandoAbono || $mueveComision) {
            $bloquean = $usuario->rol === 'supervisor' ? ['pagada'] : ['lista', 'pagada'];
            $comisionLiquidada = Comision::where('orden_id', $orden->id)
                ->whereIn('estado', $bloquean)
                ->exists();
            if ($comisionLiquidada) {
                return response()->json(['message' => $usuario->rol === 'supervisor'
                    ? 'No se puede cambiar la asignación: una bonificación de esta orden ya se pagó. Ese ajuste hay que hacerlo en la liquidación.'
                    : 'No se puede cambiar la asignación: la bonificación de esta orden ya está lista o pagada.'], 422);
            }
        }

        // FV2 "no se resta el IVA" (migración fv2_sin_descontar_iva): la marca
        // hace que la bonificación del 5 % directo de quien la vendió no se
        // divida por 1,19, que Finanzas la cuente como venta no gravada y que
        // la factura salga sin IVA. Al crear la orden la prende quien tiene
        // `puede_fv2_sin_iva`; si se le olvidó, la corrige un super admin
        // (usuario, 2026-11-20). También con la orden entregada: el olvido se
        // nota casi siempre al liquidar el mes. Lo ya pagado no se mueve,
        // salvo al independiente, al que Listas le saca sola la diferencia.
        $cambiaSinIva = array_key_exists('sin_descontar_iva', $data)
            && (bool) $data['sin_descontar_iva'] !== (bool) $orden->sin_descontar_iva;
        if ($cambiaSinIva) {
            if (! \App\Support\RangoDeUsuarios::esSuperAdmin($usuario)) {
                return response()->json(['message' => 'Solo un super admin puede cambiar si a esta FV2 se le resta el IVA.'], 403);
            }
            if ($orden->serie !== Orden::SERIE_FV2) {
                return response()->json(['message' => 'Solo a una FV2 se le puede dejar sin restar el IVA.'], 422);
            }
        }

        $cambios = [];

        DB::transaction(function () use ($data, $orden, $usuario, &$cambios, $reasignando, $ajustandoAbono, $cambiaSinIva) {
            $updateOrden = [];
            // La tienda cambió solo porque cambió el vendedor (ver abajo).
            $soloLaVenta = false;

            // ── Cambios a nivel de orden ──────────────────────────────────────
            if (array_key_exists('fecha_sugerida_vendedor', $data)) {
                $nuevaSug  = $data['fecha_sugerida_vendedor'] ? substr((string) $data['fecha_sugerida_vendedor'], 0, 10) : null;
                $actualSug = $orden->fecha_sugerida_vendedor?->toDateString();
                if ($nuevaSug !== $actualSug) {
                    $cambios[] = ['campo' => 'fecha_sugerida_vendedor', 'label' => 'Fecha prometida al cliente', 'antes' => $actualSug, 'despues' => $nuevaSug];
                    $updateOrden['fecha_sugerida_vendedor'] = $nuevaSug;

                    // Los ítems nacen con la fecha prometida (ver store). Si
                    // después se corrige la promesa, los que seguían con la
                    // vieja la siguen: antes se quedaban atrás y la orden
                    // decía "Fecha de entrega 10 jul · Prometida 10 nov" (el
                    // vendedor se equivocó de mes y lo corrigió solo arriba).
                    // El que un supervisor ya movió a otra fecha no se toca.
                    if ($nuevaSug) {
                        foreach ($orden->items as $item) {
                            if ($item->devuelto_en) continue;
                            $fechaItem = $item->fecha_entrega_prom ? substr((string) $item->fecha_entrega_prom, 0, 10) : null;
                            if ($fechaItem !== null && $fechaItem !== $actualSug) continue;

                            $nombreProd = $item->producto?->nombre ?? $item->nombre_custom ?? "Ítem #{$item->id}";
                            $cambios[] = ['campo' => "item_{$item->id}_fecha", 'label' => "{$nombreProd} — fecha entrega", 'antes' => $fechaItem, 'despues' => $nuevaSug];
                            OrdenItem::where('id', $item->id)->update(['fecha_entrega_prom' => $nuevaSug]);
                            Produccion::moverFechaCompromiso($item->id, $nuevaSug);
                            // Y en memoria: el bloque de ítems de abajo compara
                            // contra esto y no debe anotar el cambio dos veces.
                            $item->fecha_entrega_prom = $nuevaSug;
                            $item->syncOriginalAttribute('fecha_entrega_prom');
                        }
                    }
                }
            }
            // Fotos de la orden. Se guarda que cambiaron, no la URL entera: en
            // el historial una dirección de Cloudinary no le dice nada a nadie.
            foreach ([
                'factura_foto_url' => 'Foto de la factura',
                'anexo_foto_url'   => 'Foto anexa',
            ] as $campo => $label) {
                if (! array_key_exists($campo, $data)) continue;
                $nueva = $data[$campo] ?: null;
                if ($nueva === $orden->$campo) continue;

                $cambios[] = [
                    'campo'   => $campo,
                    'label'   => $label,
                    'antes'   => $orden->$campo ? 'tenía foto' : 'sin foto',
                    'despues' => $nueva ? ($orden->$campo ? 'se reemplazó' : 'se agregó') : 'se quitó',
                ];
                $updateOrden[$campo] = $nueva;
            }

            // Editar cambia la foto de la factura de una en una, pero el
            // detalle muestra la lista `factura_fotos`: si no se toca también,
            // la foto "se guarda" y en pantalla sigue la vieja. La nueva
            // reemplaza a la primera, que es la que era `factura_foto_url`, y
            // las demás se quedan.
            if (array_key_exists('factura_foto_url', $updateOrden) && ! array_key_exists('factura_fotos', $data)
                && array_key_exists('factura_fotos', $orden->getAttributes())) {
                $lista = array_values(array_filter($orden->factura_fotos ?? []));
                if ($updateOrden['factura_foto_url']) {
                    $lista[0] = $updateOrden['factura_foto_url'];
                } else {
                    array_shift($lista);
                }
                $updateOrden['factura_fotos']    = $lista ?: null;
                $updateOrden['factura_foto_url'] = $lista[0] ?? null;
            }

            // La lista completa de fotos del comprobante. Si viene, manda
            // sobre la url suelta: la primera de la lista es la de siempre.
            if (array_key_exists('factura_fotos', $data)) {
                $lista = array_values(array_filter($data['factura_fotos'] ?? []));
                if ($lista !== ($orden->factura_fotos ?? [])) {
                    $antes = count($orden->factura_fotos ?? []);
                    $cambios[] = [
                        'campo'   => 'factura_fotos',
                        'label'   => 'Fotos del comprobante',
                        'antes'   => $antes ? "{$antes} foto(s)" : 'sin foto',
                        'despues' => $lista ? count($lista) . ' foto(s)' : 'se quitaron',
                    ];
                    $updateOrden['factura_fotos']    = $lista ?: null;
                    $updateOrden['factura_foto_url'] = $lista[0] ?? null;
                }
            }

            // La firma va aparte de las otras fotos: no es un adjunto sino la
            // prueba de que el cliente aceptó la orden. Se deja reemplazar
            // porque a veces sale cortada o firma quien no era, pero nunca
            // vaciar — una orden sin firma no debería existir — y el cambio
            // queda anotado con nombre y hora en el historial.
            if (array_key_exists('firma_url', $data) && $data['firma_url']) {
                if ($data['firma_url'] !== $orden->firma_url) {
                    $cambios[] = [
                        'campo'   => 'firma_url',
                        'label'   => 'Firma del cliente',
                        'antes'   => $orden->firma_url ? 'firmada' : 'sin firma',
                        'despues' => 'se volvió a tomar',
                    ];
                    $updateOrden['firma_url'] = $data['firma_url'];
                }
            }

            if (array_key_exists('notas', $data) && $data['notas'] !== $orden->notas) {
                $cambios[] = ['campo' => 'notas', 'label' => 'Notas', 'antes' => $orden->notas, 'despues' => $data['notas']];
                $updateOrden['notas'] = $data['notas'];
            }
            if (array_key_exists('canal', $data) && $data['canal'] !== $orden->canal) {
                $cambios[] = ['campo' => 'canal', 'label' => 'Canal', 'antes' => $orden->canal, 'despues' => $data['canal']];
                $updateOrden['canal'] = $data['canal'];
            }
            if (array_key_exists('departamento_envio', $data) && $data['departamento_envio'] !== $orden->departamento_envio) {
                $cambios[] = ['campo' => 'departamento_envio', 'label' => 'Departamento de envío', 'antes' => $orden->departamento_envio, 'despues' => $data['departamento_envio']];
                $updateOrden['departamento_envio'] = $data['departamento_envio'];
            }
            if (array_key_exists('ciudad_envio', $data) && $data['ciudad_envio'] !== $orden->ciudad_envio) {
                $cambios[] = ['campo' => 'ciudad_envio', 'label' => 'Ciudad de envío', 'antes' => $orden->ciudad_envio, 'despues' => $data['ciudad_envio']];
                $updateOrden['ciudad_envio'] = $data['ciudad_envio'];
            }
            if (array_key_exists('direccion_envio', $data) && $data['direccion_envio'] !== $orden->direccion_envio) {
                $cambios[] = ['campo' => 'direccion_envio', 'label' => 'Dirección de envío', 'antes' => $orden->direccion_envio, 'despues' => $data['direccion_envio']];
                $updateOrden['direccion_envio'] = $data['direccion_envio'];
            }
            if (array_key_exists('anticipo_pct', $data) && (float) $data['anticipo_pct'] !== (float) $orden->anticipo_pct) {
                $cambios[] = ['campo' => 'anticipo_pct', 'label' => '% de anticipo sugerido', 'antes' => (float) $orden->anticipo_pct, 'despues' => (float) $data['anticipo_pct']];
                $updateOrden['anticipo_pct'] = $data['anticipo_pct'];
            }
            if ($cambiaSinIva) {
                $cambios[] = [
                    'campo'   => 'sin_descontar_iva',
                    'label'   => 'FV2: restar el IVA a la bonificación',
                    'antes'   => $orden->sin_descontar_iva ? 'no se resta' : 'se resta',
                    'despues' => $data['sin_descontar_iva'] ? 'no se resta' : 'se resta',
                ];
                $updateOrden['sin_descontar_iva'] = (bool) $data['sin_descontar_iva'];
            }

            // ── Reasignación de vendedor/tienda (solo supervisor) y abono a
            //    una tienda (supervisor o el propio vendedor) ────────────────
            if ($reasignando || $ajustandoAbono) {
                if (array_key_exists('vendedor_id', $data) && (int) $data['vendedor_id'] !== (int) $orden->vendedor_id) {
                    // Solo a quien puede vender (vendedor, supervisor, o "Apto
                    // para ventas" en su ficha).
                    $nuevo = $data['vendedor_id'] ? Usuario::find($data['vendedor_id']) : null;
                    if ($nuevo && ! $nuevo->puedeVender()) {
                        abort(422, "{$nuevo->nombre} no está marcado como apto para ventas: se le prende en Trabajadores → su ficha.");
                    }
                    $nombreAntes  = Usuario::find($orden->vendedor_id)?->nombre ?? $orden->vendedor_id;
                    $nombreDespues = Usuario::find($data['vendedor_id'])?->nombre ?? $data['vendedor_id'];
                    $cambios[]    = ['campo' => 'vendedor_id', 'label' => 'Vendedor', 'antes' => $nombreAntes, 'despues' => $nombreDespues];
                    $updateOrden['vendedor_id'] = $data['vendedor_id'];

                    // La venta se va con su dueño: si la persona nueva tiene
                    // tienda, la orden pasa a esa tienda (dueño, 2026-10-16).
                    // La R-1093 la subió Flabio y era de Gladys, de El Edén: al
                    // cambiarla se quedaba en "Independientes", Gladys cobraba
                    // el 5% entero y su compañero nada, cuando en El Edén las
                    // restauraciones se reparten entre el equipo. Si el
                    // supervisor escoge otra tienda a mano, manda la suya.
                    $tiendaDelNuevo = (int) Usuario::where('id', $data['vendedor_id'])->value('tienda_default_id');
                    if ($tiendaDelNuevo
                        && $tiendaDelNuevo !== (int) $orden->tienda_id
                        && ! (array_key_exists('tienda_id', $data) && (int) $data['tienda_id'] !== (int) $orden->tienda_id)) {
                        $cambios[] = [
                            'campo'   => 'tienda_id',
                            'label'   => 'Tienda',
                            'antes'   => Tienda::find($orden->tienda_id)?->nombre ?? $orden->tienda_id,
                            'despues' => Tienda::find($tiendaDelNuevo)?->nombre ?? $tiendaDelNuevo,
                        ];
                        $updateOrden['tienda_id'] = $tiendaDelNuevo;

                        // Cambia de quién es la venta, no de dónde sale el
                        // mueble: lo apartado o ya entregado salió de la tienda
                        // vieja y de ahí se sigue descontando (o devolviendo).
                        // Por eso no se mudan las reservas, como al cambiar la
                        // tienda a mano: se deja anotado el origen en cada ítem.
                        $soloLaVenta = true;
                        foreach ($orden->items as $item) {
                            if ($item->es_personalizado || ! $item->producto_id || $item->tienda_origen_id) continue;
                            $item->update(['tienda_origen_id' => $orden->tienda_id]);
                        }
                    }
                }
                if (array_key_exists('tienda_id', $data) && (int) $data['tienda_id'] !== (int) $orden->tienda_id) {
                    $nombreAntes  = Tienda::find($orden->tienda_id)?->nombre ?? $orden->tienda_id;
                    $nombreDespues = Tienda::find($data['tienda_id'])?->nombre ?? $data['tienda_id'];
                    $cambios[]    = ['campo' => 'tienda_id', 'label' => 'Tienda', 'antes' => $nombreAntes, 'despues' => $nombreDespues];
                    $updateOrden['tienda_id'] = $data['tienda_id'];
                }
                if (array_key_exists('covendedor_id', $data) && (int) $data['covendedor_id'] !== (int) $orden->covendedor_id) {
                    if ($data['covendedor_id'] && ($error = self::porQueNoSeComparteCon((int) $data['covendedor_id']))) {
                        abort(422, $error);
                    }
                    $nombreAntes  = $orden->covendedor_id ? (Usuario::find($orden->covendedor_id)?->nombre ?? $orden->covendedor_id) : null;
                    $nombreDespues = $data['covendedor_id'] ? (Usuario::find($data['covendedor_id'])?->nombre ?? $data['covendedor_id']) : null;
                    $cambios[]    = ['campo' => 'covendedor_id', 'label' => 'Co-vendedor', 'antes' => $nombreAntes, 'despues' => $nombreDespues];
                    $updateOrden['covendedor_id'] = $data['covendedor_id'];
                }
                if (array_key_exists('es_compartida', $data) && (bool) $data['es_compartida'] !== (bool) $orden->es_compartida) {
                    $cambios[] = ['campo' => 'es_compartida', 'label' => 'Venta compartida', 'antes' => (bool) $orden->es_compartida, 'despues' => (bool) $data['es_compartida']];
                    $updateOrden['es_compartida'] = $data['es_compartida'];
                }

                // Vendedor y co-vendedor no pueden ser la misma persona: las dos
                // comisiones caen en la misma fila y la venta "compartida" se
                // queda con uno solo.
                $vendedorFinal   = (int) ($updateOrden['vendedor_id'] ?? $orden->vendedor_id);
                $covendedorFinal = (int) (array_key_exists('covendedor_id', $updateOrden) ? $updateOrden['covendedor_id'] : $orden->covendedor_id);
                $esCompartidaFin = (bool) ($updateOrden['es_compartida'] ?? $orden->es_compartida);
                if ($esCompartidaFin && $covendedorFinal && $vendedorFinal === $covendedorFinal) {
                    abort(422, 'El vendedor y el co-vendedor no pueden ser la misma persona.');
                }

                // Desde el 2026-11-12 cualquiera comparte con una tienda (para
                // los de tienda es 50/50, ver sincronizarAbonoAlmacen), así que
                // cambiar el vendedor ya no quita el reparto. Solo se quita si
                // la orden se fue para esa misma tienda: no se comparte consigo
                // misma (reasignar se lleva la tienda del vendedor nuevo).
                $tiendaFinal = (int) ($updateOrden['tienda_id'] ?? $orden->tienda_id);
                if (isset($updateOrden['vendedor_id'])
                    && $orden->tienda_abonada_id
                    && ! array_key_exists('tienda_abonada_id', $data)
                    && (int) $orden->tienda_abonada_id === $tiendaFinal) {
                    $cambios[] = [
                        'campo'   => 'tienda_abonada_id',
                        'label'   => 'Venta compartida con almacén',
                        'antes'   => Tienda::find($orden->tienda_abonada_id)?->nombre ?? $orden->tienda_abonada_id,
                        'despues' => null,
                    ];
                    $updateOrden['tienda_abonada_id'] = null;
                }

                if (array_key_exists('tienda_abonada_id', $data)
                    && (int) $data['tienda_abonada_id'] !== (int) $orden->tienda_abonada_id) {
                    if ($data['tienda_abonada_id']
                        && (int) $data['tienda_abonada_id'] === (int) ($updateOrden['tienda_id'] ?? $orden->tienda_id)) {
                        abort(422, 'La tienda que se lleva la mitad no puede ser la misma de la orden.');
                    }
                    $compartidaFinal = array_key_exists('es_compartida', $data)
                        ? (bool) $data['es_compartida'] : (bool) $orden->es_compartida;
                    if ($data['tienda_abonada_id'] && $compartidaFinal) {
                        abort(422, 'Una venta se comparte con otro asesor o con un almacén, no con los dos.');
                    }
                    $nombreAntes   = $orden->tienda_abonada_id ? (Tienda::find($orden->tienda_abonada_id)?->nombre ?? $orden->tienda_abonada_id) : null;
                    $nombreDespues = $data['tienda_abonada_id'] ? (Tienda::find($data['tienda_abonada_id'])?->nombre ?? $data['tienda_abonada_id']) : null;
                    $cambios[]     = [
                        'campo' => 'tienda_abonada_id',
                        'label' => 'Mitad de la venta abonada a',
                        'antes' => $nombreAntes ?? 'nadie (venta entera del vendedor)',
                        'despues' => $nombreDespues ?? 'nadie (venta entera del vendedor)',
                    ];
                    $updateOrden['tienda_abonada_id'] = $data['tienda_abonada_id'] ?: null;
                }
            }

            // ── Cambios a nivel de ítems ──────────────────────────────────────
            if (! empty($data['items'])) {
                $idsDeOrden = $orden->items->pluck('id')->toArray();

                foreach ($data['items'] as $itemData) {
                    if (! in_array($itemData['id'], $idsDeOrden)) continue;

                    $item          = $orden->items->firstWhere('id', $itemData['id']);
                    $nombreProd    = $item->producto?->nombre ?? "Ítem #{$item->id}";
                    $updateItem    = [];
                    $origenId      = $item->tienda_origen_id ?? $orden->tienda_id;

                    // Precio
                    if (array_key_exists('precio_unitario', $itemData) && $itemData['precio_unitario'] !== null) {
                        $nuevo  = (float) $itemData['precio_unitario'];
                        $actual = (float) $item->precio_unitario;
                        if ($nuevo !== $actual) {
                            $cambios[]            = ['campo' => "item_{$item->id}_precio", 'label' => "{$nombreProd} — precio", 'antes' => $actual, 'despues' => $nuevo];
                            $updateItem['precio_unitario'] = $nuevo;
                            // Con un descuento dado aquí, queda escrito cuánto
                            // se rebajó en total. Si el precio se cambió a mano
                            // sin descuento, el anotado ya no dice la verdad y se
                            // suelta. El cobro no cambia: manda el precio.
                            if (! empty($itemData['descuento_unitario'])) {
                                $updateItem += OrdenItem::descuentoDe(['descuento_unitario' => $itemData['descuento_unitario']]);
                            } elseif ((float) ($item->descuento_unitario ?? 0) > 0) {
                                $updateItem += OrdenItem::descuentoDe([]);
                            }
                        }
                    }

                    // Fecha entrega (solo supervisor)
                    if ($usuario->rol === 'supervisor' && array_key_exists('fecha_entrega_prom', $itemData)) {
                        $nueva  = $itemData['fecha_entrega_prom'];
                        $actual = $item->fecha_entrega_prom ? substr((string) $item->fecha_entrega_prom, 0, 10) : null;
                        if ($nueva !== $actual) {
                            $cambios[]                      = ['campo' => "item_{$item->id}_fecha", 'label' => "{$nombreProd} — fecha entrega", 'antes' => $actual, 'despues' => $nueva];
                            $updateItem['fecha_entrega_prom'] = $nueva;
                            \App\Models\Produccion::moverFechaCompromiso($item->id, $nueva);
                        }
                    }

                    // Mandar a cambiar de tela un mueble de stock que ya estaba
                    // en la orden (o dejar de hacerlo). Va ANTES de las specs:
                    // al marcarlo, la tela nueva llega en las mismas specs de
                    // esta petición y el bloque de abajo es el que las guarda.
                    if (array_key_exists('retapizar', $itemData)
                        && ! $item->es_personalizado && $item->producto_id
                        && (bool) $itemData['retapizar'] !== (bool) $item->retapizar) {

                        if ($itemData['retapizar']) {
                            // Lo que ya se le entregó al cliente no se puede
                            // mandar a la fábrica desde aquí: para eso está la
                            // devolución.
                            if ((int) $item->cantidad_entregada > 0) {
                                abort(422, "\"{$nombreProd}\" ya se entregó (o parte). Si el cliente lo quiere en otra tela, regístralo como devolución.");
                            }

                            $specsNuevas = (array) ($itemData['specs_personalizacion'] ?? []);
                            if ($falta = OrdenItem::faltaParaFabrica($specsNuevas, $nombreProd)) {
                                abort(422, $falta);
                            }

                            // variante_texto y no variante_detalle: en órdenes
                            // viejas el texto no se guardó y hay que armarlo de
                            // la variante.
                            [$detalle, $specsNuevas] = OrdenItem::armarRetapizado($item->variante_texto, $specsNuevas);
                            $itemData['specs_personalizacion'] = $specsNuevas;
                            $updateItem['retapizar']        = true;
                            $updateItem['variante_detalle'] = $detalle;
                            // Ya no se lo lleva hoy: se va a la fábrica.
                            $updateItem['llevar_ahora']     = false;

                            // El taller lo recibe con la fecha que ya tenía el
                            // ítem. Un borrador no crea producción todavía: la
                            // crea completarBorrador, con lo demás.
                            if ($orden->estado !== 'borrador' && ! $item->produccion()->whereNotIn('estado', ['cancelado'])->exists()) {
                                Produccion::create([
                                    'orden_item_id'    => $item->id,
                                    'fecha_inicio'     => \App\Services\RangoFechas::hoyTexto(),
                                    'fecha_compromiso' => $item->fecha_entrega_prom?->toDateString(),
                                    'estado'           => 'pendiente',
                                ]);
                            }

                            $cambios[] = ['campo' => "item_{$item->id}_retapizar", 'label' => "{$nombreProd} — llevar a fábrica", 'antes' => 'se entrega tal cual', 'despues' => $detalle];
                            // Para que el bloque de specs de abajo lo tome como
                            // un ítem que sí lleva especificaciones.
                            $item->retapizar = true;
                        } else {
                            // Ya no se retapiza. Si el taller ya le metió mano
                            // no se puede deshacer desde aquí: hay trabajo hecho.
                            $produccion = $item->produccion()->with('pasos')->whereNotIn('estado', ['cancelado'])->first();
                            if ($produccion) {
                                $avanzado = $produccion->estado !== 'pendiente'
                                    || $produccion->pasos->contains(fn ($p) => in_array($p->estado, ['en_proceso', 'completado'], true));
                                if ($avanzado) {
                                    abort(422, "El taller ya empezó a trabajar \"{$nombreProd}\" (" . mb_strtolower($item->trabajo_fabrica_label ?? 'cambio de tela') . "). Si fue un error, cancélalo desde Producción.");
                                }
                                $produccion->pasos()->delete();
                                $produccion->delete();
                            }

                            [$detalle, $rastro] = $item->deshacerRetapizado();
                            $updateItem['retapizar']             = false;
                            $updateItem['variante_detalle']      = $detalle;
                            $updateItem['specs_personalizacion'] = $rastro;
                            // Lo que venga en specs ya no aplica: es de stock otra vez.
                            unset($itemData['specs_personalizacion']);

                            $cambios[] = ['campo' => "item_{$item->id}_retapizar", 'label' => "{$nombreProd} — llevar a fábrica", 'antes' => $item->variante_detalle, 'despues' => 'se entrega tal cual'];
                            $item->retapizar = false;
                        }
                    }

                    // Specs (solo ítems personalizados y los que se retapizan)
                    if (($item->es_personalizado || $item->retapizar) && array_key_exists('specs_personalizacion', $itemData)) {
                        $antes   = $item->specs_personalizacion;
                        $despues = $itemData['specs_personalizacion'];

                        // Se comparan normalizadas: sin campos vacíos y con las
                        // claves ordenadas. Si no, guardar sin tocar nada dejaba
                        // una edición igualita en el historial solo porque un
                        // campo pasó de null a "" o cambió el orden de las claves.
                        $normalizar = function ($specs) {
                            $s = collect((array) $specs)
                                ->reject(fn ($v) => $v === null || $v === '' || $v === [])
                                ->map(fn ($v) => is_scalar($v) ? trim((string) $v) : $v)
                                ->all();
                            ksort($s);
                            return $s;
                        };

                        if ($normalizar($antes) !== $normalizar($despues)) {
                            $cambios[]                          = ['campo' => "item_{$item->id}_specs", 'label' => "{$nombreProd} — especificaciones", 'antes' => $antes, 'despues' => $despues];
                            $updateItem['specs_personalizacion'] = $despues;

                            // Le cambiaron la tela nueva a un retapizado: la
                            // línea "de qué tela a qué tela" tiene que decir la
                            // de ahora, o el taller le pone la de antes.
                            // Igual si le cambiaron el tipo de trabajo (de
                            // arreglo a cambio de tela, o al revés).
                            if ($item->retapizar && ! isset($updateItem['variante_detalle'])) {
                                if ($falta = OrdenItem::faltaParaFabrica((array) $despues, $nombreProd)) {
                                    abort(422, $falta);
                                }
                                [$updateItem['variante_detalle'], $updateItem['specs_personalizacion']] =
                                    OrdenItem::armarRetapizado(($despues ?? [])['tela_original'] ?? null, (array) $despues);
                            }
                        }
                    }

                    // Bocetos del ítem. La lista que llega reemplaza a la que
                    // había: quitar una foto es mandar la lista sin ella.
                    // Se guarda igual que al crear — la primera en boceto_url y
                    // el resto en boceto_fotos — para que todo lo que ya lee
                    // esos campos (PDF, taller, detalle) siga funcionando.
                    if (($item->es_personalizado || $item->retapizar) && array_key_exists('boceto_urls', $itemData)) {
                        $nuevos = array_values(array_filter($itemData['boceto_urls'] ?? []));
                        $antes  = $item->bocetos_list;

                        if ($nuevos !== $antes) {
                            $cambios[] = [
                                'campo'   => "item_{$item->id}_bocetos",
                                'label'   => "{$nombreProd} — bocetos",
                                'antes'   => count($antes) . ' foto(s)',
                                'despues' => count($nuevos) . ' foto(s)',
                            ];
                            $updateItem['boceto_url']   = $nuevos[0] ?? null;
                            $updateItem['boceto_fotos'] = count($nuevos) > 1 ? $nuevos : null;
                        }
                    }

                    // Cantidad y/o producto (solo ítems NO personalizados)
                    if (! $item->es_personalizado) {
                        $cantNueva     = isset($itemData['cantidad'])    ? (int)   $itemData['cantidad']    : (int) $item->cantidad;
                        $prodNuevoId   = isset($itemData['producto_id']) ? (int)   $itemData['producto_id'] : null;
                        $cambiaProducto = $prodNuevoId && $prodNuevoId !== (int) $item->producto_id;
                        $cambiaCantidad = $cantNueva !== (int) $item->cantidad;

                        if ($cambiaProducto) {
                            // Un borrador no tiene stock reservado — solo se
                            // cambia el ítem. El inventario se toca al confirmarlo.
                            if ($orden->estado !== 'borrador') {
                                // Verificar stock del nuevo producto
                                $invNuevo   = Inventario::where('producto_id', $prodNuevoId)->where('tienda_id', $origenId)->lockForUpdate()->first();
                                $stockLibre = $invNuevo ? ($invNuevo->cantidad_disponible - $invNuevo->cantidad_reservada) : 0;
                                if ($stockLibre < $cantNueva) {
                                    abort(422, "Stock insuficiente para el nuevo producto. Stock libre: {$stockLibre}, necesario: {$cantNueva}.");
                                }

                                // Liberar reserva del producto anterior. Si tenía una
                                // variante (tela/medida) puntual, también hay que
                                // soltarle la suya — si no, esa variante se queda
                                // reservada para siempre: el item ya no le apunta a
                                // nada, y nada más la va a liberar.
                                if ($item->variante_id) {
                                    InventarioVariante::where('variante_id', $item->variante_id)
                                        ->where('tienda_id', $origenId)
                                        ->decrement('cantidad_reservada', (int) $item->cantidad);
                                    if ($item->combo_config_id) {
                                        InventarioVarianteCombinacion::where('variante_id', $item->variante_id)
                                            ->where('config_id', $item->combo_config_id)
                                            ->where('tienda_id', $origenId)
                                            ->decrement('cantidad_reservada', (int) $item->cantidad);
                                    }
                                }
                                Inventario::where('producto_id', $item->producto_id)->where('tienda_id', $origenId)->decrement('cantidad_reservada', (int) $item->cantidad);
                                InventarioMovimiento::create(['producto_id' => $item->producto_id, 'tienda_id' => $origenId, 'tipo' => 'liberacion', 'cantidad' => (int) $item->cantidad, 'motivo' => "Edición orden #{$orden->id} — cambio de producto", 'usuario_id' => $usuario->id]);

                                // Reservar nuevo producto
                                Inventario::where('producto_id', $prodNuevoId)->where('tienda_id', $origenId)->increment('cantidad_reservada', $cantNueva);
                                InventarioMovimiento::create(['producto_id' => $prodNuevoId, 'tienda_id' => $origenId, 'tipo' => 'reserva', 'cantidad' => $cantNueva, 'motivo' => "Edición orden #{$orden->id} — nuevo producto", 'usuario_id' => $usuario->id]);
                            }

                            $nombreNuevo = \App\Models\Producto::find($prodNuevoId)?->nombre ?? "Producto #{$prodNuevoId}";
                            $cambios[]   = ['campo' => "item_{$item->id}_producto", 'label' => "Producto cambiado", 'antes' => $nombreProd, 'despues' => $nombreNuevo];
                            $updateItem['producto_id'] = $prodNuevoId;
                            $updateItem['variante_id'] = null;

                            // Si se retapiza, la tela actual era la del mueble
                            // de antes: del nuevo no se sabe cuál es, y dejar
                            // "Azul → Rojo" mandaría al taller a buscar un sofá
                            // azul que ya no es el de la orden.
                            if ($item->retapizar) {
                                $specsRet = (array) ($updateItem['specs_personalizacion'] ?? $item->specs_personalizacion ?? []);
                                unset($specsRet['tela_original']);
                                [$updateItem['variante_detalle'], $updateItem['specs_personalizacion']] =
                                    OrdenItem::armarRetapizado(null, $specsRet);
                            }
                            if ($cambiaCantidad) {
                                $cambios[] = ['campo' => "item_{$item->id}_cantidad", 'label' => "{$nombreNuevo} — cantidad", 'antes' => (int) $item->cantidad, 'despues' => $cantNueva];
                                $updateItem['cantidad'] = $cantNueva;
                            }
                        } elseif ($cambiaCantidad) {
                            $diff = $cantNueva - (int) $item->cantidad;
                            if ($orden->estado !== 'borrador') {
                                if ($diff > 0) {
                                    $inv        = Inventario::where('producto_id', $item->producto_id)->where('tienda_id', $origenId)->lockForUpdate()->first();
                                    $stockLibre = $inv ? ($inv->cantidad_disponible - $inv->cantidad_reservada) : 0;
                                    if ($stockLibre < $diff) {
                                        abort(422, "Stock insuficiente. Stock libre: {$stockLibre}, necesita {$diff} adicionales.");
                                    }
                                    Inventario::where('producto_id', $item->producto_id)->where('tienda_id', $origenId)->increment('cantidad_reservada', $diff);
                                    InventarioMovimiento::create(['producto_id' => $item->producto_id, 'tienda_id' => $origenId, 'tipo' => 'reserva', 'cantidad' => $diff, 'motivo' => "Edición orden #{$orden->id} — ajuste cantidad", 'usuario_id' => $usuario->id]);
                                } else {
                                    Inventario::where('producto_id', $item->producto_id)->where('tienda_id', $origenId)->decrement('cantidad_reservada', abs($diff));
                                    InventarioMovimiento::create(['producto_id' => $item->producto_id, 'tienda_id' => $origenId, 'tipo' => 'liberacion', 'cantidad' => abs($diff), 'motivo' => "Edición orden #{$orden->id} — ajuste cantidad", 'usuario_id' => $usuario->id]);
                                }
                            }
                            $cambios[] = ['campo' => "item_{$item->id}_cantidad", 'label' => "{$nombreProd} — cantidad", 'antes' => (int) $item->cantidad, 'despues' => $cantNueva];
                            $updateItem['cantidad'] = $cantNueva;
                        }
                    }

                    if (! empty($updateItem)) {
                        $item->update($updateItem);
                    }
                }
            }

            // ── Eliminar ítems ────────────────────────────────────────────────
            if (! empty($data['items_eliminar'])) {
                $idsDeOrden      = $orden->items->pluck('id')->toArray();
                $idsAEliminar    = array_intersect($data['items_eliminar'], $idsDeOrden);
                $itemsQueQuedan  = count($idsDeOrden) - count($idsAEliminar);
                $hayNuevos       = ! empty($data['items_nuevos']);

                if ($itemsQueQuedan < 1 && ! $hayNuevos) {
                    abort(422, 'La orden debe conservar al menos un ítem.');
                }

                $itemsAEliminar = OrdenItem::with(['produccion.pasos', 'producto:id,nombre'])
                    ->whereIn('id', $idsAEliminar)
                    ->get();

                foreach ($itemsAEliminar as $item) {
                    // Un personalizado no tiene producto de catálogo: sin el
                    // nombre_custom el historial decía "Ítem #161", que no le
                    // dice nada a quien lee el aviso.
                    $nombreProd = $item->producto?->nombre ?? $item->nombre_custom ?? "Ítem #{$item->id}";

                    // Bloquear si la producción ya avanzó.
                    //
                    // Salvo que esté cancelada: si se canceló es porque no
                    // había que fabricarla —el vendedor marcó "para fabricar"
                    // un producto que estaba en la tienda— y quitarla de la
                    // orden es exactamente lo que hay que poder hacer después.
                    // Antes el ítem quedaba atrapado: ni salía del taller ni se
                    // podía sacar de la orden.
                    if ($item->produccion) {
                        $cancelada = $item->produccion->estado === 'cancelado';
                        $avanzado  = ! $cancelada && $item->produccion->pasos->contains(
                            fn ($p) => in_array($p->estado, ['en_proceso', 'completado'])
                        );
                        if ($avanzado) {
                            abort(422, "No se puede quitar \"{$nombreProd}\" porque su producción ya está en curso. "
                                     . "Si fue un error, cancélala primero desde Producción.");
                        }
                        $item->produccion->pasos()->delete();
                        $item->produccion->delete();
                    }

                    // La tela que tenía apartada vuelve a estar libre. Antes
                    // de borrar el ítem: su reserva se va con él.
                    ConsumoTelas::liberarItem((int) $item->id);

                    // Soltar lo que el ítem tenía apartado, por la misma puerta que
                    // cancelar y eliminar la orden (soltarApartadoItem). Antes se
                    // soltaba solo el producto: la variante (la tela, la talla) y
                    // la combinación tela × medida quedaban apartadas para siempre,
                    // y en Inventario esa versión salía "apartada" sin orden que la
                    // esperara (análisis del 2026-12-05). Además se soltaba la
                    // cantidad entera: lo ya entregado o devuelto se había soltado
                    // en su momento y se descontaba otra vez. Ahora, solo lo que
                    // falta por entregar. Un borrador (o lo ya cancelado) nunca tuvo
                    // nada apartado; el mueble único no sale del inventario.
                    if (! $item->es_personalizado && ! $item->producto_unico && $item->producto_id
                        && ! in_array($orden->estado, ['borrador', 'cotizacion', 'cancelado'], true)) {
                        self::soltarApartadoItem($orden, $item, $usuario,
                            "Edición orden #{$orden->id} — ítem eliminado", $item->pendienteEntregar());
                    }

                    $cambios[] = [
                        'campo'   => "item_{$item->id}_eliminado",
                        'label'   => 'Ítem eliminado',
                        'antes'   => "{$nombreProd} × {$item->cantidad}",
                        'despues' => null,
                    ];
                    $item->delete();
                }

                $orden->load('items');
            }

            // ── Agregar ítems nuevos ──────────────────────────────────────────
            $origenesExternosEdit = [];   // [tienda_origen_id => ["Nombre (cant)", ...]]
            if (! empty($data['items_nuevos'])) {
                // Las mismas reglas que al crear la orden (store): promoción de
                // la tienda de la venta, "tela por definir" según Ajustes.
                $promosNuevos = $this->promocionesDeLaVenta($data['items_nuevos'], (int) $orden->tienda_id);
                // Sus líneas de antes ya cuentan en el cupo: estas se suman.
                self::validarPromocionesDeLaVenta($promosNuevos, $data['items_nuevos'], (int) $orden->tienda_id,
                    ! in_array($orden->estado, \App\Models\Promocion::ESTADOS_SIN_CUPO, true));
                $pideTelaNuevos = \App\Support\AjustesSistema::pideTela();

                foreach ($data['items_nuevos'] as $nuevoData) {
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
                                abort(422, $this->mensajeSinStock(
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
                        ...$this->promocionDelItem($promosNuevos, $nuevoData, $varianteId, $comboNuevo),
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
                            'motivo'      => "Edición orden #{$orden->id} — ítem agregado",
                            'usuario_id'  => $usuario->id,
                        ]);
                        event(new InventarioActualizado((int) $origenId, (int) $productoId, 'reserva'));

                        // Si el stock sale de otra tienda, registrar para avisarle
                        if ($origenId !== (int) $orden->tienda_id) {
                            $nomOrigen = Producto::find($productoId)?->nombre ?? "Producto #{$productoId}";
                            $origenesExternosEdit[$origenId][] = "{$nomOrigen} ({$cantidad})";
                        }
                    }

                    $nomProd   = $esCustom
                        ? ($nuevoData['nombre_custom'] ?? 'Diseño especial')
                        : (Producto::find($productoId)?->nombre ?? "Producto #{$productoId}");
                    $tipoTxt   = $esCustom ? ' (diseño especial)' : ($fabricarPedido ? ' (para fabricar)' : ($esPersonalizado ? ' (personalizado)' : ($retapizar ? ' (' . mb_strtolower(OrdenItem::TRABAJOS_FABRICA[OrdenItem::trabajoFabrica((array) $specsNuevo)]) . ' en fábrica)' : '')));
                    $cambios[] = [
                        'campo'   => "item_nuevo_{$nuevoItem->id}",
                        'label'   => 'Ítem agregado',
                        'antes'   => null,
                        'despues' => "{$nomProd}{$tipoTxt} × {$cantidad} @ $" . number_format($precio, 0, ',', '.'),
                    ];
                }

                $orden->load('items');
            }

            // Avisar a la(s) tienda(s) de la que se sacó stock al agregar ítems
            foreach ($origenesExternosEdit as $origenId => $lista) {
                $resumen = implode(', ', $lista);
                $vendedoresOrigen = Usuario::where('tienda_default_id', $origenId)
                    ->where('rol', 'vendedor')
                    ->where('activo', true)
                    ->pluck('id');
                foreach ($vendedoresOrigen as $vendedorId) {
                    NotificacionService::crear(
                        'venta_otra_tienda',
                        'Stock tomado de tu tienda',
                        "Orden {$orden->referencia} (edición): {$resumen}",
                        ['orden_id' => $orden->id, 'tienda_id' => (int) $origenId],
                        $vendedorId,
                    );
                }
            }

            // Recalcular valor total: subtotal de ítems, menos el descuento
            // comercial, menos el condicionado (efectivo/transferencia).
            //
            // El condicionado se había quedado fuera de esta cuenta: editar
            // cualquier cosa de una orden que lo tuviera se lo borraba del
            // total en silencio y el precio le subía al cliente.
            $orden->refresh()->load('items');
            // Lo que el cliente devolvió para cambiarlo ya no se cobra.
            $subtotal  = $orden->items->filter->estaVivo()
                ->sum(fn ($i) => $i->cantidad * $i->precio_unitario);
            $descuento = array_key_exists('descuento_total', $data) && $data['descuento_total'] !== null
                ? min((float) $data['descuento_total'], $subtotal)
                : min((float) $orden->descuento_total, $subtotal);

            $baseCondicionado = max(0, $subtotal - $descuento);

            // Si ya se perdió por pagar con tarjeta, no se resucita al editar.
            $condicionadoVigente = $orden->descuento_condicionado_revertido_at === null;
            $condicionado = array_key_exists('descuento_condicionado_monto', $data) && $data['descuento_condicionado_monto'] !== null
                ? (float) $data['descuento_condicionado_monto']
                : (float) $orden->descuento_condicionado;
            $condicionado = $condicionadoVigente ? min(max(0.0, $condicionado), $baseCondicionado) : 0.0;

            // El flete (usuario, 2026-12-04): va encima, entero, sin descuentos.
            $envioAntes = $orden->costoEnvio();
            $envio      = array_key_exists('costo_envio', $data) && \App\Support\Esquema::columna('ordenes', 'costo_envio')
                ? round(max(0.0, (float) ($data['costo_envio'] ?? 0)), 2)
                : $envioAntes;

            $nuevoTotal = $baseCondicionado - $condicionado + $envio;

            if (abs($envio - $envioAntes) >= 0.01) {
                $cambios[] = ['campo' => 'costo_envio', 'label' => 'Flete (costo de envío)', 'antes' => $envioAntes, 'despues' => $envio];
                $updateOrden['costo_envio'] = $envio;
            }

            if ((float) $descuento !== (float) $orden->descuento_total) {
                $cambios[]                      = ['campo' => 'descuento_total', 'label' => 'Descuento al total', 'antes' => (float) $orden->descuento_total, 'despues' => (float) $descuento];
                $updateOrden['descuento_total'] = $descuento;
            }
            if ($condicionado !== (float) $orden->descuento_condicionado) {
                $cambios[] = ['campo' => 'descuento_condicionado', 'label' => 'Descuento por efectivo/transferencia', 'antes' => (float) $orden->descuento_condicionado, 'despues' => $condicionado];
                $updateOrden['descuento_condicionado']     = $condicionado;
                $updateOrden['descuento_condicionado_pct'] = $condicionado > 0 && $baseCondicionado > 0
                    ? round($condicionado / $baseCondicionado * 100, 2)
                    : null;
            }
            if ((float) $nuevoTotal !== (float) $orden->valor_total) {
                $cambios[]            = ['campo' => 'valor_total', 'label' => 'Total de la orden', 'antes' => (float) $orden->valor_total, 'despues' => (float) $nuevoTotal];
                $updateOrden['valor_total'] = $nuevoTotal;
            }

            // Si la orden estaba esperando cotización y ya ningún ítem quedó sin
            // precio, se destraba sola: no hay nada que cotizar. Pasa cuando el
            // vendedor le pone el precio él mismo desde editar.
            if ($orden->estado === 'pendiente_cotizacion') {
                $orden->refresh()->load('items');
                $faltaPrecio = $orden->items->contains(
                    fn ($i) => $i->esperaCotizacion()
                );
                if (! $faltaPrecio) {
                    $updateOrden['estado'] = 'pendiente_anticipo';
                    $cambios[] = [
                        'campo' => 'estado', 'label' => 'Estado de la orden',
                        'antes' => 'pendiente_cotizacion', 'despues' => 'pendiente_anticipo',
                    ];
                    $cerrarConsultas = true;
                }
            }

            if (! empty($updateOrden)) {
                // La tienda de la orden es de donde sale lo que tiene apartado,
                // así que cambiarla hay que llevárselo. Va ANTES del update
                // para saber todavía de qué tienda venía.
                if (array_key_exists('tienda_id', $updateOrden) && ! $soloLaVenta) {
                    self::mudarReservas($orden, (int) $updateOrden['tienda_id'], $usuario);
                }

                $orden->update($updateOrden);

                // Pasarse a una tienda de la otra zona (Pereira ↔ Armenia) le
                // da el número que sigue allá y corre los de la zona vieja
                // (usuario, 2026-11-30; ver NumeracionOrdenes::alCambiarDeZona).
                if (array_key_exists('tienda_id', $updateOrden)
                    && ($renumerada = NumeracionOrdenes::alCambiarDeZona($orden, $usuario))) {
                    $cambios[] = $renumerada['cambio'];
                }
            }

            $tocoAsignacion = collect(['vendedor_id', 'tienda_id', 'covendedor_id', 'es_compartida', 'tienda_abonada_id'])
                ->contains(fn ($c) => array_key_exists($c, $updateOrden));
            if (($reasignando || $ajustandoAbono) && $tocoAsignacion) {
                Comision::where('orden_id', $orden->id)->delete();
                ComisionController::crearParaOrden($orden->fresh());
            } elseif (array_key_exists('valor_total', $updateOrden) || array_key_exists('canal', $updateOrden)) {
                // Si cambió el precio, la comisión tiene que seguirlo. Antes se
                // quedaba con el valor del día que se creó la orden y no había
                // forma de corregirla, ni siquiera desde "Recalcular". Y si
                // cambió el canal, la tienda a la que se le cuenta también.
                ComisionController::sincronizarValorOrden($orden->fresh());
            }

            // Al salir de "esperando precio" la orden se vuelve una venta de
            // verdad, y ahí es cuando toma el consecutivo y nace la comisión —
            // igual que en confirmarCotizacion. Sin esto quedaba sin número.
            if (! empty($cerrarConsultas)) {
                $ordenParaNumerar = $orden->fresh();
                if (! $ordenParaNumerar->numero_orden && ! $ordenParaNumerar->serie) {
                    $ordenParaNumerar->nacerComoVentaHoy();
                    self::asignarNumeroOrden($ordenParaNumerar);
                    ComisionController::crearParaOrden($ordenParaNumerar->fresh());
                }
            }

            // Ya no hay nada que cotizar: se le quita de la lista al supervisor
            // en vez de dejarle una consulta viva que nadie va a responder.
            if (! empty($cerrarConsultas)) {
                \App\Models\ConsultaCosto::where('orden_id', $orden->id)
                    ->where('estado', 'pendiente')
                    ->each(function ($consulta) use ($orden, $usuario) {
                        $consulta->update(['estado' => 'respondida', 'respondido_at' => now()]);
                        NotificacionService::crear(
                            'consulta_costo_respondida',
                            'Ya no hace falta cotizar',
                            "{$usuario->nombre} le puso el precio a la orden {$orden->referencia}. La consulta de costo ya no aplica.",
                            ['consulta_id' => $consulta->id, 'orden_id' => $orden->id],
                            $consulta->asignado_a_id,
                        );
                    });
            }

            if (! empty($cambios)) {
                \App\Models\OrdenEdicion::create([
                    'orden_id'   => $orden->id,
                    'usuario_id' => $usuario->id,
                    'cambios'    => $cambios,
                ]);
            }

            // La tela apartada sigue a los ítems: otra tela, otra cantidad, un
            // ítem nuevo para fabricar. Sin estricto: una edición no se cae
            // porque falten metros, se aparta igual y en Telas se ve que falta.
            ConsumoTelas::sincronizarOrden($orden->fresh(), estricto: false);

            // Se marcó "lo recoge en la tienda" y ahora lleva algo que se
            // fabrica: eso sale del taller y lo lleva el camión, así que la
            // marca se apaga (si no, la orden nunca entraría a la cola).
            $recien = $orden->fresh(['items.producto:id,nombre']);
            if ($recien->recoge_en_tienda && $recien->items->contains(fn ($i) =>
                    ! $i->devuelto_en && $i->pendienteEntregar() > 0 && $i->pasaPorElTaller())) {
                $recien->update(['recoge_en_tienda' => false]);
                if (\App\Support\Esquema::tabla('orden_mensajes')) {
                    OrdenMensaje::delSistema([
                        'orden_id'   => $orden->id,
                        'usuario_id' => $usuario->id,
                        'mensaje'    => 'Ya no la recoge en la tienda: ahora lleva algo que se fabrica y lo lleva el camión.',
                    ]);
                }
            }
        });

        $ordenFresh = Orden::with([
            'cliente',
            'vendedor:id,nombre,independiente',
            'tienda:id,nombre',
            'covendedor:id,nombre',
            'tiendaAbonada:id,nombre',
            'items.producto:id,nombre,categoria,precio_base,personalizable,foto_url,medidas,material',
            'items.variante', 'items.comboConfig.tipo', 'items.comboConfig.opcion',
            'items.tiendaOrigen:id,nombre',
            'items.produccion',
            'pagos',
            'ediciones.usuario:id,nombre',
        ])->find($id);

        $ordenFresh->total_pagado    = $ordenFresh->totalPagado();
        $ordenFresh->saldo_pendiente = $ordenFresh->saldoPendiente();

        if (! empty($cambios)) {
            NotificacionService::crear(
                'orden_editada',
                'Orden editada',
                "Orden {$orden->referencia} ({$ordenFresh->cliente->nombre}) fue editada por {$usuario->nombre}",
                ['orden_id' => $orden->id],
            );

            // Si la edición tocó plata (precios, cantidades, descuento o total),
            // facturación necesita saberlo aparte: el aviso de arriba no dice
            // qué cambió y se pierde entre las ediciones de dirección o notas.
            \App\Services\AvisoFacturacion::cambioDeDinero(
                $ordenFresh,
                $usuario,
                $cambios,
                'edición de la orden',
            );

            // El taller trabaja con las medidas del día que arrancó: si le
            // cambian la tela o el tamaño y nadie se lo dice, sigue armando lo
            // viejo. Solo para órdenes que tenga en producción ahora mismo.
            \App\Services\AvisoProduccion::ordenEditada($ordenFresh, $usuario, $cambios);

            // Con la bonificación ya pagada: si la orden bajó, lo cobrado de
            // más se descuenta solo del próximo pago (BonificacionCobradaDeMas);
            // si subió, la diferencia se paga aparte (sincronizarValorOrden,
            // usuario, 2026-11-19). Que quien corrigió el precio sepa cuál pasó.
            $cambioValor = collect($cambios)->firstWhere('campo', 'valor_total');
            if ($cambioValor) {
                $pagadas = Comision::where('orden_id', $orden->id)->where('estado', 'pagada')
                    ->with('vendedor:id,nombre')->get();
                if ($pagadas->isNotEmpty()) {
                    $quienes = $pagadas->pluck('vendedor.nombre')->filter()->unique()->join(', ', ' y ');
                    $bajo = (float) ($cambioValor['despues'] ?? 0) < (float) ($cambioValor['antes'] ?? 0);
                    $ordenFresh->aviso_comisiones = "La bonificación de {$quienes} ya estaba pagada"
                        . ($bajo
                            ? ': lo que se cobró de más se descuenta solo del próximo pago.'
                            : ': la diferencia de lo que subió se paga aparte, en el próximo pago.');
                }
            }

            // La marca del IVA con la bonificación de quien la vendió ya pagada:
            // al independiente, Listas le saca sola la diferencia si sube; a
            // nadie se le descuenta solo si baja, y en una tienda lo pagado se
            // queda como se pagó. Que el super admin lo sepa.
            if (collect($cambios)->contains('campo', 'sin_descontar_iva')) {
                $pagada = Comision::where('orden_id', $orden->id)->where('estado', 'pagada')
                    ->where('vendedor_id', $orden->vendedor_id)->exists();
                if ($pagada) {
                    $quien = $ordenFresh->vendedor?->nombre ?? 'quien la vendió';
                    $ordenFresh->aviso_comisiones = "La bonificación de {$quien} por esta FV2 ya estaba pagada: "
                        . ($ordenFresh->sin_descontar_iva && $ordenFresh->vendedor?->independiente
                            ? 'la diferencia sale en su próximo pago (Bonificaciones → Listas).'
                            : 'lo pagado no cambia; si hay que ajustarlo, se hace a mano en la liquidación.');
                }
            }
        }

        return response()->json($ordenFresh);
    }

    /**
     * GET /api/ordenes/{id}/para-continuar
     *
     * Un borrador con todo lo que la pantalla de "Nueva orden" necesita para
     * seguirlo donde quedó: el cliente completo, los ítems con su producto,
     * cuánto hay libre hoy de cada uno en la tienda de donde sale, y si ya
     * tiene una consulta de costo pendiente (para no pedir otra).
     */
    public function paraContinuar(Request $request, int $id)
    {
        // Con el juego (piezas y precio de pieza): sin eso, pasar a piezas
        // sueltas al seguir el borrador repartía el precio del juego en vez de
        // usar el de la pieza.
        $colsProducto = 'id,nombre,categoria,foto_url,precio_base,personalizable,es_tapizado'
            . (Esquema::columna('productos', 'precio_pieza') && Esquema::columna('productos', 'piezas_por_juego') ? ',precio_pieza,piezas_por_juego' : '');
        $orden = Orden::with([
            'cliente',
            'items.producto:' . $colsProducto,
            'items.tiendaOrigen:id,nombre',
        ])->findOrFail($id);

        // Una cotización abierta también se sigue aquí: es como se pasa a orden
        // (Nueva orden la carga y la crea con todo lo de una venta).
        $esCotizacion = $orden->estado === 'cotizacion';
        if ($esCotizacion) {
            if (in_array($orden->cotizacion_estado, ['convertida', 'perdida'], true)) {
                return response()->json([
                    'message' => $orden->cotizacion_estado === 'perdida'
                        ? 'Esta cotización está marcada como perdida. Ábrela otra vez para pasarla a orden.'
                        : 'Esta cotización ya se convirtió en orden.',
                ], 422);
            }
            $u = $request->user();
            if (! ($u->rol === 'supervisor' || (bool) ($u->facturacion ?? false) || (int) $orden->vendedor_id === (int) $u->id)) {
                return response()->json(['message' => 'No tienes permiso para convertir esta cotización.'], 403);
            }
        } elseif ($orden->estado !== 'borrador') {
            return response()->json(['message' => 'Esta orden ya no es un borrador.', 'orden_id' => $orden->id], 422);
        } elseif (! $orden->laPuedeEditar($request->user())) {
            return response()->json(['message' => 'No tienes permiso para seguir este borrador.'], 403);
        }
        $orden->setAttribute('es_cotizacion', $esCotizacion);

        foreach ($orden->items as $item) {
            $item->stock_libre = $this->stockLibreDe($item, $orden);
        }

        $orden->consulta_pendiente = \App\Models\ConsultaCosto::where('orden_id', $orden->id)
            ->where('estado', 'pendiente')->exists();

        // El anexo que se firmó al guardar el borrador sigue valiendo.
        $orden->anexo_firmado = \App\Models\AnexoGarantia::hayTabla()
            ? \App\Models\AnexoGarantia::where('orden_id', $orden->id)
                ->where('estado', 'firmado')->latest('id')
                ->first(['id', 'modo', 'estado', 'resumen_hash', 'firma_url', 'nombre_firmante', 'documento_firmante', 'firmado_at',
                    // Si trae la declaración de diseños especiales.
                    ...(\App\Support\DeclaracionEspeciales::hayColumnas() ? ['especiales_hash'] : [])])
            : null;
        if ($orden->anexo_firmado) {
            $orden->anexo_firmado->setAttribute('declaracion', ! empty($orden->anexo_firmado->especiales_hash));
        }

        return response()->json($orden);
    }

    /**
     * Las promociones que la pantalla dice haber aplicado, si son de verdad
     * de esta tienda. No se mira la fecha: una orden que se empezó a las
     * 11:50 p. m. del último día sale con el precio que se le dio al cliente.
     */
    public static function promocionesDeLaVenta(array $items, int $tiendaId)
    {
        if (! Esquema::columna('orden_items', 'promocion_id')) return null;
        $ids = collect($items)->pluck('promocion_id')->filter()->map(fn ($id) => (int) $id)->unique();
        if ($ids->isEmpty()) return collect();
        $con = Esquema::columna('promociones', 'tienda_origen_id') ? ['objetivos', 'tiendaOrigen:id,nombre'] : ['objetivos'];
        return \App\Models\Promocion::whereIn('id', $ids)->enTienda($tiendaId)->with($con)->get()->keyBy('id');
    }

    /**
     * ['promocion_id' => …] para el ítem: la que mandó la pantalla si es de ese
     * producto, o null (así un borrador que la tenía y ya no, la suelta).
     * [] si la columna no existe todavía.
     */
    public static function promocionDelItem($promos, array $itemData, $varianteId, $comboConfigId): array
    {
        if ($promos === null) return [];
        $promo = $promos->get((int) ($itemData['promocion_id'] ?? 0));
        $vale = $promo && ! empty($itemData['producto_id'])
            && $promo->leAplicaA((int) $itemData['producto_id'], $comboConfigId ? (int) $comboConfigId : null, $varianteId ? (int) $varianteId : null);
        return ['promocion_id' => $vale ? $promo->id : null];
    }

    /**
     * ¿A qué aplica cada promoción de la venta? (migración
     * promociones_a_que_aplican). La pantalla ya lo respeta al calcular, pero el
     * precio que manda viene rebajado: si una línea trae una promoción que no le
     * toca —"solo existencia" en algo que se manda a fabricar, la pieza de
     * Unicentro saliendo de El Edén, o ya no queda cupo— no se guarda en
     * silencio sin ella, se frena con un 422 que dice por qué.
     *
     * $cuentaCupo: la venta aparta (no es borrador ni cotización). Las de cupo
     * se bloquean mientras se cuenta: si dos venden la última pieza a la vez,
     * solo una pasa. $ordenId: la orden que se está guardando, que no se cuenta
     * dos veces (un borrador que se confirma ya tiene sus líneas).
     */
    public static function validarPromocionesDeLaVenta($promos, array $items, int $tiendaVentaId, bool $cuentaCupo, ?int $ordenId = null): void
    {
        if (! $promos || $promos->isEmpty() || ! Esquema::columna('promociones', 'aplica_a')) return;

        $pedido = [];   // promocion_id => unidades que lleva esta venta
        foreach ($items as $it) {
            $promo = $promos->get((int) ($it['promocion_id'] ?? 0));
            if (! $promo || empty($it['producto_id'])) continue;
            $config   = $it['combo_config_id'] ?? null;
            $variante = $it['variante_id'] ?? null;
            if (! $promo->leAplicaA((int) $it['producto_id'], $config ? (int) $config : null, $variante ? (int) $variante : null)) continue;

            // Lo personalizado (y lo que se manda a fabricar) no sale de stock.
            $esFabricar = (bool) ($it['es_personalizado'] ?? false);
            $origen     = (int) ($it['tienda_origen_id'] ?? $tiendaVentaId);
            if ($error = $promo->porQueNoAplica($esFabricar, $origen)) abort(422, $error);

            $pedido[$promo->id] = ($pedido[$promo->id] ?? 0) + max(1, (int) ($it['cantidad'] ?? 1));
        }

        if (! $cuentaCupo || ! $pedido) return;
        $conCupo = \App\Models\Promocion::whereIn('id', array_keys($pedido))->whereNotNull('cupo')->lockForUpdate()->get();
        foreach ($conCupo as $promo) {
            $queda = $promo->cupoRestante($ordenId);
            if ($pedido[$promo->id] > $queda) {
                $nombre = $promo->nombre ? "\"{$promo->nombre}\"" : 'de esta pieza';
                abort(422, $queda > 0
                    ? "La promoción {$nombre} ya solo alcanza para {$queda} unidad(es) y la venta lleva {$pedido[$promo->id]}."
                    : "La promoción {$nombre} ya se agotó: la pieza se vendió. Quítala de la línea.");
            }
        }
    }

    /** Cuánto hay libre hoy de un ítem de catálogo en la tienda de donde sale. */
    private function stockLibreDe(OrdenItem $item, Orden $orden): ?int
    {
        if (! $item->producto_id || $item->es_personalizado || $item->producto_unico) return null;

        $tienda = $item->tienda_origen_id ?? $orden->tienda_id;
        if ($item->variante_id && $item->combo_config_id) {
            $inv = InventarioVarianteCombinacion::where('variante_id', $item->variante_id)
                ->where('config_id', $item->combo_config_id)->where('tienda_id', $tienda)->first();
        } elseif ($item->variante_id) {
            $inv = InventarioVariante::where('variante_id', $item->variante_id)->where('tienda_id', $tienda)->first();
        } else {
            $inv = Inventario::where('producto_id', $item->producto_id)->where('tienda_id', $tienda)->first();
        }

        return $inv ? (int) ($inv->cantidad_disponible - $inv->cantidad_reservada) : 0;
    }

    /**
     * POST /api/ordenes/{id}/completar-borrador
     *
     * Completa una orden en estado borrador: registra la firma del cliente,
     * el anticipo y la transiciona a pendiente_anticipo o pendiente_cotizacion.
     */
    public function completarBorrador(Request $request, int $id)
    {
        $orden = Orden::with('items.produccion')->findOrFail($id);

        if ($orden->estado !== 'borrador') {
            return response()->json(['message' => 'La orden no está en borrador.'], 422);
        }

        $usuario = $request->user();
        // El covendedor también la puede completar: la venta es de los dos.
        if (! $orden->laPuedeEditar($usuario)) {
            return response()->json(['message' => 'No tienes permiso para completar esta orden.'], 403);
        }

        // En una restauración el anexo es opcional (Orden::esSoloRestauracion).
        $esPresencial = $orden->canal === 'fisica' && ! $orden->esSoloRestauracion();

        $data = $request->validate([
            'firma_url'           => 'required|string|max:500',
            'anticipo_monto'              => 'required|numeric|min:0',
            'anticipo_metodo'             => 'nullable|in:efectivo,transferencia,tarjeta,addi,otro',
            'anticipo_referencia'         => 'nullable|string|max:100',
            'anticipo_pagos'              => 'nullable|array|min:1',
            'anticipo_pagos.*.monto'      => 'required_with:anticipo_pagos|numeric|min:0.01',
            'anticipo_pagos.*.metodo'     => 'required_with:anticipo_pagos|in:efectivo,transferencia,tarjeta,addi,otro',
            'anticipo_pagos.*.referencia' => 'nullable|string|max:100',
            'notas'                       => 'nullable|string|max:1000',
            'factura_foto_url'    => 'required_without:factura_fotos|nullable|string|max:500',
            'factura_fotos'       => 'nullable|array|max:10',
            'factura_fotos.*'     => 'string|max:500',
            'anexo_foto_url'      => ($esPresencial ? 'required' : 'nullable') . '|string|max:500',
            'declaracion_foto_url' => 'nullable|string|max:500',
            'departamento_envio'  => 'required|string|max:100',
            'ciudad_envio'        => 'required|string|max:100',
            'direccion_envio'     => 'required|string|max:300',

            // Especificaciones que faltaban al guardar el borrador. Se pueden
            // enviar aquí para no obligar a pasar por el modal de edición.
            'especificaciones'                => 'nullable|array',
            'especificaciones.*.item_id'      => 'required_with:especificaciones|integer|exists:orden_items,id',
            'especificaciones.*.specs'        => 'nullable|array',
            'especificaciones.*.notas'        => 'nullable|string|max:1000',

            // Se deciden aquí porque es aquí donde surten efecto: unas líneas
            // más abajo se gasta el consecutivo y nace la comisión. Si el
            // vendedor no las marcó al guardar el borrador, este es el último
            // momento para hacerlo — después, el número ya está quemado.
            'es_fv2'         => 'nullable|boolean',
            'fv2_sin_iva'    => 'nullable|boolean',
            'motivo_serie'   => 'nullable|string|max:300',
            'es_compartida'  => 'nullable|boolean',
            'covendedor_id'  => 'nullable|exists:usuarios,id',
        ]);

        // Una venta compartida sin con quién no es compartida.
        if ($request->boolean('es_compartida') && ! ($data['covendedor_id'] ?? null)) {
            return response()->json([
                'message' => 'Elige con quién se comparte la venta.',
            ], 422);
        }
        if (($data['covendedor_id'] ?? null) == $orden->vendedor_id) {
            return response()->json([
                'message' => 'El co-vendedor no puede ser el mismo vendedor de la orden.',
            ], 422);
        }
        if ($request->boolean('es_compartida') && (int) $data['covendedor_id'] !== (int) $orden->covendedor_id
            && ($error = self::porQueNoSeComparteCon((int) $data['covendedor_id']))) {
            return response()->json(['message' => $error], 422);
        }

        // Guardar lo que llegue antes de validar, para que la comprobación mire
        // el estado final del ítem y no el que tenía al abrir el modal.
        foreach ($data['especificaciones'] ?? [] as $esp) {
            $item = $orden->items->firstWhere('id', $esp['item_id']);
            if (! $item) continue;

            $specs = array_filter($esp['specs'] ?? [], fn($v) => $v !== null && $v !== '');
            if (! empty($esp['notas'])) $specs['notas'] = $esp['notas'];

            if (! empty($specs)) {
                $item->update([
                    'specs_personalizacion' => array_merge($item->specs_personalizacion ?? [], $specs),
                ]);
            }
        }
        $orden->load('items.produccion');

        // Declaración de diseños especiales: donde se pide el anexo, también.
        if ($esPresencial && ($falta = \App\Support\DeclaracionEspeciales::faltaEnOrden($orden, $data['declaracion_foto_url'] ?? null))) {
            return response()->json([
                'message' => $falta,
                'errors'  => ['declaracion_foto_url' => [$falta]],
            ], 422);
        }

        // Un personalizado sin especificaciones no se puede fabricar: al
        // completar el borrador se crean las órdenes de producción, y el ebanista
        // recibiría un mueble del que no sabe medidas ni acabado.
        $sinEspecificar = $orden->items
            ->filter(fn($i) => $i->vaAlTaller())
            ->filter(fn($i) => empty(array_filter(
                $i->specs_personalizacion ?? [],
                fn($v) => $v !== null && $v !== '' && $v !== []
            )))
            ->map(fn($i) => [
                'item_id' => $i->id,
                'nombre'  => $i->producto->nombre ?? $i->nombre_custom ?? 'Producto personalizado',
            ])
            ->values();

        if ($sinEspecificar->isNotEmpty()) {
            return response()->json([
                'message' => $sinEspecificar->count() === 1
                    ? 'Falta especificar "' . $sinEspecificar[0]['nombre'] . '": sin medidas ni acabado no se puede fabricar.'
                    : $sinEspecificar->count() . ' productos personalizados no tienen especificaciones. Sin eso no se pueden fabricar.',
                'items_sin_especificar' => $sinEspecificar,
            ], 422);
        }

        $tieneItemsCotizacion = $orden->items->contains(
            fn($i) => $i->esperaCotizacion()
        );

        // No se fuerza un mínimo — el vendedor puede poner cualquier monto ≥ 0

        DB::transaction(function () use ($orden, $data, $tieneItemsCotizacion, $usuario, $request) {
            $nuevoEstado = $tieneItemsCotizacion ? 'pendiente_cotizacion' : 'pendiente_anticipo';

            // Solo se tocan si vienen en la petición: un borrador que ya se
            // guardó como FV2 o compartido no debe perderlo porque el modal
            // no mandara el campo.
            $extra = [];
            if ($request->has('es_fv2')) {
                $esFv2 = $request->boolean('es_fv2');
                $extra['serie']        = $esFv2 ? Orden::SERIE_FV2 : null;
                $extra['motivo_serie'] = $esFv2 ? ($data['motivo_serie'] ?? null) : null;
                // Lo cambia solo quien tiene el permiso; si no, se queda como
                // se guardó el borrador (mientras siga siendo FV2).
                $sinIva = $esFv2 && (
                    $usuario->puede_fv2_sin_iva && $request->has('fv2_sin_iva')
                        ? $request->boolean('fv2_sin_iva')
                        : (bool) $orden->sin_descontar_iva
                );
                if ($sinIva !== (bool) $orden->sin_descontar_iva) {
                    $extra['sin_descontar_iva'] = $sinIva;
                }
            }
            if ($request->has('es_compartida')) {
                $comp = $request->boolean('es_compartida');
                $extra['es_compartida'] = $comp;
                $extra['covendedor_id'] = $comp ? ($data['covendedor_id'] ?? null) : null;
            }

            $orden->update([
                'estado'             => $nuevoEstado,
                // La venta nace ahora, no el día que se abrió el borrador: es
                // esta fecha la que la pone de primera en la lista.
                'confirmada_en'      => now(),
                'firma_url'          => $data['firma_url']          ?? $orden->firma_url,
                'notas'              => $data['notas']              ?? $orden->notas,
                'factura_foto_url'   => ($data['factura_fotos'][0] ?? null) ?: ($data['factura_foto_url'] ?? $orden->factura_foto_url),
                'factura_fotos'      => ! empty($data['factura_fotos'])
                    ? array_values(array_filter($data['factura_fotos']))
                    : (! empty($data['factura_foto_url']) ? [$data['factura_foto_url']] : $orden->factura_fotos),
                'anexo_foto_url'     => $data['anexo_foto_url']     ?? $orden->anexo_foto_url,
                ...(! empty($data['declaracion_foto_url']) ? ['declaracion_foto_url' => $data['declaracion_foto_url']] : []),
                'departamento_envio' => $data['departamento_envio'] ?? $orden->departamento_envio,
                'ciudad_envio'       => $data['ciudad_envio']       ?? $orden->ciudad_envio,
                'direccion_envio'    => $data['direccion_envio']    ?? $orden->direccion_envio,
                ...$extra,
            ]);

            // Al completarlo pasa a ser una venta como cualquier otra, así que
            // la fecha prometida al cliente entra igual que en una orden nueva.
            $fechaBorrador = $orden->fresh()->fecha_sugerida_vendedor?->toDateString();

            if ($fechaBorrador) {
                $orden->items()->whereNull('fecha_entrega_prom')
                    ->update(['fecha_entrega_prom' => $fechaBorrador]);
            }

            // Crear registros de producción para lo que va al taller: los
            // personalizados y el de stock al que se le cambia la tela. El
            // mueble único queda fuera: ya está hecho, y darle producción al
            // completar el borrador sería meterlo al taller por la puerta de
            // atrás.
            foreach ($orden->items->filter(fn ($i) => $i->vaAlTaller()) as $item) {
                if (! $item->produccion) {
                    Produccion::create([
                        'orden_item_id'    => $item->id,
                        'fecha_inicio'     => \App\Services\RangoFechas::hoyTexto(),
                        'fecha_compromiso' => $fechaBorrador,
                        'estado'           => 'pendiente',
                    ]);
                }
            }

            // Reservar el stock de los ítems de catálogo — AHORA, no cuando se
            // guardó el borrador. Un borrador no reservaba nada; al confirmarse
            // pasa a ser una venta y aparta su mercancía como cualquier orden
            // nueva. (La entrega inmediata se maneja más abajo: reserva aquí y
            // la entrega de mostrador la suelta al descontar, neto correcto.)
            foreach ($orden->items->where('es_personalizado', false)->where('producto_unico', false)->where('es_restauracion', false) as $item) {
                if (! $item->producto_id) continue;
                $origenId = $item->tienda_origen_id ?? $orden->tienda_id;

                if ($item->variante_id) {
                    InventarioVariante::where('variante_id', $item->variante_id)->where('tienda_id', $origenId)
                        ->increment('cantidad_reservada', $item->cantidad);
                    if ($item->combo_config_id) {
                        InventarioVarianteCombinacion::where('variante_id', $item->variante_id)
                            ->where('config_id', $item->combo_config_id)->where('tienda_id', $origenId)
                            ->increment('cantidad_reservada', $item->cantidad);
                    }
                }
                Inventario::where('producto_id', $item->producto_id)->where('tienda_id', $origenId)
                    ->increment('cantidad_reservada', $item->cantidad);

                InventarioMovimiento::create([
                    'producto_id' => $item->producto_id,
                    'tienda_id'   => $origenId,
                    'variante_id' => $item->variante_id,
                    'tipo'        => 'reserva',
                    'cantidad'    => $item->cantidad,
                    'motivo'      => "Orden #{$orden->id} (borrador confirmado)",
                    'usuario_id'  => $usuario->id,
                ]);
            }

            // Y la tela de lo que va al taller, por la misma razón: el
            // borrador no la apartó, la venta sí.
            ConsumoTelas::sincronizarOrden($orden);

            if (($data['anticipo_monto'] ?? 0) > 0) {
                if (!empty($data['anticipo_pagos'])) {
                    foreach ($data['anticipo_pagos'] as $p) {
                        if (($p['monto'] ?? 0) > 0) {
                            $orden->pagos()->create(['vendedor_id' => $usuario->id, 'tipo' => 'anticipo', 'monto' => $p['monto'], 'metodo' => $p['metodo'], 'referencia' => $p['referencia'] ?? null]);
                        }
                    }
                } else {
                    $orden->pagos()->create(['vendedor_id' => $usuario->id, 'tipo' => 'anticipo', 'monto' => $data['anticipo_monto'], 'metodo' => $data['anticipo_metodo'] ?? 'efectivo', 'referencia' => $data['anticipo_referencia'] ?? null]);
                }
            }
        });

        $ordenFresh = $orden->fresh()->load([
            'cliente:id,nombre,cedula,telefono',
            'vendedor:id,nombre,independiente',
            'tienda:id,nombre',
            'items.producto:id,nombre,categoria,foto_url',
            'items.variante', 'items.comboConfig.tipo', 'items.comboConfig.opcion',
            'items.tiendaOrigen:id,nombre',
            'items.produccion',
            'pagos',
        ]);

        $ordenFresh->total_pagado    = $ordenFresh->totalPagado();
        $ordenFresh->saldo_pendiente = $ordenFresh->saldoPendiente();

        // El consecutivo se gasta al confirmar el borrador, salvo que quede
        // esperando el precio del taller: ahí todavía puede no cerrarse, y el
        // número se asigna cuando el cliente acepte (confirmarCotizacion).
        if ($ordenFresh->estado !== 'pendiente_cotizacion') {
            // El borrador pudo abrirse otro día (u otro mes): la venta es de hoy.
            $orden->nacerComoVentaHoy();
            $ordenFresh->created_at = $orden->created_at;
            self::asignarNumeroOrden($orden);
            $ordenFresh->numero_orden = $orden->numero_orden;
            ComisionController::crearParaOrden($orden);
        }

        // Lo que el vendedor marcó como "se lo lleva ahora" al armar el
        // borrador (o la marca vieja de toda la orden) sale hoy: se registra
        // como una entrega de mostrador. Lo que hay que fabricar sigue su
        // camino; ya no se descarta la marca por eso.
        if ($ordenFresh->estado === 'pendiente_anticipo') {
            if ($orden->entrega_inmediata) {
                $orden->items()->where('es_personalizado', false)->where('retapizar', false)->whereNotNull('producto_id')
                    ->update(['llevar_ahora' => true]);
                $orden->items()->where('producto_unico', true)->update(['llevar_ahora' => true]);
            }

            if ($this->entregarLoQueSeLleva($orden->fresh('items.produccion'), $usuario)) {
                $ordenFresh = $orden->fresh(['items.producto:id,nombre', 'items.produccion', 'pagos', 'cliente:id,nombre', 'tienda:id,nombre']);
                $ordenFresh->total_pagado    = $ordenFresh->totalPagado();
                $ordenFresh->saldo_pendiente = $ordenFresh->saldoPendiente();
                $ordenFresh->entrega         = $ordenFresh->resumenEntrega();
            }
        }

        // Notify supervisors of the now-confirmed order
        $supervisores = Usuario::where('rol', 'supervisor')
            ->where('activo', true)
            ->where('id', '!=', $usuario->id)
            ->get();

        $tieneItemsCotizPendiente = $ordenFresh->items->contains(
            fn($i) => $i->esperaCotizacion()
        );

        foreach ($supervisores as $sup) {
            NotificacionService::crear(
                'venta_nueva',
                'Nueva venta registrada',
                "Orden {$orden->referencia} — {$ordenFresh->cliente->nombre} · $" . number_format($orden->valor_total, 0, ',', '.') . " COP",
                ['orden_id' => $orden->id, 'tienda_id' => (int) $orden->tienda_id, 'valor_total' => $orden->valor_total],
                $sup->id,
            );

            if ($sup->notif_asignar_fecha && ! $tieneItemsCotizPendiente) {
                NotificacionService::crear(
                    'asignar_fecha',
                    'Asignar fecha de entrega',
                    "Orden {$orden->referencia} de {$ordenFresh->cliente->nombre} necesita fecha de entrega",
                    ['orden_id' => $orden->id],
                    $sup->id,
                );
            }
        }

        // Notificar a facturadores del anticipo si se registró uno
        $anticipo = $ordenFresh->pagos->where('tipo', 'anticipo')->first();
        if ($anticipo) {
            $facturadores = Usuario::where('facturacion', true)
                ->where('activo', true)
                ->where('id', '!=', $usuario->id)
                ->get();
            $montoFormateado = '$ ' . number_format($anticipo->monto, 0, ',', '.');
            foreach ($facturadores as $facturador) {
                NotificacionService::crear(
                    tipo:      'abono_registrado',
                    titulo:    'Pago registrado – Orden #' . ($orden->numero_orden ?? $orden->id),
                    mensaje:   "{$usuario->nombre} confirmó un anticipo de {$montoFormateado} en la orden de {$ordenFresh->cliente->nombre}.",
                    datos:     ['orden_id' => $orden->id],
                    usuarioId: $facturador->id,
                );
            }
        }

        return response()->json($ordenFresh);
    }

    /**
     * PATCH /api/ordenes/{id}/estado
     *
     * Transiciones que afectan inventario:
     *   → entregado : descuenta cantidad_disponible y libera cantidad_reservada
     *   → cancelado : solo libera cantidad_reservada
     */
    /**
     * PATCH /api/ordenes/{id}/revertir-entrega
     *
     * Deshace una entrega marcada por error y devuelve el producto al
     * inventario. Es la salida para cuando el vendedor puso "se lo lleva" sin
     * que el cliente se lo llevara, o el supervisor la cerró equivocado.
     *
     * No sirve para las que entregó un conductor: esas tienen acta firmada,
     * fotos y quién recibió. Deshacer eso a mano dejaría el acta contradiciendo
     * al sistema, así que se manda a Despacho.
     */
    /**
     * POST /api/ordenes/{id}/cambiar-producto
     *
     * El cliente devuelve algo que ya se le entregó y lo cambia por otra cosa.
     *
     * La señora recibió la mesa, a los dos días la devolvió y quiere otra que
     * cuesta más. Como ya pagó la primera, esa plata se le abona: no vuelve a
     * pagar desde cero, solo la diferencia. Hasta ahora no había por dónde —una
     * orden entregada no se puede editar— y tocaba abrir otra orden a mano,
     * dejando la plata pagada colgando en la vieja.
     *
     * Antes aquí solo se DEVOLVÍA y el producto nuevo se agregaba después con
     * Editar. Ahora el reemplazo puede ir de una vez (`reemplazo`): de
     * catálogo apartado en una tienda, de catálogo para fabricar, o un diseño
     * especial. Sin `reemplazo` se comporta como antes —a veces hay que
     * cotizarlo primero—. La cuenta completa está en `CambioDeProducto`.
     */
    public function cambiarProducto(Request $request, int $id)
    {
        $usuario = $request->user();

        if ($usuario->rol !== 'supervisor') {
            return response()->json(['message' => 'Solo un supervisor puede cambiar un producto entregado: mueve el valor de la venta.'], 403);
        }

        $data = $request->validate([
            'orden_item_id' => 'required|integer|exists:orden_items,id',
            // Cuántas devuelve (de 4 sillas, 1). Sin decirlo, todas las que
            // tiene en la casa.
            'cantidad'      => 'nullable|integer|min:1',
            'motivo'        => 'required|string|min:3|max:1000',
            'foto_url'      => 'nullable|string|max:500',
            'fecha'         => 'nullable|date',
            // Lo devuelto vuelve al inventario salvo que llegue dañado: ahí es
            // merma y ponerlo a la venta otra vez sería vender un producto roto.
            'vuelve_al_stock'    => 'boolean',
            'tienda_devuelto_id' => 'nullable|integer|exists:tiendas,id',
            // Lo nuevo: a dónde va lo devuelto (una tienda, la fábrica o
            // merma) y si ya está aquí o se recoge después. La orden cambia
            // igual de una; lo que se programa es la recogida.
            'devuelto'                => 'nullable|array',
            'devuelto.destino'        => 'required_with:devuelto|in:tienda,merma',
            'devuelto.tienda_id'      => 'nullable|integer',
            'devuelto.recogida'       => 'required_with:devuelto|in:ya,programada,con_entrega',
            'devuelto.fecha_recogida' => 'nullable|date',

            'reemplazo'                    => 'nullable|array',
            'reemplazo.tipo'               => 'required_with:reemplazo|in:catalogo,diseno_especial',
            'reemplazo.cantidad'           => 'required_with:reemplazo|integer|min:1|max:999',
            // El precio lo pone el supervisor (por defecto el de lista, que
            // pone la pantalla). Si pasa del anterior, la venta sube.
            'reemplazo.precio_unitario'    => 'required_with:reemplazo|numeric|min:0',
            'reemplazo.fecha_entrega_prom' => 'nullable|date',
            'reemplazo.producto_id'        => 'required_if:reemplazo.tipo,catalogo|nullable|integer',
            'reemplazo.variante_id'        => 'nullable|integer',
            'reemplazo.combo_config_id'    => 'nullable|integer',
            'reemplazo.tienda_id'          => 'nullable|integer',
            'reemplazo.fabricar'           => 'boolean',
            'reemplazo.notas'              => 'nullable|string|max:1000',
            'reemplazo.nombre'             => 'required_if:reemplazo.tipo,diseno_especial|nullable|string|max:150',
            'reemplazo.categoria'          => 'nullable|string|max:100',
            'reemplazo.detalles'           => 'nullable|string|max:3000',
            'reemplazo.madera'             => 'nullable|string|max:200',
            'reemplazo.tela'               => 'nullable|string|max:200',
            'reemplazo.ancho'              => 'nullable|string|max:60',
            'reemplazo.largo'              => 'nullable|string|max:60',
            'reemplazo.alto'               => 'nullable|string|max:60',
            'reemplazo.boceto_urls'        => 'nullable|array|max:8',
            'reemplazo.boceto_urls.*'      => 'string|max:500',
        ], [
            'motivo.required'                 => 'Escribe por qué lo devuelve.',
            'reemplazo.producto_id.required_if' => 'Escoge el producto nuevo.',
            'reemplazo.nombre.required_if'    => 'Escribe qué mueble es el diseño especial.',
            'reemplazo.precio_unitario.required_with' => 'Falta el precio del producto nuevo.',
        ]);

        $orden = Orden::with(['items', 'cliente:id,nombre'])->findOrFail($id);

        return response()->json(\App\Services\CambioDeProducto::ejecutar($orden, $data, $usuario));
    }

    public function revertirEntrega(Request $request, int $id)
    {
        $usuario = $request->user();

        if ($usuario->rol !== 'supervisor') {
            return response()->json(['message' => 'Solo el supervisor puede revertir una entrega.'], 403);
        }

        $orden = Orden::with('items')->findOrFail($id);

        if ($orden->estado !== 'entregado') {
            return response()->json([
                'message' => 'Esta orden no está marcada como entregada.',
            ], 422);
        }

        // La entregó un conductor con su ruta: tiene acta firmada y se corrige
        // desde Despacho, no por aquí. Una entrega directa (vendedor/supervisor)
        // sí se puede revertir acá: el inventario vuelve y el pago que se haya
        // cobrado queda registrado en la orden.
        $entregaEnRuta = DB::table('despacho_items as di')
            ->join('despachos as d', 'd.id', '=', 'di.despacho_id')
            ->where('di.orden_id', $id)
            ->where('d.tipo', 'ruta')
            ->exists();
        if ($entregaEnRuta) {
            return response()->json([
                'message' => 'Esta entrega la hizo un conductor y tiene acta firmada. Se corrige desde el módulo de Despacho.',
            ], 422);
        }

        // Con una garantía de por medio, revertir a ciegas devolvería al
        // inventario un mueble que el cliente tiene en la casa o que está en
        // el taller por el reclamo.
        if (\Illuminate\Support\Facades\Schema::hasTable('garantias')
            && \App\Models\Garantia::where('orden_id', $orden->id)->where('estado', '!=', 'no_procede')->exists()) {
            return response()->json([
                'message' => 'Esta orden tiene una garantía registrada: no se puede revertir la entrega. Resuélvela desde la garantía.',
            ], 422);
        }

        $data = $request->validate([
            'motivo' => 'required|string|min:3|max:300',
        ]);

        // Se deshacen las entregas directas que tenga (mostrador, vendedor,
        // supervisor): lo que salió vuelve al inventario y a la cuenta de lo
        // pendiente, y la orden vuelve a estar viva.
        $directas = DespachoItem::with('despacho')
            ->where('orden_id', $orden->id)
            ->whereIn('estado', ['entregado', 'devuelto'])
            ->whereHas('despacho', fn ($q) => $q->where('tipo', 'directa'))
            ->get();

        DB::transaction(function () use ($orden, $usuario, $data, $directas) {
            foreach ($directas as $entrega) {
                EntregaService::revertir($entrega, $usuario, $data['motivo']);
            }

            // Sin entregas registradas (una orden vieja marcada a mano): el
            // stock igual vuelve, como siempre.
            if ($directas->isEmpty()) {
                foreach ($orden->items->where('es_personalizado', false) as $item) {
                    if (! $item->producto_id) continue;
                    $origenId = $item->tienda_origen_id ?? $orden->tienda_id;
                    $cant     = (int) $item->cantidad;

                    if ($item->variante_id) {
                        InventarioVariante::where('variante_id', $item->variante_id)
                            ->where('tienda_id', $origenId)
                            ->update([
                                'cantidad_disponible' => DB::raw("cantidad_disponible + {$cant}"),
                                'cantidad_reservada'  => DB::raw("cantidad_reservada + {$cant}"),
                            ]);
                        if ($item->combo_config_id) {
                            InventarioVarianteCombinacion::where('variante_id', $item->variante_id)
                                ->where('config_id', $item->combo_config_id)
                                ->where('tienda_id', $origenId)
                                ->update([
                                    'cantidad_disponible' => DB::raw("cantidad_disponible + {$cant}"),
                                    'cantidad_reservada'  => DB::raw("cantidad_reservada + {$cant}"),
                                ]);
                        }
                    }

                    Inventario::where('producto_id', $item->producto_id)
                        ->where('tienda_id', $origenId)
                        ->update([
                            'cantidad_disponible' => DB::raw("cantidad_disponible + {$cant}"),
                            'cantidad_reservada'  => DB::raw("cantidad_reservada + {$cant}"),
                        ]);

                    InventarioMovimiento::create([
                        'producto_id' => $item->producto_id,
                        'tienda_id'   => $origenId,
                        'tipo'        => 'entrada',
                        'cantidad'    => $cant,
                        'motivo'      => "Entrega revertida orden #{$orden->id}: {$data['motivo']}",
                        'usuario_id'  => $usuario->id,
                    ]);
                }
                $orden->items()->update(['cantidad_entregada' => 0]);
            }

            foreach ($orden->items->where('es_personalizado', false) as $item) {
                if ($item->producto_id) {
                    event(new InventarioActualizado((int) ($item->tienda_origen_id ?? $orden->tienda_id), (int) $item->producto_id, 'entrada'));
                }
            }

            $orden->update([
                'estado'           => 'pendiente_anticipo',
                'listo_entrega_at' => null,
            ]);

            \App\Models\OrdenEdicion::create([
                'orden_id'   => $orden->id,
                'usuario_id' => $usuario->id,
                'cambios'    => [[
                    'campo'   => 'estado',
                    'label'   => 'Entrega revertida',
                    'antes'   => 'entregado',
                    'despues' => 'pendiente_anticipo — ' . $data['motivo'],
                ]],
            ]);
        });

        // Que el vendedor se entere: su orden volvió a estar viva
        if ($orden->vendedor_id && $orden->vendedor_id !== $usuario->id) {
            NotificacionService::crear(
                'orden_editada',
                'Se revirtió una entrega',
                "{$usuario->nombre} devolvió la orden {$orden->referencia} a \"en espera\". Motivo: {$data['motivo']}",
                ['orden_id' => $orden->id],
                $orden->vendedor_id,
            );
        }

        return response()->json($orden->fresh());
    }

    /**
     * El cliente se lleva ahora lo que marcó al comprar.
     *
     * Queda como una entrega de mostrador: sin acta —el cliente está ahí
     * parado, no hay a quién hacerle firmar que le llegó— pero con quién la
     * hizo, cuándo y qué salió, igual que cualquier otra entrega.
     */
    private function entregarLoQueSeLleva(Orden $orden, Usuario $quien): ?DespachoItem
    {
        $orden->loadMissing('items.produccion');

        $lineas = $orden->items
            ->filter(fn ($i) => $i->llevar_ahora && $i->estaListoParaEntregar())
            ->mapWithKeys(fn ($i) => [$i->id => $i->pendienteEntregar()])
            ->all();

        if (! $lineas) return null;

        return EntregaService::entregarEnMostrador(
            $orden, $lineas, $quien, 'Se lo llevó de la tienda al comprar: sin acta.'
        );
    }

    public function updateEstado(Request $request, int $id)
    {
        $usuario = $request->user();

        $data = $request->validate([
            'estado' => 'required|in:pendiente_anticipo,en_produccion,listo_entrega,en_camino,entregado,cancelado',
            // Solo al cancelar: soltar el consecutivo y correr las siguientes
            // para que no quede hueco (ver NumeracionOrdenes::liberarYCorrer).
            // Sin esto, la orden se queda con su número quemado.
            'correr_numeracion' => 'nullable|boolean',
        ]);

        $orden = Orden::with('items.produccion')->findOrFail($id);
        $correrNumeracion = $data['estado'] === 'cancelado' && $request->boolean('correr_numeracion');

        // El vendedor no cambia estados, con una excepción: si tiene permiso
        // de entregar, puede dar por LISTA una orden suya de su tienda cuando
        // la mercancía ya le llegó del almacén. Es el paso previo a entregarla
        // él mismo, y sin esto dependía de que un supervisor lo hiciera.
        if ($usuario->rol === 'vendedor') {
            $esSuya = (int) $orden->vendedor_id === (int) $usuario->id
                   || (int) $orden->covendedor_id === (int) $usuario->id;
            $puedeMarcarLista = $data['estado'] === 'listo_entrega'
                && $usuario->acceso_entregas && $esSuya
                && (int) $orden->tienda_id === (int) $usuario->tienda_default_id;

            if (! $puedeMarcarLista) {
                return response()->json(['message' => 'Solo el supervisor puede cambiar el estado de las órdenes.'], 403);
            }
        }

        $estadoAnterior = $orden->estado;
        $estadoNuevo    = $data['estado'];

        // Desmarcar "lista para entregar": la orden vuelve a la espera.
        //
        // Pasa cuando el cliente cambia de opinión con el mueble ya apartado
        // y listo —quiere otro, uno que hay que fabricar— y la orden hay que
        // poder editarla otra vez. Estando lista no se puede: ni cambiar de
        // estado ni tocar productos. Se devuelve a espera, se edita, y el
        // mueble apartado se suelta al quitarlo de la orden.
        //
        // Solo mientras nadie la esté despachando: si ya va en una ruta, o
        // alguien empezó una entrega directa, primero se saca de ahí. A dónde
        // vuelve lo dice el taller, no quien pulsa el botón: con una pieza
        // abierta es "en producción", si no, "en espera" —cualquiera de las
        // dos que llegue pedida significa lo mismo: desmarcarla—.
        $desmarcarLista = $estadoAnterior === 'listo_entrega'
            && in_array($estadoNuevo, ['pendiente_anticipo', 'en_produccion'], true);

        if ($desmarcarLista) {
            if ($orden->tieneDespachoActivo()) {
                return response()->json([
                    'message' => 'Esta orden ya está en una ruta o en una entrega en curso. Sácala de ahí en Despacho antes de devolverla a espera.',
                ], 422);
            }
            $orden->load('items.produccion');
            $hayEnTaller = $orden->items->contains(fn ($i) =>
                $i->estaVivo() && $i->vaAlTaller() && $i->produccion
                && ! in_array($i->produccion->estado, ['listo', 'entregado', 'cancelado'], true)
            );
            $estadoNuevo = $hayEnTaller ? 'en_produccion' : 'pendiente_anticipo';
        }

        // Cancelar una orden lista para entregar (usuario, 2026-11-17). El caso
        // de siempre: se entregó el sofá y la mesa que falta está en la tienda;
        // la orden queda "lista" y el cliente ya no quiere la mesa. Antes había
        // que devolverla a espera para que apareciera Cancelar. Con la misma
        // condición que desmarcarla: que nadie la esté despachando.
        $cancelarLista = $estadoAnterior === 'listo_entrega' && $estadoNuevo === 'cancelado';
        if ($cancelarLista && $orden->tieneDespachoActivo()) {
            return response()->json([
                'message' => 'Esta orden ya está en una ruta o en una entrega en curso. Sácala de ahí en Despacho antes de cancelarla.',
            ], 422);
        }

        // Regla 8: Bloquear cambios si está en listo_entrega o en_camino
        if (in_array($orden->estado, ['listo_entrega', 'en_camino']) && ! $desmarcarLista && ! $cancelarLista) {
            return response()->json([
                'message' => 'Esta orden está en el módulo de Despacho. Solo puedes cambiar su estado desde allí.',
            ], 403);
        }

        if ($estadoAnterior === $estadoNuevo) {
            return response()->json($orden, 200);
        }

        // Transiciones válidas (despacho controla listo_entrega y en_camino).
        //
        // 'entregado' directo es para cuando el cliente se llevó el producto de
        // la tienda al pagar y no se marcó entrega inmediata al hacer la orden.
        // No pasa por despacho porque no hubo transporte: nadie lo llevó.
        // Descuenta inventario igual que una entrega normal.
        $transiciones = [
            'borrador'              => ['cancelado'],
            'pendiente_cotizacion'  => ['cancelado'],
            'pendiente_anticipo'    => ['en_produccion', 'listo_entrega', 'entregado', 'cancelado'],
            'en_produccion'         => ['listo_entrega', 'entregado', 'cancelado'],
            // Se puede desmarcar (volver a la espera) o cancelar, las dos
            // solo sin despacho activo (ver arriba); lo demás lo maneja Despacho.
            'listo_entrega'         => ['pendiente_anticipo', 'en_produccion', 'cancelado'],
            'en_camino'             => [],
            // Volvió algo en el camión. De aquí se sale por la decisión que se
            // tome en Devoluciones —vuelve al taller o se cancela—, no a mano
            // desde la orden: cambiarlo por este lado dejaría la devolución
            // abierta para siempre y a nadie esperándola.
            'devuelto'              => [],
            // Estados finales: de aquí no se sale
            'entregado'             => [],
            'cancelado'             => [],
        ];

        // Se mira si la clave existe, no si la lista trae algo: una lista vacía
        // significa "de este estado no se sale", no "vale cualquier cosa". Con
        // la comprobación anterior una orden CANCELADA se podía marcar como
        // entregada, y eso descuenta inventario que ya se había liberado.
        $permitidos = $transiciones[$estadoAnterior] ?? null;
        if ($permitidos !== null && !in_array($estadoNuevo, $permitidos, true)) {
            return response()->json([
                'message' => "No se puede pasar de \"{$estadoAnterior}\" a \"{$estadoNuevo}\".",
            ], 422);
        }

        // Ya se le entregó algo: no se cancela la venta entera, se cancela lo
        // que falta (usuario, 2026-11-17). Antes se cancelaba todo con la mesa
        // en la casa del cliente: dejaba de contar como venta, se borraba la
        // comisión y se soltaba de más el apartado (el de la mesa que ya había
        // salido): la tarjeta quedaba con apartadas −1.
        if ($estadoNuevo === 'cancelado' && self::tieneAlgoEntregado($orden)) {
            return $this->cancelarLoQueFalta($orden, $usuario);
        }

        // "Se lo llevó de la tienda": es una entrega como cualquier otra —de
        // mostrador, sin acta— y pasa por la misma puerta que el conductor.
        // Solo cabe cuando todo lo que falta se puede entregar hoy; si hay
        // algo en el taller, se entrega por partes desde "Entregar ahora".
        if ($estadoNuevo === 'entregado') {
            $orden->load('items.produccion');
            $faltan = $orden->items->filter(fn ($i) => $i->pendienteEntregar() > 0);
            // Ya tiene todo en la casa pero la orden quedó abierta (se quitó lo
            // que faltaba, o se cambió un producto y no se le agregó otro):
            // antes respondía "No queda nada por entregar" y la orden no se
            // podía cerrar nunca (#1231). Se cierra sin mover inventario.
            if ($faltan->isEmpty() && $orden->items->filter->estaVivo()->isEmpty()) {
                return response()->json(['message' => 'La orden no tiene productos: agrégale uno o cancélala.'], 422);
            }
            if ($faltan->isNotEmpty() && $faltan->contains(fn ($i) => ! $i->estaListoParaEntregar())) {
                return response()->json([
                    'message' => 'Hay productos que el taller no ha dado por listos. Usa "Entregar ahora" para entregar solo lo que ya está.',
                ], 422);
            }
            if ($faltan->isNotEmpty() && $orden->tieneDespachoActivo()) {
                return response()->json(['message' => 'Esta orden ya está en un despacho activo.'], 422);
            }

            if ($faltan->isNotEmpty()) EntregaService::entregarEnMostrador(
                $orden,
                $faltan->mapWithKeys(fn ($i) => [$i->id => $i->pendienteEntregar()])->all(),
                $usuario,
                'Marcada como entregada desde la orden por ' . $usuario->nombre . ' (se lo llevó de la tienda).',
            );
        }

        $corridas = [];
        // Si se corre la numeración la orden pierde su número adentro de la
        // transacción; el aviso de cancelación tiene que decir el que tenía.
        $referenciaOriginal = $orden->referencia;

        DB::transaction(function () use ($orden, $estadoNuevo, $estadoAnterior, $usuario, $correrNumeracion, &$corridas) {

            // Soltar tiene que mirar exactamente lo mismo que apartó: al
            // crear la orden solo aparta lo de catálogo que no es
            // personalizado, ni un mueble único, ni un producto suelto sin
            // ficha (ver `$tocaStock` en store()). Aquí se miraba solo
            // `es_personalizado`, así que cancelar una orden con un mueble
            // único le restaba a un apartado que nunca se hizo y el contador
            // se iba a NEGATIVO — y un contador negativo infla el Disponible:
            // la tienda cree tener para vender una unidad que no tiene.
            //
            // Y lo devuelto para cambiarlo ya se soltó al entregarse la
            // primera vez; restarlo otra vez al cancelar se comía el apartado
            // de la orden de otro cliente.
            $itemsStock = $orden->items->filter(fn ($i) =>
                ! $i->es_personalizado && ! $i->producto_unico && $i->producto_id && ! $i->devuelto_en
            );

            foreach ($itemsStock as $item) {
                $origenId = $item->tienda_origen_id ?? $orden->tienda_id;

                if ($estadoNuevo === 'entregado') {
                    // (la entrega de mostrador de arriba ya bajó el stock)
                } elseif ($estadoNuevo === 'cancelado' && ! in_array($estadoAnterior, Orden::ESTADOS_SIN_RESERVA, true)) {
                    // Solo suelta quien de verdad tenía algo apartado. Un
                    // borrador y una cotización todavía no apartaron nada, y
                    // lo entregado o ya cancelado se soltó en su momento.
                    self::soltarApartadoItem($orden, $item, $usuario, "Cancelación orden #{$orden->id}");
                }
            }

            // Taller, tela, numeración y comisiones: lo mismo por cualquier
            // camino que cancele una orden (ver CancelacionDeOrden).
            if ($estadoNuevo === 'cancelado' && $estadoAnterior !== 'cancelado') {
                $corridas = \App\Services\CancelacionDeOrden::alCancelar($orden, $usuario, $correrNumeracion);
            }

            // La entrega ya dejó la orden como le toca. Si no hubo entrega
            // (ya tenía todo en la casa, ver arriba), se cierra aquí.
            if ($estadoNuevo === 'entregado') {
                if ($orden->fresh()->estado !== 'entregado') $orden->update(['estado' => 'entregado']);
                return;
            }

            $updateData = ['estado' => $estadoNuevo];
            if ($estadoNuevo === 'listo_entrega') {
                $updateData['listo_entrega_at'] = now();

                // "Lista para entrega" a mano quiere decir que la mercancía ya
                // está: lo que el taller tuviera abierto se da por terminado.
                // Sin esto la orden decía lista pero ningún producto fabricado
                // se podía entregar, porque cada uno mira su propia producción.
                foreach ($orden->items as $item) {
                    if ($item->produccion && in_array($item->produccion->estado, ['pendiente', 'en_proceso', 'retrasado', 'pendiente_despachador'], true)) {
                        $item->produccion->update(['estado' => 'listo', 'fecha_real' => \App\Services\RangoFechas::hoyTexto()]);
                    }
                }
            }
            // Al desmarcarla deja de contar el tiempo que llevaba esperando
            // camión: si vuelve a quedar lista, entra a la cola de nuevo.
            if ($estadoAnterior === 'listo_entrega') {
                $updateData['listo_entrega_at'] = null;
            }
            $orden->update($updateData);
        });

        $ordenFresh = $orden->fresh(['items.producto:id,nombre', 'items.produccion', 'pagos', 'cliente:id,nombre', 'tienda:id,nombre']);

        event(new OrdenActualizada(
            $orden->id,
            (int) $orden->tienda_id,
            $estadoNuevo,
            $ordenFresh->cliente->nombre,
        ));

        if ($estadoNuevo === 'listo_entrega') {
            event(new OrdenListaParaEntrega(
                $orden->id,
                $ordenFresh->cliente->nombre,
                $ordenFresh->listo_entrega_at?->toIso8601String() ?? now()->toIso8601String(),
            ));

            // Notificar a otros supervisores (excluir al que hizo el cambio para evitar auto-notificación)
            $otrosSupervisores = Usuario::where('rol', 'supervisor')
                ->where('activo', true)
                ->where('id', '!=', $usuario->id)
                ->get();

            foreach ($otrosSupervisores as $sup) {
                NotificacionService::crear(
                    'listo_entrega',
                    'Orden lista para entrega',
                    "Orden {$orden->referencia} — {$ordenFresh->cliente->nombre} está lista para despachar",
                    ['orden_id' => $orden->id, 'tienda_id' => (int) $orden->tienda_id],
                    $sup->id,
                );
            }

            // Notificar al vendedor
            NotificacionService::crear(
                'listo_entrega',
                'Tu pedido está listo para entrega',
                "Orden {$orden->referencia} — {$ordenFresh->cliente->nombre} está lista para ser despachada",
                ['orden_id' => $orden->id],
                $orden->vendedor_id,
            );
        }

        if ($estadoNuevo === 'entregado') {
            // Notificar a otros supervisores (no al que hizo el cambio)
            $otrosSupervisores = Usuario::where('rol', 'supervisor')
                ->where('activo', true)
                ->where('id', '!=', $usuario->id)
                ->get();
            foreach ($otrosSupervisores as $sup) {
                NotificacionService::crear(
                    'entregado',
                    'Orden entregada',
                    "Orden {$orden->referencia} entregada a {$ordenFresh->cliente->nombre}",
                    ['orden_id' => $orden->id, 'tienda_id' => (int) $orden->tienda_id],
                    $sup->id,
                );
            }
            // Vendedor
            NotificacionService::crear(
                'entregado',
                'Tu orden fue entregada',
                "Orden {$orden->referencia} — {$ordenFresh->cliente->nombre} recibió su pedido",
                ['orden_id' => $orden->id],
                $orden->vendedor_id,
            );
        }

        // Al desmarcar una lista no "entra" en producción: ya estaba. Ese
        // caso tiene su propio aviso abajo.
        if ($estadoNuevo === 'en_produccion' && $estadoAnterior !== 'listo_entrega') {
            NotificacionService::crear(
                'en_produccion',
                'Tu pedido entró en producción',
                "Orden {$orden->referencia} — {$ordenFresh->cliente->nombre} está en producción",
                ['orden_id' => $orden->id],
                $orden->vendedor_id,
            );
        }

        // El vendedor ya había recibido "tu pedido está listo": que sepa que
        // se devolvió a espera, o va a estar prometiéndole al cliente una
        // entrega que no viene.
        if ($estadoAnterior === 'listo_entrega' && (int) $orden->vendedor_id !== (int) $usuario->id) {
            NotificacionService::crear(
                'orden_editada',
                'Tu orden dejó de estar lista para entregar',
                "Orden {$orden->referencia} — {$ordenFresh->cliente->nombre} volvió a espera ({$usuario->nombre}).",
                ['orden_id' => $orden->id],
                $orden->vendedor_id,
            );
        }

        if ($estadoNuevo === 'cancelado') {
            \App\Services\CancelacionDeOrden::avisar($ordenFresh, $usuario, $referenciaOriginal);
        }

        // Notificar inventario cuando se entrega o cancela
        if (in_array($estadoNuevo, ['entregado', 'cancelado'])) {
            foreach ($orden->items->where('es_personalizado', false) as $item) {
                $origenId = $item->tienda_origen_id ?? $orden->tienda_id;
                $tipo = $estadoNuevo === 'entregado' ? 'salida' : 'liberacion';
                event(new InventarioActualizado((int) $origenId, (int) $item->producto_id, $tipo));
            }
        }

        if ($corridas) {
            $ordenFresh->corridas = $corridas;
        }

        return response()->json($ordenFresh);
    }

    /** ¿El cliente ya tiene en la casa algo de esta orden? */
    private static function tieneAlgoEntregado(Orden $orden): bool
    {
        // Algunas pruebas montan la orden sin renglones.
        if (! \App\Support\Esquema::tabla('orden_items')) return false;
        $orden->loadMissing('items');

        return $orden->items->contains(fn (OrdenItem $i) => $i->estaVivo() && (int) $i->cantidad_entregada > 0);
    }

    /**
     * Cancelar una orden que ya entregó algo: lo que falta sale de la orden
     * (deja de cobrarse, se suelta lo apartado, el taller deja de hacerlo) y
     * la orden queda ENTREGADA con lo que el cliente ya tiene. La venta y la
     * comisión siguen con eso. Lo pagado de más queda a favor (se devuelve con
     * "Devolver plata").
     *
     * La numeración no se corre: la orden sigue siendo una venta.
     */
    private function cancelarLoQueFalta(Orden $orden, Usuario $usuario)
    {
        if ($orden->tieneDespachoActivo()) {
            return response()->json(['message' => 'Esta orden va en una entrega: espera a que termine para cancelar lo que falta.'], 422);
        }

        $quitados = [];
        DB::transaction(function () use ($orden, $usuario, &$quitados) {
            $orden = Orden::with('items.produccion', 'items.producto:id,nombre')->lockForUpdate()->findOrFail($orden->id);
            $teniaApartado = ! in_array($orden->estado, Orden::ESTADOS_SIN_RESERVA, true);

            // Avisar al taller antes de cancelarle las piezas (después ya no se ve).
            \App\Services\AvisoProduccion::ordenCancelada($orden, $usuario);
            // Y dejar anotado lo que ya está hecho de lo que sale (pieza
            // terminada, sofá en la fábrica para retapizar).
            $idsQueSalen = $orden->items->filter(fn ($i) => $i->pendienteEntregar() > 0)->pluck('id');
            \App\Services\CancelacionDeOrden::anotarLoQueQuedaHecho($orden, $usuario,
                Produccion::with('ordenItem.producto:id,nombre')->whereIn('orden_item_id', $idsQueSalen)
                    ->whereNotIn('estado', ['cancelado', 'entregado'])->get());

            foreach ($orden->items as $item) {
                $n = $item->pendienteEntregar();
                if ($n <= 0) continue;

                if ($teniaApartado && ! $item->es_personalizado && ! $item->producto_unico && $item->producto_id) {
                    self::soltarApartadoItem($orden, $item, $usuario, "Cancelado lo que faltaba de la orden #{$orden->id}", $n);
                }

                // Lo que se fabricaba para lo que falta ya no se hace.
                $ids = Produccion::where('orden_item_id', $item->id)
                    ->whereNotIn('estado', ['cancelado', 'entregado'])->pluck('id');
                Produccion::whereIn('id', $ids)->update(['estado' => 'cancelado']);
                \App\Services\MovimientoPrefabricado::devolverDe($ids, $usuario?->id);
                \App\Models\ProduccionPaso::whereIn('produccion_id', $ids)
                    ->whereIn('estado', ['pendiente', 'en_proceso'])->update(['estado' => 'cancelado']);

                if ((int) $item->cantidad_entregada > 0) {
                    $item->update(['cantidad' => (int) $item->cantidad_entregada]);
                } else {
                    $item->update(['devuelto_en' => \App\Services\RangoFechas::hoyTexto(), 'motivo_devolucion' => 'Cancelado: el cliente ya no lo quiere']);
                }
                $quitados[] = "{$n} × " . ($item->nombre_custom ?: ($item->producto?->nombre ?? 'Producto'));
            }

            ConsumoTelas::liberarOrden($orden);

            $orden->refresh();
            $estadoAntes = $orden->estado;
            $orden->recalcularTotal();
            ComisionController::sincronizarValorOrden($orden->fresh());
            $orden->update(['estado' => 'entregado']);

            \App\Models\OrdenEdicion::create([
                'orden_id'   => $orden->id,
                'usuario_id' => $usuario->id,
                'cambios'    => [[
                    'campo' => 'estado', 'label' => 'Se canceló lo que faltaba',
                    'antes' => $estadoAntes, 'despues' => 'entregado — ' . implode(', ', $quitados),
                ]],
            ]);
        });

        $ordenFresh = $orden->fresh(['items.producto:id,nombre', 'items.produccion', 'pagos', 'cliente:id,nombre', 'tienda:id,nombre']);
        $saldo      = $ordenFresh->saldoPendiente();
        $texto      = 'Se canceló lo que faltaba (' . implode(', ', $quitados) . '). La orden queda entregada con lo que el cliente ya tiene'
                    . ($saldo < -0.5 ? '. Le quedan $' . number_format(-$saldo, 0, ',', '.') . ' a favor' : '') . '.';

        OrdenMensaje::delSistema(['orden_id' => $orden->id, 'usuario_id' => $usuario->id, 'mensaje' => $texto]);

        if ($orden->vendedor_id && (int) $orden->vendedor_id !== (int) $usuario->id) {
            NotificacionService::crear('orden_editada', 'Se canceló lo que faltaba de tu orden',
                "Orden {$orden->referencia} — {$ordenFresh->cliente?->nombre}: {$texto}", ['orden_id' => $orden->id], $orden->vendedor_id);
        }
        if ($saldo < -0.5) {
            \App\Services\AvisoFacturacion::saldoAFavor($ordenFresh, $usuario, -$saldo, 'Se canceló lo que faltaba');
        }

        event(new OrdenActualizada($orden->id, (int) $orden->tienda_id, 'entregado', $ordenFresh->cliente?->nombre ?? ''));
        foreach ($ordenFresh->items->where('es_personalizado', false) as $item) {
            if ($item->producto_id) {
                event(new InventarioActualizado((int) ($item->tienda_origen_id ?? $orden->tienda_id), (int) $item->producto_id, 'liberacion'));
            }
        }

        $ordenFresh->cancelado_lo_que_faltaba = true;
        $ordenFresh->mensaje = $texto;

        return response()->json($ordenFresh);
    }

    /**
     * GET /api/ordenes/{id}/anulacion
     * Qué pasaría al cancelar esta orden corriendo las siguientes: cuáles
     * bajan de número y cuántas ya se entregaron. Solo mira, no toca nada.
     *
     * Si ya se le entregó algo, cancelar no anula la venta: cancela lo que
     * falta (`lo_que_falta` dice qué sale y qué se queda).
     */
    public function previsualizarAnulacion(Request $request, int $id)
    {
        $orden = $this->ordenParaNumeracion($request, $id);
        $r     = \App\Services\NumeracionOrdenes::previsualizarAnulacion($orden);

        if (self::tieneAlgoEntregado($orden)) {
            $nombre = fn (OrdenItem $i) => $i->nombre_custom ?: ($i->producto?->nombre ?? 'Producto');
            $orden->loadMissing('items.producto:id,nombre');
            $vivos  = $orden->items->filter->estaVivo();
            $r['lo_que_falta'] = [
                'sale'     => $vivos->filter(fn ($i) => $i->pendienteEntregar() > 0)
                    ->map(fn ($i) => ['nombre' => $nombre($i), 'cantidad' => $i->pendienteEntregar()])->values()->all(),
                'se_queda' => $vivos->filter(fn ($i) => (int) $i->cantidad_entregada > 0)
                    ->map(fn ($i) => ['nombre' => $nombre($i), 'cantidad' => (int) $i->cantidad_entregada])->values()->all(),
            ];
        }

        return response()->json($r);
    }

    /**
     * PATCH /api/ordenes/{id}/fechas-entrega
     * Solo supervisor. Asigna fecha de entrega a cada ítem y notifica al vendedor.
     */
    public function asignarFechas(Request $request, int $id)
    {
        // Decía "solo supervisor" y no lo revisaba: cualquier sesión (un
        // conductor, por la API) le cambiaba las fechas a cualquier orden y le
        // llegaban avisos al vendedor (revisión de seguridad, 2026-11-14). La
        // pantalla ya lo mostraba solo al supervisor.
        // Desde la fase 6 es un permiso (`asigna_fechas`): los supervisores lo
        // traen y se le puede dar a un vendedor que cuadra la fecha con el
        // cliente. Quien no es supervisor solo en órdenes que puede ver.
        $quien = $request->user();
        if (! $quien->tienePermiso('asigna_fechas')) {
            return response()->json(['message' => 'No tienes el permiso de asignar fechas de entrega.'], 403);
        }
        if ($quien->rol !== 'supervisor' && ! Orden::findOrFail($id)->laPuedeVer($quien)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        // Separado (usuario, 2026-12-11): el cliente pagó pero todavía no dice
        // para cuándo. Con `separado` la orden queda sin fechas (no sale
        // atrasada); ponerle fechas la saca de separado.
        $data = $request->validate([
            'separado'      => 'nullable|boolean',
            'items'         => 'required_unless:separado,true,1|array',
            'items.*.id'    => 'required|integer|exists:orden_items,id',
            'items.*.fecha' => 'required|date|after:2020-01-01|before:2100-01-01',
        ]);

        $orden = Orden::with(['items', 'cliente:id,nombre', 'vendedor:id,nombre,independiente'])->findOrFail($id);

        if ($request->boolean('separado')) {
            if (in_array($orden->estado, ['entregado', 'cancelado'], true)) {
                return response()->json(['message' => 'Esta orden ya está cerrada.'], 422);
            }
            DB::transaction(function () use ($orden) {
                $orden->items()->update(['fecha_entrega_prom' => null]);
                foreach ($orden->items as $item) {
                    \App\Models\Produccion::moverFechaCompromiso($item->id, null);
                }
                $orden->forceFill(['es_separado' => true, 'fecha_sugerida_vendedor' => null])->save();
            });

            return response()->json(['message' => 'La orden quedó como separado, sin fecha de entrega.']);
        }

        if (empty($data['items'])) {
            return response()->json(['message' => 'Debes ingresar al menos una fecha.'], 422);
        }

        // Verificar que todos los items pertenecen a esta orden
        $itemIdsOrden = $orden->items->pluck('id')->all();
        foreach ($data['items'] as $itemData) {
            if (!in_array($itemData['id'], $itemIdsOrden)) {
                return response()->json(['message' => "El ítem #{$itemData['id']} no pertenece a esta orden."], 422);
            }
        }

        DB::transaction(function () use ($data, $orden) {
            foreach ($data['items'] as $itemData) {
                $orden->items()
                    ->where('id', $itemData['id'])
                    ->update(['fecha_entrega_prom' => $itemData['fecha']]);

                // Sincronizar fecha_compromiso en producción si existe
                $item = $orden->items->firstWhere('id', $itemData['id']);
                if ($item) {
                    \App\Models\Produccion::moverFechaCompromiso($item->id, $itemData['fecha']);
                }
            }
            // Ya tiene fecha: deja de ser separado.
            if ($orden->es_separado) {
                $orden->forceFill(['es_separado' => false])->save();
            }
        });

        // Notificar al vendedor que ya tiene fecha de entrega
        NotificacionService::crear(
            'fecha_asignada',
            'Fecha de entrega asignada',
            "La orden {$orden->referencia} de {$orden->cliente->nombre} ya tiene fecha de entrega",
            ['orden_id' => $orden->id],
            $orden->vendedor_id,
        );

        return response()->json(['message' => 'Fechas asignadas correctamente.']);
    }

    /**
     * GET /api/ordenes/{id}/pdf
     */
    public function pdf(Request $request, int $id)
    {
        $usuario = $request->user();

        $orden = Orden::with([
            'cliente',
            'tienda:id,nombre',
            'vendedor:id,nombre,firma_url',
            'items.producto:id,nombre,categoria',
            'items.variante', 'items.comboConfig.tipo', 'items.comboConfig.opcion',
            'items.tiendaOrigen:id,nombre',
            ...(\App\Support\Esquema::columna('orden_items', 'promocion_id') ? ['items.promocion:id,nombre'] : []),
            'pagos',
        ])->findOrFail($id);

        // El PDF es leer la orden: quien la ve, la puede imprimir.
        if (! $orden->laPuedeVer($usuario)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $orden->total_pagado    = $orden->totalPagado();
        $orden->saldo_pendiente = $orden->saldoPendiente();
        $orden->porcentaje_pagado = $orden->valor_total > 0
            ? min(100, round(($orden->total_pagado / $orden->valor_total) * 100))
            : 0;

        // Convertir firmas a base64 para renderizado confiable en DomPDF
        $firmaCliente = $this->urlToBase64($orden->firma_url);
        $firmaVendedor = $this->urlToBase64($orden->vendedor?->firma_url);

        // Logo: leer AVIF y convertir a PNG base64 para DomPDF
        $logoBase64 = $this->avifToPngBase64(public_path('img/logo.avif'));

        // Los bocetos ya no van en el PDF: la orden se imprime y cada boceto
        // se llevaba media hoja. Se consultan en el detalle de la orden, que es
        // donde además se ven a tamaño completo.
        // Lo más grande que quepa en una hoja: se prueban varias escalas de
        // mayor a menor y se deja la primera que no se pase (ver
        // PdfOrdenUnaHoja). Antes se imprimía siempre al mismo tamaño y se
        // veía chiquito, porque el tamaño estaba elegido para que cupiera
        // hasta la orden más larga.
        [$pdf] = PdfOrdenUnaHoja::generar(
            compact('orden', 'firmaCliente', 'firmaVendedor', 'logoBase64')
        );

        return $pdf->download('orden-' . $orden->id . '.pdf');
    }

    /**
     * Avisa cuando se vendió la última unidad de un producto en una tienda.
     *
     * Solo al VENDERSE de verdad —cuando sale del inventario, no cuando se
     * aparta—, y solo en el momento en que cruza a cero. Antes también avisaba
     * al reservar la última libre, y como eso pasa en cada venta buena, la
     * misma alerta llegaba una y otra vez a los seis supervisores.
     *
     * @param int $cantidadVendida Unidades que acaban de salir, para saber si
     *                             el producto venía con stock y se acabó ahora.
     */
    public static function notificarSiSeAcabo(int $productoId, int $tiendaId, int $cantidadVendida = 1): void
    {
        $inv = Inventario::with('producto:id,nombre', 'tienda:id,nombre')
            ->where('producto_id', $productoId)
            ->where('tienda_id', $tiendaId)
            ->first();

        if (! $inv) return;

        $quedan = (int) $inv->cantidad_disponible;
        if ($quedan > 0) return;

        // Ya estaba en cero antes de esta venta: no se acabó ahora, y avisar
        // otra vez es el ruido que hacía inservible la alerta.
        if ($quedan + $cantidadVendida <= 0) return;

        $nombre   = $inv->producto?->nombre ?? "Producto #{$productoId}";
        $tiendaNm = $inv->tienda?->nombre   ?? "Tienda #{$tiendaId}";

        // Es un aviso para quien surte, no para toda la supervisión: se activa
        // a mano por persona. Si nadie lo tiene marcado, cae a supervisión para
        // que la alerta no se pierda en silencio.
        $destinatarios = Usuario::where('activo', true)->where('notif_stock', true)->get();
        if ($destinatarios->isEmpty()) {
            $destinatarios = Usuario::where('activo', true)->where('rol', 'supervisor')->get();
        }

        foreach ($destinatarios as $d) {
            NotificacionService::crear(
                tipo:      'stock_agotado',
                titulo:    'Se vendió el último',
                mensaje:   "Se vendió la última unidad de \"$nombre\" en $tiendaNm. Hay que reponer.",
                datos:     ['producto_id' => $productoId, 'tienda_id' => $tiendaId],
                usuarioId: $d->id,
            );
        }
    }

    // Tiendas que comparten secuencia de numeración por grupo
    private const GRUPOS_SECUENCIA = [
        'pereira' => ['Decasa Unicentro Pereira', 'Decasa Circunvalar'],
        // Los independientes no tienen tienda propia, pero venden en Armenia:
        // llevan su consecutivo. Antes no estaban en ningún grupo y caían en la
        // rama de abajo, que reparte números sin reservarlos.
        'armenia' => ['Decasa Norte', 'Decasa Vía El Edén', 'Decasa Vía Jardines', 'Bodega Fábrica', 'Tienda Virtual', 'Independientes'],
    ];

    /**
     * Por qué no se puede compartir una venta con esta persona (null si sí).
     *
     * Antes el servidor aceptaba a cualquiera y solo la pantalla filtraba. Se
     * comparte con vendedores, supervisores, independientes y con quien tiene
     * en su ficha "Apto para ventas" o "Apto para compartir ventas" (usuario,
     * 2026-11-25: un conductor que ayudó a cerrar la venta).
     */
    private static function porQueNoSeComparteCon(int $usuarioId): ?string
    {
        $u = Usuario::find($usuarioId);
        if (! $u) return 'No se encontró con quién se comparte la venta.';
        if ($u->puedeCompartirVentas()) return null;

        return "Con {$u->nombre} no se pueden compartir ventas: en Trabajadores → su ficha, prende \"Apto para compartir ventas\".";
    }

    /**
     * Se lleva a la tienda nueva lo que la orden tenía apartado en la vieja.
     *
     * Reasignarle la tienda a una orden movía el campo y nada más: el apartado
     * se quedaba en la tienda de antes. Quedaban dos mentiras a la vez — en la
     * tienda vieja un apartado que ninguna orden sostiene (el "dice apartado y
     * no hay nada" de la pantalla de inventario) y en la nueva una unidad
     * comprometida que el contador no conocía, libre para vendérsela a otro.
     *
     * Solo se mueven los ítems que salen de la tienda de la orden: uno con
     * `tienda_origen_id` propio viaja desde otra sede y su reserva se queda
     * donde está. Y solo si la orden tiene algo apartado de verdad: un
     * borrador o una cotización todavía no reservaron nada.
     */
    private static function mudarReservas(Orden $orden, int $tiendaNueva, Usuario $usuario): void
    {
        $tiendaVieja = (int) $orden->tienda_id;
        if ($tiendaVieja === $tiendaNueva) return;

        if (in_array($orden->estado, ['entregado', 'cancelado', 'devuelto', 'cotizacion', 'borrador'], true)) {
            return;
        }

        foreach ($orden->items as $item) {
            if ($item->es_personalizado || $item->producto_unico || ! $item->producto_id) continue;
            if ($item->devuelto_en || $item->tienda_origen_id) continue;

            $cant = (int) $item->cantidad;

            foreach ([[$tiendaVieja, -$cant], [$tiendaNueva, $cant]] as [$tienda, $delta]) {
                if ($item->variante_id) {
                    InventarioVariante::where('variante_id', $item->variante_id)
                        ->where('tienda_id', $tienda)
                        ->{$delta > 0 ? 'increment' : 'decrement'}('cantidad_reservada', abs($delta));

                    if ($item->combo_config_id) {
                        InventarioVarianteCombinacion::where('variante_id', $item->variante_id)
                            ->where('config_id', $item->combo_config_id)
                            ->where('tienda_id', $tienda)
                            ->{$delta > 0 ? 'increment' : 'decrement'}('cantidad_reservada', abs($delta));
                    }
                }

                Inventario::where('producto_id', $item->producto_id)
                    ->where('tienda_id', $tienda)
                    ->{$delta > 0 ? 'increment' : 'decrement'}('cantidad_reservada', abs($delta));

                InventarioMovimiento::create([
                    'producto_id' => $item->producto_id,
                    'tienda_id'   => $tienda,
                    'variante_id' => $item->variante_id,
                    'tipo'        => $delta > 0 ? 'reserva' : 'liberacion',
                    'cantidad'    => $cant,
                    'motivo'      => "Orden #{$orden->id} — cambio de tienda ({$usuario->nombre})",
                    'usuario_id'  => $usuario->id,
                ]);
            }
        }
    }

    /**
     * Devuelve al stock lo que un ítem tenía apartado.
     *
     * Lo usan cancelar y eliminar: tienen que soltar exactamente lo mismo que
     * apartó la orden, ni más ni menos, o el contador de apartados se descuadra.
     */
    private static function soltarApartadoItem(Orden $orden, OrdenItem $item, Usuario $usuario, string $motivo, ?int $cantidad = null): void
    {
        $origenId = $item->tienda_origen_id ?? $orden->tienda_id;
        $cantidad ??= (int) $item->cantidad;
        if ($cantidad <= 0) return;
        // Se usa $item->cantidad abajo: que diga lo que de verdad se suelta.
        $item = (clone $item)->setAttribute('cantidad', $cantidad);

        if ($item->variante_id) {
            InventarioVariante::where('variante_id', $item->variante_id)
                ->where('tienda_id', $origenId)
                ->decrement('cantidad_reservada', $item->cantidad);
            if ($item->combo_config_id) {
                InventarioVarianteCombinacion::where('variante_id', $item->variante_id)
                    ->where('config_id', $item->combo_config_id)
                    ->where('tienda_id', $origenId)
                    ->decrement('cantidad_reservada', $item->cantidad);
            }
        }
        Inventario::where('producto_id', $item->producto_id)
            ->where('tienda_id', $origenId)
            ->decrement('cantidad_reservada', $item->cantidad);

        InventarioMovimiento::create([
            'producto_id' => $item->producto_id,
            'tienda_id'   => $origenId,
            'tipo'        => 'liberacion',
            'cantidad'    => $item->cantidad,
            'motivo'      => $motivo,
            'usuario_id'  => $usuario->id,
        ]);
    }

    /**
     * Si este envío ya había llegado, la respuesta que lleva a esa orden.
     *
     * A la gente se le duplicaban órdenes: el internet se cae después de que
     * el servidor la guardó, la respuesta nunca llega, la pantalla dice "sin
     * conexión" y la persona vuelve a darle. La pantalla manda una clave por
     * formulario y la repite en cada reintento; con la misma clave no se crea
     * otra orden, se devuelve la que ya existe.
     *
     * Sin `id` a propósito: la pantalla, al ver un `id`, crea la consulta de
     * costo, y esa ya la creó el primer envío. Con `orden_id` solo navega.
     */
    private function ordenYaEnviada(?string $clave)
    {
        if (! $clave || ! Orden::tieneClaveEnvio()) return null;

        $orden = Orden::where('clave_envio', $clave)->first();
        if (! $orden) return null;

        return response()->json([
            'message'    => "Esta orden ya se había registrado ({$orden->referencia}). No se creó otra.",
            'orden_id'   => $orden->id,
            'ya_existia' => true,
        ]);
    }

    /**
     * Devuelve a la bodega, como libre, lo que se le entregó al cliente.
     *
     * Espejo de EntregaService::sacarDelInventario, que bajó el disponible y
     * el apartado a la vez: al borrar la orden no queda nadie para quien
     * apartarlo, así que solo vuelve el disponible.
     */
    private static function devolverEntregadoItem(Orden $orden, OrdenItem $item, Usuario $usuario, int $cantidad, string $motivo): void
    {
        $origenId = $item->tienda_origen_id ?? $orden->tienda_id;

        if ($item->variante_id) {
            InventarioVariante::where('variante_id', $item->variante_id)->where('tienda_id', $origenId)
                ->increment('cantidad_disponible', $cantidad);
            if ($item->combo_config_id) {
                InventarioVarianteCombinacion::where('variante_id', $item->variante_id)
                    ->where('config_id', $item->combo_config_id)->where('tienda_id', $origenId)
                    ->increment('cantidad_disponible', $cantidad);
            }
        }
        Inventario::where('producto_id', $item->producto_id)->where('tienda_id', $origenId)
            ->increment('cantidad_disponible', $cantidad);

        InventarioMovimiento::create([
            'producto_id' => $item->producto_id,
            'tienda_id'   => $origenId,
            'variante_id' => $item->variante_id,
            'tipo'        => 'entrada',
            'cantidad'    => $cantidad,
            'motivo'      => $motivo,
            'usuario_id'  => $usuario->id,
        ]);
    }

    /**
     * Lo que impide borrar una venta, y lo que conviene saber antes.
     *
     * No se borra lo que ya salió de la bodega —se perdería el rastro de que
     * esa mercancía se fue— ni lo que va en un camión, ni una orden con
     * comisión pagada: esa plata ya salió.
     *
     * @return array{bloqueos: string[], avisos: string[], pagos: int, pagado: float}
     */
    private function revisarEliminacion(Orden $orden): array
    {
        $bloqueos = [];
        $avisos   = [];

        // Lo que ya salió de la bodega hacia el cliente. No impide borrar: la
        // orden se va y queda en el historial; lo que se escoge es si esas
        // unidades vuelven al inventario (la venta estaba repetida) o no.
        $entregados = $orden->items
            ->filter(fn ($i) => ! $i->devuelto_en && ! $i->es_personalizado && $i->producto_id)
            ->sum(fn ($i) => (int) $i->cantidad_entregada);
        if ($orden->estado === 'en_camino') {
            $bloqueos[] = 'Va en camino en un camión. Primero sácala de la ruta.';
        }
        if (Comision::where('orden_id', $orden->id)->where('estado', 'pagada')->exists()) {
            $bloqueos[] = 'Tiene una bonificación ya pagada. Esa plata ya salió: el ajuste se hace en la liquidación.';
        }

        $pagos  = $orden->pagos()->get();
        $pagado = (float) $pagos->sum('monto');
        if ($pagos->count()) {
            $avisos[] = "Se borran {$pagos->count()} pago(s) por $" . number_format($pagado, 0, ',', '.')
                . '. Si esa plata sí entró, regístrala en la orden correcta antes de borrar esta.';
        }
        $vivas = Produccion::whereIn('orden_item_id', $orden->items->pluck('id'))
            ->whereNotIn('estado', ['cancelado', 'entregado'])->count();
        if ($vivas) {
            $avisos[] = "Se cancela lo que tiene en el taller ({$vivas} pieza(s)) y se le avisa a producción.";
        }
        $hechos = DB::table('produccion_pasos as pp')
            ->join('produccion as p', 'p.id', '=', 'pp.produccion_id')
            ->whereIn('p.orden_item_id', $orden->items->pluck('id'))
            ->where('pp.estado', 'completado')->count();
        if ($hechos) {
            $avisos[] = "Se borra el registro de {$hechos} paso(s) ya hechos en el taller (quién los hizo y cuánto tardó).";
        }
        if (! in_array($orden->estado, Orden::ESTADOS_SIN_RESERVA, true)) {
            $avisos[] = 'Lo que tenía apartado y no se ha entregado vuelve a quedar libre en el inventario.';
        }
        if (Comision::where('orden_id', $orden->id)->where('estado', '!=', 'pagada')->exists()) {
            $avisos[] = 'Se borran sus bonificaciones sin pagar, y deja de sumar a la meta de la tienda.';
        }

        return [
            'bloqueos'   => $bloqueos,
            'avisos'     => $avisos,
            'pagos'      => $pagos->count(),
            'pagado'     => $pagado,
            // Unidades de catálogo ya entregadas: la pantalla pregunta si vuelven.
            'entregados' => $entregados,
        ];
    }

    /**
     * GET /api/ordenes-eliminadas?search=
     *
     * El historial de lo que se borró: para que una venta eliminada no se
     * pierda del todo. Trae la orden como estaba (ítems, pagos, comisiones),
     * quién la borró, cuándo, por qué y qué pasó con el número.
     */
    public function eliminadas(Request $request)
    {
        if ($request->user()->rol !== 'supervisor') {
            return response()->json(['message' => 'Solo un supervisor ve las órdenes eliminadas.'], 403);
        }

        $q = DB::table('ordenes_eliminadas as e')
            ->leftJoin('usuarios as quien', 'quien.id', '=', 'e.eliminada_por_id')
            ->leftJoin('usuarios as v', 'v.id', '=', 'e.vendedor_id')
            ->leftJoin('tiendas as t', 't.id', '=', 'e.tienda_id')
            ->select('e.*', 'quien.nombre as eliminada_por', 'v.nombre as vendedor', 't.nombre as tienda')
            ->orderByDesc('e.created_at');

        if ($buscar = trim((string) $request->query('search', ''))) {
            $term = '%' . mb_strtolower($buscar) . '%';
            $q->where(fn ($w) => $w->whereRaw('LOWER(e.referencia) LIKE ?', [$term])
                ->orWhereRaw('LOWER(e.cliente_nombre) LIKE ?', [$term])
                ->orWhereRaw('LOWER(e.motivo) LIKE ?', [$term]));
        }

        $pagina = $q->paginate(20);
        $pagina->getCollection()->transform(function ($e) {
            $e->corridas = json_decode($e->corridas ?? '[]', true) ?: [];
            $e->datos    = json_decode($e->datos ?? '{}', true) ?: [];
            return $e;
        });

        return $pagina;
    }

    /**
     * GET /api/ordenes/{id}/eliminacion
     *
     * Antes de borrar: si se puede, qué se va a llevar consigo y qué órdenes
     * bajarían un número si no se quiere dejar el hueco.
     */
    public function previsualizarEliminacion(Request $request, int $id)
    {
        if ($request->user()->rol !== 'supervisor') {
            return response()->json(['message' => 'Solo un supervisor puede eliminar órdenes.'], 403);
        }

        $orden = Orden::with('items')->findOrFail($id);

        return response()->json(array_merge(
            NumeracionOrdenes::previsualizarAnulacion($orden),
            $this->revisarEliminacion($orden),
        ));
    }

    /**
     * Borra una venta de verdad (solo supervisor): la subieron dos veces, era
     * de prueba, se hizo con el cliente equivocado.
     *
     * Hace todo lo de cancelar —suelta lo apartado, cancela el taller y la
     * tela, quita las comisiones sin pagar— y además la borra, con lo que
     * cuelga de ella. Con el número se escoge: dejar el hueco (como una
     * factura anulada) o que las siguientes bajen uno. Queda constancia en
     * `ordenes_eliminadas`: quién, cuándo, por qué y cómo estaba.
     */
    private function eliminarOrden(Request $request, Orden $orden)
    {
        $data = $request->validate([
            'motivo'             => 'required|string|min:5|max:500',
            'correr_numeracion'  => 'nullable|boolean',
            // Lo ya entregado: si vuelve al inventario (venta repetida o de
            // prueba) o no se toca. Por defecto vuelve.
            'devolver_entregado' => 'nullable|boolean',
        ]);
        $usuario = $request->user();
        $orden->loadMissing('items', 'cliente:id,nombre');

        $revision = $this->revisarEliminacion($orden);
        if ($revision['bloqueos']) {
            return response()->json(['message' => $revision['bloqueos'][0], 'bloqueos' => $revision['bloqueos']], 422);
        }

        $correr     = $request->boolean('correr_numeracion');
        $devolver   = $request->boolean('devolver_entregado', true);
        $referencia = $orden->referencia;
        $corridas   = [];

        DB::transaction(function () use ($orden, $usuario, $correr, $devolver, $data, $referencia, $revision, &$corridas) {
            $estado = $orden->estado;

            // La foto de cómo estaba, antes de tocar nada.
            $foto = $orden->fresh(['items.producto:id,nombre', 'pagos', 'cliente:id,nombre',
                                   'vendedor:id,nombre', 'tienda:id,nombre'])?->toArray() ?? [];
            $foto['comisiones'] = Comision::where('orden_id', $orden->id)->get()->makeVisible('reglas_usadas')->toArray();

            foreach ($orden->items as $item) {
                if ($item->devuelto_en || ! $item->producto_id) continue;

                // Lo que falta por entregar sigue apartado: se suelta, igual
                // que al cancelar. Solo lo que de verdad apartó la orden.
                if (! $item->es_personalizado && ! $item->producto_unico
                    && ! in_array($estado, Orden::ESTADOS_SIN_RESERVA, true)) {
                    self::soltarApartadoItem($orden, $item, $usuario, "Orden {$referencia} eliminada", $item->pendienteEntregar());
                }

                // Lo que ya salió vuelve a la bodega si se pidió, como libre.
                // Es el espejo de lo que la entrega sacó (EntregaService).
                $entregado = (int) $item->cantidad_entregada;
                if ($devolver && $entregado > 0 && ! $item->es_personalizado) {
                    self::devolverEntregadoItem($orden, $item, $usuario, $entregado, "Orden {$referencia} eliminada: vuelve lo entregado");
                }
            }

            $itemIds       = $orden->items->pluck('id');
            $produccionIds = Produccion::whereIn('orden_item_id', $itemIds)->pluck('id');

            if ($estado !== 'cancelado'
                && Produccion::whereIn('id', $produccionIds)->whereNotIn('estado', ['cancelado', 'entregado'])->exists()) {
                \App\Services\AvisoProduccion::ordenCancelada($orden, $usuario);
            }
            ConsumoTelas::liberarOrden($orden);

            // El número: si se corre, antes de borrar, que es cuando la orden
            // todavía lo tiene.
            if ($correr) {
                $corridas = NumeracionOrdenes::liberarYCorrer($orden, $usuario);
            }

            // La constancia, antes de que desaparezca.
            $foto['devolvio_entregado'] = $devolver;
            DB::table('ordenes_eliminadas')->insert([
                'orden_id'        => $orden->id,
                'referencia'      => $referencia,
                'cliente_nombre'  => $orden->cliente?->nombre,
                'vendedor_id'     => $orden->vendedor_id,
                'tienda_id'       => $orden->tienda_id,
                'estado'          => $estado,
                'valor_total'     => $orden->valor_total,
                'pagado'          => $revision['pagado'],
                'numeracion'      => $correr ? 'correr' : 'hueco',
                'corridas'        => json_encode($corridas, JSON_UNESCAPED_UNICODE),
                'motivo'          => $data['motivo'],
                'eliminada_por_id'=> $usuario->id,
                'datos'           => json_encode($foto, JSON_UNESCAPED_UNICODE),
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);

            // Lo que cuelga de la orden y no se borra solo.
            // Las piezas del taller se van con la orden, también las canceladas.
            Produccion::borrarConLoQueCuelga($produccionIds);
            DespachoItem::where('orden_id', $orden->id)->delete();
            Comision::where('orden_id', $orden->id)->delete();
            Pago::borrarDeLaOrden($orden->id, "Orden {$referencia} eliminada: {$data['motivo']}");
            OrdenItem::whereIn('id', $itemIds)->delete();
            $orden->delete();
        });

        event(new OrdenActualizada($orden->id, (int) $orden->tienda_id, 'eliminada', $orden->cliente?->nombre ?? ''));

        Log::info("Orden {$referencia} (#{$orden->id}) eliminada por {$usuario->nombre}: {$data['motivo']}");

        return response()->json([
            'message'  => $correr
                ? ($corridas ? "Orden {$referencia} eliminada. Se corrieron " . count($corridas) . ' orden(es).' : "Orden {$referencia} eliminada.")
                : "Orden {$referencia} eliminada. Su número queda como hueco.",
            'corridas' => $corridas,
        ]);
    }

    /**
     * DELETE /api/ordenes/{id}
     *
     * Solo borradores. Un borrador nunca fue una venta —no tiene consecutivo, no
     * generó comisión ni producción—, así que no hay nada que conservar: dejarlo
     * cancelado en la lista es basura. Se libera el inventario que tenía apartado.
     *
     * También borra los borradores que ya quedaron cancelados antes de que
     * existiera este endpoint: son los que ensucian la lista de órdenes.
     */
    public function destroy(Request $request, int $id)
    {
        $usuario = $request->user();
        $orden   = Orden::with('items')->findOrFail($id);

        // Un borrador cancelado nunca fue venta: sin consecutivo, sin serie y sin
        // un peso cobrado. Con cualquiera de esas tres cosas sí hubo operación.
        $borradorCancelado = $orden->estado === 'cancelado'
            && $orden->numero_orden === null
            && $orden->serie === null
            && $orden->cotizacion_numero === null
            && $orden->pagos()->count() === 0;

        if ($orden->estado !== 'borrador' && ! $borradorCancelado) {
            // Una venta de verdad solo la borra un supervisor, y por su propio
            // camino: suelta lo que tenía, deja constancia y decide qué pasa
            // con el número.
            if ($usuario->rol === 'supervisor') {
                return $this->eliminarOrden($request, $orden);
            }

            return response()->json([
                'message' => 'Solo se pueden eliminar borradores. Una orden confirmada se cancela, no se borra.',
            ], 422);
        }

        if ($usuario->rol !== 'supervisor' && $orden->vendedor_id !== $usuario->id) {
            return response()->json(['message' => 'Solo puedes eliminar tus propios borradores.'], 403);
        }

        // Un borrador propiamente dicho (todavía en estado `borrador`) nunca
        // reservó nada — no hay que soltar. Solo se libera si es un ex-borrador
        // que se confirmó y luego se canceló SIN que la cancelación ya lo
        // hubiera soltado; ese caso ya lo cubre `$borradorCancelado`.
        $noSuelta = $borradorCancelado || $orden->estado === 'borrador';

        DB::transaction(function () use ($orden, $usuario, $noSuelta) {
            // Devolver al stock lo que el borrador tenía apartado. Si ya estaba
            // cancelado la reserva se liberó en ese momento: hacerlo otra vez
            // dejaría el cantidad_reservada en negativo.
            foreach ($noSuelta ? [] : $orden->items as $item) {
                if ($item->es_personalizado || ! $item->producto_id) continue;

                $origenId = $item->tienda_origen_id ?? $orden->tienda_id;

                if ($item->variante_id) {
                    InventarioVariante::where('variante_id', $item->variante_id)
                        ->where('tienda_id', $origenId)
                        ->decrement('cantidad_reservada', $item->cantidad);

                    if ($item->combo_config_id) {
                        InventarioVarianteCombinacion::where('variante_id', $item->variante_id)
                            ->where('config_id', $item->combo_config_id)
                            ->where('tienda_id', $origenId)
                            ->decrement('cantidad_reservada', $item->cantidad);
                    }
                }

                Inventario::where('producto_id', $item->producto_id)
                    ->where('tienda_id', $origenId)
                    ->decrement('cantidad_reservada', $item->cantidad);

                InventarioMovimiento::create([
                    'producto_id' => $item->producto_id,
                    'tienda_id'   => $origenId,
                    'tipo'        => 'liberacion',
                    'cantidad'    => $item->cantidad,
                    'motivo'      => "Borrador eliminado (orden interna #{$orden->id})",
                    'usuario_id'  => $usuario->id,
                ]);
            }

            // Un borrador no apartó tela y una cancelada ya la soltó, pero
            // se comprueba igual: al borrar los ítems sus reservas se van
            // con ellos, y una viva se llevaría los metros apartados.
            ConsumoTelas::liberarOrden($orden);

            $itemIds = $orden->items->pluck('id');
            Produccion::borrarConLoQueCuelga(Produccion::whereIn('orden_item_id', $itemIds)->pluck('id'));
            DB::table('consultas_costo')->where('orden_id', $orden->id)->delete();
            DB::table('orden_ediciones')->where('orden_id', $orden->id)->delete();
            Pago::borrarDeLaOrden($orden->id, 'Borrador eliminado');
            OrdenItem::whereIn('id', $itemIds)->delete();
            $orden->delete();
        });

        return response()->json(['message' => 'Borrador eliminado.']);
    }

    /**
     * Grupo de numeración al que pertenece una tienda ('armenia', 'pereira' o
     * null si no está en ninguno). Lo usa también CotizacionController para
     * numerar las COT-N por grupo.
     */
    /**
     * GET /api/ordenes/{id}/numeracion?serie=FV2&correr=1
     *
     * Qué pasaría, sin tocar nada. Se muestra antes de aplicar porque correr
     * los consecutivos no se puede deshacer con un botón.
     */
    public function previsualizarNumeracion(Request $request, int $id)
    {
        $orden = $this->ordenParaNumeracion($request, $id);

        $data = $request->validate([
            'serie'  => ['required', Rule::in([Orden::SERIE_FV2, Orden::SERIE_RESTAURACION, Orden::SERIE_NORMAL])],
            'correr' => 'nullable|boolean',
        ]);

        return response()->json(NumeracionOrdenes::previsualizarConversion(
            $orden, $data['serie'], $request->boolean('correr')
        ));
    }

    /** POST /api/ordenes/{id}/numeracion/convertir */
    public function convertirSerie(Request $request, int $id)
    {
        $orden = $this->ordenParaNumeracion($request, $id);

        $data = $request->validate([
            'serie'  => ['required', Rule::in([Orden::SERIE_FV2, Orden::SERIE_RESTAURACION, Orden::SERIE_NORMAL])],
            'correr' => 'nullable|boolean',
            'motivo' => 'nullable|string|max:300',
        ]);

        $resultado = NumeracionOrdenes::convertir(
            $orden, $data['serie'], (bool) ($data['correr'] ?? false), $request->user(), $data['motivo'] ?? null
        );

        return response()->json($resultado);
    }

    /**
     * PATCH /api/ordenes/{id}/fecha-venta — la venta era del 31 y se subió el
     * 1 (usuario, 2026-11-20). Solo un super admin: mueve la venta de mes en
     * reportes, metas y bonificaciones. Ver App\Services\CambiarFechaDeVenta.
     */
    public function cambiarFechaVenta(Request $request, int $id)
    {
        $usuario = $request->user();
        if (! \App\Support\RangoDeUsuarios::esSuperAdmin($usuario)) {
            return response()->json(['message' => 'Solo un super admin puede cambiar la fecha de una venta.'], 403);
        }

        $data = $request->validate([
            'fecha'  => 'required|date_format:Y-m-d|after:2020-01-01',
            'motivo' => 'nullable|string|max:200',
        ]);

        $orden = Orden::findOrFail($id);
        $r = \App\Services\CambiarFechaDeVenta::aplicar($orden, $data['fecha'], $usuario, $data['motivo'] ?? null);

        return response()->json([
            'created_at' => $r['orden']->created_at,
            'avisos'     => $r['avisos'],
        ]);
    }

    /**
     * POST /api/ordenes/{id}/agregar-entregado
     *
     * Agregar a una orden ya entregada el producto que se le olvidó al
     * vendedor (solo super admin, usuario 2026-11-24). Ver
     * App\Services\AgregarProductoEntregado.
     */
    public function agregarProductoEntregado(Request $request, int $id)
    {
        $usuario = $request->user();
        if (! \App\Support\RangoDeUsuarios::esSuperAdmin($usuario)) {
            return response()->json(['message' => 'Solo un super admin puede agregar productos a una orden ya entregada.'], 403);
        }

        $data = $request->validate([
            'tipo'            => 'required|in:catalogo,otro',
            'producto_id'     => 'required_if:tipo,catalogo|nullable|integer|exists:productos,id',
            'variante_id'     => 'nullable|integer',
            'combo_config_id' => 'nullable|integer',
            'sale_de'         => 'required_if:tipo,catalogo|nullable|in:tienda,ninguna',
            'tienda_id'       => 'required_if:sale_de,tienda|nullable|integer|exists:tiendas,id',
            'nombre'          => 'required_if:tipo,otro|nullable|string|max:200',
            'cantidad'        => 'required|integer|min:1|max:999',
            'precio_unitario' => 'required|numeric|min:1',
            'motivo'          => 'required|string|min:3|max:300',
        ]);

        $orden = Orden::findOrFail($id);
        $r = \App\Services\AgregarProductoEntregado::aplicar($orden, $data, $usuario);

        return response()->json([
            'message' => 'Producto agregado. La orden queda entregada con un total de $' . number_format((float) $r['orden']->valor_total, 0, ',', '.') . '.',
            'avisos'  => $r['avisos'],
        ]);
    }

    /** PATCH /api/ordenes/{id}/numeracion — corregir el número a mano. */
    public function cambiarNumero(Request $request, int $id)
    {
        $orden = $this->ordenParaNumeracion($request, $id);

        $data = $request->validate([
            'numero_orden' => 'required|integer|min:1|max:99999999',
        ]);

        return response()->json(
            NumeracionOrdenes::cambiarNumero($orden, (int) $data['numero_orden'], $request->user())
        );
    }

    /**
     * Tocar consecutivos es solo del supervisor: es el talonario de la
     * empresa, y un número mal puesto se arrastra a facturación y comisiones.
     */
    private function ordenParaNumeracion(Request $request, int $id): Orden
    {
        if ($request->user()->rol !== 'supervisor') {
            abort(403, 'Solo un supervisor puede cambiar la numeración de una orden.');
        }

        return Orden::with('cliente:id,nombre')->findOrFail($id);
    }

    public static function grupoDeTienda(?int $tiendaId): ?string
    {
        if (! $tiendaId) return null;

        $tiendaNombre = DB::table('tiendas')->where('id', $tiendaId)->value('nombre');

        foreach (self::GRUPOS_SECUENCIA as $key => $nombres) {
            if (in_array($tiendaNombre, $nombres, true)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Numera una orden de serie especial (FV2-1, FV2-2...). Consecutivo propio
     * y global: no consume el número de orden normal, igual que se hacía a mano.
     */
    public static function asignarNumeroSerie(Orden $orden, string $serie = Orden::SERIE_FV2): void
    {
        $clave = strtolower($serie);

        DB::transaction(function () use ($orden, $serie, $clave) {
            $actual = DB::table('orden_secuencias')
                ->where('grupo', $clave)
                ->lockForUpdate()
                ->value('ultimo_numero');

            if ($actual === null) {
                DB::table('orden_secuencias')->insert(['grupo' => $clave, 'ultimo_numero' => 0]);
                $actual = 0;
            }

            $siguiente = $actual + 1;

            DB::table('orden_secuencias')
                ->where('grupo', $clave)
                ->update(['ultimo_numero' => $siguiente]);

            $orden->update([
                'serie'        => $serie,
                'serie_numero' => $siguiente,
                'numero_orden' => null,   // no gasta consecutivo normal
            ]);
        });
    }

    /**
     * ¿Toda la orden es restauración?
     *
     * Se consulta la tabla en vez de $orden->items para no depender de que la
     * relación esté cargada: aquí se decide el número, y equivocarse quema un
     * consecutivo que no se puede devolver.
     */
    public static function esSoloRestauracion(Orden $orden): bool
    {
        $total = OrdenItem::where('orden_id', $orden->id)->count();
        if ($total === 0) return false;

        $restauraciones = OrdenItem::where('orden_id', $orden->id)
            ->where('es_restauracion', true)->count();

        return $total === $restauraciones;
    }

    public static function asignarNumeroOrden(Orden $orden): void
    {
        // Las órdenes de serie especial llevan su propia numeración.
        // El FV2 se marca a mano, así que manda sobre lo demás.
        if ($orden->serie) {
            self::asignarNumeroSerie($orden, $orden->serie);
            return;
        }

        // Una restauración no es una venta de mueble: no gasta consecutivo de
        // venta, lleva el suyo (R-1092). Va aquí dentro y no en cada sitio que
        // numera —crear, confirmar cotización, completar borrador, destrabar—
        // para que ninguno se quede fuera por olvido.
        if (self::esSoloRestauracion($orden)) {
            self::asignarNumeroSerie($orden, Orden::SERIE_RESTAURACION);
            return;
        }

        $grupo = self::grupoDeTienda($orden->tienda_id);

        DB::transaction(function () use ($orden, $grupo) {
            if ($grupo) {
                // Incrementar contador atómico del grupo con bloqueo
                $actual = DB::table('orden_secuencias')
                    ->where('grupo', $grupo)
                    ->lockForUpdate()
                    ->value('ultimo_numero') ?? 0;

                $siguiente = $actual + 1;

                DB::table('orden_secuencias')
                    ->where('grupo', $grupo)
                    ->update(['ultimo_numero' => $siguiente]);

                $orden->update([
                    'numero_orden'    => $siguiente,
                    'grupo_secuencia' => $grupo,
                ]);
            } else {
                // Una tienda sin grupo no deberia existir. Si aparece —una nueva
                // que nadie asigno— antes se le daba MAX+1 sin reservarlo en
                // ninguna secuencia: el numero salia del rango de Armenia y la
                // siguiente venta de Armenia lo repetia. Paso de verdad con la
                // tienda de Independientes.
                //
                // Se usa el consecutivo de Armenia, que es de donde ese MAX
                // salia igualmente, pero reservandolo. Y se deja aviso para que
                // alguien la meta en su grupo.
                Log::warning('Orden de una tienda sin grupo de consecutivo: se numera con el de Armenia', [
                    'orden_id'  => $orden->id,
                    'tienda_id' => $orden->tienda_id,
                    'tienda'    => DB::table('tiendas')->where('id', $orden->tienda_id)->value('nombre'),
                ]);

                $actual = DB::table('orden_secuencias')->where('grupo', 'armenia')
                    ->lockForUpdate()->value('ultimo_numero') ?? 0;
                $siguiente = $actual + 1;
                DB::table('orden_secuencias')->where('grupo', 'armenia')
                    ->update(['ultimo_numero' => $siguiente]);
                $orden->update(['numero_orden' => $siguiente, 'grupo_secuencia' => 'armenia']);
            }
        });
    }

}
