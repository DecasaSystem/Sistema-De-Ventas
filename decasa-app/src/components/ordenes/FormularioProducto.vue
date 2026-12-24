<script setup>
/**
 * Un producto como se monta en Nueva orden, para meterlo en una orden que ya
 * existe. Es UNO SOLO para los dos casos (usuario, 2026-12-17: "es como si
 * estuviera montando una nueva orden pero dentro de otra orden"):
 *  - Editar orden, y su atajo "Cambiar" en la tarjeta de cada producto;
 *  - el cambio de algo que el cliente ya recibió (CambioProductoModal).
 *
 * Arriba se escoge cómo va (de una tienda, para fabricar, personalizado,
 * diseño especial, mueble único, restauración) y debajo sale lo que pide cada
 * uno. El v-model es la lista de lo ya agregado; `itemNuevoParaEnviar`
 * (utils/itemNuevo) lo pasa a lo que recibe el servidor, que también tiene una
 * sola puerta (AgregarItemsALaOrden). Un campo nuevo de producto va aquí, no en
 * una de las dos pantallas.
 */
import QuisisteDecir from '@/components/common/QuisisteDecir.vue'
import { ref, computed, watch, onMounted, nextTick } from 'vue'
import api from '@/api'
import { buscarProductos, getTiendas } from '@/api/ordenes'
import { getVariantes } from '@/api/inventario'
import { getReservaInfo } from '@/api/reserva'
import { getPromocionesVigentes } from '@/api/promociones'
import { useToast } from '@/composables/useToast'
import { useTelas } from '@/composables/useTelas'
import { useAuthStore } from '@/stores/auth'
import { hoyBogota } from '@/utils/fechas'
import { SPECS_TEMPLATES, resolverCategoria, camposParaModo, specsToDescripcion, extraerDimensiones } from '@/constants/specsConfig'
import { piezasDeOpcion, precioPieza, enJuegos } from '@/utils/juegos'
import { promoParaItem, rebajaDePromo, textoHasta } from '@/utils/promociones'
import { useAjustesSistema } from '@/utils/ajustesSistema'
import { describirTrabajo, trabajosParaFormulario } from '@/utils/trabajosRestauracion'
import { useAjustesDeclaracion, aplicaDeclaracion, limpiarFicha, faltaEnFicha } from '@/utils/declaracionEspeciales'
import { TRABAJOS_FABRICA, trabajoDe, trabajoInfo, esCambioTela, elegirTrabajoItem, getTelaSelection, telaResumidaCampo } from '@/utils/trabajosFabrica'
import { subirFoto } from '@/utils/subirFoto'
import { cloudinaryOpt } from '@/utils/cloudinary'
import { esVideo } from '@/utils/video'
import FichaEspecialEditor from '@/components/anexo/FichaEspecialEditor.vue'
import BocetoCanvas from '@/components/BocetoCanvas.vue'
import CotizadorIaItem from '@/components/ordenes/CotizadorIaItem.vue'
import TelaPicker from '@/components/ordenes/TelaPicker.vue'
import CampoOpciones from '@/components/common/CampoOpciones.vue'
import AvisoDiaCerrado from '@/components/common/AvisoDiaCerrado.vue'
import FechaSugeridaTaller from '@/components/common/FechaSugeridaTaller.vue'
import InputPesos from '@/components/common/InputPesos.vue'
import IconoS from '@/components/common/IconoS.vue'
import AgregarVideo from '@/components/common/AgregarVideo.vue'
import {
  XMarkIcon, SparklesIcon, MagnifyingGlassIcon, PlusIcon, PhotoIcon, WrenchScrewdriverIcon, GiftIcon,
  BuildingStorefrontIcon, PlayIcon, PencilIcon, CubeIcon, PaintBrushIcon,
} from '@heroicons/vue/24/outline'
import { modoEspecificacion } from '@/utils/soloNumeros'

const props = defineProps({
  orden: { type: Object, required: true },
  // La fecha con que arranca cada producto (la prometida de la orden).
  fechaBase: { type: String, default: '' },
  // En un cambio, cuántos se están cambiando. En piezas, como los guarda la orden.
  cantidadInicial: { type: Number, default: 1 },
  // Una venta no lleva restauraciones: en el cambio de algo entregado no se ofrece.
  conRestauracion: { type: Boolean, default: true },
  // Lo que se cobra tiene que llevar precio (con $0 lo que va al taller dejaría
  // la orden esperando cotización).
  exigePrecio: { type: Boolean, default: false },
})
const itemsNuevos = defineModel({ type: Array, default: () => [] })

const toast = useToast()
const auth  = useAuthStore()
// Las fechas prometidas no se escogen en un día que ya pasó (hoy en Colombia).
const hoyMin = hoyBogota()
const { cargarTelas } = useTelas()

function pesos(v) {
  return new Intl.NumberFormat('es-CO').format(Math.round(Number(v) || 0))
}

// ── Cómo va: lo primero que se escoge ────────────────────────────────────────
// Antes el modo (para fabricar, personalizar) solo salía después de buscar el
// producto, y parecía que no se podía (usuario, 2026-12-17).
const OPCIONES = computed(() => [
  { k: 'stock',         t: 'Del catálogo',    d: 'Ya está hecho: sale de una tienda',     icon: BuildingStorefrontIcon },
  { k: 'fabricar',      t: 'Para fabricar',   d: 'Del catálogo, lo hace el taller',       icon: WrenchScrewdriverIcon },
  { k: 'personalizado', t: 'Personalizado',   d: 'Del catálogo con otra tela, medida…',   icon: SparklesIcon },
  { k: 'especial',      t: 'Diseño especial', d: 'No está en el catálogo, se fabrica',    icon: PencilIcon },
  { k: 'unico',         t: 'Mueble único',    d: 'Ya está hecho y no está en inventario', icon: CubeIcon },
  ...(props.conRestauracion
    ? [{ k: 'restauracion', t: 'Restauración', d: 'Mueble del cliente para restaurar',    icon: PaintBrushIcon }] : []),
])
const comoVa = ref('stock')
const esDeCatalogo = computed(() => ['stock', 'fabricar', 'personalizado'].includes(comoVa.value))

function escogerComoVa(k) {
  comoVa.value = k
  if (!esDeCatalogo.value) alPrincipio()
  if (k === 'restauracion') return iniciarRestauracion()
  if (k === 'especial' || k === 'unico') {
    iniciarDisenoEspecial()
    nuevoItem.value.producto_unico = k === 'unico'
  }
}

// Al pasar de escoger a llenar (o al agregar), el formulario cambia de alto y
// la hoja se quedaba a la mitad: se vuelve al principio de esta parte.
const raiz = ref(null)
function alPrincipio() {
  nextTick(() => raiz.value?.scrollIntoView({ block: 'start', behavior: 'smooth' }))
}

/** Empezar otra vez: otro producto u otra forma. */
function limpiar(como = 'stock') {
  nuevoItem.value = nuevoItemVacio()
  nuevoVariantes.value = []
  nuevoVCGrupos.value  = []
  nuevoVCSelec.value   = {}
  nuevoQuery.value = ''
  nuevoResultados.value = []
  trabajoPropioNuevo.value = ''
  dibujando.value = false
  dibujo.value = null
  stockPorTienda.value = []
  comoVa.value = como
}

const nuevoQuery      = ref('')
const nuevoResultados = ref([])
const nuevoBuscando   = ref(false)
const nuevoBuscado    = ref(false)   // ya contestó la búsqueda de lo que está escrito
// "Agregar producto" es como agregarlo desde cero en Nueva orden (usuario,
// 2026-12-01: "necesito todos los campos"): tela o medida, juego o pieza,
// promoción de la tienda, descuento propio, obsequio, fecha prometida, mueble
// único, trabajos de la restauración y la ficha de la declaración. Antes solo
// se podía poner precio y cantidad, y lo demás había que corregirlo después.
const ajustesSistema     = useAjustesSistema()
const ajustesDeclaracion = useAjustesDeclaracion()
// "Tela por definir" se puede apagar en Gestión → Ajustes (como en Nueva orden).
const pideTela = computed(() => ajustesSistema.value.tela_por_definir !== false)

function nuevoItemVacio() {
  return {
    producto_id: null, producto_nombre: '', producto_categoria: null, personalizable: false,
    es_custom: false, nombre_custom: '', categoria_custom: '',
    // Mueble que trae el cliente: es un ítem fuera de catálogo (es_custom) más
    // esta marca, que lo separa de un "diseño especial" y lo hace aparecer en
    // el módulo de Restauración.
    es_restauracion: false, descripcion_trabajo: '',
    // Los trabajos de la restauración, de la lista de Gestión → Ajustes, cada
    // uno con su cantidad; `descripcion_trabajo` queda como notas. Se juntan en
    // un solo texto al agregar (utils/trabajosRestauracion.js).
    trabajos: trabajosParaFormulario(ajustesSistema.value.trabajos_restauracion),
    // Diseño especial que ya está hecho (mueble único): no va al taller ni
    // sale del inventario.
    producto_unico: false,
    // Obsequio: el ítem vale $0 pero igual sale del inventario
    _regalo: false,
    // 'stock' | 'personalizado' | 'fabricar' | 'retapizar' (para productos de
    // catálogo). 'retapizar' es stock que además pasa por la fábrica a
    // cambiarle la tela: reserva como stock y produce como personalizado.
    modo: 'stock',
    variante_id: null, variante_label: '', combo_config_id: null, _config_ids: [],
    // Qué fila del selector se eligió: undefined = todavía nada, 'ninguna' =
    // "sin especificar tela" a propósito. Igual que en Nueva orden, no elegir
    // no puede ser lo que pasa por darle a Agregar sin mirar.
    _eleccion: undefined,
    // Se sabe la medida, la tela se escoge después desde la orden.
    tela_por_definir: false,
    // El primero de un cambio arranca con las que se cambian. Vienen en piezas:
    // si el producto va en juego se pasan a juegos (aplicarJuegoNuevo).
    cantidad: itemsNuevos.value.length ? 1 : Math.max(1, props.cantidadInicial || 1),
    _en_piezas: !itemsNuevos.value.length && props.cantidadInicial > 1, _precio_en_piezas: false,
    precio_unitario: '', stock_libre: null, _stockBase: null,
    // El producto como llega de la búsqueda: dice si se vende en juego.
    _producto: null,
    _piezas_por_juego: 0, _por_juego: true, _precio_juego: null, _precio_pieza: null,
    // Descuento propio del producto: en pesos por unidad o en %.
    _descuento_modo: 'monto', _descuento_valor: 0,
    // La fecha que se le promete por este producto; arranca con la de la orden.
    fecha_entrega_prom: props.fechaBase >= hoyMin ? props.fechaBase : '',
    specs: {}, specs_notas: '', _telaSelections: {},
    // La ficha que el cliente aprueba en la declaración de diseños especiales.
    ficha_especial: {},
    boceto_urls: [], _subiendo: false,
  }
}

// Variantes del producto elegido, como las ve Nueva orden (`para_venta`):
// tela, tela × medida, talla y la medida sin tela ("1.40 · tela por definir").
const nuevoVariantes         = ref([])
const nuevoCargandoVariantes = ref(false)

// Variantes configurables (medidas, versiones): grupos de opciones con precio
const nuevoVCGrupos = ref([])
const nuevoVCSelec  = ref({})   // { tipo_variante_id: { config_id, opcion_nombre, tipo_nombre, precio_adicional, stock } }

function claveVariante(v) {
  return v._config_id ? `c${v._config_id}-v${v.id ?? 'x'}` : `v${v.id}`
}

/** Lo que se escribe en la orden de esa fila (el mismo texto de Nueva orden). */
function textoVariante(v) {
  if (v._tela_por_definir) return pideTela.value ? `${v._config_label} · tela por definir` : v._config_label
  if (v.medida) return v.medida
  return [v.marca, v.marca_tela, v.nombre_color, v._config_label].filter(Boolean).join(' · ')
}

function limpiarVarianteNuevo() {
  const n = nuevoItem.value
  n._eleccion        = undefined
  n.variante_id      = null
  n.variante_label   = ''
  n.combo_config_id  = null
  n._config_ids      = []
  n.tela_por_definir = false
  nuevoVCSelec.value = {}
  if (n._stockBase != null) n.stock_libre = n._stockBase
}

async function cargarVariantesNuevo() {
  nuevoVariantes.value = []
  nuevoVCGrupos.value  = []
  limpiarVarianteNuevo()
  const id = nuevoItem.value.producto_id
  if (!id) return
  nuevoCargandoVariantes.value = true
  try {
    const [telas, vc] = await Promise.all([
      getVariantes(id, nuevoTiendaOrigen.value, false, true).then(r => r.data ?? []).catch(() => []),
      api.get(`/productos/${id}/variante-configs`, { params: { tienda_id: nuevoTiendaOrigen.value } })
        .then(r => r.data ?? []).catch(() => []),
    ])
    if (nuevoItem.value.producto_id !== id) return   // se cambió de producto mientras cargaba
    nuevoVariantes.value = telas
    nuevoVCGrupos.value  = vc.filter(g => g.items?.length)
  } finally {
    nuevoCargandoVariantes.value = false
  }
}

// De stock: se escoge la fila con existencias (tela, medida). Para fabricar o
// personalizar: la versión que se va a hacer (medida), sin mirar el stock.
const nuevoMuestraFilas  = computed(() => nuevoEsStock.value && nuevoVariantes.value.length > 0)
const nuevoMuestraGrupos = computed(() =>
  !nuevoItem.value.es_custom && nuevoVCGrupos.value.length > 0
  && (!nuevoEsStock.value || !nuevoVariantes.value.length)
)

// ¿Ya se eligió una opción en cada grupo?
const nuevoVCCompleto = computed(() =>
  nuevoVCGrupos.value.length > 0 && nuevoVCGrupos.value.every(g => nuevoVCSelec.value[g.tipo_variante_id])
)

/** Una fila del selector que no se puede vender (sin existencias). */
function filaSinStock(v) {
  return !nuevoItem.value._producto?.tiene_tallas && !v.personalizable && (v.stock_libre ?? 0) <= 0
}

// No se puede agregar un producto de stock sin stock disponible (usar "Para fabricar").
const nuevoSinStock = computed(() =>
  nuevoEsStock.value &&
  !!nuevoItem.value.producto_id &&
  nuevoItem.value.stock_libre != null &&
  nuevoItem.value.stock_libre <= 0
)

function elegirVarianteNuevo(v) {
  const n = nuevoItem.value
  if (!v) {
    // "Sin especificar tela": la orden saldrá sin decirla.
    limpiarVarianteNuevo()
    n._eleccion = 'ninguna'
    if (n._producto?.precio_base != null) n.precio_unitario = Number(n._producto.precio_base)
    aplicarJuegoNuevo()
    return
  }
  n._eleccion        = claveVariante(v)
  n.variante_id      = v.id ?? null
  n.combo_config_id  = v._config_id ?? null
  n._config_ids      = v._config_id ? [v._config_id] : []
  n.tela_por_definir = !!v._tela_por_definir && pideTela.value
  n.variante_label   = textoVariante(v)
  n.stock_libre      = v.stock_libre ?? 0
  if (v.precio_variante != null) n.precio_unitario = Number(v.precio_variante)
  aplicarJuegoNuevo()
}

function elegirOpcionVC(grupo, item) {
  const ya = nuevoVCSelec.value[grupo.tipo_variante_id]?.config_id === item.id
  const sel = { ...nuevoVCSelec.value }
  // En lo que se fabrica la versión es opcional: tocarla otra vez la quita.
  if (ya && !nuevoEsStock.value) delete sel[grupo.tipo_variante_id]
  else sel[grupo.tipo_variante_id] = {
    config_id: item.id,
    opcion_nombre: item.opcion_nombre,
    tipo_nombre: grupo.tipo?.nombre ?? '',
    precio_adicional: Number(item.precio_adicional ?? 0),
    stock: Number(item.stock_disponible ?? 0),
  }
  nuevoVCSelec.value = sel
  aplicarVCaItem()
}

// Vuelca la selección de opciones al ítem nuevo (label y precio). El stock del
// ítem queda en el stock base del producto (igual que Nueva Orden).
function aplicarVCaItem() {
  const n = nuevoItem.value
  const sels = Object.values(nuevoVCSelec.value)
  // Sólo el valor ("1.60"): el tipo se llama "Cama Miami medidas" y repetirlo
  // al lado del producto estorba. Igual que en Nueva Orden.
  n.variante_label = sels.map(s => s.opcion_nombre).join(' · ')
  // La casilla de la orden admite una sola opción; con dos elegidas se guarda
  // sólo el texto, que sí las lleva todas.
  n.combo_config_id = sels.length === 1 ? (sels[0].config_id ?? null) : null
  n._config_ids     = sels.map(s => s.config_id).filter(Boolean)
  n._eleccion       = sels.length ? 'grupos' : undefined
  const adic = sels.reduce((sum, s) => sum + (s.precio_adicional || 0), 0)
  if (adic > 0) n.precio_unitario = adic
  else if (n._producto?.precio_base != null) n.precio_unitario = Number(n._producto.precio_base)
  aplicarJuegoNuevo()
}

// ── Producto que se vende en juego (mesas de noche de a 2) ───────────────────
// Se trabaja en la unidad que se escoja —juegos o piezas sueltas— y al guardar
// todo pasa a piezas, que es como se cuenta el stock (ver utils/juegos.js).
function aplicarJuegoNuevo() {
  const n = nuevoItem.value
  const k = n.es_custom ? 0 : piezasDeOpcion(n._producto, n.combo_config_id)
  const eraPieza = n._piezas_por_juego && !n._por_juego
  if (!k) {
    n._piezas_por_juego = 0
    n._por_juego = true
    return
  }
  n._piezas_por_juego = k
  n._por_juego        = true
  // Lo que venía de la orden está en piezas; aquí se trabaja en juegos.
  if (n._en_piezas) {
    n._en_piezas = false
    n.cantidad = Math.max(1, Math.floor((parseInt(n.cantidad) || 1) / k))
  }
  if (n._precio_en_piezas) {
    n._precio_en_piezas = false
    n.precio_unitario = Math.round((Number(n.precio_unitario) || 0) * k)
  }
  n._precio_juego     = Number(n.precio_unitario) || 0
  n._precio_pieza     = precioPieza(n._producto, n._precio_juego, n.combo_config_id)
  if (eraPieza) {
    n._por_juego = false
    n.precio_unitario = n._precio_pieza
  }
}

/** Pasar entre "juego completo" y "piezas sueltas": cantidad y precio cambian de unidad. */
function cambiarModoJuegoNuevo(porJuego) {
  const n = nuevoItem.value
  const k = n._piezas_por_juego
  if (!k || n._por_juego === porJuego) return
  if (!porJuego) {
    // El precio del juego es el que haya quedado escrito.
    n._precio_juego = Number(n.precio_unitario) || 0
    n._precio_pieza = precioPieza(n._producto, n._precio_juego, n.combo_config_id)
  }
  const cant = parseInt(n.cantidad) || 1
  n.cantidad        = porJuego ? Math.max(1, Math.floor(cant / k)) : cant * k
  n.precio_unitario = porJuego ? n._precio_juego : n._precio_pieza
  if ((n._descuento_modo ?? 'monto') === 'monto' && Number(n._descuento_valor)) {
    n._descuento_valor = porJuego ? Number(n._descuento_valor) * k : Math.round(Number(n._descuento_valor) / k)
  }
  n._por_juego = porJuego
}

/** Cuántas piezas salen del inventario con la cantidad escrita. */
function piezasDelNuevo(n) {
  const cant = parseInt(n.cantidad) || 1
  return n._piezas_por_juego && n._por_juego ? cant * n._piezas_por_juego : cant
}

// ── Promoción de la tienda (Inventario → Promociones) ─────────────────────────
// La de la tienda de la orden, como al venderlo; la pone el sistema, y el
// descuento propio se aplica sobre lo que queda.
const promocionesVigentes = ref([])
let pedidoPromos = 0
async function cargarPromociones(tiendaDeLaOrden) {
  const este = ++pedidoPromos
  if (!tiendaDeLaOrden) { promocionesVigentes.value = []; return }
  try {
    const { data } = await getPromocionesVigentes(tiendaDeLaOrden)
    if (este === pedidoPromos) promocionesVigentes.value = data ?? []
  } catch {
    if (este === pedidoPromos) promocionesVigentes.value = []
  }
}

/** El ítem nuevo con la forma que entienden las promociones (utils/promociones). */
function lineaDePromo(n) {
  return {
    producto_id:       n.es_custom ? null : n.producto_id,
    variante_id:       n.variante_id,
    _config_id:        n.combo_config_id,
    _config_ids:       n._config_ids ?? [],
    _regalo:           n._regalo,
    _es_restauracion:  n.es_restauracion,
    es_personalizado:  n.es_custom || n.modo === 'personalizado' || n.modo === 'fabricar',
    _fabricar_pedido:  n.modo === 'fabricar',
    _piezas_por_juego: n._piezas_por_juego,
    _por_juego:        n._por_juego,
    precio_unitario:   Number(n.precio_unitario) || 0,
    cantidad:          Number(n.cantidad) || 1,
    // De qué tienda sale: la pieza puntual solo aplica si sale de la suya.
    tienda_origen_id:  nuevoTiendaOrigen.value ?? props.orden.tienda_id,
  }
}
function promoNuevo(n = nuevoItem.value) {
  return promoParaItem(promocionesVigentes.value, lineaDePromo(n), props.orden.tienda_id)
}
function precioConPromoNuevo(n = nuevoItem.value) {
  return Math.max(0, (Number(n.precio_unitario) || 0) - rebajaDePromo(promoNuevo(n), lineaDePromo(n)))
}
/** Lo que paga el cliente por unidad: promoción y después el descuento propio. */
function precioFinalNuevo(n = nuevoItem.value) {
  if (n._regalo) return 0
  const base  = precioConPromoNuevo(n)
  const valor = Number(n._descuento_valor) || 0
  if (!valor) return base
  const rebaja = (n._descuento_modo ?? 'monto') === 'pct'
    ? Math.round(base * Math.min(valor, 100) / 100)
    : Math.round(valor)
  return Math.max(0, base - rebaja)
}

// ── Trabajos de la restauración ──────────────────────────────────────────────
const trabajoPropioNuevo = ref('')
function marcarTrabajoNuevo(t) {
  t.marcado = !t.marcado
  if (t.marcado) t.cantidad = Math.max(1, Math.floor(Number(nuevoItem.value.cantidad) || 1))
}
function agregarTrabajoPropioNuevo() {
  const nombre = trabajoPropioNuevo.value.trim()
  if (!nombre) return
  const n = nuevoItem.value
  n.trabajos ??= []
  const ya = n.trabajos.find(t => t.nombre.toLowerCase() === nombre.toLowerCase())
  if (ya) { if (!ya.marcado) marcarTrabajoNuevo(ya) }
  else n.trabajos.push({ nombre, marcado: true, cantidad: Math.max(1, Math.floor(Number(n.cantidad) || 1)), propio: true })
  trabajoPropioNuevo.value = ''
}
function quitarTrabajoPropioNuevo(i) {
  nuevoItem.value.trabajos.splice(i, 1)
}
const trabajoRestauracionNuevo = computed(() => {
  const n = nuevoItem.value
  return describirTrabajo(n.trabajos, n.descripcion_trabajo, n.cantidad)
})

// ── Declaración de diseños especiales ────────────────────────────────────────
// Lo que no está en el catálogo (y lo personalizado, si está prendido en
// Gestión → Ajustes) lleva una ficha que el cliente aprueba.
const nuevoTipoItem = computed(() => {
  const n = nuevoItem.value
  if (n.es_restauracion) return 'restauracion'
  if (n.es_custom) return n.producto_unico ? 'producto_unico' : 'diseno_especial'
  if (n.modo === 'personalizado') return 'personalizado'
  if (n.modo === 'fabricar') return 'fabricar'
  if (n.modo === 'retapizar') return 'retapizar'
  return 'catalogo'
})
const nuevoPideFicha = computed(() => aplicaDeclaracion(nuevoTipoItem.value, ajustesDeclaracion.value))

/** Cambiar entre stock / personalizar / fabricar / llevar a fábrica. */
function cambiarModoNuevo(modo) {
  const n = nuevoItem.value
  if (n.modo === modo) return
  n.modo = modo
  // Lo elegido para un modo no vale para el otro (la tela con stock no es la
  // versión que se fabrica): se vuelve a escoger, con el precio del producto.
  limpiarVarianteNuevo()
  if (n._producto?.precio_base != null) n.precio_unitario = Number(n._producto.precio_base)
  aplicarJuegoNuevo()
}
const nuevoItem        = ref(nuevoItemVacio())
const nuevoTiendaOrigen = ref(props.orden.tienda_id ?? null)   // tienda de la que sale el stock

// Si cambian cuántas devuelve antes de escoger el producto, la cantidad la sigue.
watch(() => props.cantidadInicial, (n) => {
  if (!hayPendiente.value && !itemsNuevos.value.length) {
    nuevoItem.value.cantidad   = Math.max(1, n || 1)
    nuevoItem.value._en_piezas = n > 1
  }
})

// La Bodega Fábrica no viene en /tiendas: ese endpoint filtra es_fabrica. Se
// pide aparte y se agrega a mano al selector, igual que en Nueva Orden, para
// poder sacar de la reserva un producto que en la tienda ya no hay.
const fabricaId     = ref(null)
const tiendasLista  = ref([])
const tiendasOrigen = computed(() => tiendasLista.value.filter(t => !t.es_independientes))

onMounted(() => {
  cargarTelas()
  // Las promociones son las de la tienda de la venta, como al crearla.
  cargarPromociones(props.orden.tienda_id)
  getTiendas().then(r => { tiendasLista.value = r.data }).catch(() => {})
  getReservaInfo().then(r => { fabricaId.value = r.data.id }).catch(() => {})
})

// ── En qué tiendas hay ───────────────────────────────────────────────────────
// Libres de verdad en cada una, para no ir tienda por tienda. El servidor solo
// se lo deja ver a quien decide garantías o a un super admin; los demás escogen
// la tienda en la lista.
const stockPorTienda = ref([])
const veTodasLasTiendas = computed(() => {
  const u = auth.usuario
  return u?.rol === 'supervisor' || !!u?.gestiona_produccion || !!u?.es_super_admin
})
const sinEnNinguna = ref(false)
let pedidoStock = 0
async function cargarStockPorTienda() {
  const yo = ++pedidoStock
  const n = nuevoItem.value
  sinEnNinguna.value = false
  if (!veTodasLasTiendas.value || !nuevoEsStock.value || !n.producto_id) { stockPorTienda.value = []; return }
  try {
    const { data } = await api.get('/garantias/stock', {
      params: { producto_id: n.producto_id, variante_id: n.variante_id || undefined, combo_config_id: n.combo_config_id || undefined },
      silencioso: true,
    })
    if (yo !== pedidoStock) return
    stockPorTienda.value = (data.tiendas ?? []).filter(t => t.libres > 0)
    sinEnNinguna.value = !stockPorTienda.value.length
  } catch {
    if (yo === pedidoStock) stockPorTienda.value = []
  }
}

// La lista llega después de abrir (o la cambió un supervisor): se agregan los
// que falten sin tocar lo marcado.
watch(() => ajustesSistema.value.trabajos_restauracion, (nombres) => {
  const n = nuevoItem.value
  n.trabajos ??= []
  for (const nombre of nombres ?? []) {
    if (!n.trabajos.some(t => t.nombre.toLowerCase() === nombre.toLowerCase())) {
      n.trabajos.push({ nombre, marcado: false, cantidad: parseInt(n.cantidad) || 1, propio: false })
    }
  }
})
// Ningún trabajo puede ser para más unidades de las que trae el cliente.
watch(() => nuevoItem.value.cantidad, (nueva, vieja) => {
  if (!nuevoItem.value.es_restauracion) return
  const k = Math.max(1, Math.floor(Number(nueva) || 1))
  for (const t of nuevoItem.value.trabajos ?? []) {
    if (t.cantidad > k || t.cantidad === Number(vieja)) t.cantidad = k
  }
})


// Al cambiar la tienda origen, refrescar el stock del producto seleccionado.
async function refrescarStockNuevo() {
  if (!nuevoItem.value.producto_id || !nuevoTiendaOrigen.value) return
  try {
    const { data } = await api.get(`/productos/${nuevoItem.value.producto_id}`, { params: { tienda_id: nuevoTiendaOrigen.value } })
    nuevoItem.value.stock_libre = (data.stock_disponible ?? 0) - (data.stock_reservado ?? 0)
    nuevoItem.value._stockBase  = nuevoItem.value.stock_libre
    // Con el producto completo se sabe si va en juego (y si lleva tallas).
    nuevoItem.value._producto   = data
    nuevoItem.value.personalizable = nuevoItem.value.personalizable || !!data.personalizable
  } catch {}
  // Las variantes y su stock dependen de la tienda → recargar. Si lo elegido
  // también está en la otra tienda, se queda elegido (y el precio escrito).
  const elegida = nuevoItem.value._eleccion
  const precio  = nuevoItem.value.precio_unitario
  await cargarVariantesNuevo()
  const fila = elegida && nuevoVariantes.value.find(v => claveVariante(v) === elegida)
  if (fila && nuevoEsStock.value && !filaSinStock(fila)) {
    elegirVarianteNuevo(fila)
    if (precio !== '') nuevoItem.value.precio_unitario = precio
  }
  aplicarJuegoNuevo()
}
watch(nuevoTiendaOrigen, refrescarStockNuevo)
watch(() => [nuevoItem.value.producto_id, nuevoItem.value.modo, nuevoItem.value.variante_id, nuevoItem.value.combo_config_id], cargarStockPorTienda)

// Template de specs según la categoría del ítem nuevo (mismo criterio que al crear).
const nuevoTemplate = computed(() => {
  const nombre = nuevoItem.value.es_custom ? nuevoItem.value.nombre_custom : nuevoItem.value.producto_nombre
  const cat    = nuevoItem.value.es_custom ? nuevoItem.value.categoria_custom : nuevoItem.value.producto_categoria
  return SPECS_TEMPLATES[resolverCategoria(nombre, cat)] ?? SPECS_TEMPLATES['generico']
})
// ¿El ítem nuevo va a producción? (personalizado, para fabricar o diseño especial)
const nuevoEsProduccion = computed(() =>
  nuevoItem.value.es_custom || nuevoItem.value.modo === 'personalizado' || nuevoItem.value.modo === 'fabricar'
)
// ¿Es de stock? Sale de inventario y se le exige variante y existencias. El
// cambio de tela también: el sofá que se retapiza es uno que está en la tienda.
const nuevoEsStock = computed(() =>
  !nuevoItem.value.es_custom && (nuevoItem.value.modo === 'stock' || nuevoItem.value.modo === 'retapizar')
)
// ¿Lleva especificaciones para el taller? Lo que se fabrica sí; la
// restauración tiene sus trabajos y el mueble único no va a ningún taller.
const nuevoLlevaSpecs = computed(() => {
  const n = nuevoItem.value
  if (n.es_restauracion) return false
  if (n.es_custom) return !n.producto_unico
  return n.modo === 'personalizado' || n.modo === 'fabricar'
})
// Lo de catálogo pide siempre tela y medidas, como Nueva orden (es lo que casi
// siempre cambia), más lo que su plantilla deje cambiar. Antes las medidas no
// salían y en un comedor no salía nada. Un diseño nuevo pide la plantilla entera.
const DE_CATALOGO = [
  { key: 'tela',     label: 'Tela / color', type: 'text', useVariantes: true },
  { key: 'largo_cm', label: 'Largo', type: 'number', placeholder: '220', unit: 'cm', corto: true },
  { key: 'ancho_cm', label: 'Ancho', type: 'number', placeholder: '95',  unit: 'cm', corto: true },
  { key: 'alto_cm',  label: 'Alto',  type: 'number', placeholder: '88',  unit: 'cm', corto: true },
]
const nuevoCamposSpecs = computed(() => {
  if (nuevoItem.value.es_custom) return nuevoTemplate.value.campos
  const ya = DE_CATALOGO.map(c => c.key)
  return [...DE_CATALOGO, ...camposParaModo(nuevoTemplate.value, true).filter(c => !ya.includes(c.key) && !c.useVariantes)]
})

// Para la fecha que alcanza el taller (lo que se fabrica).
const mueblesParaElTaller = computed(() => {
  const n = nuevoItem.value
  if (!nuevoLlevaSpecs.value || !(n.producto_id || n.nombre_custom.trim())) return []
  return [{
    tipo: (n.es_custom ? resolverCategoria(n.nombre_custom, n.categoria_custom)
                       : resolverCategoria(n.producto_nombre, n.producto_categoria)) ?? 'generico',
    producto_id: n.producto_id || null,
    medida: n.variante_label || null,
    cantidad: piezasDelNuevo(n),
  }]
})

let nuevoDebounce = null
async function onBuscarNuevo(term) {
  nuevoQuery.value = term
  nuevoBuscado.value = false
  clearTimeout(nuevoDebounce)
  if (!term || term.length < 2) { nuevoResultados.value = []; return }
  nuevoDebounce = setTimeout(async () => {
    nuevoBuscando.value = true
    try {
      const { data } = await buscarProductos(term, nuevoTiendaOrigen.value)
      if (term !== nuevoQuery.value) return   // ya escribió otra cosa
      nuevoResultados.value = Array.isArray(data) ? data : (data.data ?? [])
      nuevoBuscado.value = true
    } catch { nuevoResultados.value = [] }
    finally { nuevoBuscando.value = false }
  }, 300)
}
function seleccionarNuevo(prod) {
  nuevoItem.value.producto_id        = prod.id
  nuevoItem.value.producto_nombre    = prod.nombre
  nuevoItem.value.producto_categoria = prod.categoria ?? null
  nuevoItem.value.personalizable     = !!prod.personalizable
  nuevoItem.value.precio_unitario    = prod.precio_base ?? ''
  nuevoItem.value.stock_libre        = (prod.stock_disponible ?? 0) - (prod.stock_reservado ?? 0)
  nuevoItem.value._stockBase         = nuevoItem.value.stock_libre
  nuevoItem.value._producto          = prod
  nuevoItem.value.es_custom          = false
  nuevoItem.value.modo               = comoVa.value
  alPrincipio()
  nuevoQuery.value     = ''
  nuevoResultados.value = []
  cargarVariantesNuevo()
  aplicarJuegoNuevo()
}
function iniciarDisenoEspecial() {
  nuevoItem.value = nuevoItemVacio()
  nuevoItem.value.es_custom = true
  nuevoQuery.value = ''
  nuevoResultados.value = []
}

/**
 * Obsequiar el ítem que se está agregando: queda en $0.
 *
 * Se guarda el precio que tenía para devolvérselo si lo desmarcan; si no,
 * marcar y desmarcar por error dejaba el producto en cero sin que se notara.
 */
function toggleRegaloNuevo() {
  const n = nuevoItem.value
  n._regalo = !n._regalo
  // El precio de lista se queda escrito (para devolvérselo si lo desmarcan):
  // lo que vale $0 es lo que se cobra (precioFinalNuevo). Un descuento
  // encima de un obsequio no significa nada.
  if (n._regalo) n._descuento_valor = 0
}


function iniciarRestauracion() {
  nuevoItem.value = nuevoItemVacio()
  nuevoItem.value.es_custom        = true
  nuevoItem.value.es_restauracion  = true
  nuevoItem.value.categoria_custom = 'Restauración'
  nuevoQuery.value = ''
  nuevoResultados.value = []
}

/** Las especificaciones como se guardan: con las telas elegidas, las notas y el trabajo. */
const specsNuevo = computed(() => {
  const n = nuevoItem.value
  // El mueble único no lleva: no va a ningún taller.
  if (n.es_custom && n.producto_unico) return {}
  const specs = { ...n.specs }
  for (const key of Object.keys(n._telaSelections ?? {})) {
    const tela = telaResumidaCampo(n, key)
    if (tela) specs[key] = tela
  }
  for (const k of Object.keys(specs)) {
    if (specs[k] === '' || specs[k] == null) delete specs[k]
  }
  if (n.specs_notas) specs.notas = n.specs_notas
  // El trabajo a realizar es lo que el taller necesita leer de una
  // restauración: los trabajos marcados con su cantidad y las notas.
  if (n.es_restauracion) {
    delete specs.notas
    if (trabajoRestauracionNuevo.value) specs.descripcion_trabajo = trabajoRestauracionNuevo.value
  }
  delete specs.trabajo
  if (!n.es_custom && n.modo === 'retapizar') {
    specs.trabajo = trabajoDe(n)
    // Un arreglo o un cambio de color no lleva tela nueva.
    if (!esCambioTela(n)) delete specs.tela
  }
  return specs
})

/** Lo que se le manda al cotizador de IA (lo mismo que Nueva orden). */
function paraCotizar() {
  const n = nuevoItem.value
  if (n.es_restauracion) {
    return {
      es_restauracion: true, nombre: n.nombre_custom,
      trabajo: trabajoRestauracionNuevo.value || '', cantidad: Number(n.cantidad) || 1,
      boceto_url: n.boceto_urls[0] || null,
    }
  }
  const nombre = n.es_custom ? n.nombre_custom : n.producto_nombre
  const cat    = n.es_custom ? n.categoria_custom : n.producto_categoria
  return {
    producto_id:       n.producto_id ?? null,
    nombre,
    categoria:         resolverCategoria(nombre, cat) || cat || '',
    descripcion:       specsToDescripcion(specsNuevo.value, { campos: nuevoCamposSpecs.value }),
    notas_adicionales: n.specs_notas || null,
    precio_base:       n.producto_id && Number(n.precio_unitario) ? Number(n.precio_unitario) : null,
    ...extraerDimensiones(specsNuevo.value),
    boceto_url:        n.boceto_urls[0] || null,
  }
}

// ── Boceto dibujado ──────────────────────────────────────────────────────────
const dibujando = ref(false)
const dibujo    = ref(null)   // lo dibujado que todavía no se ha subido
/** Sube el dibujo con las demás fotos. Devuelve false si no se pudo. */
async function guardarDibujo() {
  if (!dibujo.value) { dibujando.value = false; return true }
  nuevoItem.value._subiendo = true
  try {
    const url = await subirFoto(dibujo.value, 'bocetos')
    if (!url) throw new Error('sin url')
    nuevoItem.value.boceto_urls.push(url)
    dibujo.value = null
    dibujando.value = false
    return true
  } catch {
    toast.error('No se pudo subir el boceto. Intenta otra vez.')
    return false
  } finally {
    nuevoItem.value._subiendo = false
  }
}

async function onNuevaFoto(e) {
  const files = Array.from(e.target.files || [])
  if (!files.length) return
  nuevoItem.value._subiendo = true
  try {
    for (const file of files) {
      if (nuevoItem.value.boceto_urls.length >= 10) { toast.error('Máximo 10 fotos por producto.'); break }
      const url = await subirFoto(file, 'bocetos')
      if (url) nuevoItem.value.boceto_urls.push(url)
    }
  } catch { toast.error('No se pudo subir la foto.') }
  finally { nuevoItem.value._subiendo = false; e.target.value = '' }
}


function quitarNuevaFoto(i) {
  nuevoItem.value.boceto_urls.splice(i, 1)
}

/**
 * ¿Hay un producto elegido en "Agregar producto" que todavía no se sumó a la
 * lista? Es fácil llenarlo y guardar sin presionar "Agregar": el ítem se
 * perdía en silencio, y si además se estaba reemplazando el único ítem de la
 * orden, el backend respondía "La orden debe conservar al menos un ítem" sin
 * que se entendiera por qué.
 */
const hayPendiente = computed(() => {
  const n = nuevoItem.value
  return !!n.producto_id || !!(n.nombre_custom ?? '').trim()
})
/** Lo que suma a la orden lo que está escrito y todavía no se ha agregado. */
const valorPendiente = computed(() => hayPendiente.value
  ? precioFinalNuevo() * (parseInt(nuevoItem.value.cantidad) || 1) : 0)

/** Cuánto se le rebaja a eso mismo (descuento propio, sin la promoción). */
const descuentoPendiente = computed(() => hayPendiente.value && !nuevoItem.value._regalo
  ? Math.max(0, precioConPromoNuevo() - precioFinalNuevo()) * (parseInt(nuevoItem.value.cantidad) || 1) : 0)
/** ¿Ya está hecho? (sale de una tienda o es un mueble único): se lo puede llevar de una. */
const pendienteHecho = computed(() => hayPendiente.value
  && (nuevoItem.value.producto_unico || (!nuevoItem.value.es_custom && nuevoItem.value.modo === 'stock' && !nuevoItem.value.tela_por_definir)))

/** Arrancar con un producto ya puesto (reemplazar uno de la orden por otra forma de él). */
async function precargar(datos) {
  limpiar(datos.es_custom ? 'especial' : datos.modo)
  nuevoItem.value = { ...nuevoItemVacio(), ...datos, _en_piezas: true, _precio_en_piezas: true }
  if (datos.producto_id) await refrescarStockNuevo()
}

/** Devuelve true si el ítem quedó agregado; false si algo faltaba (ya avisado). */
async function agregarNuevo() {
  if (nuevoItem.value._subiendo) { toast.error('Espera a que termine de subir la foto.'); return false }
  if (dibujo.value && !(await guardarDibujo())) return false
  const n = nuevoItem.value
  if (n.es_custom) {
    if (!n.nombre_custom.trim()) {
      toast.error(n.es_restauracion ? 'Escribe qué mueble trae el cliente.' : 'Ponle un nombre al producto especial.')
      return false
    }
  } else if (!n.producto_id) {
    toast.error('Selecciona un producto.'); return false
  }
  if (!n._regalo && (n.precio_unitario === '' || n.precio_unitario === null || Number(n.precio_unitario) < 0)) {
    toast.error('Ingresa el precio del ítem.'); return false
  }
  if (props.exigePrecio && !n._regalo && !(Number(n.precio_unitario) > 0)) {
    toast.error('Ponle precio al producto. Si es un regalo, márcalo como obsequio.')
    return false
  }
  if (!(parseInt(n.cantidad) >= 1)) {
    toast.error('La cantidad tiene que ser 1 o más.'); return false
  }

  const esUnico         = n.es_custom && !n.es_restauracion && !!n.producto_unico
  const esPersonalizado = n.es_custom || n.modo === 'personalizado' || n.modo === 'fabricar'
  const retapizar       = !n.es_custom && n.modo === 'retapizar'

  const specs = { ...specsNuevo.value }
  if (retapizar) {
    // Sin la tela nueva el taller no tiene nada que hacerle al sofá; sin
    // decir qué color o qué arreglo, tampoco.
    if (esCambioTela(n) && !specs.tela) {
      toast.error('Elige la tela nueva para mandarlo a retapizar.')
      return false
    }
    if (!esCambioTela(n) && !specs.notas?.trim()) {
      toast.error('Di qué hay que hacerle en la fábrica.')
      return false
    }
  }

  // De stock con telas o medidas: hay que escoger (o "sin especificar tela",
  // a propósito), igual que en Nueva orden.
  if (!esPersonalizado && nuevoMuestraFilas.value && n._eleccion === undefined) {
    toast.error(n._producto?.tiene_tallas
      ? 'Elige la talla antes de agregar.'
      : 'Elige la tela o la medida antes de agregar (o "Sin especificar tela").')
    return false
  }
  if (!esPersonalizado && nuevoMuestraGrupos.value && !nuevoVCCompleto.value) {
    toast.error('Este producto tiene variantes. Elige una opción de cada grupo.')
    return false
  }

  // Validar stock solo para ítems de stock (no producción). En juego, en piezas.
  if (!esPersonalizado && n.stock_libre != null && piezasDelNuevo(n) > n.stock_libre) {
    toast.error(n._piezas_por_juego
      ? `Stock insuficiente: hay ${enJuegos(n.stock_libre, n._piezas_por_juego)} en la tienda seleccionada.`
      : `Stock insuficiente: hay ${n.stock_libre} disponible(s) en la tienda seleccionada.`)
    return false
  }

  const promo      = (!n._regalo && promoNuevo(n)) || null
  const precioLista = Number(n.precio_unitario) || 0
  const precioFinal = precioFinalNuevo(n)
  const ficha       = nuevoPideFicha.value ? limpiarFicha(n.ficha_especial) : null

  const otraTienda = !esPersonalizado && nuevoTiendaOrigen.value && nuevoTiendaOrigen.value !== props.orden.tienda_id
  // Una lista nueva y no un push: así el padre se entera del cambio.
  itemsNuevos.value = [...itemsNuevos.value, {
    producto_id:      n.es_custom ? null : n.producto_id,
    // La tela con stock solo en lo que sale de inventario; la medida o versión
    // también en lo que se fabrica (es lo que se va a hacer).
    variante_id:      !esPersonalizado ? (n.variante_id || null) : null,
    variante_label:   !n.es_custom ? (n.variante_label || '') : '',
    combo_config_id:  !n.es_custom ? (n.combo_config_id || null) : null,
    tela_por_definir: !esPersonalizado && !n.variante_id && !!n.tela_por_definir,
    nombre_custom:    n.es_custom ? n.nombre_custom.trim() : null,
    categoria_custom: n.es_custom ? (n.categoria_custom || null) : null,
    producto_nombre:  n.es_custom ? n.nombre_custom.trim() : n.producto_nombre,
    // En la unidad que se vende (juegos o piezas); al guardar pasa a piezas.
    cantidad:         parseInt(n.cantidad) || 1,
    precio_unitario:  precioFinal,
    _precio_lista:    precioLista,
    // El descuento propio (sin la promoción), por unidad de venta, para que
    // el detalle y el PDF digan cuánto se le rebajó.
    _descuento:       n._regalo ? 0 : Math.max(0, precioConPromoNuevo(n) - precioFinal),
    _descuento_pct:   !n._regalo && (n._descuento_modo ?? 'monto') === 'pct' && Number(n._descuento_valor)
      ? Math.min(100, Number(n._descuento_valor)) : null,
    _piezas_por_juego: n._piezas_por_juego || 0,
    _por_juego:       n._por_juego,
    promocion_id:     promo?.id ?? null,
    _promo_nombre:    promo ? (promo.nombre || 'Promoción') : '',
    es_personalizado: esPersonalizado,
    fabricar_pedido:  !n.es_custom && n.modo === 'fabricar',
    es_restauracion:  !!n.es_restauracion,
    producto_unico:   esUnico,
    retapizar,
    tienda_origen_id: otraTienda ? nuevoTiendaOrigen.value : null,
    // La fábrica no está en tiendasLista (/tiendas la filtra), así que su
    // nombre no sale de ahí: sin esto el ítem quedaría sin origen visible.
    tienda_origen_nombre: otraTienda
      ? (nuevoTiendaOrigen.value === fabricaId.value
          ? 'Bodega Fábrica'
          : (tiendasLista.value.find(t => t.id === nuevoTiendaOrigen.value)?.nombre ?? ''))
      : null,
    fecha_entrega_prom: n.fecha_entrega_prom || null,
    specs_personalizacion: Object.keys(specs).length ? specs : null,
    ficha_especial:   ficha,
    boceto_urls:      [...n.boceto_urls],
    _regalo:          !!n._regalo,
    _tipo:            n.es_restauracion ? 'Restauración'
                      : esUnico ? 'Mueble único'
                      : n.es_custom ? 'Diseño especial'
                      : (n.modo === 'fabricar' ? 'Para fabricar'
                      : (n.modo === 'personalizado' ? 'Personalizado'
                      : (retapizar ? trabajoInfo(n).label : 'Stock'))),
  }]
  // Se puede ver que falta, pero no frena: la ficha se completa también
  // desde el detalle de la orden antes de mandarla a firmar.
  if (nuevoPideFicha.value && faltaEnFicha(n.ficha_especial)) {
    toast.info(`Agregado. A la ficha para el cliente le falta ${faltaEnFicha(n.ficha_especial)}.`)
  }
  limpiar()
  alPrincipio()
  return true
}
function quitarNuevo(idx) {
  itemsNuevos.value = itemsNuevos.value.filter((_, i) => i !== idx)
}


defineExpose({ hayPendiente, valorPendiente, descuentoPendiente, pendienteHecho, agregar: agregarNuevo, precargar })
</script>

<template>
    <div ref="raiz" class="space-y-3 scroll-mt-3">
    <!-- Ítems nuevos ya agregados -->
    <div v-for="(ni, idx) in itemsNuevos" :key="idx" class="flex items-start gap-2 bg-white border border-blue-200 rounded-lg px-3 py-2">
      <div class="flex-1 min-w-0">
        <p class="text-sm font-medium text-gray-800 truncate">
          {{ ni.producto_nombre }}
          <span v-if="ni._tipo && ni._tipo !== 'Stock'" class="ml-1 text-[11px] font-semibold px-1.5 py-0.5 rounded-full"
            :class="{
              'bg-purple-100 text-purple-700': ni._tipo === 'Personalizado',
              'bg-indigo-100 text-indigo-700': ni._tipo === 'Diseño especial' || ni._tipo === 'Restauración',
              'bg-gray-100 text-gray-700':     ni._tipo === 'Mueble único',
              'bg-amber-100 text-amber-700':   ni._tipo === 'Para fabricar',
              'bg-orange-100 text-orange-700': ni.retapizar,
            }">{{ ni._tipo }}</span>
        </p>
        <p v-if="ni.variante_label" class="text-xs text-purple-600">{{ ni.variante_label }}</p>
        <p class="text-xs text-gray-500">
          × {{ ni.cantidad }}{{ ni._piezas_por_juego ? (ni._por_juego ? ' juego(s)' : ' pieza(s)') : '' }} —
          <span v-if="ni._regalo" class="text-pink-600 font-semibold">Obsequio</span>
          <template v-else>
            <span v-if="ni._precio_lista > ni.precio_unitario" class="line-through text-gray-400">${{ pesos(ni._precio_lista) }}</span>
            ${{ pesos(ni.precio_unitario) }}
          </template>
          <span v-if="ni.tienda_origen_nombre" class="text-amber-600"> · desde {{ ni.tienda_origen_nombre }}</span>
          <span v-if="ni.boceto_urls?.length" class="text-gray-400"> · {{ ni.boceto_urls.length }} foto(s)</span>
        </p>
        <p v-if="ni._promo_nombre || ni.fecha_entrega_prom || ni.ficha_especial" class="text-xs text-gray-500">
          <span v-if="ni._promo_nombre" class="text-rose-700">🏷️ {{ ni._promo_nombre }}</span>
          <span v-if="ni._promo_nombre && ni.fecha_entrega_prom"> · </span>
          <span v-if="ni.fecha_entrega_prom">Entrega {{ textoHasta(ni.fecha_entrega_prom) }}</span>
          <span v-if="ni.ficha_especial"> · con ficha para el cliente</span>
        </p>
      </div>
      <button type="button" @click="quitarNuevo(idx)" class="p-1 text-red-400 hover:text-red-600 flex-shrink-0" title="Quitar">
        <XMarkIcon class="w-4 h-4" />
      </button>
    </div>

    <!-- Paso 1: cómo va, y si es del catálogo, buscarlo -->
    <template v-if="!nuevoItem.producto_id && !nuevoItem.es_custom">
      <p v-if="itemsNuevos.length" class="text-xs text-gray-500">¿Algo más? Si no, ya puedes guardar.</p>
      <div class="grid grid-cols-2 sm:grid-cols-3 gap-2">
        <button
          v-for="o in OPCIONES" :key="o.k" type="button" @click="escogerComoVa(o.k)"
          :class="['flex flex-col items-start gap-0.5 text-left rounded-xl px-3 py-2.5 border-2 bg-white transition-colors',
            comoVa === o.k ? 'border-blue-500' : 'border-gray-200 hover:border-gray-300']"
        >
          <component :is="o.icon" :class="['w-4 h-4', comoVa === o.k ? 'text-blue-600' : 'text-gray-500']" />
          <span :class="['text-xs font-semibold', comoVa === o.k ? 'text-blue-800' : 'text-gray-700']">{{ o.t }}</span>
          <span class="text-[11px] text-gray-500 leading-tight">{{ o.d }}</span>
        </button>
      </div>

      <!-- Tienda de la que se busca/saca el stock -->
      <div v-if="tiendasLista.length && comoVa === 'stock'">
        <label class="block text-[11px] text-gray-500 mb-1">¿De qué tienda sale?</label>
        <select v-model.number="nuevoTiendaOrigen"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
          <option v-for="t in tiendasOrigen" :key="t.id" :value="t.id">
            {{ t.id === orden.tienda_id ? t.nombre + ' (tienda de la orden)' : t.nombre }}
          </option>
          <option v-if="fabricaId" :value="fabricaId">Bodega Fábrica (Reserva)</option>
        </select>
        <p v-if="fabricaId && nuevoTiendaOrigen === fabricaId" class="mt-1 text-xs text-purple-600 font-medium">
          Consultando la reserva de fábrica — el producto sale de allá directo al cliente.
        </p>
        <div v-if="stockPorTienda.length" class="mt-1.5 flex flex-wrap items-center gap-1.5">
          <span class="text-xs text-gray-500">Hay en:</span>
          <button v-for="t in stockPorTienda" :key="t.tienda_id" type="button" @click="nuevoTiendaOrigen = t.tienda_id"
            :class="['px-2.5 py-1 rounded-full text-xs font-semibold border transition-colors',
              nuevoTiendaOrigen === t.tienda_id ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white border-gray-300 text-gray-700']">
            {{ t.nombre }} · {{ t.libres }}
          </button>
        </div>
        <p v-else-if="sinEnNinguna" class="mt-1 text-xs text-amber-700">
          No hay libres en ninguna tienda: pásalo a "Para fabricar".
        </p>
      </div>

      <div v-if="esDeCatalogo">
        <div class="flex items-center gap-2 bg-white border border-gray-300 rounded-lg px-3 py-2">
          <MagnifyingGlassIcon class="w-4 h-4 text-gray-400 flex-shrink-0" />
          <input
            :value="nuevoQuery"
            @input="onBuscarNuevo($event.target.value)"
            type="text"
            :placeholder="comoVa === 'stock' ? 'Buscar el producto...' : comoVa === 'fabricar' ? 'Buscar el producto que se fabrica...' : 'Buscar el producto que se personaliza...'"
            class="flex-1 min-w-0 text-sm outline-none bg-transparent"
          />
          <IconoS v-if="nuevoBuscando" class="w-4 h-4 flex-shrink-0" />
        </div>
        <!-- En la hoja y no flotando: dentro de un modal con scroll, un menú
             flotante queda cortado abajo en el celular. -->
        <div v-if="nuevoResultados.length" class="mt-1 bg-white border border-gray-200 rounded-xl max-h-56 overflow-y-auto">
          <button
            v-for="prod in nuevoResultados"
            :key="prod.id"
            type="button"
            @click="seleccionarNuevo(prod)"
            class="w-full text-left px-4 py-2.5 hover:bg-blue-50 transition-colors border-b border-gray-50 last:border-0"
          >
            <p class="text-sm font-medium text-gray-800">{{ prod.nombre }}</p>
            <p class="text-xs text-gray-500">
              {{ prod.categoria }}
              <span v-if="prod.precio_base"> · ${{ pesos(prod.precio_base) }}</span>
              <span v-if="comoVa === 'stock' && prod.stock_disponible != null"> · {{ Math.max(0, prod.stock_disponible - (prod.stock_reservado ?? 0)) }} aquí</span>
            </p>
          </button>
        </div>
        <p v-else-if="nuevoBuscado && nuevoQuery.length >= 2" class="mt-1 text-xs text-gray-500">
          No hay ningún producto con ese nombre. Si no está en el catálogo, va como diseño especial.
        </p>
        <QuisisteDecir v-if="nuevoBuscado && !nuevoResultados.length" class="mt-2" :texto="nuevoQuery" fuente="productos" @usar="onBuscarNuevo($event)" />
      </div>
    </template>

    <!-- Paso 2: constructor del ítem -->
    <div v-else class="space-y-3">
      <div class="flex items-center justify-between gap-2">
        <p class="text-sm font-semibold text-blue-700 truncate">
          {{ nuevoItem.es_restauracion ? '🛠️ Mueble a restaurar'
             : nuevoItem.es_custom ? 'Fuera de catálogo'
             : nuevoItem.producto_nombre }}
        </p>
        <button type="button" @click="limpiar(esDeCatalogo ? comoVa : 'stock')" class="text-xs text-blue-600 font-semibold flex-shrink-0">Escoger otro</button>
      </div>

      <!-- Mueble a restaurar: qué es, los trabajos y las notas -->
      <template v-if="nuevoItem.es_restauracion">
        <p class="text-xs text-indigo-600 -mt-1">
          Lo trae el cliente. No descuenta inventario y va directo a producción.
        </p>
        <input v-model="nuevoItem.nombre_custom" type="text" placeholder="Mueble (ej: Sofá 3 puestos, Silla comedor...)"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        <div>
          <label class="block text-xs font-medium text-gray-600 mb-1">Trabajos</label>
          <div class="space-y-1.5">
            <div v-for="(t, ti) in nuevoItem.trabajos" :key="t.nombre" class="flex items-center gap-2">
              <button type="button" @click="marcarTrabajoNuevo(t)"
                :class="['flex-1 text-left px-2.5 py-1.5 rounded-lg border text-xs font-medium transition-colors',
                  t.marcado ? 'bg-indigo-600 border-indigo-600 text-white' : 'bg-white border-gray-300 text-gray-600']">
                {{ t.marcado ? '✓ ' : '' }}{{ t.nombre }}
              </button>
              <input v-numero="'entero'" v-if="t.marcado && (parseInt(nuevoItem.cantidad) || 1) > 1" v-model.number="t.cantidad"
                type="number" min="1" :max="parseInt(nuevoItem.cantidad) || 1"
                class="w-16 rounded-lg border border-gray-300 px-2 py-1.5 text-sm text-right focus:outline-none focus:ring-2 focus:ring-indigo-500"
                title="Cuántas unidades llevan este trabajo" />
              <button v-if="t.propio" type="button" @click="quitarTrabajoPropioNuevo(ti)" class="p-1 text-gray-400 hover:text-red-500" title="Quitar">
                <XMarkIcon class="w-4 h-4" />
              </button>
            </div>
          </div>
          <div class="flex gap-2 mt-1.5">
            <input v-model="trabajoPropioNuevo" type="text" placeholder="Otro trabajo..."
              @keydown.enter.prevent="agregarTrabajoPropioNuevo"
              class="flex-1 min-w-0 rounded-lg border border-gray-300 px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
            <button type="button" @click="agregarTrabajoPropioNuevo" :disabled="!trabajoPropioNuevo.trim()"
              class="px-3 rounded-lg border border-indigo-300 text-xs font-semibold text-indigo-700 disabled:opacity-40">Agregar</button>
          </div>
        </div>
        <textarea v-model="nuevoItem.descripcion_trabajo" rows="2" placeholder="Notas para el taller (ej: la pata trasera está suelta)"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 resize-none" />
        <p v-if="trabajoRestauracionNuevo" class="text-xs text-gray-500">
          Queda así: <span class="text-gray-700">{{ trabajoRestauracionNuevo }}</span>
        </p>
      </template>

      <!-- Fuera de catálogo: diseño especial (se fabrica) o mueble único (ya hecho) -->
      <template v-else-if="nuevoItem.es_custom">
        <input v-model="nuevoItem.nombre_custom" type="text" placeholder="Nombre del producto"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
        <input v-model="nuevoItem.categoria_custom" type="text" placeholder="Categoría (ej: sofá, mesa, cama...)"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
        <div class="flex gap-1.5">
          <button type="button" @click="nuevoItem.producto_unico = false"
            :class="['flex-1 px-2.5 py-1.5 rounded-lg text-xs font-semibold border', !nuevoItem.producto_unico ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-indigo-600 border-indigo-300']">
            <SparklesIcon class="w-3 h-3 inline -mt-0.5" /> Diseño especial (se fabrica)
          </button>
          <button type="button" @click="nuevoItem.producto_unico = true"
            :class="['flex-1 px-2.5 py-1.5 rounded-lg text-xs font-semibold border', nuevoItem.producto_unico ? 'bg-gray-700 text-white border-gray-700' : 'bg-white text-gray-600 border-gray-300']">
            Mueble único (ya hecho)
          </button>
        </div>
        <p v-if="nuevoItem.producto_unico" class="text-xs text-gray-500 -mt-1">
          Ya existe y solo hay uno: no va al taller ni sale del inventario.
        </p>
      </template>

      <!-- Catálogo: modo stock / personalizar / fabricar / llevar a fábrica -->
      <div v-else class="flex gap-1.5 flex-wrap">
        <button type="button" @click="cambiarModoNuevo('stock')"
          :class="['px-2.5 py-1.5 rounded-lg text-xs font-semibold border', nuevoItem.modo === 'stock' ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-600 border-gray-300']">
          Stock
        </button>
        <button type="button" @click="cambiarModoNuevo('personalizado')"
          :class="['px-2.5 py-1.5 rounded-lg text-xs font-semibold border flex items-center gap-1', nuevoItem.modo === 'personalizado' ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-purple-600 border-purple-300']">
          <SparklesIcon class="w-3 h-3" /> Personalizar
        </button>
        <button type="button" @click="cambiarModoNuevo('fabricar')"
          :class="['px-2.5 py-1.5 rounded-lg text-xs font-semibold border flex items-center gap-1', nuevoItem.modo === 'fabricar' ? 'bg-amber-500 text-white border-amber-500' : 'bg-white text-amber-600 border-amber-300']">
          <WrenchScrewdriverIcon class="w-3 h-3" /> Para fabricar
        </button>
        <!-- El sofá que está en la tienda, pero en otra tela: se
             aparta como stock y pasa por la fábrica antes de salir. -->
        <button type="button" @click="cambiarModoNuevo('retapizar')"
          :class="['px-2.5 py-1.5 rounded-lg text-xs font-semibold border flex items-center gap-1', nuevoItem.modo === 'retapizar' ? 'bg-orange-500 text-white border-orange-500' : 'bg-white text-orange-600 border-orange-300']">
          🏭 Llevar a fábrica
        </button>
      </div>

      <!-- Tienda de la que se busca/saca el stock -->
      <div v-if="tiendasLista.length && nuevoEsStock">
        <label class="block text-[11px] text-gray-500 mb-1">¿De qué tienda sale?</label>
        <select v-model.number="nuevoTiendaOrigen"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
          <option v-for="t in tiendasOrigen" :key="t.id" :value="t.id">
            {{ t.id === orden.tienda_id ? t.nombre + ' (tienda de la orden)' : t.nombre }}
          </option>
          <option v-if="fabricaId" :value="fabricaId">Bodega Fábrica (Reserva)</option>
        </select>
        <p v-if="fabricaId && nuevoTiendaOrigen === fabricaId" class="mt-1 text-xs text-purple-600 font-medium">
          Consultando la reserva de fábrica — el producto sale de allá directo al cliente.
        </p>
        <div v-if="stockPorTienda.length" class="mt-1.5 flex flex-wrap items-center gap-1.5">
          <span class="text-xs text-gray-500">Hay en:</span>
          <button v-for="t in stockPorTienda" :key="t.tienda_id" type="button" @click="nuevoTiendaOrigen = t.tienda_id"
            :class="['px-2.5 py-1 rounded-full text-xs font-semibold border transition-colors',
              nuevoTiendaOrigen === t.tienda_id ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white border-gray-300 text-gray-700']">
            {{ t.nombre }} · {{ t.libres }}
          </button>
        </div>
        <p v-else-if="sinEnNinguna" class="mt-1 text-xs text-amber-700">
          No hay libres en ninguna tienda: pásalo a "Para fabricar".
        </p>
      </div>

      <template v-if="nuevoItem.modo === 'retapizar' && !nuevoItem.es_custom">
        <p class="text-xs text-orange-700 -mt-1">
          Se aparta el mueble del inventario de la tienda elegida y entra a producción antes de entregarlo.
        </p>
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-1.5">
          <button
            v-for="t in TRABAJOS_FABRICA" :key="t.k" type="button"
            @click="elegirTrabajoItem(nuevoItem, t.k)"
            :class="['rounded-lg border px-2 py-1.5 text-xs font-semibold transition-colors',
              trabajoDe(nuevoItem) === t.k
                ? 'bg-orange-600 border-orange-600 text-white'
                : 'bg-white border-gray-200 text-gray-600 hover:border-orange-300']"
          >{{ t.icono }} {{ t.label }}</button>
        </div>
      </template>

      <p v-if="nuevoCargandoVariantes" class="text-xs text-gray-400 flex items-center gap-1.5">
        <IconoS class="w-3 h-3" /> Cargando telas y medidas...
      </p>

      <!-- Tela / medida / talla — lo que sale de stock (como en Nueva orden) -->
      <div v-if="nuevoMuestraFilas">
        <label class="block text-xs font-medium text-gray-600 mb-1">
          {{ nuevoItem._producto?.tiene_tallas ? 'Talla' : 'Tela o medida' }} <span class="text-red-500">*</span>
        </label>
        <div class="space-y-1.5 max-h-56 overflow-y-auto">
          <button
            v-if="!nuevoItem._producto?.tiene_tallas"
            type="button" @click="elegirVarianteNuevo(null)"
            :class="['w-full text-left px-3 py-2 rounded-lg border text-sm transition-colors',
              nuevoItem._eleccion === 'ninguna' ? 'border-blue-500 bg-white text-blue-700 font-semibold ring-1 ring-blue-500' : 'border-gray-200 bg-white text-gray-700']"
          >
            Sin especificar tela
            <span class="text-xs text-gray-400 ml-1">(stock base: {{ nuevoItem._stockBase ?? 0 }})</span>
          </button>
          <button
            v-for="v in nuevoVariantes" :key="claveVariante(v)" type="button"
            @click="elegirVarianteNuevo(v)"
            :disabled="filaSinStock(v)"
            :class="['w-full text-left px-3 py-2 rounded-lg border text-sm transition-colors flex items-baseline gap-2',
              nuevoItem._eleccion === claveVariante(v)
                ? 'border-blue-500 bg-white text-blue-700 font-semibold ring-1 ring-blue-500'
                : (filaSinStock(v) ? 'border-gray-100 bg-gray-50 text-gray-400 cursor-not-allowed' : 'border-gray-200 bg-white text-gray-700')]"
          >
            <span class="flex-1 min-w-0">
              {{ textoVariante(v) }}
              <span v-if="v.precio_variante" class="text-xs text-blue-600 font-semibold ml-1">${{ pesos(v.precio_variante) }}</span>
            </span>
            <span :class="['text-xs font-semibold flex-shrink-0', (v.stock_libre ?? 0) > 0 ? 'text-green-700' : 'text-red-500']">
              {{ (v.stock_libre ?? 0) > 0 ? `${v.stock_libre} disp.` : 'Sin stock' }}
            </span>
          </button>
        </div>
      </div>

      <!-- Opciones (medida, versión): con stock si sale de inventario;
           si se fabrica, la versión que se va a hacer (opcional). -->
      <div v-if="nuevoMuestraGrupos" class="space-y-2">
        <div v-for="g in nuevoVCGrupos" :key="g.tipo_variante_id">
          <label class="block text-xs font-medium text-gray-600 mb-1">
            {{ g.tipo?.nombre }}
            <span v-if="nuevoEsStock" class="text-red-500">*</span>
            <span v-else class="font-normal text-gray-400">(opcional)</span>
          </label>
          <div class="flex flex-wrap gap-1.5">
            <button
              v-for="op in g.items" :key="op.id" type="button"
              @click="elegirOpcionVC(g, op)"
              :class="['px-2.5 py-1 rounded-full text-xs font-medium border transition-colors',
                nuevoVCSelec[g.tipo_variante_id]?.config_id === op.id
                  ? 'bg-purple-600 text-white border-purple-600'
                  : (!nuevoEsStock || (op.stock_disponible ?? 0) > 0 ? 'bg-white text-gray-700 border-gray-300 hover:border-purple-400' : 'bg-gray-50 text-gray-400 border-gray-200')]"
            >
              {{ op.opcion_nombre }}
              <span v-if="op.precio_adicional > 0" :class="nuevoVCSelec[g.tipo_variante_id]?.config_id === op.id ? '' : 'text-emerald-600'">${{ pesos(op.precio_adicional) }}</span>
              <span v-if="nuevoEsStock" class="ml-1 font-bold">{{ op.stock_disponible ?? 0 }}</span>
            </button>
          </div>
        </div>
      </div>

      <!-- Stock disponible (lo que sale de stock, cambio de tela incluido) -->
      <p v-if="nuevoEsStock && nuevoItem.stock_libre != null && !(nuevoMuestraGrupos && !nuevoVCCompleto) && !(nuevoMuestraFilas && nuevoItem._eleccion === undefined)"
        class="text-xs" :class="nuevoItem.stock_libre > 0 ? 'text-green-700' : 'text-red-600'">
        {{ nuevoItem._eleccion && nuevoItem._eleccion !== 'ninguna' ? 'Stock de lo elegido' : 'Stock disponible' }}:
        <strong>{{ nuevoItem._piezas_por_juego ? enJuegos(nuevoItem.stock_libre, nuevoItem._piezas_por_juego) : nuevoItem.stock_libre }}</strong>
        <span v-if="nuevoItem.stock_libre <= 0"> — sin stock aquí; usa "Para fabricar" o elige otra tienda arriba.</span>
      </p>
      <p v-if="nuevoItem.tela_por_definir" class="text-xs text-amber-700">
        La tela se escoge después desde el detalle de la orden; no se despacha sin ella.
      </p>

      <!-- Cambio de tela: la tela nueva, notas y fotos del mueble -->
      <template v-if="nuevoItem.modo === 'retapizar' && !nuevoItem.es_custom">
        <div class="space-y-1.5 bg-white rounded-lg border border-orange-200 p-2.5">
          <template v-if="esCambioTela(nuevoItem)">
            <p class="text-xs font-semibold text-orange-800 uppercase">Tela nueva <span class="text-red-500">*</span></p>
            <p v-if="nuevoItem.variante_label" class="text-xs text-gray-500">
              Tela actual: <span class="font-medium text-gray-700">{{ nuevoItem.variante_label }}</span>
            </p>
            <TelaPicker
              :seleccion="getTelaSelection(nuevoItem, 'tela')"
              :actual="nuevoItem.variante_label || ''"
              etiqueta="Tela"
              :producto-id="nuevoItem.producto_id"
              :config-id="nuevoItem.combo_config_id"
              :cantidad="nuevoItem.cantidad"
            />
          </template>
          <div>
            <label class="block text-xs text-gray-500 mb-0.5">
              <template v-if="esCambioTela(nuevoItem)">Notas para el taller</template>
              <template v-else>
                {{ trabajoInfo(nuevoItem).pregunta }}
                <span class="text-red-500">*</span>
              </template>
            </label>
            <textarea v-model="nuevoItem.specs_notas" rows="2"
              :placeholder="esCambioTela(nuevoItem) ? 'Qué partes se cambian, detalles… (opcional)'
                : trabajoInfo(nuevoItem).ejemplo"
              class="w-full rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-orange-400"></textarea>
          </div>
        </div>
      </template>

      <!-- Especificaciones para el taller (lo que se fabrica) -->
      <div v-if="nuevoLlevaSpecs" class="space-y-2 bg-white rounded-lg border border-gray-200 p-2.5">
        <p class="text-xs font-semibold text-gray-500 uppercase">
          {{ nuevoItem.es_custom ? 'Especificaciones' : nuevoItem.modo === 'fabricar' ? '¿Cómo se fabrica?' : '¿Qué se cambia?' }} — {{ nuevoTemplate.titulo }}
        </p>
        <p v-if="!nuevoItem.es_custom" class="text-xs text-gray-500">Llena solo lo que cambia; lo demás va como en el catálogo.</p>
        <div class="grid grid-cols-6 gap-2">
          <div v-for="campo in nuevoCamposSpecs" :key="campo.key" :class="campo.corto ? 'col-span-2' : campo.type === 'text' || campo.type === 'select' || campo.useVariantes ? 'col-span-6' : 'col-span-3'">
            <label class="block text-xs font-semibold text-gray-600 mb-1">{{ campo.label }}</label>
            <TelaPicker
              v-if="campo.useVariantes"
              :seleccion="getTelaSelection(nuevoItem, campo.key)"
              :etiqueta="campo.label"
              :producto-id="campo.key === 'tela' && !nuevoItem.es_custom ? nuevoItem.producto_id : null"
              :config-id="nuevoItem.combo_config_id"
              :cantidad="nuevoItem.cantidad"
            />
            <CampoOpciones v-else-if="campo.type === 'select'" v-model="nuevoItem.specs[campo.key]"
              :options="campo.options ?? []" :etiqueta="campo.label" />
            <div v-else class="relative">
              <input v-numero="modoEspecificacion(campo)" v-model="nuevoItem.specs[campo.key]" :type="campo.type || 'text'"
                :placeholder="campo.placeholder" :min="campo.type === 'number' ? 1 : undefined"
                :class="['w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500', campo.unit ? 'pr-10' : '']" />
              <span v-if="campo.unit" class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-xs text-gray-400">{{ campo.unit }}</span>
            </div>
          </div>
        </div>
        <div>
          <label class="block text-xs text-gray-500 mb-0.5">Notas para el taller</label>
          <textarea v-model="nuevoItem.specs_notas" rows="2" placeholder="Ej: patas en negro mate, sin botones en el espaldar, laca nogal…"
            class="w-full rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"></textarea>
        </div>
      </div>

      <!-- Fotos / bocetos: lo que ve el taller (o la foto del mueble) -->
      <div v-if="nuevoEsProduccion || nuevoItem.modo === 'retapizar'" class="space-y-1.5">
        <label class="block text-xs font-medium text-gray-600">
          {{ nuevoItem.es_restauracion || nuevoItem.producto_unico || nuevoItem.modo === 'retapizar' ? 'Fotos del mueble' : 'Bocetos y fotos' }}
          <span class="font-normal text-gray-400">({{ nuevoItem.boceto_urls.length }}/10)</span>
        </label>
        <div class="flex flex-wrap gap-1.5">
          <div v-for="(url, fi) in nuevoItem.boceto_urls" :key="fi" class="relative w-14 h-14">
            <img :src="cloudinaryOpt(url, 200)" class="w-full h-full rounded-lg object-cover border border-gray-200" />
            <span v-if="esVideo(url)" class="absolute inset-0 flex items-center justify-center pointer-events-none"><PlayIcon class="w-6 h-6 text-white drop-shadow" /></span>
            <button type="button" @click="quitarNuevaFoto(fi)"
              class="absolute -top-1.5 -right-1.5 bg-white rounded-full shadow p-0.5 text-red-500">
              <XMarkIcon class="w-3.5 h-3.5" />
            </button>
          </div>
          <label v-if="nuevoItem.boceto_urls.length < 10" class="w-14 h-14 rounded-lg border-2 border-dashed border-gray-300 flex items-center justify-center cursor-pointer hover:border-blue-400 text-gray-400">
            <PhotoIcon class="w-5 h-5" />
            <input type="file" accept="image/*" multiple class="hidden" @change="onNuevaFoto" />
          </label>
          <AgregarVideo
            v-if="nuevoItem.boceto_urls.length < 10"
            carpeta="bocetos"
            class="w-14 h-14 rounded-lg border-2 border-dashed border-gray-300 flex flex-col items-center justify-center cursor-pointer hover:border-blue-400 text-gray-400 text-xs"
            @subido="nuevoItem.boceto_urls.push($event)"
          />
        </div>
        <!-- Dibujarlo. Un mueble que ya existe no: se le toma la foto. -->
        <template v-if="nuevoLlevaSpecs && nuevoItem.boceto_urls.length < 10">
          <button v-if="!dibujando" type="button" @click="dibujando = true" class="flex items-center gap-1.5 text-xs font-medium text-purple-600">
            <PencilIcon class="w-3.5 h-3.5" /> Dibujar un boceto
          </button>
          <div v-else class="space-y-1.5">
            <BocetoCanvas @update:model-value="b => dibujo = b" />
            <div class="flex gap-2">
              <button type="button" @click="dibujo = null; dibujando = false" class="flex-1 py-1.5 rounded-lg border border-gray-300 text-xs font-semibold text-gray-600">Descartar</button>
              <button type="button" @click="guardarDibujo" :disabled="!dibujo || nuevoItem._subiendo" class="flex-1 py-1.5 rounded-lg bg-purple-600 text-white text-xs font-semibold disabled:opacity-40">Guardar boceto</button>
            </div>
          </div>
        </template>
        <p v-if="nuevoItem._subiendo" class="text-xs text-gray-400 flex items-center gap-1.5">
          <IconoS class="w-3 h-3" /> Subiendo foto...
        </p>
      </div>

      <!-- Ficha para el cliente: la declaración de diseños especiales -->
      <FichaEspecialEditor
        v-if="nuevoPideFicha"
        v-model="nuevoItem.ficha_especial"
        :specs="specsNuevo"
        :nombre="nuevoItem.es_custom ? nuevoItem.nombre_custom : nuevoItem.producto_nombre"
        :bocetos="nuevoItem.boceto_urls.length"
      />

      <CotizadorIaItem
        v-if="nuevoLlevaSpecs || nuevoItem.es_restauracion"
        :armar="paraCotizar" :restauracion="nuevoItem.es_restauracion"
        @usar="p => nuevoItem.precio_unitario = p"
      />

      <!-- Producto que viene en juego: se vende completo o por piezas -->
      <div v-if="nuevoItem._piezas_por_juego" class="flex rounded-lg border border-gray-200 overflow-hidden text-xs font-medium">
        <button type="button" @click="cambiarModoJuegoNuevo(true)"
          :class="['flex-1 py-1.5 transition-colors', nuevoItem._por_juego ? 'bg-blue-600 text-white' : 'bg-white text-gray-600']">
          Juego completo ({{ nuevoItem._piezas_por_juego }} piezas)
        </button>
        <button type="button" @click="cambiarModoJuegoNuevo(false)"
          :class="['flex-1 py-1.5 transition-colors border-l border-gray-200', !nuevoItem._por_juego ? 'bg-blue-600 text-white' : 'bg-white text-gray-600']">
          Piezas sueltas
        </button>
      </div>

      <!-- Cantidad + precio -->
      <div class="flex gap-2">
        <div class="flex-1">
          <label class="block text-xs text-gray-500 mb-1">
            {{ nuevoItem._piezas_por_juego ? (nuevoItem._por_juego ? 'Juegos' : 'Piezas') : 'Cantidad' }}
          </label>
          <input v-numero="'entero'" v-model="nuevoItem.cantidad" @input="nuevoItem._en_piezas = false" type="number" min="1" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
        </div>
        <div class="flex-1">
          <label class="block text-xs text-gray-500 mb-1">
            {{ nuevoItem._piezas_por_juego ? (nuevoItem._por_juego ? 'Precio por juego' : 'Precio por pieza') : 'Precio unitario' }}
          </label>
          <div v-if="nuevoItem._regalo" class="flex items-center gap-1.5 h-[38px] px-3 bg-white border border-pink-300 rounded-lg">
            <GiftIcon class="w-4 h-4 text-pink-600 flex-shrink-0" />
            <span class="text-sm font-semibold text-pink-700">Obsequio · $0</span>
          </div>
          <InputPesos
            v-else
            v-model="nuevoItem.precio_unitario" permite-vacio
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
        </div>
      </div>

      <!-- Promoción de la tienda: la pone el sistema, como al vender -->
      <div v-if="!nuevoItem._regalo && promoNuevo()"
        class="text-xs border border-rose-200 rounded-lg px-2.5 py-1.5 flex items-baseline gap-1.5 flex-wrap">
        <span class="font-semibold text-rose-700">🏷️ {{ promoNuevo().nombre || 'Promoción' }}</span>
        <span class="text-gray-400 line-through">${{ pesos(nuevoItem.precio_unitario) }}</span>
        <span class="text-gray-400">→</span>
        <span class="font-bold text-gray-800">${{ pesos(precioConPromoNuevo()) }}</span>
        <span v-if="promoNuevo().fecha_fin" class="text-gray-400">· hasta el {{ textoHasta(promoNuevo().fecha_fin) }}</span>
      </div>

      <!-- Obsequio. Vale $0 pero descuenta inventario igual: se
           entrega una unidad de verdad. -->
      <label class="flex items-center gap-2 cursor-pointer select-none">
        <button
          type="button"
          @click="toggleRegaloNuevo"
          :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0', nuevoItem._regalo ? 'bg-pink-500' : 'bg-gray-300']"
        >
          <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform', nuevoItem._regalo ? 'translate-x-5' : 'translate-x-0.5']" />
        </button>
        <span class="text-sm text-gray-600 flex items-center gap-1">
          <GiftIcon class="w-4 h-4 text-pink-500" /> Obsequiar
        </span>
      </label>

      <!-- Descuento del producto: en pesos (por unidad) o en %. Con
           promoción, se aplica sobre el precio de promoción. -->
      <div v-if="!nuevoItem._regalo" class="flex items-center gap-2 flex-wrap">
        <label class="text-xs text-gray-500 flex-shrink-0">
          Descuento {{ nuevoItem._piezas_por_juego ? (nuevoItem._por_juego ? 'por juego' : 'por pieza') : 'c/u' }}
        </label>
        <div class="flex items-center gap-1">
          <button
            v-for="m in [{ v: 'monto', t: '$' }, { v: 'pct', t: '%' }]"
            :key="'nd' + m.v" type="button"
            @click="nuevoItem._descuento_modo = m.v; nuevoItem._descuento_valor = 0"
            :class="['w-8 h-8 rounded-lg text-sm font-bold border transition-colors',
              (nuevoItem._descuento_modo ?? 'monto') === m.v
                ? 'bg-gray-700 text-white border-gray-700'
                : 'bg-white text-gray-500 border-gray-300']"
          >{{ m.t }}</button>
        </div>
        <InputPesos
          v-if="(nuevoItem._descuento_modo ?? 'monto') !== 'pct'"
          v-model="nuevoItem._descuento_valor"
          placeholder="0"
          class="w-28 rounded-lg border border-gray-300 px-3 py-2 text-sm text-right focus:outline-none focus:ring-2 focus:ring-blue-500"
        />
        <input
          v-numero="'decimal'"
          v-else
          v-model.number="nuevoItem._descuento_valor"
          type="number" min="0" max="100" step="1" placeholder="0"
          class="w-20 rounded-lg border border-gray-300 px-3 py-2 text-sm text-right focus:outline-none focus:ring-2 focus:ring-blue-500"
        />
        <div
          v-if="Number(nuevoItem._descuento_valor) && precioFinalNuevo() < precioConPromoNuevo()"
          class="text-xs bg-white border border-green-200 px-2 py-1 rounded-lg flex items-baseline gap-1.5 flex-shrink-0"
        >
          <span class="text-gray-400 line-through">${{ pesos(precioConPromoNuevo()) }}</span>
          <span class="text-gray-400">→</span>
          <span class="text-green-700 font-bold">${{ pesos(precioFinalNuevo()) }}</span>
        </div>
      </div>

      <!-- Fecha prometida de este producto -->
      <div>
        <label class="block text-xs text-gray-500 mb-1">Fecha de entrega prometida de este producto</label>
        <input v-model="nuevoItem.fecha_entrega_prom" type="date" :min="hoyMin"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
        <AvisoDiaCerrado :fecha="nuevoItem.fecha_entrega_prom" que="La entrega" @usar="f => nuevoItem.fecha_entrega_prom = f" />
        <FechaSugeridaTaller :muebles="mueblesParaElTaller" :fecha="nuevoItem.fecha_entrega_prom" @usar="f => nuevoItem.fecha_entrega_prom = f" />
      </div>

      <!-- Lo que suma a la orden, para confirmarlo antes de agregar -->
      <p v-if="nuevoItem.precio_unitario !== '' || nuevoItem._regalo" class="text-sm text-gray-700 flex justify-between">
        <span>Suma a la orden</span>
        <span class="font-bold">${{ pesos(precioFinalNuevo() * (parseInt(nuevoItem.cantidad) || 1)) }}</span>
      </p>

      <p v-if="nuevoSinStock" class="text-xs text-red-600 text-center">
        Sin stock disponible — no se puede agregar. Usa "Para fabricar" o elige otra tienda.
      </p>
      <button
        type="button"
        @click="agregarNuevo"
        :disabled="nuevoItem._subiendo || nuevoSinStock"
        class="w-full py-2 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700 disabled:opacity-40 transition-colors flex items-center justify-center gap-1.5"
      >
        <PlusIcon class="w-4 h-4" /> Agregar este producto
      </button>
    </div>
    </div>
</template>
